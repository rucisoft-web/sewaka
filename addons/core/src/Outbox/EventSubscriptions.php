<?php

namespace Sewaka\Core\Outbox;

use Sewaka\Core\Contracts\Outbox\EventHandler;

/**
 * Daftar konsumen per jenis event. Addon mendaftarkannya lewat
 * AddonServiceProvider::eventSubscriptions(); hanya addon terpasang yang terdaftar.
 */
class EventSubscriptions
{
    /** @var array<string, array<string, class-string<EventHandler>>> */
    private array $map = [];

    /**
     * @param  string  $consumer  nama konsumen stabil, mis. 'housekeeping.create_task_on_checkout'
     * @param  class-string<EventHandler>  $handler
     */
    public function subscribe(string $eventType, string $consumer, string $handler): void
    {
        $this->map[$eventType][$consumer] = $handler;
    }

    /** @return array<string, class-string<EventHandler>> */
    public function for(string $eventType): array
    {
        return $this->map[$eventType] ?? [];
    }

    /** @return class-string<EventHandler>|null */
    public function handlerFor(string $consumer): ?string
    {
        foreach ($this->map as $consumers) {
            if (isset($consumers[$consumer])) {
                return $consumers[$consumer];
            }
        }

        return null;
    }
}
