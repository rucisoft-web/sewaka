<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Domain\Organization\Hotel;

class AddonEnableCommand extends Command
{
    protected $signature = 'sewaka:addon:enable {code} {--hotel= : kode hotel, mis. GPCH}';

    protected $description = 'Aktifkan addon terpasang untuk satu hotel';

    public function handle(AddonManager $manager): int
    {
        $hotel = Hotel::query()->where('code', (string) $this->option('hotel'))->firstOrFail();
        $manager->enableForHotel($this->argument('code'), $hotel->getKey());
        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
