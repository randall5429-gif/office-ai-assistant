<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\Precedents;
use App\Companies\CompanyRecords;
use App\Documents\DocumentWriter;
use App\Models\Company;
use App\Models\Secretary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The office's precedents (resources/precedents) and how the assistant finds them. */
class PrecedentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_precedent_has_a_title_a_summary_and_its_parts(): void
    {
        $list = (new Precedents)->find(null);
        $this->assertTrue($list['ok']);
        $this->assertGreaterThanOrEqual(25, count($list['matters']));
        foreach ($list['matters'] as $matter) {
            $this->assertNotSame('', $matter['summary'], $matter['name']);
            $found = (new Precedents)->find($matter['name']);
            $this->assertStringContainsString('## The set', $found['precedent'], $matter['name']);
            $this->assertStringContainsString('## What you need', $found['precedent'], $matter['name']);
            $this->assertStringContainsString('Be flexible', $found['house_style']);
        }
    }

    public function test_staff_wording_finds_the_matter(): void
    {
        $p = new Precedents;
        foreach ([
            'maju sell car to a person, do reso' => 'disposal-of-motor-vehicle',
            'close bank account' => 'closure-of-bank-account',
            'open bank account with maybank' => 'opening-of-bank-account',
            'transfer shares to his son' => 'transfer-of-shares',
            'new director' => 'appointment-of-director',
            'take over as company secretary' => 'change-of-secretary',
            'resignation as company secretary' => 'change-of-secretary',
            'director resign' => 'resignation-of-director',
            'change secretary' => 'change-of-secretary',
            'declare interim dividend' => 'dividend',
            'strike off the company' => 'strike-off',
            'audited accounts circulation' => 'adoption-of-accounts',
            'change business address' => 'change-of-business-address',
            'purchase of vehicle' => 'purchase-of-motor-vehicle',
            'buy lorry' => 'purchase-of-motor-vehicle',
            'hire purchase of an excavator' => 'hire-purchase',
        ] as $words => $matter) {
            $this->assertSame($matter, $p->find($words)['name'] ?? null, $words);
        }
        $none = $p->find('weather forecast');
        $this->assertFalse($none['ok']);
        $this->assertNotEmpty($none['matters']);
    }

    public function test_the_office_check_lists_are_found(): void
    {
        $p = new Precedents;
        $text = $p->find('office-checklists')['precedent'];
        $this->assertStringContainsString('Letter of undertaking from the Bank', $text);
        $this->assertStringContainsString('**Without hire purchase (paid in full):**', $text);
        $this->assertSame('office-checklists', $p->find('check list')['name']);
        // The matter's own precedent is still what staff's words for the matter find.
        $this->assertSame('hire-purchase', $p->find('hire purchase of a lorry')['name']);
    }

    public function test_the_precedents_have_no_known_grammar_slips(): void
    {
        foreach (glob(resource_path('precedents').'/*.md') as $file) {
            $this->assertDoesNotMatchRegularExpression('/may required|be hereby unanimously agreed|any one of directors/', file_get_contents($file), basename($file));
        }
    }

    public function test_no_client_details_in_the_precedents(): void
    {
        foreach (glob(resource_path('precedents').'/*.md') as $file) {
            $text = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\b\d{6}-\d{2}-\d{4}\b/', $text, basename($file).' has an IC number');
            $this->assertDoesNotMatchRegularExpression('/\bMIA ?\d{3,}/', $text, basename($file).' has an MIA number');
            $this->assertDoesNotMatchRegularExpression('/\b(19|20)\d{10}\b/', $text, basename($file).' has a registration number');
        }
    }

    public function test_the_letters_page_lists_every_matter(): void
    {
        $catalogue = (new Precedents)->catalogue();
        $transfer = collect($catalogue)->firstWhere('name', 'transfer-of-shares');
        $this->assertTrue(collect($transfer['documents'])->contains(fn ($d) => $d['drafted'] && str_contains($d['text'], 'Directors')));
        $this->assertTrue(collect($transfer['documents'])->contains(fn ($d) => ! $d['drafted'] && str_contains($d['text'], 'Section 105')));
        $this->assertNotEmpty($transfer['needs']);

        $page = $this->get('/dashboard/letters')->assertOk()->assertSee('Letters the assistant can draft');
        foreach ($catalogue as $matter) {
            $page->assertSee($matter['title']);
        }
        $page->assertSee('form, not yet');
        $this->get('/dashboard')->assertSee('/dashboard/letters', false);
    }

    public function test_the_tool_is_offered_and_strict(): void
    {
        $tool = collect(Assistant::tools())->firstWhere('name', 'precedent');
        $this->assertTrue($tool['strict']);
        $this->assertSame(['name'], $tool['inputSchema']['required']);
    }

    public function test_secretary_numbers_are_kept_and_shown_to_the_assistant(): void
    {
        $secretary = Secretary::create(['name' => 'TAN DUMMY']);
        $this->post("/dashboard/secretaries/{$secretary->id}", ['email' => 'tan@example.test', 'mia_no' => 'MIA 00000', 'practising_certificate_no' => 'PC-TEST'])
            ->assertRedirect();
        $this->assertSame('PC-TEST', $secretary->fresh()->practising_certificate_no);
        $company = Company::create(['name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'secretary_name' => 'TAN DUMMY', 'in_listing' => true]);
        $this->assertSame(['name' => 'TAN DUMMY', 'mia_no' => 'MIA 00000', 'practising_certificate_no' => 'PC-TEST'], CompanyRecords::stored($company)['secretary']);
        $this->get('/dashboard/secretaries')->assertOk()->assertSee('Practising cert. no.');
    }

    /** The API rejects an enum whose values do not match the declared type. */
    public function test_every_tool_enum_matches_its_type(): void
    {
        $check = function (array $schema, string $where) use (&$check) {
            if (isset($schema['enum'])) {
                $this->assertIsString($schema['type'] ?? null, "{$where}: an enum needs one plain type");
                foreach ($schema['enum'] as $value) {
                    $this->assertSame($schema['type'], get_debug_type($value) === 'int' ? 'integer' : get_debug_type($value), "{$where}: ".json_encode($value));
                }
            }
            foreach ($schema['properties'] ?? [] as $name => $property) {
                $check($property, "{$where}.{$name}");
            }
            if (isset($schema['items'])) {
                $check($schema['items'], "{$where}[]");
            }
        };
        foreach (Assistant::tools() as $tool) {
            $check($tool['inputSchema'], $tool['name']);
        }
    }

    public function test_the_menu_numbers_every_event_and_an_event_has_its_procedure(): void
    {
        $p = new Precedents;
        $menu = $p->find('menu');
        $this->assertTrue($menu['ok']);
        $this->assertSame(range(1, count($menu['menu'])), array_column($menu['menu'], 'no'));
        // Every precedent is on the menu except the memo and the check lists, and each is in one of the office's groups.
        $names = array_column($menu['menu'], 'name');
        $this->assertContains('change-of-secretary', $names);
        $this->assertNotContains('documents-receipt-memo', $names);
        $this->assertNotContains('office-checklists', $names);
        $this->assertSame(count(glob(resource_path('precedents').'/[!_]*.md')) - 2, count($names));
        $this->assertNotContains('Other', array_column($menu['menu'], 'group'));
        $this->assertNotEmpty($menu['steps']);

        // An event's procedure: its scenarios, the documents in order, what is needed and the steps.
        $sop = $p->find('take over as company secretary')['sop'];
        $this->assertSame(['Take over as company secretary', 'Resignation as company secretary', "A change between the firm's own secretaries"], array_column($sop['scenarios'], 'name'));
        $this->assertCount(9, $sop['documents']);
        $this->assertStringStartsWith('Memo output', $sop['documents'][0]);
        $this->assertNotEmpty($sop['needs']);
        $this->assertSame(Precedents::STEPS, $sop['steps']);
        // An event with one scenario lists none.
        $this->assertSame([], $p->find('dividend')['sop']['scenarios']);
    }

    public function test_the_procedure_downloads_as_a_word_file(): void
    {
        $spec = (new Precedents)->sopDocument();
        $this->assertSame([], DocumentWriter::problems($spec + ['file_name' => 'SOP', 'company' => 'Office', 'set' => 'SOP', 'letterhead' => 'none']));

        $response = $this->get('/dashboard/sop');
        $response->assertOk();
        $this->assertStringContainsString('.docx', (string) $response->headers->get('content-disposition'));
    }
}
