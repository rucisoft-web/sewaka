<?php

namespace Sewaka\Pms\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Sewaka\Pms\Contracts\AvailabilityQuery;
use Sewaka\Pms\Inventory\InventoryNight;
use Sewaka\Pms\Models\RoomType;
use Sewaka\Pms\Permissions;

class AvailabilityController extends Controller
{
    public function index(Request $request, AvailabilityQuery $availability)
    {
        $this->authorizePermission($request, Permissions::AVAILABILITY_VIEW);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', function ($attr, $value, $fail) use ($request) {
                if (CarbonImmutable::parse($request->input('from'))->diffInDays(CarbonImmutable::parse($value)) > 92) {
                    $fail('Rentang maksimal 93 malam.');
                }
            }],
            'room_type_id' => ['sometimes', 'string', 'size:26'],
        ]);

        $types = RoomType::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name'])->keyBy('id');
        $grouped = [];
        foreach ($availability->forRange($data['from'], $data['to'], $data['room_type_id'] ?? null) as $night) {
            /** @var InventoryNight $night */
            $grouped[$night->roomTypeId][] = array_diff_key($night->toArray(), ['room_type_id' => 1]);
        }

        $result = [];
        foreach ($types as $id => $type) {
            if (isset($grouped[$id])) {
                $result[] = ['room_type' => ['id' => $id, 'code' => $type->code, 'name' => $type->name], 'nights' => $grouped[$id]];
            }
        }

        return ['data' => $result];
    }
}
