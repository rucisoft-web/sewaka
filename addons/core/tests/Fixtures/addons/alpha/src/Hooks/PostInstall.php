<?php

namespace Fixture\Alpha\Hooks;

use Illuminate\Support\Facades\DB;
use Sewaka\Core\Addons\AddonContext;

class PostInstall
{
    public function __invoke(AddonContext $ctx): void
    {
        DB::table('alpha_items')->insert(['name' => 'post_install:'.$ctx->manifest->version]);
    }
}
