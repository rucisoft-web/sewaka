<?php

namespace Sewaka\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;

/**
 * Menghitung izin efektif satu user di satu hotel (§5.3 langkah 4–5, §5.7.3):
 * penugasan aktif → peran (jabatan → level modul / peran izin) → level efektif
 * per modul (rank tertinggi, dibatasi override 'cap') → himpunan izin + cakupan.
 *
 * Hasilnya dicache per (user, hotel, users.access_version, versi global), TTL 5 menit.
 */
class AccessResolver
{
    public const TTL_SECONDS = 300;

    public function __construct(private Cache $cache, private AccessVersion $versions) {}

    /**
     * @return array{
     *   grants: list<array{permission: string, property_id: ?string, department_id: ?string, source: string, assignment_id: string}>,
     *   modules: array<string, list<array{level: ?string, rank: ?int, property_id: ?string, department_id: ?string, source: string, capped_at: ?int}>>
     * }
     */
    public function resolve(string $userId, string $hotelId): array
    {
        return $this->cache->remember($this->versions->cacheKey($userId, $hotelId), self::TTL_SECONDS, fn () => $this->compute($userId, $hotelId));
    }

    /** Tanpa cache; $at untuk simulasi pada waktu tertentu. */
    public function compute(string $userId, string $hotelId, ?\DateTimeInterface $at = null, array $extraAssignments = []): array
    {
        $now = ($at ? CarbonImmutable::instance($at) : now())->utc()->format('Y-m-d H:i:s.u');

        $assignments = DB::table('user_role_scopes')
            ->where(['user_id' => $userId, 'hotel_id' => $hotelId, 'status' => 'active'])
            ->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))
            ->get(['id', 'role_id', 'property_id', 'department_id', 'effect'])
            ->map(fn ($r) => (array) $r)->all();
        $assignments = array_merge($assignments, $extraAssignments);

        if ($assignments === []) {
            return ['grants' => [], 'modules' => []];
        }

        $roles = DB::table('roles')->whereIn('id', array_column($assignments, 'role_id'))->where('status', 'active')->get()->keyBy('id');

        $jobIds = $roles->where('kind', 'job')->keys()->all();
        $children = DB::table('role_inclusions as ri')
            ->join('roles as r', 'r.id', '=', 'ri.child_role_id')
            ->whereIn('ri.parent_role_id', $jobIds)->where('ri.dormant', false)->where('r.status', 'active')
            ->get(['ri.parent_role_id', 'r.*'])->groupBy('parent_role_id');

        $ladders = $this->ladders();
        $departments = DB::table('departments')->where('hotel_id', $hotelId)->pluck('path', 'id')->all();

        $atomic = [];   // [role_id, assignment, label]
        $levelGrants = [];
        $caps = [];

        foreach ($assignments as $a) {
            $role = $roles[$a['role_id']] ?? null;
            if ($role === null) {
                continue;
            }
            $members = $role->kind === 'job' ? ($children[$role->id] ?? collect())->all() : [$role];

            foreach ($members as $child) {
                $label = match (true) {
                    $role->kind === 'job' => "jabatan {$role->name}",
                    $a['effect'] === 'cap' => "batas {$child->name}",
                    $child->kind === 'module_level' => "override {$child->name}",
                    default => "peran {$child->name}",
                };
                $entry = ['rank' => $child->rank !== null ? (int) $child->rank : null, 'property_id' => $a['property_id'], 'department_id' => $a['department_id'], 'source' => $label, 'assignment_id' => $a['id'], 'level' => $child->name];

                if ($child->kind === 'module_level') {
                    if ($a['effect'] === 'cap') {
                        $caps[$child->module_code][] = $entry;
                    } else {
                        $levelGrants[$child->module_code][] = $entry;
                    }
                } elseif ($a['effect'] === 'grant') {
                    $atomic[] = [$child->id, $entry, $child->module_code];
                }
            }
        }

        $grants = [];
        $modules = [];

        foreach ($levelGrants as $module => $entries) {
            foreach ($entries as $e) {
                $cap = $this->capFor($caps[$module] ?? [], $e, $departments);
                $effective = $cap === null ? $e['rank'] : min($e['rank'], $cap);
                $levelName = null;
                foreach ($ladders[$module]['levels'] ?? [] as $level) {
                    if ($level['rank'] <= $effective) {
                        $levelName = $level['name'];
                        foreach ($level['permissions'] as $perm) {
                            $grants[] = $this->grant($perm, $e, $levelName);
                        }
                    }
                }
                $modules[$module][] = ['level' => $levelName, 'rank' => $levelName === null ? null : $effective, 'property_id' => $e['property_id'], 'department_id' => $e['department_id'], 'source' => $e['source'], 'capped_at' => $cap !== null && $cap < $e['rank'] ? $cap : null];
            }
        }

        $rolePerms = DB::table('role_permissions')->whereIn('role_id', array_unique(array_column($atomic, 0)))->get()->groupBy('role_id');
        foreach ($atomic as [$roleId, $e, $module]) {
            $perms = ($rolePerms[$roleId] ?? collect())->pluck('permission_code')->all();
            foreach ($perms as $perm) {
                $permModule = explode('.', $perm, 2)[0];
                $cap = $this->capFor($caps[$permModule] ?? [], $e, $departments);
                if ($cap !== null && ($ladders[$permModule]['rank_of'][$perm] ?? PHP_INT_MAX) > $cap) {
                    continue; // modul ini dibatasi override 'cap'
                }
                $grants[] = $this->grant($perm, $e, null);
            }
            if ($module !== null) {
                $modules[$module][] = ['level' => $e['level'], 'rank' => null, 'property_id' => $e['property_id'], 'department_id' => $e['department_id'], 'source' => $e['source'], 'capped_at' => null];
            }
        }

        foreach ($caps as $module => $entries) {
            if (! isset($modules[$module])) {
                $modules[$module] = [];
            }
        }

        return ['grants' => $this->unique($grants), 'modules' => $modules];
    }

    /** Apakah cakupan grant (property/department) mencakup target. */
    public static function covers(?string $grantProperty, ?string $grantDepartment, ?string $targetProperty, ?string $targetDepartment, array $departmentPaths): bool
    {
        if ($grantProperty !== null && $grantProperty !== $targetProperty) {
            return false;
        }
        if ($grantDepartment === null) {
            return true;
        }
        if ($targetDepartment === null) {
            return false;
        }

        return $grantDepartment === $targetDepartment
            || str_contains((string) ($departmentPaths[$targetDepartment] ?? ''), '/'.$grantDepartment.'/');
    }

    // ------------------------------------------------------------------ internal

    /** @return array<string, array{levels: list<array{rank: int, name: string, permissions: list<string>}>, rank_of: array<string, int>}> */
    private function ladders(): array
    {
        $rows = DB::table('roles as r')
            ->leftJoin('role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->where('r.kind', 'module_level')->where('r.status', 'active')
            ->orderBy('r.rank')
            ->get(['r.id', 'r.module_code', 'r.rank', 'r.name', 'rp.permission_code']);

        $out = [];
        foreach ($rows->groupBy('module_code') as $module => $moduleRows) {
            foreach ($moduleRows->groupBy('id') as $levelRows) {
                $first = $levelRows->first();
                $perms = $levelRows->pluck('permission_code')->filter()->values()->all();
                $out[$module]['levels'][] = ['rank' => (int) $first->rank, 'name' => $first->name, 'permissions' => $perms];
                foreach ($perms as $p) {
                    $out[$module]['rank_of'][$p] = (int) $first->rank;
                }
            }
        }

        return $out;
    }

    private function capFor(array $caps, array $entry, array $departments): ?int
    {
        $cap = null;
        foreach ($caps as $c) {
            if (self::covers($c['property_id'], $c['department_id'], $entry['property_id'], $entry['department_id'], $departments)) {
                $cap = $cap === null ? $c['rank'] : min($cap, $c['rank']);
            }
        }

        return $cap;
    }

    private function grant(string $permission, array $entry, ?string $level): array
    {
        return [
            'permission' => $permission,
            'property_id' => $entry['property_id'],
            'department_id' => $entry['department_id'],
            'source' => $level !== null ? "{$entry['source']} (level {$level})" : $entry['source'],
            'assignment_id' => $entry['assignment_id'],
        ];
    }

    private function unique(array $grants): array
    {
        $out = [];
        foreach ($grants as $g) {
            $out[$g['permission'].'|'.$g['property_id'].'|'.$g['department_id']] ??= $g;
        }

        return array_values($out);
    }
}
