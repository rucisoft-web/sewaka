<?php

namespace Sewaka\Core\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Sewaka\Core\Contracts\Tenancy\HotelContext;

/**
 * Global scope: setiap query model ber-scope hotel dibatasi ke hotel aktif.
 * Tanpa hotel aktif, query ditolak (gagal tertutup).
 */
class HotelScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $hotelId = app(HotelContext::class)->require();

        $builder->where($model->qualifyColumn('hotel_id'), $hotelId);
    }
}
