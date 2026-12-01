<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\AccessCenter;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;

class AccessMatrixCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:access:matrix {user} {--hotel=} {--compare= : user kedua untuk dibandingkan}';

    protected $description = 'Tampilkan level akses efektif per modul (atau bandingkan dua user)';

    public function handle(AccessCenter $access): int
    {
        $hotel = $this->hotelId($this->option('hotel'));
        $user = $this->userId($this->argument('user'));

        if ($this->option('compare')) {
            $rows = [];
            foreach ($access->compare($user, $this->userId($this->option('compare')), $hotel) as $module => $r) {
                $rows[] = [$module, $r['a'] ?? '-', $r['b'] ?? '-', $r['same'] ? '' : 'beda'];
            }
            $this->table(['Modul', $this->argument('user'), $this->option('compare'), ''], $rows);

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($access->matrix($user, $hotel) as $module => $r) {
            $rows[] = [$module, $r['level'] ?? 'Tidak ada', implode('; ', $r['sources']), $r['capped'] ? 'dibatasi' : ''];
        }
        $this->table(['Modul', 'Level', 'Sumber', ''], $rows);

        return self::SUCCESS;
    }
}
