<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public tunnel (ngrok, D-031) delivers its traffic to the backend from 127.0.0.1, so
 * the IP alone cannot tell this PC from the internet. A request that came through the
 * tunnel (it carries the tunnel's forwarding headers or the public host name) may reach only
 * the WhatsApp webhook and signed download links; everything else is "not found".
 */
class TunnelGate
{
    /** Paths the internet may reach. */
    private const PUBLIC_PATHS = ['api/webhooks/whatsapp', 'files/*', 'privacy'];

    public function handle(Request $request, Closure $next): Response
    {
        if (self::fromTunnel($request) && ! $request->is(...self::PUBLIC_PATHS)) {
            abort(404);
        }

        return $next($request);
    }

    /** Whether the request came from outside this PC (through the tunnel or any proxy). */
    public static function fromTunnel(Request $request): bool
    {
        if ($request->headers->has('X-Forwarded-For') || $request->headers->has('X-Forwarded-Host') || $request->headers->has('X-Real-IP')) {
            return true;
        }

        return ! in_array(strtolower($request->getHost()), ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    }
}
