<?php

namespace Sewaka\Core\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;

/**
 * Implementasi sementara: menolak semua izin (default deny, §5.3).
 * Diganti oleh implementasi RBAC + cakupan pada PR RBAC.
 */
class DenyAllAuthorizer implements Authorizer
{
    public function can(Authenticatable $user, string $permission, Scope $scope): bool
    {
        return false;
    }

    public function canAccessHotel(Authenticatable $user, string $hotelId): bool
    {
        return false;
    }
}
