<?php

namespace Sewaka\Core\Support\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Sewaka\Core\Support\Correlation;
use Sewaka\Core\Support\Exceptions\VersionConflictException;
use Sewaka\Core\Tenancy\MissingHotelContextException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Memetakan exception ke application/problem+json untuk rute /api/*.
 * Dipasang di bootstrap/app.php: ProblemRenderer::register($exceptions).
 */
final class ProblemRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return self::render($e);
        });
    }

    public static function render(Throwable $e): ?JsonResponse
    {
        [$status, $code, $title, $detail, $extra, $headers] = match (true) {
            $e instanceof ProblemException => [$e->status, $e->problemCode, $e->title, $e->getMessage(), $e->extra, $e->headers],
            $e instanceof ValidationException => [422, 'validation_failed', 'Data tidak valid', 'Beberapa field tidak valid.', ['errors' => $e->errors()], []],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'Belum login', 'Silakan login terlebih dahulu.', [], []],
            $e instanceof AuthorizationException => [403, 'forbidden', 'Tidak diizinkan', 'Anda tidak memiliki izin untuk tindakan ini.', [], []],
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => [404, 'not_found', 'Tidak ditemukan', 'Data atau halaman tidak ditemukan.', [], []],
            $e instanceof VersionConflictException => [409, 'version_conflict', 'Konflik versi', $e->getMessage(), ['current_version' => $e->currentVersion], []],
            $e instanceof MissingHotelContextException => [400, 'hotel_required', 'Hotel aktif wajib dipilih', $e->getMessage(), [], []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http_'.$e->getStatusCode(), 'Permintaan gagal', $e->getMessage() ?: 'Permintaan gagal.', [], $e->getHeaders()],
            default => [null, null, null, null, [], []],
        };

        if ($status === null) {
            return null; // biarkan handler Laravel (500 + log)
        }

        $body = array_merge([
            'type' => 'https://sewaka.local/problems/'.$code,
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'correlation_id' => app(Correlation::class)->id(),
        ], $extra);

        return new JsonResponse($body, $status, array_merge($headers, ['Content-Type' => 'application/problem+json']));
    }
}
