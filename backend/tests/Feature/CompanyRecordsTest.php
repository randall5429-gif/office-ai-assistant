<?php

namespace Tests\Feature;

use App\Assistant\CompanyLookup;
use App\Assistant\StoredCompanyLookup;
use App\Companies\CompanyRecords;
use App\Companies\PersonalListingImporter;
use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyPerson;
use App\Models\ListingSync;
use App\Models\Reminder;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ReminderRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The stored copy of ComSec (D-022): scans, storing full reads, answering from it. All data invented. */
class CompanyRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kuala_Lumpur';

    protected function setUp(): void
    {
        parent::setUp();
        config(['assistant.timezone' => self::TZ]);
    }

    private function company(string $name, string $number, array $extra = []): Company
    {
        return Company::create(['name' => $name, 'new_registration_no' => $number, 'registration_no' => substr($number, -6).'-A',
            'ref_no' => 'A'.substr($number, -3), 'in_listing' => true, ...$extra]);
    }

    private function record(string $name, string $number): array
    {
        return ['company' => ['name' => $name, 'new_registration_no' => $number, 'status' => 'Active'],
            'directors' => [['listed' => ['Director Name' => 'ALI BIN TEST']]], 'secretaries' => [],
            'members' => [['listed' => ['Name' => 'ALI BIN TEST']]], 'steps' => [['step' => 'x', 'ms' => 1]], 'login' => ['user' => 'x']];
    }

    /** Claims the next job as the worker and reports $result for it. */
    private function workerFinishes(array $result): WorkerJob
    {
        [, $token] = Worker::register('ai-pc-'.WorkerJob::count().'-'.mt_rand());
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.8.3']);
        $uuid = $this->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertOk()->json('job.id');
        $this->postJson("/api/worker/v1/jobs/{$uuid}/result", ['ok' => true, 'result' => $result])->assertOk();

        return WorkerJob::firstWhere('uuid', $uuid);
    }

    public function test_background_jobs_wait_behind_all_others(): void
    {
        [$one] = Worker::register('ai-pc-1');
        [$two] = Worker::register('ai-pc-2');
        $scan = WorkerJob::enqueue('comsec.lookup', ['company' => 'A'], background: true);
        $chat = WorkerJob::enqueue('comsec.lookup', ['company' => 'B']);
        $this->assertSame($chat->id, WorkerJob::claimFor($one, ['comsec.lookup'])->id);
        $this->assertSame($scan->id, WorkerJob::claimFor($two, ['comsec.lookup'])->id);
    }

    public function test_a_scan_reads_the_two_listings_only(): void
    {
        $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        CompanyRecords::scan('test');
        $this->assertNotNull(ListingSync::pending());
        $people = WorkerJob::where('type', 'comsec.personal_listing')->sole();
        $this->assertTrue($people->background);
        $this->assertSame(0, WorkerJob::where('type', 'comsec.lookup')->count(), 'no company is opened one by one');

        // A second scan while those wait queues nothing twice.
        CompanyRecords::scan('test');
        $this->assertSame(1, WorkerJob::where('type', 'comsec.personal_listing')->count());
        $this->assertSame(1, WorkerJob::where('type', 'comsec.master_listing')->count());
    }

    public function test_read_all_queues_every_company_oldest_first(): void
    {
        $recent = $this->company('RECENT SDN. BHD.', '202001000001', ['record_read_at' => now()->subHour(), 'comsec_record' => []]);
        $old = $this->company('OLD SDN. BHD.', '202001000002', ['record_read_at' => now()->subDay(), 'comsec_record' => []]);
        $never = $this->company('NEVER SDN. BHD.', '202001000003');
        $this->company('GONE SDN. BHD.', '202001000004', ['in_listing' => false]);

        $this->assertSame(2, CompanyRecords::readAll('test'));
        $reads = WorkerJob::where('type', 'comsec.lookup')->orderBy('id')->get();
        $this->assertSame([$never->id, $old->id], $reads->pluck('company_id')->all());
        $this->assertTrue($reads->every->background);
        $this->assertSame(['company' => '202001000003', 'details' => true, 'members' => true], $reads[0]->payload);

        // Asked again while those wait: nothing twice.
        $this->assertSame(0, CompanyRecords::readAll('test'));
        $this->assertSame(2, WorkerJob::where('type', 'comsec.lookup')->count());
        $this->assertNotContains($recent->id, WorkerJob::pluck('company_id')->all());
    }

    public function test_scans_are_due_at_9_12_and_5(): void
    {
        $at = fn (string $t) => CarbonImmutable::parse($t, self::TZ);
        $this->assertTrue(CompanyRecords::scanDue($at('2026-10-14 08:00')), 'never scanned');
        $this->assertSame('2026-10-14 12:00', CompanyRecords::lastScanTime($at('2026-10-14 13:30'))->format('Y-m-d H:i'));
        $this->assertSame('2026-10-13 17:00', CompanyRecords::lastScanTime($at('2026-10-14 08:59'))->format('Y-m-d H:i'));

        Setting::put(CompanyRecords::SCAN_STARTED, $at('2026-10-14 09:00')->toIso8601String());
        $this->assertFalse(CompanyRecords::scanDue($at('2026-10-14 11:59')));
        $this->assertTrue(CompanyRecords::scanDue($at('2026-10-14 12:00')));
        $this->assertTrue(CompanyRecords::scanDue($at('2026-10-15 07:00')), 'the PC was off at 12 and 5');

        $this->artisan('comsec:scan --if-due')->assertSuccessful();
        $this->assertTrue(CompanyRecords::scanDue(CarbonImmutable::now()) === false);
    }

    public function test_a_background_read_is_stored_and_summed_up_at_the_end(): void
    {
        $a = $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        $b = $this->company('CONTOH DUA SDN. BHD.', '202001000002');
        CompanyRecords::readAll('test');

        $job = $this->workerFinishes($this->record('CONTOH SATU SDN. BHD.', '202001000001'));
        $a->refresh();
        $this->assertSame('ALI BIN TEST', $a->comsec_record['directors'][0]['listed']['Director Name']);
        $this->assertArrayNotHasKey('steps', $a->comsec_record);
        $this->assertArrayNotHasKey('login', $a->comsec_record);
        $this->assertNotNull($a->record_read_at);
        // The job keeps only a summary; no "Looked up" line per company.
        $this->assertSame(['stored' => true, 'name' => 'CONTOH SATU SDN. BHD.'], $job->result);
        $this->assertSame(0, Activity::where('kind', 'comsec.lookup')->count());
        $this->assertSame(0, Activity::where('summary', 'like', 'Company scan finished%')->count());

        // ComSec returned another company for B: not stored on B.
        $this->workerFinishes($this->record('SOMETHING ELSE SDN. BHD.', '209999999999'));
        $this->assertNull($b->fresh()->comsec_record);
        $summary = Activity::where('summary', 'like', 'Company scan finished%')->sole();
        $this->assertSame('Company scan finished: 2 companies read', $summary->summary);
    }

    public function test_a_chat_lookup_with_details_refreshes_the_stored_record(): void
    {
        $a = $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        WorkerJob::enqueue('comsec.lookup', ['company' => 'contoh satu', 'details' => true, 'members' => true]);
        $job = $this->workerFinishes($this->record('CONTOH SATU SDN. BHD.', '202001000001'));
        $this->assertNotNull($a->fresh()->comsec_record);
        // The chat still gets the full result, and the lookup is in the activity log.
        $this->assertArrayHasKey('directors', $job->result);
        $this->assertSame(1, Activity::where('kind', 'comsec.lookup')->count());
    }

    public function test_lookup_answers_from_the_stored_copy(): void
    {
        $comsec = new class implements CompanyLookup
        {
            public array $calls = [];

            public function lookup(string $company, bool $details, bool $refresh = false): array
            {
                $this->calls[] = $company;

                return ['ok' => true, 'result' => ['company' => ['name' => 'FROM COMSEC']]];
            }
        };
        $lookup = new StoredCompanyLookup($comsec);
        foreach (['MAJU SDN. BHD.' => '202001000001', 'MAJURAMA SDN. BHD.' => '202001000002', 'MAJUSA JAYA SDN. BHD.' => '202001000003'] as $name => $number) {
            $this->company($name, $number, ['comsec_record' => $this->record($name, $number), 'record_read_at' => now()]);
        }

        $name = fn (array $out) => $out['result']['master_listing']['name'];
        $out = $lookup->lookup('maju', false);
        $this->assertSame('stored copy of ComSec', $out['source']);
        $this->assertSame('MAJU SDN. BHD.', $out['result']['full_record']['company']['name']);
        $this->assertSame('MAJURAMA SDN. BHD.', $name($lookup->lookup('majurama', false)));
        $this->assertSame('MAJURAMA SDN. BHD.', $name($lookup->lookup('2020 0100 0002', false)));
        $this->assertSame('MAJU SDN. BHD.', $name($lookup->lookup('000001-a', false)));
        $this->assertSame('MAJUSA JAYA SDN. BHD.', $name($lookup->lookup('majus', false))); // only MAJUSA JAYA starts with it
        $this->assertSame('ambiguous', $lookup->lookup('SDN', false)['error']['kind']);
        $this->assertSame([], $comsec->calls);

        // Refresh, or a company not stored: ComSec.
        $this->assertSame('ComSec, read just now', $lookup->lookup('maju', true, refresh: true)['source']);
        $this->assertSame('FROM COMSEC', $lookup->lookup('Lama Tidak Aktif', true)['result']['company']['name']);
        $this->assertSame(['maju', 'Lama Tidak Aktif'], $comsec->calls);
    }

    public function test_ar_bo_reminder_uses_a_fresh_stored_record_without_reading_comsec(): void
    {
        config(['reminders.mailer' => 'array', 'reminders.test_mode' => true, 'reminders.test_email' => 'test@example.test', 'mail.from.address' => 'test@example.test']);
        Secretary::create(['name' => 'TAN DUMMY', 'email' => 'tan@example.test']);
        $person = ['listed' => ['Name' => 'ALI BIN TEST', 'Director Name' => 'ALI BIN TEST'], 'details' => [
            'txtName' => ['value' => 'ALI BIN TEST'], 'txtICNo0' => ['value' => '800101'], 'txtICNo1' => ['value' => '12'], 'txtICNo2' => ['value' => '5001'],
            'txtEmail' => ['value' => 'ali@example.test'], 'txtAddress' => ['value' => 'Lot 9'], 'txtPostCode' => ['value' => '88000'],
            'txtTown' => ['value' => 'Kota Kinabalu'], 'cbState' => ['value' => 'Sabah']]];
        $now = CarbonImmutable::parse('2026-06-15 09:00', self::TZ);
        $company = $this->company('CONTOH TEST SDN. BHD.', '202001000001', ['incorporated_on' => '2010-07-15', 'email' => 'info@contoh.test',
            'secretary_name' => 'TAN DUMMY', 'year_end' => 'Jun-2025', 'registered_address' => 'Lot 1, Sabah',
            'comsec_record' => ['directors' => [$person], 'members' => [$person]], 'record_read_at' => $now->subHours(5)]);
        Setting::put(ReminderRunner::ENABLED, true);
        Setting::put(ReminderRunner::GO_LIVE, '2026-01-01');

        app(ReminderRunner::class)->run($now);
        $reminder = Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole();
        $this->assertSame(Reminder::SENT, $reminder->status);
        $this->assertSame(0, WorkerJob::count());
        $this->assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    /** A Personal Listing row as the worker reports it (column header → value). */
    private function personRow(string $name, string $id, string $company, string $new, string $old, array $roles, ?string $email = null): array
    {
        return ['Person Name' => $name, 'ID Type' => 'NRIC No', 'Identification Number' => $id, 'Nationality' => 'Malaysia',
            'Lodge By' => 'TAN DUMMY', 'Company Name' => $company, '(C) Company No' => $old, '(C) New Registration No' => $new,
            '(C) Email' => 'info@example.test', 'Director (H)' => 'Unchecked', 'Secretary (H)' => 'Unchecked',
            'Director' => in_array('director', $roles) ? 'Checked' : 'Unchecked', 'Alt Dir' => 'Unchecked',
            'Member' => in_array('member', $roles) ? 'Checked' : 'Unchecked', 'Secretary' => 'Unchecked',
            'Director Email' => in_array('director', $roles) ? (string) $email : '', 'Member Email' => in_array('member', $roles) ? (string) $email : '',
            'Secretary Email' => ''];
    }

    public function test_personal_listing_is_stored_and_answers_lookups(): void
    {
        $a = $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        $this->company('CONTOH DUA SDN. BHD.', '202001000002');
        CompanyPerson::create(['name' => 'OLD ROW', 'row' => []]);
        $job = PersonalListingImporter::queue();
        $job->update(['status' => WorkerJob::SUCCEEDED, 'result' => ['record_count' => 3, 'rows' => [
            $this->personRow('ALI BIN TEST', '800101-12-5001', 'CONTOH SATU SDN. BHD.', '202001000001', '000001-A', ['director', 'member'], 'ali@example.test'),
            $this->personRow('SITI BINTI CONTOH', '850505-12-5003', 'CONTOH SATU SDN. BHD.', '', '000001-A', ['member']),
            $this->personRow('LEE SAMPLE', '750303-12-5002', 'LAIN-LAIN SDN. BHD.', '209999999999', '999999-Z', ['director']),
        ]]]);
        app(PersonalListingImporter::class)->finished($job);

        // Replaced as a whole; matched by new or old registration number.
        $this->assertSame(3, CompanyPerson::count());
        $ali = CompanyPerson::firstWhere('name', 'ALI BIN TEST');
        $this->assertSame($a->id, $ali->company_id);
        $this->assertSame(['director', 'member'], $ali->roles());
        $this->assertSame('ali@example.test', $ali->director_email);
        $this->assertSame($a->id, CompanyPerson::firstWhere('name', 'SITI BINTI CONTOH')->company_id);
        $this->assertNull(CompanyPerson::firstWhere('name', 'LEE SAMPLE')->company_id);
        $this->assertSame(['record_count' => 3, 'rows' => 3, 'warnings' => [], 'steps' => []], $job->fresh()->result, 'the rows are not kept on the job');
        $this->assertStringContainsString('3 rows (3 people) for 1 companies; 1 rows', Activity::where('kind', 'listing.sync')->latest('id')->first()->summary);
        $this->assertSame(0, WorkerJob::where('type', 'comsec.lookup')->count());

        // The assistant gets the listings at once, and is told the full record is not there.
        $comsec = new class implements CompanyLookup
        {
            public function lookup(string $company, bool $details, bool $refresh = false): array
            {
                return ['ok' => false, 'error' => ['kind' => 'failed']];
            }
        };
        $out = (new StoredCompanyLookup($comsec))->lookup('contoh satu', true);
        $this->assertTrue($out['ok']);
        $this->assertSame('CONTOH SATU SDN. BHD.', $out['result']['master_listing']['name']);
        $this->assertSame(['ALI BIN TEST', 'SITI BINTI CONTOH'], array_column($out['result']['people'], 'name'));
        $this->assertArrayNotHasKey('full_record', $out['result']);
        $this->assertStringContainsString('refresh true', $out['result']['note']);
    }

    public function test_ar_bo_companies_are_read_in_full_two_days_ahead(): void
    {
        Secretary::create(['name' => 'TAN DUMMY', 'email' => 'tan@example.test']);
        $now = CarbonImmutable::parse('2026-06-13 09:00', self::TZ);
        $company = $this->company('CONTOH TEST SDN. BHD.', '202001000001', ['incorporated_on' => '2010-07-15', 'secretary_name' => 'TAN DUMMY',
            'comsec_record' => ['directors' => [], 'members' => []], 'record_read_at' => $now->subDays(3)]);
        Setting::put(ReminderRunner::ENABLED, true);
        Setting::put(ReminderRunner::GO_LIVE, '2026-01-01');

        app(ReminderRunner::class)->run($now);
        $read = WorkerJob::where('type', 'comsec.lookup')->sole();
        $this->assertSame($company->id, $read->company_id);
        $this->assertTrue($read->background);
        $this->assertSame(Reminder::SCHEDULED, Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole()->status);
    }

    public function test_dashboard_shows_the_store_and_read_now_jumps_the_queue(): void
    {
        $company = $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        CompanyRecords::readAll('test');
        $this->get('/dashboard')->assertOk()->assertSee('ComSec data')->assertSee('0 of 1')->assertSee('9 am, 12 pm and 5 pm');
        $this->get('/dashboard/companies')->assertOk()->assertSee('waiting to be read')->assertSee('0 people listed');

        $this->post("/dashboard/companies/{$company->id}/read")->assertRedirect();
        $job = WorkerJob::where('company_id', $company->id)->sole();
        $this->assertFalse($job->background);

        // "Read Personal Listing" on its own, once.
        $this->post('/dashboard/people/refresh')->assertRedirect();
        $this->post('/dashboard/people/refresh')->assertRedirect();
        $this->assertSame(1, WorkerJob::where('type', 'comsec.personal_listing')->count());
        $this->assertSame(0, WorkerJob::where('type', 'comsec.master_listing')->count());
        $this->get('/dashboard')->assertSee('reading…')->assertDontSee('Test export only');
        $this->assertSame([], WorkerJob::where('type', 'comsec.personal_listing')->sole()->payload);

        $this->post('/dashboard/scan')->assertRedirect();
        $this->assertSame(1, WorkerJob::where('company_id', $company->id)->count());

        $this->get('/dashboard')->assertDontSee('Read all');
    }
}
