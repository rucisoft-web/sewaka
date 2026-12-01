<?php

namespace Sewaka\Core\Access;

use Illuminate\Support\Facades\DB;

/**
 * Versi akses untuk kunci cache izin efektif (§5.3):
 * - users.access_version naik saat penugasan/status user berubah,
 * - versi global naik saat definisi peran, level modul, atau inklusi jabatan berubah.
 */
class AccessVersion
{
    private const GLOBAL_KEY = 'access_global_version';

    public function cacheKey(string $userId, string $hotelId): string
    {
        $user = (int) DB::table('users')->where('id', $userId)->value('access_version');

        return "access:{$userId}:{$hotelId}:{$user}:{$this->global()}";
    }

    public function global(): int
    {
        return (int) json_decode((string) DB::table('system_state')->where('key', self::GLOBAL_KEY)->value('value'));
    }

    public function bumpUser(string ...$userIds): void
    {
        if ($userIds !== []) {
            DB::table('users')->whereIn('id', array_unique($userIds))->increment('access_version');
        }
    }

    public function bumpGlobal(): void
    {
        DB::table('system_state')->updateOrInsert(['key' => self::GLOBAL_KEY], [
            'value' => json_encode($this->global() + 1),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function userVersion(string $userId): int
    {
        return (int) DB::table('users')->where('id', $userId)->value('access_version');
    }
}
