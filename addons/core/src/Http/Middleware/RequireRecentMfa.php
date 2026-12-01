<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sewaka\Core\Identity\AuthService;
use Sewaka\Core\Support\Http\ProblemException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up MFA untuk aksi sensitif (§9.3): MFA harus diverifikasi dalam 15 menit terakhir
 * pada token/sesi ini. Alias: sewaka.mfa (opsional: sewaka.mfa:5 untuk 5 menit).
 */
class RequireRecentMfa
{
    public function __construct(private AuthService $auth) {}

    public function handle(Request $request, Closure $next, ?string $minutes = null): Response
    {
        $user = $request->user();
        if (! $user->hasMfa()) {
            throw new ProblemException(403, 'mfa_enrollment_required', 'MFA belum dipasang', 'Aksi ini mewajibkan MFA. Pasang MFA dari menu profil.');
        }
        $window = (int) ($minutes ?? config('sewaka.auth.step_up_minutes', 15));
        $verified = $this->auth->mfaVerifiedAt($user);
        if ($verified === null || $verified->getTimestamp() < now()->subMinutes($window)->getTimestamp()) {
            throw new ProblemException(403, 'mfa_step_up_required', 'Konfirmasi MFA diperlukan', "Masukkan kode autentikator untuk melanjutkan (berlaku {$window} menit).");
        }

        return $next($request);
    }
}
