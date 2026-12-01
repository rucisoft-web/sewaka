<?php

namespace Sewaka\Core\Addons;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sewaka\Core\Access\AccessLevelInstaller;
use Sewaka\Core\Addons\Events\AddonLifecycleEvent;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\Models\Module;
use Sewaka\Core\Addons\Models\ModuleOperation;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Support\CanonicalJson;
use Throwable;

/**
 * Manajer Addon gaya Odoo 18 (§2.5): scan, rencana, install, upgrade,
 * uninstall (simpan data / hapus data), aktivasi per hotel.
 * Tombol di menu Apps dan perintah artisan sewaka:addon:* memanggil kelas ini.
 */
class AddonManager
{
    public function __construct(
        private AddonRepository $repository,
        private DataLoader $data,
        private InstalledAddons $installed,
        private AuditLogger $audit,
        private OutboxPublisher $outbox,
        private Cache $cache,
        private AccessLevelInstaller $access,
    ) {}

    // ------------------------------------------------------------------ scan

    /** Perbarui daftar app (tombol "Perbarui daftar app"). */
    public function scan(): void
    {
        $manifests = $this->repository->all();
        $resolver = new DependencyResolver($manifests);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $coreVersion = (string) config('sewaka.core_version');
        $existing = Module::query()->get()->keyBy('code');

        foreach ($manifests as $code => $m) {
            /** @var Module|null $row */
            $row = $existing[$code] ?? null;
            $reason = $this->uninstallableReason($m, $resolver, $coreVersion);
            $state = $row->state ?? 'uninstalled';

            if ($code === 'core') {
                $state = 'installed'; // Core selalu terpasang (migrasinya ikut `php artisan migrate`)
            } elseif ($state === 'uninstallable' || $state === 'uninstalled') {
                $state = $reason === null ? 'uninstalled' : 'uninstallable';
            } elseif ($state === 'installed' && $row !== null && version_compare($m->version, (string) $row->installed_version, '>')) {
                $state = 'to_upgrade';
            }

            Module::query()->updateOrCreate(['code' => $code], [
                'number' => $m->number,
                'name' => $m->name,
                'summary' => $m->summary,
                'category' => $m->category,
                'application' => $m->application,
                'author' => $m->author,
                'icon_path' => $m->icon,
                'path' => $m->path,
                'available_version' => $m->version,
                'installed_version' => $code === 'core' ? $m->version : $row?->installed_version,
                'installed_at' => $code === 'core' ? ($row->installed_at ?? $now) : $row?->installed_at,
                'state' => $state,
                'state_reason' => $state === 'uninstallable' ? $reason : null,
                'auto_install' => $m->autoInstall,
                'user_uninstallable' => $code !== 'core' && $m->userUninstallable,
                'manifest' => $m->raw,
                'manifest_hash' => $m->hash(),
                'scanned_at' => $now,
            ]);

            DB::table('module_dependencies')->where('module_code', $code)->delete();
            foreach ($m->depends as $dep) {
                DB::table('module_dependencies')->insert(['module_code' => $code, 'depends_on' => $dep]);
            }
        }

        // Izin dan template jabatan Core dimuat ulang setiap scan (Core tidak lewat installer).
        if (isset($manifests['core'])) {
            $this->access->load($manifests['core']);
        }

        $this->installed->rebuild();
    }

    // ------------------------------------------------------------------ rencana

    /**
     * Buat pratinjau rencana (§2.5.2) dan simpan sebagai module_operations berstatus planned.
     *
     * @param  'install'|'upgrade'|'uninstall'  $type
     * @param  list<string>  $codes
     */
    public function plan(string $type, array $codes, bool $keepData = true, ?string $requestedBy = null, bool $withDemo = false): ModuleOperation
    {
        $plan = $this->buildPlan($type, $codes, $keepData, $withDemo);

        return ModuleOperation::query()->create([
            'type' => $type === 'uninstall' && ! $keepData ? 'purge' : $type,
            'target_codes' => array_values($codes),
            'plan' => $plan,
            'plan_hash' => CanonicalJson::hash($plan),
            'keep_data' => $type === 'uninstall' ? $keepData : null,
            'status' => 'planned',
            'requested_by' => $requestedBy ?? 'cli',
        ]);
    }

