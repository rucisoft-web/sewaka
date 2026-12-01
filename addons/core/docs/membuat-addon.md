# Membuat addon SEWAKA

Addon adalah satu folder di `addons/<kode>/`. Core menemukannya lewat `sewaka:addon:scan`
(tombol **Perbarui daftar app** di menu Apps) dan memasangnya lewat `sewaka:addon:install <kode>`.
Addon yang belum terpasang tidak dimuat sama sekali: tidak ada rute, provider, maupun kelasnya.

## 1. Struktur folder

```
addons/pms/
├── addon.json
├── static/icon.svg
├── src/                      # namespace dari addon.json, mis. Sewaka\Pms\
│   ├── PmsServiceProvider.php
│   └── Hooks/PostInstall.php
├── database/migrations/      # semua tabel berprefiks pms_
├── data/                     # data wajib (izin, menu, parameter) dengan external ID
├── demo/                     # data contoh, hanya dengan --with-demo
└── tests/
```

## 2. `addon.json`

```json
{
  "code": "pms",
  "name": "Front Office (PMS)",
  "version": "1.0.0",
  "sewaka": "^1.0",
  "number": "M02",
  "summary": "Reservasi, check-in/out, folio",
  "category": "Hotel",
  "application": true,
  "namespace": "Sewaka\\Pms\\",
  "provider": "Sewaka\\Pms\\PmsServiceProvider",
  "depends": ["core"],
  "auto_install": false,
  "user_uninstallable": true,
  "table_prefix": "pms_",
  "data": ["data/permissions.php"],
  "demo": ["demo/rooms.php"],
  "hooks": {
    "pre_install": null,
    "post_install": "Sewaka\\Pms\\Hooks\\PostInstall",
    "upgrade": "Sewaka\\Pms\\Hooks\\Upgrade",
    "pre_uninstall": null,
    "post_uninstall": null,
    "retention_check": "Sewaka\\Pms\\Hooks\\Retention"
  },
  "external_dependencies": { "php_ext": ["intl"] }
}
```

| Field | Arti |
|---|---|
| `code` | huruf kecil/angka/garis bawah, 2–40 karakter, **sama dengan nama folder** |
| `version` | semver. Naikkan versi agar scan menandai `to_upgrade` |
| `sewaka` | versi Core yang didukung (`^1.0` = 1.x, minimal 1.0) |
| `depends` | addon yang harus terpasang lebih dulu; dipasang otomatis |
| `auto_install` | `true` untuk addon jembatan (mis. `pms_pos`) yang ikut terpasang saat semua dependensinya terpasang |
| `table_prefix` | wajib, diakhiri `_`. Purge menghapus **semua tabel berprefiks ini** |
| `user_uninstallable` | `false` untuk addon yang tidak boleh dilepas dari menu Apps |

## 3. Service provider

```php
namespace Sewaka\Pms;

use Sewaka\Core\Addons\AddonServiceProvider;

class PmsServiceProvider extends AddonServiceProvider
{
    // [jenis event => [nama konsumen => handler]]
    public function eventSubscriptions(): array
    {
        return [
            'core.ModuleDisabledForHotel' => ['pms.on_module_disabled' => Listeners\OnModuleDisabled::class],
        ];
    }

    protected function bootAddon(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'pms');
    }
}
```

Migrasi addon **tidak** didaftarkan di provider: Manajer Addon menjalankannya saat install/upgrade.

## 4. Model per hotel

```php
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Sewaka\Core\Support\Concerns\HasOptimisticLock;
use Sewaka\Core\Tenancy\BelongsToHotel;

class Reservation extends Model
{
    use BelongsToHotel, HasOptimisticLock, HasUlids;

    protected $table = 'pms_reservations';
}
```

Tabel: `ulid('id')->primary()`, `ulid('hotel_id')`, `unsignedInteger('version')->default(1)`.
Rute yang membaca data hotel memakai middleware `sewaka.hotel` (header `X-Hotel-Id`).
Di job antrean: `use HotelAwareJob;` lalu `$this->withinHotel(fn () => ...)`.

## 5. Audit, event, nomor dokumen

