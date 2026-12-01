<?php

namespace Sewaka\Core\Addons;

final class RetentionResult
{
    public function __construct(public readonly bool $ok, public readonly ?string $reason = null) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function blocked(string $reason): self
    {
        return new self(false, $reason);
    }
}
