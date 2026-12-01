<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;

class AccessAssignCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:access:assign {user} {role : kode jabatan, level modul (mis. pos.level_staff), atau peran}
        {--hotel=} {--department=} {--property=} {--from=} {--until=} {--cap : jadikan batas atas level modul} {--reason=}';

    protected $description = 'Tugaskan jabatan/level modul/peran ke user dengan cakupan';

    public function handle(AccessCenter $access): int
    {
        $hotel = $this->hotelId($this->option('hotel'));
        $id = $access->assign($this->userId($this->argument('user')), $this->argument('role'), $hotel, [
            'department_id' => $this->departmentId($this->option('department'), $hotel),
            'property_id' => $this->propertyId($this->option('property'), $hotel),
            'valid_from' => $this->option('from') ?: null,
            'valid_until' => $this->option('until') ?: null,
            'effect' => $this->option('cap') ? 'cap' : 'grant',
            'reason' => $this->option('reason'),
            'by' => 'cli',
        ]);
        $this->info("Penugasan dibuat: {$id}");

        return self::SUCCESS;
    }
}
