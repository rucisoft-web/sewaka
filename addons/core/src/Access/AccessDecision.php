<?php

namespace Sewaka\Core\Access;

/** Hasil pemeriksaan izin beserta alasannya (untuk simulasi dan sewaka:access:explain). */
final class AccessDecision
{
    /** @param  list<string>  $reasons */
    public function __construct(
        public readonly bool $allowed,
        public readonly array $reasons,
        public readonly ?string $via = null,
        public readonly ?string $assignmentId = null,
    ) {}

    public static function deny(string ...$reasons): self
    {
        return new self(false, array_values($reasons));
    }

    /** @return array{allowed: bool, reasons: list<string>, via: ?string, assignment_id: ?string} */
    public function toArray(): array
    {
        return ['allowed' => $this->allowed, 'reasons' => $this->reasons, 'via' => $this->via, 'assignment_id' => $this->assignmentId];
    }
}
