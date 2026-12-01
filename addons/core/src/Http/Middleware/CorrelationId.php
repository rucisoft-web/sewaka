<?php

namespace Sewaka\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Sewaka\Core\Support\Correlation;
use Symfony\Component\HttpFoundation\Response;

class CorrelationId
{
    public function __construct(private Correlation $correlation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->headers->get('X-Correlation-Id', '');

        if (preg_match('/^[0-9A-Za-z-]{10,64}$/', $incoming) === 1) {
            $this->correlation->set($incoming);
        } else {
            $this->correlation->reset();
        }

        Log::withContext(['correlation_id' => $this->correlation->id()]);

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $this->correlation->id());

        return $response;
    }
}
