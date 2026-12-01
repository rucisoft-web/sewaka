<?php

namespace Sewaka\Pms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Sewaka\Pms\Models\Floor;
use Sewaka\Pms\Permissions;

class FloorController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizePermission($request, Permissions::ROOM_VIEW);

        return ['data' => Floor::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'sort_order', 'version'])];
    }

    public function store(Request $request)
    {
        $this->authorizePermission($request, Permissions::ROOM_MANAGE);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_floors', 'code')->where('hotel_id', $this->hotelId())],
            'name' => ['required', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $floor = DB::transaction(function () use ($request, $data) {
            $floor = new Floor($data);
            $floor->created_by = $request->user()->getAuthIdentifier();
            $floor->save();
            $this->audit->record('pms.floor.created', null, ['subject_type' => 'pms.floor', 'subject_id' => $floor->id]);

            return $floor;
        });

        return $this->withVersionHeader($floor, $floor->only(['id', 'code', 'name', 'sort_order', 'version']), 201);
    }
}
