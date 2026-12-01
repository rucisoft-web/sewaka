<?php

namespace Sewaka\Core\Addons\Events;

use Sewaka\Core\Contracts\Outbox\DomainEvent;

/** ModuleInstalled, ModuleUpgraded, ModuleUninstalled, ModulePurged, ModuleEnabledForHotel, ModuleDisabledForHotel. */
final class AddonLifecycleEvent extends DomainEvent
{
    /** @param  array<string, mixed>  $data */
    public function __construct(private string $name, private string $moduleCode, private array $data = [], private ?string $hotel = null)
    {
        parent::__construct();
    }

    public function type(): string
    {
        return 'core.'.$this->name;
    }

    public function aggregateType(): string
    {
        return 'core.module';
    }

    public function aggregateId(): string
    {
        return $this->moduleCode;
    }

    public function data(): array
    {
        return ['module_code' => $this->moduleCode] + $this->data;
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }
}
