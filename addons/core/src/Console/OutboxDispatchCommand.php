<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Sewaka\Core\Outbox\OutboxDispatcher;

class OutboxDispatchCommand extends Command
{
    protected $signature = 'sewaka:outbox:dispatch {--loop : terus berjalan (untuk supervisor)} {--sleep=5}';

    protected $description = 'Kirim pesan outbox ke konsumen';

    public function handle(OutboxDispatcher $dispatcher): int
    {
        do {
            $n = $dispatcher->dispatchBatch();
            if ($n > 0) {
                $this->line("{$n} pesan diproses.");
            }
            if ($this->option('loop') && $n === 0) {
                sleep((int) $this->option('sleep'));
            }
        } while ($this->option('loop'));

        return self::SUCCESS;
    }
}
