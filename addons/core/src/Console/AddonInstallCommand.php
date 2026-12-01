<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Console\Concerns\PrintsPlan;

class AddonInstallCommand extends Command
{
    use PrintsPlan;

    protected $signature = 'sewaka:addon:install {codes : daftar kode, pisahkan koma} {--with-demo} {--yes}';

    protected $description = 'Pasang addon beserta dependensinya';

    public function handle(AddonManager $manager): int
    {
        $op = $manager->plan('install', array_filter(explode(',', $this->argument('codes'))), true, 'cli', (bool) $this->option('with-demo'));
        $this->printPlan($op);
        if (! $this->confirmPlan($op)) {
            $op->update(['status' => 'cancelled']);

            return self::FAILURE;
        }
        $manager->execute($op, $op->plan_hash);
        $this->info('Selesai. Aktifkan per hotel dengan sewaka:addon:enable.');

        return self::SUCCESS;
    }
}
