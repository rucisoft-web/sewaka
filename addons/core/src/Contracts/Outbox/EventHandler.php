<?php

namespace Sewaka\Core\Contracts\Outbox;

/**
 * Konsumen event outbox. Dijalankan lewat IdempotentConsumer sehingga
 * pesan yang sama tidak pernah diproses dua kali oleh konsumen yang sama.
 */
interface EventHandler
{
    /** @param  array<string, mixed>  $envelope  Amplop event (§15.1) */
    public function handle(array $envelope): void;
}
