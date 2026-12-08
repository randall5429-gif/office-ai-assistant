<?php

namespace App\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The WhatsApp Cloud API (D-031): text and document messages to a number, media downloads,
 * and "read" with a typing indicator while the assistant works.
 */
class WhatsAppClient
{
    public function configured(): bool
    {
        return filled(config('whatsapp.token')) && filled(config('whatsapp.phone_number_id'));
    }

    /** @return string the message id */
    public function sendText(string $to, string $text): string
    {
        return $this->message($to, ['type' => 'text', 'text' => ['body' => $text, 'preview_url' => true]]);
    }

    /** Uploads a file and sends it as a document. @return string the message id */
    public function sendDocument(string $to, string $path, string $filename, string $mime, ?string $caption = null): string
    {
        $upload = $this->http()
            ->attach('file', (string) file_get_contents($path), $filename, ['Content-Type' => $mime])
            ->post($this->url(config('whatsapp.phone_number_id').'/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
        $id = $this->ok($upload, 'upload')['id'] ?? null;
        if (! $id) {
            throw new RuntimeException('WhatsApp media upload returned no id.');
        }
        $document = array_filter(['id' => $id, 'filename' => $filename, 'caption' => $caption]);

        return $this->message($to, ['type' => 'document', 'document' => $document]);
    }

    /**
     * A received photo or file.
     *
     * @return array{bytes: string, mime: string}
     */
    public function download(string $mediaId): array
    {
        $meta = $this->ok($this->http()->get($this->url($mediaId)), 'media');
        $file = $this->http()->timeout(60)->get((string) $meta['url']);
        if (! $file->successful()) {
            throw new RuntimeException("WhatsApp media download failed ({$file->status()}).");
        }

        return ['bytes' => $file->body(), 'mime' => (string) ($meta['mime_type'] ?? $file->header('Content-Type'))];
    }

    /** Marks a received message read and shows "typing…" until the next reply (up to 25 s). */
    public function readAndTyping(string $messageId): void
    {
        $this->http()->post($this->url(config('whatsapp.phone_number_id').'/messages'), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ]);
    }

    private function message(string $to, array $content): string
    {
        $response = $this->http()->post($this->url(config('whatsapp.phone_number_id').'/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            ...$content,
        ]);

        return (string) ($this->ok($response, 'send')['messages'][0]['id'] ?? '');
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('WhatsApp is not set up (WHATSAPP_TOKEN, WHATSAPP_PHONE_NUMBER_ID in .env).');
        }

        return Http::withToken((string) config('whatsapp.token'))->timeout(30)->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim((string) config('whatsapp.graph_url'), '/').'/'.ltrim($path, '/');
    }

    private function ok(Response $response, string $what): array
    {
        if (! $response->successful()) {
            $error = $response->json('error.message') ?? $response->body();
            $code = $response->json('error.code');
            throw new RuntimeException("WhatsApp {$what} failed".($code ? " ({$code})" : '').': '.mb_substr((string) $error, 0, 300));
        }

        return (array) $response->json();
    }
}
