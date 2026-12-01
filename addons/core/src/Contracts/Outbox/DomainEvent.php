<?php

namespace Sewaka\Core\Contracts\Outbox;

use Illuminate\Support\Str;

/**
 * Event domain yang dikirim lewat transactional outbox (spesifikasi §8, §15).
 *
 * Subkelas cukup mengisi type(), aggregateType(), aggregateId(), dan data().
 */
abstract class DomainEvent
{
    public readonly string $id;

    public readonly \DateTimeImmutable $occurredAt;

    public function __construct(?string $id = null, ?\DateTimeImmutable $occurredAt = null)
    {
        $this->id = $id ?? (string) Str::ulid();
        $this->occurredAt = $occurredAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** Nama event, mis. 'core.UserAccessRevoked'. */
    abstract public function type(): string;

    abstract public function aggregateType(): string;

    abstract public function aggregateId(): string;

    /** @return array<string, mixed> Data minimum yang aman (tanpa PII yang tidak perlu). */
    abstract public function data(): array;

    public function version(): int
    {
        return 1;
    }

    /** Kode addon penerbit. */
    public function module(): string
    {
        return explode('.', $this->type(), 2)[0];
    }

    /** null = event tingkat platform. */
    public function hotelId(): ?string
    {
        return null;
    }
}
