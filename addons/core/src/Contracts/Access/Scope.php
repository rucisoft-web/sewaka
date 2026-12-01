<?php

namespace Sewaka\Core\Contracts\Access;

/**
 * Target otorisasi: data di hotel/gedung/departemen mana yang disentuh.
 */
final class Scope
{
    public function __construct(
        public readonly string $hotelId,
        public readonly ?string $propertyId = null,
        public readonly ?string $departmentId = null,
        public readonly ?string $ownerUserId = null,
    ) {}

    public static function hotel(string $hotelId): self
    {
        return new self($hotelId);
    }

    public static function department(string $hotelId, string $departmentId): self
    {
        return new self($hotelId, null, $departmentId);
    }
}
