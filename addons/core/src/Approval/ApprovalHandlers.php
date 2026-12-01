<?php

namespace Sewaka\Core\Approval;

/** Registry action_code → kelas ApprovalHandler (diisi AddonServiceProvider::approvalHandlers()). */
class ApprovalHandlers
{
    /** @var array<string, class-string> */
    private array $handlers = [];

    public function register(string $actionCode, string $handlerClass): void
    {
        $this->handlers[$actionCode] = $handlerClass;
    }

    public function handlerFor(string $actionCode): ?string
    {
        return $this->handlers[$actionCode] ?? null;
    }

    /** @return array<string, class-string> */
    public function all(): array
    {
        return $this->handlers;
    }
}
