# Front Office (PMS) — M05

Addon SEWAKA untuk operasional front office: katalog kamar, inventori harian, reservasi,
check-in/out, dan folio tamu. Spesifikasi: *SEWAKA PMS (M05) & Channel OTA (M17) — Spesifikasi Detail*.

Status: **PMS-1** — katalog kamar (tipe kamar, lantai, kamar) dan API-nya.

## API (`/api/v1/pms`, header `X-Hotel-Id`)

| Metode & path | Izin |
|---|---|
| `GET /room-types` · `GET /room-types/{id}` | `pms.room.view` |
| `POST /room-types` · `PATCH /room-types/{id}` (header `If-Match: <version>`) | `pms.room.manage` |
| `GET /floors` · `POST /floors` | `pms.room.view` / `pms.room.manage` |
| `GET /rooms?room_type_id=&floor_id=&active=` · `GET /rooms/{id}` | `pms.room.view` |
| `POST /rooms` · `PATCH /rooms/{id}` (header `If-Match`) | `pms.room.manage` |

Addon lain membaca katalog lewat kontrak `Sewaka\Pms\Contracts\RoomCatalog`.
