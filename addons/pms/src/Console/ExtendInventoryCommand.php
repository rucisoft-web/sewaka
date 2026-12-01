<?php

namespace Sewaka\Pms\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Pms\Inventory\InventoryLedger;

class ExtendInventoryCommand extends Command
{
    protected $signature = 'pms:inventory:extend {--hotel= : Kode hotel; kosong = semua hotel yang mengaktifkan PMS}';

    protected $description = 'Siapkan baris inventori harian PMS sampai horizon (dijalankan harian).';

    public function handle(HotelContext $context, InventoryLedger $ledger, AddonManager $addons): int
    {
        $hotels = DB::table('hotels')->where('status', 'active')
            ->when($this->option('hotel'), fn ($q, $code) => $q->where('code', $code))
            ->get(['id', 'code']);

        foreach ($hotels as $hotel) {
            if (! $addons->isEnabledForHotel('pms', $hotel->id) && ! $this->option('hotel')) {
                continue;
            }
            $created = $context->run($hotel->id, fn () => $ledger->extendHorizon());
            $this->line("{$hotel->code}: {$created} baris inventori baru");
        }

        return self::SUCCESS;
    }
}
