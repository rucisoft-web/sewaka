<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Domain\Organization\Hotel;
use Sewaka\Core\Support\Http\ProblemException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menetapkan hotel aktif dari header X-Hotel-Id (API) atau sesi (admin web).
 * Pengguna tanpa penugasan aktif di hotel itu ditolak 403 hotel_access_denied.
 */
class ResolveHotelContext
{
    public function __construct(private HotelContext $context, private Authorizer $authorizer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $hotelId = $request->headers->get('X-Hotel-Id')
            ?? ($request->hasSession() ? $request->session()->get('sewaka.active_hotel_id') : null);

        if (! is_string($hotelId) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $hotelId) !== 1) {
            throw new ProblemException(400, 'hotel_required', 'Hotel aktif wajib dipilih', 'Kirim header X-Hotel-Id berisi ULID hotel.');
        }

        $hotel = Hotel::query()->find($hotelId);
        $user = $request->user();

        if ($hotel === null || $user === null || ! $hotel->isActive() || ! $this->authorizer->canAccessHotel($user, $hotel->getKey())) {
            throw new ProblemException(403, 'hotel_access_denied', 'Akses hotel ditolak', 'Anda tidak memiliki akses ke hotel ini.');
        }

        $this->context->set($hotel->getKey());

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
