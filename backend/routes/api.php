<?php

use App\Http\Controllers\Api\WorkerApiController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Middleware\AuthenticateWorker;
use Illuminate\Support\Facades\Route;

// Worker protocol v1 (WORKER_PROTOCOL.md). Served on 127.0.0.1 only (D-018).
Route::prefix('worker/v1')
    ->middleware(AuthenticateWorker::class)
    ->controller(WorkerApiController::class)
    ->group(function () {
        Route::post('heartbeat', 'heartbeat');
        Route::post('claim', 'claim');
        Route::post('jobs/{uuid}/progress', 'progress');
        Route::post('jobs/{uuid}/result', 'result');
    });

// WhatsApp webhook (D-031): reached from the internet through the tunnel; Meta's signature is checked.
Route::get('webhooks/whatsapp', [WhatsAppController::class, 'verify']);
Route::post('webhooks/whatsapp', [WhatsAppController::class, 'receive']);
