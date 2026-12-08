<?php

namespace App\Http\Middleware;

use App\Models\Worker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a desktop worker by its bearer token (WORKER_PROTOCOL.md) and records
 * when it was last seen. The worker is available to controllers as the "worker"
 * request attribute.
 */
class AuthenticateWorker
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $worker = $token ? Worker::findByToken($token) : null;
        if ($worker === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $worker->forceFill([
            'last_seen_at' => now(),
            'version' => $request->header('X-Worker-Version', $worker->version),
        ])->save();
        $request->attributes->set('worker', $worker);

        return $next($request);
    }
}
