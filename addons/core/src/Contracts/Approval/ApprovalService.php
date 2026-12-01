<?php

namespace Sewaka\Core\Contracts\Approval;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Primitif maker-checker (spesifikasi §6).
 *
 * Alur: modul memanggil request(). Bila tidak ada kebijakan yang berlaku
 * (atau nilai di bawah ambang), handler aksi langsung dijalankan dan hasilnya
 * 'executed'. Bila perlu persetujuan, hasilnya 'pending'; handler dijalankan
 * setelah checker yang sah menyetujui. Handler didaftarkan addon lewat
 * AddonServiceProvider::approvalHandlers().
 */
interface ApprovalService
{
    public function request(ApprovalIntent $intent): ApprovalOutcome;

    /** $payloadHash = hash yang dilihat checker di layar; bila berbeda → 409 approval_payload_changed. */
    public function approve(Authenticatable $checker, string $approvalRequestId, string $payloadHash, ?string $comment = null): ApprovalOutcome;

    /** Alasan penolakan wajib. */
    public function reject(Authenticatable $checker, string $approvalRequestId, string $comment): ApprovalOutcome;

    /** Maker membatalkan permintaannya selama masih pending. */
    public function cancel(Authenticatable $maker, string $approvalRequestId, ?string $reason = null): ApprovalOutcome;
}
