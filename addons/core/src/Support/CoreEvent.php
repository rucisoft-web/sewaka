<?php

namespace Sewaka\Core\Support;

use Sewaka\Core\Contracts\Outbox\DomainEvent;

/** Event Core generik (§15.2): UserAccessGranted, UserAccessRevoked, AccessChanged, RoleDefinitionChanged, dst. */
final class CoreEvent extends DomainEvent
{
    /** @param  array<string, mixed>  $data */
    public function __construct(
        private string $name,
        private string $aggregateType,
        private string $aggregateId,
        private array $data = [],
        private ?string $hotel = null,
    ) {
        parent::__construct();
    }

    public function type(): string
    {
        return 'core.'.$this->name;
    }

    public function aggregateType(): string
    {
        return $this->aggregateType;
    }

    public function aggregateId(): string
    {
        return $this->aggregateId;
    }

    public function data(): array
    {
        return $this->data;
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }
}
