<?php

namespace App\WhatsApp;

use App\Jobs\ProcessConversation;
use App\Models\AllowedSender;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\WhatsAppRefusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * A WhatsApp webhook call (D-031): staff messages become the conversation's incoming
 * messages, handled by the assistant exactly like the mock chat's (D-019); delivery
 * reports update the outgoing ones. Only numbers on the allowed list are answered.
 */
class WhatsAppInbound
{
    public const CHANNEL = 'whatsapp';

    /** Message types that carry nothing for the assistant and need no answer. */
    private const SILENT = ['reaction', 'unsupported', 'system', 'ephemeral'];

    public function __construct(private WhatsAppClient $client) {}

    public function handle(array $payload): void
    {
        $conversations = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['statuses'] ?? [] as $status) {
                    $this->status($status);
                }
                $names = [];
                foreach ($value['contacts'] ?? [] as $contact) {
                    $names[(string) ($contact['wa_id'] ?? '')] = $contact['profile']['name'] ?? null;
                }
                foreach ($value['messages'] ?? [] as $message) {
                    if ($conversation = $this->message($message, $names[(string) ($message['from'] ?? '')] ?? null)) {
                        $conversations[$conversation->id] = $conversation;
                    }
                }
            }
        }
        foreach ($conversations as $conversation) {
            $conversation->update(['status' => Conversation::WORKING]);
            ProcessConversation::dispatch($conversation);
        }
    }

    private function status(array $status): void
    {
        $message = ChatMessage::where('external_id', (string) ($status['id'] ?? ''))->first();
        if (! $message) {
            return;
        }
        $error = $status['errors'][0] ?? null;
        $message->update([
            'delivery' => (string) ($status['status'] ?? $message->delivery),
            'delivery_error' => $error ? trim(($error['code'] ?? '').' '.($error['title'] ?? '').': '.($error['error_data']['details'] ?? $error['message'] ?? '')) : $message->delivery_error,
        ]);
    }

    /** Records one incoming message; returns its conversation if the assistant should answer. */
    private function message(array $message, ?string $profileName): ?Conversation
    {
        $id = (string) ($message['id'] ?? '');
        $from = (string) ($message['from'] ?? '');
        $type = (string) ($message['type'] ?? '');
        if ($id === '' || $from === '' || ChatMessage::where('external_id', $id)->exists() || in_array($type, self::SILENT, true)) {
            return null;
        }
        if (! AllowedSender::allows($from)) {
            $this->refuse($from, $profileName);

            return null;
        }
        $conversation = Conversation::where('channel', self::CHANNEL)->where('participant', $from)->latest('id')->first()
            ?? Conversation::create(['channel' => self::CHANNEL, 'participant' => $from]);

        $body = match ($type) {
            'text' => (string) ($message['text']['body'] ?? ''),
            'image', 'document' => (string) ($message[$type]['caption'] ?? ''),
            default => null,
        };
        if ($body === null) {
            $conversation->say('I can read text messages, photos, PDFs and Word files. Please send it as one of those.');

            return null;
        }
        $file = in_array($type, ['image', 'document'], true) ? $this->file($message[$type], $conversation) : null;
        if (is_string($file)) {
            $conversation->say($file);
            if (trim($body) === '') {
                return null;
            }
            $file = null;
        }

        DB::transaction(function () use ($conversation, $id, $body, $file) {
            $chat = $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => trim($body), 'external_id' => $id]);
            if ($file) {
                $chat->attachments()->create($file);
            }
        });
        try {
            $this->client->readAndTyping($id);
        } catch (Throwable $e) {
            report($e);
        }

        return $conversation;
    }

    /**
     * Downloads a photo or file sent with a message: its attachment fields, or a short
     * explanation for the sender if it is not something the assistant can read.
     *
     * @return array<string, mixed>|string
     */
    private function file(array $media, Conversation $conversation): array|string
    {
        try {
            $download = $this->client->download((string) ($media['id'] ?? ''));
        } catch (Throwable $e) {
            report($e);

            return 'I could not download that file from WhatsApp. Please send it again.';
        }
        $name = (string) ($media['filename'] ?? 'photo');
        $mime = strtolower(trim(explode(';', $download['mime'])[0]));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = match (true) {
            in_array($mime, Attachment::IMAGE_TYPES, true) => $mime,
            $mime === Attachment::PDF || $extension === 'pdf' => Attachment::PDF,
            isset(Attachment::WORD_TYPES[$extension]) => Attachment::WORD_TYPES[$extension],
            in_array($mime, Attachment::WORD_TYPES, true) => $mime,
            default => null,
        };
        if ($type === null) {
            return "I can't read {$name}: send photos, PDFs or Word files (.docx, .doc).";
        }
        if (strlen($download['bytes']) > config('whatsapp.max_file_mb') * 1024 * 1024) {
            return "{$name} is too large (limit ".config('whatsapp.max_file_mb').' MB).';
        }
        $ext = array_search($type, Attachment::WORD_TYPES, true) ?: ($type === Attachment::PDF ? 'pdf' : explode('/', $type)[1]);
        $path = "attachments/{$conversation->id}/".Str::uuid().".{$ext}";
        Storage::disk('local')->put($path, $download['bytes']);

        return [
            'original_name' => Str::limit($name === 'photo' ? "photo.{$ext}" : $name, 200, ''),
            'media_type' => $type,
            'size' => strlen($download['bytes']),
            'path' => $path,
        ];
    }

    /** A number not on the list: told once a day, never answered by the assistant. */
    private function refuse(string $from, ?string $profileName): void
    {
        $refusal = WhatsAppRefusal::firstOrNew(['phone' => $from]);
        $refusal->profile_name = $profileName ?? $refusal->profile_name;
        $refusal->messages++;
        $tell = ! $refusal->told_at || $refusal->told_at->lt(now()->subDay());
        if ($tell) {
            $refusal->told_at = now();
        }
        $refusal->save();
        if ($tell) {
            try {
                $this->client->sendText($from, 'This is the office assistant. Your number is not set up to use it; please ask the office.');
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
