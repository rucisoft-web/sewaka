# Front Office (PMS) — M05

Addon SEWAKA untuk operasional front office: katalog kamar, inventori harian, reservasi,
check-in/out, dan folio tamu. Spesifikasi: *SEWAKA PMS (M05) & Channel OTA (M17) — Spesifikasi Detail*.

Status: **PMS-1** katalog kamar, **PMS-2** inventori harian (`pms_inventory_daily`, `InventoryLedger`, `AvailabilityQuery`).

## API (`/api/v1/pms`, header `X-Hotel-Id`)

| Metode & path | Izin |
|---|---|
| `GET /room-types` · `GET /room-types/{id}` | `pms.room.view` |
| `POST /room-types` · `PATCH /room-types/{id}` (header `If-Match: <version>`) | `pms.room.manage` |
| `GET /floors` · `POST /floors` | `pms.room.view` / `pms.room.manage` |
| `GET /rooms?room_type_id=&floor_id=&active=` · `GET /rooms/{id}` | `pms.room.view` |
| `POST /rooms` · `PATCH /rooms/{id}` (header `If-Match`) | `pms.room.manage` |
| `GET /availability?from=&to=&room_type_id=` (maks. 93 malam) | `pms.availability.view` |

Addon lain membaca katalog lewat kontrak `Sewaka\Pms\Contracts\RoomCatalog`.

## Inventori harian

- Satu baris per tipe kamar per malam, disiapkan sampai `pms.inventory_horizon_days` (default 730) oleh
  `pms:inventory:extend` (dijadwalkan 00:30 setiap hari) dan otomatis saat kamar ditambah/dipindah/dinonaktifkan.
- Hanya `InventoryLedger::adjust()` yang mengubah pemakaian (`sold`, `blocked`, `tentative_held`, `out_of_order`):
  baris dikunci `FOR UPDATE` urut tanggal, kapasitas diperiksa (mode `strict`, `overbook`, `force`), lalu event
  `pms.InventoryChanged` diterbitkan dalam transaksi yang sama.
- Tanggal "hari ini" memakai zona waktu hotel sampai kontrak tanggal bisnis Night Audit (M13) tersedia.
