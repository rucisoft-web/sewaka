<?php

namespace Sewaka\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Tests\TestCase;

class HttpFoundationTest extends TestCase
{
    public function test_correlation_id_is_generated_or_propagated(): void
    {
        $response = $this->getJson('/api/v1/ping')->assertOk()->assertJson(['ok' => true]);
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{26}$/', (string) $response->headers->get('X-Correlation-Id'));

        $this->getJson('/api/v1/ping', ['X-Correlation-Id' => 'req-abc-123'])->assertHeader('X-Correlation-Id', 'req-abc-123');
    }

    public function test_unknown_route_returns_problem_json(): void
    {
        $this->getJson('/api/v1/tidak-ada')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'not_found')
            ->assertJsonStructure(['type', 'title', 'status', 'detail', 'correlation_id']);
    }

    public function test_hotel_context_middleware(): void
    {
        Route::middleware(['api', 'sewaka.hotel'])->prefix('api/v1')->get('_test/hotel', fn () => ['hotel' => app(HotelContext::class)->current()]);
        $hotel = $this->makeHotel();
        $user = User::factory()->create();

        $this->getJson('/api/v1/_test/hotel')->assertStatus(400)->assertJsonPath('code', 'hotel_required');

        // default-deny: tanpa modul hak akses, tidak ada yang boleh masuk hotel
        $this->actingAs($user)->getJson('/api/v1/_test/hotel', ['X-Hotel-Id' => $hotel->id])
            ->assertForbidden()->assertJsonPath('code', 'hotel_access_denied');

        $this->app->instance(Authorizer::class, new class implements Authorizer
        {
            public function can($user, string $permission, Scope $scope): bool
            {
                return true;
            }

            public function canAccessHotel($user, string $hotelId): bool
            {
                return true;
            }
        });

        $this->actingAs($user)->getJson('/api/v1/_test/hotel', ['X-Hotel-Id' => $hotel->id])
            ->assertOk()->assertJsonPath('hotel', $hotel->id);
        $this->assertNull(app(HotelContext::class)->current(), 'konteks hotel dibersihkan setelah request');
    }

    public function test_idempotency_key_replays_the_first_response(): void
    {
        $counter = 0;
        Route::middleware(['api', 'sewaka.idempotent'])->prefix('api/v1')->post('_test/charges', function () use (&$counter) {
            $counter++;

            return response()->json(['charge_no' => $counter, 'amount' => request('amount')], 201);
        });

        $headers = ['X-Idempotency-Key' => 'kunci-uji-0001'];
        $this->postJson('/api/v1/_test/charges', ['amount' => 150000], $headers)->assertCreated()->assertJsonPath('charge_no', 1);

        $this->postJson('/api/v1/_test/charges', ['amount' => 150000], $headers)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('charge_no', 1);
        $this->assertSame(1, $counter);

        $this->postJson('/api/v1/_test/charges', ['amount' => 999], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');

        $this->postJson('/api/v1/_test/charges', ['amount' => 1], ['X-Idempotency-Key' => 'x'])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_invalid');

        $this->postJson('/api/v1/_test/charges', ['amount' => 150000])->assertJsonPath('charge_no', 2);
    }

    public function test_required_idempotency_key(): void
    {
        Route::middleware(['api', 'sewaka.idempotent:required'])->prefix('api/v1')->post('_test/pay', fn () => ['ok' => true]);

        $this->postJson('/api/v1/_test/pay')->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    }

    public function test_server_errors_are_not_cached(): void
    {
        $calls = 0;
        Route::middleware(['api', 'sewaka.idempotent'])->prefix('api/v1')->post('_test/flaky', function () use (&$calls) {
            $calls++;

            return $calls === 1 ? response()->json(['error' => true], 503) : response()->json(['ok' => true]);
        });

        $headers = ['X-Idempotency-Key' => 'kunci-uji-0002'];
        $this->postJson('/api/v1/_test/flaky', [], $headers)->assertStatus(503);
        $this->postJson('/api/v1/_test/flaky', [], $headers)->assertOk();
        $this->assertSame(2, $calls);
    }
}
