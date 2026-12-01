<?php

namespace Sewaka\Pms\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\Http\ProblemException;
use Sewaka\Pms\Events\InventoryChanged;

/**
 * Penulis tunggal pms_inventory_daily (spesifikasi PMS §3.1).
 *
 * Setiap perubahan pemakaian mengunci baris malam terkait (SELECT ... FOR UPDATE,
 * urut tanggal agar tidak deadlock), memeriksa kapasitas, menulis angka baru,
 * dan menerbitkan pms.InventoryChanged dalam transaksi yang sama.
 */
class InventoryLedger
{
    /** Tolak bila kapasitas terlampaui. */
    public const STRICT = 'strict';

    /** Boleh melampaui kapasitas sampai overbook_limit (izin pms.reservation.overbook). */
    public const OVERBOOK = 'overbook';

    /** Selalu diterima (booking OTA yang sudah terjual); hasilnya bisa overbooked. */
    public const FORCE = 'force';

    /** Kolom pemakaian yang boleh diubah lewat adjust(). */
    public const BUCKETS = ['sold', 'blocked', 'tentative_held', 'out_of_order'];

    public function __construct(private HotelContext $hotel, private OutboxPublisher $outbox) {}

    /**
     * Ubah pemakaian untuk malam [arrival, departure).
     *
     * @param  array<string, int>  $deltas  mis. ['sold' => 1] atau ['tentative_held' => -1, 'sold' => 1]
     * @return list<InventoryNight> angka setelah perubahan
     */
    public function adjust(string $roomTypeId, string $arrival, string $departure, array $deltas, string $reason, string $mode = self::STRICT): array
    {
        $nights = $this->nights($arrival, $departure);
        foreach ($deltas as $bucket => $delta) {
            if (! in_array($bucket, self::BUCKETS, true) || ! is_int($delta)) {
                throw new \InvalidArgumentException("Kolom inventori tidak dikenal: {$bucket}");
            }
        }
        $deltas = array_filter($deltas);
        if ($deltas === []) {
            return [];
        }

        $hotelId = $this->hotel->require();

        if (end($nights) > $this->horizonEnd()) {
            throw new ProblemException(422, 'inventory_out_of_horizon', 'Tanggal di luar horizon inventori',
                'Reservasi hanya bisa dibuat sampai '.$this->horizonEnd().'.');
        }

        return DB::transaction(function () use ($hotelId, $roomTypeId, $nights, $deltas, $reason, $mode) {
            $this->ensureRows($roomTypeId, $nights[0], end($nights));

            $rows = DB::table('pms_inventory_daily')
                ->where('hotel_id', $hotelId)->where('room_type_id', $roomTypeId)
                ->whereBetween('night', [$nights[0], end($nights)])
                ->orderBy('night')
                ->lockForUpdate()
                ->get();

            if ($rows->count() !== count($nights)) {
                throw new ProblemException(422, 'inventory_out_of_horizon', 'Tanggal di luar horizon inventori',
                    'Inventori untuk sebagian malam belum tersedia.');
            }

            $consumptionDelta = ($deltas['sold'] ?? 0) + ($deltas['blocked'] ?? 0) + ($deltas['tentative_held'] ?? 0) + ($deltas['out_of_order'] ?? 0);
            $short = [];
            $result = [];
            $now = now('UTC')->format('Y-m-d H:i:s.u');

            foreach ($rows as $row) {
                $new = (array) $row;
                foreach ($deltas as $bucket => $delta) {
                    $new[$bucket] = (int) $row->{$bucket} + $delta;
                    if ($new[$bucket] < 0) {
                        throw new ProblemException(409, 'inventory_underflow', 'Inventori tidak konsisten',
                            "Nilai {$bucket} untuk malam ".substr((string) $row->night, 0, 10).' akan menjadi negatif.');
                    }
                }

                $night = InventoryNight::fromRow((object) $new);
                if ($consumptionDelta > 0 && $mode !== self::FORCE) {
                    $allowance = $mode === self::OVERBOOK ? $night->overbookLimit : 0;
                    if ($night->available() < -$allowance) {
                        $short[] = ['night' => $night->night, 'available' => $night->available() + $consumptionDelta];
                    }
                }
                $result[] = [$row, $new, $night];
            }

            if ($short !== []) {
                throw new ProblemException(409, 'no_availability', 'Kamar tidak tersedia',
                    'Tipe kamar ini tidak cukup tersedia untuk sebagian malam.', ['nights' => $short]);
            }

            foreach ($result as [$row, $new]) {
                $update = ['version' => (int) $row->version + 1, 'updated_at' => $now];
                foreach (array_keys($deltas) as $bucket) {
                    $update[$bucket] = $new[$bucket];
                }
                DB::table('pms_inventory_daily')
                    ->where('hotel_id', $hotelId)->where('room_type_id', $roomTypeId)->where('night', $row->night)
                    ->update($update);
            }

            $this->outbox->publish(new InventoryChanged($hotelId, $roomTypeId, $nights[0], end($nights), $reason));

            return array_column($result, 2);
        });
    }

