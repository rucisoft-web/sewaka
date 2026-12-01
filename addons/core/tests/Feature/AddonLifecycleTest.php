<?php

namespace Sewaka\Core\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\InstalledAddons;
use Sewaka\Core\Addons\Models\Module;
use Sewaka\Core\Addons\Models\ModuleOperation;
use Sewaka\Core\Audit\AuditChainVerifier;
use Sewaka\Core\Tests\TestCase;

class AddonLifecycleTest extends TestCase
{
    private AddonManager $addons;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->addons = $this->app->make(AddonManager::class);
        $this->addons->scan();
    }

    private function install(string ...$codes): ModuleOperation
    {
        $op = $this->addons->plan('install', $codes, requestedBy: 'admin-1');

        return $this->addons->execute($op, $op->plan_hash);
    }

    private function state(string $code): string
    {
        return Module::query()->findOrFail($code)->state;
    }

    public function test_scan_registers_addons_and_marks_unresolvable_ones(): void
    {
        $this->assertSame('installed', $this->state('core'));
        $this->assertSame('uninstalled', $this->state('alpha'));
        $this->assertSame('uninstallable', $this->state('broken'));
        $this->assertStringContainsString('missing_addon', (string) Module::query()->find('broken')->state_reason);
        $this->assertSame(['alpha'], DB::table('module_dependencies')->where('module_code', 'beta')->pluck('depends_on')->all());
    }

    public function test_install_pulls_dependencies_and_auto_install_addons(): void
    {
        $op = $this->addons->plan('install', ['beta']);

        $this->assertSame(['alpha', 'beta', 'bridge'], $op->plan['codes']);
        $this->assertSame(['dependensi', 'diminta', 'auto_install'], array_column($op->plan['items'], 'reason'));
        $this->assertSame([], $op->plan['blocked_by']);

        $op = $this->addons->execute($op, $op->plan_hash);

        $this->assertSame('succeeded', $op->status);
        foreach (['alpha', 'beta', 'bridge'] as $code) {
            $this->assertSame('installed', $this->state($code));
            $this->assertSame('1.0.0', Module::query()->find($code)->installed_version);
        }
        $this->assertTrue(Schema::hasTable('alpha_items'));
        $this->assertTrue(Schema::hasTable('beta_entries'));

        // data file + external ID
        $this->assertSame('"on"', DB::table('system_state')->where('key', 'alpha_flag')->value('value'));
        $this->assertTrue(DB::table('module_data')->where(['module_code' => 'alpha', 'external_id' => 'alpha.flag_on'])->exists());
        // hook post_install
        $this->assertTrue(DB::table('alpha_items')->where('name', 'post_install:1.0.0')->exists());
        // jejak audit + event outbox, rantai audit utuh
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'core.module.installed')->count());
        $this->assertSame(3, DB::table('outbox_messages')->where('event_type', 'core.ModuleInstalled')->count());
        $this->assertTrue($this->app->make(AuditChainVerifier::class)->verify(null)['ok']);
        // cache addon terpasang dibangun ulang untuk boot berikutnya
        $cached = array_column($this->app->make(InstalledAddons::class)->load(), 'code');
        $this->assertSame(['alpha', 'beta', 'bridge'], $cached);
    }

    public function test_unresolvable_addon_cannot_be_installed(): void
    {
        $this->expectException(AddonException::class);
        $this->addons->plan('install', ['broken']);
    }

    public function test_stale_plan_is_rejected(): void
    {
        $stale = $this->addons->plan('install', ['beta']);
        $this->install('alpha');

        $this->expectException(AddonException::class);
        $this->expectExceptionMessage('berubah');
        $this->addons->execute($stale->refresh());
    }

    public function test_uninstall_keeping_data_cascades_and_reinstall_reuses_tables(): void
    {
        $this->install('beta');
        DB::table('alpha_items')->insert(['name' => 'catatan penting']);

        $op = $this->addons->plan('uninstall', ['alpha'], keepData: true);
        $this->assertSame('uninstall', $op->type);
        $this->assertSame(['bridge', 'beta', 'alpha'], $op->plan['codes']);
        $this->addons->execute($op, $op->plan_hash);

        foreach (['alpha', 'beta', 'bridge'] as $code) {
            $this->assertSame('uninstalled', $this->state($code));
        }
        // tabel dan isinya tetap ada, data file (record ber-external ID) dibersihkan
        $this->assertTrue(Schema::hasTable('alpha_items'));
        $this->assertTrue((bool) Module::query()->find('alpha')->data_retained);
        $this->assertFalse(DB::table('system_state')->where('key', 'alpha_flag')->exists());
        $this->assertFalse(DB::table('module_data')->where('module_code', 'alpha')->exists());

        $again = $this->addons->plan('install', ['alpha']);
        $this->assertTrue($again->plan['items'][0]['reuses_data']);
        $this->addons->execute($again, $again->plan_hash);

        $this->assertSame('installed', $this->state('alpha'));
        $this->assertTrue(DB::table('alpha_items')->where('name', 'catatan penting')->exists());
        $this->assertTrue(DB::table('system_state')->where('key', 'alpha_flag')->exists());
    }

    public function test_purge_requires_a_second_person_and_archives_before_dropping(): void
    {
        $this->install('alpha');
        DB::table('alpha_items')->insert(['name' => 'arsipkan saya']);

        $op = $this->addons->plan('uninstall', ['alpha'], keepData: false, requestedBy: 'admin-1');
        $this->assertSame('purge', $op->type);
        $this->assertTrue($op->plan['requires_approval']);

        $op = $this->addons->execute($op, $op->plan_hash);
        $this->assertSame('pending_approval', $op->status);
        $this->assertSame('installed', $this->state('alpha'));

        try {
            $this->addons->approvePurge($op, 'admin-1');
            $this->fail('Pengaju tidak boleh menyetujui sendiri.');
        } catch (AddonException $e) {
            $this->assertStringContainsString('orang yang sama', $e->getMessage());
        }

        $op = $this->addons->approvePurge($op->refresh(), 'admin-2');
        $this->assertSame('succeeded', $op->status);

        $module = Module::query()->find('alpha');
        $this->assertSame('uninstalled', $module->state);
        $this->assertNotNull($module->purged_at);
        $this->assertFalse(Schema::hasTable('alpha_items'));
        $this->assertFalse(DB::table('migrations')->where('migration', '2026_12_01_100000_create_alpha_items_table')->exists());

        [$path, $checksum] = explode('#sha256=', (string) $module->archive_ref);
        Storage::disk('local')->assertExists($path);
        $archive = Storage::disk('local')->get($path);
        $this->assertSame($checksum, hash('sha256', $archive));
        $this->assertStringContainsString('arsipkan saya', $archive);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'core.module.purged')->exists());

        // setelah dihapus total, addon bisa dipasang lagi dari nol
        $this->install('alpha');
        $this->assertSame(1, DB::table('alpha_items')->count());
    }

    public function test_retention_check_blocks_purge(): void
    {
        $this->install('beta');
        DB::table('beta_entries')->insert(['note' => 'folio tahun lalu', 'locked' => true]);

        $op = $this->addons->plan('uninstall', ['beta'], keepData: false);
        $this->assertNotEmpty($op->plan['blocked_by']);
        $this->assertStringContainsString('Retensi', $op->plan['blocked_by'][0]['reason']);

        $this->expectException(AddonException::class);
        $this->addons->execute($op, $op->plan_hash);
    }

    public function test_core_cannot_be_uninstalled_or_disabled(): void
    {
        $op = $this->addons->plan('uninstall', ['core']);
        $this->assertNotEmpty($op->plan['blocked_by']);

        try {
            $this->addons->execute($op, $op->plan_hash);
            $this->fail('Core tidak boleh di-uninstall.');
        } catch (AddonException) {
            $this->assertSame('installed', $this->state('core'));
        }

        $this->expectException(AddonException::class);
        $this->addons->disableForHotel('core', $this->makeHotel()->getKey());
    }

    public function test_pending_outbox_events_block_uninstall(): void
    {
        $this->install('alpha');
        DB::table('outbox_messages')->insert([
            'message_id' => (string) str()->ulid(), 'event_type' => 'alpha.Something', 'event_version' => 1,
            'module_code' => 'alpha', 'aggregate_type' => 'alpha.item', 'aggregate_id' => '1',
            'payload' => '{}', 'status' => 'pending', 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'available_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $op = $this->addons->plan('uninstall', ['alpha']);

        $this->assertStringContainsString('outbox', $op->plan['blocked_by'][0]['reason']);
    }

    public function test_addon_is_enabled_per_hotel(): void
    {
        $jkt = $this->makeHotel('JKT')->getKey();
        $bdg = $this->makeHotel('BDG')->getKey();

        try {
            $this->addons->enableForHotel('alpha', $jkt);
            $this->fail('Addon yang belum terpasang tidak boleh diaktifkan.');
        } catch (AddonException) {
        }

        $this->install('alpha');
        $this->addons->enableForHotel('alpha', $jkt, 'admin-1');

        $this->assertTrue($this->addons->isEnabledForHotel('alpha', $jkt));
        $this->assertFalse($this->addons->isEnabledForHotel('alpha', $bdg));
        $this->assertTrue($this->addons->isEnabledForHotel('core', $bdg));
        $this->assertTrue(DB::table('audit_logs')->where(['action' => 'core.module.enabled_for_hotel', 'hotel_id' => $jkt])->exists());

        $this->addons->disableForHotel('alpha', $jkt);
        $this->assertFalse($this->addons->isEnabledForHotel('alpha', $jkt));

        $this->addons->enableForHotel('alpha', $jkt);
        $op = $this->addons->plan('uninstall', ['alpha']);
        $this->addons->execute($op, $op->plan_hash);
        $this->assertFalse($this->addons->isEnabledForHotel('alpha', $jkt));
    }

    public function test_upgrade_is_detected_by_scan_and_applied(): void
    {
        $this->install('alpha');
        Module::query()->whereKey('alpha')->update(['installed_version' => '0.9.0']);

        $this->addons->scan();
        $this->assertSame('to_upgrade', $this->state('alpha'));

        $op = $this->addons->plan('upgrade', ['alpha']);
        $this->assertSame('0.9.0', $op->plan['items'][0]['from']);
        $this->addons->execute($op, $op->plan_hash);

        $this->assertSame('installed', $this->state('alpha'));
        $this->assertSame('1.0.0', Module::query()->find('alpha')->installed_version);
        $this->assertTrue(DB::table('outbox_messages')->where('event_type', 'core.ModuleUpgraded')->exists());
    }

    public function test_failed_step_marks_operation_failed_and_retry_resumes(): void
    {
        $op = $this->addons->plan('install', ['alpha']);
        // Paksa langkah migrasi gagal: tabel dengan nama yang sama sudah ada.
        Schema::create('alpha_items', fn ($t) => $t->id());

        try {
            $this->addons->execute($op, $op->plan_hash);
            $this->fail('Instalasi seharusnya gagal.');
        } catch (\Throwable) {
        }

        $op->refresh();
        $this->assertSame('failed', $op->status);
        $this->assertTrue($op->stepDone('alpha:pre_install'));
        $this->assertFalse($op->stepDone('alpha:migrate'));
        $this->assertSame('failed', $this->state('alpha'));

        Schema::drop('alpha_items');
        $op = $this->addons->execute($op);

        $this->assertSame('succeeded', $op->status);
        $this->assertSame('installed', $this->state('alpha'));
    }

    public function test_artisan_commands(): void
    {
        $this->artisan('sewaka:addon:list')->assertSuccessful();
        $this->artisan('sewaka:addon:install', ['codes' => 'alpha', '--yes' => true])->assertSuccessful();
        $this->assertSame('installed', $this->state('alpha'));

        $hotel = $this->makeHotel('SBY');
        $this->artisan('sewaka:addon:enable', ['code' => 'alpha', '--hotel' => 'SBY'])->assertSuccessful();
        $this->assertTrue($this->addons->isEnabledForHotel('alpha', $hotel->getKey()));

        $this->artisan('sewaka:addon:uninstall', ['codes' => 'alpha', '--yes' => true])->assertSuccessful();
        $this->assertSame('uninstalled', $this->state('alpha'));
        $this->artisan('sewaka:audit:verify')->assertSuccessful();
    }
}
