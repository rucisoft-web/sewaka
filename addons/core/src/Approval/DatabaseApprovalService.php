<?php

namespace Sewaka\Core\Approval;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Approval\ApprovalHandler;
use Sewaka\Core\Contracts\Approval\ApprovalIntent;
use Sewaka\Core\Contracts\Approval\ApprovalOutcome;
use Sewaka\Core\Contracts\Approval\ApprovalService;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\CanonicalJson;
use Sewaka\Core\Support\CoreEvent;
use Sewaka\Core\Support\Correlation;
use Sewaka\Core\Support\Http\ProblemException;
use Throwable;

/**
 * Implementasi maker-checker (§6). Aturan yang ditegakkan:
 * checker ≠ maker, checker ≠ penerima manfaat, checker memegang
 * checker_permission di cakupan permintaan, satu orang satu suara,
 * payload tidak berubah sejak diajukan, keputusan tidak bisa diubah.
 */
class DatabaseApprovalService implements ApprovalService
{
    public function __construct(
        private ApprovalHandlers $handlers,
        private RbacAuthorizer $authorizer,
        private AuditLogger $audit,
        private OutboxPublisher $outbox,
        private HotelContext $hotels,
        private Correlation $correlation,
    ) {}

    public function request(ApprovalIntent $intent): ApprovalOutcome
    {
        $this->handler($intent->actionCode); // gagal cepat bila tidak ada handler
        if (DB::table('users')->where('id', $intent->makerUserId)->value('status') !== 'active') {
            throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', 'Pengaju harus pengguna aktif.');
        }

        $policy = $this->policyFor($intent->hotelId, $intent->actionCode, $intent->amount);
        $now = now('UTC');
        $row = [
            'id' => (string) Str::ulid(),
            'hotel_id' => $intent->hotelId,
            'policy_id' => $policy?->id,
            'action_code' => $intent->actionCode,
            'module_code' => explode('.', $intent->actionCode, 2)[0],
            'checker_permission' => $policy?->checker_permission,
            'subject_type' => $intent->subjectType,
            'subject_id' => $intent->subjectId,
            'department_id' => $intent->departmentId,
            'maker_user_id' => $intent->makerUserId,
            'beneficiary_user_id' => $intent->beneficiaryUserId,
            'amount' => $intent->amount,
            'currency' => $intent->currency,
            'payload' => CanonicalJson::encode($intent->payload),
            'payload_hash' => CanonicalJson::hash($intent->payload),
            'reason' => $intent->reason,
            'status' => 'pending',
            'approvals_count' => 0,
            'required_approvals' => (int) ($policy->required_approvals ?? 1),
            'expires_at' => $policy ? $now->copy()->addMinutes((int) $policy->expires_after_minutes)->format('Y-m-d H:i:s.u') : null,
            'correlation_id' => $this->correlation->id(),
            'version' => 1,
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ];

        if ($policy === null) {
            // Tidak perlu persetujuan: dieksekusi langsung, tetap tercatat.
            $request = array_merge($row, ['payload' => $intent->payload, 'status' => 'executed']);
            DB::transaction(function () use ($request, $intent) {
                $this->run($intent->hotelId, fn () => $this->handler($intent->actionCode)->execute($request));
                $this->audit->record('core.approval.not_required', ['action' => $intent->actionCode], $this->ctx($request, stored: false));
            });

            return new ApprovalOutcome('executed');
        }

        DB::transaction(function () use ($row) {
            DB::table('approval_requests')->insert($row);
            $this->audit->record('core.approval.requested', ['action' => $row['action_code'], 'amount' => $row['amount']], $this->ctx($row));
            $this->outbox->publish(new CoreEvent('ApprovalRequested', 'core.approval_request', $row['id'], [
                'approval_request_id' => $row['id'], 'action_code' => $row['action_code'],
                'subject' => ['type' => $row['subject_type'], 'id' => $row['subject_id']],
                'amount' => $row['amount'], 'checker_permission' => $row['checker_permission'],
            ], $row['hotel_id']));
        });

        return new ApprovalOutcome('pending', $row['id']);
    }

