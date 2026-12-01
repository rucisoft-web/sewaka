<?php

namespace Sewaka\Core\Contracts\Access;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Satu-satunya cara modul memeriksa izin (spesifikasi §5.3).
 *
 * Policy Laravel di setiap addon memanggil can(), tidak pernah mengecek
 * nama peran secara langsung. Implementasi RBAC + cakupan menyusul di
 * PR RBAC; sampai saat itu Core memasang DenyAllAuthorizer (gagal tertutup).
 */
interface Authorizer
{
    /**
     * @param  string  $permission  Kode izin, mis. 'pms.reservation.create'
     */
    public function can(Authenticatable $user, string $permission, Scope $scope): bool;

    /** Apakah pengguna punya setidaknya satu penugasan aktif di hotel ini. */
    public function canAccessHotel(Authenticatable $user, string $hotelId): bool;
}
