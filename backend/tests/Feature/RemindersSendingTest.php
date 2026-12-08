<?php

namespace Tests\Feature;

use App\Assistant\OfficeRecords;
use App\Jobs\RunRemindersNow;
use App\Models\Company;
use App\Models\Reminder;
use App\Models\ReminderMessage;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\Recipients;
use App\Reminders\ReminderRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/** Reminders step 3: planning, recipients, sending (test mode), safety. All data invented. */
class RemindersSendingTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kuala_Lumpur';

    protected function setUp(): void
    {
        parent::setUp();
        config(['reminders.mailer' => 'array', 'reminders.test_mode' => true, 'reminders.test_email' => 'test@example.test',
            'mail.from.address' => 'test@example.test', 'assistant.timezone' => self::TZ]);
        Secretary::create(['name' => 'TAN DUMMY', 'email' => 'tan@example.test']);
    }

    private function company(array $extra = []): Company
    {
        return Company::create([
            'name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'registration_no' => '100001-A',
            'ref_no' => 'A001', 'year_end' => 'Jun-2025', 'incorporated_on' => '2010-07-15', 'email' => 'info@contoh.test',
            'secretary_name' => 'TAN DUMMY', 'registered_address' => "Lot 1, Jalan Ujian,\nSabah", 'in_listing' => true, ...$extra,
        ]);
    }

    /** Switches reminders on as of $goLive and returns a runner. */
    private function runner(string $goLive = '2026-01-01'): ReminderRunner
    {
        Setting::put(ReminderRunner::ENABLED, true);
        Setting::put(ReminderRunner::GO_LIVE, $goLive);

        return app(ReminderRunner::class);
    }

    private function at(string $when): CarbonImmutable
    {
        return CarbonImmutable::parse($when, self::TZ);
    }

    /** @return list<SentMessage> */
    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
    }

    private function person(string $name, string $ic, ?string $email, string $address = 'Lot 9, Jalan Contoh'): array
    {
        [$a, $b, $c] = [substr($ic, 0, 6), substr($ic, 6, 2), substr($ic, 8)];

        return ['listed' => ['Name' => $name, 'Director Name' => $name], 'details' => [
            'txtName' => ['value' => $name], 'txtICNo0' => ['value' => $a], 'txtICNo1' => ['value' => $b], 'txtICNo2' => ['value' => $c],
            'txtEmail' => ['value' => (string) $email], 'txtAddress' => ['value' => $address],
            'txtPostCode' => ['value' => '88000'], 'txtTown' => ['value' => 'Kota Kinabalu'], 'cbState' => ['value' => 'Sabah'],
        ]];
    }

    public function test_planning_marks_reminders_before_go_live_done(): void
    {
        $this->company();
        $runner = $this->runner('2026-10-14');
        $runner->plan($this->at('2026-10-14'));

        // FS (Jun → 1 Sep) and AR (15/7 → 15/6) fell before go-live this year.
        $this->assertSame(Reminder::DONE, Reminder::where('type', 'fs')->where('due_on', '2026-09-01')->sole()->status);
        $this->assertSame(Reminder::DONE, Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole()->status);
        $this->assertSame(0, Reminder::where('status', Reminder::SCHEDULED)->count());

        // A week before next year's FS date it is planned as scheduled.
        $runner->plan($this->at('2027-08-26'));
        $this->assertSame(Reminder::SCHEDULED, Reminder::where('type', 'fs')->where('due_on', '2027-09-01')->sole()->status);
    }

    public function test_fs_reminder_is_sent_once_in_test_mode(): void
    {
        $company = $this->company();
        $runner = $this->runner();
        $runner->run($this->at('2026-09-01 09:30'));

        $reminder = Reminder::where('type', 'fs')->where('due_on', '2026-09-01')->sole();
        $this->assertSame(Reminder::SENT, $reminder->status);
        $message = $reminder->messages()->sole();
        $this->assertSame('info@contoh.test', $message->to_email);
        $this->assertSame(['tan@example.test'], $message->cc);
        $this->assertSame(['to' => ['test@example.test'], 'cc' => []], $message->sent_as);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $email = $sent[0]->getOriginalMessage();
        $this->assertSame('[TEST] Reminder: Financial Statement - CONTOH TEST SDN. BHD.', $email->getSubject());
        $this->assertSame('test@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame([], $email->getCc());
        $this->assertStringContainsString('To: info@contoh.test', $email->getTextBody());
        $this->assertCount(1, $email->getAttachments());

        // A second run sends nothing more.
        $runner->run($this->at('2026-09-01 10:30'));
        $this->assertCount(1, $this->sent());
    }

    public function test_nothing_is_sent_outside_office_hours_or_when_off(): void
    {
        $this->company();
        $runner = $this->runner();
        $runner->run($this->at('2026-09-01 07:00'));
        $this->assertCount(0, $this->sent());

        Setting::put(ReminderRunner::ENABLED, false);
        $runner->run($this->at('2026-09-01 10:00'));
        $this->assertCount(0, $this->sent());
    }

    public function test_ar_bo_waits_for_comsec_then_sends_one_email_per_address(): void
    {
        $this->company();
        $runner = $this->runner();
        $runner->run($this->at('2026-06-15 09:00'));

        $reminder = Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole();
        $this->assertSame(Reminder::COLLECTING, $reminder->status);
        $job = $reminder->workerJob;
        $this->assertSame(['company' => '202001000001', 'details' => true, 'members' => true], $job->payload);
        $this->assertCount(0, $this->sent());

        // The worker reads: ALI is a director and a member (two share rows), SITI a member
        // only, LEE a director without email.
        $job->update(['status' => WorkerJob::SUCCEEDED, 'result' => [
            'directors' => [$this->person('ALI BIN TEST', '800101125001', 'ali@example.test'), $this->person('LEE SAMPLE', '750303125002', null)],
            'members' => [$this->person('ALI BIN TEST', '800101125001', 'ali@example.test'), $this->person('SITI BINTI CONTOH', '850505125003', 'siti@example.test'),
                $this->person('ALI BIN TEST', '800101125001', 'ali@example.test')],
        ]]);
        $runner->run($this->at('2026-06-15 09:15'));

        $reminder->refresh();
        $this->assertSame(Reminder::SENT, $reminder->status);
        $byTo = $reminder->messages->keyBy('to_email');
        $this->assertSame(['info@contoh.test', 'ali@example.test', 'siti@example.test', 'tan@example.test'], $reminder->messages->pluck('to_email')->all());
        // The company: AR + both members' BO letters.
        $this->assertSame(['ar', 'bo', 'bo'], array_column($byTo['info@contoh.test']->letters, 'type'));
        // ALI (director and member): AR + his own BO in one email.
        $this->assertSame(['ar', 'bo'], array_column($byTo['ali@example.test']->letters, 'type'));
        $this->assertSame('ALI BIN TEST', $byTo['ali@example.test']->letters[1]['member']['name']);
        // SITI (member): her own BO only.
        $this->assertSame([['type' => 'bo', 'member' => ['name' => 'SITI BINTI CONTOH', 'address' => ['Lot 9, Jalan Contoh', '88000 Kota Kinabalu,', 'Sabah']]]], $byTo['siti@example.test']->letters);
        // The secretary is told LEE has no email.
        $this->assertSame(ReminderMessage::NOTICE, $byTo['tan@example.test']->kind);
        $this->assertStringContainsString('LEE SAMPLE (director)', $byTo['tan@example.test']->body);

        $this->assertCount(4, $this->sent());
        $this->assertCount(3, $this->sent()[0]->getOriginalMessage()->getAttachments());
    }

    public function test_no_members_or_failed_lookup_is_held(): void
    {
        $this->company();
        $runner = $this->runner();
        $runner->run($this->at('2026-06-15 09:00'));
        $reminder = Reminder::where('type', 'arbo')->where('due_on', '2026-06-15')->sole();
        $reminder->workerJob->update(['status' => WorkerJob::SUCCEEDED, 'result' => ['directors' => [], 'members' => []]]);
        $runner->run($this->at('2026-06-15 09:15'));
        $this->assertSame(Reminder::REVIEW, $reminder->fresh()->status);
        $this->assertStringContainsString('No members', $reminder->fresh()->note);
        $this->assertCount(0, $this->sent());
    }

    public function test_long_overdue_is_held_and_staff_can_release_it(): void
    {
        $this->company();
        $runner = $this->runner();
        // The PC was off: first run 20 days after the FS date.
        $runner->run($this->at('2026-09-21 09:00'));
        $reminder = Reminder::where('type', 'fs')->where('due_on', '2026-09-01')->sole();
        $this->assertSame(Reminder::REVIEW, $reminder->status);
        $this->assertCount(0, $this->sent());

        Queue::fake(); // the dashboard queues a run; run it here at a fixed time instead
        $this->post("/dashboard/reminders/{$reminder->id}/release")->assertRedirect();
        Queue::assertPushed(RunRemindersNow::class);
        $this->assertSame(Reminder::APPROVED, $reminder->fresh()->status);
        $runner->run($this->at('2026-09-21 10:00'));
        $this->assertSame(Reminder::SENT, $reminder->fresh()->status);
        $this->assertCount(1, $this->sent());
    }

    public function test_a_few_days_late_is_still_sent(): void
    {
        $this->company();
        $this->runner()->run($this->at('2026-09-05 09:00'));
        $this->assertSame(Reminder::SENT, Reminder::where('type', 'fs')->where('due_on', '2026-09-01')->sole()->status);
    }

    public function test_interrupted_send_is_held_not_resent(): void
    {
        $company = $this->company();
        $reminder = Reminder::create(['company_id' => $company->id, 'type' => 'fs', 'due_on' => '2026-09-01', 'status' => Reminder::SENDING]);
        $message = $reminder->messages()->create(['kind' => 'letters', 'to_email' => 'info@contoh.test', 'cc' => [], 'letters' => [['type' => 'fs']],
            'subject' => 'x', 'status' => ReminderMessage::SENDING]);
        ReminderMessage::whereKey($message->id)->update(['updated_at' => now()->subHour()]);

        $this->runner()->run($this->at('2026-09-01 10:00'));
        $this->assertSame(ReminderMessage::REVIEW, $message->fresh()->status);
        $this->assertSame(Reminder::REVIEW, $reminder->fresh()->status);
        $this->assertCount(0, $this->sent());
    }

    public function test_secretary_without_email_or_company_without_email(): void
    {
        Secretary::where('name', 'TAN DUMMY')->update(['email' => null]);
        $this->company();
        $this->runner()->run($this->at('2026-09-01 09:00'));
        $this->assertSame(Reminder::REVIEW, Reminder::where('type', 'fs')->where('due_on', '2026-09-01')->sole()->status);

        Secretary::where('name', 'TAN DUMMY')->update(['email' => 'tan@example.test']);
        $out = Recipients::forFs(new Company(['name' => 'X', 'email' => null]));
        $this->assertSame([], $out['emails']);
        $this->assertCount(1, $out['missing']);
    }

    public function test_daily_cap(): void
    {
        config(['reminders.daily_cap' => 1]);
        $this->company();
        $this->company(['name' => 'DUMMY TWO SDN. BHD.', 'new_registration_no' => '202001000002', 'email' => 'two@example.test']);
        $this->runner()->run($this->at('2026-09-01 09:00'));
        $this->assertCount(1, $this->sent());
        $this->assertSame(1, Reminder::where('type', 'fs')->where('status', Reminder::SCHEDULED)->count());
    }

    public function test_office_records_answers_when_a_reminder_was_sent(): void
    {
        $this->company();
        $this->runner()->run($this->at('2026-09-01 09:30'));

        $records = app(OfficeRecords::class)->search('contoh', null, null);
        $this->assertSame(['CONTOH TEST SDN. BHD.'], $records['companies_matched']);
        $fs = collect($records['reminders'])->firstWhere('reminder', 'FS');
        $this->assertSame('sent', $fs['status']);
        $this->assertSame('info@contoh.test', $fs['emails'][0]['to']);
        $this->assertSame(['test@example.test'], $fs['emails'][0]['test_mode_sent_to']);
    }

    public function test_send_test_now_fs_goes_only_to_the_test_address(): void
    {
        // Live mode, reminders off, at night: a test still runs, and only to the test address.
        config(['reminders.test_mode' => false, 'mail.mailers.gmail.username' => 'u', 'mail.mailers.gmail.password' => 'p']);
        $company = $this->company();
        Queue::fake();
        $this->post("/dashboard/companies/{$company->id}/test/fs")->assertRedirect()->assertSessionHas('status');
        Queue::assertPushed(RunRemindersNow::class);

        $runner = app(ReminderRunner::class);
        $runner->run($this->at('2026-10-14 22:00'));
        $test = Reminder::where('is_test', true)->sole();
        $this->assertSame(Reminder::SENT, $test->status);
        $this->assertSame('FS test', $test->label());
        $this->assertCount(1, $this->sent());
        $email = $this->sent()[0]->getOriginalMessage();
        $this->assertSame('[TEST] Reminder: Financial Statement - CONTOH TEST SDN. BHD.', $email->getSubject());
        $this->assertSame('test@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame([], $email->getCc());
        $this->assertStringContainsString('TEST (Send test now', $email->getTextBody());
        $this->assertStringContainsString('To: info@contoh.test', $email->getTextBody());

        // Not a real reminder: no real FS reminder is recorded or planned for the company.
        $this->assertNull($company->fresh()->latestReminder('fs'));
        $this->assertSame('sent', $company->fresh()->latestTest('fs')->status);
        $this->get('/dashboard/companies')->assertOk()->assertSee('FS test');

        // Testing again replaces the earlier test.
        $this->post("/dashboard/companies/{$company->id}/test/fs")->assertRedirect();
        $runner->run($this->at('2026-10-14 22:05'));
        $this->assertSame(1, Reminder::where('is_test', true)->count());
        $this->assertCount(2, $this->sent());
    }

    public function test_send_test_now_ar_bo_reads_comsec_first(): void
    {
        config(['mail.mailers.gmail.username' => 'u', 'mail.mailers.gmail.password' => 'p']);
        $company = $this->company();
        Queue::fake();
        $this->post("/dashboard/companies/{$company->id}/test/arbo")->assertRedirect();
        $runner = app(ReminderRunner::class);
        $runner->run($this->at('2026-10-14 08:00'));
        $test = Reminder::where('is_test', true)->sole();
        $this->assertSame(Reminder::COLLECTING, $test->status);
        $this->assertSame(['company' => '202001000001', 'details' => true, 'members' => true], $test->workerJob->payload);

        // A second click while it runs does not start another.
        $this->post("/dashboard/companies/{$company->id}/test/arbo")->assertSessionHas('status', fn ($s) => str_contains($s, 'still running'));
        $this->assertSame(1, Reminder::where('is_test', true)->count());

        // The worker's result triggers a run straight away.
        [, $token] = Worker::register('ai-pc');
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.8.3'])
            ->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertOk();
        Queue::fake();
        $this->postJson("/api/worker/v1/jobs/{$test->workerJob->uuid}/result", ['ok' => true, 'result' => [
            'directors' => [$this->person('ALI BIN TEST', '800101125001', 'ali@example.test')],
            'members' => [$this->person('ALI BIN TEST', '800101125001', 'ali@example.test')],
        ]])->assertOk();
        Queue::assertPushed(RunRemindersNow::class);

        $runner->run($this->at('2026-10-14 08:05'));
        $this->assertSame(Reminder::SENT, $test->fresh()->status);
        $this->assertCount(2, $this->sent()); // company and ALI, both to the test address
        foreach ($this->sent() as $sent) {
            $this->assertSame('test@example.test', $sent->getOriginalMessage()->getTo()[0]->getAddress());
        }
    }

    public function test_send_test_now_explains_what_is_missing(): void
    {
        config(['mail.mailers.gmail.username' => 'u', 'mail.mailers.gmail.password' => 'p']);
        Secretary::where('name', 'TAN DUMMY')->update(['email' => null]);
        $company = $this->company();
        $this->post("/dashboard/companies/{$company->id}/test/fs")->assertSessionHasErrors(['test' => 'Cannot test the FS reminder: The secretary TAN DUMMY has no email yet (Secretaries page).']);
        $this->assertSame(0, Reminder::count());
    }

    public function test_reminders_page_and_switch(): void
    {
        $this->company();
        $this->get('/dashboard/reminders')->assertOk()->assertSee('OFF')->assertSee('Test mode');
        $this->post('/dashboard/reminders/toggle')->assertRedirect();
        $this->assertTrue(ReminderRunner::enabled());
        $this->assertNotNull(Setting::get(ReminderRunner::GO_LIVE));
        $this->get('/dashboard/reminders')->assertOk()->assertSee('ON');
        $this->post('/dashboard/reminders/toggle')->assertRedirect();
        $this->assertFalse(ReminderRunner::enabled());
    }
}
