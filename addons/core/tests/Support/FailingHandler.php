<?php

namespace Sewaka\Core\Tests\Support;

use Sewaka\Core\Contracts\Outbox\EventHandler;

class FailingHandler implements EventHandler
{
    public function handle(array $envelope): void
    {
        throw new \RuntimeException('konsumen sedang gangguan');
    }
}
