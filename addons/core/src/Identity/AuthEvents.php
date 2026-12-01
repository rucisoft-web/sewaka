<?php

namespace Sewaka\Core\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Jejak login rinci (auth_events, §11.3). */
class AuthEvents
{
    public function record(string $event, ?string $userId, ?string $login = null, ?string $ip = null, ?string $userAgent = null): void
    {
        DB::table('auth_events')->insert([
            'user_id' => $userId,
            'username_attempted' => $login !== null ? mb_substr($login, 0, 190) : null,
            'event' => $event,
            'ip' => $ip,
            'user_agent' => $userAgent !== null ? Str::limit($userAgent, 490, '') : null,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }
}
