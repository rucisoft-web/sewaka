<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;

/** Wizard "Atur akses awal" (§5.7.4) versi baris perintah. */
class AccessInitialCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:access:initial {module} {--hotel= : kosong = template jabatan sistem}
        {--set=* : JABATAN=level, mis. GM=pos.level_manager atau CASHIER=none}
        {--suggested : pakai level usulan addon untuk jabatan yang tidak di-set}
        {--restore : pulihkan pengaturan akses sebelum modul di-uninstall}
        {--apply : terapkan (tanpa ini hanya pratinjau)}';

    protected $description = 'Atur level akses awal sebuah modul untuk setiap peran jabatan';

    public function handle(AccessCenter $access): int
    {
        $module = $this->argument('module');
        $hotel = $this->option('hotel') ? $this->hotelId($this->option('hotel')) : null;

        if ($this->option('restore')) {
            $n = $access->restoreModuleAccess($module);
            $this->info("{$n} pengaturan akses {$module} dipulihkan.");

            return self::SUCCESS;
        }

        $proposal = $access->proposeInitialAccess($module, $hotel);
        $set = [];
        foreach ($this->option('set') as $pair) {
            [$job, $level] = array_pad(explode('=', $pair, 2), 2, '');
            $set[$job] = in_array($level, ['', 'none', '-'], true) ? null : $level;
        }

        $mapping = [];
        $rows = [];
        foreach ($proposal['rows'] as $row) {
            $chosen = array_key_exists($row['code'], $set) ? $set[$row['code']] : ($this->option('suggested') ? $row['suggested'] : $row['current']);
            if ($chosen !== $row['current']) {
                $mapping[$row['code']] = $chosen;
            }
            $rows[] = [$row['code'], $row['name'], $row['suggested'] ?? '-', $row['current'] ?? '-', $chosen ?? 'Tidak ada'];
        }
        $this->table(['Jabatan', 'Nama', 'Usulan addon', 'Saat ini', 'Dipilih'], $rows);
        if ($proposal['dormant'] > 0) {
            $this->warn("Ada {$proposal['dormant']} pengaturan akses lama yang tidur. Pakai --restore untuk memulihkan.");
        }

        if (! $this->option('apply')) {
            $this->line('Pratinjau saja. Tambahkan --apply untuk menerapkan.');

            return self::SUCCESS;
        }

        $result = $access->applyInitialAccess($module, $hotel, $mapping, 'cli');
        $this->info("{$result['changed']} jabatan diubah; {$result['affected_users']} pengguna terdampak.");
        if ($result['high_risk_levels'] !== []) {
            $this->warn('Level berisiko tinggi: '.implode(', ', $result['high_risk_levels']));
        }

        return self::SUCCESS;
    }
}
