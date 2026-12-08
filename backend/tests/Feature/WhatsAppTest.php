<?php

namespace Tests\Feature;

use App\Jobs\ProcessConversation;
use App\Models\AllowedSender;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use App\Models\WhatsAppRefusal;
use App\WhatsApp\WhatsAppInbound;
use App\WhatsApp\WhatsAppSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** WhatsApp Cloud API channel (D-031). Numbers and names invented. */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '60120000001';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config([
            'whatsapp.token' => 'test-token', 'whatsapp.phone_number_id' => '1000', 'whatsapp.app_secret' => 'secret',
            'whatsapp.verify_token' => 'verify-me', 'whatsapp.public_url' => 'https://office-test.ngrok-free.app',
            'whatsapp.graph_url' => 'https://graph.test/v23.0',
        ]);
        Http::fake([
            'graph.test/v23.0/1000/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(10)]]]),
            'graph.test/v23.0/1000/media' => Http::response(['id' => 'MEDIA-UP']),
            'graph.test/v23.0/MEDIA1' => Http::response(['url' => 'https://lookaside.test/file1', 'mime_type' => 'image/jpeg']),
            'lookaside.test/file1' => Http::response('JPEGBYTES'),
        ]);
        AllowedSender::create(['phone' => self::STAFF, 'name' => 'Staff Test']);
    }

    /** A webhook call as Meta sends it, signed with the App Secret. */
    private function webhook(array $value): TestResponse
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => $value]]]]]);

        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
        ], $body);
    }

    private function text(string $from, string $id, string $body): array
    {
        return ['contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Someone']]],
            'messages' => [['from' => $from, 'id' => $id, 'type' => 'text', 'text' => ['body' => $body]]]];
    }

    private function sent(string $type): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/1000/messages') && ($r->data()['type'] ?? null) === $type)
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    public function test_meta_verifies_the_webhook_with_the_verify_token(): void
    {
        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')->assertOk()->assertSee('12345');
        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1')->assertForbidden();
    }

    public function test_a_staff_message_reaches_the_assistant_once(): void
    {
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);

        $this->webhook($this->text(self::STAFF, 'wamid.IN1', 'abc sell car, do reso'))->assertOk();
        $this->webhook($this->text(self::STAFF, 'wamid.IN1', 'abc sell car, do reso'))->assertOk(); // delivered twice

        $message = ChatMessage::sole();
        $this->assertSame(['in', 'abc sell car, do reso', 'wamid.IN1'], [$message->direction, $message->body, $message->external_id]);
        $this->assertSame([WhatsAppInbound::CHANNEL, self::STAFF], [$message->conversation->channel, $message->conversation->participant]);
        Queue::assertPushed(ProcessConversation::class, 1); // the copy delivered twice is ignored
        // Marked read with "typing…".
        Http::assertSent(fn (Request $r) => ($r->data()['status'] ?? null) === 'read' && $r->data()['message_id'] === 'wamid.IN1');
    }

    public function test_a_number_not_on_the_list_is_told_once_a_day_and_not_answered(): void
    {
        $this->webhook($this->text('60129999999', 'wamid.X1', 'hello'))->assertOk();
        $this->webhook($this->text('60129999999', 'wamid.X2', 'hello?'))->assertOk();

        $this->assertSame(0, ChatMessage::count());
        Queue::assertNothingPushed();
        $refusals = $this->sent('text');
        $this->assertCount(1, $refusals);
        $this->assertSame('60129999999', $refusals[0]['to']);
        $this->assertSame(2, WhatsAppRefusal::sole()->messages);
    }

    public function test_a_photo_is_downloaded_as_an_attachment(): void
    {
        $this->webhook(['messages' => [['from' => self::STAFF, 'id' => 'wamid.P1', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'buyer IC']]]])->assertOk();

        $attachment = Attachment::sole();
        $this->assertSame(['image/jpeg', 'buyer IC'], [$attachment->media_type, $attachment->message->body]);
        $this->assertSame('JPEGBYTES', Storage::disk('local')->get($attachment->path));
    }

    public function test_replies_documents_and_sets_are_sent_in_order(): void
    {
        $conversation = Conversation::create(['channel' => WhatsAppInbound::CHANNEL, 'participant' => self::STAFF]);
        $conversation->say(str_repeat('word ', 1000)); // 5,000 characters: two messages
        $texts = $this->sent('text');
        $this->assertCount(2, $texts);
        $this->assertTrue(collect($texts)->every(fn ($t) => mb_strlen($t['text']['body']) <= 4096));

        $disk = Storage::disk('local');
        $disk->put('d/a.pdf', '%PDF-1.4');
        $disk->put('d/a.docx', 'PK');
        $document = Document::create(['conversation_id' => $conversation->id, 'title' => 'Resolution', 'file_name' => 'Resolution - CONTOH TEST SDN. BHD',
            'spec' => [], 'unresolved' => [], 'pages' => 1, 'docx_path' => 'd/a.docx', 'pdf_path' => 'd/a.pdf']);
        $conversation->say('📄 *Resolution* (draft, 1 page)', $document);
        $documents = $this->sent('document');
        $this->assertSame(['Resolution - CONTOH TEST SDN. BHD.pdf', 'Resolution - CONTOH TEST SDN. BHD.docx'], array_column(array_column($documents, 'document'), 'filename'));
        $this->assertSame('📄 *Resolution* (draft, 1 page)', $documents[0]['document']['caption']);

        $disk->put('b/all.pdf', '%PDF-1.4');
        $disk->put('b/words.zip', 'PKZIP');
        $bundle = DocumentBundle::create(['conversation_id' => $conversation->id, 'title' => 'Set', 'file_name' => 'Set', 'pages' => 2, 'pdf_path' => 'b/all.pdf', 'zip_path' => 'b/words.zip']);
        $message = $conversation->say('📦 *Set* (2 documents, draft, 2 pages)', bundle: $bundle);
        $link = collect($this->sent('text'))->last()['text']['body'];
        $this->assertStringContainsString('https://office-test.ngrok-free.app/files/bundles/'.$bundle->id.'/zip?expires=', $link);
        $this->assertSame('sent', $message->fresh()->delivery);

        // The link works from the internet (through the tunnel); without its signature it does not.
        $path = parse_url(trim(last(explode("\n", $link))), PHP_URL_PATH).'?'.parse_url(trim(last(explode("\n", $link))), PHP_URL_QUERY);
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->get($path)->assertOk();
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->get("/files/bundles/{$bundle->id}/zip")->assertForbidden();
    }

    public function test_a_failed_send_and_a_failed_delivery_are_recorded(): void
    {
        config(['whatsapp.graph_url' => 'https://graph-down.test/v23.0']);
        Http::fake(['graph-down.test/*' => Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400)]);
        $conversation = Conversation::create(['channel' => WhatsAppInbound::CHANNEL, 'participant' => self::STAFF]);
        $message = $conversation->say('Done.');
        $this->assertSame('failed', $message->fresh()->delivery);
        $this->assertStringContainsString('131047', $message->fresh()->delivery_error);

        $message->update(['external_id' => 'wamid.S1', 'delivery' => 'sent']);
        $this->webhook(['statuses' => [['id' => 'wamid.S1', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]])->assertOk();
        $this->assertSame('failed', $message->fresh()->delivery);
        $this->assertStringContainsString('131026 Message undeliverable', $message->fresh()->delivery_error);
    }

    public function test_the_internet_reaches_only_the_webhook_and_signed_links(): void
    {
        $tunnel = ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'];
        $this->withHeaders($tunnel)->get('/dashboard')->assertNotFound();
        $this->withHeaders($tunnel)->get('/chat')->assertNotFound();
        $this->withHeaders($tunnel)->get('/privacy')->assertOk()->assertSee('Privacy policy')->assertSee('Example Management PLT');
        $this->withHeaders($tunnel)->postJson('/api/worker/v1/claim')->assertNotFound();
        $this->withHeaders($tunnel)->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=7')->assertOk();
        // This PC still reaches the dashboard.
        $this->flushHeaders()->get('/dashboard/whatsapp')->assertOk()->assertSee('Staff Test')->assertSee('https://office-test.ngrok-free.app/api/webhooks/whatsapp');
        // The public host name alone also counts as the internet.
        $this->get('http://office-test.ngrok-free.app/dashboard')->assertNotFound();
    }

    public function test_staff_numbers_are_kept_with_their_country_code(): void
    {
        $this->post('/dashboard/whatsapp/senders', ['name' => 'Ali Test', 'phone' => '012-345 6789'])->assertRedirect();
        $this->assertTrue(AllowedSender::where('phone', '60123456789')->exists());
        $this->assertNotNull(AllowedSender::allows('+60 12-345 6789'));
        $this->assertSame([], WhatsAppSender::chunks('', 10));
    }

    public function test_the_subscribe_command_links_the_account_that_has_the_number(): void
    {
        Http::fake([
            'graph.test/v23.0/1000?*' => Http::response(['display_phone_number' => '+60 11-0000 0000', 'verified_name' => 'Contoh Test']),
            'graph.test/v23.0/debug_token*' => Http::response(['data' => ['scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management'],
                'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['555', '777']]]]]),
            'graph.test/v23.0/555/phone_numbers*' => Http::response(['data' => [['id' => '9999']]]),
            'graph.test/v23.0/777/phone_numbers*' => Http::response(['data' => [['id' => '1000']]]),
            'graph.test/v23.0/777/subscribed_apps' => Http::response(['success' => true, 'data' => []]),
        ]);

        $this->artisan('whatsapp:subscribe')->expectsOutputToContain('Linked.')->doesntExpectOutputToContain('test-token')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/777/subscribed_apps'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/555/'));

        // An account whose numbers Meta will not show says why, in Meta's words.
        Http::fake(['graph.test/v23.0/888/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400)]);
        $this->artisan('whatsapp:subscribe 888')->expectsOutputToContain('Unsupported get request.')->assertFailed();
    }
}
