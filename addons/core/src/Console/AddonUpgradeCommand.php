<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\Models\Module;
use Sewaka\Core\Console\Concerns\PrintsPlan;

class AddonUpgradeCommand extends Command
{
    use PrintsPlan;

    protected $signature = 'sewaka:addon:upgrade {codes? : daftar kode, pisahkan koma} {--all} {--yes}';

    protected $description = 'Upgrade addon yang versinya lebih baru dari yang terpasang';

    public function handle(AddonManager $manager): int
    {
        $manager->scan();
        $codes = $this->option('all')
            ? Module::query()->where('state', 'to_upgrade')->pluck('code')->all()
            : array_filter(explode(',', (string) $this->argument('codes')));

        if ($codes === []) {
            $this->info('Tidak ada addon yang perlu di-upgrade.');

            return self::SUCCESS;
        }

        $op = $manager->plan('upgrade', $codes);
        $this->printPlan($op);
        if (! $this->confirmPlan($op)) {
            $op->update(['status' => 'cancelled']);

            return self::FAILURE;
        }
        $manager->execute($op, $op->plan_hash);
        $this->info('Upgrade selesai.');

        return self::SUCCESS;
    }
}
