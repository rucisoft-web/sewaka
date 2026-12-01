<?php

namespace Sewaka\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Approval\ApprovalHandlers;
use Sewaka\Core\Approval\DatabaseApprovalService;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Approval\ApprovalIntent;
use Sewaka\Core\Contracts\Approval\ApprovalService;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Core\Tests\Support\TestApprovalHandler;
use Sewaka\Core\Tests\TestCase;

class ApprovalTest extends TestCase
{
    private AccessCenter $access;

    private DatabaseApprovalService $approvals;

    private string $hotel;

    private User $admin;

    private User $gm;

    private User $gm2;

    protected function setUp(): void
    {
        parent::setUp();
        TestApprovalHandler::$calls = [];
        TestApprovalHandler::$fail = false;

        $this->app->make(AddonManager::class)->scan();
        $this->access = $this->app->make(AccessCenter::class);
        $this->approvals = $this->app->make(ApprovalService::class);
        $this->hotel = $this->makeHotel('JKT')->getKey();

        // penugasan awal dari CLI server (tanpa pengaju pengguna) langsung aktif
        $this->admin = $this->staff('SYS_ADMIN');
        $this->gm = $this->staff('GM');
        $this->gm2 = $this->staff('GM');

        $this->app->make(ApprovalHandlers::class)->register('core.test_void', TestApprovalHandler::class);
    }

    private function staff(?string $job = null): User
    {
        $user = User::factory()->create();
        if ($job !== null) {
            $this->access->assign($user->id, $job, $this->hotel);
        }

        return $user;
    }

    private function can(User $user, string $permission): bool
    {
        return $this->app->make(RbacAuthorizer::class)->can($user, $permission, Scope::hotel($this->hotel));
    }

