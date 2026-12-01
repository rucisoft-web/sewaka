<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Console\Concerns\PrintsPlan;

class AddonUninstallCommand extends Command
{
    use PrintsPlan;

    protected $signature = 'sewaka:addon:uninstall {codes : daftar kode, pisahkan koma} {--purge : lepas dan hapus data (perlu persetujuan orang kedua)} {--requested-by=cli} {--yes}';

    protected $description = 'Lepas addon (default: simpan data)';

    public function handle(AddonManager $manager): int
    {
        $op = $manager->plan('uninstall', array_filter(explode(',', $this->argument('codes'))), ! $this->option('purge'), (string) $this->option('requested-by'));
        $this->printPlan($op);
        if (! $this->confirmPlan($op)) {
            $op->update(['status' => 'cancelled']);

            return self::FAILURE;
        }

        $op = $manager->execute($op, $op->plan_hash);
        if ($op->status === 'pending_approval') {
            $this->warn("Menunggu persetujuan orang kedua: sewaka:addon:approve-purge {$op->getKey()} --approver=<id>");
        } else {
            $this->info('Addon dilepas. Data disimpan dan dipakai lagi bila dipasang ulang.');
        }

        return self::SUCCESS;
    }
}
