<?php

namespace Sewaka\Core\Identity;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Core\Support\Totp;

/**
 * Login, MFA, dan token API per perangkat (§9.2–9.3).
 *
 * Alur login:
 *   1. kata sandi benar dan akun aktif;
 *   2. bila MFA aktif → mfa_required (token MFA sementara, 5 menit);
 *      bila MFA diwajibkan (izin berisiko high/critical atau dipaksa admin) tetapi belum dipasang
 *      → mfa_enrollment_required (rahasia TOTP untuk dipindai);
 *   3. token Sanctum per perangkat, berlaku 30 hari.
 *
 * Penguncian: 5 gagal per akun → terkunci 15 menit (423); 20 gagal per IP → 429.
 * Pesan gagal selalu sama untuk akun tidak dikenal dan kata sandi salah.
 */
class AuthService
{
    public function __construct(private AuditLogger $audit, private AuthEvents $events) {}

    /**
     * @return array<string, mixed>
     */
    public function login(string $login, string $password, ?string $ip, ?string $userAgent, ?string $deviceId = null, ?string $deviceName = null): array
    {
        $cfg = config('sewaka.auth.lockout');
        $ipKey = 'login-ip:'.($ip ?? 'unknown');
        if (RateLimiter::tooManyAttempts($ipKey, (int) $cfg['ip_attempts'])) {
            $retry = RateLimiter::availableIn($ipKey);
            throw new ProblemException(429, 'too_many_attempts', 'Terlalu banyak percobaan', "Terlalu banyak percobaan login dari alamat ini. Coba lagi dalam {$retry} detik.", [], ['Retry-After' => (string) $retry]);
        }

        $login = trim($login);
        $user = User::query()->where(str_contains($login, '@') ? 'email' : 'username', str_contains($login, '@') ? mb_strtolower($login) : $login)->first();

        if ($user !== null && $user->locked_until !== null && $user->locked_until->isFuture()) {
            RateLimiter::hit($ipKey, (int) $cfg['decay_seconds']);
            throw $this->locked($user);
        }

        $hash = $user?->getAuthPassword();
        $valid = $hash !== null ? Hash::check($password, $hash) : (Hash::check($password, $this->dummyHash()) && false);

        if (! $valid) {
            RateLimiter::hit($ipKey, (int) $cfg['decay_seconds']);
            $this->events->record('login_failed', $user?->getKey(), $login, $ip, $userAgent);
            if ($user !== null) {
                $this->registerFailure($user, $login, $ip, $userAgent);
            }
            throw new ProblemException(401, 'invalid_credentials', 'Login gagal', 'Email/nama pengguna atau kata sandi salah.');
        }

        if (! $user->isActive()) {
            $this->events->record('login_failed', $user->getKey(), $login, $ip, $userAgent);
            throw new ProblemException(403, 'account_inactive', 'Akun tidak aktif', 'Akun ini sedang ditangguhkan atau sudah dicabut. Hubungi admin hotel.');
        }

        if ($user->failed_login_count > 0) {
            $user->forceFill(['failed_login_count' => 0])->save();
        }
        if (Hash::needsRehash($hash)) {
            $user->forceFill(['password' => $password])->save();
        }

        if ($user->hasMfa()) {
            return ['status' => 'mfa_required', 'mfa_token' => $this->mfaToken($user, 'verify', $deviceId, $deviceName)];
        }
        if ($this->mfaRequired($user)) {
            $secret = Totp::generateSecret();
            $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => null])->save();

