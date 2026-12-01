<?php

namespace Sewaka\Pms\Tests;

use App\Models\User;
use Sewaka\Core\Addons\AddonAutoloader;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Domain\Organization\Hotel;
use Sewaka\Core\Tests\TestCase as CoreTestCase;
use Sewaka\Pms\PmsServiceProvider;

/**
 * Basis tes PMS: memasang addon pms lewat Manajer Addon (migrasi sungguhan),
 * mendaftarkan provider-nya, dan memakai Authorizer uji yang bisa diatur.
 */
abstract class TestCase extends CoreTestCase
{
    /** @var list<string>|null null = semua izin diberikan */
    protected ?array $granted = null;

    protected function setUp(): void
    {
        parent::setUp();

        $addons = $this->app->make(AddonManager::class);
        $addons->scan();
        $op = $addons->plan('install', ['pms'], requestedBy: 'test');
        $op = $addons->execute($op, $op->plan_hash);
        $this->assertSame('succeeded', $op->status, 'addon pms gagal dipasang');

        AddonAutoloader::add('Sewaka\\Pms\\', base_path('addons/pms/src'));
        $this->app->register(PmsServiceProvider::class);
        config(['pms.inventory_horizon_days' => 30]);

        $test = $this;
        $this->app->instance(Authorizer::class, new class($test) implements Authorizer
        {
            public function __construct(private TestCase $test) {}

            public function can($user, string $permission, Scope $scope): bool
            {
                return $this->test->isGranted($permission);
            }

            public function canAccessHotel($user, string $hotelId): bool
            {
                return true;
            }
        });
    }

    public function isGranted(string $permission): bool
    {
        return $this->granted === null || in_array($permission, $this->granted, true);
    }

    /** @return array{0: User, 1: Hotel} */
    protected function actingInHotel(string $code = 'JKT'): array
    {
        $hotel = Hotel::query()->where('code', $code)->first() ?? $this->makeHotel($code);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->withHeader('X-Hotel-Id', $hotel->id);

        return [$user, $hotel];
    }
}