    public function approve(Authenticatable $checker, string $approvalRequestId, string $payloadHash, ?string $comment = null): ApprovalOutcome
    {
        $checkerId = (string) $checker->getAuthIdentifier();

        return DB::transaction(function () use ($checkerId, $approvalRequestId, $payloadHash, $comment) {
            $request = $this->lockPending($approvalRequestId);
            $this->assertChecker($request, $checkerId);
            if (! hash_equals($request['payload_hash'], $payloadHash)) {
                throw new ProblemException(409, 'approval_payload_changed', 'Isi permintaan berubah', 'Data yang Anda setujui berbeda dengan permintaan saat ini. Muat ulang lalu periksa kembali.');
            }

            $this->decide($request, $checkerId, 'approve', $comment);
            $count = $request['approvals_count'] + 1;
            DB::table('approval_requests')->where('id', $request['id'])->update(['approvals_count' => $count, 'updated_at' => $this->now()]);

            if ($count < $request['required_approvals']) {
                return new ApprovalOutcome('pending', $request['id'], 'Menunggu persetujuan berikutnya.');
            }

            DB::table('approval_requests')->where('id', $request['id'])->update(['status' => 'approved', 'decided_at' => $this->now()]);

            try {
                DB::transaction(fn () => $this->run($request['hotel_id'], fn () => $this->handler($request['action_code'])->execute(array_merge($request, ['status' => 'approved']))));
            } catch (Throwable $e) {
                DB::table('approval_requests')->where('id', $request['id'])->update(['status' => 'failed', 'failure_message' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => $this->now()]);
                $this->audit->record('core.approval.failed', ['error' => mb_substr($e->getMessage(), 0, 500)], $this->ctx($request));

                return new ApprovalOutcome('failed', $request['id'], $e->getMessage());
            }

            DB::table('approval_requests')->where('id', $request['id'])->update(['status' => 'executed', 'executed_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->audit->record('core.approval.executed', null, $this->ctx($request));

            return new ApprovalOutcome('executed', $request['id']);
        });
    }

    public function reject(Authenticatable $checker, string $approvalRequestId, string $comment): ApprovalOutcome
    {
        if (trim($comment) === '') {
            throw new ProblemException(422, 'validation_failed', 'Data tidak valid', 'Alasan penolakan wajib diisi.', ['errors' => ['comment' => ['Alasan penolakan wajib diisi.']]]);
        }
        $checkerId = (string) $checker->getAuthIdentifier();

        return DB::transaction(function () use ($checkerId, $approvalRequestId, $comment) {
            $request = $this->lockPending($approvalRequestId);
            $this->assertChecker($request, $checkerId);
            $this->decide($request, $checkerId, 'reject', $comment);
            $this->close($request, 'rejected');

            return new ApprovalOutcome('rejected', $request['id']);
        });
    }

    public function cancel(Authenticatable $maker, string $approvalRequestId, ?string $reason = null): ApprovalOutcome
    {
        $makerId = (string) $maker->getAuthIdentifier();

        return DB::transaction(function () use ($makerId, $approvalRequestId, $reason) {
            $request = $this->lockPending($approvalRequestId);
            if ($request['maker_user_id'] !== $makerId) {
                throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', 'Hanya pengaju yang dapat membatalkan permintaan.');
            }
            $this->close($request, 'cancelled', $reason);

            return new ApprovalOutcome('cancelled', $request['id']);
        });
    }

    /** Tandai permintaan yang lewat batas waktu sebagai expired (dijadwalkan tiap menit). */
    public function expireDue(): int
    {
        $ids = DB::table('approval_requests')->where('status', 'pending')->whereNotNull('expires_at')
            ->where('expires_at', '<=', $this->now())->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $request = $this->load($id, lock: true);
                if ($request['status'] === 'pending') {
                    $this->close($request, 'expired');
                }
            });
        }

