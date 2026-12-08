<?php

namespace App\Reminders;

use App\Companies\CompanyRecords;
use App\Companies\ComsecServer;
use App\Comsec\ComsecData;
use App\Comsec\ComsecMirror;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Reminder;
use App\Models\ReminderMessage;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\WorkerJob;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Runs the automatic reminders (REMINDERS.md §3–§7). Called every 15 minutes and at
 * start-up (`reminders:run`); each run:
 *  1. marks emails left `sending` by a crash or power cut for review (never resent);
 *  2. plans reminder rows for every eligible company (those due before go-live: done);
 *  3. holds reminders more than 14 days overdue for review;
 *  4. within sending hours, sends what is due: FS straight away; AR & BO from the
 *     company's stored ComSec record if it is recent, otherwise after the worker has read
 *     the company's directors and members.
 * Sending is by date, not clock time, so a PC that was off sends late, not never.
 *
 * Tests ("Send test now" on the Companies page) run the same process for one company today,
 * whether reminders are on or off and at any hour, and send only to the test address.
 */
class ReminderRunner
{
    public const ENABLED = 'reminders.enabled';

    public const GO_LIVE = 'reminders.go_live_on';

    /** How long a reminder may be overdue before it is held for staff. */
    public const OVERDUE_DAYS = 14;

    /** How many days ahead of an AR & BO reminder its company is read in full. */
    public const READ_AHEAD_DAYS = 2;

    /** How long to wait for the worker's lookup before holding the reminder. */
    public const COLLECT_HOURS = 4;

