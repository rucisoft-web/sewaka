<?php

namespace Sewaka\Pms\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Access\Scope;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Support\Http\ProblemException;

abstract class Controller extends BaseController
{
    public function __construct(
        protected Authorizer $authorizer,
        protected HotelContext $hotel,
        protected AuditLogger $audit,
    ) {}

    protected function hotelId(): string
    {
        return $this->hotel->require();
    }

    protected function authorizePermission(Request $request, string $permission): void
    {
        if (! $this->authorizer->can($request->user(), $permission, Scope::hotel($this->hotelId()))) {
            throw new ProblemException(403, 'forbidden', 'Akses ditolak', "Anda tidak memiliki izin {$permission}.");
        }
    }

    /** Versi dari header If-Match (wajib untuk update, spesifikasi Core §4.5). */
    protected function expectedVersion(Request $request): int
    {
        $raw = trim((string) $request->headers->get('If-Match'), ' "W/');

        if ($raw === '' || ! ctype_digit($raw)) {
            throw new ProblemException(428, 'precondition_required', 'If-Match wajib', 'Kirim header If-Match berisi versi data yang sedang diedit.');
        }

        return (int) $raw;
    }

    /** @return array<string, array{from: mixed, to: mixed}> */
    protected function diff(Model $model, array $before): array
    {
        $changes = [];
        foreach ($model->getChanges() as $field => $to) {
            if (in_array($field, ['version', 'updated_at', 'updated_by'], true)) {
                continue;
            }
            $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $model->getAttribute($field)];
        }

        return $changes;
    }

    /** @param  array<string, mixed>  $data */
    protected function withVersionHeader(Model $model, array $data, int $status = 200)
    {
        return response()->json(['data' => $data], $status)->header('ETag', (string) $model->getAttribute('version'));
    }
}
