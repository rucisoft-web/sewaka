<?php

namespace Sewaka\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sewaka\Core\Contracts\Approval\ApprovalIntent;
use Sewaka\Core\Contracts\Approval\ApprovalService;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Support\CoreEvent;
use Sewaka\Core\Support\Http\ProblemException;

/**
 * Pusat Hak Akses (§5.7): operasi yang dipanggil layar admin dan perintah
 * sewaka:access:*. Semua perubahan diaudit, menerbitkan event, dan menaikkan
 * versi akses sehingga cache izin lama tidak dipakai lagi.
 *
 * Penugasan peran berisiko high/critical yang diajukan seorang pengguna melewati
 * maker-checker (§6, kebijakan 'core.role_assignment'). Penugasan dari CLI server
 * (tanpa pengguna pengaju) langsung aktif dan tetap diaudit.
 */
class AccessCenter
{
    public function __construct(
        private AccessResolver $resolver,
        private AccessVersion $versions,
        private AccessLevelInstaller $installer,
        private AuditLogger $audit,
        private OutboxPublisher $outbox,
        private ApprovalService $approvals,
    ) {}

    // ================================================================ penugasan

    /**
     * Tugaskan peran (jabatan, level modul = override, atau peran izin) ke user.
     *
     * @param  array{property_id?: ?string, department_id?: ?string, valid_from?: mixed, valid_until?: mixed, effect?: 'grant'|'cap', reason?: ?string, by?: ?string}  $opts
     */
    public function assign(string $userId, string $roleRef, string $hotelId, array $opts = []): string
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if ($user === null || $user->status === 'revoked') {
            throw $this->invalid('Pengguna tidak ditemukan atau sudah dicabut.');
        }
        if (! DB::table('hotels')->where('id', $hotelId)->exists()) {
            throw $this->invalid('Hotel tidak ditemukan.');
        }
        $role = $this->findRole($roleRef, $hotelId);

        $effect = $opts['effect'] ?? 'grant';
        if ($effect === 'cap' && $role->kind !== 'module_level') {
            throw $this->invalid('Batas (cap) hanya bisa memakai level akses modul.');
        }

        $propertyId = $opts['property_id'] ?? null;
        $departmentId = $opts['department_id'] ?? null;
        if ($propertyId !== null && ! DB::table('properties')->where(['id' => $propertyId, 'hotel_id' => $hotelId])->exists()) {
            throw $this->invalid('Gedung tidak ditemukan di hotel ini.');
        }
        if ($departmentId !== null && ! DB::table('departments')->where(['id' => $departmentId, 'hotel_id' => $hotelId])->exists()) {
            throw $this->invalid('Department tidak ditemukan di hotel ini.');
        }

        $from = CarbonImmutable::parse($opts['valid_from'] ?? now())->utc();
        $until = isset($opts['valid_until']) ? CarbonImmutable::parse($opts['valid_until'])->utc() : null;
        if ($until !== null && $until->lessThanOrEqualTo($from)) {
            throw $this->invalid('Tanggal berakhir harus setelah tanggal mulai.');
        }

        $scopeKey = ($propertyId ?? '*').':'.($departmentId ?? '*');
        $duplicate = DB::table('user_role_scopes')->where([
            'user_id' => $userId, 'role_id' => $role->id, 'hotel_id' => $hotelId, 'scope_key' => $scopeKey, 'effect' => $effect, 'active_flag' => 1,
        ])->exists();
        if ($duplicate) {
            throw new ProblemException(409, 'assignment_exists', 'Penugasan sudah ada', 'Pengguna sudah memiliki peran ini dengan cakupan yang sama.');
        }

        $sodWarnings = $effect === 'grant' ? $this->checkSod($userId, $hotelId, $role, $propertyId, $departmentId, $opts['reason'] ?? null) : [];

        $id = (string) Str::ulid();
        $now = $this->now();
        $maker = $opts['by'] ?? null;
        $risk = $this->riskOf($role);
        $needsApproval = $effect === 'grant' && in_array($risk, ['high', 'critical'], true)
            && $maker !== null && DB::table('users')->where('id', $maker)->exists();