    public function __construct(private ReminderLetters $letters) {}

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::ENABLED, false);
    }

    /** Switches reminders on (the first time sets go-live: earlier ones become "done"). */
    public static function enable(): void
    {
        Setting::put(self::ENABLED, true);
        if (! Setting::get(self::GO_LIVE)) {
            Setting::put(self::GO_LIVE, self::today()->toDateString());
        }
        Activity::record('reminder', 'Automatic reminders switched on'.(config('reminders.test_mode') ? ' (test mode)' : ''));
    }

    public static function disable(): void
    {
        Setting::put(self::ENABLED, false);
        Activity::record('reminder', 'Automatic reminders switched off', Activity::WARNING);
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('assistant.timezone'))->startOfDay();
    }

    /** @return array{planned: int, held: int, sent: int, collecting: int} counts, for the log */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('assistant.timezone'));
        $today = $now->startOfDay();
        $counts = ['planned' => 0, 'held' => 0, 'sent' => 0, 'collecting' => 0];
        $this->recoverInterrupted();
        foreach (Reminder::where('is_test', true)->whereIn('status', [Reminder::APPROVED, Reminder::COLLECTING])->with('company')->get() as $test) {
            $this->process($test, $now);
        }
        if (! self::enabled()) {
            return $counts;
        }
        $counts['planned'] = $this->plan($today);
        $this->readAhead($now);

        $due = Reminder::where('is_test', false)->where('status', Reminder::SCHEDULED)->where('due_on', '<=', $today->toDateString())->with('company')->get();
        foreach ($due as $reminder) {
            if ($reminder->due_on->lt($today->subDays(self::OVERDUE_DAYS))) {
                $this->hold($reminder, 'More than '.self::OVERDUE_DAYS.' days overdue (the PC may have been off); not sent automatically.');
                $counts['held']++;
            }
        }
        if (! $this->sendingHours($now)) {
            return $counts;
        }

        $ready = Reminder::where('is_test', false)->whereIn('status', [Reminder::SCHEDULED, Reminder::APPROVED, Reminder::COLLECTING])
            ->where('due_on', '<=', $today->toDateString())->with('company')->orderBy('due_on')->get();
        foreach ($ready as $reminder) {
            if ($this->dailyCapReached($now)) {
                break;
            }
            $outcome = $this->process($reminder, $now);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Creates the reminder rows due in the last year or the next 7 days, for companies in
     * the listing that have a secretary (FS also needs a Y/E). Rows due before go-live
     * are marked done, not sent. Returns how many rows were added.
     */
    public function plan(CarbonImmutable $today): int
    {
        $goLive = CarbonImmutable::parse(Setting::get(self::GO_LIVE, $today->toDateString()), config('assistant.timezone'))->startOfDay();
        $from = $today->subYear();
        $until = $today->addDays(7);
        $added = 0;
        $companies = Company::where('in_listing', true)->whereNotNull('secretary_name')->get();
        foreach ($companies as $company) {
            $dates = [];
            for ($year = $today->year - 1; $year <= $today->year + 1; $year++) {
                if ($month = $company->yearEndMonth()) {
                    $dates[] = [Reminder::FS, CarbonImmutable::create($year, ($month + 2) % 12 + 1, 1)];
                }
                if ($company->incorporated_on && $year > $company->incorporated_on->year) {
                    $dates[] = [Reminder::ARBO, ReminderCalendar::arForAnniversary($company->incorporated_on, $year)];
                }
            }
            foreach ($dates as [$type, $due]) {
                if ($due->lt($from) || $due->gt($until)) {
                    continue;
                }
                $reminder = Reminder::firstOrCreate(
                    ['company_id' => $company->id, 'type' => $type, 'is_test' => false, 'due_on' => $due->toDateString()],
                    $due->lt($goLive)
                        ? ['status' => Reminder::DONE, 'note' => 'Due before automatic reminders were switched on ('.$goLive->format('j/n/Y').').']
                        : ['status' => Reminder::SCHEDULED],
                );
                $added += $reminder->wasRecentlyCreated ? 1 : 0;
            }
        }

        return $added;
    }

    /**
     * Starts a test of a company's reminder ("Send test now"): due today, sent on the next
     * run only to the test address. An earlier test of the same type today is replaced.
     * Returns null if a test of that type is still in progress.
     */
    public function startTest(Company $company, string $type): ?Reminder
    {
        $today = self::today()->toDateString();
        $earlier = Reminder::where(['company_id' => $company->id, 'type' => $type, 'is_test' => true, 'due_on' => $today])->first();
        if ($earlier && in_array($earlier->status, [Reminder::APPROVED, Reminder::COLLECTING, Reminder::SENDING], true)) {
            return null;
        }
        if ($earlier) {
            $earlier->messages()->delete();
            $earlier->delete();
        }
        $test = Reminder::create(['company_id' => $company->id, 'type' => $type, 'is_test' => true, 'due_on' => $today,
            'status' => Reminder::APPROVED, 'note' => 'Test from the dashboard: sent only to '.config('reminders.test_email').'.']);
        Activity::record('reminder', "{$test->label()} reminder started from the dashboard (only to ".config('reminders.test_email').')', company: $company, details: ['reminder_id' => $test->id]);

        return $test;
    }

    /**
     * AR & BO letters need each member's address, which only a company's full record has:
     * read the companies with an AR & BO reminder due in the next READ_AHEAD_DAYS days in
     * the background, unless their stored record is recent.
     */
    private function readAhead(CarbonImmutable $now): void
    {
        $today = $now->startOfDay();
        Reminder::where('is_test', false)->where('type', Reminder::ARBO)->where('status', Reminder::SCHEDULED)
            ->whereBetween('due_on', [$today->toDateString(), $today->addDays(self::READ_AHEAD_DAYS)->toDateString()])
            ->with('company')->get()
            ->reject(fn (Reminder $r) => $r->company->hasFreshRecord($now) || $this->databaseRecord($r->company, $now))
            ->each(fn (Reminder $r) => CompanyRecords::queueRead($r->company, background: true));
    }

    /** One due reminder: returns sent | collecting | held. */
    public function process(Reminder $reminder, CarbonImmutable $now): string
    {
        $company = $reminder->company;
        $secretary = Secretary::firstWhere('name', $company->secretary_name);
        if (! $secretary?->email) {
            $this->hold($reminder, "The secretary {$company->secretary_name} has no email on the dashboard's Secretaries page.");

            return 'held';
        }

        // Emails already made (a retry from the dashboard): send what is still pending.
        if ($reminder->messages()->exists()) {
            return $this->send($reminder, ['emails' => [], 'missing' => []], $secretary->email, $now);
        }
        if ($reminder->type === Reminder::FS) {
            return $this->send($reminder, Recipients::forFs($company), $secretary->email, $now);
        }

        // AR & BO: the directors and members from the copy of ComSec's database (D-034) if it
        // is recent, without opening ComSec.
        if ($record = $this->databaseRecord($company, $now)) {
            return $this->sendRecipients($reminder, Recipients::forArBoFromDatabase($company, $record), $secretary->email, $now);
        }
        // Otherwise from the stored ComSec record if it is recent
        // (the scans read every company several times a day), otherwise the worker reads them first.
        if ($reminder->status !== Reminder::COLLECTING && $company->hasFreshRecord($now)) {
            return $this->sendArBo($reminder, $company->comsec_record, $secretary->email, $now);
        }
        if (in_array($reminder->status, [Reminder::SCHEDULED, Reminder::APPROVED], true) || ! $reminder->workerJob) {
            $job = CompanyRecords::queueRead($company, background: false);
            if (! $job) {
                $this->hold($reminder, 'The company has no registration number to look it up by.');

                return 'held';
            }
            $reminder->update(['status' => Reminder::COLLECTING, 'worker_job_id' => $job->id]);

            return 'collecting';
        }
        $job = $reminder->workerJob;
        if (in_array($job->status, [WorkerJob::QUEUED, WorkerJob::CLAIMED], true) && ComsecServer::downSince() && $company->comsec_record) {
            $reminder->update(['note' => 'ComSec could not reach its server, so the stored details read '
                .LocalTime::at($company->record_read_at).' were used.']);

            return $this->sendArBo($reminder, $company->comsec_record, $secretary->email, $now);
        }
        if (in_array($job->status, [WorkerJob::QUEUED, WorkerJob::CLAIMED], true)) {
            if ($job->created_at->lt($now->subHours(self::COLLECT_HOURS))) {
                $this->hold($reminder, 'The worker has not read the company from ComSec after '.self::COLLECT_HOURS.' hours.');

                return 'held';
            }

            return 'collecting';
        }
        if ($job->status !== WorkerJob::SUCCEEDED) {
            $this->hold($reminder, 'Reading the company from ComSec failed: '.(($job->error['reason'] ?? null) ?: ($job->error['kind'] ?? 'unknown')));

            return 'held';
        }
        // A scan read keeps only a summary on the job; its record is on the company.
        $record = isset($job->result['directors']) ? $job->result : ($company->fresh()->comsec_record ?? []);

        return $this->sendArBo($reminder, $record, $secretary->email, $now);
    }

    private function sendArBo(Reminder $reminder, array $record, string $secretaryEmail, CarbonImmutable $now): string
    {
        return $this->sendRecipients($reminder, Recipients::forArBo($reminder->company, $record), $secretaryEmail, $now);
    }

    /**
     * A company's record from the copy of ComSec's database, if the copy was made within
     * CompanyRecords::FRESH_HOURS (the scans copy it three times a day) and has the company.
     */
    private function databaseRecord(Company $company, CarbonImmutable $now): ?array
    {
        $copied = ComsecMirror::status()['refreshed_at'] ?? null;
        if (! $copied || CarbonImmutable::parse($copied)->lt($now->subHours(CompanyRecords::FRESH_HOURS))) {
            return null;
        }
        $comsec = ComsecData::current();
        $compId = $comsec?->compId($company);

        return $compId !== null ? $comsec->record($compId) : null;
    }

    private function sendRecipients(Reminder $reminder, array $recipients, string $secretaryEmail, CarbonImmutable $now): string
    {
        if ($recipients['members'] === []) {
            $this->hold($reminder, 'No members were read from ComSec, so no Beneficial Ownership letters could be made.');

            return 'held';
        }

        return $this->send($reminder, $recipients, $secretaryEmail, $now);
    }

    /** Creates the reminder's emails (once) and sends those still pending. */
    private function send(Reminder $reminder, array $recipients, string $secretaryEmail, CarbonImmutable $now): string
    {
        $company = $reminder->company;
        $firm = ReminderLetters::letterhead(ReminderLetters::firmFor($company));
        if ($reminder->messages()->doesntExist()) {
            foreach ($recipients['emails'] as $r) {
                $reminder->messages()->create([
                    'kind' => ReminderMessage::LETTERS, 'to_email' => $r['email'], 'to_name' => implode(', ', $r['names']),
                    'roles' => $r['roles'], 'cc' => [$secretaryEmail], 'letters' => $r['letters'],
                    'subject' => $this->subject($reminder),
                ]);
            }
            if ($recipients['missing']) {
                $reminder->messages()->create([
                    'kind' => ReminderMessage::NOTICE, 'to_email' => $secretaryEmail, 'to_name' => $company->secretary_name,
                    'roles' => ['secretary'], 'cc' => [], 'letters' => [],
                    'subject' => "No email for a reminder: {$company->name}",
                    'body' => "The {$reminder->label()} reminder for {$company->name} (due {$reminder->due_on->format('j/n/Y')}) could not be emailed to:\n- "
                        .implode("\n- ", $recipients['missing'])."\n\nTheir email is missing in ComSec.",
                ]);
            }
        }
        $reminder->update(['status' => Reminder::SENDING]);

        foreach ($reminder->messages()->where('status', ReminderMessage::PENDING)->get() as $message) {
            $this->deliver($message, $firm, $now);
        }

        $statuses = $reminder->messages()->pluck('status');
        if ($statuses->every(fn ($s) => $s === ReminderMessage::SENT)) {
            $reminder->update(['status' => Reminder::SENT, 'sent_at' => now()]);
            $to = $reminder->messages()->where('kind', ReminderMessage::LETTERS)->pluck('to_email')->implode(', ');
            $notices = $reminder->messages()->where('kind', ReminderMessage::NOTICE)->count();
            Activity::record('reminder', "{$reminder->label()} reminder sent to ".($to ?: 'nobody (no emails)')
                ."; CC {$secretaryEmail}".($notices ? '; the secretary was told of missing emails' : '')
                .($reminder->sendsToTestAddress() ? ' [test: all to '.config('reminders.test_email').']' : ''),
                company: $company, details: ['reminder_id' => $reminder->id]);

            return 'sent';
        }
        $this->hold($reminder, 'Some emails were not sent; see the reminder on the dashboard.');

        return 'held';
    }

    /** Sends one email at most once: `sending` is saved before the SMTP call. */
    private function deliver(ReminderMessage $message, array $firm, CarbonImmutable $now): void
    {
        $reminder = $message->reminder;
        $company = $reminder->company;
        $test = $reminder->sendsToTestAddress();
        $to = $test ? [config('reminders.test_email')] : [$message->to_email];
        $cc = $test ? [] : ($message->cc ?? []);
        $message->update(['status' => ReminderMessage::SENDING, 'sent_as' => ['to' => $to, 'cc' => $cc]]);
        try {
            $attachments = $this->attachments($message, $company, $now);
            $body = $this->body($message, $company, $firm, $attachments);
            if ($test) {
                $body = ($reminder->is_test ? 'TEST (Send test now on the dashboard)' : 'TEST MODE').": this email would have gone to\n  To: {$message->to_email}\n  CC: "
                    .(implode(', ', $message->cc ?? []) ?: '-')."\n\n".$body;
            }
            Mail::mailer(config('reminders.mailer'))->raw($body, function ($mail) use ($message, $to, $cc, $firm, $attachments, $test) {
                $mail->from(config('mail.from.address'), $firm['name'])
                    ->to($to)
                    ->subject(($test ? '[TEST] ' : '').$message->subject);
                if ($cc) {
                    $mail->cc($cc);
                }
                if ($firm['email'] ?? null) {
                    $mail->replyTo($firm['email'], $firm['name']);
                }
                foreach ($attachments as $name => $pdf) {
                    $mail->attachData($pdf, $name, ['mime' => 'application/pdf']);
                }
            });
            $message->update(['status' => ReminderMessage::SENT, 'sent_at' => now()]);
        } catch (Throwable $e) {
            report($e);
            $message->update(['status' => ReminderMessage::FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
    }

    /** @return array<string, string> file name → PDF */
    private function attachments(ReminderMessage $message, Company $company, CarbonImmutable $now): array
    {
        $files = [];
        foreach ($message->letters as $letter) {
            [$name, $pdf] = match ($letter['type']) {
                'fs' => [ReminderLetters::TITLES['fs'], $this->letters->financialStatement($company, $now)],
                'ar' => [ReminderLetters::TITLES['ar'], $this->letters->annualReturn($company, $now)],
                'bo' => [ReminderLetters::TITLES['bo'].' - '.$letter['member']['name'], $this->letters->beneficialOwnership($company, $letter['member'], $now)],
            };
            $files[preg_replace('/[^\pL\pN .,()&@\'-]+/u', '', "{$name} - {$company->name}").'.pdf'] = $pdf;
        }

        return $files;
    }

    private function subject(Reminder $reminder): string
    {
        return ($reminder->type === Reminder::FS ? 'Reminder: Financial Statement' : 'Reminder: Annual Return and Beneficial Ownership')
            .' - '.$reminder->company->name;
    }

    private function body(ReminderMessage $message, Company $company, array $firm, array $attachments): string
    {
        $sign = "\n\nThank you.\n\n{$company->secretary_name}\n{$firm['name']}\nTel: {$firm['tel']}  Email: {$firm['email']}\n\nThis is a computer-generated email.";
        if ($message->kind === ReminderMessage::NOTICE) {
            return "Dear {$company->secretary_name},\n\n{$message->body}".$sign;
        }

        return "Dear Customer,\n\nPlease find attached our reminder letter(s) for {$company->name}:\n- "
            .implode("\n- ", array_map(fn ($n) => preg_replace('/\.pdf$/', '', $n), array_keys($attachments)))
            ."\n\nYour immediate attention to the above matter is greatly appreciated. Please do not hesitate to contact us for further clarification."
            .$sign;
    }

    private function hold(Reminder $reminder, string $why): void
    {
        $reminder->update(['status' => Reminder::REVIEW, 'note' => $why]);
        Activity::record('reminder', "{$reminder->label()} reminder held for review: {$why}", Activity::WARNING, $reminder->company, ['reminder_id' => $reminder->id]);
    }

    /** Emails left `sending` (a crash or power cut mid-send) may or may not have gone. */
    private function recoverInterrupted(): void
    {
        foreach (ReminderMessage::where('status', ReminderMessage::SENDING)->where('updated_at', '<', now()->subMinutes(10))->get() as $message) {
            $message->update(['status' => ReminderMessage::REVIEW, 'error' => 'Interrupted while sending; it may or may not have been sent. Not resent automatically.']);
            $this->hold($message->reminder, 'An email was interrupted while sending (power cut or crash); check whether it arrived before resending.');
        }
    }

    private function sendingHours(CarbonImmutable $now): bool
    {
        [$from, $until] = [config('reminders.send_from'), config('reminders.send_until')];

        return $now->format('H:i') >= $from && $now->format('H:i') < $until;
    }

    private function dailyCapReached(CarbonImmutable $now): bool
    {
        $start = $now->startOfDay()->utc();

        return ReminderMessage::where('status', ReminderMessage::SENT)->where('sent_at', '>=', $start)->count() >= config('reminders.daily_cap');
    }
}
