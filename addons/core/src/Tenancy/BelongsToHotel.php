<?php

namespace Sewaka\Core\Tenancy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Domain\Organization\Hotel;

/**
 * Pasang pada model data operasional (spesifikasi §4.1):
 * - query otomatis dibatasi ke hotel aktif,
 * - hotel_id terisi otomatis saat membuat record,
 * - mengubah hotel_id record yang sudah ada ditolak.
 *
 * @mixin Model
 */
trait BelongsToHotel
{
    public static function bootBelongsToHotel(): void
    {
        static::addGlobalScope(new HotelScope);

        static::creating(function (Model $model): void {
            $current = app(HotelContext::class)->require();

            if (empty($model->getAttribute('hotel_id'))) {
                $model->setAttribute('hotel_id', $current);
            } elseif ($model->getAttribute('hotel_id') !== $current) {
                throw new MissingHotelContextException('Record tidak boleh dibuat untuk hotel di luar hotel aktif.');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('hotel_id')) {
                throw new MissingHotelContextException('hotel_id tidak boleh diubah.');
            }
        });
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }
}
