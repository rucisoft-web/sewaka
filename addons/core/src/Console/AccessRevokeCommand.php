<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\AccessCenter;

class AccessRevokeCommand extends Command
{
    protected $signature = 'sewaka:access:revoke {assignment} {--reason=}';

    protected $description = 'Cabut satu penugasan peran';

    public function handle(AccessCenter $access): int
    {
        $access->revoke($this->argument('assignment'), 'cli', $this->option('reason'));
        $this->info('Penugasan dicabut.');

        return self::SUCCESS;
    }
}
