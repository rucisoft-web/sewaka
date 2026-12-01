<?php

namespace Sewaka\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Sewaka\Core\Identity\AuthService;
use Sewaka\Core\Identity\IdentityService;
use Sewaka\Core\Identity\UserPresenter;

class AuthController extends Controller
{
    use ValidatesInput;

    public function __construct(private AuthService $auth) {}

    /** POST /auth/login */
    public function login(Request $request): JsonResponse
    {
        $data = $this->input($request, [
            'login' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($this->auth->login(
            $data['login'], $data['password'], $request->ip(), $request->userAgent(), $data['device_id'] ?? null, $data['device_name'] ?? null,
        ));
    }

    /** POST /auth/mfa/verify */
    public function verifyMfa(Request $request): JsonResponse
    {
        $data = $this->input($request, ['mfa_token' => ['required', 'string', 'max:2000'], 'code' => ['required', 'string', 'max:20']]);

        return response()->json($this->auth->verifyMfa($data['mfa_token'], $data['code'], $request->ip(), $request->userAgent()));
    }

    /** POST /auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user(), $request->ip(), $request->userAgent());

        return response()->json(['ok' => true]);
    }

    /** POST /invitations/{token}/accept (tanpa login) */
    public function acceptInvitation(Request $request, IdentityService $identity, string $token): JsonResponse
    {
        $data = $this->input($request, ['password' => ['required', 'string', 'max:200'], 'username' => ['nullable', 'string', 'max:60']]);
        $user = $identity->acceptInvitation($token, $data['password'], $data['username'] ?? null);

        return response()->json(['ok' => true, 'user' => UserPresenter::self($user)]);
    }
}
