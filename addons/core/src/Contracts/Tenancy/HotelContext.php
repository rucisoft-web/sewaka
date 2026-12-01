<?php

namespace Sewaka\Core\Contracts\Tenancy;

/**
 * Hotel aktif untuk request atau job saat ini (spesifikasi §4.1).
 *
 * Semua query model ber-scope hotel bergantung pada nilai ini. Bila hotel
 * belum ditetapkan, model ber-scope melempar MissingHotelContextException
 * (gagal tertutup, tidak pernah mengembalikan data semua hotel).
 */
interface HotelContext
{
    /** ULID hotel aktif, atau null bila belum ditetapkan. */
    public function current(): ?string;

    /** ULID hotel aktif; melempar MissingHotelContextException bila kosong. */
    public function require(): string;

    public function set(string $hotelId): void;

    public function clear(): void;

    /**
     * Jalankan $callback dengan hotel tertentu sebagai konteks, lalu
     * kembalikan konteks sebelumnya (juga saat terjadi exception).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(string $hotelId, callable $callback): mixed;
}
