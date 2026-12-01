<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\AddonRepository;

class AddonScanCommand extends Command
{
    protected $signature = 'sewaka:addon:scan';

    protected $description = 'Perbarui daftar app (pindai addons path)';

    public function handle(AddonManager $manager, AddonRepository $repository): int
    {
        $manager->scan();
        foreach ($repository->invalid as $dir => $error) {
            $this->warn("Dilewati {$dir}: {$error}");
        }
        $this->info('Daftar app diperbarui.');

        return self::SUCCESS;
    }
}
