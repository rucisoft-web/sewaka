<?php

namespace Sewaka\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Approval\ApprovalIntent;
use Sewaka\Core\Contracts\Approval\ApprovalService;
use Sewaka\Core\Identity\Mail\InvitationMail;
use Sewaka\Core\Support\Totp;
use Sewaka\Core\Tests\TestCase;

class IdentityTest extends TestCase
{
    private const PASSWORD = 'KataSandiKuat2026';

    private AccessCenter $access;

    private string $hotel;

    private string $fo;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(AddonManager::class)->scan();
        $this->access = $this->app->make(AccessCenter::class);
        $this->hotel = $this->makeHotel('JKT')->getKey();
        $this->fo = $this->department('FO');
        $this->admin = $this->staff('SYS_ADMIN', mfa: true);
    }

    // ================================================================ alat bantu

    private function department(string $code): string
    {
        $id = (string) Str::ulid();
        DB::table('departments')->insert([
            'id' => $id, 'hotel_id' => $this->hotel, 'parent_id' => null, 'code' => $code, 'name' => $code,
            'path' => '/'.$id.'/', 'depth' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function staff(?string $job, bool $mfa = false): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD, 'hotel_id' => $this->hotel]);
        if ($mfa) {
            $user->forceFill(['mfa_secret' => Totp::generateSecret(), 'mfa_confirmed_at' => now()])->save();
        }
        if ($job !== null) {
            $this->access->assign($user->id, $job, $this->hotel);
        }

        return $user->fresh();
    }

    /** Request API dengan guard yang dilupakan, seperti request baru di produksi. */
    private function api(string $method, string $uri, array $data = [], ?string $token = null, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers = array_merge(['Accept' => 'application/json'], $headers);
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->json($method, '/api/v1/'.ltrim($uri, '/'), $data, $headers);
    }

    private function hotelHeaders(bool $idempotent = true): array
    {
        return ['X-Hotel-Id' => $this->hotel] + ($idempotent ? ['X-Idempotency-Key' => 'k-'.Str::random(16)] : []);
    }

    /** Login lengkap (termasuk MFA bila aktif); token hasil MFA langsung berstatus step-up. */
    private function loginToken(User $user): string
    {
        $res = $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->assertOk();
        if ($res->json('status') === 'mfa_required') {
            $res = $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $res->json('mfa_token'), 'code' => Totp::code($user->fresh()->mfa_secret)])->assertOk();
        }
        $this->assertSame('ok', $res->json('status'));

        return $res->json('token');
    }

    private function invite(array $data, ?string $token = null): TestResponse
    {
        return $this->api('POST', 'users/invitations', $data + ['department_id' => $this->fo], $token ?? $this->loginToken($this->admin), $this->hotelHeaders());
    }

    // ================================================================ undangan

    public function test_undangan_lewat_tautan_lalu_aktivasi_dan_login(): void
    {
        $res = $this->invite(['name' => 'Budi', 'email' => 'budi@hotel.id', 'channel' => 'link', 'roles' => ['EMPLOYEE']])->assertCreated();
        $userId = $res->json('user_id');
        $token = Str::afterLast($res->json('url'), '/');

        $budi = User::query()->find($userId);
        $this->assertSame('invited', $budi->status);
        $this->assertNull($budi->password);
        $this->assertSame($this->fo, DB::table('user_assignments')->where('user_id', $userId)->value('department_id'));
        $this->assertFalse($this->app->make(RbacAuthorizer::class)->canAccessHotel($budi, $this->hotel), 'belum aktif');
        $this->assertTrue(DB::table('audit_logs')->where(['action' => 'core.user.invited', 'subject_id' => $userId])->exists());
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.UserInvited')->exists());

        // kata sandi lemah ditolak dengan pesan berbahasa Indonesia
        $weak = $this->api('POST', "invitations/{$token}/accept", ['password' => 'pendek'])->assertStatus(422);
        $this->assertSame('validation_failed', $weak->json('code'));
        $this->assertStringContainsString('minimal 12 karakter', $weak->json('detail'));

        $this->api('POST', "invitations/{$token}/accept", ['password' => self::PASSWORD])->assertOk()->assertJsonPath('user.status', 'active');
        $this->api('POST', "invitations/{$token}/accept", ['password' => self::PASSWORD])->assertStatus(410)->assertJsonPath('code', 'invitation_used');

        // EMPLOYEE tidak memegang izin berisiko tinggi → langsung dapat token tanpa MFA
        $login = $this->api('POST', 'auth/login', ['login' => 'BUDI@hotel.id', 'password' => self::PASSWORD])->assertOk();
        $this->assertSame('ok', $login->json('status'));
        $this->assertSame([$this->hotel], array_column($login->json('user.hotels'), 'id'));
        $this->assertTrue(password_get_info(User::query()->find($userId)->password)['algoName'] !== 'unknown');

        $this->api('GET', 'me', [], $login->json('token'))->assertOk()->assertJsonPath('name', 'Budi')->assertJsonPath('mfa_required', false);
        $this->api('GET', 'me/access?hotel_id='.$this->hotel, [], $login->json('token'))->assertOk()->assertJsonPath('modules.core.level', 'CORE: Pegawai');
    }

    public function test_undangan_email_validasi_dan_izin(): void
    {
        Mail::fake();
        $token = $this->loginToken($this->admin);

        $this->invite(['name' => 'Sari', 'email' => 'sari@hotel.id'], $token)->assertCreated()->assertJsonPath('url', null);
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $m) => $m->hasTo('sari@hotel.id') && str_contains($m->url, '/aktivasi/'));

        $this->invite(['name' => 'Sari 2', 'email' => 'SARI@hotel.id'], $token)->assertStatus(409)->assertJsonPath('code', 'user_exists');
        $this->invite(['name' => 'Tanpa Email', 'channel' => 'email'], $token)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $this->invite(['name' => 'X', 'email' => 'x@hotel.id', 'department_id' => (string) Str::ulid()], $token)->assertStatus(422);

        // tanpa X-Idempotency-Key ditolak
        $this->api('POST', 'users/invitations', ['name' => 'Y', 'email' => 'y@hotel.id', 'department_id' => $this->fo], $token, $this->hotelHeaders(false))
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');

        // kasir tidak punya core.user.invite
        $cashier = $this->staff('CASHIER');
        $this->invite(['name' => 'Z', 'email' => 'z@hotel.id'], $this->loginToken($cashier))->assertStatus(403)->assertJsonPath('code', 'forbidden');

        // kirim ulang: undangan lama dicabut
        $sari = User::query()->where('email', 'sari@hotel.id')->first();
        $this->api('POST', "users/{$sari->id}/invitations/resend", ['channel' => 'link'], $token, $this->hotelHeaders())->assertOk();
        $this->assertSame(1, DB::table('user_invitations')->where('user_id', $sari->id)->whereNull('revoked_at')->count());
        $this->assertSame(1, DB::table('user_invitations')->where('user_id', $sari->id)->whereNotNull('revoked_at')->count());
    }

    public function test_undangan_kedaluwarsa(): void
    {
        $res = $this->invite(['name' => 'Lama', 'channel' => 'link', 'username' => 'lama'])->assertCreated();
        $token = Str::afterLast($res->json('url'), '/');
        $this->travel(73)->hours();

        $this->api('POST', "invitations/{$token}/accept", ['password' => self::PASSWORD])->assertStatus(410)->assertJsonPath('code', 'invitation_expired');
        $this->api('POST', 'invitations/'.Str::random(48).'/accept', ['password' => self::PASSWORD])->assertNotFound();
    }

    // ================================================================ login

    public function test_login_gagal_generik_dan_penguncian_akun(): void
    {
        $user = $this->staff('EMPLOYEE');

        $unknown = $this->api('POST', 'auth/login', ['login' => 'tidak.ada@hotel.id', 'password' => 'salah'])->assertStatus(401);
        $wrong = $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => 'salah'])->assertStatus(401);
        $this->assertSame($unknown->json('detail'), $wrong->json('detail'), 'pesan tidak membocorkan keberadaan akun');

        for ($i = 0; $i < 3; $i++) {
            $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => 'salah'])->assertStatus(401);
        }
        $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => 'salah'])->assertStatus(423)->assertJsonPath('code', 'account_locked')->assertHeader('Retry-After');
        $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->assertStatus(423);

        $this->assertSame(5, DB::table('auth_events')->where(['user_id' => $user->id, 'event' => 'login_failed'])->count());
        $this->assertTrue(DB::table('auth_events')->where(['user_id' => $user->id, 'event' => 'locked'])->exists());
        $this->assertTrue(DB::table('audit_logs')->where(['action' => 'core.auth.account_locked', 'subject_id' => $user->id])->exists());

        $this->travel(16)->minutes();
        $this->api('POST', 'auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_mfa_wajib_untuk_izin_berisiko_tinggi_dan_kode_pemulihan(): void
    {
        $hrd = $this->staff('HRD'); // memegang core.user.status.change (high)

        $res = $this->api('POST', 'auth/login', ['login' => $hrd->email, 'password' => self::PASSWORD])->assertOk();
        $this->assertSame('mfa_enrollment_required', $res->json('status'));
        $this->assertStringStartsWith('otpauth://totp/', $res->json('otpauth_uri'));
        $this->assertArrayNotHasKey('token', $res->json());

        $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $res->json('mfa_token'), 'code' => '000000'])->assertStatus(422)->assertJsonPath('code', 'mfa_invalid_code');
        $this->api('POST', 'auth/mfa/verify', ['mfa_token' => 'palsu', 'code' => '000000'])->assertStatus(401);

        $ok = $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $res->json('mfa_token'), 'code' => Totp::code($res->json('secret'))])->assertOk();
        $this->assertSame('ok', $ok->json('status'));
        $this->assertCount(10, $ok->json('recovery_codes'));
        $this->assertTrue($hrd->fresh()->hasMfa());

        // login berikutnya: mfa_required, kode pemulihan hanya berlaku sekali
        $code = $ok->json('recovery_codes.0');
        $next = $this->api('POST', 'auth/login', ['login' => $hrd->email, 'password' => self::PASSWORD])->assertOk()->assertJsonPath('status', 'mfa_required');
        $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $next->json('mfa_token'), 'code' => $code])->assertOk()->assertJsonPath('status', 'ok');
        $again = $this->api('POST', 'auth/login', ['login' => $hrd->email, 'password' => self::PASSWORD])->assertOk();
        $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $again->json('mfa_token'), 'code' => $code])->assertStatus(422);

        // token MFA kedaluwarsa setelah 5 menit
        $this->travel(6)->minutes();
        $this->api('POST', 'auth/mfa/verify', ['mfa_token' => $again->json('mfa_token'), 'code' => Totp::code($hrd->fresh()->mfa_secret)])->assertStatus(401);

        // MFA wajib tidak bisa dimatikan sendiri
        $token = $this->loginToken($hrd);
        $this->api('DELETE', 'me/mfa', ['code' => Totp::code($hrd->fresh()->mfa_secret)], $token)->assertStatus(409)->assertJsonPath('code', 'mfa_required');
    }

    public function test_pasang_mfa_dari_profil_dan_kelola_perangkat(): void
    {
        $user = $this->staff('EMPLOYEE');
        $first = $this->loginToken($user);
        $second = $this->loginToken($user);

        $begin = $this->api('POST', 'me/mfa', [], $first)->assertOk();
        $this->api('POST', 'me/mfa/confirm', ['code' => '123456'], $first)->assertStatus(422);
        $codes = $this->api('POST', 'me/mfa/confirm', ['code' => Totp::code($begin->json('secret'))], $first)->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        $this->api('POST', 'me/mfa', [], $first)->assertStatus(409);

        $tokens = $this->api('GET', 'me/tokens', [], $first)->assertOk()->json('data');
        $this->assertCount(2, $tokens);
        $other = collect($tokens)->firstWhere('current', false);
        $this->api('DELETE', 'me/tokens/'.$other['id'], [], $first)->assertOk();
        $this->api('GET', 'me', [], $second)->assertUnauthorized();

        $this->api('POST', 'auth/logout', [], $first)->assertOk();
        $this->api('GET', 'me', [], $first)->assertUnauthorized();

        // MFA tidak wajib → boleh dimatikan dengan kode yang sah
        $token = $this->loginToken($user->fresh());
        $this->api('DELETE', 'me/mfa', ['code' => Totp::code($user->fresh()->mfa_secret)], $token)->assertOk();
        $this->assertFalse($user->fresh()->hasMfa());
    }

    // ================================================================ status

    public function test_suspend_mematikan_token_seketika_dan_butuh_step_up(): void
    {
        $budi = $this->staff('EMPLOYEE');
        $budiToken = $this->loginToken($budi);
        $this->api('GET', 'me', [], $budiToken)->assertOk();

        $adminToken = $this->loginToken($this->admin);
        $url = "users/{$budi->id}/status";

        $this->api('POST', $url, ['status' => 'suspended'], $adminToken, $this->hotelHeaders())->assertStatus(422);
        $this->api('POST', $url, ['status' => 'suspended', 'reason' => 'Investigasi', 'version' => 99], $adminToken, $this->hotelHeaders())
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict');
        $this->api('POST', $url, ['status' => 'suspended', 'reason' => 'Investigasi selisih kas'], $adminToken, $this->hotelHeaders())
            ->assertOk()->assertJsonPath('status', 'suspended');

        $this->api('GET', 'me', [], $budiToken)->assertUnauthorized();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $budi->id)->count());
        $this->assertFalse($this->app->make(RbacAuthorizer::class)->can($budi->fresh(), 'core.self.manage', Scope::hotel($this->hotel)));
        $this->api('POST', 'auth/login', ['login' => $budi->email, 'password' => self::PASSWORD])->assertStatus(403)->assertJsonPath('code', 'account_inactive');
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.UserSuspended')->exists());
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.UserAccessRevoked')->exists());

        // transisi tidak sah dan ubah status diri sendiri
        $this->api('POST', $url, ['status' => 'suspended', 'reason' => 'lagi'], $adminToken, $this->hotelHeaders())->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
        $this->api('POST', "users/{$this->admin->id}/status", ['status' => 'suspended', 'reason' => 'x'], $adminToken, $this->hotelHeaders())->assertStatus(403);

        // step-up kedaluwarsa setelah 15 menit
        $this->travel(16)->minutes();
        $this->api('POST', $url, ['status' => 'active', 'reason' => 'Selesai'], $adminToken, $this->hotelHeaders())->assertStatus(403)->assertJsonPath('code', 'mfa_step_up_required');
        $this->api('POST', 'me/mfa/step-up', ['code' => Totp::code($this->admin->fresh()->mfa_secret)], $adminToken)->assertOk();
        $this->api('POST', $url, ['status' => 'active', 'reason' => 'Selesai'], $adminToken, $this->hotelHeaders())->assertOk()->assertJsonPath('status', 'active');
        $this->api('POST', 'auth/login', ['login' => $budi->email, 'password' => self::PASSWORD])->assertOk();
    }

    public function test_token_milik_akun_nonaktif_ditolak_walau_belum_terhapus(): void
    {
        $budi = $this->staff('EMPLOYEE');
        $token = $this->loginToken($budi);
        DB::table('users')->where('id', $budi->id)->update(['status' => 'suspended']);

        $this->api('GET', 'me', [], $token)->assertUnauthorized();
    }

    public function test_cabut_akses_mencabut_peran_undangan_dan_persetujuan(): void
    {
        $hrd = $this->staff('HRD');
        // permintaan persetujuan yang diajukan HRD masih menunggu
        $outcome = $this->app->make(ApprovalService::class)->request(new ApprovalIntent(
            $this->hotel, 'core.role_assignment', 'core.user_role_scope', (string) Str::ulid(), $hrd->id, ['x' => 1],
        ));
        $this->assertTrue($outcome->isPending());

        $adminToken = $this->loginToken($this->admin);
        $this->api('POST', "users/{$hrd->id}/status", ['status' => 'revoked', 'reason' => 'Resign'], $adminToken, $this->hotelHeaders())->assertOk();

        $this->assertSame(0, DB::table('user_role_scopes')->where(['user_id' => $hrd->id, 'status' => 'active'])->count());
        $this->assertSame('cancelled', DB::table('approval_requests')->where('id', $outcome->requestId)->value('status'));
        $this->assertNotNull($hrd->fresh()->revoked_at);
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.UserRevoked')->exists());

        $this->api('POST', "users/{$hrd->id}/status", ['status' => 'active', 'reason' => 'Kembali'], $adminToken, $this->hotelHeaders())->assertStatus(409);
    }

    public function test_reset_mfa_dan_daftar_pengguna_menyamarkan_pii(): void
    {
        $adminToken = $this->loginToken($this->admin);
        $hrd = $this->staff('HRD', mfa: true);
        $hrd->forceFill(['phone' => '081234567890'])->save();

        $this->api('POST', "users/{$hrd->id}/mfa/reset", ['reason' => 'Ponsel hilang'], $adminToken, $this->hotelHeaders())->assertOk();
        $this->assertFalse($hrd->fresh()->hasMfa());
        $this->assertTrue(DB::table('audit_logs')->where(['action' => 'core.user.mfa_reset', 'subject_id' => $hrd->id])->exists());

        // admin melihat PII; GM hanya melihat versi tersamar
        $full = collect($this->api('GET', 'users', [], $adminToken, $this->hotelHeaders(false))->assertOk()->json('data'))->firstWhere('id', $hrd->id);
        $this->assertSame('081234567890', $full['phone']);

        $gm = $this->staff('GM', mfa: true); // GM memegang izin high → wajib MFA
        $masked = collect($this->api('GET', 'users', [], $this->loginToken($gm), $this->hotelHeaders(false))->assertOk()->json('data'))->firstWhere('id', $hrd->id);
        $this->assertSame('*********890', $masked['phone']);
        $this->assertStringContainsString('*', $masked['email']);

        // pengguna di luar hotel aktif tidak ditemukan
        $other = $this->makeHotel('BDG')->getKey();
        $outsider = User::factory()->create(['hotel_id' => $other]);
        $this->api('POST', "users/{$outsider->id}/status", ['status' => 'suspended', 'reason' => 'x'], $adminToken, $this->hotelHeaders())->assertNotFound();
    }
}
