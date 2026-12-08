<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\RemindersController;
use App\Http\Controllers\SentLettersController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppDashboardController;
use App\Http\Middleware\LocalOnly;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/dashboard'));

// Dashboard (D-021, REMINDERS.md §7a): this PC only.
Route::middleware(LocalOnly::class)->controller(DashboardController::class)->group(function () {
    Route::get('/dashboard', 'home');
    Route::get('/dashboard/activity', 'activity');
    Route::get('/dashboard/companies', 'companies');
    Route::get('/dashboard/letters', 'letters');
    Route::get('/dashboard/sop', 'sop');
    Route::get('/dashboard/secretaries', 'secretaries');
    Route::post('/dashboard/secretaries/{secretary}', 'updateSecretary');
    Route::post('/dashboard/listing/refresh', 'refreshListing');
    Route::post('/dashboard/scan', 'scan');
    Route::post('/dashboard/comsec/copy', 'copyComsec');
    Route::post('/dashboard/people/refresh', 'readPeople');
    Route::post('/dashboard/companies/{company}/read', 'readCompany');
    Route::get('/dashboard/companies/{company}/letters/{type}', 'letter')->whereIn('type', ['fs', 'ar', 'bo']);
});

// Dashboard → Reminders (REMINDERS.md §7).
Route::middleware(LocalOnly::class)->controller(RemindersController::class)->group(function () {
    Route::get('/dashboard/reminders', 'index');
    Route::post('/dashboard/reminders/toggle', 'toggle');
    Route::post('/dashboard/reminders/run', 'run');
    Route::post('/dashboard/reminders/{reminder}/release', 'release');
    Route::post('/dashboard/reminders/{reminder}/done', 'markDone');
    Route::post('/dashboard/companies/{company}/test/{type}', 'test')->whereIn('type', ['fs', 'arbo']);
});

// Mock WhatsApp (until the WhatsApp number is ready): this PC only.
Route::middleware(LocalOnly::class)->controller(ChatController::class)->group(function () {
    Route::get('/chat', 'show');
    Route::get('/chat/messages', 'messages');
    Route::get('/chat/history', 'history');
    Route::post('/chat/messages', 'send');
    Route::post('/chat/reset', 'reset');
    Route::get('/chat/attachments/{attachment}', 'attachment');
    Route::get('/chat/documents/{document}/{format}', 'document')->whereIn('format', ['pdf', 'docx']);
    Route::get('/chat/bundles/{bundle}/{format}', 'bundle')->whereIn('format', ['pdf', 'zip']);
});

// Dashboard → Sent: the letters sent to each company and marking them done (this PC only).
Route::middleware(LocalOnly::class)->controller(SentLettersController::class)->group(function () {
    Route::get('/dashboard/sent', 'index');
    Route::post('/dashboard/sent/{letter}/done', 'done');
    Route::post('/dashboard/sent/{letter}/reopen', 'reopen');
});

// Dashboard → WhatsApp (D-031): this PC only.
Route::middleware(LocalOnly::class)->controller(WhatsAppDashboardController::class)->group(function () {
    Route::get('/dashboard/whatsapp', 'index');
    Route::post('/dashboard/whatsapp/senders', 'add');
    Route::post('/dashboard/whatsapp/senders/{sender}/toggle', 'toggle');
    Route::post('/dashboard/whatsapp/senders/{sender}/remove', 'remove');
});

// The privacy policy Meta asks for when the WhatsApp app is published: public, through the tunnel.
Route::get('/privacy', fn () => view('privacy', ['firm' => config('reminders.firms.Firm A')]));

// A set's files by a signed, expiring link sent on WhatsApp (D-031): reachable through the tunnel.
Route::get('/files/bundles/{bundle}/{format}', [WhatsAppController::class, 'bundle'])
    ->whereIn('format', ['pdf', 'zip'])->middleware('signed:relative')->name('files.bundle');
