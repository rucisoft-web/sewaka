<?php

namespace Sewaka\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Laravel\Sanctum\PersonalAccessToken;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Identity\AuthEvents;
use Sewaka\Core\Identity\AuthService;
use Sewaka\Core\Identity\UserPresenter;
use Sewaka\Core\Support\Http\ProblemException;

class MeController extends Controller
{
    use ValidatesInput;

    public function __construct(private AuthService $auth) {}

    /** GET /me */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(UserPresenter::self($user) + ['mfa_required' => $this->auth->mfaRequired($user)]);
    }

    /** GET /me/access?hotel_id= — level efektif per modul di satu hotel. */
    public function access(Request $request, Authorizer $authorizer, AccessCenter $access): JsonResponse
    {
        $data = $this->input($request, ['hotel_id' => ['required', 'string', 'size:26']]);
        $user = $request->user();
        if (! $authorizer->canAccessHotel($user, $data['hotel_id'])) {
            throw new ProblemException(403, 'hotel_access_denied', 'Akses hotel ditolak', 'Anda tidak memiliki akses ke hotel ini.');
        }

        return response()->json(['hotel_id' => $data['hotel_id'], 'modules' => $access->matrix($user->getKey(), $data['hotel_id'])]);
    }

    /** POST /me/mfa — mulai pasang MFA. */
    public function beginMfa(Request $request): JsonResponse
    {
        return response()->json($this->auth->beginMfa($request->user()));
    }

    /** POST /me/mfa/confirm */
    public function confirmMfa(Request $request): JsonResponse
    {
        $data = $this->input($request, ['code' => ['required', 'string', 'max:20']]);

        return response()->json(['ok' => true, 'recovery_codes' => $this->auth->confirmMfaSetup($request->user(), $data['code'])]);
    }

    /** DELETE /me/mfa */
    public function disableMfa(Request $request): JsonResponse
    {
        $data = $this->input($request, ['code' => ['required', 'string', 'max:20']]);
        $this->auth->disableMfa($request->user(), $data['code']);

        return response()->json(['ok' => true]);
    }

    /** POST /me/mfa/step-up */
    public function stepUp(Request $request): JsonResponse
    {
        $data = $this->input($request, ['code' => ['required', 'string', 'max:20']]);
        $this->auth->stepUp($request->user(), $data['code'], $request->ip(), $request->userAgent());

        return response()->json(['ok' => true, 'valid_minutes' => (int) config('sewaka.auth.step_up_minutes', 15)]);
    }

    /** GET /me/tokens — perangkat yang sedang login. */
    public function tokens(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();

        return response()->json(['data' => $user->tokens()->orderByDesc('id')->get()->map(fn (PersonalAccessToken $t) => [
            'id' => $t->getKey(),
            'name' => $t->name,
            'device_id' => $t->getAttribute('device_id'),
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
            'current' => $current instanceof PersonalAccessToken && $current->getKey() === $t->getKey(),
        ])->values()]);
    }

    /** DELETE /me/tokens/{id} — keluarkan satu perangkat. */
    public function revokeToken(Request $request, AuthEvents $events, int $id): JsonResponse
    {
        $user = $request->user();
        $deleted = $user->tokens()->whereKey($id)->delete();
        if ($deleted === 0) {
            throw new ProblemException(404, 'not_found', 'Tidak ditemukan', 'Perangkat tidak ditemukan.');
        }
        $events->record('token_revoked', $user->getKey(), null, $request->ip(), $request->userAgent());

        return response()->json(['ok' => true]);
    }
}
