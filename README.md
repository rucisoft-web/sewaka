# SEWAKA

Sistem manajemen hotel modular. Satu aplikasi Laravel 13 + MySQL 8 di satu server, dengan addon yang bisa
dipasang dan dilepas seperti menu **Apps** di Odoo 18.

Repositori ini berisi **SEWAKA Core (M01)** — fondasi yang dipakai semua modul:

| Bagian | Isi |
|---|---|
| Manajer Addon | scan `addons/`, rencana dengan dependensi dan `auto_install`, install, upgrade, uninstall simpan data, purge (arsip + persetujuan orang kedua), aktivasi per hotel, perintah `sewaka:addon:*` |
| Tenancy | hotel aktif (`X-Hotel-Id`), global scope yang gagal-tertutup, `BelongsToHotel` |
| Audit | log append-only dengan rantai hash per hotel, trigger MySQL, `sewaka:audit:verify` |
| Messaging | transactional outbox, pengiriman per konsumen dengan retry/backoff/dead-letter, inbox idempoten |
| API | `/api/v1`, error `application/problem+json`, `X-Correlation-Id`, `X-Idempotency-Key`, optimistic lock (409) |
| Penomoran | nomor dokumen per hotel/jenis/periode, zona waktu hotel |
| Pusat Hak Akses | izin per modul dalam tangga level, template peran jabatan, penugasan dengan cakupan hotel/gedung/department dan masa berlaku, override naik/batas (cap), aturan pemisahan tugas, wizard akses awal, salin/bandingkan/simulasi/ubah massal, perintah `sewaka:access:*` |
| Maker-checker | kebijakan per aksi (ambang nilai, izin checker, jumlah checker, kedaluwarsa), ajukan/setujui/tolak/batalkan, handler per aksi dari addon, penugasan peran berisiko tinggi wajib disetujui GM, perintah `sewaka:approval:*` |

Menyusul di PR berikutnya: login/identitas, delegasi, UI admin, sistem tema, tombol Bantuan.

## Menjalankan

```sh
composer install
cp .env.example .env && php artisan key:generate
# atur DB_* ke MySQL 8 di .env
php artisan migrate
php artisan sewaka:addon:scan
php artisan sewaka:addon:list
```

Pada MySQL dengan binary log aktif, pengguna migrasi perlu hak `TRIGGER` dan
`log_bin_trust_function_creators=1` (untuk trigger append-only pada `audit_logs`).

Worker yang perlu berjalan di produksi:

```sh
php artisan queue:work                 # pengiriman event ke konsumen
php artisan sewaka:outbox:dispatch --loop
php artisan schedule:work              # mis. mengakhiri akses sementara yang habis masa berlakunya
```

## Tes

```sh
vendor/bin/phpunit      # SQLite in-memory
DB_CONNECTION=mysql DB_DATABASE=sewaka_test DB_USERNAME=root DB_PASSWORD=secret vendor/bin/phpunit
```

Panduan membuat addon: [`addons/core/docs/membuat-addon.md`](addons/core/docs/membuat-addon.md).
Aturan kode untuk kontributor dan agen: [`AGENTS.md`](AGENTS.md).
