<?php

namespace Fixture\Alpha;

use Sewaka\Core\Addons\AddonServiceProvider;

class AlphaServiceProvider extends AddonServiceProvider
{
    public function eventSubscriptions(): array
    {
        return ['core.ModuleInstalled' => ['alpha.on_module_installed' => OnModuleInstalled::class]];
    }
}
