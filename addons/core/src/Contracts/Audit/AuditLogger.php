<?php

namespace Sewaka\Core\Contracts\Audit;

/**
 * Penulis audit append-only (spesifikasi §7). Hanya lewat kontrak ini
 * baris audit_logs ditulis; tidak ada modul yang menulis tabel itu langsung.
 */
interface AuditLogger
{
    /**
     * @param  string  $action  mis. 'core.user.status_changed', 'pms.folio.voided'
     * @param  array<string, array{from: mixed, to: mixed}>|null  $changes  diff field, disaring otomatis
     * @param  array{
     *     module?: string,
     *     subject_type?: string,
     *     subject_id?: string,
     *     hotel_id?: string|null,
     *     reason?: string,
     *     approval_request_id?: string,
     *     on_behalf_of_user_id?: string,
     *     before?: array<string, mixed>,
     *     after?: array<string, mixed>,
     * }  $context
     * @return string ULID baris audit
     */
    public function record(string $action, ?array $changes = null, array $context = []): string;
}
