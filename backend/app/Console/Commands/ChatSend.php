<?php

namespace App\Console\Commands;

use App\Jobs\ProcessConversation;
use App\Models\ChatMessage;
use App\Models\Conversation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sends a message to the mock chat from the command line and prints the assistant's
 * replies. Runs the assistant in this process, so no queue worker is needed.
 */
#[Signature('chat:send {message : What the staff member writes} {--new : Start a new conversation first}')]
#[Description('Send a message to the assistant (mock WhatsApp) and print its replies')]
class ChatSend extends Command
{
    public function handle(): int
    {
        $conversation = $this->option('new')
            ? Conversation::create(['channel' => 'mock', 'participant' => 'mock-user'])
            : Conversation::mock();
        $sent = $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => $this->argument('message')]);

        ProcessConversation::dispatchSync($conversation);

        $conversation->messages()
            ->where('direction', ChatMessage::OUT)
            ->where('id', '>', $sent->id)
            ->orderBy('id')
            ->each(fn (ChatMessage $m) => $this->line("<info>Assistant:</info> {$m->body}\n"));

        return $conversation->fresh()->status === Conversation::ERROR ? self::FAILURE : self::SUCCESS;
    }
}
