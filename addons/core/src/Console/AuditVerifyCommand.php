<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Audit\AuditChainVerifier;
use Sewaka\Core\Domain\Organization\Hotel;

class AuditVerifyCommand extends Command
{
    protected $signature = 'sewaka:audit:verify {hotel? : kode hotel; kosong = rantai platform}';

    protected $description = 'Verifikasi rantai hash audit_logs';

    public function handle(AuditChainVerifier $verifier): int
    {
        $code = $this->argument('hotel');
        $hotelId = $code ? Hotel::query()->where('code', $code)->firstOrFail()->getKey() : null;
        $result = $verifier->verify($hotelId);

        if ($result['ok']) {
            $this->info("Rantai audit utuh ({$result['checked']} baris).");

            return self::SUCCESS;
        }

        $this->error("Rantai audit RUSAK mulai baris id {$result['broken_id']}.");

        return self::FAILURE;
    }
}