    private function voidPolicy(?string $threshold = null, int $required = 1, ?string $hotelId = null, string $checker = 'core.role.assign.approve'): void
    {
        DB::table('approval_policies')->insert([
            'id' => (string) Str::ulid(), 'hotel_id' => $hotelId, 'action_code' => 'core.test_void', 'checker_permission' => $checker,
            'required_approvals' => $required, 'threshold_amount' => $threshold, 'expires_after_minutes' => 60,
            'status' => 'active', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function voidIntent(string $amount, ?User $maker = null): ApprovalIntent
    {
        return new ApprovalIntent($this->hotel, 'core.test_void', 'core.test_order', 'ORD-1', ($maker ?? $this->admin)->id, ['order' => 'ORD-1', 'amount' => $amount], amount: $amount, currency: 'IDR', reason: 'Salah input');
    }

    public function test_high_risk_assignment_waits_for_a_second_person(): void
    {
        $hrd = $this->staff();
        $id = $this->access->assign($hrd->id, 'HRD', $this->hotel, ['by' => $this->admin->id, 'reason' => 'Staf HRD baru']);

        $row = DB::table('user_role_scopes')->where('id', $id)->first();
        $this->assertSame('pending_approval', $row->status);
        $this->assertNotNull($row->approval_request_id);
        $this->assertFalse($this->can($hrd, 'core.user.invite'), 'belum berlaku sebelum disetujui');

        $request = $this->approvals->find($row->approval_request_id);
        $this->assertSame('HRD', $request['payload']['role_code']);
        $this->assertSame('core.role.assign.approve', $request['checker_permission']);
        $this->assertSame(1, count($this->approvals->pendingFor($this->gm->id, $this->hotel)));
        $this->assertSame([], $this->approvals->pendingFor($this->admin->id, $this->hotel), 'pengaju tidak melihat permintaannya di antrean');

        foreach ([[$this->admin, 'checker_is_maker'], [$hrd, 'checker_is_beneficiary'], [$this->staff('EMPLOYEE'), 'forbidden']] as [$who, $code]) {
            try {
                $this->approvals->approve($who, $request['id'], $request['payload_hash']);
                $this->fail("Seharusnya ditolak: {$code}");
            } catch (ProblemException $e) {
                $this->assertSame($code, $e->problemCode);
            }
        }

        try {
            $this->approvals->approve($this->gm, $request['id'], str_repeat('a', 64));
            $this->fail('Hash berbeda harus ditolak.');
        } catch (ProblemException $e) {
            $this->assertSame('approval_payload_changed', $e->problemCode);
        }

        $outcome = $this->approvals->approve($this->gm, $request['id'], $request['payload_hash'], 'Sesuai SK');
        $this->assertTrue($outcome->isExecuted());
        $this->assertSame('active', DB::table('user_role_scopes')->where('id', $id)->value('status'));
        $this->assertTrue($this->can($hrd, 'core.user.invite'));

        $this->assertSame($request['id'], DB::table('audit_logs')->where('action', 'core.access.granted')->orderByDesc('id')->value('approval_request_id'));
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.ApprovalRequested')->exists());
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.ApprovalDecided')->exists());

        $this->expectException(ProblemException::class);
        $this->approvals->approve($this->gm2, $request['id'], $request['payload_hash']);
    }

    public function test_low_risk_assignment_by_a_user_is_immediate(): void
    {
        $staff = $this->staff();
        $id = $this->access->assign($staff->id, 'EMPLOYEE', $this->hotel, ['by' => $this->admin->id]);

        $this->assertSame('active', DB::table('user_role_scopes')->where('id', $id)->value('status'));
        $this->assertFalse(DB::table('approval_requests')->exists());
    }

    public function test_reject_cancel_and_expiry_close_the_pending_assignment(): void
    {
        $a = $this->access->assign($this->staff()->id, 'HRD', $this->hotel, ['by' => $this->admin->id]);
        $b = $this->access->assign($this->staff()->id, 'HRD', $this->hotel, ['by' => $this->admin->id]);
        $c = $this->access->assign($this->staff()->id, 'HRD', $this->hotel, ['by' => $this->admin->id]);
        $req = fn ($id) => DB::table('user_role_scopes')->where('id', $id)->value('approval_request_id');

        try {
            $this->approvals->reject($this->gm, $req($a), '  ');
            $this->fail('Alasan penolakan wajib.');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertSame('rejected', $this->approvals->reject($this->gm, $req($a), 'Belum ada SK')->status);
        $this->assertSame('rejected', DB::table('user_role_scopes')->where('id', $a)->value('status'));

        try {
            $this->approvals->cancel($this->gm, $req($b));
            $this->fail('Hanya pengaju yang boleh membatalkan.');
        } catch (ProblemException $e) {
            $this->assertSame(403, $e->status);
        }
        $this->approvals->cancel($this->admin, $req($b), 'Salah orang');
        $this->assertSame('rejected', DB::table('user_role_scopes')->where('id', $b)->value('status'));

        $this->travel(3 * 24 + 1)->hours();
        $this->assertSame(1, $this->approvals->expireDue());
        $this->assertSame('expired', DB::table('approval_requests')->where('id', $req($c))->value('status'));
        $this->assertSame('expired', DB::table('user_role_scopes')->where('id', $c)->value('status'));

        foreach (['core.approval.rejected', 'core.approval.cancelled', 'core.approval.expired'] as $action) {
            $this->assertTrue(DB::table('audit_logs')->where('action', $action)->exists(), $action);
        }
    }

    public function test_threshold_decides_whether_approval_is_needed(): void
    {
        $this->voidPolicy(threshold: '1000000');

        $small = $this->approvals->request($this->voidIntent('500000'));
        $this->assertTrue($small->isExecuted());
        $this->assertNull($small->requestId);
        $this->assertSame('execute', TestApprovalHandler::$calls[0]['event']);
        $this->assertSame($this->hotel, TestApprovalHandler::$calls[0]['hotel'], 'handler berjalan di konteks hotel');
        $this->assertTrue(DB::table('audit_logs')->where('action', 'core.approval.not_required')->exists());

        $big = $this->approvals->request($this->voidIntent('1000000.00'));
        $this->assertTrue($big->isPending());
        $this->assertCount(1, TestApprovalHandler::$calls);
    }

    public function test_multiple_approvals_and_one_vote_per_person(): void
    {
        $this->voidPolicy(required: 2);
        $id = $this->approvals->request($this->voidIntent('250000'))->requestId;
        $hash = $this->approvals->find($id)['payload_hash'];

        $this->assertTrue($this->approvals->approve($this->gm, $id, $hash)->isPending());
        try {
            $this->approvals->approve($this->gm, $id, $hash);
            $this->fail('Satu orang satu suara.');
        } catch (ProblemException $e) {
            $this->assertSame('already_decided', $e->problemCode);
        }
        $this->assertSame([], TestApprovalHandler::$calls);

        $this->assertTrue($this->approvals->approve($this->gm2, $id, $hash)->isExecuted());
        $this->assertSame('execute', TestApprovalHandler::$calls[0]['event']);
        $this->assertSame(2, DB::table('approval_decisions')->where('approval_request_id', $id)->count());
    }

    public function test_hotel_policy_overrides_group_policy(): void
    {
        $this->voidPolicy();                                        // grup: selalu perlu persetujuan
        $this->voidPolicy(threshold: '5000000', hotelId: $this->hotel); // hotel ini: hanya di atas 5 juta

        $this->assertTrue($this->approvals->request($this->voidIntent('100000'))->isExecuted());
        $this->assertTrue($this->approvals->request($this->voidIntent('7500000'))->isPending());
    }

    public function test_handler_failure_marks_request_failed(): void
    {
        $this->voidPolicy();
        $id = $this->approvals->request($this->voidIntent('100'))->requestId;
        TestApprovalHandler::$fail = true;

        $outcome = $this->approvals->approve($this->gm, $id, $this->approvals->find($id)['payload_hash']);

        $this->assertSame('failed', $outcome->status);
        $this->assertSame('Order sudah ditutup.', DB::table('approval_requests')->where('id', $id)->value('failure_message'));
        $this->assertTrue(DB::table('approval_decisions')->where('approval_request_id', $id)->exists(), 'keputusan checker tetap tercatat');
    }

    public function test_unknown_action_and_inactive_maker_are_rejected(): void
    {
        try {
            $this->approvals->request(new ApprovalIntent($this->hotel, 'core.tidak_ada', 'x', '1', $this->admin->id, []));
            $this->fail('Aksi tanpa handler harus ditolak.');
        } catch (ProblemException $e) {
            $this->assertSame('approval_handler_missing', $e->problemCode);
        }

        DB::table('users')->where('id', $this->admin->id)->update(['status' => 'suspended']);
        $this->expectException(ProblemException::class);
        $this->approvals->request($this->voidIntent('1'));
    }

    public function test_database_rejects_checker_equal_to_maker_on_mysql(): void
    {
        if (! $this->isMysql()) {
            $this->markTestSkipped('Trigger hanya ada di MySQL.');
        }
        $this->voidPolicy();
        $id = $this->approvals->request($this->voidIntent('1'))->requestId;

        $this->expectException(QueryException::class);
        DB::table('approval_decisions')->insert([
            'id' => (string) Str::ulid(), 'approval_request_id' => $id, 'checker_user_id' => $this->admin->id,
            'decision' => 'approve', 'payload_hash_seen' => str_repeat('0', 64), 'decided_at' => now(),
        ]);
    }

    public function test_decimal_comparison(): void
    {
        $this->assertSame(0, DatabaseApprovalService::compareDecimal('1000000', '1000000.00'));
        $this->assertSame(1, DatabaseApprovalService::compareDecimal('10000000', '9999999.99'));
        $this->assertSame(-1, DatabaseApprovalService::compareDecimal('0.5', '00.51'));
    }

    public function test_artisan_commands(): void
    {
        $hrd = $this->staff();
        $id = $this->access->assign($hrd->id, 'HRD', $this->hotel, ['by' => $this->admin->id]);
        $requestId = DB::table('user_role_scopes')->where('id', $id)->value('approval_request_id');

        $this->artisan('sewaka:approval:list', ['--hotel' => 'JKT', '--checker' => $this->gm->email])->expectsOutputToContain($requestId)->assertSuccessful();
        $this->artisan('sewaka:approval:decide', ['id' => $requestId, 'decision' => 'approve', '--as' => $this->gm->email])
            ->expectsOutputToContain('Status: executed')->assertSuccessful();
        $this->assertTrue($this->can($hrd, 'core.user.invite'));
        $this->artisan('sewaka:approval:expire')->assertSuccessful();
    }
}
