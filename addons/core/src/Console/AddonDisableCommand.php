<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Domain\Organization\Hotel;

class AddonDisableCommand extends Command
{
    protected $signature = 'sewaka:addon:disable {code} {--hotel= : kode hotel, mis. GPCH}';

    protected $description = 'Nonaktifkan addon untuk satu hotel';

    public function handle(AddonManager $manager): int
    {
        $hotel = Hotel::query()->where('code', (string) $this->option('hotel'))->firstOrFail();
        $manager->disableForHotel($this->argument('code'), $hotel->getKey());
        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
