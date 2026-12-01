<?php

namespace Sewaka\Core\Contracts\Organization;

/**
 * Pencarian department untuk addon (mis. untuk menyusun Scope otorisasi).
 * Kode department per hotel: 'FO', 'HK', 'FB', 'ENG', 'ACC', 'HRD', 'SEC' (§11.2).
 */
interface DepartmentDirectory
{
    /** ID department aktif berdasarkan kode, atau null bila tidak ada. */
    public function idByCode(string $hotelId, string $code): ?string;

    /** Apakah $departmentId sama dengan atau berada di bawah $ancestorId. */
    public function isWithin(string $hotelId, string $departmentId, string $ancestorId): bool;
}
