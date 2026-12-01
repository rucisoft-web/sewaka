<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Console\Concerns\PrintsPlan;

class AddonPlanCommand extends Command
{
    use PrintsPlan;

    protected $signature = 'sewaka:addon:plan {operation : install|upgrade|uninstall} {codes : daftar kode, pisahkan koma} {--purge : uninstall dan hapus data}';

    protected $description = 'Tampilkan rencana operasi addon tanpa menjalankannya (dry-run)';

    public function handle(AddonManager $manager): int
    {
        $op = $manager->plan($this->argument('operation'), array_filter(explode(',', $this->argument('codes'))), ! $this->option('purge'));
        $this->printPlan($op);
        $op->update(['status' => 'cancelled']);

        return self::SUCCESS;
    }
}
