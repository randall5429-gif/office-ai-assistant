<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard and mock chat are for the AI PC only: requests must come from this machine,
 * and not through the public tunnel, which also arrives from 127.0.0.1 (D-031).
 */
class LocalOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true) && ! TunnelGate::fromTunnel($request), 403);

        return $next($request);
    }
}
