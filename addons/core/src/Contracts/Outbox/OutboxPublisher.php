<?php

namespace Sewaka\Core\Contracts\Outbox;

interface OutboxPublisher
{
    /**
     * Simpan event ke outbox_messages. Panggil DI DALAM transaksi DB yang
     * sama dengan perubahan bisnisnya, supaya keduanya atomik.
     *
     * @return string message_id
     */
    public function publish(DomainEvent $event): string;
}
