<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sewaka\Core\Support\Http\ProblemException;
use Symfony\Component\HttpFoundation\Response;

/** Tolak pengguna yang tidak berstatus aktif (lapisan kedua setelah pemeriksaan token Sanctum). Alias: sewaka.active */
class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            throw new ProblemException(401, 'unauthenticated', 'Belum login', 'Silakan login terlebih dahulu.');
        }
        if (($user->status ?? null) !== 'active') {
            throw new ProblemException(403, 'account_inactive', 'Akun tidak aktif', 'Akun ini sedang ditangguhkan atau sudah dicabut.');
        }

        return $next($request);
    }
}
