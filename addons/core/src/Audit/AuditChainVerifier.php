<?php

namespace Sewaka\Core\Audit;

use Illuminate\Database\ConnectionInterface;

class AuditChainVerifier
{
    public function __construct(private ConnectionInterface $db) {}

    /**
     * Hitung ulang rantai hash satu hotel (atau 'platform').
     *
     * @return array{ok: bool, checked: int, broken_id: int|null}
     */
    public function verify(?string $hotelId): array
    {
        $prev = DatabaseAuditLogger::GENESIS;
        $checked = 0;
        $broken = null;

        $query = $this->db->table('audit_logs')->orderBy('id');
        $hotelId === null ? $query->whereNull('hotel_id') : $query->where('hotel_id', $hotelId);

        foreach ($query->lazyById(500) as $row) {
            $row = (array) $row;
            $checked++;

            if ($row['prev_hash'] !== $prev || DatabaseAuditLogger::computeHash($prev, $row) !== $row['row_hash']) {
                $broken = (int) $row['id'];
                break;
            }

            $prev = $row['row_hash'];
        }

        return ['ok' => $broken === null, 'checked' => $checked, 'broken_id' => $broken];
    }
}
