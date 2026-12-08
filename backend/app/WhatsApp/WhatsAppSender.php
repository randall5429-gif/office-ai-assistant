<?php

namespace App\WhatsApp;

use App\Models\ChatMessage;
use App\Models\Document;
use App\Models\DocumentBundle;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Sends the assistant's messages in a WhatsApp conversation (D-031), in order, as they are
 * posted:
 *   - text, split at WhatsApp's 4,096-character limit;
 *   - a document: its PDF (with the message as caption) and its Word file;
 *   - a set (D-025): the combined PDF, and the Word files as one zip behind a download link
 *     (WhatsApp does not carry zip files), valid for config whatsapp.link_days.
 * A failure is recorded on the message (Dashboard → WhatsApp), never thrown.
 */
class WhatsAppSender
{
    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function __construct(private WhatsAppClient $client) {}

    public function deliver(ChatMessage $message): void
    {
        $to = (string) $message->conversation->participant;
        try {
            $ids = match (true) {
                $message->bundle_id !== null => $this->bundle($to, $message, $message->bundle),
                $message->document_id !== null => $this->document($to, $message, $message->document),
                default => $this->text($to, $message->body),
            };
            $message->update(['external_id' => $ids[0] ?? null, 'delivery' => 'sent', 'delivery_error' => null]);
        } catch (Throwable $e) {
            report($e);
            $message->update(['delivery' => 'failed', 'delivery_error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
    }

    /** @return list<string> message ids */
    private function text(string $to, string $text): array
    {
        $ids = [];
        foreach (self::chunks($text, (int) config('whatsapp.max_text')) as $chunk) {
            $ids[] = $this->client->sendText($to, $chunk);
        }

        return $ids;
    }

    /** @return list<string> */
    private function document(string $to, ChatMessage $message, Document $document): array
    {
        $disk = Storage::disk('local');
        $ids = [];
        if ($document->pdf_path !== '' && $disk->exists($document->pdf_path)) {
            $ids[] = $this->client->sendDocument($to, $disk->path($document->pdf_path), "{$document->file_name}.pdf", 'application/pdf', self::caption($message->body));
        } else {
            $ids = [...$ids, ...$this->text($to, $message->body)];
        }
        if ($document->docx_path !== '' && $disk->exists($document->docx_path)) {
            $ids[] = $this->client->sendDocument($to, $disk->path($document->docx_path), "{$document->file_name}.docx", self::WORD);
        }

        return $ids;
    }

    /** @return list<string> */
    private function bundle(string $to, ChatMessage $message, DocumentBundle $bundle): array
    {
        $disk = Storage::disk('local');
        $ids = [];
        if ($bundle->pdf_path !== '' && $disk->exists($bundle->pdf_path)) {
            $ids[] = $this->client->sendDocument($to, $disk->path($bundle->pdf_path), basename($bundle->pdf_path), 'application/pdf', self::caption($message->body));
        } else {
            $ids = [...$ids, ...$this->text($to, $message->body)];
        }
        $link = self::link($bundle);
        $ids = [...$ids, ...$this->text($to, $link
            ? '🗂️ All Word files (zip, to edit), link valid '.config('whatsapp.link_days')." days:\n{$link}"
            : '🗂️ The Word files are on the AI PC (chat page): no public address is set up for download links.')];

        return $ids;
    }

    /** The signed download link of a set's zip on the public address, or null without one. */
    public static function link(DocumentBundle $bundle): ?string
    {
        $base = (string) config('whatsapp.public_url');
        if ($base === '' || $bundle->zip_path === '') {
            return null;
        }

        return $base.URL::temporarySignedRoute('files.bundle', now()->addDays((int) config('whatsapp.link_days')),
            ['bundle' => $bundle->id, 'format' => 'zip'], absolute: false);
    }

    /** WhatsApp captions are at most 1,024 characters. */
    private static function caption(string $text): string
    {
        return mb_strlen($text) > 1024 ? mb_substr($text, 0, 1020).'…' : $text;
    }

    /** @return list<string> pieces of at most $max characters, split at paragraphs, lines or spaces */
    public static function chunks(string $text, int $max): array
    {
        $text = trim($text);
        $chunks = [];
        while (mb_strlen($text) > $max) {
            $piece = mb_substr($text, 0, $max);
            $cut = max(mb_strrpos($piece, "\n\n") ?: 0, mb_strrpos($piece, "\n") ?: 0);
            if ($cut < $max / 2) {
                $cut = mb_strrpos($piece, ' ') ?: $max;
            }
            $chunks[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }

        return $text === '' ? $chunks : [...$chunks, $text];
    }
}
