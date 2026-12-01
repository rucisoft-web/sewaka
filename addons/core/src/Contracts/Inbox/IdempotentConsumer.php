<?php

namespace Sewaka\Core\Contracts\Inbox;

interface IdempotentConsumer
{
    /**
     * Jalankan $callback tepat sekali untuk pasangan (consumer, messageId).
     * Penanda "sudah diproses" dan efek $callback berada dalam satu transaksi.
     *
     * @return bool true bila callback dijalankan, false bila pesan sudah pernah diproses
     */
    public function handle(string $consumer, string $messageId, callable $callback): bool;
}
