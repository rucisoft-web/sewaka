<?php

namespace Sewaka\Pms\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Domain\Organization\Hotel;
use Sewaka\Pms\Contracts\RoomCatalog;
use Sewaka\Pms\Permissions;
use Sewaka\Pms\Tests\TestCase;

class RoomCatalogTest extends TestCase
{
    public function test_install_creates_prefixed_tables(): void
    {
        foreach (['pms_room_types', 'pms_floors', 'pms_rooms'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} belum dibuat");
        }
    }

    public function test_create_room_type_floor_and_room(): void
    {
        [, $hotel] = $this->actingInHotel();

        $type = $this->postJson('/api/v1/pms/room-types', ['code' => 'DLXK', 'name' => 'Deluxe King', 'max_adults' => 2, 'max_occupancy' => 3])
            ->assertCreated()->assertHeader('ETag', '1')
            ->assertJsonPath('data.code', 'DLXK')->json('data');
        $floor = $this->postJson('/api/v1/pms/floors', ['code' => '3', 'name' => 'Lantai 3'])->assertCreated()->json('data');

        $room = $this->postJson('/api/v1/pms/rooms', ['number' => '305', 'room_type_id' => $type['id'], 'floor_id' => $floor['id'], 'features' => ['bathtub']])
            ->assertCreated()
            ->assertJsonPath('data.room_type.code', 'DLXK')
            ->assertJsonPath('data.floor.code', '3')
            ->assertJsonPath('data.status_fo', 'vacant')
            ->json('data');

        $this->getJson('/api/v1/pms/rooms?room_type_id='.$type['id'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', '305');
        $this->getJson('/api/v1/pms/room-types')->assertOk()->assertJsonPath('data.0.room_count', 1);

        $this->assertSame(3, DB::table('audit_logs')->where('action', 'like', 'pms.%')->count());
        $this->assertSame($hotel->id, DB::table('pms_rooms')->where('id', $room['id'])->value('hotel_id'));
    }

    public function test_codes_and_numbers_are_unique_per_hotel_only(): void
    {
        $this->actingInHotel('JKT');
        $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])->assertCreated();
        $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Lagi'])->assertStatus(422);

        $this->actingInHotel('BDG');
        $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])->assertCreated();
    }

    public function test_room_cannot_use_room_type_of_another_hotel(): void
    {
        $this->actingInHotel('JKT');
        $jktType = $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])->json('data.id');

        $this->actingInHotel('BDG');
        $this->postJson('/api/v1/pms/rooms', ['number' => '101', 'room_type_id' => $jktType])->assertStatus(422);
        $this->getJson('/api/v1/pms/room-types/'.$jktType)->assertNotFound();
    }

    public function test_update_requires_current_version(): void
    {
        $this->actingInHotel();
        $type = $this->postJson('/api/v1/pms/room-types', ['code' => 'EXEK', 'name' => 'Executive King'])->json('data');

        $this->patchJson('/api/v1/pms/room-types/'.$type['id'], ['name' => 'Tanpa versi'])->assertStatus(428);

        $this->patchJson('/api/v1/pms/room-types/'.$type['id'], ['name' => 'Executive Suite'], ['If-Match' => '1'])
            ->assertOk()->assertHeader('ETag', '2')->assertJsonPath('data.name', 'Executive Suite');

        $this->patchJson('/api/v1/pms/room-types/'.$type['id'], ['name' => 'Basi'], ['If-Match' => '1'])
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'pms.room_type.updated')->count());
    }

    public function test_occupied_room_cannot_be_deactivated(): void
    {
        $this->actingInHotel();
        $typeId = $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])->json('data.id');
        $room = $this->postJson('/api/v1/pms/rooms', ['number' => '101', 'room_type_id' => $typeId])->json('data');
        DB::table('pms_rooms')->where('id', $room['id'])->update(['status_fo' => 'occupied']);

        $this->patchJson('/api/v1/pms/rooms/'.$room['id'], ['active' => false], ['If-Match' => '1'])
            ->assertStatus(409)->assertJsonPath('code', 'room_occupied');
    }

    public function test_permissions_are_checked(): void
    {
        $this->actingInHotel();
        $this->granted = ['pms.room.view'];

        $this->getJson('/api/v1/pms/rooms')->assertOk();
        $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])
            ->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    public function test_room_catalog_contract_is_scoped_to_active_hotel(): void
    {
        $this->actingInHotel('JKT');
        $typeId = $this->postJson('/api/v1/pms/room-types', ['code' => 'STDK', 'name' => 'Standard King'])->json('data.id');
        $this->postJson('/api/v1/pms/rooms', ['number' => '101', 'room_type_id' => $typeId])->assertCreated();
        $this->postJson('/api/v1/pms/rooms', ['number' => '102', 'room_type_id' => $typeId])->assertCreated();
        [, $bdg] = $this->actingInHotel('BDG');
        $jkt = Hotel::query()->where('code', 'JKT')->firstOrFail();

        $context = $this->app->make(HotelContext::class);
        $catalog = $this->app->make(RoomCatalog::class);

        $this->assertSame([$typeId => 2], $context->run($jkt->id, fn () => $catalog->roomCountsByType()));
        $this->assertSame([], $context->run($bdg->id, fn () => $catalog->roomTypes()));
        $this->assertSame(['101', '102'], array_column($context->run($jkt->id, fn () => $catalog->rooms()), 'number'));
    }

    public function test_access_levels_cover_every_permission_exactly_once(): void
    {
        $spec = require base_path('addons/pms/data/access_levels.php');
        $inLevels = array_merge(...array_column($spec['levels'], 'permissions'));

        $this->assertSame(count($inLevels), count(array_unique($inLevels)), 'izin muncul di lebih dari satu level');
        $this->assertEqualsCanonicalizing(array_keys(Permissions::all()), $inLevels);
        $this->assertSame(count($spec['levels']), count(array_unique(array_column($spec['levels'], 'rank'))));
    }
}
