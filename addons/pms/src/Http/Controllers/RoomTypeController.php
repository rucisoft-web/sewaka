<?php

namespace Sewaka\Pms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Sewaka\Pms\Contracts\RoomCatalog;
use Sewaka\Pms\Models\RoomType;
use Sewaka\Pms\Permissions;

class RoomTypeController extends Controller
{
    public function index(Request $request, RoomCatalog $catalog)
    {
        $this->authorizePermission($request, Permissions::ROOM_VIEW);

        return ['data' => $catalog->roomTypes(activeOnly: $request->boolean('active_only'))];
    }

    public function show(Request $request, string $id)
    {
        $this->authorizePermission($request, Permissions::ROOM_VIEW);
        $type = RoomType::query()->findOrFail($id);

        return $this->withVersionHeader($type, $this->present($type));
    }

    public function store(Request $request)
    {
        $this->authorizePermission($request, Permissions::ROOM_MANAGE);
        $data = $request->validate($this->rules());

        $type = DB::transaction(function () use ($request, $data) {
            $type = new RoomType($data);
            $type->created_by = $request->user()->getAuthIdentifier();
            $type->save();

            $this->audit->record('pms.room_type.created', null, [
                'subject_type' => 'pms.room_type', 'subject_id' => $type->id, 'after' => $this->present($type),
            ]);

            return $type;
        });

        return $this->withVersionHeader($type, $this->present($type), 201);
    }

    public function update(Request $request, string $id)
    {
        $this->authorizePermission($request, Permissions::ROOM_MANAGE);
        $type = RoomType::query()->findOrFail($id);
        $type->assertVersion($this->expectedVersion($request));
        $data = $request->validate($this->rules($type));

        DB::transaction(function () use ($request, $type, $data) {
            $before = $type->getAttributes();
            $type->fill($data);
            $type->updated_by = $request->user()->getAuthIdentifier();
            $type->save();

            if ($changes = $this->diff($type, $before)) {
                $this->audit->record('pms.room_type.updated', $changes, ['subject_type' => 'pms.room_type', 'subject_id' => $type->id]);
            }
        });

        return $this->withVersionHeader($type, $this->present($type->refresh()));
    }

    /** @return array<string, mixed> */
    private function rules(?RoomType $type = null): array
    {
        $req = $type === null ? 'required' : 'sometimes';

        return [
            'code' => [$req, 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('pms_room_types', 'code')->where('hotel_id', $this->hotelId())->ignore($type?->id)],
            'name' => [$req, 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'max_adults' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'max_children' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'max_occupancy' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'bed_type' => ['nullable', 'string', 'max:30'],
            'is_virtual' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function present(RoomType $t): array
    {
        return $t->only(['id', 'code', 'name', 'description', 'max_adults', 'max_children', 'max_occupancy',
            'bed_type', 'is_virtual', 'sort_order', 'active', 'version']);
    }
}
