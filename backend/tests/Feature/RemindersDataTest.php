<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Company;
use App\Models\ListingSync;
use App\Models\Secretary;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use App\Reminders\ReminderCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reminders step 1: dates, the Master Listing import, the activity log, the dashboard. All data invented. */
class RemindersDataTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $name, string $newReg, array $extra = []): array
    {
        return [
            'Ref No' => 'A001', 'Company Name' => $name, 'Register No' => '100001-A', 'New Register No' => $newReg,
            'Y/E' => 'Jun-2025', 'Date Incorporate' => '15/7/2010', 'Email' => 'info@example.test',
            'Secretary Name' => 'TAN DUMMY', 'Registered Address' => "Lot 1, Jalan Ujian,\nTaman Contoh",
            'Tel Number' => '088-000000', 'HP Number' => '', 'Tax File No' => 'not stored', ...$extra,
        ];
    }

    /** A Master Listing job as the worker reports it. */
    private function deliver(array $rows): WorkerJob
    {
        [$worker, $token] = Worker::register('ai-pc-'.Worker::count());
        $sync = ListingImporter::queue('test');
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.6.0'])
            ->postJson('/api/worker/v1/claim', ['types' => ['comsec.master_listing']])->assertOk();
        $job = $sync->workerJob;
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/worker/v1/jobs/{$job->uuid}/result", ['ok' => true, 'result' => [
                'record_count' => count($rows), 'status_filter' => 'Active', 'rows' => $rows, 'warnings' => [], 'steps' => [],
            ]])->assertOk();

        return $job->fresh();
    }

    public function test_fs_reminder_is_the_first_of_the_third_month_after_the_year_end(): void
    {
        $today = CarbonImmutable::create(2026, 10, 14);
        $this->assertSame(6, ReminderCalendar::yearEndMonth('Jun-2025'));
        $this->assertSame(6, ReminderCalendar::yearEndMonth('30/6/2025'));
        $this->assertSame(12, ReminderCalendar::yearEndMonth('31/12/2024'));
        $this->assertNull(ReminderCalendar::yearEndMonth('31/13/2024'));
        $this->assertNull(ReminderCalendar::yearEndMonth(''));
        $this->assertSame('2027-09-01', ReminderCalendar::nextFs(6, $today)->toDateString());  // Jun → 1 Sep (2026's has passed)
        $this->assertSame('2027-01-01', ReminderCalendar::nextFs(10, $today)->toDateString()); // Oct → 1 Jan
        $this->assertSame('2026-12-01', ReminderCalendar::nextFs(9, $today)->toDateString());  // Sep → 1 Dec
        $this->assertSame('2026-10-14', ReminderCalendar::nextFs(7, CarbonImmutable::create(2026, 10, 1))->addDays(13)->toDateString());
        $this->assertSame('2026-10-01', ReminderCalendar::nextFs(7, CarbonImmutable::create(2026, 10, 1))->toDateString()); // due today
    }

    public function test_ar_reminder_is_a_month_before_the_incorporation_anniversary(): void
    {
        $today = CarbonImmutable::create(2026, 10, 14);
        $this->assertSame('2027-06-15', ReminderCalendar::nextAr(CarbonImmutable::create(2010, 7, 15), $today)->toDateString());
        $this->assertSame('2026-11-20', ReminderCalendar::nextAr(CarbonImmutable::create(2010, 12, 20), $today)->toDateString());
        $this->assertSame('2027-02-28', ReminderCalendar::nextAr(CarbonImmutable::create(2010, 3, 31), $today)->toDateString()); // clamped
        $this->assertSame('2026-12-31', ReminderCalendar::nextAr(CarbonImmutable::create(2010, 1, 31), $today)->toDateString()); // Jan → Dec before
        // No reminder before the first anniversary.
        $this->assertSame('2027-11-20', ReminderCalendar::nextAr(CarbonImmutable::create(2026, 12, 20), $today)->toDateString());
    }

    public function test_sender_and_issues(): void
    {
        $this->assertSame('Firm B', (new Company(['ref_no' => 'K-A012']))->sender());
        $this->assertSame('Firm B', (new Company(['ref_no' => 'w-001']))->sender());
        $this->assertSame('Firm A', (new Company(['ref_no' => 'PLT-003']))->sender());
        $this->assertSame('Firm A', (new Company(['ref_no' => null]))->sender());
        $company = new Company(['name' => 'X', 'year_end' => null, 'secretary_name' => null, 'email' => null, 'in_listing' => true]);
        $this->assertSame(['no Y/E', 'no secretary', 'no email'], $company->issues());
    }

    public function test_master_listing_result_is_imported_and_logged(): void
    {
        $job = $this->deliver([
            $this->row('CONTOH TEST SDN. BHD.', '202001000001'),
            $this->row('DUMMY TRADING SDN. BHD.', '202001000002', ['Y/E' => '', 'Secretary Name' => 'LEE SAMPLE', 'Email' => 'not-an-email']),
        ]);

        $this->assertSame(2, Company::count());
        $company = Company::firstWhere('new_registration_no', '202001000001');
        $this->assertSame('2010-07-15', $company->incorporated_on->toDateString());
        $this->assertSame("Lot 1, Jalan Ujian,\nTaman Contoh", $company->registered_address);
        $this->assertNull(Company::firstWhere('new_registration_no', '202001000002')->email);
        $this->assertEqualsCanonicalizing(['TAN DUMMY', 'LEE SAMPLE'], Secretary::pluck('name')->all());

        $sync = ListingSync::sole();
        $this->assertSame(ListingSync::SUCCEEDED, $sync->status);
        $this->assertSame(2, $sync->record_count);
        $this->assertSame(2, $sync->added);
        // The job keeps a summary, not the clients' details.
        $this->assertArrayNotHasKey('rows', $job->result);
        $this->assertSame(2, $job->result['companies']);
        $this->assertStringContainsString('2 companies (2 new, 0 changed, 0 no longer listed)', Activity::where('kind', 'listing.sync')->sole()->summary);
    }

    public function test_second_read_reports_changes_and_companies_no_longer_listed(): void
    {
        $this->deliver([$this->row('CONTOH TEST SDN. BHD.', '202001000001'), $this->row('OLD DUMMY BHD.', '202001000003')]);
        $this->deliver([$this->row('CONTOH TEST SDN. BHD.', '202001000001', ['Email' => 'new@example.test'])]);

        $this->assertFalse(Company::firstWhere('new_registration_no', '202001000003')->in_listing);
        $last = Activity::where('kind', 'listing.sync')->latest('id')->first();
        $this->assertStringContainsString('1 companies (0 new, 1 changed, 1 no longer listed)', $last->summary);
        $this->assertSame(['email'], $last->details['changed']['CONTOH TEST SDN. BHD.']);
        $this->assertSame(['OLD DUMMY BHD.'], $last->details['no_longer_listed']);
    }

    public function test_failed_read_is_logged_and_not_imported(): void
    {
        [$worker, $token] = Worker::register('ai-pc');
        $sync = ListingImporter::queue('test');
        $auth = ['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.6.0'];
        $this->withHeaders($auth)->postJson('/api/worker/v1/claim', ['types' => ['comsec.master_listing']])->assertOk();
        $this->withHeaders($auth)->postJson("/api/worker/v1/jobs/{$sync->workerJob->uuid}/result", [
            'ok' => false, 'error' => ['kind' => 'failed', 'step' => 'export', 'reason' => '"Save As" did not appear within 30 s'],
        ])->assertOk();

        $this->assertSame(ListingSync::FAILED, $sync->fresh()->status);
        $this->assertSame(0, Company::count());
        $activity = Activity::sole();
        $this->assertSame(Activity::ERROR, $activity->outcome);
        $this->assertStringContainsString('"Save As" did not appear', $activity->summary);
    }

    public function test_sync_command_queues_once_and_respects_freshness(): void
    {
        $this->artisan('comsec:sync-listing')->assertSuccessful();
        $this->artisan('comsec:sync-listing')->expectsOutputToContain('already queued')->assertSuccessful();
        $this->assertSame(1, WorkerJob::where('type', 'comsec.master_listing')->count());

        ListingSync::query()->update(['status' => ListingSync::SUCCEEDED, 'finished_at' => now()->subHours(2)]);
        $this->artisan('comsec:sync-listing --if-stale')->expectsOutputToContain('up to date')->assertSuccessful();
        ListingSync::query()->update(['finished_at' => now()->subHours(30)]);
        $this->artisan('comsec:sync-listing --if-stale')->expectsOutputToContain('Queued')->assertSuccessful();
    }

    public function test_failed_read_is_not_retried_for_six_hours(): void
    {
        $job = WorkerJob::enqueue('comsec.master_listing', []);
        $job->update(['status' => WorkerJob::FAILED]);
        ListingSync::create(['worker_job_id' => $job->id, 'reason' => 'test', 'status' => ListingSync::FAILED, 'finished_at' => now()]);

        $this->artisan('comsec:sync-listing --if-stale')->expectsOutputToContain('retrying later')->assertSuccessful();
        $this->assertSame(1, WorkerJob::count());
    }

    public function test_pending_read_whose_job_ended_is_marked_failed(): void
    {
        $sync = ListingImporter::queue('test');
        $sync->workerJob->update(['status' => WorkerJob::FAILED, 'error' => ['kind' => 'lease_expired']]);

        $this->assertNull(ListingSync::pending());
        $this->assertSame(ListingSync::FAILED, $sync->fresh()->status);
    }

    public function test_lookup_results_are_logged(): void
    {
        [$worker, $token] = Worker::register('ai-pc');
        $auth = ['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.6.0'];
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'contoh', 'details' => true]);
        $this->withHeaders($auth)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertOk();
        $this->withHeaders($auth)->postJson("/api/worker/v1/jobs/{$job->uuid}/result", [
            'ok' => true, 'result' => ['company' => ['name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001']],
        ])->assertOk();

        $activity = Activity::sole();
        $this->assertSame('comsec.lookup', $activity->kind);
        $this->assertSame('CONTOH TEST SDN. BHD.', $activity->subject);
    }

    public function test_dashboard_pages(): void
    {
        $this->deliver([$this->row('CONTOH TEST SDN. BHD.', '202001000001'), $this->row('DUMMY TRADING SDN. BHD.', '202001000002', ['Y/E' => '', 'Ref No' => 'K-002'])]);

        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('ComSec data')->assertSee('2 active')->assertSee('1 without Y/E')->assertSee('Scan now');
        $this->get('/dashboard/activity')->assertOk()->assertSee("Master Listing read from ComSec's screens: 2 companies");
        $this->get('/dashboard/activity?kind=comsec.lookup')->assertOk()->assertDontSee('Master Listing read from');
        $this->get('/dashboard/companies')->assertOk()->assertSee('CONTOH TEST SDN. BHD.')->assertSee('Firm B')->assertSee('1/9/');
        $this->get('/dashboard/companies?issue=no-ye')->assertOk()->assertSee('DUMMY TRADING')->assertDontSee('CONTOH TEST');
        $this->get('/dashboard/secretaries')->assertOk()->assertSee('TAN DUMMY');
    }

    public function test_secretary_email_can_be_saved_and_listing_refreshed(): void
    {
        $secretary = Secretary::create(['name' => 'TAN DUMMY']);
        $this->post("/dashboard/secretaries/{$secretary->id}", ['email' => 'tan@example.test'])->assertRedirect();
        $this->assertSame('tan@example.test', $secretary->fresh()->email);
        $this->post("/dashboard/secretaries/{$secretary->id}", ['email' => 'not an email'])->assertSessionHasErrors('email');

        $this->post('/dashboard/listing/refresh')->assertRedirect();
        $this->post('/dashboard/listing/refresh')->assertRedirect();
        $this->assertSame(1, ListingSync::count());
    }

    public function test_dashboard_is_refused_from_other_machines(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.0.20'])->get('/dashboard')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.0.20'])->post('/dashboard/listing/refresh')->assertForbidden();
    }

    public function test_a_listing_without_a_column_is_not_imported(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no column Secretary Name');
        $row = $this->row('CONTOH TEST SDN. BHD.', '202001000001');
        unset($row['Secretary Name']);
        app(ListingImporter::class)->import([$row]);
    }

    public function test_the_whole_listing_row_is_kept_also_unused_columns(): void
    {
        app(ListingImporter::class)->import([$this->row('CONTOH TEST SDN. BHD.', '202001000001', ['Paid Up Capital' => ' 100,000 '])]);
        $company = Company::sole();
        $this->assertSame('not stored', $company->listing_row['Tax File No']);
        $this->assertSame('100,000', $company->listing_row['Paid Up Capital']);
        $this->assertSame('TAN DUMMY', $company->secretary_name);
    }
}
