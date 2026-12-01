<?php

namespace Sewaka\Core\Console\Concerns;

use Illuminate\Support\Facades\DB;
use RuntimeException;

trait ResolvesAccessTargets
{
    protected function userId(string $ref): string
    {
        $id = DB::table('users')->where('id', $ref)->orWhere('email', $ref)->value('id');

        return $id ?? throw new RuntimeException("Pengguna '{$ref}' tidak ditemukan.");
    }

    protected function hotelId(?string $ref): string
    {
        if ($ref === null || $ref === '') {
            throw new RuntimeException('Opsi --hotel wajib diisi (kode hotel).');
        }
        $id = DB::table('hotels')->where('code', $ref)->orWhere('id', $ref)->value('id');

        return $id ?? throw new RuntimeException("Hotel '{$ref}' tidak ditemukan.");
    }

    protected function departmentId(?string $ref, string $hotelId): ?string
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        $id = DB::table('departments')->where('hotel_id', $hotelId)->where(fn ($q) => $q->where('code', $ref)->orWhere('id', $ref))->value('id');

        return $id ?? throw new RuntimeException("Department '{$ref}' tidak ditemukan di hotel ini.");
    }

    protected function propertyId(?string $ref, string $hotelId): ?string
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        $id = DB::table('properties')->where('hotel_id', $hotelId)->where(fn ($q) => $q->where('code', $ref)->orWhere('id', $ref))->value('id');

        return $id ?? throw new RuntimeException("Gedung '{$ref}' tidak ditemukan di hotel ini.");
    }
}
