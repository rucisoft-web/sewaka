<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\Models\ModuleOperation;

class AddonApprovePurgeCommand extends Command
{
    protected $signature = 'sewaka:addon:approve-purge {operation} {--approver= : ID penyetuju (harus berbeda dari pengaju)}';

    protected $description = 'Setujui dan jalankan "lepas dan hapus data"';

    public function handle(AddonManager $manager): int
    {
        $approver = (string) $this->option('approver');
        if ($approver === '') {
            $this->error('--approver wajib diisi.');

            return self::FAILURE;
        }
        $manager->approvePurge(ModuleOperation::query()->findOrFail($this->argument('operation')), $approver);
        $this->info('Data addon diarsipkan dan dihapus.');

        return self::SUCCESS;
    }
}
