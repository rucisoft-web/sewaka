<?php

namespace Fixture\Alpha;

use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Outbox\EventHandler;

class OnModuleInstalled implements EventHandler
{
    public function handle(array $envelope): void
    {
        DB::table('alpha_items')->insert(['name' => 'seen:'.$envelope['data']['module_code']]);
    }
}
