<?php

namespace App\Http\Controllers;

use App\Models\AllowedSender;
use App\Models\ChatMessage;
use App\Models\WhatsAppRefusal;
use App\WhatsApp\WhatsAppClient;
use App\WhatsApp\WhatsAppInbound;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Dashboard → WhatsApp (D-031): setup status, the staff numbers allowed, and recent messages. */
class WhatsAppDashboardController extends Controller
{
    public function index(WhatsAppClient $client): View
    {
        $public = (string) config('whatsapp.public_url');

        return view('dashboard.whatsapp', [
            'setup' => [
                'Phone number ID and access token' => $client->configured(),
                'App Secret (checks that calls are from Meta)' => filled(config('whatsapp.app_secret')),
                'Verify token (for the webhook setup)' => filled(config('whatsapp.verify_token')),
                'Public address (ngrok)' => $public !== '',
            ],
            'webhook' => $public !== '' ? $public.'/api/webhooks/whatsapp' : null,
            'senders' => AllowedSender::orderBy('name')->get(),
            'refusals' => WhatsAppRefusal::latest('updated_at')->take(20)->get(),
            'messages' => ChatMessage::whereHas('conversation', fn ($q) => $q->where('channel', WhatsAppInbound::CHANNEL))
                ->with('conversation')->latest('id')->take(40)->get(),
            'names' => AllowedSender::pluck('name', 'phone'),
        ]);
    }

    public function add(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'phone' => ['required', 'string', 'max:30']]);
        $phone = AllowedSender::normalise($data['phone']);
        if (strlen($phone) < 10 || strlen($phone) > 15) {
            return back()->withErrors(['phone' => 'Give the number with its country code, e.g. 60123456789 or 012-345 6789.']);
        }
        AllowedSender::updateOrCreate(['phone' => $phone], ['name' => trim($data['name']), 'enabled' => true]);
        WhatsAppRefusal::where('phone', $phone)->delete();

        return back()->with('status', "{$data['name']} ({$phone}) can now use the assistant on WhatsApp.");
    }

    public function toggle(AllowedSender $sender): RedirectResponse
    {
        $sender->update(['enabled' => ! $sender->enabled]);

        return back()->with('status', $sender->name.($sender->enabled ? ' can use the assistant again.' : ' is paused.'));
    }

    public function remove(AllowedSender $sender): RedirectResponse
    {
        $sender->delete();

        return back()->with('status', "Removed {$sender->name}.");
    }
}
