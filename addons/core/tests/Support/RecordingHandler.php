<?php

namespace Sewaka\Core\Tests\Support;

use Sewaka\Core\Contracts\Outbox\EventHandler;

class RecordingHandler implements EventHandler
{
    /** @var list<array<string, mixed>> */
    public static array $received = [];

    public function handle(array $envelope): void
    {
        self::$received[] = $envelope;
    }
}
