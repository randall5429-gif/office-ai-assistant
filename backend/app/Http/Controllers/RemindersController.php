<?php

namespace App\Http\Controllers;

use App\Jobs\RunRemindersNow;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Reminder;
use App\Models\ReminderMessage;
use App\Models\Secretary;
use App\Models\Setting;
use App\Reminders\ReminderRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** Dashboard → Reminders (REMINDERS.md §7): the switch, what needs attention, what is coming, what was sent. */
class RemindersController extends Controller
{
    public function index(): View
    {
        $today = ReminderRunner::today();
        $upcoming = [];
        foreach (Company::where('in_listing', true)->whereNotNull('secretary_name')->orderBy('name')->get() as $company) {
            foreach ([Reminder::FS => $company->nextFsReminder($today), Reminder::ARBO => $company->nextArReminder($today)] as $type => $due) {
                if ($due && $due->lte($today->addDays(7))) {
                    $upcoming[] = ['company' => $company, 'type' => Reminder::TYPES[$type], 'due' => $due];
                }
            }
        }
        usort($upcoming, fn ($a, $b) => $a['due'] <=> $b['due']);

        return view('dashboard.reminders', [
            'enabled' => ReminderRunner::enabled(),
            'goLive' => Setting::get(ReminderRunner::GO_LIVE),
            'testMode' => (bool) config('reminders.test_mode'),
            'testEmail' => config('reminders.test_email'),
            'mailConfigured' => filled(config('mail.mailers.gmail.username')) && filled(config('mail.mailers.gmail.password')),
            'review' => Reminder::where('status', Reminder::REVIEW)->with(['company', 'messages'])->orderBy('due_on')->get(),
            'inProgress' => Reminder::whereIn('status', [Reminder::COLLECTING, Reminder::SENDING, Reminder::APPROVED])->with('company')->orderBy('due_on')->get(),
            'upcoming' => $upcoming,
            'recent' => Reminder::whereIn('status', [Reminder::SENT, Reminder::DONE])->with(['company', 'messages'])
                ->latest('updated_at')->limit(50)->get(),
            'sentToday' => ReminderMessage::where('status', ReminderMessage::SENT)->where('sent_at', '>=', $today->utc())->count(),
            'dailyCap' => config('reminders.daily_cap'),
            'sendFrom' => config('reminders.send_from'),
            'sendUntil' => config('reminders.send_until'),
        ]);
    }

    public function toggle(): RedirectResponse
    {
        ReminderRunner::enabled() ? ReminderRunner::disable() : ReminderRunner::enable();

        return back()->with('status', ReminderRunner::enabled()
            ? 'Automatic reminders are ON. Reminders due before today are marked done; new ones are sent on their date.'
            : 'Automatic reminders are OFF. Nothing will be sent until they are switched on again.');
    }

    public function run(): RedirectResponse
    {
        RunRemindersNow::dispatch();

        return back()->with('status', 'A reminders run was started; refresh this page in a minute.');
    }

    /** Release a held reminder: unsent or failed emails go out on the next run (even if overdue). */
    public function release(Reminder $reminder): RedirectResponse
    {
        abort_unless($reminder->status === Reminder::REVIEW, 409);
        $reminder->messages()->whereIn('status', [ReminderMessage::FAILED, ReminderMessage::REVIEW])
            ->update(['status' => ReminderMessage::PENDING, 'error' => null]);
        $reminder->update(['status' => Reminder::APPROVED, 'note' => 'Released by staff on the dashboard.']);
        Activity::record('reminder', "{$reminder->label()} reminder released for sending by staff", company: $reminder->company);
        RunRemindersNow::dispatch();

        return back()->with('status', "The {$reminder->label()} reminder for {$reminder->company->name} will be sent on the next run.");
    }

    /** "Send test now" (Companies page): the company's FS or AR & BO reminder, only to the test address. */
    public function test(Company $company, string $type, ReminderRunner $runner): RedirectResponse
    {
        $label = Reminder::TYPES[$type];
        $problem = match (true) {
            ! filled(config('mail.mailers.gmail.username')) || ! filled(config('mail.mailers.gmail.password')) => 'Gmail is not set up in backend\.env yet.',
            blank($company->secretary_name) => "{$company->name} has no secretary in ComSec.",
            ! Secretary::firstWhere('name', $company->secretary_name)?->email => "The secretary {$company->secretary_name} has no email yet (Secretaries page).",
            $type === Reminder::FS && ! $company->yearEndMonth() => "{$company->name} has no Y/E in ComSec.",
            default => null,
        };
        if ($problem) {
            return back()->withErrors(['test' => "Cannot test the {$label} reminder: {$problem}"]);
        }
        if (! $runner->startTest($company, $type)) {
            return back()->with('status', "The {$label} test for {$company->name} is still running.");
        }
        RunRemindersNow::dispatch();

        return back()->with('status', "Testing the {$label} reminder for {$company->name}: it goes only to ".config('reminders.test_email')
            .($type === Reminder::ARBO ? ' after ComSec has been read (a few minutes).' : ' within a minute.')
            .' Refresh this page to see the result.');
    }

    /** Mark a held reminder as done (handled another way); it will not be sent. */
    public function markDone(Reminder $reminder): RedirectResponse
    {
        abort_unless($reminder->status === Reminder::REVIEW, 409);
        $reminder->update(['status' => Reminder::DONE, 'note' => 'Marked done by staff on the dashboard.']);
        Activity::record('reminder', "{$reminder->label()} reminder marked done by staff (not sent)", company: $reminder->company);

        return back()->with('status', "The {$reminder->label()} reminder for {$reminder->company->name} is marked done.");
    }
}
