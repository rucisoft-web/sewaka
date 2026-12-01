<?php

namespace Sewaka\Core\Inbox;

use Illuminate\Database\ConnectionInterface;
use Sewaka\Core\Contracts\Inbox\IdempotentConsumer;

class DatabaseIdempotentConsumer implements IdempotentConsumer
{
    public function __construct(private ConnectionInterface $db) {}

    public function handle(string $consumer, string $messageId, callable $callback): bool
    {
        return $this->db->transaction(function () use ($consumer, $messageId, $callback): bool {
            $inserted = $this->db->table('inbox_messages')->insertOrIgnore([
                'consumer' => $consumer,
                'message_id' => $messageId,
                'processed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            if ($inserted === 0) {
                return false;
            }

            $callback();

            return true;
        });
    }
}
