<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\AccessCenter;

class AccessExpireCommand extends Command
{
    protected $signature = 'sewaka:access:expire';

    protected $description = 'Akhiri penugasan yang masa berlakunya habis (dijadwalkan tiap menit)';

    public function handle(AccessCenter $access): int
    {
        $this->info($access->expireDue().' penugasan berakhir.');

        return self::SUCCESS;
    }
}
