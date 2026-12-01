<?php

namespace Sewaka\Core\Addons;

use Sewaka\Core\Addons\Exceptions\AddonException;

/**
 * Logika dependensi murni (tanpa database), gaya Odoo:
 * - install memasang dependensi yang belum terpasang lebih dulu (urutan topologis),
 * - addon auto_install ikut terpasang begitu semua dependensinya terpasang,
 * - uninstall ikut melepas semua addon yang bergantung (transitif).
 */
class DependencyResolver
{
    /** @param  array<string, Manifest>  $manifests */
    public function __construct(private array $manifests) {}

    /**
     * @param  list<string>  $targets
     * @param  list<string>  $installed
     * @return list<string> urutan pemasangan (termasuk dependensi dan auto_install)
     */
    public function installPlan(array $targets, array $installed): array
    {
        $installedSet = array_fill_keys($installed, true);
        $order = [];

        foreach ($targets as $code) {
            $this->visit($code, $installedSet, $order, []);
        }

        // auto_install: ulangi sampai tidak ada kandidat baru
        do {
            $added = false;
            $after = $installedSet + array_fill_keys($order, true);
            foreach ($this->autoInstallCandidates(array_keys($after)) as $code) {
                $this->visit($code, $installedSet, $order, []);
                $added = true;
            }
        } while ($added);

        return $order;
    }

    /**
     * @param  list<string>  $installed
     * @return list<string>
     */
    public function autoInstallCandidates(array $installed): array
    {
        $set = array_fill_keys($installed, true);
        $out = [];

        foreach ($this->manifests as $code => $m) {
            if ($m->autoInstall && ! isset($set[$code]) && $m->depends !== []
                && array_diff($m->depends, $installed) === []) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * Addon terpasang yang harus ikut dilepas, dalam urutan pelepasan
     * (yang bergantung lebih dulu, baru yang dibutuhkan).
     *
     * @param  list<string>  $targets
     * @param  list<string>  $installed
     * @return list<string>
     */
    public function uninstallPlan(array $targets, array $installed): array
    {
        $remove = array_fill_keys($targets, true);

        do {
            $added = false;
            foreach ($installed as $code) {
                if (isset($remove[$code])) {
                    continue;
                }
                foreach (($this->manifests[$code] ?? null)?->depends ?? [] as $dep) {
                    if (isset($remove[$dep])) {
                        $remove[$code] = true;
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);

        // urutan: balik dari urutan topologis
        $topo = [];
        $none = [];
        foreach (array_keys($remove) as $code) {
            $this->visit($code, $none, $topo, [], allowInstalled: true);
        }

        return array_values(array_reverse(array_values(array_filter($topo, fn ($c) => isset($remove[$c])))));
    }

    /** @return list<string> dependensi yang tidak ada di addons path */
    public function missingDependencies(string $code): array
    {
        return array_values(array_filter($this->manifests[$code]->depends ?? [], fn ($d) => ! isset($this->manifests[$d])));
    }

    public function hasCycle(string $code): bool
    {
        try {
            $none = [];
            $order = [];
            $this->visit($code, $none, $order, [], allowInstalled: true);

            return false;
        } catch (AddonException $e) {
            return str_contains($e->getMessage(), 'siklus');
        }
    }

    /**
     * @param  array<string, true>  $installed
     * @param  list<string>  $order
     * @param  array<string, true>  $stack
     */
    private function visit(string $code, array $installed, array &$order, array $stack, bool $allowInstalled = false): void
    {
        if (in_array($code, $order, true) || (! $allowInstalled && isset($installed[$code]))) {
            return;
        }
        if (isset($stack[$code])) {
            throw new AddonException('Dependensi siklus terdeteksi: '.implode(' → ', array_keys($stack))." → {$code}");
        }
        if (! isset($this->manifests[$code])) {
            throw new AddonException("Addon '{$code}' tidak ditemukan di addons path.");
        }

        $stack[$code] = true;
        foreach ($this->manifests[$code]->depends as $dep) {
            $this->visit($dep, $installed, $order, $stack, $allowInstalled);
        }
        $order[] = $code;
    }
}
