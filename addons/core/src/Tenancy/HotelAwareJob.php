<?php

namespace Sewaka\Core\Tenancy;

use Sewaka\Core\Contracts\Tenancy\HotelContext;

/**
 * Untuk job antrean yang menyentuh data hotel. Simpan hotel_id di properti
 * $hotelId saat dispatch, lalu bungkus logika dengan $this->withinHotel().
 */
trait HotelAwareJob
{
    public string $hotelId;

    protected function withinHotel(callable $callback): mixed
    {
        return app(HotelContext::class)->run($this->hotelId, $callback);
    }
}
