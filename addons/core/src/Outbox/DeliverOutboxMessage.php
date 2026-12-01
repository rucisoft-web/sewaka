<?php

namespace Sewaka\Core\Outbox;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Inbox\IdempotentConsumer;
use Sewaka\Core\Contracts\Outbox\EventHandler;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Throwable;

/** Mengirim satu pesan outbox ke satu konsumen, dengan retry + backoff + dead-letter. */
class DeliverOutboxMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $deliveryId) {}

    public function tries(): int
    {
        return (int) config('sewaka.outbox.max_attempts', 10);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return config('sewaka.outbox.backoff', [10, 30, 120, 600, 3600, 21600]);
    }

    public function handle(EventSubscriptions $subscriptions, IdempotentConsumer $consumer, HotelContext $hotels): void
    {
        $delivery = DB::table('outbox_deliveries')->find($this->deliveryId);
        if ($delivery === null || in_array($delivery->status, ['delivered', 'dead'], true)) {
            return;
        }

        $message = DB::table('outbox_messages')->where('message_id', $delivery->message_id)->first();
        $handlerClass = $subscriptions->handlerFor($delivery->consumer);

        DB::table('outbox_deliveries')->where('id', $delivery->id)->update([
            'attempts' => $delivery->attempts + 1,
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        try {
            if ($message === null || $handlerClass === null) {
                throw new \RuntimeException('Pesan atau handler konsumen tidak ditemukan.');
            }

            $envelope = self::envelope($message);
            /** @var EventHandler $handler */
            $handler = app($handlerClass);

            $run = fn () => $consumer->handle($delivery->consumer, $message->message_id, fn () => $handler->handle($envelope));
            $message->hotel_id ? $hotels->run($message->hotel_id, $run) : $run();

            DB::table('outbox_deliveries')->where('id', $delivery->id)->update([
                'status' => 'delivered',
                'delivered_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'last_error' => null,
            ]);
        } catch (Throwable $e) {
            DB::table('outbox_deliveries')->where('id', $delivery->id)->update([
                'status' => 'retrying',
                'last_error' => mb_substr($e->getMessage(), 0, 2000),
            ]);

            throw $e;
        }
    }

    public function failed(?Throwable $e): void
    {
        DB::table('outbox_deliveries')->where('id', $this->deliveryId)->update([
            'status' => 'dead',
            'last_error' => $e ? mb_substr($e->getMessage(), 0, 2000) : 'gagal',
        ]);
    }

    /** @return array<string, mixed> */
    public static function envelope(object $message): array
    {
        return [
            'id' => $message->message_id,
            'type' => $message->event_type,
            'version' => (int) $message->event_version,
            'occurred_at' => $message->occurred_at,
            'hotel_id' => $message->hotel_id,
            'producer' => $message->module_code,
            'aggregate' => ['type' => $message->aggregate_type, 'id' => $message->aggregate_id],
            'correlation_id' => $message->correlation_id,
            'causation_id' => $message->causation_id,
            'data' => json_decode($message->payload, true),
        ];
    }
}
