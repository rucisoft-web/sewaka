<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Addons\Models\Module;

class AddonListCommand extends Command
{
    protected $signature = 'sewaka:addon:list {--state= : filter state}';

    protected $description = 'Tampilkan daftar addon dan state-nya';

    public function handle(): int
    {
        $rows = Module::query()->when($this->option('state'), fn ($q, $s) => $q->where('state', $s))->orderBy('code')->get()
            ->map(fn (Module $m) => [$m->code, $m->number, $m->name, $m->available_version, $m->installed_version, $m->state, $m->state_reason])->all();
        $this->table(['Kode', 'No', 'Nama', 'Versi tersedia', 'Versi terpasang', 'State', 'Keterangan'], $rows);

        return self::SUCCESS;
    }
}
