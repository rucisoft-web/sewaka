<?php

namespace Sewaka\Core\Outbox;

use Illuminate\Database\ConnectionInterface;

/**
 * Mengambil pesan outbox pending dan membuat satu delivery per konsumen,
 * lalu mengantrekan job DeliverOutboxMessage (§8.1). Pengiriman minimal sekali.
 */
class OutboxDispatcher
{
    public function __construct(private ConnectionInterface $db, private EventSubscriptions $subscriptions) {}

    /** @return int jumlah pesan yang diproses */
    public function dispatchBatch(?int $limit = null): int
    {
        $limit ??= (int) config('sewaka.outbox.batch_size', 100);
        $deliveryIds = [];

        $count = $this->db->transaction(function () use ($limit, &$deliveryIds): int {
            $query = $this->db->table('outbox_messages')
                ->where('status', 'pending')
                ->where('available_at', '<=', now('UTC')->format('Y-m-d H:i:s.u'))
                ->orderBy('id')
                ->limit($limit);

            $messages = ($this->db->getDriverName() === 'mysql'
                ? $query->lock('FOR UPDATE SKIP LOCKED')
                : $query)->get();

            $now = now('UTC')->format('Y-m-d H:i:s.u');

            foreach ($messages as $message) {
                foreach (array_keys($this->subscriptions->for($message->event_type)) as $consumer) {
                    $this->db->table('outbox_deliveries')->insertOrIgnore([
                        'message_id' => $message->message_id,
                        'consumer' => $consumer,
                        'status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $deliveryIds[] = $this->db->table('outbox_deliveries')
                        ->where('message_id', $message->message_id)->where('consumer', $consumer)->value('id');
                }

                $this->db->table('outbox_messages')->where('id', $message->id)
                    ->update(['status' => 'dispatched', 'dispatched_at' => $now]);
            }

            return $messages->count();
        });

        foreach ($deliveryIds as $id) {
            DeliverOutboxMessage::dispatch((int) $id);
        }

        return $count;
    }
}
