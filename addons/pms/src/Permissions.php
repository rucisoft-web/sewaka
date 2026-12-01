<?php

namespace Sewaka\Pms;

/**
 * Kode izin PMS. Level dan metadatanya ada di data/access_levels.php
 * (dibaca Pusat Hak Akses Core); kelas ini hanya konstanta untuk kode.
 */
final class Permissions
{
    public const ROOM_VIEW = 'pms.room.view';

    public const ROOM_MANAGE = 'pms.room.manage';

    public const AVAILABILITY_VIEW = 'pms.availability.view';

    public const RESERVATION_OVERBOOK = 'pms.reservation.overbook';

    /** @return array<string, string> kode => nama */
    public static function all(): array
    {
        return [
            self::ROOM_VIEW => 'Lihat tipe kamar, lantai, dan kamar',
            self::ROOM_MANAGE => 'Kelola tipe kamar, lantai, dan kamar',
            self::AVAILABILITY_VIEW => 'Lihat ketersediaan kamar',
            self::RESERVATION_OVERBOOK => 'Menerima reservasi melebihi kapasitas sampai batas overbooking',
        ];
    }
}
