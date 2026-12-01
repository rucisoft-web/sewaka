<?php

namespace Sewaka\Core\Tests\Feature;

use Fixture\Alpha\AlphaServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Sewaka\Core\Addons\AddonManager;
use Sewaka\Core\Contracts\Inbox\IdempotentConsumer;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Outbox\DeliverOutboxMessage;
use Sewaka\Core\Outbox\EventSubscriptions;
use Sewaka\Core\Outbox\OutboxDispatcher;
use Sewaka\Core\Support\Correlation;
use Sewaka\Core\Tests\Support\FailingHandler;
use Sewaka\Core\Tests\Support\RecordingHandler;
use Sewaka\Core\Tests\Support\TestEvent;
use Sewaka\Core\Tests\TestCase;

class OutboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RecordingHandler::$received = [];
    }

    public function test_event_is_only_stored_when_the_business_transaction_commits(): void
    {
        $outbox = $this->app->make(OutboxPublisher::class);

        try {
            DB::transaction(function () use ($outbox) {
                $outbox->publish(new TestEvent('batal'));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        DB::transaction(fn () => $outbox->publish(new TestEvent('jadi')));

        $this->assertSame(['jadi'], DB::table('outbox_messages')->pluck('aggregate_id')->all());
        $row = DB::table('outbox_messages')->first();
        $this->assertSame('core', $row->module_code);
        $this->assertSame('pending', $row->status);
        $this->assertSame($this->app->make(Correlation::class)->id(), $row->correlation_id);
    }

    public function test_dispatcher_delivers_to_each_subscriber_once(): void
    {
        $hotel = $this->makeHotel();
        $this->app->make(EventSubscriptions::class)->subscribe('core.TestHappened', 'test.recorder', RecordingHandler::class);
        $id = $this->app->make(OutboxPublisher::class)->publish(new TestEvent('R1', $hotel->getKey()));

        $this->assertSame(1, $this->app->make(OutboxDispatcher::class)->dispatchBatch());

        $this->assertCount(1, RecordingHandler::$received);
        $envelope = RecordingHandler::$received[0];
        $this->assertSame($id, $envelope['id']);
        $this->assertSame('core.TestHappened', $envelope['type']);
        $this->assertSame($hotel->getKey(), $envelope['hotel_id']);
        $this->assertSame(['aggregate' => 'R1'], $envelope['data']);
        $this->assertSame('dispatched', DB::table('outbox_messages')->value('status'));
        $this->assertSame('delivered', DB::table('outbox_deliveries')->value('status'));

        // pengiriman ulang (at-least-once) tidak menjalankan handler dua kali
        $delivery = DB::table('outbox_deliveries')->first();
        DB::table('outbox_deliveries')->where('id', $delivery->id)->update(['status' => 'pending']);
        dispatch(new DeliverOutboxMessage($delivery->id));
        $this->assertCount(1, RecordingHandler::$received);
        $this->assertSame(0, $this->app->make(OutboxDispatcher::class)->dispatchBatch());
    }

    public function test_failed_delivery_is_retried_then_marked_dead(): void
    {
        Queue::fake();
        $this->app->make(EventSubscriptions::class)->subscribe('core.TestHappened', 'test.failing', FailingHandler::class);
        $this->app->make(OutboxPublisher::class)->publish(new TestEvent('F1'));
        $this->app->make(OutboxDispatcher::class)->dispatchBatch();

        Queue::assertPushed(DeliverOutboxMessage::class, 1);
        $delivery = DB::table('outbox_deliveries')->first();
        $job = new DeliverOutboxMessage($delivery->id);
        $this->assertSame(10, $job->tries());
        $this->assertSame([10, 30, 120, 600, 3600, 21600], $job->backoff());

        try {
            $this->app->call([$job, 'handle']);
            $this->fail('Handler seharusnya gagal.');
        } catch (\RuntimeException $e) {
            $this->assertSame('konsumen sedang gangguan', $e->getMessage());
        }
        $row = DB::table('outbox_deliveries')->find($delivery->id);
        $this->assertSame('retrying', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame('konsumen sedang gangguan', $row->last_error);

        $job->failed(new \RuntimeException('menyerah'));
        $this->assertSame('dead', DB::table('outbox_deliveries')->find($delivery->id)->status);

        // replay manual oleh admin
        $this->artisan('sewaka:outbox:replay', ['message_id' => $delivery->message_id])->assertSuccessful();
        Queue::assertPushed(DeliverOutboxMessage::class, 2);
    }

    public function test_idempotent_consumer_runs_callback_once(): void
    {
        $consumer = $this->app->make(IdempotentConsumer::class);
        $runs = 0;

        $this->assertTrue($consumer->handle('pms.folio', 'MSG-1', function () use (&$runs) {
            $runs++;
        }));
        $this->assertFalse($consumer->handle('pms.folio', 'MSG-1', function () use (&$runs) {
            $runs++;
        }));
        $this->assertTrue($consumer->handle('hk.board', 'MSG-1', function () use (&$runs) {
            $runs++;
        }));

        $this->assertSame(2, $runs);
    }

    public function test_failed_callback_can_be_retried(): void
    {
        $consumer = $this->app->make(IdempotentConsumer::class);

        try {
            $consumer->handle('pms.folio', 'MSG-2', fn () => throw new \RuntimeException('gagal'));
        } catch (\RuntimeException) {
        }

        $this->assertTrue($consumer->handle('pms.folio', 'MSG-2', fn () => null));
    }

    public function test_addon_subscription_receives_lifecycle_events(): void
    {
        $manager = $this->app->make(AddonManager::class);
        $manager->scan();
        $op = $manager->plan('install', ['alpha']);
        $manager->execute($op, $op->plan_hash);

        // Pada request berikutnya provider addon terdaftar dari cache; di tes kita daftarkan manual.
        $this->app->register(AlphaServiceProvider::class);
        $this->app->make(OutboxDispatcher::class)->dispatchBatch();

        $this->assertTrue(DB::table('alpha_items')->where('name', 'seen:alpha')->exists());
        $this->assertSame('delivered', DB::table('outbox_deliveries')->where('consumer', 'alpha.on_module_installed')->value('status'));
    }
}