    /** @return array<string, mixed> */
    public function buildPlan(string $type, array $codes, bool $keepData = true, bool $withDemo = false): array
    {
        $manifests = $this->repository->all();
        $resolver = new DependencyResolver($manifests);
        $installed = $this->installedCodes();
        $modules = Module::query()->get()->keyBy('code');

        foreach ($codes as $code) {
            if (! isset($manifests[$code])) {
                throw new AddonException("Addon '{$code}' tidak ditemukan. Jalankan sewaka:addon:scan.");
            }
        }

        return match ($type) {
            'install' => $this->installPlanData($codes, $installed, $resolver, $manifests, $modules, $withDemo),
            'upgrade' => $this->upgradePlanData($codes, $manifests, $modules),
            'uninstall' => $this->uninstallPlanData($codes, $installed, $resolver, $manifests, $modules, $keepData),
            default => throw new AddonException("Jenis operasi '{$type}' tidak dikenal."),
        };
    }

    // ------------------------------------------------------------------ eksekusi

    /**
     * Jalankan rencana. Hash rencana dihitung ulang: bila keadaan berubah sejak
     * rencana dibuat (mis. addon lain terpasang), eksekusi ditolak (409).
     */
    public function execute(ModuleOperation $operation, ?string $planHash = null): ModuleOperation
    {
        if ($planHash !== null && ! hash_equals($operation->plan_hash, $planHash)) {
            throw new AddonException('Rencana sudah berubah. Buat rencana baru.');
        }

        if (! in_array($operation->status, ['planned', 'queued', 'failed'], true)) {
            throw new AddonException("Operasi berstatus {$operation->status} tidak dapat dijalankan.");
        }

        if ($operation->status === 'planned') {
            $fresh = $this->buildPlan(
                $operation->type === 'purge' ? 'uninstall' : $operation->type,
                $operation->target_codes,
                (bool) ($operation->keep_data ?? true),
                (bool) ($operation->plan['with_demo'] ?? false),
            );
            if (! hash_equals($operation->plan_hash, CanonicalJson::hash($fresh))) {
                throw new AddonException('Rencana sudah berubah sejak dibuat. Buat rencana baru.');
            }

            if (($operation->plan['blocked_by'] ?? []) !== []) {
                throw new AddonException('Operasi diblokir: '.implode('; ', array_column($operation->plan['blocked_by'], 'reason')));
            }

            if ($operation->type === 'purge') {
                $operation->update(['status' => 'pending_approval']);

                return $operation; // perlu persetujuan orang kedua (approvePurge)
            }
        }

        $lock = $this->cache->lock('sewaka_addons_operation', 600);
        if (! $lock->get()) {
            throw new AddonException('Operasi addon lain sedang berjalan. Coba lagi nanti.');
        }

        try {
            $operation->update(['status' => 'running', 'started_at' => now(), 'error' => null]);

            match ($operation->type) {
                'install' => $this->runInstall($operation),
                'upgrade' => $this->runUpgrade($operation),
                'uninstall', 'purge' => $this->runUninstall($operation),
            };

            $operation->update(['status' => 'succeeded', 'finished_at' => now()]);
        } catch (Throwable $e) {
            $operation->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 4000), 'finished_at' => now()]);
            foreach ($operation->plan['codes'] ?? [] as $code) {
                Module::query()->whereKey($code)->whereIn('state', ['to_install', 'to_remove'])->update(['state' => 'failed', 'state_reason' => mb_substr($e->getMessage(), 0, 500)]);
            }
            throw $e;
        } finally {
            $this->reload();
            $lock->release();
        }

        return $operation->refresh();
    }

    /** Persetujuan orang kedua untuk "lepas dan hapus data" (maker-checker). */
    public function approvePurge(ModuleOperation $operation, string $approverId): ModuleOperation
    {
        if ($operation->status !== 'pending_approval') {
            throw new AddonException('Operasi tidak sedang menunggu persetujuan.');
        }
        if ($operation->requested_by !== null && $operation->requested_by === $approverId) {
            throw new AddonException('Penyetuju tidak boleh orang yang sama dengan pengaju.');
        }

        $this->audit->record('core.module.purge_approved', null, [
            'hotel_id' => null, 'subject_type' => 'core.module_operation', 'subject_id' => $operation->getKey(),
            'reason' => 'approved_by:'.$approverId,
        ]);
        $operation->update(['status' => 'queued']);

        return $this->execute($operation->refresh());
    }

    // ------------------------------------------------------------------ aktivasi per hotel

    public function enableForHotel(string $code, string $hotelId, ?string $userId = null): void
    {
        $this->setHotelState($code, $hotelId, true, $userId);
    }

    public function disableForHotel(string $code, string $hotelId, ?string $userId = null): void
    {
        if ($code === 'core') {
            throw new AddonException('Core tidak dapat dinonaktifkan.');
        }
        $this->setHotelState($code, $hotelId, false, $userId);
    }

    public function isEnabledForHotel(string $code, string $hotelId): bool
    {
        if ($code === 'core') {
            return true;
        }

        return Module::query()->whereKey($code)->whereIn('state', ['installed', 'to_remove'])->exists()
            && DB::table('hotel_modules')->where(['hotel_id' => $hotelId, 'module_code' => $code, 'enabled' => true])->exists();
    }

    /** @return list<string> */
    public function installedCodes(): array
    {
        return Module::query()->whereIn('state', Module::INSTALLED_STATES)->pluck('code')->all();
    }

    // ================================================================== internal

    private function uninstallableReason(Manifest $m, DependencyResolver $resolver, string $coreVersion): ?string
    {
        if (! $m->isCompatibleWith($coreVersion)) {
            return "Butuh SEWAKA {$m->sewaka}, terpasang {$coreVersion}.";
        }
        if (($missing = $resolver->missingDependencies($m->code)) !== []) {
            return 'Dependensi tidak ditemukan: '.implode(', ', $missing).'.';
        }
        if ($resolver->hasCycle($m->code)) {
            return 'Dependensi siklus.';
        }
        foreach ($m->phpExtensions as $ext) {
            if (! extension_loaded($ext)) {
                return "Ekstensi PHP '{$ext}' tidak tersedia.";
            }
        }

        return null;
    }

    private function installPlanData(array $codes, array $installed, DependencyResolver $resolver, array $manifests, $modules, bool $withDemo): array
    {
        $order = $resolver->installPlan($codes, $installed);
        $blocked = [];
        $items = [];

        foreach ($order as $code) {
            $m = $manifests[$code];
            $row = $modules[$code] ?? null;
            if ($row?->state === 'uninstallable') {
                $blocked[] = ['code' => $code, 'reason' => (string) $row->state_reason];
            }
            $items[] = [
                'code' => $code,
                'name' => $m->name,
                'version' => $m->version,
                'reason' => in_array($code, $codes, true) ? 'diminta' : (($m->autoInstall && $this->isAutoOnly($code, $order, $manifests)) ? 'auto_install' : 'dependensi'),
                'migrations' => $this->migrationFiles($m),
                'reuses_data' => (bool) ($row?->data_retained ?? false),
            ];
        }

        return ['operation' => 'install', 'codes' => $order, 'items' => $items, 'blocked_by' => $blocked, 'with_demo' => $withDemo];
    }

    private function isAutoOnly(string $code, array $order, array $manifests): bool
    {
        foreach ($order as $other) {
            if (in_array($code, $manifests[$other]->depends, true)) {
                return false; // dibutuhkan addon lain → dependensi
            }
        }

        return true;
    }

    private function upgradePlanData(array $codes, array $manifests, $modules): array
    {
        $items = [];
        foreach ($codes as $code) {
            $row = $modules[$code] ?? null;
            if ($row === null || ! $row->isInstalled()) {
                throw new AddonException("Addon '{$code}' belum terpasang.");
            }
            $m = $manifests[$code];
            $items[] = ['code' => $code, 'from' => $row->installed_version, 'to' => $m->version, 'migrations' => $this->migrationFiles($m)];
        }

        return ['operation' => 'upgrade', 'codes' => array_values($codes), 'items' => $items, 'blocked_by' => []];
    }

    private function uninstallPlanData(array $codes, array $installed, DependencyResolver $resolver, array $manifests, $modules, bool $keepData): array
    {
        foreach ($codes as $code) {
            if (! in_array($code, $installed, true)) {
                throw new AddonException("Addon '{$code}' belum terpasang.");
            }
        }

        $order = $resolver->uninstallPlan($codes, $installed);
        $blocked = [];
        $items = [];

        foreach ($order as $code) {
            $m = $manifests[$code] ?? null;
            $row = $modules[$code] ?? null;

            if ($code === 'core') {
                $blocked[] = ['code' => $code, 'reason' => 'Core tidak dapat di-uninstall.'];
            } elseif ($row !== null && ! $row->user_uninstallable) {
                $blocked[] = ['code' => $code, 'reason' => "Addon '{$code}' ditandai tidak dapat di-uninstall dari menu Apps."];
            }

            $pending = DB::table('outbox_messages')->where('module_code', $code)->where('status', 'pending')->count();
            if ($pending > 0) {
                $blocked[] = ['code' => $code, 'reason' => "Masih ada {$pending} event outbox yang belum terkirim."];
            }

            $retention = null;
            if (! $keepData && $m !== null) {
                $retention = $this->retentionCheck($m);
                if (! $retention->ok) {
                    $blocked[] = ['code' => $code, 'reason' => 'Retensi: '.$retention->reason];
                }
            }

            $items[] = [
                'code' => $code,
                'reason' => in_array($code, $codes, true) ? 'diminta' : 'bergantung pada addon yang dilepas',
                'tables' => $m ? $this->ownedTables($m) : [],
                'pending_outbox' => $pending,
                'retention_ok' => $retention?->ok ?? true,
            ];
        }

        return ['operation' => 'uninstall', 'keep_data' => $keepData, 'codes' => $order, 'items' => $items, 'blocked_by' => $blocked, 'requires_approval' => ! $keepData];
    }

    private function runInstall(ModuleOperation $op): void
    {
        $manifests = $this->repository->all();
        $withDemo = (bool) ($op->plan['with_demo'] ?? false);

        foreach ($op->plan['codes'] as $code) {
            $m = $manifests[$code] ?? throw new AddonException("Addon '{$code}' hilang dari addons path.");
            AddonAutoloader::addManifest($m);
            Module::query()->whereKey($code)->update(['state' => 'to_install']);
            $ctx = new AddonContext($m, $op->getKey());

            $this->step($op, "{$code}:pre_install", fn () => $this->hook($m, 'pre_install', $ctx));
            $this->step($op, "{$code}:migrate", fn () => $this->migrate($m));
            $this->step($op, "{$code}:data", fn () => DB::transaction(fn () => $this->data->load($m, $withDemo)));
            $this->step($op, "{$code}:access", fn () => $this->access->load($m));
            $this->step($op, "{$code}:post_install", fn () => $this->hook($m, 'post_install', $ctx));
            $this->step($op, "{$code}:state", function () use ($code, $m, $op) {
                DB::transaction(function () use ($code, $m, $op) {
                    Module::query()->whereKey($code)->update([
                        'state' => 'installed', 'state_reason' => null, 'installed_version' => $m->version,
                        'installed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'uninstalled_at' => null, 'data_retained' => false,
                    ]);
                    $this->audit->record('core.module.installed', ['version' => ['from' => null, 'to' => $m->version]], [
                        'hotel_id' => null, 'subject_type' => 'core.module', 'subject_id' => $code, 'reason' => 'operation:'.$op->getKey(),
                    ]);
                    $this->outbox->publish(new AddonLifecycleEvent('ModuleInstalled', $code, ['version' => $m->version]));
                });
            });
        }
    }

    private function runUpgrade(ModuleOperation $op): void
    {
        $manifests = $this->repository->all();

        foreach ($op->plan['items'] as $item) {
            $code = $item['code'];
            $m = $manifests[$code];
            AddonAutoloader::addManifest($m);
            $from = (string) $item['from'];

            $this->step($op, "{$code}:migrate", fn () => $this->migrate($m));
            $this->step($op, "{$code}:data", fn () => DB::transaction(fn () => $this->data->load($m)));
            $this->step($op, "{$code}:access", fn () => $this->access->load($m));
            $this->step($op, "{$code}:upgrade_hook", function () use ($m, $op, $from) {
                $class = $m->hooks['upgrade'] ?? null;
                if ($class !== null) {
                    app($class)(new AddonContext($m, $op->getKey()), $from, $m->version);
                }
            });
            $this->step($op, "{$code}:state", function () use ($code, $m, $from) {
                DB::transaction(function () use ($code, $m, $from) {
                    Module::query()->whereKey($code)->update(['state' => 'installed', 'installed_version' => $m->version, 'upgraded_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                    $this->audit->record('core.module.upgraded', ['version' => ['from' => $from, 'to' => $m->version]], ['hotel_id' => null, 'subject_type' => 'core.module', 'subject_id' => $code]);
                    $this->outbox->publish(new AddonLifecycleEvent('ModuleUpgraded', $code, ['from_version' => $from, 'version' => $m->version]));
                });
            });
        }
    }

    private function runUninstall(ModuleOperation $op): void
    {
        $manifests = $this->repository->all();
        $keepData = $op->type !== 'purge';

        foreach ($op->plan['codes'] as $code) {
            $m = $manifests[$code] ?? Manifest::fromArray(Module::query()->findOrFail($code)->manifest, (string) Module::query()->find($code)->path);
            AddonAutoloader::addManifest($m);
            Module::query()->whereKey($code)->update(['state' => 'to_remove']);
            $ctx = new AddonContext($m, $op->getKey(), $keepData);

            $this->step($op, "{$code}:pre_uninstall", fn () => $this->hook($m, 'pre_uninstall', $ctx));
            if (! $keepData) {
                $this->step($op, "{$code}:archive", fn () => $this->archive($m, $op));
            }
            $this->step($op, "{$code}:data", fn () => DB::transaction(fn () => $this->data->removeAll($m, includeOwnTables: ! $keepData)));
            $this->step($op, "{$code}:access", fn () => $keepData ? $this->access->dormant($code) : $this->access->purge($code));
            if (! $keepData) {
                $this->step($op, "{$code}:drop", fn () => $this->dropTables($m));
            }

            $this->step($op, "{$code}:post_uninstall", fn () => $this->hook($m, 'post_uninstall', $ctx));
            $this->step($op, "{$code}:state", function () use ($code, $m, $keepData) {
                DB::transaction(function () use ($code, $m, $keepData) {
                    $now = now('UTC')->format('Y-m-d H:i:s.u');
                    Module::query()->whereKey($code)->update([
                        'state' => 'uninstalled', 'installed_version' => null, 'uninstalled_at' => $now,
                        'data_retained' => $keepData && $this->ownedTables($m) !== [],
                        'purged_at' => $keepData ? null : $now,
                    ]);
                    DB::table('hotel_modules')->where('module_code', $code)->update(['enabled' => false, 'disabled_at' => $now]);
                    $this->audit->record($keepData ? 'core.module.uninstalled' : 'core.module.purged', null, [
                        'hotel_id' => null, 'subject_type' => 'core.module', 'subject_id' => $code,
                    ]);
                    $this->outbox->publish(new AddonLifecycleEvent($keepData ? 'ModuleUninstalled' : 'ModulePurged', $code, ['data_retained' => $keepData]));
                });
            });
        }
    }

    private function step(ModuleOperation $op, string $key, callable $callback): void
    {
        if ($op->stepDone($key)) {
            return; // dilanjutkan setelah gagal: langkah yang sudah selesai dilewati
        }
        $callback();
        $op->markStep($key);
    }

    private function hook(Manifest $m, string $name, AddonContext $ctx): void
    {
        $class = $m->hooks[$name] ?? null;
        if ($class !== null) {
            app($class)($ctx);
        }
    }

    private function retentionCheck(Manifest $m): RetentionResult
    {
        $class = $m->hooks['retention_check'] ?? null;
        if ($class === null) {
            return RetentionResult::ok();
        }
        AddonAutoloader::addManifest($m);
        $result = app($class)(new AddonContext($m, null, false));

        return $result instanceof RetentionResult ? $result : RetentionResult::blocked('retention_check tidak mengembalikan RetentionResult.');
    }

    private function migrate(Manifest $m): void
    {
        if (! is_dir($m->migrationsPath())) {
            return;
        }

        $exit = Artisan::call('migrate', ['--path' => $m->migrationsPath(), '--realpath' => true, '--force' => true]);
        if ($exit !== 0) {
            throw new AddonException("Migrasi addon {$m->code} gagal: ".Artisan::output());
        }
    }

    /** @return list<string> */
    private function migrationFiles(Manifest $m): array
    {
        return array_map('basename', glob($m->migrationsPath().'/*.php') ?: []);
    }

    /** @return list<array{name: string, rows: int}> */
    private function ownedTables(Manifest $m): array
    {
        if ($m->tablePrefix === '') {
            return [];
        }

        $tables = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (str_starts_with($table, $m->tablePrefix)) {
                $tables[] = ['name' => $table, 'rows' => DB::table($table)->count()];
            }
        }

        return $tables;
    }

    private function archive(Manifest $m, ModuleOperation $op): void
    {
        $dump = ['addon' => $m->raw, 'archived_at' => now('UTC')->toIso8601String(), 'operation_id' => $op->getKey(), 'tables' => []];
        foreach ($this->ownedTables($m) as $t) {
            $dump['tables'][$t['name']] = DB::table($t['name'])->get()->map(fn ($r) => (array) $r)->all();
        }

        $json = json_encode($dump, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $path = 'addon-archives/'.$m->code.'-'.now('UTC')->format('YmdHis').'.json';
        Storage::disk('local')->put($path, $json);
        Module::query()->whereKey($m->code)->update(['archive_ref' => $path.'#sha256='.hash('sha256', $json)]);
    }

    private function dropTables(Manifest $m): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($this->ownedTables($m) as $t) {
                Schema::dropIfExists($t['name']);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $files = array_map(fn ($f) => pathinfo($f, PATHINFO_FILENAME), $this->migrationFiles($m));
        if ($files !== []) {
            DB::table(config('database.migrations.table', 'migrations'))->whereIn('migration', $files)->delete();
        }
    }

    private function setHotelState(string $code, string $hotelId, bool $enabled, ?string $userId): void
    {
        $module = Module::query()->findOrFail($code);
        if ($enabled && $module->state !== 'installed') {
            throw new AddonException("Addon '{$code}' belum terpasang (state: {$module->state}).");
        }

        DB::transaction(function () use ($code, $hotelId, $enabled, $userId) {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('hotel_modules')->updateOrInsert(
                ['hotel_id' => $hotelId, 'module_code' => $code],
                ['enabled' => $enabled, $enabled ? 'enabled_at' : 'disabled_at' => $now, 'updated_by' => $userId],
            );
            $this->audit->record($enabled ? 'core.module.enabled_for_hotel' : 'core.module.disabled_for_hotel', null, [
                'hotel_id' => $hotelId, 'subject_type' => 'core.module', 'subject_id' => $code,
            ]);
            $this->outbox->publish(new AddonLifecycleEvent($enabled ? 'ModuleEnabledForHotel' : 'ModuleDisabledForHotel', $code, [], $hotelId));
        });
    }

    /** Reload setelah operasi (§2.10): cache addon, cache rute/konfigurasi, worker antrean. */
    private function reload(): void
    {
        $this->installed->rebuild();
        DB::table('system_state')->updateOrInsert(['key' => 'addons_state_version'], [
            'value' => json_encode((int) (json_decode((string) DB::table('system_state')->where('key', 'addons_state_version')->value('value')) ?? 0) + 1),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        if (app()->routesAreCached()) {
            Artisan::call('route:cache');
        }
        if (app()->configurationIsCached()) {
            Artisan::call('config:cache');
        }
        Artisan::call('queue:restart');
    }
}
