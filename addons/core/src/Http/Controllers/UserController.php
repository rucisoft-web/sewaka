<?php

namespace Sewaka\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Identity\IdentityService;
use Sewaka\Core\Identity\UserPresenter;

/** Admin pengguna per hotel aktif (header X-Hotel-Id). */
class UserController extends Controller
{
    use ValidatesInput;

    public function __construct(private IdentityService $identity, private Authorizer $authorizer, private HotelContext $hotels) {}

    /**
     * GET /users — hanya pengguna di department yang boleh dilihat (izin core.user.view bercakupan department).
     * Email/telepon tampil utuh hanya dengan core.user.view_pii pada cakupan yang sama.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->input($request, ['status' => ['nullable', 'in:invited,active,suspended,revoked'], 'q' => ['nullable', 'string', 'max:100']]);
        $hotel = $this->hotels->require();
        $viewer = $request->user();

        $departments = DB::table('user_assignments')->where('hotel_id', $hotel)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now('UTC')->format('Y-m-d H:i:s.u')))
            ->orderBy('is_primary')->pluck('department_id', 'user_id')->all(); // baris utama ditulis terakhir

        $query = User::query()->where(fn ($q) => $q->where('hotel_id', $hotel)->orWhereIn('id', array_keys($departments)))->orderBy('name');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['q'])) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $filters['q']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('username', 'like', $term));
        }

        $rows = [];
        foreach ($query->limit(500)->get() as $user) {
            $dept = $departments[$user->getKey()] ?? null;
            $scope = $dept !== null ? Scope::department($hotel, $dept) : Scope::hotel($hotel);
            if (! $this->authorizer->can($viewer, 'core.user.view', $scope)) {
                continue;
            }
            $rows[] = UserPresenter::admin($user, $this->authorizer->can($viewer, 'core.user.view_pii', $scope), $dept);
        }

        return response()->json(['data' => $rows]);
    }

    /** POST /users/invitations */
    public function invite(Request $request): JsonResponse
    {
        $result = $this->identity->invite($this->hotels->require(), $request->all(), $request->user());

        return response()->json($result, 201);
    }

    /** POST /users/{id}/invitations/resend */
    public function resend(Request $request, string $id): JsonResponse
    {
        $data = $this->input($request, ['channel' => ['nullable', 'in:email,link']]);

        return response()->json($this->identity->resendInvitation($id, $this->hotels->require(), $request->user(), $data['channel'] ?? null));
    }

    /** POST /users/{id}/status — suspend, aktifkan kembali, atau cabut. */
    public function status(Request $request, string $id): JsonResponse
    {
        $data = $this->input($request, [
            'status' => ['required', 'in:active,suspended,revoked'],
            'reason' => ['required', 'string', 'max:255'],
            'version' => ['nullable', 'integer'],
        ]);
        $user = $this->identity->changeStatus($id, $this->hotels->require(), $data['status'], $data['reason'], $request->user(), $data['version'] ?? null);

        return response()->json(['id' => $user->getKey(), 'status' => $user->status, 'version' => (int) $user->version]);
    }

    /** POST /users/{id}/mfa/reset */
    public function resetMfa(Request $request, string $id): JsonResponse
    {
        $data = $this->input($request, ['reason' => ['required', 'string', 'max:255']]);
        $this->identity->resetMfa($id, $this->hotels->require(), $data['reason'], $request->user());

        return response()->json(['ok' => true]);
    }
}