            return [
                'status' => 'mfa_enrollment_required',
                'mfa_token' => $this->mfaToken($user, 'enroll', $deviceId, $deviceName),
                'secret' => $secret,
                'otpauth_uri' => Totp::uri($secret, $user->email ?? $user->username ?? $user->getKey(), (string) config('app.name', 'SEWAKA')),
            ];
        }

        return $this->issue($user, $ip, $userAgent, $deviceId, $deviceName, false);
    }

    /**
     * Langkah kedua login: kode TOTP atau kode pemulihan. Untuk pendaftaran, kode TOTP
     * mengonfirmasi rahasia dan kode pemulihan dikembalikan sekali.
     *
     * @return array<string, mixed>
     */
    public function verifyMfa(string $mfaToken, string $code, ?string $ip, ?string $userAgent): array
    {
        $claims = $this->readMfaToken($mfaToken);
        $user = User::query()->find($claims['uid']);
        if ($user === null || ! $user->isActive()) {
            throw new ProblemException(401, 'unauthenticated', 'Sesi login tidak berlaku', 'Silakan login ulang.');
        }

        $limiterKey = 'mfa:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            throw new ProblemException(429, 'too_many_attempts', 'Terlalu banyak percobaan', 'Terlalu banyak kode salah. Silakan login ulang beberapa menit lagi.', [], ['Retry-After' => (string) RateLimiter::availableIn($limiterKey)]);
        }

        $recovery = null;
        if ($claims['purpose'] === 'enroll') {
            if ($user->mfa_secret === null || ! Totp::verify($user->mfa_secret, $code)) {
                $this->mfaFailed($user, $limiterKey, $ip, $userAgent);
            }
            $recovery = $this->confirmMfa($user);
        } elseif (! $this->checkCode($user, $code)) {
            $this->mfaFailed($user, $limiterKey, $ip, $userAgent);
        }

        RateLimiter::clear($limiterKey);
        $this->events->record('mfa_ok', $user->getKey(), null, $ip, $userAgent);

        $result = $this->issue($user, $ip, $userAgent, $claims['device'] ?? null, $claims['name'] ?? null, true);

        return $recovery !== null ? $result + ['recovery_codes' => $recovery] : $result;
    }

    public function logout(User $user, ?string $ip, ?string $userAgent): void
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
        $this->events->record('logout', $user->getKey(), null, $ip, $userAgent);
    }

    // ================================================================ MFA milik sendiri

    /** Mulai pasang MFA dari menu profil. @return array{secret: string, otpauth_uri: string} */
    public function beginMfa(User $user): array
    {
        if ($user->hasMfa()) {
            throw new ProblemException(409, 'mfa_already_enabled', 'MFA sudah aktif', 'Matikan MFA terlebih dahulu bila ingin mengganti perangkat.');
        }
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => null])->save();

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email ?? $user->username ?? $user->getKey(), (string) config('app.name', 'SEWAKA'))];
    }

    /** @return list<string> kode pemulihan, ditampilkan sekali */
    public function confirmMfaSetup(User $user, string $code): array
    {
        if ($user->hasMfa()) {
            throw new ProblemException(409, 'mfa_already_enabled', 'MFA sudah aktif', 'MFA sudah aktif untuk akun ini.');
        }
        if ($user->mfa_secret === null || ! Totp::verify($user->mfa_secret, $code)) {
            throw new ProblemException(422, 'mfa_invalid_code', 'Kode salah', 'Kode autentikator salah atau sudah kedaluwarsa.');
        }
        $codes = $this->confirmMfa($user);
        $this->markStepUp($user);

        return $codes;
    }

    public function disableMfa(User $user, string $code): void
    {
        if (! $user->hasMfa()) {
            throw new ProblemException(409, 'mfa_not_enabled', 'MFA belum aktif', 'MFA belum aktif untuk akun ini.');
        }
        if ($this->mfaRequired($user)) {
            throw new ProblemException(409, 'mfa_required', 'MFA wajib', 'Akun dengan izin berisiko tinggi wajib memakai MFA.');
        }
        if (! $this->checkCode($user, $code)) {
            throw new ProblemException(422, 'mfa_invalid_code', 'Kode salah', 'Kode autentikator salah atau sudah kedaluwarsa.');
        }
        $user->forceFill(['mfa_secret' => null, 'mfa_confirmed_at' => null, 'mfa_recovery_codes' => null])->save();
        $this->audit->record('core.user.mfa_disabled', null, ['hotel_id' => $user->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey()]);
    }

    /** Step-up: konfirmasi ulang MFA sebelum aksi sensitif (berlaku 15 menit untuk token ini). */
    public function stepUp(User $user, string $code, ?string $ip, ?string $userAgent): void
    {
        if (! $user->hasMfa()) {
            throw new ProblemException(403, 'mfa_enrollment_required', 'MFA belum dipasang', 'Pasang MFA terlebih dahulu dari menu profil.');
        }
        $limiterKey = 'mfa:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            throw new ProblemException(429, 'too_many_attempts', 'Terlalu banyak percobaan', 'Terlalu banyak kode salah. Coba lagi beberapa menit lagi.', [], ['Retry-After' => (string) RateLimiter::availableIn($limiterKey)]);
        }
        if (! $this->checkCode($user, $code)) {
            $this->mfaFailed($user, $limiterKey, $ip, $userAgent);
        }
        RateLimiter::clear($limiterKey);
        $this->events->record('mfa_ok', $user->getKey(), null, $ip, $userAgent);
        $this->markStepUp($user);
    }

    /** Kapan MFA terakhir diverifikasi untuk token/sesi yang sedang dipakai. */
    public function mfaVerifiedAt(User $user): ?\DateTimeInterface
    {
        $token = $user->currentAccessToken();
        $value = $token instanceof PersonalAccessToken ? $token->getAttribute('mfa_verified_at')
            : (request()->hasSession() ? request()->session()->get('sewaka.mfa_verified_at') : null);

        return $value === null ? null : CarbonImmutable::parse($value, 'UTC');
    }

    /** MFA wajib bila dipaksa admin atau pengguna memegang izin berisiko high/critical di hotel mana pun (§9.3). */
    public function mfaRequired(User $user): bool
    {
        if ($user->mfa_required) {
            return true;
        }
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $roleIds = DB::table('user_role_scopes')->where(['user_id' => $user->getKey(), 'status' => 'active', 'effect' => 'grant'])
            ->where('valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))
            ->pluck('role_id')->all();
        if ($roleIds === []) {
            return false;
        }
        $childIds = DB::table('role_inclusions')->whereIn('parent_role_id', $roleIds)->where('dormant', false)->pluck('child_role_id')->all();

        return DB::table('role_permissions as rp')->join('permissions as p', 'p.code', '=', 'rp.permission_code')
            ->whereIn('rp.role_id', array_merge($roleIds, $childIds))->whereIn('p.risk_level', ['high', 'critical'])->exists();
    }

    // ================================================================ internal

    /** @return array<string, mixed> */
    private function issue(User $user, ?string $ip, ?string $userAgent, ?string $deviceId, ?string $deviceName, bool $mfaVerified): array
    {
        $expires = now()->addDays((int) config('sewaka.auth.token_ttl_days', 30));
        $name = Str::limit($deviceName ?: ($userAgent ? Str::limit($userAgent, 60, '') : 'API'), 100, '');
        $new = $user->createToken($name, ['*'], $expires);
        $new->accessToken->forceFill([
            'device_id' => $deviceId !== null ? Str::limit($deviceId, 100, '') : null,
            'mfa_verified_at' => $mfaVerified ? now('UTC') : null,
        ])->save();

        $user->forceFill(['last_login_at' => now('UTC'), 'last_login_ip' => $ip, 'failed_login_count' => 0, 'locked_until' => null])->save();
        $this->events->record('login_ok', $user->getKey(), null, $ip, $userAgent);

        Auth::setUser($user); // aktor audit = pengguna yang login
        $this->audit->record('core.auth.login_succeeded', ['mfa' => ['from' => null, 'to' => $mfaVerified]], [
            'hotel_id' => $user->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(),
        ]);

        return [
            'status' => 'ok',
            'token' => $new->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expires->toIso8601String(),
            'user' => UserPresenter::self($user),
        ];
    }

    private function registerFailure(User $user, string $login, ?string $ip, ?string $userAgent): void
    {
        $cfg = config('sewaka.auth.lockout');
        $count = $user->failed_login_count + 1;
        if ($count >= (int) $cfg['account_attempts']) {
            $user->forceFill(['failed_login_count' => 0, 'locked_until' => now('UTC')->addSeconds((int) $cfg['lock_seconds'])])->save();
            $this->events->record('locked', $user->getKey(), $login, $ip, $userAgent);
            $this->audit->record('core.auth.account_locked', null, ['hotel_id' => $user->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey()]);

            throw $this->locked($user);
        }
        $user->forceFill(['failed_login_count' => $count])->save();
    }

    private function locked(User $user): ProblemException
    {
        $retry = max(1, (int) now('UTC')->diffInSeconds($user->locked_until, true));

        return new ProblemException(423, 'account_locked', 'Akun terkunci sementara', 'Terlalu banyak percobaan login gagal. Coba lagi dalam '.ceil($retry / 60).' menit.', [], ['Retry-After' => (string) $retry]);
    }

    private function mfaFailed(User $user, string $limiterKey, ?string $ip, ?string $userAgent): never
    {
        RateLimiter::hit($limiterKey, (int) config('sewaka.auth.lockout.decay_seconds', 900));
        $this->events->record('mfa_failed', $user->getKey(), null, $ip, $userAgent);

        throw new ProblemException(422, 'mfa_invalid_code', 'Kode salah', 'Kode autentikator atau kode pemulihan salah.');
    }

    /** TOTP atau kode pemulihan (sekali pakai). */
    private function checkCode(User $user, string $code): bool
    {
        $code = strtoupper(trim($code));
        if ($user->mfa_secret !== null && preg_match('/^\d{6}$/', $code) === 1) {
            return Totp::verify($user->mfa_secret, $code);
        }

        $hashes = $user->mfa_recovery_codes ?? [];
        $hash = hash('sha256', $code);
        foreach ($hashes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['mfa_recovery_codes' => array_values($hashes)])->save();
                $this->audit->record('core.user.mfa_recovery_used', ['remaining' => ['from' => null, 'to' => count($hashes)]], [
                    'hotel_id' => $user->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(),
                ]);

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function confirmMfa(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < (int) config('sewaka.auth.recovery_codes', 10); $i++) {
            $codes[] = strtoupper(Str::random(5).'-'.Str::random(5));
        }
        $user->forceFill([
            'mfa_confirmed_at' => now('UTC'),
            'mfa_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes),
        ])->save();
        $this->audit->record('core.user.mfa_enabled', null, ['hotel_id' => $user->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey()]);

        return $codes;
    }

    private function markStepUp(User $user): void
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->forceFill(['mfa_verified_at' => now('UTC')])->save();
        } elseif (request()->hasSession()) {
            request()->session()->put('sewaka.mfa_verified_at', now('UTC')->toIso8601String());
        }
    }

    private function mfaToken(User $user, string $purpose, ?string $deviceId, ?string $deviceName): string
    {
        return Crypt::encryptString(json_encode([
            'uid' => $user->getKey(), 'purpose' => $purpose, 'device' => $deviceId, 'name' => $deviceName,
            'exp' => now()->addSeconds((int) config('sewaka.auth.mfa_token_ttl_seconds', 300))->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{uid: string, purpose: string, device: ?string, name: ?string, exp: int} */
    private function readMfaToken(string $token): array
    {
        try {
            $claims = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $claims = null;
        }
        if (! is_array($claims) || ! isset($claims['uid'], $claims['purpose'], $claims['exp']) || $claims['exp'] < now()->getTimestamp()) {
            throw new ProblemException(401, 'unauthenticated', 'Sesi login tidak berlaku', 'Langkah verifikasi sudah kedaluwarsa. Silakan login ulang.');
        }

        return $claims;
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('sewaka-dummy-password');
    }
}
