<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Approval\DatabaseApprovalService;

class ApprovalExpireCommand extends Command
{
    protected $signature = 'sewaka:approval:expire';

    protected $description = 'Tutup permintaan persetujuan yang lewat batas waktu (dijadwalkan tiap menit)';

    public function handle(DatabaseApprovalService $approvals): int
    {
        $this->info($approvals->expireDue().' permintaan kedaluwarsa.');

        return self::SUCCESS;
    }
}
