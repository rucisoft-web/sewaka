<?php

namespace Sewaka\Pms\Contracts;

use Sewaka\Pms\Inventory\InventoryNight;

/**
 * Kontrak baca ketersediaan untuk addon lain (Channel M17, Revenue M04).
 * Selalu dalam hotel aktif. Malam = tanggal datang s.d. sehari sebelum berangkat.
 */
interface AvailabilityQuery
{
    /**
     * @param  string  $from  tanggal malam pertama (Y-m-d)
     * @param  string  $to  tanggal malam terakhir (Y-m-d), inklusif
     * @return list<InventoryNight>
     */
    public function forRange(string $from, string $to, ?string $roomTypeId = null): array;

    /** Jumlah kamar terkecil yang tersedia di seluruh malam menginap [arrival, departure). */
    public function availableForStay(string $roomTypeId, string $arrival, string $departure): int;
}