```php
DB::transaction(function () use ($reservation) {
    $reservation->save();

    $audit->record('pms.reservation.created', ['status' => ['from' => null, 'to' => 'confirmed']], [
        'subject_type' => 'pms.reservation', 'subject_id' => $reservation->id,
    ]);
    $outbox->publish(new ReservationConfirmed($reservation)); // extends Contracts\Outbox\DomainEvent
});

$no = $numbers->next($hotelId, 'RSV'); // JKT-RSV-202612-00001
```

Event dikirim ke konsumen setelah transaksi commit, dengan retry otomatis. Handler harus aman bila event
datang dua kali; Core mencatatnya di `inbox_messages` agar handler yang sama tidak jalan ulang.

## 6. File data dengan external ID

```php
// data/permissions.php
return [
    'table' => 'permissions',
    'key' => 'code',          // kolom unik; null = pakai ULID id
    'noupdate' => false,      // true: tidak ditimpa saat upgrade
    'records' => [
        'perm_reservation_view' => ['code' => 'pms.reservation.view', 'name' => 'Lihat reservasi'],
    ],
];
```

External ID menjadi `pms.perm_reservation_view`. Saat upgrade record diperbarui, record yang hilang dari file
dihapus, dan saat uninstall semua record addon dibersihkan.

## 7. Level akses (Pusat Hak Akses)

Setiap addon yang punya izin wajib menyediakan `data/access_levels.php` (bisa diganti lewat
field `access_levels` di `addon.json`). Admin hotel tidak mencentang izin satu per satu, cukup memilih
**satu level per modul** untuk tiap peran jabatan.

```php
return [
    'module' => 'pms',
    // opsional: metadata izin (default: name = kode, risk low, delegable bila berakhiran .approve)
    'permissions' => [
        'pms.rate_override.approve' => ['name' => 'Setujui tarif khusus', 'risk' => 'high'],
    ],
    'levels' => [
        'pms.level_view'       => ['name' => 'Lihat',      'rank' => 10, 'permissions' => ['pms.reservation.view']],
        'pms.level_staff'      => ['name' => 'Staf',       'rank' => 20, 'permissions' => ['pms.reservation.create', 'pms.checkin.perform']],
        'pms.level_supervisor' => ['name' => 'Supervisor', 'rank' => 30, 'permissions' => ['pms.rate_override.approve']],
        'pms.level_manager'    => ['name' => 'Manajer',    'rank' => 40, 'permissions' => ['pms.settings.manage']],
    ],
    // usulan untuk wizard "Atur akses awal" (kode jabatan Core → level)
    'defaults_for_job_roles' => ['GM' => 'pms.level_manager', 'FO_MANAGER' => 'pms.level_manager', 'CASHIER' => 'pms.level_staff'],
];
```

Aturan yang diperiksa installer: kode izin `pms.<sumber>.<aksi>`, setiap izin masuk **tepat satu** level,
rank unik. Level atas otomatis mencakup izin level di bawahnya.

Di kode addon:

```php
$authorizer->can($user, 'pms.rate_override.approve', Scope::department($hotelId, $departmentId));
```

Setelah install, akses modul masih tertutup untuk semua orang sampai admin menerapkan wizard
(`sewaka:access:initial pms --suggested --apply`). Saat addon di-uninstall dengan simpan data,
pengaturan aksesnya ditidurkan dan bisa dipulihkan (`--restore`) setelah dipasang ulang.

## 8. Persetujuan dua pihak (maker-checker)

Untuk aksi sensitif (void, tarif khusus, penyesuaian folio), modul tidak mengeksekusi langsung tetapi
mengajukan lewat `ApprovalService`. Core memutuskan apakah perlu persetujuan berdasarkan `approval_policies`
(per aksi, ambang nilai, izin checker, jumlah checker).

```php
// di PmsServiceProvider
public function approvalHandlers(): array
{
    return ['pms.folio.adjust' => Approvals\FolioAdjustHandler::class]; // implements ApprovalHandler
}

// di service PMS
$outcome = $approvals->request(new ApprovalIntent(
    hotelId: $hotelId, actionCode: 'pms.folio.adjust', subjectType: 'pms.folio', subjectId: $folio->id,
    makerUserId: $user->id, payload: ['folio' => $folio->id, 'amount' => '-150000.00', 'line' => $lineId],
    departmentId: $foDepartmentId, amount: '150000.00', currency: 'IDR', reason: $reason,
));
// $outcome->isExecuted(): tidak perlu persetujuan, handler sudah dijalankan
// $outcome->isPending():  tunggu checker; tampilkan nomor $outcome->requestId
```

