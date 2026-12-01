<?php

namespace Sewaka\Core\Contracts\Approval;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Primitif maker-checker (spesifikasi §6). Kontrak ini sudah dibakukan agar
 * addon bisa menulis kode terhadapnya; implementasi menyusul di PR maker-checker.
 */
interface ApprovalService
{
    /**
     * Ajukan tindakan sensitif. Mengembalikan null bila kebijakan tidak
     * mensyaratkan persetujuan (tindakan boleh dieksekusi langsung), atau
     * ULID approval_request bila harus menunggu checker.
     *
     * @param  array<string, mixed>  $payload  snapshot perubahan yang diminta
     */
    public function request(
        Authenticatable $maker,
        string $actionCode,
        string $subjectType,
        string $subjectId,
        array $payload,
        ?string $amount = null,
        ?string $currency = null,
        ?string $reason = null,
    ): ?string;

    public function approve(Authenticatable $checker, string $approvalRequestId, string $payloadHash, ?string $comment = null): void;

    public function reject(Authenticatable $checker, string $approvalRequestId, string $comment): void;
}
