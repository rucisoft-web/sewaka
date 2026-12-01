<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Addons\Models\ModuleOperation;

class AddonRetryCommand extends Command
{
    protected $signature = 'sewaka:addon:retry {operation}';

    protected $description = 'Lanjutkan operasi addon yang gagal dari langkah terakhir yang belum selesai';

    public function handle(AddonManager $manager): int
    {
        $manager->execute(ModuleOperation::query()->findOrFail($this->argument('operation')));
        $this->info('Operasi selesai.');

        return self::SUCCESS;
    }
}
