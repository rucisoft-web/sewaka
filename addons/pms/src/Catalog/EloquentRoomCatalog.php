<?php

namespace Sewaka\Pms\Catalog;

use Sewaka\Pms\Contracts\RoomCatalog;
use Sewaka\Pms\Models\Room;
use Sewaka\Pms\Models\RoomType;

class EloquentRoomCatalog implements RoomCatalog
{
    public function roomTypes(bool $activeOnly = true): array
    {
        $counts = $this->roomCountsByType();

        return RoomType::query()
            ->when($activeOnly, fn ($q) => $q->where('active', true))
            ->orderBy('sort_order')->orderBy('code')
            ->get()
            ->map(fn (RoomType $t) => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'max_occupancy' => $t->max_occupancy,
                'room_count' => $counts[$t->id] ?? 0,
            ])->all();
    }

    public function rooms(?string $roomTypeId = null, bool $activeOnly = true): array
    {
        return Room::query()
            ->with(['roomType:id,code', 'floor:id,code'])
            ->when($roomTypeId !== null, fn ($q) => $q->where('room_type_id', $roomTypeId))
            ->when($activeOnly, fn ($q) => $q->where('active', true))
            ->orderBy('number')
            ->get()
            ->map(fn (Room $r) => [
                'id' => $r->id,
                'number' => $r->number,
                'room_type_id' => $r->room_type_id,
                'room_type_code' => $r->roomType->code,
                'floor_code' => $r->floor?->code,
                'status_fo' => $r->status_fo,
                'status_hk' => $r->status_hk,
            ])->all();
    }

    public function roomCountsByType(): array
    {
        return Room::query()->where('active', true)
            ->selectRaw('room_type_id, COUNT(*) as total')
            ->groupBy('room_type_id')
            ->pluck('total', 'room_type_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
