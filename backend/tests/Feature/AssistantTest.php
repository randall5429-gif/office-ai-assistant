<?php

namespace Tests\Feature;

use Anthropic\Core\Exceptions\BadRequestException;
use App\Assistant\Assistant;
use App\Assistant\ClaudeClient;
use App\Assistant\CompanyLookup;
use App\Assistant\FailureExplainer;
use App\Assistant\OfficeRecords;
use App\Assistant\WorkerCompanyLookup;
use App\Documents\DocumentWriter;
use App\Jobs\ProcessConversation;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Worker;
use App\Models\WorkerJob;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Scripted Claude: returns the queued responses in order and records each request. */
class FakeClaude implements ClaudeClient
{
    public array $requests = [];

    public function __construct(public array $responses) {}

    public function send(array $request): array
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses) ?? ['stop_reason' => 'end_turn', 'content' => []];
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}

class FakeLookup implements CompanyLookup
{
    public array $calls = [];

    public function __construct(public array $result) {}

    public function lookup(string $company, bool $details, bool $refresh = false): array
    {
        $this->calls[] = [$company, $details, $refresh];

        return $this->result;
    }
}

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private function conversationWith(string ...$incoming): Conversation
    {
        $conversation = Conversation::create(['channel' => 'mock', 'participant' => 'test']);
        foreach ($incoming as $body) {
            $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => $body]);
        }

        return $conversation;
    }

    private function assistant(ClaudeClient $claude, CompanyLookup $lookup): Assistant
    {
        return new Assistant($claude, $lookup, app(DocumentWriter::class), app(OfficeRecords::class));
    }

    private function outgoing(Conversation $c): array
    {
        return $c->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->pluck('body')->all();
    }

    public function test_plain_reply_is_posted_and_transcript_saved(): void
    {
        $claude = new FakeClaude([[
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => 'Hello! How can I help?']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ]]);
        $conversation = $this->conversationWith('Hi');

        ($this->assistant($claude, new FakeLookup([])))->respond($conversation);

        $this->assertSame(['Hello! How can I help?'], $this->outgoing($conversation));
        $this->assertMatchesRegularExpression('/^\[Sent \w{3} \d+ \w{3} \d{4}, .+\]\nHi$/', $claude->requests[0]['messages'][0]['content']);
        $this->assertCount(2, $conversation->fresh()->transcript);
        $this->assertSame(110, $conversation->fresh()->input_tokens + $conversation->fresh()->output_tokens);
        $this->assertNotNull($conversation->messages()->first()->processed_at);
    }

    public function test_tool_loop_returns_ambiguous_candidates_to_claude(): void
    {
        $candidates = [
            ['Company Name' => 'EAST TEST SERVICES SDN. BHD.', 'Company No' => '100001-A', 'Status' => 'Incorporated'],
            ['Company Name' => 'EAST TEST MANAGEMENT SDN. BHD.', 'Company No' => '100002-B', 'Status' => 'Incorporated'],
        ];
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
                ['type' => 'text', 'text' => 'Checking ComSec for East Test…'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup_company', 'input' => ['company' => 'East Test', 'details' => false]],
            ]],
            ['stop_reason' => 'end_turn', 'content' => [
                ['type' => 'text', 'text' => "I found 2 companies:\n1. EAST TEST SERVICES SDN. BHD.\n2. EAST TEST MANAGEMENT SDN. BHD.\nWhich one?"],
            ]],
        ]);
        $lookup = new FakeLookup(['ok' => false, 'error' => ['kind' => 'ambiguous', 'candidates' => $candidates]]);
        $conversation = $this->conversationWith('Write a letter for East Test');

        ($this->assistant($claude, $lookup))->respond($conversation);

        $this->assertSame([['East Test', false, false]], $lookup->calls);
        $this->assertSame(['Checking ComSec for East Test…', "I found 2 companies:\n1. EAST TEST SERVICES SDN. BHD.\n2. EAST TEST MANAGEMENT SDN. BHD.\nWhich one?"], $this->outgoing($conversation));

        // The second request carries the assistant turn unchanged (thinking signature
        // included) and the tool result, which is not flagged as an error.
        $second = $claude->requests[1]['messages'];
        $this->assertSame('sig-1', $second[1]['content'][0]['signature']);
        $toolResult = $second[2]['content'][0];
        $this->assertSame('tool_result', $toolResult['type']);
        $this->assertSame('toolu_1', $toolResult['tool_use_id']);
        $this->assertFalse($toolResult['is_error']);
        $this->assertSame('ambiguous', json_decode($toolResult['content'], true)['error']['kind']);
    }

    public function test_follow_up_message_continues_the_same_transcript(): void
    {
        $claude = new FakeClaude([
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Which one?']]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK, number 2.']]],
        ]);
        $assistant = $this->assistant($claude, new FakeLookup([]));
        $conversation = $this->conversationWith('Letter for East Test');
        $assistant->respond($conversation);

        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => '2']);
        $assistant->respond($conversation->fresh());

        $messages = $claude->requests[1]['messages'];
        $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertStringEndsWith("]\n2", $messages[2]['content']);
    }

    private function conversationWithThinking(?string $promptHash): Conversation
    {
        $conversation = $this->conversationWith('Next question');
        $conversation->update([
            'prompt_hash' => $promptHash,
            'transcript' => [
                ['role' => 'user', 'content' => 'Earlier question'],
                ['role' => 'assistant', 'content' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-old'],
                    ['type' => 'text', 'text' => 'Earlier answer'],
                ]],
            ],
        ]);

        return $conversation;
    }

    private function sentTypes(FakeClaude $claude, int $request = 0): array
    {
        return array_column($claude->requests[$request]['messages'][1]['content'], 'type');
    }

    public function test_thinking_is_kept_while_prompt_and_tools_are_unchanged(): void
    {
        $claude = new FakeClaude([['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]]]);
        $conversation = $this->conversationWithThinking(Assistant::prefixHash());

        $this->assistant($claude, new FakeLookup([]))->respond($conversation);

        $this->assertSame(['thinking', 'text'], $this->sentTypes($claude));
    }

    public function test_thinking_is_dropped_once_after_a_new_prompt_or_tools(): void
    {
        $claude = new FakeClaude([['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]]]);
        $conversation = $this->conversationWithThinking('hash-of-an-older-version');

        $this->assistant($claude, new FakeLookup([]))->respond($conversation);

        $this->assertSame(['text'], $this->sentTypes($claude));
        $this->assertSame(Assistant::prefixHash(), $conversation->fresh()->prompt_hash);
        $this->assertSame(['OK'], $this->outgoing($conversation));
    }

    public function test_thinking_rejected_by_the_api_is_dropped_and_retried_once(): void
    {
        $body = json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error',
            'message' => 'messages.1.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.']]);
        $rejected = new BadRequestException(
            new Request('POST', 'https://api.anthropic.com/v1/messages'),
            new Response(400, ['Content-Type' => 'application/json'], $body),
        );
        $claude = new FakeClaude([$rejected, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]]]);
        $conversation = $this->conversationWithThinking(Assistant::prefixHash());

        $this->assistant($claude, new FakeLookup([]))->respond($conversation);

        $this->assertCount(2, $claude->requests);
        $this->assertSame(['thinking', 'text'], $this->sentTypes($claude, 0));
        $this->assertSame(['text'], $this->sentTypes($claude, 1));
        $this->assertSame(['OK'], $this->outgoing($conversation));
        $this->assertStringContainsString('bound to a different conversation', FailureExplainer::explain($rejected));
    }

    public function test_message_after_a_failed_run_joins_the_unanswered_turn(): void
    {
        $claude = new FakeClaude([['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]]]);
        $conversation = $this->conversationWith('Try again');
        $conversation->update(['transcript' => [['role' => 'user', 'content' => 'First try']]]);

        $this->assistant($claude, new FakeLookup([]))->respond($conversation);

        $messages = $claude->requests[0]['messages'];
        $this->assertSame(['user'], array_column($messages, 'role'));
        $this->assertSame('First try', $messages[0]['content'][0]['text']);
        $this->assertStringEndsWith('Try again', $messages[0]['content'][1]['text']);
    }

    public function test_messages_sent_together_become_one_turn(): void
    {
        $claude = new FakeClaude([['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]]]);
        $conversation = $this->conversationWith('Letter for East Test', 'the services one');

        ($this->assistant($claude, new FakeLookup([])))->respond($conversation);

        $this->assertCount(1, $claude->requests);
        $this->assertStringEndsWith("]\nLetter for East Test\n\nthe services one", $claude->requests[0]['messages'][0]['content']);
    }

    public function test_refusal_gets_a_polite_reply(): void
    {
        $claude = new FakeClaude([['stop_reason' => 'refusal', 'content' => []]]);
        $conversation = $this->conversationWith('something not allowed');

        ($this->assistant($claude, new FakeLookup([])))->respond($conversation);

        $this->assertSame(["Sorry, I can't help with that request."], $this->outgoing($conversation));
    }

    public function test_tool_loop_is_bounded(): void
    {
        config(['assistant.max_steps' => 3]);
        $loop = ['stop_reason' => 'tool_use', 'content' => [
            ['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'lookup_company', 'input' => ['company' => 'A', 'details' => false]],
        ]];
        $claude = new FakeClaude([$loop, $loop, $loop, $loop]);
        $conversation = $this->conversationWith('loop');

        ($this->assistant($claude, new FakeLookup(['ok' => true, 'result' => []])))->respond($conversation);

        $this->assertCount(3, $claude->requests);
        $this->assertStringContainsString('more steps', last($this->outgoing($conversation)));
    }

    public function test_unknown_tool_is_reported_as_an_error_result(): void
    {
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'delete_company', 'input' => []]]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'I cannot do that.']]],
        ]);
        $conversation = $this->conversationWith('delete it');

        ($this->assistant($claude, new FakeLookup([])))->respond($conversation);

        $result = $claude->requests[1]['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertSame('unknown_tool', json_decode($result['content'], true)['error']['kind']);
    }

    public function test_lookup_reports_offline_worker_without_queueing(): void
    {
        $lookup = new WorkerCompanyLookup(timeoutSeconds: 5, onlineSeconds: 90);

        $outcome = $lookup->lookup('100001-A', true);

        $this->assertSame('worker_offline', $outcome['error']['kind']);
        $this->assertSame(0, WorkerJob::count());
    }

    public function test_lookup_returns_the_workers_result(): void
    {
        [$worker] = Worker::register('ai-pc');
        $worker->update(['last_seen_at' => now()]);
        // Simulate the worker finishing the job as soon as it is queued.
        WorkerJob::created(fn (WorkerJob $job) => $job->forceFill([
            'status' => WorkerJob::SUCCEEDED,
            'result' => ['company' => ['name' => 'EAST TEST SERVICES SDN. BHD.'], 'steps' => [], 'login' => []],
        ])->saveQuietly());

        $outcome = (new WorkerCompanyLookup(timeoutSeconds: 10, onlineSeconds: 90))->lookup('100001-A', true);

        $this->assertTrue($outcome['ok']);
        $this->assertSame('EAST TEST SERVICES SDN. BHD.', $outcome['result']['company']['name']);
        $this->assertArrayNotHasKey('steps', $outcome['result']);
        $this->assertSame(['company' => '100001-A', 'details' => true, 'members' => true], WorkerJob::first()->payload);
    }

    public function test_job_failure_is_reported_in_the_chat(): void
    {
        $this->app->instance(ClaudeClient::class, new class implements ClaudeClient
        {
            public function send(array $request): array
            {
                throw new \RuntimeException('network down');
            }
        });
        $conversation = $this->conversationWith('Hi');

        ProcessConversation::dispatchSync($conversation);

        $conversation->refresh();
        $this->assertSame(Conversation::ERROR, $conversation->status);
        $this->assertStringContainsString('network down', $conversation->last_error);
        $this->assertStringContainsString('something went wrong', last($this->outgoing($conversation)));
    }

    public function test_chat_page_and_api_work_locally(): void
    {
        Queue::fake();

        $this->get('/chat')->assertOk()->assertSee('Office Assistant');
        $id = $this->postJson('/chat/messages', ['body' => 'Hello'])->assertOk()->json('id');
        Queue::assertPushed(ProcessConversation::class);

        $this->getJson('/chat/messages?after=0')
            ->assertOk()
            ->assertJsonPath('messages.0.id', $id)
            ->assertJsonPath('messages.0.direction', 'in');
    }

    public function test_chat_is_refused_from_other_machines(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.0.20'])->get('/chat')->assertForbidden();
    }

    public function test_tool_definition_is_strict(): void
    {
        $tool = Assistant::tools()[0];
        $this->assertTrue($tool['strict']);
        $this->assertFalse($tool['inputSchema']['additionalProperties']);
        $this->assertSame(['company', 'details', 'refresh'], $tool['inputSchema']['required']);
    }

    public function test_new_chat_keeps_the_earlier_chats_to_read_again(): void
    {
        Queue::fake();
        $this->postJson('/chat/messages', ['body' => 'First chat about a dividend'])->assertOk();
        $first = Conversation::mock()->id;
        $this->postJson('/chat/reset')->assertOk();
        $this->postJson('/chat/messages', ['body' => 'Second chat'])->assertOk();

        $history = $this->getJson('/chat/history')->assertOk()->json();
        $this->assertSame([[true, 'Second chat', 1], [false, 'First chat about a dividend', 1]],
            array_map(fn ($c) => [$c['current'], $c['first'], $c['messages']], $history['chats']));
        // The earlier chat is read by its id; the page shows the current one otherwise.
        $this->assertSame(['First chat about a dividend'], $this->getJson("/chat/messages?conversation={$first}")->json('messages.*.body'));
        $this->assertSame(['Second chat'], $this->getJson('/chat/messages')->json('messages.*.body'));
        // A message always goes to the current chat.
        $this->assertSame(1, Conversation::find($first)->messages()->count());
    }

    public function test_each_chat_is_written_as_a_text_file_with_the_tools_used(): void
    {
        $folder = storage_path('framework/testing/chat-logs-'.uniqid());
        config(['assistant.chat_log_folder' => $folder]);
        $conversation = Conversation::mock();
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'Dividend for CONTOH TEST']);
        $conversation->appendTurns(
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'precedent', 'input' => ['name' => 'dividend']]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"ok":true,"name":"dividend"}']]],
        );
        $conversation->say('Which year is the dividend for?');

        $files = glob($folder.'/*.md');
        $this->assertCount(1, $files);
        $this->assertStringContainsString("chat {$conversation->id} (mock).md", $files[0]);
        $text = file_get_contents($files[0]);
        foreach (['## Staff, ', 'Dividend for CONTOH TEST', '## Assistant, ', 'Which year is the dividend for?', '- **precedent** {"name":"dividend"}', '  - result: {"ok":true,"name":"dividend"}'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        array_map('unlink', $files);
        rmdir($folder);

        // No folder set (the development PC): nothing is written.
        config(['assistant.chat_log_folder' => null]);
        $this->assertNull(\App\Assistant\ChatLog::write($conversation));
    }
}