`FolioAdjustHandler::execute(array $request)` menjalankan perubahan dari `$request['payload']` (dalam transaksi
dan konteks hotel); `closed($request, $status)` membereskan bila ditolak, dibatalkan, atau kedaluwarsa.
Core menjamin checker ≠ pengaju, checker ≠ penerima manfaat, checker memegang izin checker di cakupan
department permintaan, satu orang satu suara, dan isi yang disetujui sama dengan yang diajukan.
Kebijakan bawaan addon bisa dikirim lewat `approval_policies` di `data/access_levels.php`:

```php
'approval_policies' => [
    ['action' => 'pms.folio.adjust', 'checker' => 'pms.folio.adjust.approve', 'threshold' => '500000', 'required' => 1, 'expires_minutes' => 1440],
],
```

## 9. Rute API, login, dan middleware

Core menyediakan login (`POST /api/v1/auth/login`, token Sanctum per perangkat, MFA TOTP),
`/me`, dan admin pengguna. Rute addon cukup memakai middleware berikut, berurutan:

```php
Route::middleware(['auth:sanctum', 'sewaka.active', 'sewaka.hotel'])->prefix('api/v1/pms')->group(function () {
    Route::get('reservations', [ReservationController::class, 'index'])
        ->middleware('sewaka.can:pms.reservation.view');            // izin bercakupan seluruh hotel
    Route::post('folios/{id}/adjust', [FolioController::class, 'adjust'])
        ->middleware(['sewaka.mfa', 'sewaka.idempotent:required']); // aksi sensitif: step-up MFA 15 menit
});
```

- `sewaka.active` menolak akun yang tidak aktif (token akun suspend/cabut juga sudah ditolak Sanctum).
- `sewaka.can:<izin>` memeriksa izin pada `Scope::hotel()`. Untuk izin bercakupan department,
  periksa di controller dengan `Authorizer::can($user, $izin, Scope::department($hotel, $dept))`.
- `sewaka.mfa` mewajibkan MFA diverifikasi dalam 15 menit terakhir (`403 mfa_step_up_required`);
  klien lalu memanggil `POST /api/v1/me/mfa/step-up`.
- MFA otomatis diwajibkan saat login untuk pengguna yang memegang izin berisiko `high`/`critical`.
- Saat akun disuspend/dicabut, Core menerbitkan `core.UserAccessRevoked` (`scope: all`);
  addon yang menyimpan sesi atau kunci sendiri wajib memutusnya di handler event itu.

## 10. Hook

Setiap hook adalah kelas invokable yang menerima `Sewaka\Core\Addons\AddonContext`
(`manifest`, `operationId`, `keepData`). Hook `upgrade` menerima juga `$fromVersion, $toVersion`.
`retention_check` mengembalikan `RetentionResult::ok()` atau `RetentionResult::blocked('alasan')`
dan dipanggil sebelum purge (mis. folio yang masih dalam masa retensi pajak).

## 11. Siklus hidup

```
uninstalled → (install) → installed → (versi naik + scan) → to_upgrade → (upgrade) → installed
installed → (uninstall, simpan data) → uninstalled  [tabel tetap; install ulang memakai data lama]
installed → (uninstall --purge) → pending_approval → (approve-purge oleh orang kedua) → uninstalled
            [isi tabel diarsipkan ke storage/app/addon-archives, lalu tabel di-drop]
```

Setiap langkah dicatat di `module_operations.steps`; operasi yang gagal bisa dilanjutkan dengan
`sewaka:addon:retry <id>` tanpa mengulang langkah yang sudah selesai.

Setelah terpasang, admin mengaktifkan addon per hotel: `sewaka:addon:enable pms --hotel=JKT`.
Gunakan `AddonManager::isEnabledForHotel()` untuk menyembunyikan menu/rute di hotel yang belum mengaktifkannya.

## 12. Tes

Lihat addon contoh di `addons/core/tests/Fixtures/addons/` (alpha, beta, bridge) dan
`addons/core/tests/Feature/AddonLifecycleTest.php`.
