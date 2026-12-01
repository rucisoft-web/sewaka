<?php

namespace Sewaka\Core\Contracts\Numbering;

interface DocumentNumberGenerator
{
    /**
     * Ambil nomor dokumen berikutnya, unik per hotel/jenis/periode (§4.6).
     * Panggil di dalam transaksi bisnis yang memakai nomor tersebut.
     *
     * @param  string  $docType  mis. 'INV', 'RSV', 'PO'
     */
    public function next(string $hotelId, string $docType, ?\DateTimeInterface $at = null): string;
}
