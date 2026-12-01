<?php

namespace Sewaka\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sewaka\Core\Addons\DependencyResolver;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\Manifest;

class DependencyResolverTest extends TestCase
{
    /** @param  array<string, array<string, mixed>>  $defs */
    private function resolver(array $defs): DependencyResolver
    {
        $manifests = ['core' => Manifest::fromArray(['code' => 'core', 'name' => 'Core', 'version' => '1.0.0'], '/a/core')];
        foreach ($defs as $code => $def) {
            $manifests[$code] = Manifest::fromArray(array_merge([
                'code' => $code, 'name' => $code, 'version' => '1.0.0', 'table_prefix' => str_replace('_', '', $code).'_', 'depends' => ['core'],
            ], $def), '/a/'.$code);
        }

        return new DependencyResolver($manifests);
    }

    private function hotelSuite(): DependencyResolver
    {
        return $this->resolver([
            'pms' => [],
            'hk' => ['depends' => ['pms']],
            'pos' => ['depends' => ['core']],
            'pms_pos' => ['depends' => ['pms', 'pos'], 'auto_install' => true],
        ]);
    }

    public function test_install_orders_dependencies_first(): void
    {
        $this->assertSame(['pms', 'hk'], $this->hotelSuite()->installPlan(['hk'], ['core']));
    }

    public function test_installed_dependencies_are_skipped(): void
    {
        $this->assertSame(['hk'], $this->hotelSuite()->installPlan(['hk'], ['core', 'pms']));
    }

    public function test_auto_install_follows_when_all_dependencies_present(): void
    {
        $r = $this->hotelSuite();

        $this->assertSame(['pms'], $r->installPlan(['pms'], ['core']));
        $this->assertSame(['pos', 'pms_pos'], $r->installPlan(['pos'], ['core', 'pms']));
    }

    public function test_uninstall_removes_dependents_first(): void
    {
        $plan = $this->hotelSuite()->uninstallPlan(['pms'], ['core', 'pms', 'hk', 'pos', 'pms_pos']);

        sort($plan);
        $this->assertSame(['hk', 'pms', 'pms_pos'], $plan);
        $ordered = $this->hotelSuite()->uninstallPlan(['pms'], ['core', 'pms', 'hk']);
        $this->assertSame(['hk', 'pms'], $ordered);
    }

    public function test_missing_dependency_and_cycle_detection(): void
    {
        $r = $this->resolver([
            'aa' => ['depends' => ['bb']],
            'bb' => ['depends' => ['aa']],
            'cc' => ['depends' => ['ghost']],
        ]);

        $this->assertTrue($r->hasCycle('aa'));
        $this->assertSame(['ghost'], $r->missingDependencies('cc'));

        $this->expectException(AddonException::class);
        $r->installPlan(['aa'], ['core']);
    }
}
