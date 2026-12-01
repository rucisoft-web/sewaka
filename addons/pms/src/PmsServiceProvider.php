<?php

namespace Sewaka\Pms;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Sewaka\Core\Addons\AddonServiceProvider;
use Sewaka\Pms\Catalog\EloquentRoomCatalog;
use Sewaka\Pms\Console\ExtendInventoryCommand;
use Sewaka\Pms\Contracts\AvailabilityQuery;
use Sewaka\Pms\Contracts\RoomCatalog;
use Sewaka\Pms\Inventory\InventoryLedger;
use Sewaka\Pms\Inventory\LedgerAvailabilityQuery;

class PmsServiceProvider extends AddonServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pms.php', 'pms');
        $this->app->bind(RoomCatalog::class, EloquentRoomCatalog::class);
        $this->app->bind(AvailabilityQuery::class, LedgerAvailabilityQuery::class);
        $this->app->bind(InventoryLedger::class);
    }

    public function ownedTables(): array
    {
        return ['pms_inventory_daily', 'pms_rooms', 'pms_floors', 'pms_room_types'];
    }

    protected function bootAddon(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExtendInventoryCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('pms:inventory:extend')->dailyAt('00:30')->withoutOverlapping();
        });

        Route::middleware(['api', 'sewaka.hotel'])
            ->prefix('api/v1/pms')
            ->name('pms.')
            ->group(__DIR__.'/../routes/api.php');
    }
}
