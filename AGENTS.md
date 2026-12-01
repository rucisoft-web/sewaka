# SEWAKA — panduan untuk agen dan kontributor

SEWAKA adalah satu aplikasi Laravel 13 (PHP 8.3, MySQL 8) dengan model addon seperti Odoo 18.
Semua fitur, termasuk Core, adalah addon di folder `addons/<kode>/` dengan manifest `addon.json`.
Spesifikasi acuan: *SEWAKA Core (M01) — spesifikasi detail v0.6*.

## Struktur

- `addons/core/` — Core (M01): tenancy hotel, audit, outbox/inbox, idempotensi, penomoran dokumen,
  Manajer Addon. Namespace `Sewaka\Core\`, tes di `addons/core/tests/`.
- `addons/<kode>/` — addon lain (PMS, HK, OTA, ...). Lihat `addons/core/docs/membuat-addon.md`.
- `config/sewaka.php` — addons path, outbox, idempotensi, penomoran.

## Aturan wajib

1. **Addon lain hanya bergantung pada `Sewaka\Core\Contracts\*`**, bukan kelas implementasi Core.
2. **Tabel addon wajib memakai `table_prefix` addon** (mis. `pms_`). Purge menghapus tabel berdasarkan prefix.
3. **Data operasional per hotel**: model memakai `BelongsToHotel` (kolom `hotel_id`, ULID). Query tanpa hotel aktif
   sengaja gagal (`MissingHotelContextException`). Job antrean memakai `HotelAwareJob`.
4. **Primary key ULID** (`HasUlids`). Data yang bisa diedit bersamaan memakai `HasOptimisticLock` dengan kolom
   `version` (bukan `lock_version`); konflik menjadi HTTP 409 `version_conflict`.
5. **Perubahan penting dicatat** lewat `AuditLogger::record()` dan event antar-addon lewat
   `OutboxPublisher::publish()` di dalam transaksi bisnis yang sama. Jangan memanggil addon lain secara langsung.
6. **Konsumen event idempoten**: handler dipanggil lewat `IdempotentConsumer`; anggap event bisa datang lebih dari sekali.
7. **POST yang membuat transaksi** memakai middleware `sewaka.idempotent` (header `X-Idempotency-Key`).
8. **Error API** berformat RFC 9457 `application/problem+json`; lempar `ProblemException` untuk error bisnis.
9. **Izin**: periksa lewat `Authorizer::can()`. Sampai modul hak akses (RBAC) terpasang, Core memakai
   `DenyAllAuthorizer` — semua ditolak.
10. Teks antarmuka dan pesan error berbahasa Indonesia.

## Perintah

```sh
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate                      # migrasi Core
php artisan sewaka:addon:scan            # perbarui daftar app
php artisan sewaka:addon:install pms     # pasang addon + dependensinya
php artisan sewaka:addon:list
vendor/bin/phpunit                       # tes (SQLite in-memory)
vendor/bin/pint                          # format kode
```

Tes di MySQL: `DB_CONNECTION=mysql DB_DATABASE=sewaka_test DB_USERNAME=... DB_PASSWORD=... vendor/bin/phpunit`.
CI menjalankan Pint dan tes di SQLite serta MySQL 8.
