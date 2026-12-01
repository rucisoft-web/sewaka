<?php

namespace Sewaka\Core\Numbering;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Sewaka\Core\Contracts\Numbering\DocumentNumberGenerator;
use Sewaka\Core\Domain\Organization\Hotel;

/**
 * Nomor dokumen unik per hotel/jenis/periode (§4.6). Baris document_sequences
 * dikunci FOR UPDATE di dalam transaksi pemanggil, jadi tidak ada duplikat
 * walau dipanggil paralel. Periode dihitung pada zona waktu hotel.
 *
 * Pola (config sewaka.numbering): {HOTEL} {DOC} {YYYY} {YY} {MM} {SEQ:n}
 * Pengaturan pola per hotel/jenis dokumen menyusul bersama hotel_settings.
 */
class DatabaseDocumentNumberGenerator implements DocumentNumberGenerator
{
    public function __construct(private ConnectionInterface $db) {}

    public function next(string $hotelId, string $docType, ?\DateTimeInterface $at = null): string
    {
        $hotel = Hotel::query()->findOrFail($hotelId);
        $local = CarbonImmutable::instance($at ?? now())->setTimezone($hotel->timezone);

        $reset = (string) config('sewaka.numbering.default_reset', 'monthly');
        $pattern = (string) config('sewaka.numbering.default_pattern');
        $periodKey = match ($reset) {
            'yearly' => $local->format('Y'),
            'never' => 'ALL',
            default => $local->format('Ym'),
        };

        $value = $this->db->transaction(function () use ($hotelId, $docType, $periodKey): int {
            $row = $this->db->table('document_sequences')
                ->where(['hotel_id' => $hotelId, 'doc_type' => $docType, 'period_key' => $periodKey])
                ->lockForUpdate()->first();

            $now = now('UTC')->format('Y-m-d H:i:s.u');

            if ($row === null) {
                $this->db->table('document_sequences')->insertOrIgnore([
                    'hotel_id' => $hotelId, 'doc_type' => $docType, 'period_key' => $periodKey,
                    'next_value' => 1, 'updated_at' => $now,
                ]);
                $row = $this->db->table('document_sequences')
                    ->where(['hotel_id' => $hotelId, 'doc_type' => $docType, 'period_key' => $periodKey])
                    ->lockForUpdate()->first();
            }

            $this->db->table('document_sequences')
                ->where(['hotel_id' => $hotelId, 'doc_type' => $docType, 'period_key' => $periodKey])
                ->update(['next_value' => $row->next_value + 1, 'updated_at' => $now]);

            return (int) $row->next_value;
        });

        return preg_replace_callback('/\{(HOTEL|DOC|YYYY|YY|MM|SEQ(?::(\d+))?)\}/', function (array $m) use ($hotel, $docType, $local, $value) {
            return match (true) {
                $m[1] === 'HOTEL' => $hotel->code,
                $m[1] === 'DOC' => $docType,
                $m[1] === 'YYYY' => $local->format('Y'),
                $m[1] === 'YY' => $local->format('y'),
                $m[1] === 'MM' => $local->format('m'),
                default => str_pad((string) $value, (int) ($m[2] ?? 1), '0', STR_PAD_LEFT),
            };
        }, $pattern);
    }
}
