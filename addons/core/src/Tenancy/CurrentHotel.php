<?php

namespace Sewaka\Core\Tenancy;

use Sewaka\Core\Contracts\Tenancy\HotelContext;

class CurrentHotel implements HotelContext
{
    private ?string $hotelId = null;

    public function current(): ?string
    {
        return $this->hotelId;
    }

    public function require(): string
    {
        return $this->hotelId ?? throw new MissingHotelContextException;
    }

    public function set(string $hotelId): void
    {
        $this->hotelId = $hotelId;
    }

    public function clear(): void
    {
        $this->hotelId = null;
    }

    public function run(string $hotelId, callable $callback): mixed
    {
        $previous = $this->hotelId;
        $this->hotelId = $hotelId;

        try {
            return $callback();
        } finally {
            $this->hotelId = $previous;
        }
    }
}
