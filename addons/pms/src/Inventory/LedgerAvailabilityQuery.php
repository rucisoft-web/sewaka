<?php

namespace Sewaka\Pms\Inventory;

use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Pms\Contracts\AvailabilityQuery;

class LedgerAvailabilityQuery implements AvailabilityQuery
{
    public function __construct(private HotelContext $hotel) {}

    public function forRange(string $from, string $to, ?string $roomTypeId = null): array
    {
        return DB::table('pms_inventory_daily')
            ->where('hotel_id', $this->hotel->require())
            ->when($roomTypeId !== null, fn ($q) => $q->where('room_type_id', $roomTypeId))
            ->whereBetween('night', [$from, $to])
            ->orderBy('room_type_id')->orderBy('night')
            ->get()
            ->map(fn (object $row) => InventoryNight::fromRow($row))
            ->all();
    }

    public function availableForStay(string $roomTypeId, string $arrival, string $departure): int
    {
        $last = date('Y-m-d', strtotime($departure.' -1 day'));
        $rows = $this->forRange($arrival, $last, $roomTypeId);
        $expected = (int) ((strtotime($departure) - strtotime($arrival)) / 86400);

        if ($expected < 1 || count($rows) !== $expected) {
            return 0; // malam di luar horizon dianggap tidak tersedia
        }

        return max(0, min(array_map(fn (InventoryNight $n) => $n->available(), $rows)));
    }
}
