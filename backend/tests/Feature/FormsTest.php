<?php

namespace Tests\Feature;

use RuntimeException;
use App\Assistant\OfficeRecords;
use App\Comsec\ComsecMirror;
use App\Assistant\Assistant;
use App\Documents\DocumentWriter;
use App\Documents\PdfRenderer;
use App\Forms\FormCompanies;
use App\Forms\FormData;
use App\Forms\FormTemplates;
use App\Forms\FormValue;
use App\Forms\WordConverter;
use App\Forms\WordForm;
use App\Jobs\ProcessFormRun;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use App\Models\FormRun;
use App\Models\FormTemplate;
use App\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

/** Filling in forms someone else made (D-030). All data invented. */
class FormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** An invented government-style form: red example values, a dotted line, an empty cell, two example shareholder copies, a red header. */
    private function form(): string
    {
        $word = new PhpWord;
        $section = $word->addSection();
        $section->addHeader()->addText('000000000000 (OLD-X)', ['color' => 'FF0000', 'bold' => true]);
        $section->addText('NOTICE TO UPDATE SHARES', ['bold' => true]);
        $run = $section->addTextRun();
        $run->addText('Company: ');
        $run->addText('OLD CO SDN. BHD.', ['color' => 'EE0000', 'name' => 'Verdana', 'size' => 9]);
        $section->addText('Information as at ………………… is as per Annexure B.');
        foreach (['OLD MEMBER ONE', 'OLD MEMBER TWO'] as $name) {
            $section->addText('SHAREHOLDER INFORMATION');
            $table = $section->addTable();
            $table->addRow();
            $table->addCell(3000)->addText('Name');
            $table->addCell(5000)->addText($name, ['color' => 'FF0000']);
            $table->addRow();
            $table->addCell(3000)->addText('Expired date');
            $table->addCell(5000)->addText('-', ['color' => 'FF0000']);
            $table->addRow();
            $table->addCell(3000)->addText('Phone No');
            $table->addCell(5000)->addText('');
        }
        $section->addText('Date :');
        $path = Storage::disk('local')->path('form.docx');
        @mkdir(dirname($path), 0777, true);
        IOFactory::createWriter($word, 'Word2007')->save($path);

        return $path;
    }

    private function data(): array
    {
        return [
            'company' => ['name' => 'CONTOH TEST SDN. BHD.', 'registration' => '202001000001 (100001-A)'],
            'members' => [
                ['name' => 'ALI BIN TEST', 'passport_expiry' => '-', 'phone' => '012-1111111'],
                ['name' => 'JOHN TEST', 'passport_expiry' => null, 'phone' => null],
            ],
            'today' => '2026-10-16',
        ];
    }

    /** Ids from the outline: the blocks of each "SHAREHOLDER" copy, and paragraph/field ids by their text. */
    private function ids(WordForm $form): array
    {
        $outline = $form->outline();
        preg_match_all('/^B(\d+) \[P\d+\] SHAREHOLDER INFORMATION$/m', $outline, $copies);
        preg_match('/\[P(\d+)\] Information as at/', $outline, $dots);
        preg_match('/\[P(\d+)\] Date :/', $outline, $date);
        preg_match_all('/\[P(\d+)\] ∅/', $outline, $empty);
        preg_match('/⟦(F\d+): OLD CO SDN\. BHD\.⟧/', $outline, $company);
        preg_match('/⟦(F\d+): OLD MEMBER ONE⟧/', $outline, $name);
        preg_match('/\[P\d+\] Expired date \| \[P\d+\] ⟦(F\d+): -⟧/', $outline, $expiry);
        preg_match('/⟦(F\d+): 000000000000 \(OLD-X\)⟧/', $outline, $header);

        return ['copies' => $copies[1], 'dots' => 'P'.$dots[1], 'date' => 'P'.$date[1], 'phone' => 'P'.$empty[1][0],
            'company' => $company[1], 'name' => $name[1], 'expiry' => $expiry[1], 'header' => $header[1], 'outline' => $outline];
    }

    private function plan(array $ids): array
    {
        [$first, $second] = $ids['copies'];

        return [
            'repeat' => [['from' => "B{$first}", 'to' => 'B'.($second - 1), 'for_each' => 'members']],
            'remove' => [['from' => "B{$second}", 'to' => 'B'.($second + 1)]],
            'edits' => [
                ['target' => $ids['company'], 'find' => '', 'value' => '{company.name}'],
                ['target' => $ids['header'], 'find' => '', 'value' => '{company.registration}'],
                ['target' => $ids['name'], 'find' => '', 'value' => '{member.name}'],
                ['target' => $ids['expiry'], 'find' => '', 'value' => '{member.passport_expiry|gap:Expiry date}'],
                ['target' => $ids['phone'], 'find' => '', 'value' => '{member.phone|default:-}'],
                ['target' => $ids['dots'], 'find' => '…………………', 'value' => '{today|english_date}'],
                ['target' => $ids['date'], 'find' => '', 'value' => ' {today|date:d/m/Y}'],
            ],
        ];
    }

    public function test_a_form_is_outlined_with_its_red_fields_blocks_and_empty_cells(): void
    {
        $form = WordForm::open($this->form());
        $ids = $this->ids($form);
        $this->assertCount(2, $ids['copies']);
        $this->assertStringContainsString('# Header', $ids['outline']);
        $this->assertCount(6, $form->fields()); // header, company, and name + expiry in each copy
        $this->assertSame('OLD CO SDN. BHD.', $form->fields()[$ids['company']]);
    }

    public function test_a_plan_must_give_every_red_field_a_value_and_use_real_ids(): void
    {
        $form = WordForm::open($this->form());
        $ids = $this->ids($form);
        $plan = $this->plan($ids);
        $form->check($plan);

        $without = $plan;
        array_shift($without['edits']);
        try {
            $form->check($without);
            $this->fail('A red field without a value was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("red fields with no value (give each one a value, or remove its block): {$ids['company']}", $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $form->check([...$plan, 'edits' => [...$plan['edits'], ['target' => 'P99999', 'find' => '', 'value' => 'x']]]);
    }

    public function test_a_form_is_filled_in_place_keeping_its_formatting(): void
    {
        $form = WordForm::open($this->form());
        $gaps = $form->fill($this->plan($this->ids($form)), $this->data());
        $out = Storage::disk('local')->path('filled.docx');
        $form->save($out);
        $this->assertSame(['Expiry date'], $gaps);

        $zip = new \ZipArchive;
        $zip->open($out);
        $xml = $zip->getFromName('word/document.xml');
        $header = implode('', array_map(fn ($i) => str_contains($zip->getNameIndex($i), 'header') ? $zip->getFromIndex($i) : '', range(0, $zip->numFiles - 1)));
        $zip->close();
        $text = strip_tags(str_replace('</w:p>', "\n", $xml));

        // The example values are gone; each member has their own copy; the second example copy was removed.
        foreach (['OLD CO', 'OLD MEMBER'] as $old) {
            $this->assertStringNotContainsString($old, $text);
        }
        $this->assertSame(2, substr_count($text, 'SHAREHOLDER INFORMATION'));
        $this->assertStringContainsString('Company: CONTOH TEST SDN. BHD.', $text);
        $this->assertMatchesRegularExpression('/ALI BIN TEST.*JOHN TEST/s', $text);
        $this->assertStringContainsString('[Expiry date]', $text);
        $this->assertMatchesRegularExpression('/012-1111111.*Phone No\s*-/s', $text);
        $this->assertStringContainsString('Information as at 16th October 2026 is as per Annexure B.', $text);
        $this->assertStringContainsString('Date : 16/10/2026', $text);
        $this->assertStringContainsString('202001000001 (100001-A)', $header);

        // Filled text is black and keeps the field's own type; a gap is highlighted; our marks are gone.
        $this->assertMatchesRegularExpression('/<w:rFonts w:ascii="Verdana"[^>]*\/>.*?<w:color w:val="000000"\/>.*?<w:t[^>]*>CONTOH TEST SDN\. BHD\.</s', $xml);
        $this->assertDoesNotMatchRegularExpression('/w:val="(FF|EE)0000"/', $xml.$header);
        $this->assertStringContainsString('<w:highlight w:val="yellow"/>', $xml);
        $this->assertStringNotContainsString('officeai', $xml.$header);
        $dom = new \DOMDocument;
        $this->assertTrue($dom->loadXML($xml));
    }

    public function test_values_and_filters(): void
    {
        $context = ['n' => 1234567, 'z' => 0, 'd' => '13/10/2026', 'today' => '2026-10-13', 'none' => null];
        $this->assertSame('1,234,567', FormValue::render('{n|number}', $context)['text']);
        $this->assertSame('1,234,567.00', FormValue::render('{n|money}', $context)['text']);
        $this->assertSame('-', FormValue::render('{z|number|default:-}', $context)['text']);
        // Amounts in words, as the office writes them.
        $words = fn ($v) => FormValue::render('{v|words}', ['v' => $v])['text'];
        $this->assertSame('One Million, Six Hundred And Seventy-Four Thousand, One Hundred And Forty', $words('1,674,140.00'));
        $this->assertSame('Fifty Thousand', $words('50000'));
        $this->assertSame('One Hundred And Three Thousand, Three Hundred And Ninety-Three And Sen Sixty-Four', $words('103393.64'));
        $this->assertSame('', $words('0'));
        // A zero is left empty (a row with no shares stays blank), unless a default says otherwise.
        $this->assertSame(['', ''], [FormValue::render('{z|number}', $context)['text'], FormValue::render('{z|money}', $context)['text']]);
        $this->assertSame('0.00', FormValue::render('{z|money|default:0.00}', $context)['text']);
        $this->assertSame('13hb Oktober 2026', FormValue::render('{today|malay_date}', $context)['text']);
        $this->assertSame('13th October 2026', FormValue::render('{d|english_date}', $context)['text']);
        $this->assertSame('13.10.2026', FormValue::render('{d|date:d.m.Y}', $context)['text']);
        $this->assertSame(['text' => '[None]', 'gap' => 'None'], FormValue::render('Expiry: {none}', $context));
        $this->assertSame('Fixed', FormValue::render('Fixed', $context)['text']);
    }

    private function company(array $attributes = []): Company
    {
        return Company::create([
            'name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'registration_no' => '100001-A', 'ref_no' => 'A001',
            'in_listing' => true, 'type_of_shares' => 'Ordinary', 'details_of_shares' => 'Cash/ Otherwise',
            'listing_row' => ['Company Name' => 'CONTOH TEST SDN. BHD.', 'Type Of Shares' => 'Ordinary', 'Details Of Shares' => 'Cash/ Otherwise', 'Tax File No' => '0000000000'],
            'record_read_at' => now()->subDay(),
            'comsec_record' => [
                'secretaries' => [['listed' => ['Name' => 'TAN DUMMY'], 'details' => ['txtName' => ['value' => 'TAN DUMMY'],
                    'txtICNo0' => ['value' => '700101'], 'txtICNo1' => ['value' => '12'], 'txtICNo2' => ['value' => '0003']]]],
                'directors' => [],
                'members' => [
                    // One person, two share events: an allotment in cash and one otherwise than cash.
                    ['listed' => ['Name' => 'ALI BIN TEST', 'Share Category' => 'Ordinary', 'Total Share' => '60,000', 'Share(C)' => '60,000', 'Share(O)' => '0', 'Con Amt' => '60,000.00'],
                        'details' => ['txtName' => ['value' => 'ALI BIN TEST'], 'txtICNo0' => ['value' => '700101'], 'txtICNo1' => ['value' => '12'], 'txtICNo2' => ['value' => '0001'],
                            'cbIsMale' => ['value' => 'Male'], 'cbRace' => ['value' => 'Malay'], 'dtDateOfBirth' => ['value' => '1/1/1970'],
                            'txtAddress' => ['value' => "No. 2, Jalan Contoh,\nTaman Test,"], 'txtPostCode' => ['value' => '88000'], 'txtTown' => ['value' => 'Kota Kinabalu'], 'cbState' => ['value' => 'Sabah']]],
                    ['listed' => ['Name' => 'ALI BIN TEST', 'Share Category' => 'Ordinary', 'Total Share' => '40,000', 'Share(C)' => '0', 'Share(O)' => '40,000', 'Con Amt' => '40,000.00'],
                        'details' => ['txtName' => ['value' => 'ALI BIN TEST'], 'txtICNo0' => ['value' => '700101'], 'txtICNo1' => ['value' => '12'], 'txtICNo2' => ['value' => '0001']]],
                    ['listed' => ['Name' => 'JOHN TEST', 'Share Category' => 'Ordinary', 'Total Share' => '10,000', 'Share(C)' => '10,000', 'Share(O)' => '0', 'Con Amt' => '10,000.00'],
                        'details' => ['txtName' => ['value' => 'JOHN TEST'], 'txtPassportNo' => ['value' => 'X0000000']]],
                ],
            ],
            ...$attributes,
        ]);
    }

    public function test_form_data_adds_up_each_members_shares(): void
    {
        $data = FormData::for($this->company());
        $this->assertCount(2, $data['members']);
        [$ali, $john] = $data['members'];
        $this->assertSame(['MyKad', '700101-12-0001', '-', '01/01/1970'], [$ali['id_type'], $ali['id_no'], $ali['passport_expiry'], $ali['date_of_birth']]);
        $this->assertSame('No. 2, Jalan Contoh, Taman Test, 88000 Kota Kinabalu, Sabah.', $ali['address']);
        $this->assertEquals(['units' => 60000, 'amount' => 60000], $ali['shares']['ordinary']['cash']);
        $this->assertEquals(['units' => 40000, 'amount' => 40000], $ali['shares']['ordinary']['otherwise']);
        $this->assertSame(['Passport', 'X0000000', null], [$john['id_type'], $john['id_no'], $john['passport_expiry']]);
        $this->assertEquals(110000, $data['share_capital']['ordinary']['total']['units']);
        $this->assertSame('700101-12-0003', $data['secretary']['nric']);
        $this->assertSame('202001000001 (100001-A)', $data['company']['registration']);
        $this->assertSame('0000000000', $data['listing']['Tax File No']);
        $this->assertNull(FormData::for($this->company(['name' => 'X', 'new_registration_no' => '202001000002', 'comsec_record' => null])));
    }

    public function test_companies_are_chosen_by_master_listing_columns(): void
    {
        $this->company();
        $this->company(['name' => 'CASH ONLY SDN. BHD.', 'new_registration_no' => '202001000002', 'details_of_shares' => 'Cash']);
        $this->company(['name' => 'GONE SDN. BHD.', 'new_registration_no' => '202001000003', 'in_listing' => false]);

        $result = FormCompanies::select([['column' => 'Type Of Shares', 'value' => 'ordinary'], ['column' => 'Details Of Shares', 'value' => 'Cash / Otherwise']]);
        $this->assertSame(['CONTOH TEST SDN. BHD.'], $result['companies']);
        $this->assertSame(2, $result['of_active']);
        $this->assertEqualsCanonicalizing(['Cash/ Otherwise' => 1, 'Cash' => 1], $result['values']['Details Of Shares']);
    }

    /** A Word attachment in the mock chat holding the invented form. */
    private function attachment(Conversation $conversation): Attachment
    {
        $path = "attachments/{$conversation->id}/form.docx";
        Storage::disk('local')->put($path, file_get_contents($this->form()));
        $message = $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'fill this', 'processed_at' => now()]);

        return $message->attachments()->create(['original_name' => 'Notice.docx', 'media_type' => Attachment::WORD_TYPES['docx'], 'size' => 1, 'path' => $path]);
    }

    public function test_a_run_fills_the_forms_and_sends_them_in_one_message(): void
    {
        Queue::fake();
        $this->company();
        $other = $this->company(['name' => 'UNREAD SDN. BHD.', 'new_registration_no' => '202001000004', 'comsec_record' => null, 'record_read_at' => null]);
        $conversation = Conversation::mock();
        $attachment = $this->attachment($conversation);
        $plan = $this->plan($this->ids(WordForm::open(Storage::disk('local')->path($attachment->path))));

        $bad = FormCompanies::start($conversation, ['title' => 'T', 'forms' => [['attachment_id' => $attachment->id, 'file_name' => 'Notice', 'edits' => [], 'repeat' => [], 'remove' => []]],
            'companies' => [], 'filters' => []]);
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('red fields with no value', $bad['error']['reason']);

        $started = FormCompanies::start($conversation, ['title' => 'PD 11 notice', 'forms' => [['attachment_id' => $attachment->id, 'file_name' => 'Notice PD 11', ...$plan]],
            'companies' => [], 'filters' => [['column' => 'Type Of Shares', 'value' => 'Ordinary']]]);
        $this->assertTrue($started['ok']);
        $this->assertSame([2, 1], [$started['companies'], $started['to_read']]);
        Queue::assertPushed(ProcessFormRun::class, fn ($job) => $job->queue === 'forms');

        // First pass: one company filled, the other's full record queued and the run looked at again later.
        $word = new class extends WordConverter
        {
            public function toPdf(array $files): array
            {
                foreach ($files as $pdf) {
                    app(PdfRenderer::class)->render(['title' => 'x', 'blocks' => [['kind' => 'paragraph', 'text' => 'Form.', 'rows' => []]]], $pdf);
                }

                return array_map(fn () => true, $files);
            }
        };
        $this->app->instance(WordConverter::class, $word);
        (new ProcessFormRun($started['run_id']))->handle($word, app(DocumentWriter::class));
        $this->assertSame(1, WorkerJob::where('type', 'comsec.lookup')->where('company_id', $other->id)->count());
        $this->assertSame(FormRun::RUNNING, FormRun::find($started['run_id'])->status);
        $this->assertSame(0, Document::count());
        // Staff are told once that a company is waiting for ComSec to be read, and what to do.
        $this->assertSame(1, $conversation->messages()->where('body', 'like', '%1 company is waiting for ComSec to be read%')->count());

        // The read never comes: at the deadline the run reports it and sends what it has.
        FormRun::find($started['run_id'])->update(['deadline_at' => now()->subMinute()]);
        WorkerJob::query()->update(['status' => WorkerJob::QUEUED]);
        (new ProcessFormRun($started['run_id']))->handle($word, app(DocumentWriter::class));

        $document = Document::sole();
        $this->assertSame('Notice PD 11 - CONTOH TEST SDN. BHD', $document->file_name);
        $this->assertSame(['Expiry date'], $document->unresolved);
        $this->assertTrue($document->spec['filled']);
        $said = $conversation->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->pluck('body')->implode("\n");
        $this->assertStringContainsString('*PD 11 notice*: filled for 1 company.', $said);
        $this->assertStringContainsString('Expiry date (CONTOH TEST SDN. BHD.)', $said);
        $this->assertStringContainsString('UNREAD SDN. BHD.: its ComSec record was not read in time', $said);
        $this->assertSame(FormRun::DONE, FormRun::find($started['run_id'])->status);
    }

    public function test_complete_forms_and_forms_with_gaps_come_in_two_sets(): void
    {
        $done = $this->company();
        $gappy = $this->company(['name' => 'GAPPY TEST SDN. BHD.', 'new_registration_no' => '202001000005']);
        $conversation = Conversation::mock();
        $disk = Storage::disk('local');
        $results = [];
        foreach ([[$done, []], [$gappy, ['Phone']]] as [$company, $gaps]) {
            $docx = "documents/{$conversation->id}/forms/1/{$company->id}/0 Notice.docx";
            $disk->put($docx, file_get_contents($this->form()));
            $results[(string) $company->id] = ['files' => [['form' => 0, 'name' => "Notice - {$company->name}", 'docx' => $docx, 'gaps' => $gaps]]];
        }
        $run = FormRun::create(['conversation_id' => $conversation->id, 'title' => 'PD 11', 'forms' => [], 'company_ids' => [$done->id, $gappy->id],
            'results' => $results, 'status' => FormRun::RUNNING, 'deadline_at' => now()->addDay()]);
        $word = new class extends WordConverter
        {
            public function toPdf(array $files): array
            {
                foreach ($files as $pdf) {
                    app(PdfRenderer::class)->render(['title' => 'x', 'blocks' => [['kind' => 'paragraph', 'text' => 'Form.', 'rows' => []]]], $pdf);
                }

                return array_map(fn () => true, $files);
            }
        };

        (new ProcessFormRun($run->id))->handle($word, app(DocumentWriter::class));

        $bundles = DocumentBundle::orderBy('id')->get();
        $this->assertSame(['PD 11 - complete - CONTOH TEST SDN. BHD.', 'PD 11 - needs details - GAPPY TEST SDN. BHD.'], $bundles->pluck('title')->all());
        $this->assertSame(['CONTOH TEST SDN. BHD.'], $bundles[0]->documents->pluck('spec.company')->all());
        $this->assertSame(['GAPPY TEST SDN. BHD.'], $bundles[1]->documents->pluck('spec.company')->all());
        $said = $conversation->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->pluck('body')->implode('
');
        $this->assertStringContainsString('*PD 11 - complete - CONTOH TEST SDN. BHD.* (1 forms for 1 company, nothing left to fill', $said);
        $this->assertStringContainsString('*PD 11 - needs details - GAPPY TEST SDN. BHD.* (1 forms for 1 company, with highlighted details to fill by hand', $said);
    }

    public function test_a_run_is_saved_as_a_form_and_filled_again_by_name_in_another_chat(): void
    {
        Queue::fake();
        $this->company();
        $drive = storage_path('framework/testing/drive-'.uniqid());
        config(['documents.company_folders' => $drive.'/Companies']);
        $first = Conversation::mock();
        $attachment = $this->attachment($first);
        $plan = $this->plan($this->ids(WordForm::open(Storage::disk('local')->path($attachment->path))));
        $started = FormCompanies::start($first, ['title' => 'PD 11 2026', 'forms' => [['attachment_id' => $attachment->id, 'file_name' => 'Notice PD 11', ...$plan]],
            'companies' => [], 'filters' => [['column' => 'Type Of Shares', 'value' => 'Ordinary']]]);

        // Saved under the name staff use; only a run of the same chat.
        $other = Conversation::create(['channel' => 'whatsapp', 'participant' => '60123456789']);
        $this->assertFalse(FormTemplates::save($other, 'PD 11', $started['run_id'])['ok']);
        $saved = FormTemplates::save($first, 'PD 11', $started['run_id']);
        $this->assertSame([true, 'PD 11', false, ['Notice PD 11']], [$saved['ok'], $saved['saved'], $saved['replaced'], $saved['forms']]);
        $template = FormTemplate::sole();
        Storage::disk('local')->assertExists($template->forms[0]['template']);
        $this->assertSame($plan['edits'], $template->forms[0]['plan']['edits']);
        // A copy for staff in Google Drive, beside Companies.
        $this->assertFileExists($drive.'/Templates/PD 11/Notice PD 11.docx');
        $this->assertSame(['PD 11'], array_column(FormTemplates::list()['saved'], 'name'));

        // Another chat, nothing sent: filled by name with the same plan.
        $again = FormCompanies::start($other, ['title' => '', 'template' => 'pd11', 'forms' => [], 'companies' => [], 'filters' => [['column' => 'Type Of Shares', 'value' => 'Ordinary']]]);
        $this->assertSame([true, 'PD 11', 1], [$again['ok'], $again['saved_form'], $again['companies']]);
        $run = FormRun::find($again['run_id']);
        $this->assertSame(['PD 11 2026', $template->forms[0]['template']], [$run->title, $run->forms[0]['template']]);
        $this->assertSame(1, $template->fresh()->used);
        $this->assertSame('not_found', FormCompanies::start($other, ['title' => '', 'template' => 'Form 49', 'forms' => [], 'companies' => [], 'filters' => []])['error']['kind']);

        // Saving the name again replaces it; the old files stay beside it.
        $this->assertTrue(FormTemplates::save($first, 'PD 11', $started['run_id'])['replaced']);
        $this->assertSame(1, FormTemplate::count());
        $this->assertNotEmpty(Storage::disk('local')->directories('form-templates'));
        File::deleteDirectory($drive);
    }

    public function test_a_value_in_tildes_is_struck_through(): void
    {
        $form = WordForm::open($this->form());
        preg_match('/\[(P\d+)\] NOTICE TO UPDATE SHARES/', $form->outline(), $m);
        $plan = $this->plan($this->ids($form));
        $plan['edits'][] = ['target' => $m[1], 'find' => 'SHARES', 'value' => '~~SHARES~~'];
        $form->fill($plan, $this->data());
        $out = Storage::disk('local')->path('struck.docx');
        $form->save($out);
        $zip = new \ZipArchive;
        $zip->open($out);
        $document = $zip->getFromName('word/document.xml');
        $zip->close();
        // The text stays, struck through; tildes never reach the form.
        $this->assertMatchesRegularExpression('#<w:r>(?:(?!</w:r>).)*<w:strike/>(?:(?!</w:r>).)*<w:t[^>]*>SHARES</w:t></w:r>#s', $document);
        $this->assertStringNotContainsString('~~', $document);
    }

    public function test_the_big_form_tools_are_not_strict(): void
    {
        // Strict, they made the API's compiled grammar too large and every request was refused
        // (400 "The compiled grammar is too large").
        $tools = collect(Assistant::tools())->keyBy('name');
        $this->assertFalse($tools['fill_form']['strict']);
        $this->assertFalse($tools['select_companies']['strict']);
        $this->assertLessThanOrEqual(7, $tools->where('strict', true)->count());
    }

    public function test_loose_fill_form_input_is_refused_cleanly(): void
    {
        $conversation = Conversation::mock();
        $result = FormCompanies::start($conversation, ['forms' => ['not a form', ['edits' => 'x']], 'companies' => 'nobody', 'filters' => [['column' => 'x']]]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('attachment ? is not a Word file sent in this chat', $result['error']['reason']);
    }

    public function test_word_files_can_be_sent_in_the_chat(): void
    {
        Queue::fake();
        $docx = new UploadedFile($this->form(), 'Notice PD 11.docx', null, null, true);
        $this->postJson('/chat/messages', ['body' => 'fill this', 'files' => [$docx]])->assertOk();
        $this->assertSame(Attachment::WORD_TYPES['docx'], Attachment::sole()->media_type);

        $notWord = UploadedFile::fake()->createWithContent('fake.docx', 'just text');
        $this->postJson('/chat/messages', ['body' => 'x', 'files' => [$notWord]])->assertStatus(422);
    }

    public function test_a_run_copies_comsecs_database_again_when_the_copy_is_old(): void
    {
        // ComSec's database is set up but the copy is old (none here): the run makes a new copy
        // itself and does not count on the worker to read ComSec's screens.
        $mirror = $this->mock(ComsecMirror::class);
        $mirror->shouldReceive('configured')->andReturn(true);
        $mirror->shouldReceive('freshen')->once()->with(36 * 3600, 'forms');

        $this->assertTrue(FormData::willCopy($mirror));
        $this->assertNull(FormData::freshenCopy($mirror));

        // If the copy cannot be made (the server PC is off), staff are told why.
        $off = $this->mock(ComsecMirror::class);
        $off->shouldReceive('configured')->andReturn(true);
        $off->shouldReceive('freshen')->andThrow(new RuntimeException('no connection'));
        $this->assertStringContainsString('could not be copied', FormData::freshenCopy($off));
    }

    public function test_a_run_shows_its_progress_and_says_when_it_stops(): void
    {
        $company = $this->company();
        $conversation = Conversation::mock();
        $run = FormRun::create(['conversation_id' => $conversation->id, 'title' => 'PD 11', 'forms' => [], 'company_ids' => [$company->id],
            'results' => [(string) $company->id => ['files' => []]], 'status' => FormRun::RUNNING, 'deadline_at' => now()->addDay()]);

        // Not started yet: in the queue, nothing done.
        $this->assertSame(['Waiting for its turn in the forms queue', 0, false], array_values(array_intersect_key($run->progress(), array_flip(['step', 'percent', 'stalled']))));

        // Half the PDFs made: the step in words and a percentage, for the chat's bar, the dashboard and the assistant.
        $run->note('pdf', 5, 10);
        $progress = $run->progress();
        $this->assertSame(['Word is making the PDFs: 5 of 10 forms', 63, 1, 1], [$progress['step'], $progress['percent'], $progress['companies'], $progress['filled']]);
        $this->assertSame('PD 11', $this->getJson('/chat/messages')->assertOk()->json('runs.0.title'));
        $this->assertSame(63, (new OfficeRecords)->search(null, null, null)['form_runs'][0]['percent']);
        $this->get('/dashboard')->assertOk()->assertSee('Word is making the PDFs: 5 of 10 forms');

        // No step noted for a while: it has probably stopped, and staff are shown that.
        $this->travel(FormRun::STALLED_MINUTES + 1)->minutes();
        $this->assertTrue($run->progress()['stalled']);
        $this->get('/dashboard')->assertSee('it may have stopped');
        $this->travelBack();

        // A run that fails tells the chat, once, and is no longer shown as running.
        (new ProcessFormRun($run->id))->failed(new RuntimeException('Word is not installed'));
        (new ProcessFormRun($run->id))->failed(new RuntimeException('again'));
        $this->assertSame(FormRun::FAILED, $run->fresh()->status);
        $this->assertSame(1, $conversation->messages()->where('body', 'like', '%*PD 11* stopped with an error at this step: Word is making the PDFs%')->count());
        $this->assertSame([], $this->getJson('/chat/messages')->json('runs'));
        $this->assertSame('failed', (new OfficeRecords)->search(null, null, null)['form_runs'][0]['status']);
    }
}
