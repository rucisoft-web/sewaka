<?php

namespace Sewaka\Core\Outbox;

use Illuminate\Database\ConnectionInterface;
use Sewaka\Core\Contracts\Outbox\DomainEvent;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\Correlation;

class DatabaseOutboxPublisher implements OutboxPublisher
{
    public function __construct(private ConnectionInterface $db, private Correlation $correlation, private HotelContext $hotels) {}

    public function publish(DomainEvent $event): string
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');

        $this->db->table('outbox_messages')->insert([
            'message_id' => $event->id,
            'hotel_id' => $event->hotelId() ?? $this->hotels->current(),
            'module_code' => $event->module(),
            'event_type' => $event->type(),
            'event_version' => $event->version(),
            'aggregate_type' => $event->aggregateType(),
            'aggregate_id' => $event->aggregateId(),
            'payload' => json_encode($event->data(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'correlation_id' => $this->correlation->id(),
            'occurred_at' => $event->occurredAt->format('Y-m-d H:i:s.u'),
            'available_at' => $now,
            'status' => 'pending',
        ]);

        return $event->id;
    }
}
