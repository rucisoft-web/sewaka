<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Outbox\DeliverOutboxMessage;

class OutboxReplayCommand extends Command
{
    protected $signature = 'sewaka:outbox:replay {message_id} {--consumer=}';

    protected $description = 'Kirim ulang pesan outbox yang dead-letter';

    public function handle(AuditLogger $audit): int
    {
        $q = DB::table('outbox_deliveries')->where('message_id', $this->argument('message_id'))->where('status', 'dead');
        if ($this->option('consumer')) {
            $q->where('consumer', $this->option('consumer'));
        }

        foreach ($q->get() as $d) {
            DB::table('outbox_deliveries')->where('id', $d->id)->update(['status' => 'pending', 'attempts' => 0]);
            $audit->record('core.outbox.replayed', null, ['hotel_id' => null, 'subject_type' => 'core.outbox_delivery', 'subject_id' => (string) $d->id]);
            DeliverOutboxMessage::dispatch((int) $d->id);
            $this->line("Dikirim ulang ke {$d->consumer}.");
        }

        return self::SUCCESS;
    }
}
