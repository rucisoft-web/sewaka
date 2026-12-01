<?php

namespace Sewaka\Core\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Addons\Models\Module;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Tenancy\HotelContext;

/**
 * Mesin otorisasi Core (§5.3). Default deny: tidak ada peran yang meloloskan
 * semua izin, termasuk Platform Admin. Modul memanggil Authorizer::can(),
 * tidak pernah memeriksa nama peran.
 */
class RbacAuthorizer implements Authorizer
{
    public function __construct(private AccessResolver $resolver, private HotelContext $hotels) {}

    public function can(Authenticatable $user, string $permission, Scope $scope): bool
    {
        return $this->explain((string) $user->getAuthIdentifier(), $permission, $scope)->allowed;
    }

    public function canAccessHotel(Authenticatable $user, string $hotelId): bool
    {
        $userId = (string) $user->getAuthIdentifier();
        if (DB::table('users')->where('id', $userId)->value('status') !== 'active') {
            return false;
        }
        $now = now('UTC')->format('Y-m-d H:i:s.u');

        return DB::table('user_role_scopes')
            ->where(['user_id' => $userId, 'hotel_id' => $hotelId, 'status' => 'active'])
            ->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))
            ->exists();
    }

    /** Sama dengan can(), tetapi mengembalikan alasan. $at = simulasi pada waktu tertentu (tanpa cache). */
    public function explain(string $userId, string $permission, Scope $scope, ?\DateTimeInterface $at = null): AccessDecision
    {
        $status = DB::table('users')->where('id', $userId)->value('status');
        if ($status !== 'active') {
            return AccessDecision::deny($status === null ? 'Pengguna tidak ditemukan.' : "Status pengguna '{$status}', bukan aktif.");
        }

        $current = $this->hotels->current();
        if ($current !== null && $current !== $scope->hotelId) {
            return AccessDecision::deny('Target berada di luar hotel aktif.');
        }

        $perm = DB::table('permissions')->where('code', $permission)->first();
        if ($perm === null || $perm->deprecated_at !== null) {
            return AccessDecision::deny("Izin '{$permission}' tidak dikenal atau sudah tidak dipakai.");
        }

        if (! $this->moduleEnabled($perm->module_code, $scope->hotelId)) {
            return AccessDecision::deny("Modul '{$perm->module_code}' tidak terpasang atau tidak aktif untuk hotel ini.");
        }

        if ($perm->scope_type === 'self' && $scope->ownerUserId !== null && $scope->ownerUserId !== $userId) {
            return AccessDecision::deny('Izin ini hanya berlaku untuk data milik sendiri.');
        }

        $resolved = $at === null ? $this->resolver->resolve($userId, $scope->hotelId) : $this->resolver->compute($userId, $scope->hotelId, $at);
        $matching = array_values(array_filter($resolved['grants'], fn ($g) => $g['permission'] === $permission));
        if ($matching === []) {
            return AccessDecision::deny('Tidak ada jabatan, override, atau peran aktif yang memberi izin ini di hotel tersebut.');
        }

        $paths = $scope->departmentId !== null
            ? DB::table('departments')->where('hotel_id', $scope->hotelId)->pluck('path', 'id')->all()
            : [];

        foreach ($matching as $g) {
            if (AccessResolver::covers($g['property_id'], $g['department_id'], $scope->propertyId, $scope->departmentId, $paths)) {
                return new AccessDecision(true, ["Diizinkan lewat {$g['source']}."], $g['source'], $g['assignment_id']);
            }
        }

        return AccessDecision::deny('Izin ada, tetapi hanya untuk cakupan lain: '.implode('; ', array_map(
            fn ($g) => $g['source'].' ['.($g['property_id'] ?? '*').':'.($g['department_id'] ?? '*').']',
            $matching,
        )).'.');
    }

    private function moduleEnabled(string $module, string $hotelId): bool
    {
        if ($module === 'core') {
            return true;
        }

        return Module::query()->whereKey($module)->whereIn('state', ['installed', 'to_upgrade'])->exists()
            && DB::table('hotel_modules')->where(['hotel_id' => $hotelId, 'module_code' => $module, 'enabled' => true])->exists();
    }
}
