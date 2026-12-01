<?php

namespace Sewaka\Pms\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Domain\Organization\Hotel;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Pms\Console\ExtendInventoryCommand;
use Sewaka\Pms\Contracts\AvailabilityQuery;
use Sewaka\Pms\Inventory\InventoryLedger;
use Sewaka\Pms\Tests\TestCase;

class InventoryTest extends TestCase
{
    private Hotel $hotelModel;

    private string $typeId;

    /** @var list<string> */
    private array $roomIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->hotelModel] = $this->actingInHotel();
        $this->typeId = $this->postJson('/api/v1/pms/room-types', ['code' => 'DLXK', 'name' => 'Deluxe King'])->json('data.id');
        foreach (['301', '302'] as $no) {
            $this->roomIds[] = $this->postJson('/api/v1/pms/rooms', ['number' => $no, 'room_type_id' => $this->typeId])->assertCreated()->json('data.id');
        }
    }

    private function inHotel(callable $fn): mixed
    {
        return $this->app->make(HotelContext::class)->run($this->hotelModel->id, $fn);
    }

    private function ledger(): InventoryLedger
    {
        return $this->app->make(InventoryLedger::class);
    }

    private function day(int $offset): string
    {
        return CarbonImmutable::now('Asia/Jakarta')->addDays($offset)->toDateString();
    }

    /** @return array<string, mixed> */
    private function row(int $offset): array
    {
        return (array) DB::table('pms_inventory_daily')->where('room_type_id', $this->typeId)->where('night', $this->day($offset))->first();
    }

    private function expectProblem(string $code, callable $fn): ProblemException
    {
        try {
            $fn();
        } catch (ProblemException $e) {
            $this->assertSame($code, $e->problemCode);

            return $e;
        }
        $this->fail("ProblemException {$code} tidak dilempar");
    }

    public function test_adding_rooms_fills_the_horizon_with_room_totals(): void
    {
        $this->assertSame(30, DB::table('pms_inventory_daily')->where('room_type_id', $this->typeId)->count());
        $this->assertSame(2, (int) $this->row(0)['total_rooms']);
        $this->assertSame(2, (int) $this->row(29)['total_rooms']);
        $this->assertGreaterThan(0, DB::table('outbox_messages')->where('event_type', 'pms.InventoryChanged')->count());
    }

    public function test_strict_hold_never_sells_more_than_available(): void
    {
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(3), ['sold' => 2], 'test'));

        $e = $this->expectProblem('no_availability', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(2), $this->day(4), ['sold' => 1], 'test')
        ));
        $this->assertSame([['night' => $this->day(2), 'available' => 0]], $e->extra['nights']);

        // gagal = tidak ada yang berubah, termasuk malam ke-3 yang sebenarnya masih kosong
        $this->assertSame(0, (int) $this->row(3)['sold']);
        $this->assertSame(2, (int) $this->row(2)['sold']);
        $this->assertSame(3, (int) $this->row(1)['version'], 'versi naik sekali per perubahan (2 kamar + 1 hold)');
    }

    public function test_overbook_and_force_modes(): void
    {
        DB::table('pms_inventory_daily')->where('room_type_id', $this->typeId)->update(['overbook_limit' => 1]);
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 2], 'test'));

        $this->expectProblem('no_availability', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 1], 'test')
        ));
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 1], 'test', InventoryLedger::OVERBOOK));
        $this->expectProblem('no_availability', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 1], 'test', InventoryLedger::OVERBOOK)
        ));

        // booking OTA yang sudah terjual tetap diterima
        $nights = $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 1], 'ota', InventoryLedger::FORCE));
        $this->assertSame(-2, $nights[0]->available());
    }

    public function test_confirming_a_tentative_hold_needs_no_extra_capacity(): void
    {
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['tentative_held' => 2], 'test'));
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['tentative_held' => -1, 'sold' => 1], 'confirm'));

        $this->assertSame(1, (int) $this->row(1)['tentative_held']);
        $this->assertSame(1, (int) $this->row(1)['sold']);
    }

    public function test_release_cannot_go_negative_and_dates_are_validated(): void
    {
        $this->expectProblem('inventory_underflow', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => -1], 'test')
        ));
        $this->expectProblem('invalid_stay_dates', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(2), $this->day(2), ['sold' => 1], 'test')
        ));
        $this->expectProblem('inventory_out_of_horizon', fn () => $this->inHotel(
            fn () => $this->ledger()->adjust($this->typeId, $this->day(28), $this->day(32), ['sold' => 1], 'test')
        ));
    }

    public function test_deactivating_a_sold_room_makes_the_night_overbooked(): void
    {
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(1), $this->day(2), ['sold' => 2], 'test'));

        $this->patchJson('/api/v1/pms/rooms/'.$this->roomIds[0], ['active' => false], ['If-Match' => '1'])->assertOk();

        $this->assertSame(1, (int) $this->row(1)['total_rooms']);
        $this->assertSame(2, (int) $this->row(1)['sold']);
        $this->assertSame(0, $this->inHotel(fn () => $this->app->make(AvailabilityQuery::class)->availableForStay($this->typeId, $this->day(1), $this->day(2))));
    }

    public function test_moving_a_room_to_another_type_updates_both_totals(): void
    {
        $otherType = $this->postJson('/api/v1/pms/room-types', ['code' => 'DLXT', 'name' => 'Deluxe Twin'])->json('data.id');

        $this->patchJson('/api/v1/pms/rooms/'.$this->roomIds[1], ['room_type_id' => $otherType], ['If-Match' => '1'])->assertOk();

        $this->assertSame(1, (int) $this->row(0)['total_rooms']);
        $this->assertSame(1, (int) DB::table('pms_inventory_daily')->where('room_type_id', $otherType)->where('night', $this->day(0))->value('total_rooms'));
    }

    public function test_availability_api_and_stay_query(): void
    {
        $this->inHotel(fn () => $this->ledger()->adjust($this->typeId, $this->day(2), $this->day(3), ['sold' => 1], 'test'));

        $this->getJson('/api/v1/pms/availability?from='.$this->day(1).'&to='.$this->day(3))
            ->assertOk()
            ->assertJsonPath('data.0.room_type.code', 'DLXK')
            ->assertJsonCount(3, 'data.0.nights')
            ->assertJsonPath('data.0.nights.0.available', 2)
            ->assertJsonPath('data.0.nights.1.available', 1);

        $this->getJson('/api/v1/pms/availability?from='.$this->day(5).'&to='.$this->day(1))->assertStatus(422);

        $query = $this->app->make(AvailabilityQuery::class);
        $this->assertSame(1, $this->inHotel(fn () => $query->availableForStay($this->typeId, $this->day(1), $this->day(4))));
        $this->assertSame(0, $this->inHotel(fn () => $query->availableForStay($this->typeId, $this->day(28), $this->day(35))));
    }

    public function test_extend_command_adds_rows_as_the_horizon_moves(): void
    {
        config(['pms.inventory_horizon_days' => 40]);
        // provider dipasang setelah konsol di-boot pada tes, jadi daftarkan perintahnya langsung
        Artisan::registerCommand($this->app->make(ExtendInventoryCommand::class));

        Artisan::call('pms:inventory:extend', ['--hotel' => 'JKT']);

        $this->assertSame(40, DB::table('pms_inventory_daily')->where('room_type_id', $this->typeId)->count());
        $this->assertSame(2, (int) $this->row(39)['total_rooms']);
    }
}
