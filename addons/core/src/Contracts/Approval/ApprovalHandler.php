<?php

namespace Sewaka\Core\Contracts\Approval;

/**
 * Pelaksana aksi yang disetujui. Dipanggil di dalam transaksi dan konteks
 * hotel permintaan. $request berisi kolom approval_requests dengan 'payload'
 * sudah berupa array. Lempar exception untuk menggagalkan (status 'failed').
 */
interface ApprovalHandler
{
    public function execute(array $request): void;

    /** Dipanggil saat permintaan ditolak, dibatalkan, atau kedaluwarsa ($status). */
    public function closed(array $request, string $status): void;
}
