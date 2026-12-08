<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\OfficeRecords;
use App\Documents\DocumentWriter;
use App\Jobs\ProcessConversation;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\SentLetter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The log of letters sent to clients. All data invented. */
class SentLettersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_final_copies_are_logged_as_sent_and_staff_are_reminded_until_done(): void
    {
        $company = Company::create(['name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'in_listing' => true]);
        $doc = fn (string $name) => ['type' => 'tool_use', 'id' => 'toolu_'.md5($name), 'name' => 'create_document', 'input' => [
            'title' => $name, 'file_name' => $name, 'company' => 'CONTOH TEST SDN. BHD.', 'set' => 'Closure of bank account', 'letterhead' => 'none',
            'blocks' => [['kind' => 'paragraph', 'text' => 'Complete.', 'rows' => []]],
        ]];
        $tool = fn (array $input) => ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_'.md5(json_encode($input)), 'name' => 'sent_letters',
            'input' => $input + ['ids' => [], 'company' => null, 'date' => null, 'note' => null]]]];
        $text = fn (string $said) => ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $said]]];
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [$doc('Directors Resolution'), $doc('Letter to the Bank')]],
            $text('Drafts ready.'),
            ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_f', 'name' => 'issue_final', 'input' => ['document_ids' => [1, 2]]]]],
            $text('Final copies sent. Logged as sent today (#1).'),
            $text('Good morning.'),
            $tool(['action' => 'done', 'ids' => [1], 'note' => 'signed copies filed']),
            $text('Marked done.'),
        ]);
        $conversation = Conversation::mock();
        $this->app->instance(Assistant::class, new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)));
        $say = function (string $words) use ($conversation) {
            $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => $words]);
            (new ProcessConversation($conversation))->handle(app(Assistant::class));
        };
        $reminders = fn () => $conversation->messages()->where('body', 'like', '%Letters sent, not yet marked done%')->count();

        $say('close bank account for contoh');
        $say('final copies please');

        // One entry for the set, not one per copy: the company, the matter, its documents and today as the date sent.
        $letter = SentLetter::sole();
        $this->assertSame([$company->id, 'CONTOH TEST SDN. BHD.', 'Closure of bank account', ['Directors Resolution', 'Letter to the Bank']],
            [$letter->company_id, $letter->company_name, $letter->matter, $letter->documents]);
        $this->assertTrue($letter->sent_on->equalTo(SentLetter::today()));
        $this->assertSame(1, json_decode($claude->requests[3]['messages'][6]['content'][0]['content'], true)['logged_as_sent'][0]['id']);
        // Nothing to remind on the day it was sent.
        $this->assertSame(0, $reminders());

        // The dashboard lists it under the company.
        $this->get('/dashboard/sent')->assertOk()->assertSee('CONTOH TEST SDN. BHD.')->assertSee('Closure of bank account')->assertSee('not done');
        $this->get('/dashboard')->assertSee('/dashboard/sent', false);

        // Three days on: the chat reminds staff after the reply, once that day.
        $this->travel(3)->days();
        $say('morning');
        $say('morning again');
        $this->assertSame(1, $reminders());
        $reminder = $conversation->messages()->where('body', 'like', '%not yet marked done%')->sole()->body;
        $this->assertStringContainsString('#1 CONTOH TEST SDN. BHD.: Closure of bank account, sent', $reminder);
        $this->assertStringContainsString('(3 days ago)', $reminder);

        // Staff say it is done: logged with the date, and no more reminders.
        $say('#1 done, signed copies filed');
        $letter->refresh();
        $this->assertTrue($letter->done_on->equalTo(SentLetter::today()));
        $this->assertSame(['chat', 'signed copies filed'], [$letter->done_via, $letter->note]);
        $this->travel(1)->days();
        $this->assertNull(SentLetter::remind($conversation));
    }

    public function test_the_dashboard_marks_done_and_the_tool_lists_and_corrects(): void
    {
        $letter = SentLetter::create(['company_name' => 'CONTOH TEST SDN. BHD.', 'matter' => 'Dividend', 'documents' => ['Directors Resolution'], 'sent_on' => SentLetter::today()->subDays(8)]);
        $other = SentLetter::create(['company_name' => 'ANOTHER TEST SDN. BHD.', 'matter' => 'Change of secretary', 'documents' => ['Extract'], 'sent_on' => SentLetter::today()]);

        // Marked done on the dashboard, with the date staff choose; and undone.
        $this->post("/dashboard/sent/{$letter->id}/done", ['done_on' => SentLetter::today()->subDay()->format('Y-m-d')])->assertRedirect();
        $this->assertTrue($letter->fresh()->done_on->equalTo(SentLetter::today()->subDay()));
        $this->assertSame('dashboard', $letter->fresh()->done_via);
        $this->get('/dashboard/sent')->assertDontSee('<strong>Dividend</strong>', false)->assertSee('Change of secretary');
        $this->get('/dashboard/sent?show=all')->assertSee('Dividend')->assertSee('done ');
        $this->post("/dashboard/sent/{$letter->id}/reopen")->assertRedirect();
        $this->assertNull($letter->fresh()->done_on);

        // The assistant's tool: the list, a company's entries, a corrected sent date, and its refusals.
        $list = SentLetter::tool(['action' => 'list', 'ids' => [], 'company' => null, 'date' => null, 'note' => null]);
        $this->assertSame([2, [8, 0]], [$list['not_done'], array_column($list['letters'], 'days_out')]);
        $this->assertSame(['ANOTHER TEST SDN. BHD.'], array_column(SentLetter::tool(['action' => 'list', 'company' => 'another'])['letters'], 'company'));
        $changed = SentLetter::tool(['action' => 'change_sent_date', 'ids' => [$other->id], 'date' => SentLetter::today()->subDays(2)->format('Y-m-d')]);
        $this->assertSame(2, $changed['updated'][0]['days_out']);
        $this->assertFalse(SentLetter::tool(['action' => 'done', 'ids' => [999]])['ok']);
        $this->assertFalse(SentLetter::tool(['action' => 'done', 'ids' => [$other->id], 'date' => SentLetter::today()->addDays(3)->format('Y-m-d')])['ok']);
        $this->assertNull($other->fresh()->done_on);

        $tool = collect(Assistant::tools())->firstWhere('name', 'sent_letters');
        $this->assertSame(['list', 'done', 'not_done', 'change_sent_date'], $tool['inputSchema']['properties']['action']['enum']);
    }
}
