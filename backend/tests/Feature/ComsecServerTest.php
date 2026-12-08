<?php

namespace Tests\Feature;

use App\Assistant\CompanyLookup;
use App\Assistant\StoredCompanyLookup;
use App\Companies\CompanyRecords;
use App\Companies\ComsecServer;
use App\Models\Activity;
use App\Models\Company;
use App\Models\ListingSync;
use App\Models\Reminder;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use App\Reminders\ReminderRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The ComSec server PC switched off: work that can wait waits, chat is told. All data invented. */
class ComsecServerTest extends TestCase
{
    use RefreshDatabase;

    private const DOWN = ['kind' => 'server_unreachable', 'reason' => 'ComSec cannot reach its database server (is the ComSec server PC on?): ...'];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['assistant.timezone' => 'Asia/Kuala_Lumpur']);
        [, $this->token] = Worker::register('ai-pc');
        $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'X-Worker-Version' => '0.9.0']);
    }

    /** Claims the next job and reports $outcome for it; returns the job, or null if none was given out. */
    private function report(array $outcome): ?WorkerJob
    {
        $response = $this->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup', 'comsec.master_listing']]);
        if ($response->status() === 204) {
            return null;
        }
        $uuid = $response->json('job.id');
        $this->postJson("/api/worker/v1/jobs/{$uuid}/result", $outcome)->assertOk();

        return WorkerJob::firstWhere('uuid', $uuid);
    }

    private function company(string $name, string $number, array $extra = []): Company
    {
        return Company::create(['name' => $name, 'new_registration_no' => $number, 'registration_no' => substr($number, -6).'-A', 'in_listing' => true, ...$extra]);
    }

    public function test_a_scan_waits_while_the_server_is_off_and_resumes_after(): void
    {
        $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        $this->company('CONTOH DUA SDN. BHD.', '202001000002');
        CompanyRecords::scan('test');

        // The Master Listing is tried first and fails: it goes back to the queue.
        $listing = $this->report(['ok' => false, 'error' => self::DOWN]);
        $this->assertSame('comsec.master_listing', $listing->type);
        $this->assertSame(WorkerJob::QUEUED, $listing->status);
        $this->assertSame(0, $listing->attempts);
        $this->assertNotNull(ListingSync::pending());
        $this->assertNotNull(ComsecServer::downSince());
        $this->assertSame(1, Activity::where('kind', 'comsec.server')->count());

        // Nothing else is tried (no 215 failures in a row) ...
        $this->assertNull($this->report(['ok' => true, 'result' => []]));
        // ... except a chat lookup, which fails and is not requeued.
        WorkerJob::enqueue('comsec.lookup', ['company' => 'contoh', 'details' => true]);
        $chat = $this->report(['ok' => false, 'error' => self::DOWN]);
        $this->assertSame(WorkerJob::FAILED, $chat->status);
        $this->assertSame(1, Activity::where('kind', 'comsec.server')->count(), 'the outage is logged once');

        // 15 minutes later the next try succeeds: the server is back and the scan continues.
        $this->travel(16)->minutes();
        $row = fn (string $name, string $new, string $old) => ['Ref No' => 'A1', 'Company Name' => $name, 'Register No' => $old,
            'New Register No' => $new, 'Y/E' => '', 'Date Incorporate' => '', 'Email' => '', 'Secretary Name' => '',
            'Registered Address' => '', 'Tel Number' => '', 'HP Number' => ''];
        $this->report(['ok' => true, 'result' => ['rows' => [
            $row('CONTOH SATU SDN. BHD.', '202001000001', '000001-A'),
            $row('CONTOH DUA SDN. BHD.', '202001000002', '000002-A'),
        ]]]);
        $this->assertNull(ComsecServer::downSince());
        $this->assertStringContainsString('available again', Activity::where('kind', 'comsec.server')->latest('id')->first()->summary);
        $this->assertSame('comsec.personal_listing', WorkerJob::where('status', WorkerJob::QUEUED)->sole()->type, 'the scan continues');
    }

    public function test_ar_bo_reminder_uses_older_stored_details_while_the_server_is_off(): void
    {
        config(['reminders.mailer' => 'array', 'reminders.test_mode' => true, 'reminders.test_email' => 'test@example.test', 'mail.from.address' => 'test@example.test']);
        Secretary::create(['name' => 'TAN DUMMY', 'email' => 'tan@example.test']);
        $person = ['listed' => ['Name' => 'ALI BIN TEST', 'Director Name' => 'ALI BIN TEST'], 'details' => [
            'txtName' => ['value' => 'ALI BIN TEST'], 'txtICNo0' => ['value' => '800101'], 'txtICNo1' => ['value' => '12'], 'txtICNo2' => ['value' => '5001'],
            'txtEmail' => ['value' => 'ali@example.test'], 'txtAddress' => ['value' => 'Lot 9']]];
        $now = CarbonImmutable::parse('2026-06-15 09:00', 'Asia/Kuala_Lumpur');
        $this->travelTo($now);
        $this->company('CONTOH TEST SDN. BHD.', '202001000001', ['incorporated_on' => '2010-07-15', 'email' => 'info@contoh.test',
            'secretary_name' => 'TAN DUMMY', 'registered_address' => 'Lot 1, Sabah',
            'comsec_record' => ['directors' => [$person], 'members' => [$person]], 'record_read_at' => $now->subDays(5)]);
        Setting::put(ReminderRunner::ENABLED, true);
        Setting::put(ReminderRunner::GO_LIVE, '2026-01-01');
        $runner = app(ReminderRunner::class);

        $runner->run($now); // the stored details are 5 days old: read ComSec first
        $reminder = Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole();
        $this->assertSame(Reminder::COLLECTING, $reminder->status);
        $this->report(['ok' => false, 'error' => self::DOWN]);
        $this->assertSame(WorkerJob::QUEUED, $reminder->workerJob->fresh()->status);

        $runner->run($now->addMinutes(15));
        $this->assertSame(Reminder::SENT, $reminder->fresh()->status);
        $this->assertStringContainsString('stored details', $reminder->fresh()->note);
        $this->assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_chat_refresh_falls_back_to_the_stored_copy(): void
    {
        $this->company('MAJU SDN. BHD.', '202001000001', ['comsec_record' => ['company' => ['name' => 'MAJU SDN. BHD.']], 'record_read_at' => now()]);
        $down = new class implements CompanyLookup
        {
            public function lookup(string $company, bool $details, bool $refresh = false): array
            {
                return ['ok' => false, 'error' => ['kind' => 'server_unreachable', 'reason' => 'off']];
            }
        };
        $out = (new StoredCompanyLookup($down))->lookup('maju', true, refresh: true);
        $this->assertTrue($out['ok']);
        $this->assertStringContainsString('cannot reach its database server', $out['source']);
        $this->assertSame('server_unreachable', (new StoredCompanyLookup($down))->lookup('Tiada Disimpan', true)['error']['kind']);
    }

    public function test_dashboard_shows_the_outage(): void
    {
        ListingImporter::queue('test');
        $this->report(['ok' => false, 'error' => self::DOWN]);
        $this->get('/dashboard')->assertOk()->assertSee('ComSec cannot reach its database server')->assertSee('Next try');
    }

    public function test_an_unexpected_window_or_a_person_using_comsec_pauses_the_scan_too(): void
    {
        $this->company('CONTOH SATU SDN. BHD.', '202001000001');
        $this->company('CONTOH DUA SDN. BHD.', '202001000002');
        CompanyRecords::readAll('test');

        // ComSec shows a window the worker did not expect: the scan waits, it does not fail.
        $blocked = ['kind' => 'blocked', 'window' => 'Something Unexpected', 'reason' => 'ComSec is showing "Something Unexpected", which a person needs to close.'];
        $job = $this->report(['ok' => false, 'error' => $blocked]);
        $this->assertSame(WorkerJob::QUEUED, $job->status);
        $this->assertNull($this->report(['ok' => true, 'result' => []]), 'nothing else is tried for now');
        $this->assertSame(0, WorkerJob::where('status', WorkerJob::FAILED)->count());
        $this->get('/dashboard')->assertSee('is showing &quot;Something Unexpected&quot;', false);

        // Later: someone is using ComSec. Still waiting, logged as a new reason.
        $this->travel(16)->minutes();
        $this->report(['ok' => false, 'error' => ['kind' => 'busy', 'reason' => 'ComSec is busy: "Search Company" is already open']]);
        $this->assertSame(2, Activity::where('kind', 'comsec.server')->count());
        $this->assertSame(0, WorkerJob::where('status', WorkerJob::FAILED)->count());

        // Then it works again.
        $this->travel(16)->minutes();
        $this->report(['ok' => true, 'result' => ['company' => ['name' => 'CONTOH SATU SDN. BHD.', 'new_registration_no' => '202001000001'],
            'directors' => [], 'members' => []]]);
        $this->assertNull(ComsecServer::problem());
        $this->assertStringContainsString('available again', Activity::where('kind', 'comsec.server')->latest('id')->first()->summary);
    }
}