    /** Samakan total_rooms malam mendatang dengan jumlah kamar fisik aktif tipe ini. */
    public function syncTotals(string $roomTypeId, string $reason = 'room_catalog_changed'): void
    {
        $hotelId = $this->hotel->require();
        $from = $this->today();
        $to = $this->horizonEnd();

        DB::transaction(function () use ($hotelId, $roomTypeId, $from, $to, $reason) {
            $this->ensureRows($roomTypeId, $from, $to);
            $count = $this->activeRoomCount($roomTypeId);

            $changed = DB::table('pms_inventory_daily')
                ->where('hotel_id', $hotelId)->where('room_type_id', $roomTypeId)
                ->where('night', '>=', $from)->where('total_rooms', '!=', $count)
                ->update(['total_rooms' => $count, 'version' => DB::raw('version + 1'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

            if ($changed > 0) {
                $this->outbox->publish(new InventoryChanged($hotelId, $roomTypeId, $from, $to, $reason));
            }
        });
    }

    /** Siapkan baris sampai horizon untuk semua tipe kamar di hotel aktif. Mengembalikan jumlah baris baru. */
    public function extendHorizon(): int
    {
        $hotelId = $this->hotel->require();
        $created = 0;
        foreach (DB::table('pms_room_types')->where('hotel_id', $hotelId)->pluck('id') as $roomTypeId) {
            $created += $this->ensureRows((string) $roomTypeId, $this->today(), $this->horizonEnd());
        }

        return $created;
    }

    /** Tanggal hari ini di zona waktu hotel (pengganti tanggal bisnis sampai Night Audit M13 terpasang). */
    public function today(): string
    {
        // Baca-saja dari tabel Core; diganti kontrak BusinessDate saat Night Audit tersedia.
        $tz = DB::table('hotels')->where('id', $this->hotel->require())->value('timezone') ?: 'Asia/Jakarta';

        return CarbonImmutable::now($tz)->toDateString();
    }

    public function horizonEnd(): string
    {
        $days = max(1, (int) config('pms.inventory_horizon_days', 730));

        return CarbonImmutable::parse($this->today())->addDays($days - 1)->toDateString();
    }

    /** Sisipkan baris yang belum ada untuk [from, to] (inklusif). */
    private function ensureRows(string $roomTypeId, string $from, string $to): int
    {
        $hotelId = $this->hotel->require();
        $existing = DB::table('pms_inventory_daily')
            ->where('hotel_id', $hotelId)->where('room_type_id', $roomTypeId)
            ->whereBetween('night', [$from, $to])->count();

        $start = CarbonImmutable::parse($from);
        $days = $start->diffInDays(CarbonImmutable::parse($to)) + 1;
        if ($existing >= $days) {
            return 0;
        }

        $total = $this->activeRoomCount($roomTypeId);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $rows = [];
        for ($i = 0; $i < $days; $i++) {
            $rows[] = ['hotel_id' => $hotelId, 'room_type_id' => $roomTypeId, 'night' => $start->addDays($i)->toDateString(),
                'total_rooms' => $total, 'updated_at' => $now];
        }

        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $inserted += DB::table('pms_inventory_daily')->insertOrIgnore($chunk);
        }

        return $inserted;
    }

    private function activeRoomCount(string $roomTypeId): int
    {
        return DB::table('pms_rooms')->where('hotel_id', $this->hotel->require())
            ->where('room_type_id', $roomTypeId)->where('active', true)->count();
    }

    /** @return non-empty-list<string> malam [arrival, departure) */
    private function nights(string $arrival, string $departure): array
    {
        $a = CarbonImmutable::createFromFormat('!Y-m-d', $arrival);
        $d = CarbonImmutable::createFromFormat('!Y-m-d', $departure);
        if ($a === false || $d === false || $d->lessThanOrEqualTo($a)) {
            throw new ProblemException(422, 'invalid_stay_dates', 'Tanggal menginap tidak valid', 'Tanggal berangkat harus setelah tanggal datang.');
        }

        $nights = [];
        for ($n = $a; $n->lessThan($d); $n = $n->addDay()) {
            $nights[] = $n->toDateString();
        }

        return $nights;
    }
}
