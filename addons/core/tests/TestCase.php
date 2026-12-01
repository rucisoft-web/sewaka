<?php

namespace Sewaka\Core\Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Sewaka\Core\Addons\AddonRepository;
use Sewaka\Core\Addons\InstalledAddons;
use Sewaka\Core\Domain\Organization\Hotel;
use Sewaka\Core\Domain\Organization\Organization;
use Tests\TestCase as AppTestCase;

/**
 * Basis tes fitur Core. Memakai DatabaseMigrations (bukan transaksi) karena
 * operasi addon menjalankan migrasi dan DDL sungguhan.
 */
abstract class TestCase extends AppTestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFixtureAddons();
        $this->beforeApplicationDestroyed(fn () => $this->app->make(InstalledAddons::class)->forget());
    }

    /** Arahkan addons path ke addons/ + addon contoh untuk tes. */
    protected function useFixtureAddons(): void
    {
        $paths = [base_path('addons'), __DIR__.'/Fixtures/addons'];
        config(['sewaka.addons_paths' => $paths]);
        $this->app->instance(AddonRepository::class, new AddonRepository($paths));
    }

    protected function makeHotel(string $code = 'JKT', string $timezone = 'Asia/Jakarta'): Hotel
    {
        $org = Organization::query()->firstOrCreate(['code' => 'ORG'], ['name' => 'Grup Uji']);

        return Hotel::query()->create([
            'organization_id' => $org->getKey(),
            'code' => $code,
            'name' => 'Hotel '.$code,
            'timezone' => $timezone,
            'status' => 'active',
        ]);
    }

    protected function isMysql(): bool
    {
        return $this->app['db']->connection()->getDriverName() === 'mysql';
    }
}
