<?php

namespace Sewaka\Core\Console;

/** Daftar perintah sewaka:* (didaftarkan oleh CoreServiceProvider). */
final class AddonCommands
{
    /** @return list<class-string> */
    public static function all(): array
    {
        return [
            AddonScanCommand::class,
            AddonListCommand::class,
            AddonPlanCommand::class,
            AddonInstallCommand::class,
            AddonUpgradeCommand::class,
            AddonUninstallCommand::class,
            AddonApprovePurgeCommand::class,
            AddonRetryCommand::class,
            AddonEnableCommand::class,
            AddonDisableCommand::class,
            AuditVerifyCommand::class,
            OutboxDispatchCommand::class,
            OutboxReplayCommand::class,
            AccessExplainCommand::class,
            AccessMatrixCommand::class,
            AccessAssignCommand::class,
            AccessRevokeCommand::class,
            AccessInitialCommand::class,
            AccessExpireCommand::class,
            ApprovalListCommand::class,
            ApprovalDecideCommand::class,
            ApprovalExpireCommand::class,
        ];
    }
}
