<?php

namespace Sewaka\Core\Support;

use Illuminate\Support\Str;

/** Correlation ID untuk request/job saat ini (§4.7). */
class Correlation
{
    private ?string $id = null;

    public function id(): string
    {
        return $this->id ??= (string) Str::ulid();
    }

    public function set(string $id): void
    {
        $this->id = $id;
    }

    public function reset(): void
    {
        $this->id = null;
    }
}
