<?php

namespace Sewaka\Core\Identity;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Access\AccessVersion;
use Sewaka\Core\Approval\DatabaseApprovalService;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Identity\Mail\InvitationMail;
use Sewaka\Core\Support\CoreEvent;
use Sewaka\Core\Support\Http\ProblemException;

/**
 * Siklus hidup akun (§9, §11.3): undang → aktif → suspend/aktif kembali → cabut.
 *
 * Suspend dan cabut berlaku seketika: semua token API dan sesi web dihapus,
 * versi akses dinaikkan (cache izin lama tidak terpakai), dan modul lain diberi
 * tahu lewat event UserAccessRevoked agar memutus sesi mereka sendiri.
 */
class IdentityService
{
    /** Transisi status yang sah. */
    public const TRANSITIONS = [
        'invited' => ['revoked'],
        'active' => ['suspended', 'revoked'],
        'suspended' => ['active', 'revoked'],
        'revoked' => [],
    ];

    public function __construct(
        private AccessCenter $access,
        private AccessVersion $versions,
        private AuditLogger $audit,
        private OutboxPublisher $outbox,
        private DatabaseApprovalService $approvals,
        private PasswordPolicy $passwords,
    ) {}

    // ================================================================ undangan

    /**
     * Buat akun berstatus invited, penempatan department, peran awal, dan undangan.
     *
     * @param  array{name: string, email?: ?string, username?: ?string, phone?: ?string, employee_external_id?: ?string,
     *     user_type?: string, department_id: string, supervisor_user_id?: ?string, channel?: 'email'|'link',
     *     roles?: list<string|array{role: string, department_id?: ?string, valid_until?: ?string}>, reason?: ?string}  $data
     * @return array{user_id: string, invitation_id: string, channel: string, expires_at: string, url: ?string}
     */
    public function invite(string $hotelId, array $data, ?User $by): array
    {
        $data = $this->validate($data, [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'required_if:channel,email', 'email', 'max:190'],
            'username' => ['nullable', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/'],
            'phone' => ['nullable', 'string', 'max:30'],
            'employee_external_id' => ['nullable', 'string', 'max:64'],
            'user_type' => ['nullable', 'in:employee,contractor'],
            'department_id' => ['required', 'string'],
            'supervisor_user_id' => ['nullable', 'string'],
            'channel' => ['nullable', 'in:email,link'],
            'roles' => ['nullable', 'array', 'max:20'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $channel = $data['channel'] ?? 'email';
        $email = isset($data['email']) ? mb_strtolower(trim($data['email'])) : null;

        if (! DB::table('departments')->where(['id' => $data['department_id'], 'hotel_id' => $hotelId])->exists()) {
            throw $this->invalid('department_id', 'Department tidak ditemukan di hotel ini.');
        }
        if (isset($data['supervisor_user_id']) && ! $this->belongsToHotel($data['supervisor_user_id'], $hotelId)) {
            throw $this->invalid('supervisor_user_id', 'Atasan tidak ditemukan di hotel ini.');
        }
        if ($email !== null && DB::table('users')->where('email', $email)->exists()) {
            throw new ProblemException(409, 'user_exists', 'Pengguna sudah ada', 'Email ini sudah terdaftar.');
        }
        if (isset($data['username']) && DB::table('users')->where('username', $data['username'])->exists()) {
            throw new ProblemException(409, 'user_exists', 'Pengguna sudah ada', 'Nama pengguna ini sudah dipakai.');
        }
        if (isset($data['employee_external_id']) && DB::table('users')->where(['hotel_id' => $hotelId, 'employee_external_id' => $data['employee_external_id']])->exists()) {
            throw new ProblemException(409, 'user_exists', 'Pengguna sudah ada', 'Nomor karyawan ini sudah terdaftar di hotel ini.');
        }

        $byId = $by?->getKey();
        $token = Str::random(48);

        $result = DB::transaction(function () use ($hotelId, $data, $email, $channel, $byId, $token) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'], 'email' => $email, 'username' => $data['username'] ?? null, 'phone' => $data['phone'] ?? null,
                'employee_external_id' => $data['employee_external_id'] ?? null, 'user_type' => $data['user_type'] ?? 'employee',
                'hotel_id' => $hotelId, 'status' => 'invited', 'status_changed_at' => now('UTC'), 'created_by' => $byId, 'updated_by' => $byId,
            ])->save();

            $now = $this->now();
            DB::table('user_assignments')->insert([
                'id' => (string) Str::ulid(), 'hotel_id' => $hotelId, 'user_id' => $user->getKey(), 'department_id' => $data['department_id'],
                'supervisor_user_id' => $data['supervisor_user_id'] ?? null, 'is_primary' => true, 'source' => 'manual',
                'valid_from' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $byId,
            ]);

            foreach ($data['roles'] ?? [] as $role) {
                $role = is_string($role) ? ['role' => $role] : $role;
                $this->access->assign($user->getKey(), (string) ($role['role'] ?? ''), $hotelId, [
                    'department_id' => $role['department_id'] ?? null, 'valid_until' => $role['valid_until'] ?? null,
                    'by' => $byId, 'reason' => $data['reason'] ?? 'Peran awal saat undangan.',
                ]);
            }

            $invitation = $this->createInvitation($user->getKey(), $hotelId, $channel, $token, $byId);

            $this->audit->record('core.user.invited', [
                'name' => ['from' => null, 'to' => $user->name], 'username' => ['from' => null, 'to' => $user->username],
                'channel' => ['from' => null, 'to' => $channel], 'department_id' => ['from' => null, 'to' => $data['department_id']],
            ], ['hotel_id' => $hotelId, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(), 'reason' => $data['reason'] ?? null]);
            $this->outbox->publish(new CoreEvent('UserInvited', 'core.user', $user->getKey(), [
                'user_id' => $user->getKey(), 'department_id' => $data['department_id'], 'user_type' => $user->user_type,
            ], $hotelId));

            return ['user' => $user, 'invitation' => $invitation];
        });

        return $this->deliver($result['user'], $hotelId, $channel, $token, $result['invitation']);
    }

