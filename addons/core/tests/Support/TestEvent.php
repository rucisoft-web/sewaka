<?php

namespace Sewaka\Core\Tests\Support;

use Sewaka\Core\Contracts\Outbox\DomainEvent;

class TestEvent extends DomainEvent
{
    public function __construct(private string $aggregate = 'A1', private ?string $hotel = null)
    {
        parent::__construct();
    }

    public function type(): string
    {
        return 'core.TestHappened';
    }

    public function aggregateType(): string
    {
        return 'core.test';
    }

    public function aggregateId(): string
    {
        return $this->aggregate;
    }

    public function data(): array
    {
        return ['aggregate' => $this->aggregate];
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }
}
