<?php

namespace Sewaka\Pms\Contracts;

/**
 * Kontrak baca katalog kamar untuk addon lain (Housekeeping, Channel, Engineering).
 * Selalu dalam hotel aktif (HotelContext).
 */
interface RoomCatalog
{
    /** @return list<array{id: string, code: string, name: string, max_occupancy: int, room_count: int}> */
    public function roomTypes(bool $activeOnly = true): array;

    /** @return list<array{id: string, number: string, room_type_id: string, room_type_code: string, floor_code: ?string, status_fo: string, status_hk: string}> */
    public function rooms(?string $roomTypeId = null, bool $activeOnly = true): array;

    /** Jumlah kamar fisik aktif per tipe kamar: [room_type_id => jumlah]. */
    public function roomCountsByType(): array;
}