        DB::transaction(function () use ($id, $userId, $role, $hotelId, $propertyId, $departmentId, $from, $until, $effect, $opts, $scopeKey, $now, $sodWarnings, $maker, $needsApproval, $risk) {
            DB::table('user_role_scopes')->insert([
                'id' => $id, 'hotel_id' => $hotelId, 'user_id' => $userId, 'role_id' => $role->id,
                'property_id' => $propertyId, 'department_id' => $departmentId,
                'valid_from' => $from->format('Y-m-d H:i:s.u'), 'valid_until' => $until?->format('Y-m-d H:i:s.u'),
                'status' => $needsApproval ? 'pending_approval' : 'active', 'effect' => $effect, 'reason' => $opts['reason'] ?? null,
                'granted_by' => $maker, 'scope_key' => $scopeKey, 'active_flag' => 1,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $maker,
            ]);

            if (! $needsApproval) {
                $this->afterGrant($id, null, $sodWarnings);

                return;
            }

            // Peran berisiko high/critical: lewat maker-checker (§5.2). Checker ≠ pengaju dan ≠ penerima.
            $outcome = $this->approvals->request(new ApprovalIntent(
                hotelId: $hotelId,
                actionCode: RoleAssignmentApprovalHandler::ACTION,
                subjectType: 'core.user_role_scope',
                subjectId: $id,
                makerUserId: $maker,
                payload: [
                    'user_id' => $userId, 'role_code' => $role->code, 'role_name' => $role->name, 'risk_level' => $risk,
                    'scope' => $scopeKey, 'effect' => $effect,
                    'valid_from' => $from->toIso8601String(), 'valid_until' => $until?->toIso8601String(),
                ],
                departmentId: $departmentId,
                beneficiaryUserId: $userId,
                reason: $opts['reason'] ?? null,
            ));

            if ($outcome->isPending()) {
                DB::table('user_role_scopes')->where('id', $id)->update(['approval_request_id' => $outcome->requestId]);
                $this->audit->record('core.access.requested', [
                    'role' => ['from' => null, 'to' => $role->code], 'scope' => ['from' => null, 'to' => $scopeKey],
                ] + ($sodWarnings !== [] ? ['sod_warnings' => ['from' => null, 'to' => $sodWarnings]] : []), [
                    'hotel_id' => $hotelId, 'subject_type' => 'core.user', 'subject_id' => $userId,
                    'approval_request_id' => $outcome->requestId, 'reason' => $opts['reason'] ?? null,
                ]);
            }
        });

