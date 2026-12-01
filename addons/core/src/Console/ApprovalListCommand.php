<?php

namespace Sewaka\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Approval\DatabaseApprovalService;
use Sewaka\Core\Console\Concerns\ResolvesAccessTargets;

class ApprovalListCommand extends Command
{
    use ResolvesAccessTargets;

    protected $signature = 'sewaka:approval:list {--hotel=} {--checker= : tampilkan hanya yang boleh diputuskan user ini} {--status=pending}';

    protected $description = 'Daftar permintaan persetujuan (maker-checker)';

    public function handle(DatabaseApprovalService $approvals): int
    {
        $hotel = $this->hotelId($this->option('hotel'));
        $rows = $this->option('checker')
            ? $approvals->pendingFor($this->userId($this->option('checker')), $hotel)
            : DB::table('approval_requests')->where(['hotel_id' => $hotel, 'status' => $this->option('status')])->orderBy('created_at')->get()->map(fn ($r) => (array) $r)->all();

        $this->table(['ID', 'Aksi', 'Subjek', 'Pengaju', 'Status', 'Disetujui', 'Kedaluwarsa'], array_map(fn ($r) => [
            $r['id'], $r['action_code'], $r['subject_type'].':'.$r['subject_id'], $r['maker_user_id'], $r['status'],
            $r['approvals_count'].'/'.$r['required_approvals'], $r['expires_at'] ?? '-',
        ], $rows));

        return self::SUCCESS;
    }
}
