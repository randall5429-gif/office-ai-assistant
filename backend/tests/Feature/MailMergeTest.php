<?php

namespace Tests\Feature;

use App\Documents\DocumentWriter;
use App\Documents\MailMerge;
use App\Jobs\ProcessMergeRun;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use App\Models\MergeRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** One document per row of a list (D-038). All data invented. */
class MailMergeTest extends TestCase
{
    use RefreshDatabase;

    private function input(): array
    {
        return [
            'title' => 'Purchase of vehicles',
            'templates' => [
                ['title' => 'Purchase resolution', 'file_name' => '{ref} DR Purchase', 'company' => 'CONTOH TEST SDN. BHD.', 'for_groups' => [], 'blocks' => [
                    ['kind' => 'paragraph', 'text' => 'The Company intends to purchase {item} from {seller} for RM{price|money}.'],
                    ['kind' => 'signatures', 'rows' => [['ALI BIN TEST', 'Director']]],
                ]],
                ['title' => 'Letter of sale', 'file_name' => '{ref} Letter of sale', 'company' => 'CONTOH TEST SDN. BHD.', 'for_groups' => ['related'], 'blocks' => [
                    ['kind' => 'paragraph', 'text' => '{seller} (Licence No.: {licence|gap:Licence no.}) agrees to sell {item}.'],
                    ['kind' => 'signatures', 'rows' => [['{owner}', 'Owner']]],
                ]],
            ],
            'rows' => [
                ['ref' => 'P1', 'group' => 'outside', 'item' => 'Lorry SAA1111A', 'seller' => 'DEALER TEST', 'price' => '100000'],
                ['ref' => 'P2', 'group' => 'related', 'item' => 'Lorry SAA2222B', 'seller' => 'RELATED TEST', 'price' => '50,000.00', 'licence' => 'TL1', 'owner' => 'ALI BIN TEST'],
                ['ref' => 'P3', 'group' => 'related', 'item' => 'Lorry SAA3333C', 'seller' => 'RELATED TEST'],
            ],
        ];
    }

    public function test_a_template_is_filled_for_a_row_and_a_missing_value_is_a_gap(): void
    {
        $template = $this->input()['templates'][0];
        $full = MailMerge::fill($template, $this->input()['rows'][1], 'Set');
        $this->assertSame('The Company intends to purchase Lorry SAA2222B from RELATED TEST for RM50,000.00.', $full['blocks'][0]['text']);
        $this->assertSame('P2 DR Purchase', $full['file_name']);
        $gappy = MailMerge::fill($this->input()['templates'][1], $this->input()['rows'][2], 'Set');
        $this->assertSame('RELATED TEST (Licence No.: [[Licence no.]]) agrees to sell Lorry SAA3333C.', $gappy['blocks'][0]['text']);
        $this->assertSame('[[Owner]]', $gappy['blocks'][1]['rows'][0][0]);
    }

