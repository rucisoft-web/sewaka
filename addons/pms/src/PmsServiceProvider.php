<?php

namespace Sewaka\Pms;

use Illuminate\Support\Facades\Route;
use Sewaka\Core\Addons\AddonServiceProvider;
use Sewaka\Pms\Catalog\EloquentRoomCatalog;
use Sewaka\Pms\Contracts\RoomCatalog;

class PmsServiceProvider extends AddonServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RoomCatalog::class, EloquentRoomCatalog::class);
    }

    public function ownedTables(): array
    {
        return ['pms_rooms', 'pms_floors', 'pms_room_types'];
    }

    protected function bootAddon(): void
    {
        Route::middleware(['api', 'sewaka.hotel'])
            ->prefix('api/v1/pms')
            ->name('pms.')
            ->group(__DIR__.'/../routes/api.php');
    }
}
