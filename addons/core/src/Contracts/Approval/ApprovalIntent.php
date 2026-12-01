<?php

namespace Sewaka\Core\Contracts\Approval;

/** Tindakan sensitif yang diajukan maker. */
final class ApprovalIntent
{
    /** @param  array<string, mixed>  $payload  snapshot perubahan yang diminta (jangan berisi rahasia) */
    public function __construct(
        public readonly string $hotelId,
        public readonly string $actionCode,      // mis. 'pos.order.void'
        public readonly string $subjectType,     // mis. 'pos.order'
        public readonly string $subjectId,
        public readonly string $makerUserId,
        public readonly array $payload,
        public readonly ?string $departmentId = null,     // cakupan untuk mencocokkan checker
        public readonly ?string $beneficiaryUserId = null, // orang yang diuntungkan, tidak boleh jadi checker
        public readonly ?string $amount = null,           // desimal sebagai string, mis. '1500000.00'
        public readonly ?string $currency = null,
        public readonly ?string $reason = null,
    ) {}
}
