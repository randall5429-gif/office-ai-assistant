<?php

namespace App\Models;

use App\WhatsApp\WhatsAppInbound;
use App\WhatsApp\WhatsAppSender;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A chat thread with the assistant. The mock chat (D-018 era, before WhatsApp) uses
 * channel "mock"; WhatsApp will add its own channel with the same handling.
 */
#[Fillable(['channel', 'participant', 'status', 'transcript', 'prompt_hash', 'last_error', 'input_tokens', 'output_tokens'])]
class Conversation extends Model
{
    public const IDLE = 'idle';

    public const WORKING = 'working';

    public const ERROR = 'error';

    protected $attributes = ['transcript' => '[]', 'status' => self::IDLE];

    protected function casts(): array
    {
        return ['transcript' => 'array'];
    }

    /** @return HasMany<ChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /** The current mock-chat conversation, created on first use. */
    public static function mock(): self
    {
        return self::where('channel', 'mock')->latest('id')->first()
            ?? self::create(['channel' => 'mock', 'participant' => 'mock-user']);
    }

    /**
     * Adds a user turn. If the transcript already ends with a user turn (a run failed
     * before Claude answered it), the new content is added to that turn instead.
     */
    public function appendUserTurn(string|array $content): void
    {
        $transcript = $this->transcript;
        $last = $transcript === [] ? [] : $transcript[array_key_last($transcript)];
        if (($last['role'] ?? null) !== 'user') {
            $this->appendTurns(['role' => 'user', 'content' => $content]);

            return;
        }
        $blocks = fn (string|array $c) => is_string($c) ? [['type' => 'text', 'text' => $c]] : $c;
        $transcript[array_key_last($transcript)]['content'] = [...$blocks($last['content']), ...$blocks($content)];
        $this->transcript = $transcript;
        $this->save();
    }

    /**
     * Removes every thinking block from the transcript (text and tool calls stay), for
     * when the blocks can no longer be replayed: the model, system prompt or tools
     * changed. Not saved here.
     */
    public function stripThinking(): void
    {
        $this->transcript = array_map(function (array $turn) {
            if ($turn['role'] !== 'assistant' || ! is_array($turn['content'])) {
                return $turn;
            }
            $kept = array_values(array_filter(
                $turn['content'],
                fn ($b) => ! in_array($b['type'] ?? null, ['thinking', 'redacted_thinking'], true),
            ));

            return [...$turn, 'content' => $kept ?: [['type' => 'text', 'text' => '…']]];
        }, $this->transcript);
    }

    /** Appends turns to the Claude transcript (never edits earlier turns). */
    public function appendTurns(array ...$turns): void
    {
        $this->transcript = [...$this->transcript, ...$turns];
        $this->save();
    }

    /** @return HasMany<Document, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** Posts an assistant message in the chat, optionally with a document attached. */
    public function say(string $text, ?Document $document = null, ?DocumentBundle $bundle = null): ChatMessage
    {
        $message = $this->messages()->create([
            'direction' => ChatMessage::OUT,
            'body' => $text,
            'document_id' => $document?->id,
            'bundle_id' => $bundle?->id,
            'processed_at' => now(),
        ]);
        // On WhatsApp each message is sent as it is posted, so they arrive in order (D-031).
        if ($this->channel === WhatsAppInbound::CHANNEL) {
            app(WhatsAppSender::class)->deliver($message);
        }

        return $message;
    }
}
