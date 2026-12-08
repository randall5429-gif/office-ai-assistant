<?php

namespace Tests\Feature;

use App\Documents\CompanyFolders;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A folder per company in Google Drive (D-035). All data invented. */
class CompanyFoldersTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/folders-'.uniqid());
        config(['documents.company_folders' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function company(array $extra = []): Company
    {
        return Company::create(['name' => 'CONTOH TEST SDN. BHD.', 'ref_no' => 'A001', 'new_registration_no' => '202001000001',
            'registration_no' => '100001-A', 'in_listing' => true, ...$extra]);
    }

    public function test_every_company_gets_its_folder_with_the_stages_and_tabs(): void
    {
        $this->company();
        $this->company(['name' => 'KEDUA: TEST/SDN. BHD.', 'ref_no' => 'K-B002', 'new_registration_no' => '202001000002']);

        $this->artisan('folders:make')->assertSuccessful();

        $folder = $this->root.'/A001 CONTOH TEST SDN. BHD. (202001000001)';
        $this->assertDirectoryExists($folder.'/1 Drafted');
        $this->assertDirectoryExists($folder.'/2 Signed');
        $this->assertDirectoryExists($folder.'/3 Final/C - Director resolution');
        $this->assertCount(11, File::directories($folder.'/3 Final'));
        // Characters Windows does not allow become dashes.
        $this->assertDirectoryExists($this->root.'/K-B002 KEDUA- TEST-SDN. BHD. (202001000002)');
        // Again: nothing new.
        $this->assertSame(0, app(CompanyFolders::class)->ensureAll());
    }

    public function test_a_renamed_company_keeps_its_folder(): void
    {
        $company = $this->company();
        (new CompanyFolders)->ensureAll();
        File::put($this->root.'/A001 CONTOH TEST SDN. BHD. (202001000001)/2 Signed/kept.pdf', 'x');

        $company->update(['name' => 'BARU TEST SDN. BHD.']);
        (new CompanyFolders)->ensureAll();

        $this->assertFileExists($this->root.'/A001 BARU TEST SDN. BHD. (202001000001)/2 Signed/kept.pdf');
        $this->assertDirectoryDoesNotExist($this->root.'/A001 CONTOH TEST SDN. BHD. (202001000001)');
    }

    public function test_final_copies_are_saved_into_drafted_per_matter_and_copy(): void
    {
        $company = $this->company();
        $conversation = Conversation::mock();
        $disk = Storage::disk('local');
        $docs = [];
        foreach (['Secretary File', "Client's Copy"] as $copy) {
            $disk->put("documents/t/{$copy}.pdf", 'pdf');
            $disk->put("documents/t/{$copy}.docx", 'docx');
            $docs[] = Document::create(['conversation_id' => $conversation->id, 'title' => 'Directors\' Resolution', 'file_name' => "DR ({$copy})",
                'spec' => ['company' => 'Contoh Test Sdn. Bhd.', 'set' => 'Transfer of shares', 'final' => true, 'copy' => $copy],
                'unresolved' => [], 'docx_path' => "documents/t/{$copy}.docx", 'pdf_path' => "documents/t/{$copy}.pdf"]);
        }
        $this->travelTo(now()->setDate(2026, 10, 28)->setTime(10, 0));

        $this->assertSame($company->id, CompanyFolders::companyFor($docs[0])->id);
        $where = (new CompanyFolders)->saveDrafted($company, 'Transfer of shares', $docs);

        $this->assertSame('A001 CONTOH TEST SDN. BHD. (202001000001)'.DIRECTORY_SEPARATOR.'1 Drafted'.DIRECTORY_SEPARATOR.'2026-10-28 Transfer of shares', $where);
        $matter = $this->root.'/'.str_replace(DIRECTORY_SEPARATOR, '/', $where);
        $this->assertFileExists($matter.'/Secretary File/Secretary File.pdf');
        $this->assertFileExists($matter."/Client's Copy/Client's Copy.docx");
        // A company the office does not have is not filed.
        $docs[0]->update(['spec' => ['company' => 'TIADA TEST SDN. BHD.']]);
        $this->assertNull(CompanyFolders::companyFor($docs[0]->fresh()));
    }

    public function test_nothing_is_filed_when_no_folder_is_set(): void
    {
        config(['documents.company_folders' => null]);
        $this->assertNull((new CompanyFolders)->ensure($this->company()));
        $this->artisan('folders:make')->assertFailed();
    }
}
