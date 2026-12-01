<?php

namespace Sewaka\Core\Addons;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Support\CanonicalJson;

/**
 * Memuat file data addon dengan external ID (padanan file data/xml_id Odoo, §2.4).
 *
 * Format file data (PHP yang mengembalikan array):
 *   return [
 *     'table'    => 'permissions',      // tabel tujuan
 *     'key'      => 'code',             // kolom kunci; bila null dipakai ULID 'id'
 *     'noupdate' => false,              // true: tidak ditimpa saat upgrade
 *     'records'  => ['pms.perm_view' => ['code' => 'pms.reservation.view', ...]],
 *   ];
 *
 * Setiap record dicatat di module_data(module_code, external_id → table, record_id),
 * sehingga upgrade bisa memperbarui/menghapusnya dan uninstall bisa membersihkannya.
 */
class DataLoader
{
    /** @return int jumlah record yang dimuat */
    public function load(Manifest $manifest, bool $withDemo = false): int
    {
        $files = $manifest->data;
        if ($withDemo) {
            $files = array_merge($files, $manifest->demo);
        }

        $seen = [];
        $count = 0;

        foreach ($files as $relative) {
            $file = $manifest->path.'/'.ltrim($relative, '/');
            if (! is_file($file)) {
                throw new AddonException("File data {$relative} milik addon {$manifest->code} tidak ditemukan.");
            }

            $spec = require $file;
            if (! is_array($spec) || ! isset($spec['table'], $spec['records']) || ! is_array($spec['records'])) {
                throw new AddonException("File data {$relative} harus mengembalikan ['table' => ..., 'records' => [...]].");
            }

            foreach ($spec['records'] as $externalId => $attributes) {
                $externalId = str_contains((string) $externalId, '.') ? (string) $externalId : $manifest->code.'.'.$externalId;
                $this->upsert($manifest->code, $externalId, (string) $spec['table'], $spec['key'] ?? null, (array) $attributes, (bool) ($spec['noupdate'] ?? false));
                $seen[] = $externalId;
                $count++;
            }
        }

        $this->removeOrphans($manifest->code, $seen);

        return $count;
    }

    /**
     * Hapus record yang dibuat addon (dipakai saat uninstall).
     * Mode simpan data: hanya record di tabel milik addon lain/Core yang dihapus;
     * record di tabel addon sendiri (berprefiks) ikut disimpan bersama tabelnya.
     */
    public function removeAll(Manifest $manifest, bool $includeOwnTables = false): void
    {
        $this->removeOrphans($manifest->code, [], $includeOwnTables ? null : $manifest->tablePrefix);
    }

    /** @param  array<string, mixed>  $attributes */
    private function upsert(string $module, string $externalId, string $table, ?string $key, array $attributes, bool $noupdate): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $checksum = CanonicalJson::hash($attributes);
        $map = DB::table('module_data')->where(['module_code' => $module, 'external_id' => $externalId, 'hotel_key' => ''])->first();

        if ($map !== null) {
            $exists = DB::table($map->table_name)->where($key ?? 'id', $map->record_id)->exists();
            if ($exists) {
                if (! $noupdate && ! $map->noupdate && $map->checksum !== $checksum) {
                    DB::table($map->table_name)->where($key ?? 'id', $map->record_id)->update($attributes);
                    DB::table('module_data')->where('id', $map->id)->update(['checksum' => $checksum, 'updated_at' => $now]);
                }

                return;
            }
            DB::table('module_data')->where('id', $map->id)->delete();
        }

        if ($key === null) {
            $attributes['id'] ??= (string) Str::ulid();
            $recordId = $attributes['id'];
        } else {
            $recordId = $attributes[$key] ?? throw new AddonException("Record {$externalId} tidak memiliki kolom kunci '{$key}'.");
        }

        DB::table($table)->insert($attributes);
        DB::table('module_data')->insert([
            'module_code' => $module,
            'external_id' => $externalId,
            'table_name' => $table,
            'record_id' => (string) $recordId,
            'hotel_key' => '',
            'noupdate' => $noupdate,
            'checksum' => $checksum,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param  list<string>  $keep */
    private function removeOrphans(string $module, array $keep, ?string $skipPrefix = null): void
    {
        $query = DB::table('module_data')->where('module_code', $module);
        if ($skipPrefix !== null && $skipPrefix !== '') {
            $query->where('table_name', 'not like', $skipPrefix.'%');
        }
        if ($keep !== []) {
            $query->whereNotIn('external_id', $keep);
        }

        foreach ($query->get() as $map) {
            $keyColumn = $this->keyColumn($map->table_name, $map->record_id);
            if ($keyColumn !== null) {
                DB::table($map->table_name)->where($keyColumn, $map->record_id)->delete();
            }
            DB::table('module_data')->where('id', $map->id)->delete();
        }
    }

    private function keyColumn(string $table, string $recordId): ?string
    {
        if (! Schema::hasTable($table)) {
            return null;
        }

        foreach (['id', 'code', 'key'] as $column) {
            if (Schema::hasColumn($table, $column)
                && DB::table($table)->where($column, $recordId)->exists()) {
                return $column;
            }
        }

        return null;
    }
}
