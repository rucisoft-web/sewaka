<?php

namespace Sewaka\Pms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Pms\Inventory\InventoryLedger;
use Sewaka\Pms\Models\Room;
use Sewaka\Pms\Permissions;

class RoomController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizePermission($request, Permissions::ROOM_VIEW);
        $filters = $request->validate([
            'room_type_id' => ['sometimes', 'string', 'size:26'],
            'floor_id' => ['sometimes', 'string', 'size:26'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $rooms = Room::query()
            ->with(['roomType:id,code,name', 'floor:id,code'])
            ->when(isset($filters['room_type_id']), fn ($q) => $q->where('room_type_id', $filters['room_type_id']))
            ->when(isset($filters['floor_id']), fn ($q) => $q->where('floor_id', $filters['floor_id']))
            ->when(array_key_exists('active', $filters), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderBy('number')
            ->get();

        return ['data' => $rooms->map(fn (Room $r) => $this->present($r))->all()];
    }

    public function show(Request $request, string $id)
    {
        $this->authorizePermission($request, Permissions::ROOM_VIEW);
        $room = Room::query()->with(['roomType:id,code,name', 'floor:id,code'])->findOrFail($id);

        return $this->withVersionHeader($room, $this->present($room));
    }

    public function store(Request $request, InventoryLedger $ledger)
    {
        $this->authorizePermission($request, Permissions::ROOM_MANAGE);
        $data = $request->validate($this->rules());

        $room = DB::transaction(function () use ($request, $data, $ledger) {
            $room = new Room($data);
            $room->created_by = $request->user()->getAuthIdentifier();
            $room->save();
            $this->audit->record('pms.room.created', null, [
                'subject_type' => 'pms.room', 'subject_id' => $room->id,
                'after' => $room->only(['number', 'room_type_id', 'floor_id', 'active']),
            ]);
            $ledger->syncTotals($room->room_type_id);

            return $room;
        });

        return $this->withVersionHeader($room, $this->present($room->load(['roomType:id,code,name', 'floor:id,code'])), 201);
    }

    public function update(Request $request, string $id, InventoryLedger $ledger)
    {
        $this->authorizePermission($request, Permissions::ROOM_MANAGE);
        $room = Room::query()->findOrFail($id);
        $room->assertVersion($this->expectedVersion($request));
        $data = $request->validate($this->rules($room));

        if (($data['connecting_room_id'] ?? null) === $room->id) {
            throw new ProblemException(422, 'invalid_connecting_room', 'Kamar penghubung tidak valid', 'Kamar tidak bisa terhubung dengan dirinya sendiri.');
        }

        if (array_key_exists('active', $data) && ! $data['active'] && $room->status_fo === 'occupied') {
            throw new ProblemException(409, 'room_occupied', 'Kamar sedang terisi', 'Kamar yang sedang ditempati tamu tidak bisa dinonaktifkan.');
        }

        DB::transaction(function () use ($request, $room, $data, $ledger) {
            $before = $room->getAttributes();
            $room->fill($data);
            $room->updated_by = $request->user()->getAuthIdentifier();
            $room->save();

            if ($changes = $this->diff($room, $before)) {
                $this->audit->record('pms.room.updated', $changes, ['subject_type' => 'pms.room', 'subject_id' => $room->id]);
            }

            if (isset($changes['room_type_id']) || isset($changes['active'])) {
                foreach (array_unique([$before['room_type_id'], $room->room_type_id]) as $typeId) {
                    $ledger->syncTotals($typeId);
                }
            }
        });

        return $this->withVersionHeader($room, $this->present($room->refresh()->load(['roomType:id,code,name', 'floor:id,code'])));
    }

    /** @return array<string, mixed> */
    private function rules(?Room $room = null): array
    {
        $req = $room === null ? 'required' : 'sometimes';
        $hotel = $this->hotelId();

        return [
            'number' => [$req, 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/',
                Rule::unique('pms_rooms', 'number')->where('hotel_id', $hotel)->ignore($room?->id)],
            'room_type_id' => [$req, 'string', Rule::exists('pms_room_types', 'id')->where('hotel_id', $hotel)],
            'floor_id' => ['nullable', 'string', Rule::exists('pms_floors', 'id')->where('hotel_id', $hotel)],
            'connecting_room_id' => ['nullable', 'string', Rule::exists('pms_rooms', 'id')->where('hotel_id', $hotel)],
            'features' => ['nullable', 'array', 'max:30'],
            'features.*' => ['string', 'max:50'],
            'is_smoking' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function present(Room $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'room_type' => $r->roomType ? ['id' => $r->roomType->id, 'code' => $r->roomType->code, 'name' => $r->roomType->name] : null,
            'floor' => $r->floor ? ['id' => $r->floor->id, 'code' => $r->floor->code] : null,
            'features' => $r->features ?? [],
            'connecting_room_id' => $r->connecting_room_id,
            'is_smoking' => (bool) $r->is_smoking,
            'status_fo' => $r->status_fo ?? 'vacant',
            'status_hk' => $r->status_hk ?? 'VD',
            'active' => (bool) ($r->active ?? true),
            'version' => (int) $r->version,
        ];
    }
}
