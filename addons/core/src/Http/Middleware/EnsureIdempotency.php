<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Support\CanonicalJson;
use Sewaka\Core\Support\Http\ProblemException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header X-Idempotency-Key untuk perintah POST (§8.3).
 * Pemakaian di route: ->middleware('sewaka.idempotent') atau 'sewaka.idempotent:required'.
 */
class EnsureIdempotency
{
    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $key = $request->headers->get('X-Idempotency-Key');

        if ($key === null || $key === '') {
            if ($mode === 'required') {
                throw new ProblemException(400, 'idempotency_key_required', 'X-Idempotency-Key wajib', 'Perintah ini wajib menyertakan header X-Idempotency-Key.');
            }

            return $next($request);
        }

        if (preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key) !== 1) {
            throw new ProblemException(400, 'idempotency_key_invalid', 'X-Idempotency-Key tidak valid', 'Gunakan 8–128 karakter huruf, angka, garis bawah, atau tanda hubung.');
        }

        $principal = $this->principal($request);
        $hash = CanonicalJson::hash([$request->method(), '/'.ltrim($request->path(), '/'), $request->all()]);
        $now = now('UTC');

        DB::table('idempotency_keys')
            ->where('principal_type', $principal[0])->where('principal_id', $principal[1])->where('idem_key', $key)
            ->where('expires_at', '<', $now->format('Y-m-d H:i:s.u'))->delete();

        try {
            $id = DB::table('idempotency_keys')->insertGetId([
                'principal_type' => $principal[0],
                'principal_id' => $principal[1],
                'idem_key' => $key,
                'hotel_id' => $request->headers->get('X-Hotel-Id'),
                'method' => $request->method(),
                'path' => mb_substr($request->path(), 0, 500),
                'request_hash' => $hash,
                'status' => 'processing',
                'locked_until' => $now->copy()->addSeconds((int) config('sewaka.idempotency.lock_seconds', 60))->format('Y-m-d H:i:s.u'),
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'expires_at' => $now->copy()->addHours((int) config('sewaka.idempotency.ttl_hours', 24))->format('Y-m-d H:i:s.u'),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->replay($principal, $key, $hash);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            DB::table('idempotency_keys')->where('id', $id)->delete();
            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            DB::table('idempotency_keys')->where('id', $id)->delete();

            return $response;
        }

        DB::table('idempotency_keys')->where('id', $id)->update([
            'status' => 'completed',
            'response_status' => $response->getStatusCode(),
            'response_body' => $response->getContent() !== false && json_validate((string) $response->getContent()) ? $response->getContent() : null,
            'locked_until' => null,
        ]);

        return $response;
    }

    /** @param  array{0: string, 1: string}  $principal */
    private function replay(array $principal, string $key, string $hash): Response
    {
        $row = DB::table('idempotency_keys')
            ->where('principal_type', $principal[0])->where('principal_id', $principal[1])->where('idem_key', $key)->first();

        if ($row === null) {
            throw new ProblemException(409, 'idempotency_in_progress', 'Permintaan sedang diproses', 'Coba lagi sebentar lagi.', [], ['Retry-After' => '2']);
        }

        if (! hash_equals($row->request_hash, $hash)) {
            throw new ProblemException(422, 'idempotency_key_reused', 'Kunci idempotensi dipakai ulang', 'X-Idempotency-Key ini sudah dipakai untuk permintaan yang berbeda.');
        }

        if ($row->status !== 'completed') {
            throw new ProblemException(409, 'idempotency_in_progress', 'Permintaan sedang diproses', 'Permintaan dengan kunci ini masih diproses.', [], ['Retry-After' => '2']);
        }

        $response = new JsonResponse(json_decode((string) $row->response_body, true), (int) $row->response_status);
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }

    /** @return array{0: string, 1: string} */
    private function principal(Request $request): array
    {
        $user = $request->user();
        if ($user !== null) {
            return [method_exists($user, 'isServiceClient') && $user->isServiceClient() ? 'service' : 'user', (string) $user->getAuthIdentifier()];
        }

        // Tanpa login (mis. webhook dengan HMAC): kunci per alamat IP.
        return ['service', 'ip:'.$request->ip()];
    }
}