    public function test_prepare_makes_samples_and_a_table_and_counts_what_is_missing(): void
    {
        $conversation = Conversation::mock();
        $result = app(MailMerge::class)->prepare($conversation, $this->input());

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['rows']);
        // Three purchase resolutions and two letters of sale.
        $this->assertSame(5, MailMerge::summary(MergeRun::sole())['documents']);
        $this->assertSame(['Purchase resolution' => 3, 'Letter of sale' => 2], MailMerge::summary(MergeRun::sole())['per_template']);
        $this->assertSame(['Price' => 1, 'Licence no.' => 1, 'Owner' => 1], MailMerge::summary(MergeRun::sole())['missing']);
        // A sample of each template and the table of rows, not all five documents.
        $this->assertCount(3, $result['documents']);
        $table = $result['documents'][2]->spec['blocks'][2]['rows'];
        $this->assertSame(['Ref', 'Item', 'Seller', 'Price', 'Licence no.', 'Owner'], $table[0]);
        $this->assertSame(['P1', 'Lorry SAA1111A', 'DEALER TEST', '100000', '-', '-'], $table[1]);
        $this->assertSame('[[missing]]', $table[3][3]);
    }

    public function test_a_template_can_depend_on_a_field_having_a_value(): void
    {
        $financed = ['only_if_field' => 'financier'];
        $outright = ['unless_field' => 'financier'];
        $withLoan = ['ref' => 'P1', 'financier' => 'BANK TEST'];
        foreach ([['ref' => 'P2'], ['ref' => 'P3', 'financier' => '-'], ['ref' => 'P4', 'financier' => ' ']] as $none) {
            $this->assertFalse(MailMerge::applies($financed, $none));
            $this->assertTrue(MailMerge::applies($outright, $none));
        }
        $this->assertTrue(MailMerge::applies($financed, $withLoan));
        $this->assertFalse(MailMerge::applies($outright, $withLoan));
    }

    public function test_a_box_that_does_not_apply_shows_a_dash_and_is_not_read_back(): void
    {
        $conversation = Conversation::mock();
        $merge = app(MailMerge::class);
        $input = $this->input();
        unset($input['templates'][1]); // no row here is in the letter of sale's group
        $input['templates'][] = ['title' => 'Take over', 'file_name' => '{ref} Take over', 'company' => 'CONTOH TEST SDN. BHD.', 'for_groups' => [], 'only_if_field' => 'hp_takeover',
            'blocks' => [['kind' => 'paragraph', 'text' => 'Balance RM{outstanding_balance|money}.']]];
        $input['rows'][0]['hp_takeover'] = 'yes';
        $run = MergeRun::find($merge->prepare($conversation, ['title' => $input['title'], 'templates' => array_values($input['templates']), 'rows' => [$input['rows'][0], ['ref' => 'P9', 'group' => 'outside', 'item' => 'Lorry SAA9999Z', 'seller' => 'DEALER TEST']]])['run_id']);

        $merge->checklist($conversation, $run, ['context' => ['item']]);

        $document = Document::where('spec->checklist', true)->sole();
        $rows = collect($document->spec['blocks'])->firstWhere('kind', 'table')['rows'];
        $this->assertSame(['Ref', 'Item', 'Price', 'Outstanding balance'], $rows[0]);
        $this->assertSame(['P1', 'Lorry SAA1111A', '100000', ''], $rows[1]);
        $this->assertSame(['P9', 'Lorry SAA9999Z', '', '-'], $rows[2]);

        // Sent back as it is: the dash is not taken as a value.
        $merge->readChecklist($run->fresh(), Storage::disk('local')->path($document->docx_path));
        $this->assertArrayNotHasKey('outstanding_balance', collect($run->fresh()->rows)->firstWhere('ref', 'P9'));
    }

    public function test_a_question_for_each_row_of_a_group_is_asked_and_read_back(): void
    {
        $conversation = Conversation::mock();
        $merge = app(MailMerge::class);
        $input = $this->input();
        $input['rows'][0]['price'] = '';
        $run = MergeRun::find($merge->prepare($conversation, $input)['run_id']);

        $merge->checklist($conversation, $run, ['context' => ['item'], 'ask_fields' => [
            ['field' => 'continue_paying', 'label' => 'Will continue to pay? (Yes / No)', 'groups' => ['related']],
        ]]);

        $document = Document::where('spec->checklist', true)->sole();
        $tables = array_values(array_filter($document->spec['blocks'], fn ($b) => $b['kind'] === 'table'));
        // Only the group it is asked of, first after the row's identity; the other group has no such box.
        $this->assertNotContains('Will continue to pay? (Yes / No)', $tables[0]['rows'][0]);
        $this->assertSame(['Ref', 'Item', 'Will continue to pay? (Yes / No)'], array_slice($tables[1]['rows'][0], 0, 3));

        // Filled in Word: "No" for P2.
        $filled = storage_path('framework/testing/asked-'.uniqid().'.docx');
        copy(Storage::disk('local')->path($document->docx_path), $filled);
        $zip = new \ZipArchive;
        $zip->open($filled);
        $dom = new \DOMDocument;
        $dom->loadXML($zip->getFromName('word/document.xml'));
        $x = new \DOMXPath($dom);
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $x->registerNamespace('w', $w);
        $p = $x->query('.//w:p', $x->query('./w:tc', $x->query('./w:tr', $x->query('//w:tbl')->item(1))->item(1))->item(2))->item(0);
        $r = $dom->createElementNS($w, 'w:r');
        $t = $dom->createElementNS($w, 'w:t');
        $t->appendChild($dom->createTextNode('No'));
        $r->appendChild($t);
        $p->appendChild($r);
        $zip->addFromString('word/document.xml', $dom->saveXML());
        $zip->close();

        $read = $merge->readChecklist($run->fresh(), $filled);
        @unlink($filled);

        $this->assertSame(['continue_paying' => ['No' => ['P2']]], $read['row_answers']);
        // "-" takes a row off the hire purchase forms: it gets the plain resolution.
        $financed = ['only_if_field' => 'hp_takeover'];
        $this->assertTrue(MailMerge::applies($financed, ['hp_takeover' => 'yes']));
        $this->assertFalse(MailMerge::applies($financed, ['hp_takeover' => '-']));
    }

    public function test_bad_input_is_refused_with_the_reason(): void
    {
        $merge = app(MailMerge::class);
        $conversation = Conversation::mock();
        $this->assertStringContainsString('no rows given', $merge->prepare($conversation, [...$this->input(), 'rows' => []])['error']['reason']);
        $twice = $this->input();
        $twice['rows'][1]['ref'] = 'P1';
        $this->assertStringContainsString('same ref', $merge->prepare($conversation, $twice)['error']['reason']);
        $nobody = $this->input();
        $nobody['templates'][1]['for_groups'] = ['nobody'];
        $this->assertStringContainsString('no row is in its groups', $merge->prepare($conversation, $nobody)['error']['reason']);
        $this->assertSame(0, MergeRun::count());
    }

    public function test_a_run_posts_two_sets_and_details_coming_back_complete_the_rows(): void
    {
        $conversation = Conversation::mock();
        $merge = app(MailMerge::class);
        $run = MergeRun::find($merge->prepare($conversation, $this->input())['run_id']);
        Document::query()->delete();
        DocumentBundle::query()->delete();

        Queue::fake();
        $merge->start($run);
        Queue::assertPushed(ProcessMergeRun::class, fn ($job) => $job->queue === 'forms');
        (new ProcessMergeRun($run->id))->handle(app(DocumentWriter::class));

        $this->assertSame(5, Document::count());
        $this->assertSame(MergeRun::DONE, $run->fresh()->status);
        $this->assertSame(['Purchase of vehicles - complete - CONTOH TEST SDN. BHD.', 'Purchase of vehicles - needs details - CONTOH TEST SDN. BHD.'], DocumentBundle::orderBy('id')->pluck('title')->all());
        // P1 and P2 are complete; both of P3's documents stay together in "needs details".
        $this->assertSame(['P3 DR Purchase', 'P3 Letter of sale'], array_map(fn ($n) => preg_replace('/ - CONTOH.*$/', '', $n), DocumentBundle::orderByDesc('id')->first()->documents->pluck('file_name')->all()));
        $said = $conversation->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->pluck('body')->implode("\n");
        $this->assertStringContainsString('made 5 documents for 3 rows', $said);
        $this->assertStringContainsString('Still missing:', $said);

        // The client's details: only the changed fields, by ref. Then nothing is missing.
        $updated = $merge->update($conversation, $run->fresh(), ['rows' => [['ref' => 'P3', 'price' => '40000', 'licence' => 'TL1', 'owner' => 'ALI BIN TEST']]]);
        $this->assertSame([], $updated['missing']);
        $this->assertSame('Lorry SAA3333C', collect($run->fresh()->rows)->firstWhere('ref', 'P3')['item']);
    }

    public function test_a_check_list_asks_what_is_missing_and_a_filled_one_is_read_back(): void
    {
        $conversation = Conversation::mock();
        $merge = app(MailMerge::class);
        $input = $this->input();
        $input['rows'][] = ['ref' => 'P4', 'group' => 'related', 'item' => 'Lorry SAA4444D', 'seller' => 'RELATED TEST', 'price' => '30000'];
        $input['rows'][1] = ['ref' => 'P2', 'group' => 'related', 'item' => 'Lorry SAA2222B', 'seller' => 'RELATED TEST', 'price' => '50,000.00'];
        $run = MergeRun::find($merge->prepare($conversation, $input)['run_id']);

        $result = $merge->checklist($conversation, $run, [
            'needs' => ['Registration card of every item'],
            'questions' => ['P3: do you want a letter for this item?'],
            'context' => ['item'],
            'shared_by' => 'seller',
            'shared_fields' => ['licence', 'owner'],
            'group_titles' => ['outside' => 'Outside sellers', 'related' => 'Related business'],
            'extra_columns' => ['Reg. card'],
        ]);
        $this->assertTrue($result['ok']);

        $document = Document::where('spec->checklist', true)->sole();
        $this->assertSame('landscape', $document->spec['orientation']);
        $tables = array_values(array_filter($document->spec['blocks'], fn ($b) => $b['kind'] === 'table'));
        $this->assertSame(['Question', 'Answer'], $tables[0]['rows'][0]);
        // The licence and owner are asked once per seller, not for every row.
        $this->assertSame([['Seller', 'Licence no.', 'Owner'], ['RELATED TEST', '', '']], $tables[1]['rows']);
        $related = $tables[3]['rows'];
        $this->assertSame(['Ref', 'Item', 'Price', 'Reg. card'], $related[0]);
        $this->assertSame(['P3', 'Lorry SAA3333C', '', ''], $related[2]);
        // No gap marks: the boxes are for filling in. No DRAFT either: it goes to people.
        $this->assertSame([], $document->unresolved);
        $this->assertTrue($document->spec['final']);

        // Staff fill the boxes in Word and send it back.
        $disk = Storage::disk('local');
        $path = $disk->path($document->docx_path);
        $filled = storage_path('framework/testing/filled-'.uniqid().'.docx');
        copy($path, $filled);
        $zip = new \ZipArchive;
        $zip->open($filled);
        $xml = $zip->getFromName('word/document.xml');
        $dom = new \DOMDocument;
        $dom->loadXML($xml);
        $x = new \DOMXPath($dom);
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $x->registerNamespace('w', $w);
        $tbls = $x->query('//w:tbl');
        $type = function (\DOMNode $tbl, int $r, int $c, string $text) use ($x, $dom, $w) {
            $p = $x->query('.//w:p', $x->query('./w:tc', $x->query('./w:tr', $tbl)->item($r))->item($c))->item(0);
            $run = $dom->createElementNS($w, 'w:r');
            $t = $dom->createElementNS($w, 'w:t');
            $t->appendChild($dom->createTextNode($text));
            $run->appendChild($t);
            $p->appendChild($run);
        };
        $type($tbls->item(0), 1, 1, 'No');
        $type($tbls->item(1), 1, 1, 'TL123');
        $type($tbls->item(1), 1, 2, 'ALI BIN TEST');
        $type($tbls->item(3), 2, 2, '40000');
        $zip->addFromString('word/document.xml', $dom->saveXML());
        $zip->close();

        $read = $merge->readChecklist($run->fresh(), $filled);
        @unlink($filled);

        $this->assertTrue($read['ok']);
        $this->assertSame([['question' => 'P3: do you want a letter for this item?', 'answer' => 'No']], $read['answers']);
        $rows = collect($run->fresh()->rows)->keyBy('ref');
        // Once per seller reaches all the seller's rows; a row's own box reaches that row.
        $this->assertSame(['TL123', 'TL123', 'TL123'], [$rows['P2']['licence'], $rows['P3']['licence'], $rows['P4']['licence']]);
        $this->assertSame('40000', $rows['P3']['price']);
        $this->assertSame('100000', $rows['P1']['price']);
        $this->assertSame([], $read['missing']);

        // And a row can be taken out, as a "No" asks.
        $updated = $merge->update($conversation, $run->fresh(), ['remove' => ['P3']]);
        $this->assertSame(3, $updated['rows']);
    }

    public function test_final_copies_are_only_for_complete_rows_and_are_filed(): void
    {
        $root = storage_path('framework/testing/folders-'.uniqid());
        config(['documents.company_folders' => $root]);
        Company::create(['name' => 'CONTOH TEST SDN. BHD.', 'ref_no' => 'A001', 'new_registration_no' => '202001000001', 'in_listing' => true]);
        $conversation = Conversation::mock();
        $merge = app(MailMerge::class);
        $run = MergeRun::find($merge->prepare($conversation, $this->input())['run_id']);
        $writer = app(DocumentWriter::class);
        $this->assertFalse($merge->start($run, ProcessMergeRun::FINALS)['ok']);

        (new ProcessMergeRun($run->id))->handle($writer);
        $before = Document::count();
        (new ProcessMergeRun($run->id, ProcessMergeRun::FINALS))->handle($writer);

        // P1 and P2: 3 documents × 3 copies; P3 is held back.
        $this->assertSame($before + 9, Document::count());
        $said = $conversation->messages()->where('direction', ChatMessage::OUT)->orderByDesc('id')->limit(3)->pluck('body')->implode("\n");
        $this->assertStringContainsString('Held back, details still missing: 1 rows', $said);
        $this->assertStringContainsString('Saved in Google Drive', $said);
        $folder = $root.'/A001 CONTOH TEST SDN. BHD. (202001000001)/1 Drafted';
        $this->assertCount(1, File::directories($folder));
        $this->assertCount(3, File::directories(File::directories($folder)[0]));
        File::deleteDirectory($root);
    }
}
