<?php

namespace Sewaka\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\Exceptions\VersionConflictException;
use Sewaka\Core\Tenancy\MissingHotelContextException;
use Sewaka\Core\Tests\Support\TestNote;
use Sewaka\Core\Tests\TestCase;

class TenancyAndLockingTest extends TestCase
{
    private HotelContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('test_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('hotel_id')->index();
            $table->string('body');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        $this->context = $this->app->make(HotelContext::class);
    }

    public function test_queries_fail_closed_without_active_hotel(): void
    {
        $this->expectException(MissingHotelContextException::class);
        TestNote::query()->count();
    }

    public function test_records_are_scoped_to_the_active_hotel(): void
    {
        $jkt = $this->makeHotel('JKT')->getKey();
        $bdg = $this->makeHotel('BDG')->getKey();

        $this->context->run($jkt, fn () => TestNote::query()->create(['body' => 'jakarta']));
        $this->context->run($bdg, fn () => TestNote::query()->create(['body' => 'bandung']));

        $this->assertSame(['jakarta'], $this->context->run($jkt, fn () => TestNote::query()->pluck('body')->all()));
        $this->assertSame(['bandung'], $this->context->run($bdg, fn () => TestNote::query()->pluck('body')->all()));
        $this->assertNull($this->context->current(), 'run() mengembalikan konteks sebelumnya');
    }

    public function test_cross_hotel_writes_are_rejected(): void
    {
        $jkt = $this->makeHotel('JKT')->getKey();
        $bdg = $this->makeHotel('BDG')->getKey();

        $this->expectException(MissingHotelContextException::class);
        $this->context->run($jkt, fn () => TestNote::query()->create(['body' => 'x', 'hotel_id' => $bdg]));
    }

    public function test_hotel_id_cannot_be_changed(): void
    {
        $jkt = $this->makeHotel('JKT')->getKey();
        $bdg = $this->makeHotel('BDG')->getKey();

        $this->expectException(MissingHotelContextException::class);
        $this->context->run($jkt, function () use ($bdg) {
            $note = TestNote::query()->create(['body' => 'x']);
            $note->hotel_id = $bdg;
            $note->save();
        });
    }

    public function test_concurrent_update_raises_version_conflict(): void
    {
        $jkt = $this->makeHotel('JKT')->getKey();

        $this->context->run($jkt, function () {
            $note = TestNote::query()->create(['body' => 'awal']);
            $this->assertSame(1, $note->version);

            $first = TestNote::query()->find($note->id);
            $second = TestNote::query()->find($note->id);

            $first->update(['body' => 'oleh A']);
            $this->assertSame(2, $first->version);

            try {
                $second->update(['body' => 'oleh B']);
                $this->fail('Seharusnya konflik versi.');
            } catch (VersionConflictException $e) {
                $this->assertSame(2, $e->currentVersion);
            }

            $this->assertSame('oleh A', TestNote::query()->find($note->id)->body);
        });
    }

    public function test_version_conflict_and_missing_hotel_render_as_problem_json(): void
    {
        $hotel = $this->makeHotel('JKT')->getKey();
        $note = $this->context->run($hotel, fn () => TestNote::query()->create(['body' => 'awal']));

        Route::middleware('api')->prefix('api/v1')->group(function () use ($hotel) {
            Route::patch('_test/notes/{id}', function (string $id) use ($hotel) {
                return $this->context->run($hotel, function () use ($id) {
                    $n = TestNote::query()->findOrFail($id)->assertVersion((int) request('version'));
                    $n->update(['body' => request('body')]);

                    return $n;
                });
            });
            Route::get('_test/notes', fn () => TestNote::query()->get());
        });

        $this->patchJson("/api/v1/_test/notes/{$note->id}", ['version' => 1, 'body' => 'baru'])->assertOk()->assertJsonPath('version', 2);

        $this->patchJson("/api/v1/_test/notes/{$note->id}", ['version' => 1, 'body' => 'basi'])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('current_version', 2);

        $this->getJson('/api/v1/_test/notes')->assertStatus(400)->assertJsonPath('code', 'hotel_required');
    }
}