        return $id;
    }

    /** Dipanggil handler persetujuan: aktifkan penugasan yang menunggu persetujuan. */
    public function activatePending(string $assignmentId, ?string $approvalRequestId): void
    {
        $a = DB::table('user_role_scopes')->where('id', $assignmentId)->first();
        if ($a === null || $a->status !== 'pending_approval') {
            throw new ProblemException(409, 'approval_payload_changed', 'Penugasan berubah', 'Penugasan ini tidak lagi menunggu persetujuan.');
        }
        DB::table('user_role_scopes')->where('id', $assignmentId)->update([
            'status' => 'active', 'approval_request_id' => $approvalRequestId ?? $a->approval_request_id,
            'version' => $a->version + 1, 'updated_at' => $this->now(),
        ]);
        $this->afterGrant($assignmentId, $approvalRequestId);
    }

    /** Dipanggil handler persetujuan saat ditolak/dibatalkan/kedaluwarsa. */
    public function closePending(string $assignmentId, string $status): void
    {
        $a = DB::table('user_role_scopes')->where('id', $assignmentId)->first();
        if ($a === null || $a->status !== 'pending_approval') {
            return;
        }
        DB::table('user_role_scopes')->where('id', $assignmentId)->update([
            'status' => $status === 'expired' ? 'expired' : 'rejected', 'active_flag' => null,
            'version' => $a->version + 1, 'updated_at' => $this->now(),
        ]);
        $this->audit->record('core.access.request_closed', ['status' => $status], [
            'hotel_id' => $a->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $a->user_id, 'approval_request_id' => $a->approval_request_id,
        ]);
    }

    /** Risiko peran; untuk jabatan = risiko tertinggi dari level/peran yang disertakan (yang tidak tidur). */
    public function riskOf(object $role): string
    {
        if ($role->kind !== 'job') {
            return (string) $role->max_risk_level;
        }

        return DB::table('role_inclusions as ri')->join('roles as r', 'r.id', '=', 'ri.child_role_id')
            ->where('ri.parent_role_id', $role->id)->where('ri.dormant', false)->pluck('r.max_risk_level')
            ->reduce(fn ($max, $r) => AccessLevelInstaller::RISK_ORDER[$r] > AccessLevelInstaller::RISK_ORDER[$max] ? $r : $max, (string) $role->max_risk_level);
    }

    private function afterGrant(string $assignmentId, ?string $approvalRequestId, array $sodWarnings = []): void
    {
        $a = DB::table('user_role_scopes')->where('id', $assignmentId)->first();
        $role = DB::table('roles')->where('id', $a->role_id)->first();
        $this->versions->bumpUser($a->user_id);

        $this->audit->record('core.access.granted', [
            'role' => ['from' => null, 'to' => $role->code],
            'effect' => ['from' => null, 'to' => $a->effect],
            'scope' => ['from' => null, 'to' => $a->scope_key],
            'valid_until' => ['from' => null, 'to' => $a->valid_until],
        ] + ($sodWarnings !== [] ? ['sod_warnings' => ['from' => null, 'to' => $sodWarnings]] : []), [
            'hotel_id' => $a->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $a->user_id,
            'approval_request_id' => $approvalRequestId,
            'reason' => trim(($a->reason ?? '').' [risiko: '.$this->riskOf($role).']'),
        ]);
        $this->outbox->publish(new CoreEvent('UserAccessGranted', 'core.user', $a->user_id, [
            'user_id' => $a->user_id, 'assignment_id' => $a->id, 'role_code' => $role->code, 'effect' => $a->effect,
            'scope' => ['property_id' => $a->property_id, 'department_id' => $a->department_id],
            'valid_from' => $a->valid_from, 'valid_until' => $a->valid_until,
        ], $a->hotel_id));
        $this->publishAccessChanged($a->user_id, $a->hotel_id, $role);
    }

    public function revoke(string $assignmentId, ?string $by = null, ?string $reason = null, string $reasonCode = 'manual'): void
    {
        $a = DB::table('user_role_scopes')->where('id', $assignmentId)->first();
        if ($a === null || ! in_array($a->status, ['active', 'pending_approval', 'dormant'], true)) {
            throw new ProblemException(404, 'not_found', 'Tidak ditemukan', 'Penugasan aktif tidak ditemukan.');
        }
        $role = DB::table('roles')->where('id', $a->role_id)->first();
        $now = $this->now();

        DB::transaction(function () use ($a, $role, $by, $reason, $reasonCode, $now) {
            DB::table('user_role_scopes')->where('id', $a->id)->update([
                'status' => $reasonCode === 'expired' ? 'expired' : 'revoked', 'active_flag' => null,
                'revoked_at' => $now, 'revoked_by' => $by, 'revoke_reason' => $reason, 'updated_at' => $now, 'updated_by' => $by,
                'version' => $a->version + 1,
            ]);
            $this->versions->bumpUser($a->user_id);
            $this->audit->record($reasonCode === 'expired' ? 'core.access.expired' : 'core.access.revoked', ['role' => ['from' => $role->code, 'to' => null]], [
                'hotel_id' => $a->hotel_id, 'subject_type' => 'core.user', 'subject_id' => $a->user_id, 'reason' => $reason,
            ]);
            $this->outbox->publish(new CoreEvent('UserAccessRevoked', 'core.user', $a->user_id, [
                'user_id' => $a->user_id, 'scope' => ['assignment_id' => $a->id], 'reason_code' => $reasonCode, 'effective_at' => now('UTC')->toIso8601String(),
            ], $a->hotel_id));
            $this->publishAccessChanged($a->user_id, $a->hotel_id, $role);
        });
    }

    /** Tandai penugasan yang lewat masa berlaku sebagai expired (dijadwalkan tiap menit). */
    public function expireDue(): int
    {
        $due = DB::table('user_role_scopes')->where('status', 'active')
            ->whereNotNull('valid_until')->where('valid_until', '<=', $this->now())->pluck('id');
        foreach ($due as $id) {
            $this->revoke($id, null, 'Masa berlaku berakhir.', 'expired');
        }

        return $due->count();
    }

    /** @return list<object> penugasan aktif yang berakhir dalam $days hari */
    public function expiring(string $hotelId, int $days = 14): array
    {
        return DB::table('user_role_scopes as s')->join('roles as r', 'r.id', '=', 's.role_id')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.hotel_id', $hotelId)->where('s.status', 'active')->whereNotNull('s.valid_until')
            ->where('s.valid_until', '<=', now('UTC')->addDays($days)->format('Y-m-d H:i:s.u'))
            ->orderBy('s.valid_until')
            ->get(['s.id', 's.user_id', 'u.name as user_name', 'r.code as role_code', 'r.name as role_name', 's.valid_until', 's.effect'])->all();
    }

    // ================================================================ peran

    /** @param  list<string>  $permissions */
    public function createRole(?string $hotelId, string $code, string $name, string $kind = 'custom', array $permissions = [], ?string $by = null): string
    {
        if (! in_array($kind, ['job', 'custom'], true)) {
            throw $this->invalid('Jenis peran hanya job atau custom; level modul dibuat oleh addon.');
        }
        if (preg_match('/^[A-Za-z0-9_.-]{2,60}$/', $code) !== 1) {
            throw $this->invalid('Kode peran 2–60 karakter: huruf, angka, titik, garis bawah, tanda hubung.');
        }
        $hotelKey = $hotelId ?? '~SYSTEM~';
        if (DB::table('roles')->where(['hotel_key' => $hotelKey, 'code' => $code])->exists()) {
            throw new ProblemException(409, 'role_exists', 'Peran sudah ada', "Kode peran '{$code}' sudah dipakai.");
        }

        $id = (string) Str::ulid();
        $now = $this->now();
        DB::transaction(function () use ($id, $hotelId, $hotelKey, $code, $name, $kind, $by, $now) {
            DB::table('roles')->insert([
                'id' => $id, 'hotel_id' => $hotelId, 'hotel_key' => $hotelKey, 'code' => $code, 'name' => $name,
                'kind' => $kind, 'is_system' => false, 'status' => 'active', 'version' => 1,
                'created_at' => $now, 'updated_at' => $now, 'created_by' => $by,
            ]);
            $this->audit->record('core.role.created', ['code' => ['from' => null, 'to' => $code], 'kind' => ['from' => null, 'to' => $kind]], [
                'hotel_id' => $hotelId, 'subject_type' => 'core.role', 'subject_id' => $id,
            ]);
        });

        if ($kind === 'custom' && $permissions !== []) {
            $this->setRolePermissions($id, $hotelId, $permissions, $by);
        }

        return $id;
    }

    /** Mode lanjutan: atur izin atomik peran custom milik hotel. */
    public function setRolePermissions(string $roleRef, ?string $hotelId, array $permissions, ?string $by = null): void
    {
        $role = $this->findRole($roleRef, $hotelId);
        if ($role->kind !== 'custom' || $role->is_system) {
            throw $this->invalid('Hanya peran custom buatan hotel yang izinnya bisa diubah langsung.');
        }
        $permissions = array_values(array_unique($permissions));
        $known = DB::table('permissions')->whereIn('code', $permissions)->whereNull('deprecated_at')->pluck('risk_level', 'code')->all();
        if (($unknown = array_diff($permissions, array_keys($known))) !== []) {
            throw $this->invalid('Izin tidak dikenal: '.implode(', ', $unknown).'.');
        }

        $current = DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission_code')->all();
        $added = array_values(array_diff($permissions, $current));
        $removed = array_values(array_diff($current, $permissions));
        if ($added === [] && $removed === []) {
            return;
        }

        $now = $this->now();
        DB::transaction(function () use ($role, $added, $removed, $known, $by, $now) {
            DB::table('role_permissions')->where('role_id', $role->id)->whereIn('permission_code', $removed)->delete();
            foreach ($added as $code) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_code' => $code, 'created_at' => $now, 'created_by' => $by]);
            }
            $risk = collect(DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission_code'))
                ->map(fn ($c) => $known[$c] ?? DB::table('permissions')->where('code', $c)->value('risk_level'))
                ->reduce(fn ($max, $r) => AccessLevelInstaller::RISK_ORDER[$r] > AccessLevelInstaller::RISK_ORDER[$max] ? $r : $max, 'low');
            DB::table('roles')->where('id', $role->id)->update(['max_risk_level' => $risk, 'version' => $role->version + 1, 'updated_at' => $now, 'updated_by' => $by]);

            $this->audit->record('core.role.permissions_changed', ['added' => $added, 'removed' => $removed], [
                'hotel_id' => $role->hotel_id, 'subject_type' => 'core.role', 'subject_id' => $role->id,
            ]);
            $this->outbox->publish(new CoreEvent('RoleDefinitionChanged', 'core.role', $role->id, ['role_id' => $role->id, 'added' => $added, 'removed' => $removed], $role->hotel_id));
        });
        $this->versions->bumpGlobal();
    }

    /** Atur level satu modul untuk satu peran jabatan (null = Tidak ada). */
    public function setJobLevel(string $jobRef, ?string $hotelId, string $module, ?string $levelRef, ?string $by = null): void
    {
        $job = $this->findRole($jobRef, $hotelId);
        if ($job->kind !== 'job') {
            throw $this->invalid("Peran '{$job->code}' bukan peran jabatan.");
        }

        $level = null;
        if ($levelRef !== null) {
            $level = $this->findRole($levelRef, $hotelId);
            if ($level->kind !== 'module_level' || $level->module_code !== $module) {
                throw $this->invalid("'{$levelRef}' bukan level akses modul {$module}.");
            }
        }

        $previous = DB::table('role_inclusions as ri')->join('roles as r', 'r.id', '=', 'ri.child_role_id')
            ->where(['ri.parent_role_id' => $job->id, 'ri.module_code' => $module])->value('r.external_id');
        if ($previous === $level?->external_id) {
            return;
        }

        DB::transaction(function () use ($job, $module, $level, $previous, $by) {
            DB::table('role_inclusions')->where(['parent_role_id' => $job->id, 'module_code' => $module])->delete();
            if ($level !== null) {
                DB::table('role_inclusions')->insert([
                    'parent_role_id' => $job->id, 'child_role_id' => $level->id, 'module_code' => $module,
                    'dormant' => false, 'created_at' => $this->now(), 'created_by' => $by,
                ]);
            }
            $this->audit->record('core.role.module_level_changed', ['module' => $module, 'level' => ['from' => $previous, 'to' => $level?->external_id]], [
                'hotel_id' => $job->hotel_id, 'subject_type' => 'core.role', 'subject_id' => $job->id,
            ]);
            $this->outbox->publish(new CoreEvent('RoleDefinitionChanged', 'core.role', $job->id, [
                'role_id' => $job->id, 'module' => $module, 'from_level' => $previous, 'to_level' => $level?->external_id,
            ], $job->hotel_id));
        });
        $this->versions->bumpGlobal();
    }

    // ================================================================ wizard akses awal (§5.7.4)

    /** @return array{module: string, levels: list<array<string, mixed>>, rows: list<array<string, mixed>>, dormant: int} */
    public function proposeInitialAccess(string $module, ?string $hotelId = null): array
    {
        $defaults = json_decode((string) DB::table('system_state')->where('key', 'access_defaults:'.$module)->value('value'), true) ?: [];
        $levels = DB::table('roles')->where(['kind' => 'module_level', 'module_code' => $module, 'status' => 'active'])->orderBy('rank')
            ->get(['id', 'external_id', 'name', 'rank', 'max_risk_level'])->map(fn ($r) => (array) $r)->all();

        $jobs = DB::table('roles')->where(['kind' => 'job', 'status' => 'active'])
            ->where(fn ($q) => $q->whereNull('hotel_id')->when($hotelId, fn ($q) => $q->orWhere('hotel_id', $hotelId)))
            ->orderBy('code')->get();

        $rows = [];
        foreach ($jobs as $job) {
            $current = DB::table('role_inclusions as ri')->join('roles as r', 'r.id', '=', 'ri.child_role_id')
                ->where(['ri.parent_role_id' => $job->id, 'ri.module_code' => $module])->first(['r.external_id', 'ri.dormant']);
            $rows[] = [
                'role_id' => $job->id, 'code' => $job->code, 'name' => $job->name,
                'suggested' => $defaults[$job->code] ?? null,
                'current' => $current?->external_id, 'dormant' => (bool) ($current->dormant ?? false),
            ];
        }

        return ['module' => $module, 'levels' => $levels, 'rows' => $rows, 'dormant' => $this->installer->dormantCount($module)];
    }

    /**
     * Terapkan wizard: [kode jabatan => external_id level | null].
     *
     * @param  array<string, ?string>  $mapping
     * @return array{changed: int, affected_users: int, high_risk_levels: list<string>}
     */
    public function applyInitialAccess(string $module, ?string $hotelId, array $mapping, ?string $by = null): array
    {
        $changed = 0;
        $jobIds = [];
        $highRisk = [];

        foreach ($mapping as $jobCode => $levelRef) {
            $job = $this->findRole($jobCode, $hotelId);
            $before = DB::table('role_inclusions')->where(['parent_role_id' => $job->id, 'module_code' => $module])->value('child_role_id');
            $this->setJobLevel($job->id, $hotelId, $module, $levelRef, $by);
            $after = DB::table('role_inclusions')->where(['parent_role_id' => $job->id, 'module_code' => $module])->value('child_role_id');
            if ($before !== $after) {
                $changed++;
                $jobIds[] = $job->id;
                $risk = $after ? (string) DB::table('roles')->where('id', $after)->value('max_risk_level') : 'low';
                if (in_array($risk, ['high', 'critical'], true)) {
                    $highRisk[] = (string) $levelRef;
                }
            }
        }

        $affected = DB::table('user_role_scopes')->whereIn('role_id', $jobIds)->where('status', 'active')
            ->when($hotelId, fn ($q) => $q->where('hotel_id', $hotelId))->distinct()->count('user_id');

        return ['changed' => $changed, 'affected_users' => $affected, 'high_risk_levels' => array_values(array_unique($highRisk))];
    }

    public function restoreModuleAccess(string $module): int
    {
        return $this->installer->restore($module);
    }

    // ================================================================ alat bantu admin (§5.7.6)

    /** Level efektif per modul untuk satu user di satu hotel. */
    public function matrix(string $userId, string $hotelId): array
    {
        $resolved = $this->resolver->compute($userId, $hotelId);
        $out = [];
        foreach ($resolved['modules'] as $module => $entries) {
            usort($entries, fn ($a, $b) => ($b['rank'] ?? -1) <=> ($a['rank'] ?? -1));
            $out[$module] = [
                'level' => $entries[0]['level'] ?? null,
                'rank' => $entries[0]['rank'] ?? null,
                'sources' => array_values(array_unique(array_column($entries, 'source'))),
                'capped' => array_filter(array_column($entries, 'capped_at'), fn ($c) => $c !== null) !== [],
            ];
        }
        ksort($out);

        return $out;
    }

    public function compare(string $userA, string $userB, string $hotelId): array
    {
        $a = $this->matrix($userA, $hotelId);
        $b = $this->matrix($userB, $hotelId);
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $module) {
            $out[$module] = ['a' => $a[$module]['level'] ?? null, 'b' => $b[$module]['level'] ?? null, 'same' => ($a[$module]['level'] ?? null) === ($b[$module]['level'] ?? null)];
        }
        ksort($out);

        return $out;
    }

    /**
     * Salin akses: pratinjau (apply=false) atau terapkan. Hanya penugasan aktif di hotel tsb.
     *
     * @return list<array{role: string, scope: string, effect: string, status: string, id?: string, error?: string}>
     */
    public function copyAccess(string $fromUser, string $toUser, string $hotelId, bool $apply = false, ?string $by = null, ?string $reason = null): array
    {
        $source = DB::table('user_role_scopes as s')->join('roles as r', 'r.id', '=', 's.role_id')
            ->where(['s.user_id' => $fromUser, 's.hotel_id' => $hotelId, 's.status' => 'active'])
            ->get(['s.*', 'r.code as role_code']);
        $existing = DB::table('user_role_scopes')->where(['user_id' => $toUser, 'hotel_id' => $hotelId, 'active_flag' => 1])
            ->get()->map(fn ($r) => $r->role_id.'|'.$r->scope_key.'|'.$r->effect)->all();

        $result = [];
        foreach ($source as $s) {
            $row = ['role' => $s->role_code, 'scope' => $s->scope_key, 'effect' => $s->effect];
            if (in_array($s->role_id.'|'.$s->scope_key.'|'.$s->effect, $existing, true)) {
                $result[] = $row + ['status' => 'sudah_ada'];

                continue;
            }
            if (! $apply) {
                $result[] = $row + ['status' => 'akan_ditambah'];

                continue;
            }
            try {
                $id = $this->assign($toUser, $s->role_id, $hotelId, [
                    'property_id' => $s->property_id, 'department_id' => $s->department_id, 'valid_until' => $s->valid_until,
                    'effect' => $s->effect, 'reason' => $reason ?? 'Disalin dari pengguna lain', 'by' => $by,
                ]);
                $result[] = $row + ['status' => 'ditambah', 'id' => $id];
            } catch (ProblemException $e) {
                $result[] = $row + ['status' => 'gagal', 'error' => $e->getMessage()];
            }
        }

        return $result;
    }

    /**
     * Ubah massal: beri override level satu modul ke banyak user.
     *
     * @param  list<string>  $userIds
     * @return array<string, array{status: string, id?: string, error?: string}>
     */
    public function bulkSetLevel(array $userIds, string $hotelId, string $levelRef, array $opts = []): array
    {
        $out = [];
        foreach ($userIds as $userId) {
            try {
                $out[$userId] = ['status' => 'ok', 'id' => $this->assign($userId, $levelRef, $hotelId, $opts)];
            } catch (ProblemException $e) {
                $out[$userId] = ['status' => 'gagal', 'error' => $e->getMessage()];
            }
        }

        return $out;
    }

    // ================================================================ internal

    public function findRole(string $ref, ?string $hotelId): object
    {
        $role = DB::table('roles')->where('id', $ref)->orWhere('external_id', $ref)->first()
            ?? DB::table('roles')->where('code', $ref)->whereIn('hotel_key', array_filter([$hotelId, '~SYSTEM~']))
                ->orderByRaw('CASE WHEN hotel_id IS NULL THEN 1 ELSE 0 END')->first();

        if ($role === null || $role->status !== 'active') {
            throw $this->invalid("Peran '{$ref}' tidak ditemukan atau tidak aktif.");
        }
        if ($role->hotel_id !== null && $role->hotel_id !== $hotelId) {
            throw $this->invalid("Peran '{$ref}' milik hotel lain.");
        }

        return $role;
    }

    /** @return list<array{permission_a: string, permission_b: string, mode: string}> peringatan SoD mode warn */
    private function checkSod(string $userId, string $hotelId, object $role, ?string $propertyId, ?string $departmentId, ?string $reason): array
    {
        $before = array_column($this->resolver->compute($userId, $hotelId)['grants'], 'permission');
        $after = array_column($this->resolver->compute($userId, $hotelId, null, [[
            'id' => 'baru', 'role_id' => $role->id, 'property_id' => $propertyId, 'department_id' => $departmentId, 'effect' => 'grant',
        ]])['grants'], 'permission');
        $added = array_diff($after, $before);
        if ($added === []) {
            return [];
        }
        $after = array_flip($after);
        $added = array_flip($added);

        $rules = DB::table('sod_rules')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('hotel_id')->orWhere('hotel_id', $hotelId))->get();

        $blocked = [];
        $warnings = [];
        foreach ($rules as $r) {
            $hit = isset($after[$r->permission_a], $after[$r->permission_b])
                && (isset($added[$r->permission_a]) || isset($added[$r->permission_b]));
            if ($hit) {
                $item = ['permission_a' => $r->permission_a, 'permission_b' => $r->permission_b, 'mode' => $r->mode];
                $r->mode === 'block' ? $blocked[] = $item : $warnings[] = $item;
            }
        }

        if ($blocked !== []) {
            throw new ProblemException(409, 'sod_violation', 'Melanggar pemisahan tugas', 'Penugasan ini membuat satu orang memegang izin yang harus dipisah.', ['conflicts' => $blocked]);
        }
        if ($warnings !== [] && trim((string) $reason) === '') {
            throw new ProblemException(422, 'sod_reason_required', 'Alasan wajib diisi', 'Penugasan ini menimbulkan konflik pemisahan tugas (mode peringatan). Isi alasan untuk melanjutkan.', ['conflicts' => $warnings]);
        }

        return $warnings;
    }

    private function publishAccessChanged(string $userId, string $hotelId, object $role): void
    {
        $modules = $role->kind === 'job'
            ? DB::table('role_inclusions')->where('parent_role_id', $role->id)->pluck('module_code')->all()
            : array_filter([$role->module_code ?? null]);

        $this->outbox->publish(new CoreEvent('AccessChanged', 'core.user', $userId, [
            'user_id' => $userId, 'hotel_id' => $hotelId, 'modules' => array_values($modules), 'access_version' => $this->versions->userVersion($userId),
        ], $hotelId));
    }

    private function invalid(string $detail): ProblemException
    {
        return new ProblemException(422, 'access_invalid', 'Pengaturan akses tidak valid', $detail);
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
