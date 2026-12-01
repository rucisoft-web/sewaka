<?php

namespace Sewaka\Core\Support\Http;

use RuntimeException;

/** Error API dengan kode stabil, dirender sebagai RFC 9457 Problem Details (§4.8). */
class ProblemException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly string $title,
        ?string $detail = null,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($detail ?? $title);
    }
}
