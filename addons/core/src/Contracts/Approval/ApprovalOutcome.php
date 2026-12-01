<?php

namespace Sewaka\Core\Contracts\Approval;

/** status: executed | pending | rejected | cancelled | failed */
final class ApprovalOutcome
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $requestId = null,
        public readonly ?string $message = null,
    ) {}

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isExecuted(): bool
    {
        return $this->status === 'executed';
    }
}
