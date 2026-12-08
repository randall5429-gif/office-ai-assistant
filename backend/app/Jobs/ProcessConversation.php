<?php

namespace App\Jobs;

use App\Assistant\Assistant;
use App\Assistant\FailureExplainer;
use App\Assistant\ChatLog;
use App\Models\Conversation;
use App\Models\SentLetter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Lets the assistant answer a conversation's new messages. Unique per conversation:
 * messages that arrive while it runs are picked up by the same run (Assistant::respond).
 */
class ProcessConversation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** A turn with several ComSec lookups can take minutes. */
    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public Conversation $conversation) {}

    public function uniqueId(): string
    {
        return (string) $this->conversation->id;
    }

    public function handle(Assistant $assistant): void
    {
        $conversation = $this->conversation;
        $conversation->update(['status' => Conversation::WORKING, 'last_error' => null]);
        try {
            $assistant->respond($conversation);
            $conversation->update(['status' => Conversation::IDLE]);
            // Once a day, after the reply: the letters sent and not yet marked done.
            SentLetter::remind($conversation);
            // Again at the end, so the file has the tools of this turn too.
            ChatLog::write($conversation->fresh());
        } catch (Throwable $e) {
            report($e);
            $conversation->update(['status' => Conversation::ERROR, 'last_error' => class_basename($e).': '.$e->getMessage()]);
            $conversation->say('Sorry, something went wrong on my side and I could not finish. '.FailureExplainer::explain($e));
        }
    }
}
