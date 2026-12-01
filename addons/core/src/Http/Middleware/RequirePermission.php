<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\Http\ProblemException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Periksa izin pada cakupan seluruh hotel aktif. Alias: sewaka.can:kode.izin
 * Pasang setelah sewaka.hotel. Untuk izin bercakupan department, periksa di
 * controller/policy dengan Scope::department() karena butuh data target.
 */
class RequirePermission
{
    public function __construct(private Authorizer $authorizer, private HotelContext $hotels) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if (! $this->authorizer->can($request->user(), $permission, Scope::hotel($this->hotels->require()))) {
            throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', "Anda tidak memiliki izin '{$permission}' di hotel ini.", ['permission' => $permission]);
        }

        return $next($request);
    }
}
