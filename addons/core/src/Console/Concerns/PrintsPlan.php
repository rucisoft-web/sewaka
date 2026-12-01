<?php

namespace Sewaka\Core\Console\Concerns;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\Models\ModuleOperation;

/** @mixin Command */
trait PrintsPlan
{
    protected function printPlan(ModuleOperation $op): void
    {
        $plan = $op->plan;
        $this->line("Rencana <info>{$op->type}</info> (operasi {$op->getKey()}):");

        $rows = array_map(fn ($i) => [
            $i['code'],
            $i['reason'] ?? (($i['from'] ?? '').' → '.($i['to'] ?? '')),
            isset($i['tables']) ? implode(', ', array_map(fn ($t) => $t['name'].' ('.$t['rows'].')', $i['tables'])) : implode(', ', $i['migrations'] ?? []),
        ], $plan['items'] ?? []);
        $this->table(['Addon', 'Alasan / versi', 'Tabel / migrasi'], $rows);

        foreach ($plan['blocked_by'] ?? [] as $b) {
            $this->error("Diblokir: [{$b['code']}] {$b['reason']}");
        }
    }

    protected function confirmPlan(ModuleOperation $op): bool
    {
        return $this->option('yes') || $this->confirm('Jalankan rencana ini?', true);
    }
}
