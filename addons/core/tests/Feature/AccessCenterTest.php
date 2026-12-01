<?php

namespace Sewaka\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Access\AccessLevelInstaller;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\Manifest;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Organization\DepartmentDirectory;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Core\Tests\TestCase;

class AccessCenterTest extends TestCase
{
    private AddonManager $addons;

    private AccessCenter $access;

    private RbacAuthorizer $authz;

    private string $hotel;

    private string $fo;

    private string $foDesk;

    private string $hk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addons = $this->app->make(AddonManager::class);
        $this->access = $this->app->make(AccessCenter::class);
        $this->authz = $this->app->make(RbacAuthorizer::class);

        $this->addons->scan();
        $this->installAlpha();
        $this->hotel = $this->makeHotel('JKT')->getKey();
        $this->addons->enableForHotel('alpha', $this->hotel);

        $this->fo = $this->department('FO');
        $this->foDesk = $this->department('FODESK', $this->fo);
        $this->hk = $this->department('HK');
    }

    private function installAlpha(): void
    {
        $op = $this->addons->plan('install', ['alpha']);
        $this->addons->execute($op, $op->plan_hash);
    }

    private function department(string $code, ?string $parent = null): string
    {
        $id = (string) Str::ulid();
        $parentPath = $parent ? DB::table('departments')->where('id', $parent)->value('path') : '/';
        DB::table('departments')->insert([
            'id' => $id, 'hotel_id' => $this->hotel, 'parent_id' => $parent, 'code' => $code, 'name' => $code,
            'path' => $parentPath.$id.'/', 'depth' => substr_count($parentPath, '/') - 1, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function user(): User
    {
        return User::factory()->create();
    }

    private function can(User $user, string $permission, ?string $department = null): bool
    {
        return $this->authz->can($user, $permission, new Scope($this->hotel, null, $department));
    }

    private function applySuggested(): void
    {
        $proposal = $this->access->proposeInitialAccess('alpha');
        $mapping = [];
        foreach ($proposal['rows'] as $row) {
            if ($row['suggested'] !== null) {
                $mapping[$row['code']] = $row['suggested'];
            }
        }
        $this->access->applyInitialAccess('alpha', null, $mapping, 'admin-1');
    }

    public function test_core_permissions_and_job_templates_are_seeded(): void
    {
        $this->assertSame(36, DB::table('permissions')->where('module_code', 'core')->count());
        $this->assertSame(4, DB::table('permissions')->where('module_code', 'alpha')->count());
        $this->assertSame('high', DB::table('permissions')->where('code', 'alpha.item.void.approve')->value('risk_level'));
        $this->assertTrue((bool) DB::table('permissions')->where('code', 'alpha.item.void.approve')->value('delegable'));
        $this->assertSame([10, 20, 30], DB::table('roles')->where(['kind' => 'module_level', 'module_code' => 'alpha'])->orderBy('rank')->pluck('rank')->map(fn ($r) => (int) $r)->all());
        $this->assertTrue(DB::table('roles')->where(['code' => 'GM', 'kind' => 'job', 'is_system' => true])->exists());
        $this->assertSame('critical', DB::table('roles')->where('code', 'core.access_SYS_ADMIN')->value('max_risk_level'));
    }

    public function test_default_deny_and_core_job_permissions(): void
    {
        $gm = $this->user();
        $nobody = $this->user();

        $this->assertFalse($this->can($gm, 'core.audit.view'));
        $this->assertFalse($this->authz->canAccessHotel($gm, $this->hotel));

        $this->access->assign($gm->id, 'GM', $this->hotel);

        $this->assertTrue($this->authz->canAccessHotel($gm, $this->hotel));
        $this->assertFalse($this->authz->canAccessHotel($nobody, $this->hotel));
        $this->assertTrue($this->can($gm, 'core.audit.view'));
        $this->assertTrue($this->can($gm, 'core.audit.view', $this->hk));
        $this->assertFalse($this->can($gm, 'core.module.manage'), 'GM tidak mengelola addon');
        $this->assertFalse($this->can($gm, 'alpha.item.view'), 'modul baru: tidak ada akses sampai wizard diterapkan');
        $this->assertFalse($this->can($gm, 'core.tidak.ada'));

        DB::table('users')->where('id', $gm->id)->update(['status' => 'suspended']);
        $this->assertFalse($this->can($gm, 'core.audit.view'));
        $this->assertFalse($this->authz->canAccessHotel($gm, $this->hotel));
    }

    public function test_initial_access_wizard_grants_levels_with_inheritance(): void
    {
        $gm = $this->user();
        $cashier = $this->user();
        $this->access->assign($gm->id, 'GM', $this->hotel);
        $this->access->assign($cashier->id, 'CASHIER', $this->hotel);

        $proposal = $this->access->proposeInitialAccess('alpha');
        $rows = collect($proposal['rows'])->keyBy('code');
        $this->assertSame('alpha.level_supervisor', $rows['GM']['suggested']);
        $this->assertNull($rows['GM']['current']);
        $this->assertCount(3, $proposal['levels']);

        $this->applySuggested();

        $this->assertTrue($this->can($gm, 'alpha.item.view'), 'level atas mewarisi level bawah');
        $this->assertTrue($this->can($gm, 'alpha.item.void.approve'));
        $this->assertTrue($this->can($cashier, 'alpha.item.create'));
        $this->assertTrue($this->can($cashier, 'alpha.item.view'));
        $this->assertFalse($this->can($cashier, 'alpha.item.void.approve'));

        $matrix = $this->access->matrix($cashier->id, $this->hotel);
        $this->assertSame('Staf', $matrix['alpha']['level']);
        $this->assertSame(['jabatan Kasir'], $matrix['alpha']['sources']);
    }

    public function test_module_must_be_enabled_for_the_hotel(): void
    {
        $gm = $this->user();
        $this->access->assign($gm->id, 'GM', $this->hotel);
        $this->applySuggested();
        $this->assertTrue($this->can($gm, 'alpha.item.view'));

        $this->addons->disableForHotel('alpha', $this->hotel);

        $decision = $this->authz->explain($gm->id, 'alpha.item.view', Scope::hotel($this->hotel));
        $this->assertFalse($decision->allowed);
        $this->assertStringContainsString('tidak aktif', $decision->reasons[0]);
        $this->assertTrue($this->can($gm, 'core.audit.view'));
    }

    public function test_department_scope_includes_child_departments(): void
    {
        $this->applySuggested();
        $cashier = $this->user();
        $this->access->assign($cashier->id, 'CASHIER', $this->hotel, ['department_id' => $this->fo]);

        $this->assertTrue($this->can($cashier, 'alpha.item.create', $this->fo));
        $this->assertTrue($this->can($cashier, 'alpha.item.create', $this->foDesk));
        $this->assertFalse($this->can($cashier, 'alpha.item.create', $this->hk));
        $this->assertFalse($this->can($cashier, 'alpha.item.create'));

        $decision = $this->authz->explain($cashier->id, 'alpha.item.create', Scope::department($this->hotel, $this->hk));
        $this->assertStringContainsString('cakupan lain', $decision->reasons[0]);
    }

    public function test_department_directory_contract(): void
    {
        $dirs = $this->app->make(DepartmentDirectory::class);

        $this->assertSame($this->fo, $dirs->idByCode($this->hotel, 'FO'));
        $this->assertNull($dirs->idByCode($this->hotel, 'XX'));
        $this->assertTrue($dirs->isWithin($this->hotel, $this->foDesk, $this->fo));
        $this->assertFalse($dirs->isWithin($this->hotel, $this->hk, $this->fo));

        // Penugasan berlingkup department tidak mencakup target tingkat hotel; penugasan tanpa department mencakup semuanya.
        $this->applySuggested();
        $fo = $this->user();
        $this->access->assign($fo->id, 'CASHIER', $this->hotel, ['department_id' => $this->fo]);
        $this->assertFalse($this->can($fo, 'alpha.item.view'));
        $this->assertTrue($this->can($fo, 'alpha.item.view', $dirs->idByCode($this->hotel, 'FO')));
    }

    public function test_temporary_override_raises_level_and_expires(): void
    {
        $this->applySuggested();
        $cashier = $this->user();
        $this->access->assign($cashier->id, 'CASHIER', $this->hotel);
        $this->access->assign($cashier->id, 'alpha.level_supervisor', $this->hotel, ['valid_until' => now()->addDays(14), 'reason' => 'Supervisor cuti']);

        $decision = $this->authz->explain($cashier->id, 'alpha.item.void.approve', Scope::hotel($this->hotel));
        $this->assertTrue($decision->allowed);
        $this->assertStringContainsString('override', (string) $decision->via);
        $this->assertCount(1, $this->access->expiring($this->hotel, 30));

        // simulasi pada tanggal sesudah masa berlaku
        $this->assertFalse($this->authz->explain($cashier->id, 'alpha.item.void.approve', Scope::hotel($this->hotel), now()->addDays(15))->allowed);

        $this->travel(15)->days();
        $this->assertSame(1, $this->access->expireDue());
        $this->assertFalse($this->can($cashier, 'alpha.item.void.approve'));
        $this->assertTrue($this->can($cashier, 'alpha.item.create'));
        $this->assertSame('expired', DB::table('user_role_scopes')->where('role_id', DB::table('roles')->where('external_id', 'alpha.level_supervisor')->value('id'))->value('status'));
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.UserAccessRevoked')->exists());
    }

    public function test_cap_override_limits_a_module_without_touching_others(): void
    {
        $this->applySuggested();
        $gm = $this->user();
        $this->access->assign($gm->id, 'GM', $this->hotel);
        $this->access->assign($gm->id, 'alpha.level_view', $this->hotel, ['effect' => 'cap', 'reason' => 'Masa percobaan']);

        $this->assertTrue($this->can($gm, 'alpha.item.view'));
        $this->assertFalse($this->can($gm, 'alpha.item.create'));
        $this->assertFalse($this->can($gm, 'alpha.item.void.approve'));
        $this->assertTrue($this->can($gm, 'core.audit.view'));
        $this->assertTrue($this->access->matrix($gm->id, $this->hotel)['alpha']['capped']);

        $this->expectException(ProblemException::class);
        $this->access->assign($gm->id, 'GM', $this->hotel, ['effect' => 'cap']);
    }

    public function test_segregation_of_duties_rules(): void
    {
        $this->applySuggested();
        DB::table('sod_rules')->insert([
            'id' => (string) Str::ulid(), 'permission_a' => 'alpha.item.void.request', 'permission_b' => 'alpha.item.void.approve',
            'mode' => 'warn', 'status' => 'active', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $cashier = $this->user();
        $this->access->assign($cashier->id, 'CASHIER', $this->hotel);

        try {
            $this->access->assign($cashier->id, 'alpha.level_supervisor', $this->hotel);
            $this->fail('Konflik SoD mode warn wajib beralasan.');
        } catch (ProblemException $e) {
            $this->assertSame('sod_reason_required', $e->problemCode);
        }
        $this->access->assign($cashier->id, 'alpha.level_supervisor', $this->hotel, ['reason' => 'Hotel kecil, hanya satu kasir senior']);
        $this->assertStringContainsString('sod_warnings', (string) DB::table('audit_logs')->where('action', 'core.access.granted')->orderByDesc('id')->value('changes'));

        // Aturan bawaan Core (block): pengelola izin peran tidak boleh juga menyetujui penugasan.
        $admin = $this->user();
        $this->access->assign($admin->id, 'SYS_ADMIN', $this->hotel);
        try {
            $this->access->assign($admin->id, 'GM', $this->hotel);
            $this->fail('Konflik SoD mode block harus ditolak.');
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('sod_violation', $e->problemCode);
        }
    }

    public function test_uninstall_makes_access_dormant_and_restore_brings_it_back(): void
    {
        $this->applySuggested();
        $cashier = $this->user();
        $this->access->assign($cashier->id, 'CASHIER', $this->hotel);
        $this->access->assign($cashier->id, 'alpha.level_supervisor', $this->hotel, ['reason' => 'cuti']);

        $op = $this->addons->plan('uninstall', ['alpha']);
        $this->addons->execute($op, $op->plan_hash);

        $this->assertFalse($this->can($cashier, 'alpha.item.create'));
        $this->assertSame(1, DB::table('role_inclusions')->where(['module_code' => 'alpha', 'dormant' => true, 'parent_role_id' => DB::table('roles')->where('code', 'CASHIER')->value('id')])->count());
        $this->assertSame(1, DB::table('user_role_scopes')->where('status', 'dormant')->count());

        $this->installAlpha();
        $this->addons->enableForHotel('alpha', $this->hotel);
        $this->assertFalse($this->can($cashier, 'alpha.item.create'), 'pasang ulang: aman secara default');
        $this->assertGreaterThan(0, $this->access->proposeInitialAccess('alpha')['dormant']);

        $this->access->restoreModuleAccess('alpha');
        $this->assertTrue($this->can($cashier, 'alpha.item.create'));
        $this->assertTrue($this->can($cashier, 'alpha.item.void.approve'));
    }

    public function test_purge_revokes_module_access(): void
    {
        $this->applySuggested();
        $cashier = $this->user();
        $id = $this->access->assign($cashier->id, 'alpha.level_staff', $this->hotel);

        $op = $this->addons->plan('uninstall', ['alpha'], keepData: false, requestedBy: 'admin-1');
        $op = $this->addons->execute($op, $op->plan_hash);
        $this->addons->approvePurge($op, 'admin-2');

        $this->assertSame('revoked', DB::table('user_role_scopes')->where('id', $id)->value('status'));
        $this->assertFalse(DB::table('role_inclusions')->where('module_code', 'alpha')->exists());
        $this->assertNotNull(DB::table('permissions')->where('code', 'alpha.item.view')->value('deprecated_at'));
    }

    public function test_revocation_takes_effect_immediately_despite_cache(): void
    {
        $gm = $this->user();
        $id = $this->access->assign($gm->id, 'GM', $this->hotel);
        $this->assertTrue($this->can($gm, 'core.audit.view'));

        $this->access->revoke($id, 'admin-1', 'Pindah hotel');

        $this->assertFalse($this->can($gm, 'core.audit.view'));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'core.access.revoked')->exists());
    }

    public function test_job_level_changes_apply_to_everyone_with_that_job(): void
    {
        $users = [$this->user(), $this->user()];
        foreach ($users as $u) {
            $this->access->assign($u->id, 'CASHIER', $this->hotel);
            $this->assertTrue($this->can($u, 'core.self.manage'));
            $this->assertFalse($this->can($u, 'alpha.item.view'));
        }

        $result = $this->access->applyInitialAccess('alpha', null, ['CASHIER' => 'alpha.level_view'], 'admin-1');
        $this->assertSame(['changed' => 1, 'affected_users' => 2, 'high_risk_levels' => []], $result);
        foreach ($users as $u) {
            $this->assertTrue($this->can($u, 'alpha.item.view'));
        }

        $result = $this->access->applyInitialAccess('alpha', null, ['CASHIER' => 'alpha.level_supervisor'], 'admin-1');
        $this->assertSame(['alpha.level_supervisor'], $result['high_risk_levels']);

        $this->access->setJobLevel('CASHIER', null, 'alpha', null, 'admin-1');
        $this->assertFalse($this->can($users[0], 'alpha.item.view'));
    }

    public function test_copy_compare_and_bulk_tools(): void
    {
        $this->applySuggested();
        $sari = $this->user();
        $budi = $this->user();
        $this->access->assign($sari->id, 'CASHIER', $this->hotel, ['department_id' => $this->fo]);
        $this->access->assign($sari->id, 'alpha.level_view', $this->hotel, ['effect' => 'cap']);

        $preview = $this->access->copyAccess($sari->id, $budi->id, $this->hotel);
        $this->assertSame(['akan_ditambah', 'akan_ditambah'], array_column($preview, 'status'));
        $this->assertFalse($this->can($budi, 'alpha.item.view', $this->fo));

        $applied = $this->access->copyAccess($sari->id, $budi->id, $this->hotel, apply: true, by: 'admin-1');
        $this->assertSame(['ditambah', 'ditambah'], array_column($applied, 'status'));
        $this->assertSame(['alpha' => ['a' => 'Lihat', 'b' => 'Lihat', 'same' => true], 'core' => ['a' => 'CORE: Kasir', 'b' => 'CORE: Kasir', 'same' => true]], $this->access->compare($sari->id, $budi->id, $this->hotel));
        $this->assertSame('sudah_ada', $this->access->copyAccess($sari->id, $budi->id, $this->hotel)[0]['status']);

        $others = [$this->user(), $this->user()];
        $result = $this->access->bulkSetLevel(array_map(fn ($u) => $u->id, $others), $this->hotel, 'alpha.level_staff', ['valid_until' => now()->addMonth(), 'reason' => 'event akhir tahun']);
        $this->assertSame(['ok', 'ok'], array_column($result, 'status'));
        $this->assertTrue($this->can($others[1], 'alpha.item.create'));
    }

    public function test_hotel_roles_and_advanced_permission_mode(): void
    {
        $roleId = $this->access->createRole($this->hotel, 'NIGHT_AUDIT', 'Night Auditor', 'custom', ['core.audit.view', 'alpha.item.view']);
        $user = $this->user();
        $this->access->assign($user->id, 'NIGHT_AUDIT', $this->hotel);

        $this->assertTrue($this->can($user, 'alpha.item.view'));
        $this->assertSame('high', DB::table('roles')->where('id', $roleId)->value('max_risk_level'));

        $this->access->setRolePermissions($roleId, $this->hotel, ['alpha.item.view']);
        $this->assertFalse($this->can($user, 'core.audit.view'));
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.RoleDefinitionChanged')->exists());

        $other = $this->makeHotel('BDG')->getKey();
        $this->expectException(ProblemException::class);
        $this->access->assign($user->id, $roleId, $other);
    }

    public function test_installer_rejects_orphan_or_duplicated_permissions(): void
    {
        $dir = sys_get_temp_dir().'/sewaka-'.Str::random(6).'/gamma';
        mkdir($dir.'/data', 0777, true);
        $manifest = Manifest::fromArray(['code' => 'gamma', 'name' => 'G', 'version' => '1.0.0', 'table_prefix' => 'gamma_'], $dir);
        $installer = $this->app->make(AccessLevelInstaller::class);

        file_put_contents($dir.'/data/access_levels.php', '<?php return ["module" => "gamma", "permissions" => ["gamma.x.view" => []], "levels" => ["gamma.level_a" => ["name" => "A", "rank" => 10, "permissions" => ["gamma.y.view"]]]];');
        try {
            $installer->load($manifest);
            $this->fail('Izin yatim harus ditolak.');
        } catch (AddonException $e) {
            $this->assertStringContainsString('yatim', $e->getMessage());
        }

        file_put_contents($dir.'/data/access_levels.php', '<?php return ["module" => "gamma", "levels" => ["gamma.level_a" => ["name" => "A", "rank" => 10, "permissions" => ["gamma.y.view"]], "gamma.level_b" => ["name" => "B", "rank" => 20, "permissions" => ["gamma.y.view"]]]];');
        $this->expectException(AddonException::class);
        $installer->load($manifest);
    }

    public function test_hotel_middleware_and_container_binding_use_rbac(): void
    {
        $this->assertInstanceOf(RbacAuthorizer::class, $this->app->make(Authorizer::class));

        Route::middleware(['api', 'sewaka.hotel'])->prefix('api/v1')->get('_test/me', fn () => ['ok' => true]);
        $user = $this->user();

        $this->actingAs($user)->getJson('/api/v1/_test/me', ['X-Hotel-Id' => $this->hotel])->assertForbidden();
        $this->access->assign($user->id, 'EMPLOYEE', $this->hotel);
        $this->actingAs($user)->getJson('/api/v1/_test/me', ['X-Hotel-Id' => $this->hotel])->assertOk();
    }

    public function test_artisan_commands(): void
    {
        $user = $this->user();
        $this->artisan('sewaka:access:assign', ['user' => $user->email, 'role' => 'CASHIER', '--hotel' => 'JKT', '--department' => 'FO'])->assertSuccessful();
        $this->artisan('sewaka:access:initial', ['module' => 'alpha'])->expectsOutputToContain('Pratinjau')->assertSuccessful();
        $this->artisan('sewaka:access:initial', ['module' => 'alpha', '--suggested' => true, '--apply' => true])->assertSuccessful();

        $this->artisan('sewaka:access:explain', ['user' => $user->email, 'permission' => 'alpha.item.create', '--hotel' => 'JKT', '--department' => 'FODESK'])
            ->expectsOutput('YA')->assertSuccessful();
        $this->artisan('sewaka:access:explain', ['user' => $user->email, 'permission' => 'alpha.item.void.approve', '--hotel' => 'JKT', '--department' => 'FO'])
            ->expectsOutput('TIDAK')->assertFailed();
        $this->artisan('sewaka:access:matrix', ['user' => $user->email, '--hotel' => 'JKT'])->expectsOutputToContain('Staf')->assertSuccessful();
        $this->artisan('sewaka:access:expire')->assertSuccessful();
    }
}
