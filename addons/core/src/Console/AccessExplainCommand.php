<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;
use Sewaka\Core\Contracts\Access\Scope;

class AccessExplainCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:access:explain {user : id atau email} {permission} {--hotel=} {--department=} {--property=} {--at= : simulasi pada waktu tertentu}';

    protected $description = 'Simulasi: apakah user boleh melakukan izin ini, dan mengapa';

    public function handle(RbacAuthorizer $authorizer): int
    {
        $hotel = $this->hotelId($this->option('hotel'));
        $decision = $authorizer->explain(
            $this->userId($this->argument('user')),
            $this->argument('permission'),
            new Scope($hotel, $this->propertyId($this->option('property'), $hotel), $this->departmentId($this->option('department'), $hotel)),
            $this->option('at') ? new \DateTimeImmutable($this->option('at')) : null,
        );

        $decision->allowed ? $this->info('YA') : $this->error('TIDAK');
        foreach ($decision->reasons as $reason) {
            $this->line('- '.$reason);
        }

        return $decision->allowed ? self::SUCCESS : self::FAILURE;
    }
}