        return $ids->count();
    }

    /**
     * Batalkan semua permintaan menunggu yang diajukan oleh, atau menguntungkan, pengguna ini
     * (dipanggil saat akun dicabut, §9.4). Mengembalikan jumlah yang dibatalkan.
     */
    public function cancelPendingForUser(string $userId, string $reason): int
    {
        $ids = DB::table('approval_requests')->where('status', 'pending')
            ->where(fn ($q) => $q->where('maker_user_id', $userId)->orWhere('beneficiary_user_id', $userId))->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $reason) {
                $request = $this->load($id, lock: true);
                if ($request['status'] === 'pending') {
                    $this->close($request, 'cancelled', $reason);
                }
            });
        }

        return $ids->count();
    }

    /** Antrean persetujuan yang boleh diputuskan seorang checker. @return list<array<string, mixed>> */
    public function pendingFor(string $checkerUserId, string $hotelId): array
    {
        $rows = DB::table('approval_requests')->where(['hotel_id' => $hotelId, 'status' => 'pending'])
            ->where('maker_user_id', '!=', $checkerUserId)
            ->where(fn ($q) => $q->whereNull('beneficiary_user_id')->orWhere('beneficiary_user_id', '!=', $checkerUserId))
            ->whereNotExists(fn ($q) => $q->from('approval_decisions')->whereColumn('approval_request_id', 'approval_requests.id')->where('checker_user_id', $checkerUserId))
            ->orderBy('created_at')->get();

        return $rows->filter(fn ($r) => $this->authorizer->explain($checkerUserId, (string) $r->checker_permission, new Scope($hotelId, null, $r->department_id))->allowed)
            ->map(fn ($r) => $this->hydrate((array) $r))->values()->all();
    }

    /** @return array<string, mixed> */
    public function find(string $approvalRequestId): array
    {
        return $this->load($approvalRequestId);
    }

    // ================================================================ internal

    private function policyFor(string $hotelId, string $actionCode, ?string $amount): ?object
    {
        $policies = DB::table('approval_policies')->where(['action_code' => $actionCode, 'status' => 'active'])
            ->where(fn ($q) => $q->whereNull('hotel_id')->orWhere('hotel_id', $hotelId))->get();

        // Kebijakan hotel menggantikan kebijakan grup untuk aksi yang sama.
        if ($policies->whereNotNull('hotel_id')->isNotEmpty()) {
            $policies = $policies->whereNotNull('hotel_id');
        }

        return $policies
            ->filter(fn ($p) => $p->threshold_amount === null || ($amount !== null && self::compareDecimal($amount, (string) $p->threshold_amount) >= 0))
            ->sortByDesc(fn ($p) => (float) ($p->threshold_amount ?? 0))
            ->first();
    }

    /** Bandingkan dua desimal non-negatif berbentuk string tanpa kehilangan presisi (tanpa bcmath). */
    public static function compareDecimal(string $a, string $b): int
    {
        $norm = static function (string $v): array {
            [$int, $frac] = array_pad(explode('.', trim($v), 2), 2, '');

            return [ltrim($int, '0') ?: '0', str_pad(substr($frac, 0, 6), 6, '0')];
        };
        [$ai, $af] = $norm($a);
        [$bi, $bf] = $norm($b);

        return [strlen($ai), $ai, $af] <=> [strlen($bi), $bi, $bf];
    }

    private function handler(string $actionCode): ApprovalHandler
    {
        $class = $this->handlers->handlerFor($actionCode)
            ?? throw new ProblemException(500, 'approval_handler_missing', 'Handler persetujuan tidak ada', "Tidak ada handler untuk aksi '{$actionCode}'. Pastikan addon pemiliknya terpasang.");

        return app($class);
    }

    /** @return array<string, mixed> */
    private function lockPending(string $id): array
    {
        $request = $this->load($id, lock: true);
        if ($request['status'] === 'pending' && $request['expires_at'] !== null && $request['expires_at'] <= $this->now()) {
            $this->close($request, 'expired');
            throw new ProblemException(409, 'approval_expired', 'Permintaan kedaluwarsa', 'Batas waktu persetujuan sudah lewat.');
        }
        if ($request['status'] !== 'pending') {
            throw new ProblemException(409, 'approval_closed', 'Permintaan sudah diputuskan', "Status permintaan: {$request['status']}.");
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function load(string $id, bool $lock = false): array
    {
        $query = DB::table('approval_requests')->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first()
            ?? throw new ProblemException(404, 'not_found', 'Tidak ditemukan', 'Permintaan persetujuan tidak ditemukan.');

        return $this->hydrate((array) $row);
    }

    private function hydrate(array $row): array
    {
        $row['payload'] = json_decode((string) $row['payload'], true);
        $row['approvals_count'] = (int) $row['approvals_count'];
        $row['required_approvals'] = (int) $row['required_approvals'];

        return $row;
    }

    private function assertChecker(array $request, string $checkerId): void
    {
        if ($request['maker_user_id'] === $checkerId) {
            throw new ProblemException(403, 'checker_is_maker', 'Tidak boleh menyetujui sendiri', 'Pengaju tidak dapat memutuskan permintaannya sendiri.');
        }
        if ($request['beneficiary_user_id'] !== null && $request['beneficiary_user_id'] === $checkerId) {
            throw new ProblemException(403, 'checker_is_beneficiary', 'Tidak boleh menyetujui untuk diri sendiri', 'Penerima manfaat tidak dapat memutuskan permintaan ini.');
        }
        if (DB::table('approval_decisions')->where(['approval_request_id' => $request['id'], 'checker_user_id' => $checkerId])->exists()) {
            throw new ProblemException(409, 'already_decided', 'Sudah memberi keputusan', 'Anda sudah memberi keputusan untuk permintaan ini.');
        }
        $decision = $this->authorizer->explain($checkerId, (string) $request['checker_permission'], new Scope($request['hotel_id'], null, $request['department_id']));
        if (! $decision->allowed) {
            throw new ProblemException(403, 'forbidden', 'Tidak diizinkan', 'Anda tidak berwenang memutuskan permintaan ini. '.implode(' ', $decision->reasons));
        }
    }

    private function decide(array $request, string $checkerId, string $decision, ?string $comment): void
    {
        DB::table('approval_decisions')->insert([
            'id' => (string) Str::ulid(), 'approval_request_id' => $request['id'], 'checker_user_id' => $checkerId,
            'decision' => $decision, 'comment' => $comment, 'payload_hash_seen' => $request['payload_hash'], 'decided_at' => $this->now(),
        ]);
        $this->audit->record($decision === 'approve' ? 'core.approval.approved' : 'core.approval.rejected', ['comment' => $comment], $this->ctx($request));
        $this->outbox->publish(new CoreEvent('ApprovalDecided', 'core.approval_request', $request['id'], [
            'approval_request_id' => $request['id'], 'action_code' => $request['action_code'], 'decision' => $decision,
            'checker_user_id' => $checkerId, 'via_delegation_id' => null,
        ], $request['hotel_id']));
    }

    private function close(array $request, string $status, ?string $reason = null): void
    {
        DB::table('approval_requests')->where('id', $request['id'])->update(['status' => $status, 'decided_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->run($request['hotel_id'], fn () => $this->handler($request['action_code'])->closed(array_merge($request, ['status' => $status]), $status));
        if ($status !== 'rejected') {
            $this->audit->record('core.approval.'.$status, $reason ? ['reason' => $reason] : null, $this->ctx($request));
        }
    }

    private function run(string $hotelId, callable $callback): mixed
    {
        return $this->hotels->run($hotelId, $callback);
    }

    private function ctx(array $request, bool $stored = true): array
    {
        return [
            'hotel_id' => $request['hotel_id'], 'subject_type' => $request['subject_type'], 'subject_id' => $request['subject_id'],
            'approval_request_id' => $stored ? $request['id'] : null, 'module' => 'core',
        ];
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
