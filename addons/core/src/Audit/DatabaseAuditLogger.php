<?php

namespace Sewaka\Core\Audit;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\CanonicalJson;
use Sewaka\Core\Support\Correlation;

/**
 * Menulis audit_logs dengan rantai hash per hotel:
 * row_hash = SHA256(prev_hash || JSON kanonik baris tanpa row_hash).
 * Kepala rantai dikunci (SELECT ... FOR UPDATE) agar penulisan paralel
 * di hotel yang sama tidak membuat cabang.
 */
class DatabaseAuditLogger implements AuditLogger
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        private ConnectionInterface $db,
        private HotelContext $hotels,
        private Correlation $correlation,
        private AuditRedactor $redactor,
        private AuthFactory $auth,
    ) {}

    public function record(string $action, ?array $changes = null, array $context = []): string
    {
        $hotelId = array_key_exists('hotel_id', $context) ? $context['hotel_id'] : $this->hotels->current();
        $user = $this->auth->guard()->user();
        $request = app()->runningInConsole() ? null : app(Request::class);

        $row = [
            'ulid' => (string) Str::ulid(),
            'hotel_id' => $hotelId,
            'module_code' => $context['module'] ?? explode('.', $action, 2)[0],
            'action' => $action,
            'actor_type' => $user ? 'user' : ($context['service_client_id'] ?? null ? 'service' : 'system'),
            'actor_user_id' => $user?->getAuthIdentifier(),
            'on_behalf_of_user_id' => $context['on_behalf_of_user_id'] ?? null,
            'service_client_id' => $context['service_client_id'] ?? null,
            'subject_type' => $context['subject_type'] ?? null,
            'subject_id' => isset($context['subject_id']) ? (string) $context['subject_id'] : null,
            'changes' => $changes === null ? null : CanonicalJson::encode($this->redactor->redact($changes)),
            'before_hash' => isset($context['before']) ? CanonicalJson::hash($context['before']) : null,
            'after_hash' => isset($context['after']) ? CanonicalJson::hash($context['after']) : null,
            'reason' => $context['reason'] ?? null,
            'approval_request_id' => $context['approval_request_id'] ?? null,
            'ip' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 490, '') : null,
            'correlation_id' => $this->correlation->id(),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ];

        return $this->db->transaction(function () use ($row): string {
            $chainKey = $row['hotel_id'] ?? 'platform';

            $head = $this->db->table('audit_chain_heads')->where('chain_key', $chainKey)->lockForUpdate()->first();
            $prevHash = $head->last_hash ?? self::GENESIS;

            $row['prev_hash'] = $prevHash;
            $row['row_hash'] = self::computeHash($prevHash, $row);

            $id = $this->db->table('audit_logs')->insertGetId($row);

            $now = now('UTC')->format('Y-m-d H:i:s.u');
            if ($head === null) {
                $this->db->table('audit_chain_heads')->insert(['chain_key' => $chainKey, 'last_id' => $id, 'last_hash' => $row['row_hash'], 'updated_at' => $now]);
            } else {
                $this->db->table('audit_chain_heads')->where('chain_key', $chainKey)->update(['last_id' => $id, 'last_hash' => $row['row_hash'], 'updated_at' => $now]);
            }

            return $row['ulid'];
        });
    }

    /** @param  array<string, mixed>  $row */
    public static function computeHash(string $prevHash, array $row): string
    {
        $fields = ['ulid', 'hotel_id', 'module_code', 'action', 'actor_type', 'actor_user_id', 'on_behalf_of_user_id',
            'service_client_id', 'subject_type', 'subject_id', 'changes', 'before_hash', 'after_hash', 'reason',
            'approval_request_id', 'ip', 'user_agent', 'correlation_id', 'occurred_at'];

        $data = [];
        foreach ($fields as $f) {
            $value = $row[$f] ?? null;
            if ($f === 'occurred_at' && $value !== null) {
                $value = substr(str_replace('T', ' ', (string) $value), 0, 26);
            }
            if ($f === 'changes' && $value !== null) {
                $value = CanonicalJson::encode(json_decode((string) $value, true));
            }
            $data[$f] = $value === null ? null : (string) $value;
        }

        return hash('sha256', $prevHash.CanonicalJson::encode($data));
    }
}
