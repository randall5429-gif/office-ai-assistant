<?php

namespace App\Assistant;

use App\Models\Activity;
use App\Models\Company;
use App\Models\FormRun;
use App\Models\Reminder;
use App\Reminders\ReminderRunner;
use Carbon\CarbonImmutable;

/**
 * The assistant's read-only view of what the AI PC has done (D-021, REMINDERS.md §7a):
 * reminders sent or held, what is coming up, and the activity log. It cannot send,
 * change or release anything.
 */
class OfficeRecords
{
    /**
     * @param  ?string  $company  part of a company name, ref or registration number
     * @param  ?string  $from  YYYY-MM-DD (office date), default 30 days ago
     * @param  ?string  $to  YYYY-MM-DD (office date), default today
     */
    public function search(?string $company, ?string $from, ?string $to): array
    {
        $tz = config('assistant.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $fromDate = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : $today->subDays(30);
        $toDate = $to ? CarbonImmutable::parse($to, $tz)->endOfDay() : $today->endOfDay();

        $companies = null;
        if ($company = trim((string) $company)) {
            $companies = Company::where(fn ($q) => $q->where('name', 'like', "%{$company}%")
                ->orWhere('ref_no', 'like', "%{$company}%")
                ->orWhere('new_registration_no', 'like', "%{$company}%")
                ->orWhere('registration_no', 'like', "%{$company}%"))
                ->limit(10)->get();
        }

        $reminders = Reminder::with(['company', 'messages'])
            ->when($companies, fn ($q) => $q->whereIn('company_id', $companies->pluck('id')))
            ->when(! $companies, fn ($q) => $q->whereBetween('updated_at', [$fromDate->utc(), $toDate->utc()]))
            ->latest('due_on')->limit(30)->get()
            ->map(fn (Reminder $r) => [
                'company' => $r->company->name,
                'reminder' => $r->label(),
                'due' => $r->due_on->format('j/n/Y'),
                'status' => $r->status,
                'sent_at' => $r->sent_at?->timezone($tz)->format('j/n/Y g:i a'),
                'note' => $r->note,
                'emails' => $r->messages->map(fn ($m) => [
                    'to' => $m->to_email, 'cc' => $m->cc, 'kind' => $m->kind,
                    'letters' => array_map(fn ($l) => $l['type'].(isset($l['member']) ? ' ('.$l['member']['name'].')' : ''), $m->letters),
                    'status' => $m->status,
                    'sent_at' => $m->sent_at?->timezone($tz)->format('j/n/Y g:i a'),
                    'test_mode_sent_to' => $m->sent_as && ($m->sent_as['to'] ?? null) !== [$m->to_email] ? $m->sent_as['to'] : null,
                ])->all(),
            ])->all();

        $upcoming = [];
        foreach (($companies ?? Company::where('in_listing', true)->whereNotNull('secretary_name')->get()) as $c) {
            foreach (['FS' => $c->nextFsReminder($today), 'AR & BO' => $c->nextArReminder($today)] as $type => $due) {
                if ($due && ($companies || $due->lte($today->addDays(7)))) {
                    $upcoming[] = ['company' => $c->name, 'reminder' => $type, 'due' => $due->format('j/n/Y'), 'sender' => $c->sender()];
                }
            }
        }

        $activity = Activity::query()
            ->when($companies, fn ($q) => $q->where(fn ($w) => $w->whereIn('company_id', $companies->pluck('id'))
                ->orWhere(fn ($s) => $companies->each(fn ($c) => $s->orWhere('subject', 'like', "%{$c->name}%")))))
            ->whereBetween('occurred_at', [$fromDate->utc(), $toDate->utc()])
            ->latest('occurred_at')->limit(30)->get()
            ->map(fn (Activity $a) => [
                'when' => $a->occurred_at->timezone($tz)->format('j/n/Y g:i a'),
                'what' => $a->kindLabel(), 'subject' => $a->subject, 'summary' => $a->summary, 'outcome' => $a->outcome,
            ])->all();

        return [
            'ok' => true,
            'today' => $today->format('j/n/Y'),
            'automatic_reminders' => ReminderRunner::enabled() ? 'on' : 'off',
            'test_mode' => (bool) config('reminders.test_mode'),
            'companies_matched' => $companies?->pluck('name')->all(),
            'reminders' => $reminders,
            'upcoming' => $upcoming,
            'activity' => $activity,
            'form_runs' => FormRun::current(),
        ];
    }
}
