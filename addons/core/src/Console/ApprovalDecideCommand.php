<?php

namespace Sewaka\Core\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Sewaka\Core\Approval\DatabaseApprovalService;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;

class ApprovalDecideCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:approval:decide {id} {decision : approve|reject} {--as= : id/email checker} {--comment=}';

    protected $description = 'Setujui atau tolak permintaan persetujuan atas nama checker';

    public function handle(DatabaseApprovalService $approvals): int
    {
        $request = $approvals->find($this->argument('id'));
        $this->line('Aksi   : '.$request['action_code']);
        $this->line('Isi    : '.json_encode($request['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $checker = User::query()->findOrFail($this->userId((string) $this->option('as')));

        $outcome = $this->argument('decision') === 'approve'
            ? $approvals->approve($checker, $request['id'], $request['payload_hash'], $this->option('comment'))
            : $approvals->reject($checker, $request['id'], (string) $this->option('comment'));

        $this->info("Status: {$outcome->status}".($outcome->message ? " ({$outcome->message})" : ''));

        return $outcome->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
