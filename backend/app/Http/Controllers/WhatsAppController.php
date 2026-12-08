<?php

namespace App\Http\Controllers;

use App\Models\DocumentBundle;
use App\WhatsApp\WhatsAppInbound;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the internet can reach through the tunnel (D-031, TunnelGate): Meta's webhook for
 * WhatsApp, and the signed download link of a set's Word files.
 */
class WhatsAppController extends Controller
{
    /** Meta checks the webhook once, when it is set up: echo its challenge if the verify token matches. */
    public function verify(Request $request): Response
    {
        $token = (string) config('whatsapp.verify_token');
        abort_unless($token !== '' && $request->query('hub_mode') === 'subscribe'
            && hash_equals($token, (string) $request->query('hub_verify_token')), 403);

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    /** A webhook call: only with Meta's signature (the App Secret over the raw body). */
    public function receive(Request $request, WhatsAppInbound $inbound): Response
    {
        $secret = (string) config('whatsapp.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless($secret !== '' && hash_equals($expected, $signature), 401);

        $inbound->handle((array) $request->json()->all());

        return response('', 200);
    }

    /** A set's Word files (zip) or its combined PDF, by a signed link sent on WhatsApp. */
    public function bundle(DocumentBundle $bundle, string $format): BinaryFileResponse
    {
        $path = $format === 'pdf' ? $bundle->pdf_path : $bundle->zip_path;
        abort_if($path === '' || ! Storage::disk('local')->exists($path), 404);

        return response()->download(Storage::disk('local')->path($path), basename($path));
    }
}