    /** Kirim ulang undangan: undangan lama dicabut, token baru dibuat. */
    public function resendInvitation(string $userId, string $hotelId, ?User $by, ?string $channel = null): array
    {
        $user = $this->userInHotel($userId, $hotelId);
        if ($user->status !== 'invited') {
            throw new ProblemException(409, 'invalid_transition', 'Undangan tidak bisa dikirim', 'Pengguna ini sudah aktif atau tidak lagi berstatus diundang.');
        }
        $channel ??= $user->email !== null ? 'email' : 'link';
        if ($channel === 'email' && $user->email === null) {
            throw $this->invalid('channel', 'Pengguna ini tidak memiliki email; gunakan saluran tautan.');
        }
        $token = Str::random(48);

        $invitation = DB::transaction(function () use ($user, $hotelId, $channel, $token, $by) {
            $this->revokeOpenInvitations($user->getKey());
            $invitation = $this->createInvitation($user->getKey(), $hotelId, $channel, $token, $by?->getKey());
            $this->audit->record('core.user.invitation_resent', ['channel' => ['from' => null, 'to' => $channel]], [
                'hotel_id' => $hotelId, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(),
            ]);

            return $invitation;
        });

        return $this->deliver($user, $hotelId, $channel, $token, $invitation);
    }

