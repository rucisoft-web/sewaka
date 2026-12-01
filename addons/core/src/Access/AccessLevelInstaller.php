<?php

namespace Sewaka\Core\Access;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\Manifest;

/**
 * Memuat level akses addon (§5.7.2) ke mesin RBAC (§5.7.3):
 * izin → permissions, level → roles(kind=module_level), template jabatan →
 * roles(kind=job) + peran izin per modul yang disertakan lewat role_inclusions.
 *
 * Saat modul di-uninstall (simpan data) pengaturan aksesnya ditidurkan; saat
 * di-purge dicabut. Dipanggil oleh AddonManager, bukan oleh addon.
 */
class AccessLevelInstaller
{
    public const RISK_ORDER = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

    public function __construct(private AccessVersion $versions) {}

    /** @return array{permissions: int, levels: int, job_templates: int} */
    public function load(Manifest $m): array
    {
        $file = $m->accessLevelsFile();
        if ($file === null) {
            return ['permissions' => 0, 'levels' => 0, 'job_templates' => 0];
        }

        $spec = require $file;
        if (! is_array($spec) || ($spec['module'] ?? null) !== $m->code) {
            throw new AddonException("File level akses {$m->accessLevels} harus mengembalikan ['module' => '{$m->code}', ...].");
        }

        $meta = (array) ($spec['permissions'] ?? []);
        $levels = (array) ($spec['levels'] ?? []);
        $jobs = (array) ($spec['job_templates'] ?? []);
        $this->validate($m, $meta, $levels, $jobs);

        $now = $this->now();

        DB::transaction(function () use ($m, $spec, $meta, $levels, $jobs, $now) {
            // 1. izin
            $codes = array_keys($meta);
            foreach ($levels as $level) {
                $codes = array_merge($codes, $level['permissions'] ?? []);
            }
            foreach ($jobs as $job) {
                $codes = array_merge($codes, $job['permissions'] ?? []);
            }
            $codes = array_values(array_unique($codes));

            foreach ($codes as $code) {
                $info = $meta[$code] ?? [];
                $values = [
                    'module_code' => $m->code,
                    'name' => (string) ($info['name'] ?? $code),
                    'description' => $info['description'] ?? null,
                    'risk_level' => (string) ($info['risk'] ?? 'low'),
                    'delegable' => (bool) ($info['delegable'] ?? str_ends_with($code, '.approve')),
                    'scope_type' => (string) ($info['scope'] ?? 'department'),
                    'deprecated_at' => null,
                    'updated_at' => $now,
                ];
                if (DB::table('permissions')->where('code', $code)->exists()) {
                    DB::table('permissions')->where('code', $code)->update($values);
                } else {
                    DB::table('permissions')->insert($values + ['code' => $code, 'created_at' => $now]);
                }
            }
            DB::table('permissions')->where('module_code', $m->code)->whereNotIn('code', $codes)
                ->whereNull('deprecated_at')->update(['deprecated_at' => $now]);

            // 2. level modul
            foreach ($levels as $externalId => $level) {
                $roleId = $this->upsertSystemRole((string) $externalId, (string) $externalId, (string) $level['name'], 'module_level', $m->code, (int) $level['rank']);
                $this->syncPermissions($roleId, $level['permissions'] ?? []);
            }
            DB::table('roles')->where('module_code', $m->code)->where('kind', 'module_level')
                ->whereNotIn('external_id', array_map('strval', array_keys($levels)))->update(['status' => 'inactive', 'updated_at' => $now]);

            // 3. template jabatan (Core) + peran izin per jabatan
            foreach ($jobs as $code => $job) {
                $jobId = $this->upsertSystemRole('core.job_'.$code, (string) $code, (string) $job['name'], 'job', null, null);
                $childId = $this->upsertSystemRole("{$m->code}.access_{$code}", "{$m->code}.access_{$code}", strtoupper($m->code).': '.$job['name'], 'custom', $m->code, null);
                $this->syncPermissions($childId, $job['permissions'] ?? []);
                $exists = DB::table('role_inclusions')->where(['parent_role_id' => $jobId, 'module_code' => $m->code])->exists();
                if (! $exists) {
                    DB::table('role_inclusions')->insert([
                        'parent_role_id' => $jobId, 'child_role_id' => $childId, 'module_code' => $m->code,
                        'dormant' => false, 'created_at' => $now,
                    ]);
                }
            }

            // 4. aturan SoD awal (tidak menimpa aturan yang sudah diubah admin)
            foreach ((array) ($spec['sod_rules'] ?? []) as [$a, $b, $mode]) {
                $exists = DB::table('sod_rules')->whereNull('hotel_id')
                    ->where(fn ($q) => $q->where(['permission_a' => $a, 'permission_b' => $b])->orWhere(fn ($q) => $q->where(['permission_a' => $b, 'permission_b' => $a])))
                    ->exists();
                if (! $exists) {
                    DB::table('sod_rules')->insert([
                        'id' => (string) Str::ulid(), 'hotel_id' => null, 'permission_a' => $a, 'permission_b' => $b,
                        'mode' => $mode, 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            // 5. kebijakan maker-checker bawaan (tidak menimpa yang sudah diubah admin)
            foreach ((array) ($spec['approval_policies'] ?? []) as $policy) {
                if (! str_starts_with((string) $policy['action'], $m->code.'.')) {
                    throw new AddonException("Kebijakan persetujuan '{$policy['action']}' harus berawalan '{$m->code}.'.");
                }
                if (! DB::table('approval_policies')->whereNull('hotel_id')->where('action_code', $policy['action'])->exists()) {
                    DB::table('approval_policies')->insert([
                        'id' => (string) Str::ulid(), 'hotel_id' => null, 'action_code' => $policy['action'],
                        'checker_permission' => $policy['checker'], 'required_approvals' => (int) ($policy['required'] ?? 1),
                        'threshold_amount' => $policy['threshold'] ?? null, 'currency' => $policy['currency'] ?? null,
                        'expires_after_minutes' => (int) ($policy['expires_minutes'] ?? 1440), 'description' => $policy['description'] ?? null,
                        'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            // 6. usulan level awal untuk wizard "Atur akses awal"
            DB::table('system_state')->updateOrInsert(['key' => 'access_defaults:'.$m->code], [
                'value' => json_encode((array) ($spec['defaults_for_job_roles'] ?? [])),
                'updated_at' => $now,
            ]);
        });

        $this->versions->bumpGlobal();

        return ['permissions' => count($meta), 'levels' => count($levels), 'job_templates' => count($jobs)];
    }

    /** Uninstall simpan data: pengaturan akses modul tidak berlaku, tetapi tidak dihapus (§5.7.4). */
    public function dormant(string $module): int
    {
        return $this->setDormant($module, true);
    }

    /** "Pulihkan pengaturan akses sebelumnya" setelah modul dipasang ulang. */
    public function restore(string $module): int
    {
        return $this->setDormant($module, false);
    }

    /** Purge: inklusi dihapus, penugasan dicabut, level dinonaktifkan, izin ditandai usang. */
    public function purge(string $module): void
    {
        $now = $this->now();
        $roleIds = DB::table('roles')->where('module_code', $module)->pluck('id')->all();
        $users = DB::table('user_role_scopes')->whereIn('role_id', $roleIds)->whereIn('status', ['active', 'dormant', 'pending_approval'])->pluck('user_id')->all();

        DB::transaction(function () use ($module, $roleIds, $now) {
            DB::table('role_inclusions')->where('module_code', $module)->delete();
            DB::table('user_role_scopes')->whereIn('role_id', $roleIds)->whereIn('status', ['active', 'dormant', 'pending_approval'])->update([
                'status' => 'revoked', 'active_flag' => null, 'revoked_at' => $now, 'revoke_reason' => "Modul {$module} dihapus (purge).", 'updated_at' => $now,
            ]);
            DB::table('role_permissions')->whereIn('role_id', $roleIds)->delete();
            DB::table('roles')->whereIn('id', $roleIds)->update(['status' => 'inactive', 'updated_at' => $now]);
            DB::table('permissions')->where('module_code', $module)->whereNull('deprecated_at')->update(['deprecated_at' => $now]);
        });

        $this->versions->bumpUser(...$users);
        $this->versions->bumpGlobal();
    }

    public function dormantCount(string $module): int
    {
        $roleIds = DB::table('roles')->where('module_code', $module)->pluck('id');

        return DB::table('role_inclusions')->where(['module_code' => $module, 'dormant' => true])->count()
            + DB::table('user_role_scopes')->whereIn('role_id', $roleIds)->where('status', 'dormant')->count();
    }

    // ------------------------------------------------------------------ internal

    private function setDormant(string $module, bool $dormant): int
    {
        $now = $this->now();
        $roleIds = DB::table('roles')->where('module_code', $module)->pluck('id')->all();
        $from = $dormant ? 'active' : 'dormant';
        $users = DB::table('user_role_scopes')->whereIn('role_id', $roleIds)->where('status', $from)->pluck('user_id')->all();

        $count = DB::transaction(function () use ($module, $roleIds, $dormant, $from, $now) {
            $n = DB::table('role_inclusions')->where('module_code', $module)->where('dormant', ! $dormant)->update(['dormant' => $dormant]);

            return $n + DB::table('user_role_scopes')->whereIn('role_id', $roleIds)->where('status', $from)->update([
                'status' => $dormant ? 'dormant' : 'active',
                'active_flag' => $dormant ? null : 1,
                'updated_at' => $now,
            ]);
        });

        $this->versions->bumpUser(...$users);
        $this->versions->bumpGlobal();

        return $count;
    }

    private function validate(Manifest $m, array $meta, array $levels, array $jobs): void
    {
        $prefix = $m->code.'.';
        $seen = [];
        $ranks = [];

        foreach ($levels as $externalId => $level) {
            if (! str_starts_with((string) $externalId, $prefix) || ! isset($level['name'], $level['rank'])) {
                throw new AddonException("Level '{$externalId}' harus berawalan '{$prefix}' dan punya name serta rank.");
            }
            if (isset($ranks[(int) $level['rank']])) {
                throw new AddonException("Rank {$level['rank']} dipakai dua level di modul {$m->code}.");
            }
            $ranks[(int) $level['rank']] = true;
            foreach ($level['permissions'] ?? [] as $code) {
                if (isset($seen[$code])) {
                    throw new AddonException("Izin '{$code}' masuk ke lebih dari satu level ({$seen[$code]}, {$externalId}).");
                }
                $seen[$code] = $externalId;
            }
        }

        $all = array_merge(array_keys($meta), array_keys($seen));
        foreach ($jobs as $job) {
            $all = array_merge($all, $job['permissions'] ?? []);
        }
        foreach (array_unique($all) as $code) {
            if (! str_starts_with($code, $prefix) || preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+){2,}$/', $code) !== 1) {
                throw new AddonException("Kode izin '{$code}' harus berformat {$m->code}.<sumber>.<aksi>.");
            }
            if ($levels !== [] && ! isset($seen[$code])) {
                throw new AddonException("Izin '{$code}' belum masuk level mana pun (izin yatim).");
            }
            $risk = $meta[$code]['risk'] ?? 'low';
            if (! isset(self::RISK_ORDER[$risk])) {
                throw new AddonException("risk izin '{$code}' harus low/medium/high/critical.");
            }
        }
    }

    private function upsertSystemRole(string $externalId, string $code, string $name, string $kind, ?string $module, ?int $rank): string
    {
        $now = $this->now();
        $values = [
            'code' => $code, 'name' => $name, 'kind' => $kind, 'module_code' => $module, 'rank' => $rank,
            'is_system' => true, 'status' => 'active', 'updated_at' => $now,
        ];

        $id = DB::table('roles')->where('external_id', $externalId)->value('id');
        if ($id !== null) {
            DB::table('roles')->where('id', $id)->update($values);

            return $id;
        }

        $id = (string) Str::ulid();
        DB::table('roles')->insert($values + [
            'id' => $id, 'hotel_id' => null, 'hotel_key' => '~SYSTEM~', 'external_id' => $externalId, 'version' => 1, 'created_at' => $now,
        ]);

        return $id;
    }

    /** @param  list<string>  $codes */
    private function syncPermissions(string $roleId, array $codes): void
    {
        $now = $this->now();
        DB::table('role_permissions')->where('role_id', $roleId)->whereNotIn('permission_code', $codes)->delete();
        $existing = DB::table('role_permissions')->where('role_id', $roleId)->pluck('permission_code')->all();
        foreach (array_diff($codes, $existing) as $code) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_code' => $code, 'created_at' => $now]);
        }

        $risk = DB::table('permissions')->whereIn('code', $codes)->pluck('risk_level')
            ->reduce(fn ($max, $r) => self::RISK_ORDER[$r] > self::RISK_ORDER[$max] ? $r : $max, 'low');
        DB::table('roles')->where('id', $roleId)->update(['max_risk_level' => $risk]);
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
