<?php

namespace Sewaka\Pms\Events;

use Sewaka\Core\Contracts\Outbox\DomainEvent;

/**
 * Inventori satu tipe kamar berubah untuk rentang malam [from, to].
 * Konsumen (Channel, Revenue) membaca angka terbaru lewat AvailabilityQuery,
 * jadi event ini sengaja tidak membawa angka yang bisa basi.
 */
class InventoryChanged extends DomainEvent
{
    public function __construct(
        private string $hotelId,
        private string $roomTypeId,
        private string $from,
        private string $to,
        private string $reason,
    ) {
        parent::__construct();
    }

    public function type(): string
    {
        return 'pms.InventoryChanged';
    }

    public function aggregateType(): string
    {
        return 'pms.room_type';
    }

    public function aggregateId(): string
    {
        return $this->roomTypeId;
    }

    public function hotelId(): ?string
    {
        return $this->hotelId;
    }

    public function data(): array
    {
        return ['room_type_id' => $this->roomTypeId, 'from' => $this->from, 'to' => $this->to, 'reason' => $this->reason];
    }
}
