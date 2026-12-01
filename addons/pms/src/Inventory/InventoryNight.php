<?php

namespace Sewaka\Pms\Inventory;

/** Satu baris inventori: satu tipe kamar pada satu malam. */
final class InventoryNight
{
    public function __construct(
        public readonly string $roomTypeId,
        public readonly string $night,
        public readonly int $totalRooms,
        public readonly int $outOfOrder,
        public readonly int $sold,
        public readonly int $blocked,
        public readonly int $tentativeHeld,
        public readonly int $overbookLimit,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self((string) $row->room_type_id, substr((string) $row->night, 0, 10), (int) $row->total_rooms,
            (int) $row->out_of_order, (int) $row->sold, (int) $row->blocked, (int) $row->tentative_held, (int) $row->overbook_limit);
    }

    /** Kamar yang masih bisa dijual (bisa negatif bila overbooked). */
    public function available(): int
    {
        return $this->totalRooms - $this->outOfOrder - $this->sold - $this->blocked - $this->tentativeHeld;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'room_type_id' => $this->roomTypeId,
            'night' => $this->night,
            'total_rooms' => $this->totalRooms,
            'out_of_order' => $this->outOfOrder,
            'sold' => $this->sold,
            'blocked' => $this->blocked,
            'tentative_held' => $this->tentativeHeld,
            'overbook_limit' => $this->overbookLimit,
            'available' => $this->available(),
        ];
    }
}
