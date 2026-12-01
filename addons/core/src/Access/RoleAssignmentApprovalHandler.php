<?php

namespace Sewaka\Core\Access;

use Sewaka\Core\Contracts\Approval\ApprovalHandler;

/** Mengaktifkan penugasan peran berisiko tinggi setelah disetujui (§5.2, §10.3). */
class RoleAssignmentApprovalHandler implements ApprovalHandler
{
    public const ACTION = 'core.role_assignment';

    public function __construct(private AccessCenter $access) {}

    public function execute(array $request): void
    {
        $this->access->activatePending($request['subject_id'], $request['status'] === 'executed' ? null : $request['id']);
    }

    public function closed(array $request, string $status): void
    {
        $this->access->closePending($request['subject_id'], $status);
    }
}
