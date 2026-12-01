<?php

namespace Sewaka\Pms;

/**
 * Kode izin PMS. Didaftarkan ke tabel permissions lewat file data setelah modul
 * hak akses (RBAC) Core tersedia; sampai saat itu diperiksa lewat Authorizer saja.
 */
final class Permissions
{
    public const ROOM_VIEW = 'pms.room.view';

    public const ROOM_MANAGE = 'pms.room.manage';

    /** @return array<string, string> kode => nama */
    public static function all(): array
    {
        return [
            self::ROOM_VIEW => 'Lihat tipe kamar, lantai, dan kamar',
            self::ROOM_MANAGE => 'Kelola tipe kamar, lantai, dan kamar',
        ];
    }
}
