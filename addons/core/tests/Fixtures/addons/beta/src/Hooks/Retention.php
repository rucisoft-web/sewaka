<?php

namespace Fixture\Beta\Hooks;

use Illuminate\Support\Facades\DB;
use Sewaka\Core\Addons\AddonContext;
use Sewaka\Core\Addons\RetentionResult;

class Retention
{
    public function __invoke(AddonContext $ctx): RetentionResult
    {
        return DB::table('beta_entries')->where('locked', true)->exists()
            ? RetentionResult::blocked('Ada entri terkunci dalam masa retensi.')
            : RetentionResult::ok();
    }
}
