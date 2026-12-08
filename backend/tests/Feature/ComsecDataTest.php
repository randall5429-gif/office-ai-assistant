<?php

namespace Tests\Feature;

use App\Assistant\CompanyLookup;
use App\Assistant\DatabaseCompanyLookup;
use App\Companies\PersonalListingImporter;
use App\Comsec\ComsecData;
use App\Comsec\ComsecExporter;
use App\Comsec\ComsecMirror;
use App\Forms\FormData;
use App\Jobs\ImportListingsFromDatabase;
use App\Models\Company;
use App\Models\CompanyPerson;
use App\Models\ListingSync;
use App\Models\Reminder;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use App\Reminders\ReminderRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** ComSec's records in plain terms, from an invented copy of its database (D-032). */
class ComsecDataTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/comsec-'.uniqid());
        config(['comsec.mirror_dir' => $this->dir]);
        (new ComsecMirror($this->exporter()))->refresh('test');
    }

    protected function tearDown(): void
    {
        DB::purge(ComsecMirror::CONNECTION);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Tables shaped as ComSec's (only the columns used), with invented rows. */
    private function exporter(): ComsecExporter
    {
        $t = fn (string $table, array $columns, array $rows, array $keys = []) => ['schema' => 'dbo', 'table' => $table, 'columns' => $columns,
            'types' => array_fill(0, count($columns), 'varchar'), 'keys' => $keys, 'rows' => $rows];
        $person = ['ICNo0', 'ICNo1', 'ICNo2', 'PassportNo', 'OldICNo', 'PassportNoExpiryDate', 'CountryResId', 'DateOfBirth', 'RaceId', 'IsMale', 'Occupation',
            'Address', 'PostCode', 'Town', 'State', 'HPNo0', 'HPNo1', 'TelNo0', 'TelNo1', 'Email'];
        $ali = ['700101', '12', '0001', null, null, null, 131, '1970-01-01 00:00:00', 1, 1, 'Director', "No. 2, Jalan Contoh,\nTaman Test", '88000', 'Kota Kinabalu', 'Sabah', '012', '1111111', null, null, 'ali@example.test'];
        $john = [null, null, null, 'X0000000', null, '2033-09-24 00:00:00', 45, '1980-02-02 00:00:00', 5, 1, 'Business', 'No. 3, Jalan Contoh', '88000', 'Kota Kinabalu', 'Sabah', null, null, '088', '222222', null];
        $tables = [
            $t('Company', ['CompId', 'Name', 'ReferenceNo', 'NewBusRegisterNumber', 'BusRegisterNo0', 'BusRegisterNo1', 'CompanyStatusId', 'DateIncorporate',
                'RegAddress', 'RegPostCode', 'RegTown', 'RegState', 'BusAddress', 'BusPostCode', 'BusTown', 'BusState', 'BookKeptAddress', 'BookKeptPostCode', 'BookKeptTown', 'BookKeptState',
                'FinancialKeptAddress', 'FinancialKeptPostCode', 'FinancialKeptTown', 'FinancialKeptState', 'Email', 'TelNo0', 'TelNo1', 'HPNo0', 'HPNo1', 'ArticleNo', 'MemberArticleNo',
                'LastAccMadeDate', 'NextAccDueDate', 'LastARMadeDate', 'NextARDueDate', 'TaxRefNo0', 'TaxRefNo1', 'EmployerNo0', 'EmployerNo1', 'AuthoriseCapitalOrdinary', 'Remark'], [
                    [10, 'CONTOH TEST SDN. BHD.', 'A001', '202001000001', '100001', 'A', 0, '2020-01-02 00:00:00', "Lot 1, Jalan Contoh,\nTaman Test,", '88000', 'Kota Kinabalu', 'Sabah',
                        null, null, null, null, null, null, null, null, null, null, null, null, 'co@example.test', '088', '000000', null, null, '34', null,
                        '2025-06-30 00:00:00', '2025-12-30 00:00:00', null, null, 'C0000000000', '', null, null, '0', null],
                    [11, 'BARU TEST SDN. BHD.', 'A002', '202601000002', '100002', 'B', 2, '2026-01-02 00:00:00', 'Lot 2, Jalan Contoh', '88000', 'Kota Kinabalu', 'Sabah',
                        null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null,
                        null, null, null, null, null, null, null, null, '0', null],
                    [12, 'KOSONG TEST SDN. BHD.', 'A003', '202601000003', '100003', 'B', 2, '2026-01-02 00:00:00', 'Lot 2, Jalan Contoh', '88000', 'Kota Kinabalu', 'Sabah',
                        null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null,
                        null, null, null, null, null, null, null, null, '0', null],
                    [13, 'CUSTOM TEST SDN. BHD.', 'A004', '202601000004', '100004', 'B', 2, '2026-01-02 00:00:00', 'Lot 2, Jalan Contoh', '88000', 'Kota Kinabalu', 'Sabah',
                        null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null,
                        null, null, null, null, null, null, null, null, '0', null],
                ], ['CompId']),
            $t('CompanyDirector', ['CompId', 'PersonId', 'DirectorName', 'AppointDate', 'IsRRRR', 'RRRRDate', 'IsDeceased', 'IsManDirector', 'IsAltDirector', 'OrderNo', ...$person, 'CountryId'], [
                [10, 1, 'ALI BIN TEST', '2020-01-02 00:00:00', 0, null, 0, 0, 0, 1, ...$ali, 131],
                [10, 3, 'OLD DIRECTOR TEST', '2020-01-02 00:00:00', 1, '2024-05-01 00:00:00', 0, 0, 0, 2, '600101', '12', '0003', null, null, null, 131, null, 2, 0, '', '', '', '', '', null, null, null, null, null, 131],
            ]),
            $t('CompanySecretary', ['CompId', 'PersonId', 'SecretaryName', 'AppointDate', 'IsRR', 'RRDate', 'OrderNo', 'SecretaryLicenseNo', 'SecretaryCertificateNo', 'FirmName', ...$person, 'CountryId'], [
                [10, 9, 'TAN DUMMY', '2020-01-02 00:00:00', 0, null, 1, 'MIA00000', '202000000000', 'TEST FIRM', '600202', '12', '0009', null, null, null, 131, null, 2, 1, 'Secretary', 'Lot 9, Jalan Firma', '88000', 'Kota Kinabalu', 'Sabah', '019', '0000000', null, null, 'sec@example.test', 131],
            ]),
            // The certificates: one in force has no DateOut.
            $t('CompanyCertificate', ['CompId', 'DateIn', 'CertNo', 'PersonId', 'MemberName', 'DateOut', 'SCatId', 'UnitShareCash', 'UnitShareOtherwise', 'ConsiderAmt', 'IsCompany',
                'NewBusRegisterNumber', 'BusRegisterNo0', 'BusRegisterNo1', 'RepresentBy', 'RCountryId', ...$person, 'UseCustomID', 'CustomID', 'CustomText'], [
                    // Ali: 60,000 in cash and 40,000 otherwise; a 10,000 certificate transferred to John (cancelled: date out).
                    [10, '2020-01-02 00:00:00', 1, 1, 'ALI BIN TEST', null, 2, '60000', '0', '60000', 0, null, null, null, null, 131, ...$ali, 0, null, null],
                    [10, '2021-01-02 00:00:00', 3, 1, 'ALI BIN TEST', null, 2, '0', '40000', '40000', 0, null, null, null, null, 131, ...$ali, 0, null, null],
                    [10, '2020-01-02 00:00:00', 2, 1, 'ALI BIN TEST', '2022-03-01 00:00:00', 2, '10000', '0', '10000', 0, null, null, null, null, 131, ...$ali, 0, null, null],
                    [10, '2022-03-01 00:00:00', 4, 2, 'JOHN TEST', null, 2, '10000', '0', '10000', 0, null, null, null, null, 45, ...$john, 0, null, null],
                    [10, '2022-04-01 00:00:00', 5, 5, 'HOLDING TEST SDN. BHD.', null, 2, '5000', '5000', '10000', 1, '201900000005', '500005', 'X', 'ALI BIN TEST', 131,
                        null, null, null, null, null, null, 131, null, 0, 0, '', 'Lot 5, Jalan Syarikat', '88000', 'Kota Kinabalu', 'Sabah', null, null, null, null, null, 0, null, null],

                    // A company shareholder entered as a person with a custom ID (struck-off company 13).
                    [13, '2022-04-01 00:00:00', 1, 6, 'CUSTOM TEST SDN. BHD.', null, 2, '100', '0', '100', 0, null, null, null, null, 131,
                        null, null, null, null, null, '2011-10-12 00:00:00', 131, '2011-10-12 00:00:00', 0, 0, '', 'Lot 6, Jalan Contoh', '88000', 'Kota Kinabalu', 'Sabah', null, null, null, null, null,
                        1, '201101000006 (900006-U)', 'Company Registration'], ]),
            // The event log keeps the transferred certificate's issuing row without a date out: never read for holdings.
            $t('MemberActivity', ['CompId', 'MemberId', 'MemberName', 'DateOut', 'UnitShareCash', 'SCatId'], [[10, 1, 'ALI BIN TEST', null, '10000', 2]]),
            // A company (struck off) with share capital but no certificate issued.
            $t('CompanyShareInfo', ['CompId', 'SCatId', 'UnitShareCash'], [[10, 2, '100000'], [11, 2, '2']]),
            $t('CompanyAuditor', ['CompId', 'AuditorName', 'IsRR'], [[10, 'AUDIT TEST & CO', 0], [10, 'OLD AUDIT TEST', 1]]),
            $t('CompanyTaxAgent', ['CompId', 'TaxAgentName', 'IsRR'], [[10, 'TAX TEST SDN. BHD.', 0]]),
            $t('CompanyStatus', ['CompanyStatusId', 'CompanyStatusName'], [[0, 'Active'], [2, 'Strike Off']]),
            $t('AGMAct', ['CompId', 'StartDateTime'], [[10, '2024-06-30 10:00:00'], [10, '2025-06-30 10:00:00']]),
            $t('CompanyNatureBusiness', ['CompId', 'OrderId', 'MSICId'], [[10, 2, 7], [10, 1, 8], [10, 3, 9]]),
            $t('MSIC', ['MSICId', 'MSICCode'], [[7, '46900'], [8, '70200'], [9, '-NIL-']]),
            $t('SignLodger', ['CompId', 'PersonId', 'SecretaryName'], [[11, 9, 'TAN DUMMY']]),
            $t('Personal', ['PersonId', 'Name'], [[1, 'ALI BIN TEST'], [2, 'JOHN TEST'], [9, 'TAN DUMMY']]),
            $t('Race', ['RaceId', 'Name'], [[1, 'Malay'], [2, 'Chinese'], [5, 'Foreigner']]),
            $t('Country', ['CountryId', 'Name', 'Adjective'], [[45, 'China (Peoples Republic)', 'Chinese'], [131, 'Malaysia', 'Malaysian']]),
            $t('ShareCategory', ['SCatId', 'Name'], [[1, 'Preference'], [2, 'Ordinary']]),
        ];

        return new class($tables) extends ComsecExporter
        {
            public function __construct(private array $tables) {}

            public function configured(): bool
            {
                return true;
            }

            public function export(string $dir): void
            {
                File::ensureDirectoryExists($dir);
                $manifest = ['server' => 'test', 'database' => 'Secretary', 'finished' => '2026-10-20 10:00:00', 'tables' => []];
                foreach ($this->tables as $t) {
                    file_put_contents("{$dir}/dbo.{$t['table']}.json", json_encode($t));
                    $manifest['tables'][] = ['schema' => 'dbo', 'table' => $t['table'], 'file' => "dbo.{$t['table']}.json", 'rows' => count($t['rows'])];
                }
                file_put_contents("{$dir}/manifest.json", json_encode($manifest));
            }
        };
    }

    private function company(): Company
    {
        return Company::create(['name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'registration_no' => '100001-A', 'ref_no' => 'A001', 'in_listing' => true]);
    }

    public function test_a_company_is_found_by_its_new_or_old_number(): void
    {
        $comsec = ComsecData::current();
        $this->assertSame(10, $comsec->compId($this->company()));
        $this->assertSame(10, $comsec->compId(new Company(['registration_no' => '100001-a'])));
        $this->assertNull($comsec->compId(new Company(['new_registration_no' => '209999999999'])));
    }

    public function test_the_record_in_plain_terms(): void
    {
        $record = ComsecData::current()->record(10);

        $this->assertSame(['CONTOH TEST SDN. BHD.', '202001000001', '100001-A', 'Active', '02/01/2020', 'Lot 1, Jalan Contoh, Taman Test, 88000 Kota Kinabalu, Sabah.', '34', 'C0000000000'],
            array_values(array_intersect_key($record['company'], array_flip(['name', 'new_no', 'old_no', 'status', 'incorporated_on', 'registered_address', 'resolution_basis_director', 'tax_file_no']))));

        [$ali, $old] = $record['directors'];
        $this->assertSame([true, 'MyKad', '700101-12-0001', 'Malay', 'Male', 'Malaysian', '012-1111111'], [$ali['in_office'], $ali['id_type'], $ali['id_no'], $ali['race'], $ali['gender'], $ali['nationality'], $ali['phone']]);
        $this->assertSame([false, '01/05/2024'], [$old['in_office'], $old['left_on']]);
        $this->assertSame(['TAN DUMMY', 'MIA00000', '202000000000', '600202-12-0009'], [$record['secretaries'][0]['name'], $record['secretaries'][0]['licence_no'], $record['secretaries'][0]['practising_certificate_no'], $record['secretaries'][0]['id_no']]);
        $this->assertSame(['AUDIT TEST & CO'], $record['auditors']);
    }

    public function test_members_have_their_current_holdings_split_into_cash_and_otherwise(): void
    {
        [$ali, $john, $holding] = ComsecData::current()->record(10)['members'];

        // The 10,000 transferred away (date out) no longer count.
        $this->assertEquals(['units' => 60000, 'amount' => 60000], $ali['shares']['ordinary']['cash']);
        $this->assertEquals(['units' => 40000, 'amount' => 40000], $ali['shares']['ordinary']['otherwise']);
        $this->assertEquals(100000, $ali['shares']['ordinary']['total']['units']);
        // The passport expiry date the screens did not show.
        $this->assertSame(['Passport', 'X0000000', '24/09/2033', 'Chinese', 'China (Peoples Republic)', 'Foreigner', '088-222222'],
            [$john['id_type'], $john['id_no'], $john['passport_expiry'], $john['nationality'], $john['nationality_country'], $john['race'], $john['phone']]);
        $this->assertSame(['Company No.', '201900000005', 'ALI BIN TEST', '-', '-', '-'], [$holding['id_type'], $holding['id_no'], $holding['represented_by'], $holding['gender'], $holding['race'], $holding['date_of_birth']]);
        $this->assertEquals(['units' => 5000, 'amount' => 5000], $holding['shares']['ordinary']['otherwise']);
    }

    public function test_a_company_shareholder_entered_with_a_custom_id_is_a_company(): void
    {
        [$member] = ComsecData::current()->record(13)['members'];
        $this->assertSame(['Company Registration', '201101000006 (900006-U)', true, '-', '-', '-'],
            [$member['id_type'], $member['id_no'], $member['is_company'], $member['date_of_birth'], $member['race'], $member['gender']]);
        // ComSec's Personal Listing still lists it (it is not flagged as a company there).
        $this->assertSame(['CUSTOM TEST SDN. BHD.'], array_column(ComsecData::current()->personalListingRows(13), 'Person Name'));
    }

    public function test_the_master_listing_columns_come_from_the_database(): void
    {
        $listing = ComsecData::current()->listing(10);
        $this->assertSame(['100001-A', '202001000001', 'Jun-2025', 'TAN DUMMY', '088-000000', 'Ordinary', 'Cash/ Otherwise', '02/01/2020'],
            [$listing['registration_no'], $listing['new_registration_no'], $listing['year_end'], $listing['secretary_name'], $listing['tel'],
                $listing['type_of_shares'], $listing['details_of_shares'], $listing['incorporated_on']]);
        $this->assertSame('certificates', $listing['type_of_shares_from']);

        // No certificate issued yet: the type comes from the share capital entries.
        $new = ComsecData::current()->listing(11);
        $this->assertSame(['Ordinary', 'share capital', null], [$new['type_of_shares'], $new['type_of_shares_from'], $new['details_of_shares']]);
        // No share records at all: Ordinary, as ComSec's Master Listing shows.
        $this->assertSame('Ordinary', ComsecData::current()->listing(12)['type_of_shares']);
    }

    public function test_the_assistant_looks_companies_up_in_the_database_copy(): void
    {
        $screens = new class implements CompanyLookup
        {
            public function lookup(string $company, bool $details, bool $refresh = false): array
            {
                throw new \LogicException('The screens should not be read while there is a copy.');
            }
        };
        $lookup = new DatabaseCompanyLookup($screens, new ComsecMirror($this->exporter()));

        $out = $lookup->lookup('contoh test', true);
        $this->assertSame([true, 'ComSec database copy'], [$out['ok'], $out['source']]);
        $r = $out['result'];
        $this->assertSame(['Active', 'Jun-2025', 'Ordinary', '34'], [$r['company']['status'], $r['company']['year_end'], $r['company']['type_of_shares'], $r['company']['resolution_basis_director']]);
        $this->assertSame(['ALI BIN TEST'], array_column($r['directors'], 'name'));
        $this->assertSame([['name' => 'OLD DIRECTOR TEST', 'id_no' => '600101-12-0003', 'appointed_on' => '02/01/2020', 'left_on' => '01/05/2024']], $r['former_directors']);
        $this->assertSame(['ALI BIN TEST', 'JOHN TEST', 'HOLDING TEST SDN. BHD.'], array_column($r['members'], 'name'));
        $this->assertSame(['Firm A', 'TAN DUMMY', 'MIA00000'], [$r['firm'], $r['secretary']['name'], $r['secretary']['mia_no']]);

        // Every status, by either number; several matches are listed, not chosen.
        $this->assertSame('Strike Off', $lookup->lookup('2026-0100-0003', true)['result']['company']['status']);
        $this->assertSame('KOSONG TEST SDN. BHD.', $lookup->lookup('100003-B', true)['result']['company']['name']);
        $many = $lookup->lookup('test', true);
        $this->assertSame(['ambiguous', 4], [$many['error']['kind'], count($many['error']['candidates'])]);
        $this->assertSame('not_found', $lookup->lookup('Tiada Test', true)['error']['kind']);
    }

    public function test_a_lookup_with_refresh_uses_the_last_copy_when_comsec_cannot_be_read(): void
    {
        $down = new class extends ComsecExporter
        {
            public function configured(): bool
            {
                return true;
            }

            public function export(string $dir): void
            {
                throw new \RuntimeException('The ComSec server cannot be reached.');
            }
        };
        $this->travel(10)->minutes();
        $screens = $this->createMock(CompanyLookup::class);
        $out = (new DatabaseCompanyLookup($screens, new ComsecMirror($down)))->lookup('100001-A', true, refresh: true);

        $this->assertTrue($out['ok']);
        $this->assertStringContainsString('could not be read just now, so this is the last copy: The ComSec server cannot be reached.', $out['source']);
        $this->assertSame('CONTOH TEST SDN. BHD.', $out['result']['company']['name']);
    }

    public function test_the_column_finder_names_database_columns_and_counts_only(): void
    {
        $company = $this->company();
        $company->update(['listing_row' => ['Company Name' => 'CONTOH TEST SDN. BHD.', 'Date Incorporate' => '2/1/2020', 'Tel Number' => '088-000000',
            'Registered Address' => 'Lot 1, Jalan Contoh,
Taman Test, 88000 Kota Kinabalu, Sabah.', 'Auditor Name' => 'AUDIT TEST & CO']]);
        CompanyPerson::create(['company_id' => $company->id, 'name' => 'JOHN TEST', 'id_type' => 'Passport No', 'id_number' => 'X0000000', 'is_member' => true,
            'row' => ['Person Name' => 'JOHN TEST', 'Identification Number' => 'X0000000', 'Nationality' => 'Chinese']]);
        $file = $this->dir.'/columns.txt';

        $this->artisan('comsec:columns', ['--out' => $file])->assertSuccessful();
        $text = file_get_contents($file);
        $this->assertStringContainsString('Company Name                       (1 filled): Company.Name exact 1', $text);
        $this->assertMatchesRegularExpression('/Date Incorporate .*Company\.DateIncorporate exact 1/', $text);
        $this->assertMatchesRegularExpression('/Tel Number .*Company\.TelNo0\+TelNo1 exact 1/', $text);
        $this->assertMatchesRegularExpression('/Registered Address .*derived\.registered_address exact 1/', $text);
        $this->assertMatchesRegularExpression('/Auditor Name .*CompanyAuditor\.AuditorName exact 1/', $text);
        $this->assertStringContainsString('1 matched to a person in the database by ID number', $text);
        $this->assertMatchesRegularExpression('/Person Name .*CompanyCertificate\.MemberName exact 1/', $text);
        // Names of columns and counts only: no values.
        $this->assertStringNotContainsString('X0000000', $text);
        $this->assertStringNotContainsString('CONTOH', $text);
    }

    public function test_the_listings_are_built_from_the_database(): void
    {
        $row = ComsecData::current()->masterListingRow(10);
        $this->assertSame(['2/1/2020', '2', '1/1/2011', '30/6/2025', '30/12/2025', '30/6/2025', '70200
46900', 'AUDIT TEST & CO', 'TAX TEST SDN. BHD.', 'Ordinary', 'Cash/ Otherwise'],
            [$row['Date Incorporate'], $row['DI(D)'], $row['DI(M)'], $row['Acc. Last Submit'], $row['Acc. Next Due'], $row['AGM Date'], $row['MSIC Code(s)'],
                $row['Auditor Name'], $row['Tax Agent Name'], $row['Type Of Shares'], $row['Details Of Shares']]);
        $this->assertCount(32, $row);

        // People only (no holding company), one row each with their roles; the former director is not listed.
        $people = collect(ComsecData::current()->personalListingRows(10))->keyBy('Person Name');
        $this->assertSame(['ALI BIN TEST', 'JOHN TEST', 'TAN DUMMY'], $people->keys()->sort()->values()->all());
        $ali = $people['ALI BIN TEST'];
        $this->assertSame(['NRIC No', '700101-12-0001', 'Malaysia', 'Checked', 'Checked', 'Unchecked', 'ali@example.test', 'TAN DUMMY'],
            [$ali['ID Type'], $ali['Identification Number'], $ali['Nationality'], $ali['Director'], $ali['Member'], $ali['Secretary'], $ali['Director Email'], $ali['Lodge By']]);
        $this->assertSame(['Passport No', 'Unchecked', 'Checked'], [$people['JOHN TEST']['ID Type'], $people['JOHN TEST']['Director'], $people['JOHN TEST']['Member']]);
        $this->assertSame(['Checked', 'sec@example.test'], [$people['TAN DUMMY']['Secretary'], $people['TAN DUMMY']['Secretary Email']]);
    }

    public function test_a_scan_imports_both_listings_from_the_database(): void
    {
        (new ImportListingsFromDatabase('test'))->handle(new ComsecMirror($this->exporter()), app(ListingImporter::class), app(PersonalListingImporter::class));

        // Only the active company; every Master Listing column kept.
        $company = Company::where('in_listing', true)->sole();
        $this->assertSame(['CONTOH TEST SDN. BHD.', '202001000001', 'Jun-2025', 'TAN DUMMY', 'Ordinary', 'Cash/ Otherwise', '2020-01-02'],
            [$company->name, $company->new_registration_no, $company->year_end, $company->secretary_name, $company->type_of_shares, $company->details_of_shares, $company->incorporated_on->toDateString()]);
        $this->assertSame('1/1/2011', $company->listing_row['DI(M)']);
        $this->assertSame(ListingSync::SUCCEEDED, ListingSync::sole()->status);
        $this->assertSame(0, WorkerJob::count());

        $people = $company->people()->orderBy('name')->get();
        $this->assertSame(['ALI BIN TEST', 'JOHN TEST', 'TAN DUMMY'], $people->pluck('name')->all());
        $this->assertSame([true, true, false], [$people[0]->is_director, $people[0]->is_member, $people[0]->is_secretary]);
        $this->assertNotNull(Setting::get(PersonalListingImporter::READ_AT));
    }

    public function test_ar_bo_reminders_take_directors_and_members_from_the_database(): void
    {
        config(['reminders.mailer' => 'array', 'reminders.test_mode' => true, 'reminders.test_email' => 'test@example.test',
            'mail.from.address' => 'test@example.test', 'assistant.timezone' => 'Asia/Kuala_Lumpur']);
        Secretary::create(['name' => 'TAN DUMMY', 'email' => 'tan@example.test']);
        $this->company()->update(['email' => 'co@example.test', 'secretary_name' => 'TAN DUMMY', 'year_end' => 'Jun-2025', 'incorporated_on' => '2010-07-15']);
        Setting::put(ReminderRunner::ENABLED, true);
        Setting::put(ReminderRunner::GO_LIVE, '2026-01-01');

        app(ReminderRunner::class)->run(CarbonImmutable::parse('2026-06-15 09:00', 'Asia/Kuala_Lumpur'));

        // Sent at once: no worker read of ComSec.
        $reminder = Reminder::where('type', Reminder::ARBO)->where('due_on', '2026-06-15')->sole();
        $this->assertSame(Reminder::SENT, $reminder->status);
        $this->assertSame(0, WorkerJob::count());
        $byTo = $reminder->messages->keyBy('to_email');
        // The company gets the AR and every member's BO letter, the holding company's too; the former director gets nothing.
        $this->assertSame(['ar', 'bo', 'bo', 'bo'], array_column($byTo['co@example.test']->letters, 'type'));
        $ali = $byTo['ali@example.test']->letters;
        $this->assertSame(['ar', 'bo'], array_column($ali, 'type'));
        $this->assertSame(['No. 2, Jalan Contoh,', 'Taman Test', '88000 Kota Kinabalu,', 'Sabah'], $ali[1]['member']['address']);
        // John has no email: the secretary is told.
        $this->assertStringContainsString('JOHN TEST (member): Beneficial Ownership letter', $byTo['tan@example.test']->body);
    }

    public function test_a_form_run_uses_a_recent_database_copy_instead_of_reading_comsec(): void
    {
        $company = $this->company();
        $this->assertNull($company->record_read_at);
        $this->assertFalse(FormData::needsRead($company));
        $this->assertSame('ComSec database', FormData::ready($company)['source']);

        // A copy older than the scans' 36 hours: ComSec is read first.
        $this->travel(2)->days();
        $this->assertTrue(FormData::needsRead($company));
        $this->assertNull(FormData::ready($company));
    }

    public function test_forms_are_filled_from_the_database_first(): void
    {
        $data = FormData::for($this->company());
        $this->assertSame('ComSec database', $data['source']);
        $this->assertSame('202001000001 (100001-A)', $data['company']['registration']);
        $this->assertCount(1, $data['directors']);
        $this->assertSame('OLD DIRECTOR TEST', $data['past_directors'][0]['name']);
        $this->assertSame(['TAN DUMMY', 'MIA00000', '600202-12-0009'], [$data['secretary']['name'], $data['secretary']['mia_no'], $data['secretary']['nric']]);
        $this->assertEquals(75000, $data['share_capital']['ordinary']['cash']['units']); // 60,000 + 10,000 + 5,000
        $this->assertSame('24/09/2033', $data['members'][1]['passport_expiry']);
    }

    public function test_the_comparison_reports_counts_only(): void
    {
        $company = $this->company();
        CompanyPerson::create(['company_id' => $company->id, 'company_name' => $company->name, 'name' => 'ALI BIN TEST', 'id_type' => 'NRIC',
            'id_number' => '700101-12-0001', 'is_director' => true, 'is_member' => true, 'row' => []]);
        $out = $this->dir.DIRECTORY_SEPARATOR.'compare.txt';
        $this->artisan('comsec:compare', ['--out' => $out])->assertSuccessful();
        $text = (string) file_get_contents($out);

        $this->assertStringContainsString('Active companies: Master Listing 1, database 1', $text);
        $this->assertMatchesRegularExpression('/current directors \(Personal Listing\)\s+1 agree,\s+0 differ/', $text);
        // The database also has John and the holding company as members; the listing row here has only Ali.
        $this->assertMatchesRegularExpression('/current members \(Personal Listing\)\s+0 agree,\s+1 differ \(CompId 10\)/', $text);
        // The holding company is counted apart: the Personal Listing lists people only.
        $this->assertStringContainsString('1  corporate members (not in the Personal Listing, by design)', $text);
        $this->assertStringNotContainsString('ALI', $text);
        $this->assertStringNotContainsString('CONTOH', $text);
    }
}