    /** Terima undangan dan setel kata sandi. Token hanya bisa dipakai sekali. */
    public function acceptInvitation(string $token, ?string $password, ?string $username = null): User
    {
        $invitation = DB::table('user_invitations')->where('token_hash', hash('sha256', $token))->first();
        if ($invitation === null) {
            throw new ProblemException(404, 'invitation_not_found', 'Undangan tidak ditemukan', 'Tautan undangan tidak valid.');
        }
        if ($invitation->accepted_at !== null || $invitation->revoked_at !== null) {
            throw new ProblemException(410, 'invitation_used', 'Undangan tidak berlaku', 'Tautan undangan sudah dipakai atau dibatalkan.');
        }
        if ($invitation->expires_at <= $this->now()) {
            throw new ProblemException(410, 'invitation_expired', 'Undangan kedaluwarsa', 'Tautan undangan sudah kedaluwarsa. Minta admin mengirim ulang.');
        }
        $this->passwords->assertValid($password);

        return DB::transaction(function () use ($invitation, $password, $username) {
            $user = User::query()->whereKey($invitation->user_id)->lockForUpdate()->firstOrFail();
            if ($user->status !== 'invited') {
                throw new ProblemException(410, 'invitation_used', 'Undangan tidak berlaku', 'Akun ini tidak lagi menunggu aktivasi.');
            }
            if ($username !== null && $user->username === null) {
                $this->validate(['username' => $username], ['username' => ['string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', 'unique:users,username']]);
                $user->username = $username;
            }

            $now = now('UTC');
            $user->forceFill([
                'password' => $password, 'status' => 'active', 'status_changed_at' => $now, 'password_changed_at' => $now,
                'email_verified_at' => $invitation->channel === 'email' ? $now : $user->email_verified_at,
                'version' => $user->version + 1,
            ])->save();
            DB::table('user_invitations')->where('id', $invitation->id)->update(['accepted_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->versions->bumpUser($user->getKey());

            $this->audit->record('core.user.activated', ['status' => ['from' => 'invited', 'to' => 'active']], [
                'hotel_id' => $invitation->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(),
            ]);
            $this->outbox->publish(new CoreEvent('UserActivated', 'core.user', $user->getKey(), ['user_id' => $user->getKey()], $invitation->hotel_id));

            return $user;
        });
    }

    // ================================================================ status

    /**
     * Ubah status akun. Suspend/cabut mematikan semua sesi dan token seketika.
     * Cabut juga mencabut semua penugasan peran, undangan, dan permintaan persetujuan yang masih menunggu.
     */
    public function changeStatus(string $userId, string $hotelId, string $status, string $reason, ?User $by, ?int $expectedVersion = null): User
    {
        if (trim($reason) === '') {
            throw $this->invalid('reason', 'Alasan wajib diisi.');
        }
        if (! array_key_exists($status, self::TRANSITIONS)) {
            throw $this->invalid('status', 'Status tujuan tidak dikenal.');
        }
        if ($by !== null && $by->getKey() === $userId) {
            throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', 'Anda tidak dapat mengubah status akun sendiri.');
        }
        $this->userInHotel($userId, $hotelId);

        return DB::transaction(function () use ($userId, $hotelId, $status, $reason, $by, $expectedVersion) {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && $expectedVersion !== (int) $user->version) {
                throw new ProblemException(409, 'version_conflict', 'Data sudah berubah', 'Data pengguna sudah diubah orang lain. Muat ulang lalu coba lagi.', ['current_version' => (int) $user->version]);
            }
            $from = $user->status;
            if (! in_array($status, self::TRANSITIONS[$from] ?? [], true)) {
                throw new ProblemException(409, 'invalid_transition', 'Perubahan status tidak sah', "Status '{$from}' tidak dapat diubah menjadi '{$status}'.");
            }

            $now = now('UTC');
            $user->forceFill([
                'status' => $status, 'status_reason' => $reason, 'status_changed_at' => $now,
                'revoked_at' => $status === 'revoked' ? $now : $user->revoked_at,
                'failed_login_count' => 0, 'locked_until' => null,
                'version' => $user->version + 1, 'updated_by' => $by?->getKey(),
            ])->save();

            if ($status !== 'active') {
                $this->killSessions($userId);
            }
            if ($status === 'revoked') {
                $this->revokeEverything($user, $by, $reason);
            }
            $this->versions->bumpUser($userId);

            $this->audit->record('core.user.status_changed', ['status' => ['from' => $from, 'to' => $status]], [
                'hotel_id' => $hotelId, 'subject_type' => 'core.user', 'subject_id' => $userId, 'reason' => $reason,
            ]);
            $event = ['suspended' => 'UserSuspended', 'active' => 'UserReactivated', 'revoked' => 'UserRevoked'][$status];
            $this->outbox->publish(new CoreEvent($event, 'core.user', $userId, ['user_id' => $userId, 'from' => $from, 'reason' => $reason], $hotelId));
            if ($status !== 'active') {
                $this->outbox->publish(new CoreEvent('UserAccessRevoked', 'core.user', $userId, [
                    'user_id' => $userId, 'scope' => 'all', 'reason_code' => $status, 'effective_at' => $now->toIso8601String(),
                ], $hotelId));
            }

            return $user;
        });
    }

    /** Hapus MFA pengguna lain (mis. ponsel hilang). Login berikutnya wajib mendaftar ulang bila MFA diwajibkan. */
    public function resetMfa(string $userId, string $hotelId, string $reason, ?User $by): void
    {
        if (trim($reason) === '') {
            throw $this->invalid('reason', 'Alasan wajib diisi.');
        }
        if ($by !== null && $by->getKey() === $userId) {
            throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', 'Reset MFA akun sendiri tidak diizinkan; minta admin lain.');
        }
        $user = $this->userInHotel($userId, $hotelId);

        DB::transaction(function () use ($user, $hotelId, $reason) {
            $user->forceFill(['mfa_secret' => null, 'mfa_confirmed_at' => null, 'mfa_recovery_codes' => null, 'version' => $user->version + 1])->save();
            $this->killSessions($user->getKey());
            $this->audit->record('core.user.mfa_reset', null, ['hotel_id' => $hotelId, 'subject_type' => 'core.user', 'subject_id' => $user->getKey(), 'reason' => $reason]);
        });
    }

    // ================================================================ baca

    /** Pengguna yang ditempatkan atau bertugas di hotel ini. */
    public function userInHotel(string $userId, string $hotelId): User
    {
        if (! $this->belongsToHotel($userId, $hotelId)) {
            throw new ProblemException(404, 'not_found', 'Tidak ditemukan', 'Pengguna tidak ditemukan di hotel ini.');
        }

        return User::query()->findOrFail($userId);
    }

    /** Department penempatan utama pengguna di hotel ini (untuk cakupan izin core.user.*). */
    public function primaryDepartment(string $userId, string $hotelId): ?string
    {
        return DB::table('user_assignments')->where(['user_id' => $userId, 'hotel_id' => $hotelId])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $this->now()))
            ->orderByDesc('is_primary')->value('department_id');
    }

    public function belongsToHotel(string $userId, string $hotelId): bool
    {
        return DB::table('users')->where(['id' => $userId, 'hotel_id' => $hotelId])->exists()
            || DB::table('user_assignments')->where(['user_id' => $userId, 'hotel_id' => $hotelId])->exists()
            || DB::table('user_role_scopes')->where(['user_id' => $userId, 'hotel_id' => $hotelId])->exists();
    }

    // ================================================================ internal

    /** Hapus semua token API dan sesi web pengguna. */
    public function killSessions(string $userId): void
    {
        DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->where('tokenable_id', $userId)->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();
    }

    private function revokeEverything(User $user, ?User $by, string $reason): void
    {
        $userId = $user->getKey();
        foreach (DB::table('user_role_scopes')->where('user_id', $userId)->whereIn('status', ['active', 'pending_approval', 'dormant'])->pluck('id') as $id) {
            $this->access->revoke($id, $by?->getKey(), $reason, 'user_revoked');
        }
        $this->revokeOpenInvitations($userId);
        DB::table('user_assignments')->where('user_id', $userId)->whereNull('valid_until')->update(['valid_until' => $this->now(), 'updated_at' => $this->now()]);
        $this->approvals->cancelPendingForUser($userId, 'Pengaju dicabut aksesnya: '.$reason);
    }

    private function createInvitation(string $userId, string $hotelId, string $channel, string $token, ?string $byId): object
    {
        $now = $this->now();
        $row = [
            'id' => (string) Str::ulid(), 'hotel_id' => $hotelId, 'user_id' => $userId, 'token_hash' => hash('sha256', $token),
            'channel' => $channel,
            'expires_at' => now('UTC')->addHours((int) config('sewaka.auth.invitation_ttl_hours', 72))->format('Y-m-d H:i:s.u'),
            'invited_by' => $byId ?? 'system', 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('user_invitations')->insert($row);

        return (object) $row;
    }

    private function revokeOpenInvitations(string $userId): void
    {
        DB::table('user_invitations')->where('user_id', $userId)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    /** Kirim email setelah transaksi selesai; saluran 'link' mengembalikan URL sekali saja. */
    private function deliver(User $user, string $hotelId, string $channel, string $token, object $invitation): array
    {
        $url = str_replace('{token}', $token, (string) config('sewaka.auth.invitation_url', rtrim((string) config('app.url'), '/').'/aktivasi/{token}'));
        $expires = CarbonImmutable::parse($invitation->expires_at, 'UTC');

        if ($channel === 'email') {
            $hotel = DB::table('hotels')->where('id', $hotelId)->first(['name', 'timezone']);
            Mail::to($user->email)->send(new InvitationMail(
                $user->name, (string) $hotel->name, $url,
                $expires->setTimezone($hotel->timezone ?: 'UTC')->translatedFormat('j F Y H:i'),
            ));
        }

        return [
            'user_id' => $user->getKey(), 'invitation_id' => $invitation->id, 'channel' => $channel,
            'expires_at' => $expires->toIso8601String(), 'url' => $channel === 'link' ? $url : null,
        ];
    }

    private function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw new ProblemException(422, 'validation_failed', 'Data tidak valid', $validator->errors()->first(), ['errors' => $validator->errors()->toArray()]);
        }

        return array_merge($data, $validator->validated());
    }

    private function invalid(string $field, string $message): ProblemException
    {
        return new ProblemException(422, 'validation_failed', 'Data tidak valid', $message, ['errors' => [$field => [$message]]]);
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
