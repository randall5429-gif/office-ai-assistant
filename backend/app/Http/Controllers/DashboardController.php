<?php

namespace App\Http\Controllers;

use App\Assistant\Precedents;
use App\Companies\CompanyRecords;
use App\Companies\ComsecServer;
use App\Companies\PersonalListingImporter;
use App\Comsec\ComsecMirror;
use App\Documents\DocxRenderer;
use App\Jobs\RefreshComsecMirror;
use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyPerson;
use App\Models\FormRun;
use App\Models\FormTemplate;
use App\Models\ListingSync;
use App\Models\Secretary;
use App\Models\Setting;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use App\Reminders\ReminderLetters;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The AI PC's dashboard (D-021 / REMINDERS.md §7a): what the AI PC did and when, the
 * companies from ComSec's Master Listing, and the secretaries' emails. This PC only.
 */
class DashboardController extends Controller
{
    /** Copies ComSec's database now, in the background (D-032). */
    public function copyComsec(): RedirectResponse
    {
        RefreshComsecMirror::dispatch('dashboard');

        return back()->with('status', "Copying ComSec's database in the background; refresh this page in a minute.");
    }

    public function home(): View
    {
        $worker = Worker::where('enabled', true)->latest('last_seen_at')->first();
        $online = $worker?->last_seen_at?->gt(now()->subSeconds(config('assistant.worker_online_seconds'))) ?? false;
        $companies = Company::where('in_listing', true)->get();

        return view('dashboard.home', [
            'worker' => $worker,
            'workerOnline' => $online,
            'comsecState' => $worker?->last_status['comsec']['state'] ?? null,
            'lastSync' => ListingSync::lastSucceeded(),
            'lastAttempt' => ListingSync::latest('id')->first(),
            'pendingSync' => ListingSync::pending(),
            'records' => CompanyRecords::status(),
            'mirror' => (function () {
                $status = ComsecMirror::status();

                return [
                    'configured' => app(ComsecMirror::class)->configured(),
                    'refreshed_at' => isset($status['refreshed_at']) ? CarbonImmutable::parse($status['refreshed_at']) : null,
                    'tables' => $status['tables'] ?? 0, 'rows' => $status['rows'] ?? 0, 'seconds' => $status['seconds'] ?? null,
                    'error' => $status['error'] ?? null,
                    'failed_at' => isset($status['failed_at']) ? CarbonImmutable::parse($status['failed_at']) : null,
                ];
            })(),
            'people' => ['rows' => CompanyPerson::count(), 'read_at' => ($at = Setting::get(PersonalListingImporter::READ_AT)) ? CarbonImmutable::parse($at) : null,
                'pending' => PersonalListingImporter::pending()],
            'serverDownSince' => ComsecServer::downSince(),
            'serverProblem' => ComsecServer::problem(),
            'serverRetryAt' => ComsecServer::retryAt(),
            'claudeConfigured' => filled(config('assistant.api_key')),
            'savedForms' => FormTemplate::orderBy('name')->get(),
            'formRuns' => FormRun::current(),
            'counts' => [
                'companies' => $companies->count(),
                'no_ye' => $companies->filter(fn ($c) => ! $c->yearEndMonth())->count(),
                'no_secretary' => $companies->filter(fn ($c) => blank($c->secretary_name))->count(),
                'no_email' => $companies->filter(fn ($c) => blank($c->email))->count(),
                'secretaries_without_email' => Secretary::whereNull('email')->count(),
            ],
            'activities' => Activity::latest('occurred_at')->latest('id')->limit(15)->get(),
        ]);
    }

    public function activity(Request $request): View
    {
        $query = Activity::query()->latest('occurred_at')->latest('id');
        if ($kind = $request->query('kind')) {
            $query->where('kind', $kind);
        }
        if ($search = trim((string) $request->query('q'))) {
            $query->where(fn ($q) => $q->where('subject', 'like', "%{$search}%")->orWhere('summary', 'like', "%{$search}%"));
        }
        // Dates typed on the page are office dates; stored times are UTC.
        $tz = config('assistant.timezone');
        if ($from = $request->date('from', 'Y-m-d', $tz)) {
            $query->where('occurred_at', '>=', $from->startOfDay()->utc());
        }
        if ($to = $request->date('to', 'Y-m-d', $tz)) {
            $query->where('occurred_at', '<=', $to->endOfDay()->utc());
        }

        return view('dashboard.activity', [
            'activities' => $query->paginate(50)->withQueryString(),
            'kinds' => Activity::KINDS,
        ]);
    }

    public function companies(Request $request): View
    {
        $query = Company::query()->with('reminders')->withCount('people')->orderByDesc('in_listing')->orderBy('name');
        if ($search = trim((string) $request->query('q'))) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('ref_no', 'like', "%{$search}%")
                ->orWhere('new_registration_no', 'like', "%{$search}%")
                ->orWhere('registration_no', 'like', "%{$search}%"));
        }
        $issue = $request->query('issue');
        $companies = $query->get()->filter(fn (Company $c) => match ($issue) {
            'no-ye' => ! $c->yearEndMonth() && $c->in_listing,
            'no-secretary' => blank($c->secretary_name) && $c->in_listing,
            'no-email' => blank($c->email) && $c->in_listing,
            'not-listed' => ! $c->in_listing,
            default => true,
        });

        $reading = WorkerJob::where('type', 'comsec.lookup')->whereIn('status', [WorkerJob::QUEUED, WorkerJob::CLAIMED])
            ->whereNotNull('company_id')->get()->keyBy('company_id');

        return view('dashboard.companies', ['companies' => $companies, 'issue' => $issue, 'search' => $search, 'reading' => $reading]);
    }

    /** Letters: the documents the assistant can draft, from the office's precedents (D-024). */
    public function letters(Precedents $precedents): View
    {
        return view('dashboard.letters', ['matters' => $precedents->catalogue()]);
    }

    /** The office's procedure as a Word file: the steps, the menu, and every event. */
    public function sop(Precedents $precedents, DocxRenderer $word): BinaryFileResponse
    {
        $path = storage_path('app/private/Office AI assistant - SOP.docx');
        $word->render($precedents->sopDocument(), $path);

        return response()->download($path)->deleteFileAfterSend();
    }

    public function secretaries(): View
    {
        return view('dashboard.secretaries', [
            'secretaries' => Secretary::withCount(['companies' => fn ($q) => $q->where('in_listing', true)])->orderBy('name')->get(),
        ]);
    }

    public function updateSecretary(Request $request, Secretary $secretary): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:200'],
            'mia_no' => ['nullable', 'string', 'max:30'],
            'practising_certificate_no' => ['nullable', 'string', 'max:30'],
        ]);
        $secretary->update([
            'email' => $data['email'] ?: null,
            'mia_no' => trim((string) ($data['mia_no'] ?? '')) ?: null,
            'practising_certificate_no' => trim((string) ($data['practising_certificate_no'] ?? '')) ?: null,
        ]);

        return back()->with('status', "Saved {$secretary->name}'s details.");
    }

    /**
     * A reminder letter for a company as it would be sent on its next due date (or
     * ?date=YYYY-MM-DD), to check the wording and layout. The BO letter uses a sample
     * member until members are read from ComSec (REMINDERS.md step 3).
     */
    public function letter(Request $request, Company $company, string $type, ReminderLetters $letters): Response
    {
        $tz = config('assistant.timezone');
        $date = $request->date('date', 'Y-m-d', $tz)
            ?? ($type === ReminderLetters::FS ? $company->nextFsReminder(now($tz)) : $company->nextArReminder(now($tz)))
            ?? now($tz);
        try {
            $pdf = match ($type) {
                ReminderLetters::FS => $letters->financialStatement($company, $date),
                ReminderLetters::AR => $letters->annualReturn($company, $date),
                ReminderLetters::BO => $letters->beneficialOwnership($company, [
                    'name' => '[Member name — sample]',
                    'address' => ["[Member's address — sample]"],
                ], $date),
            };
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        $file = ReminderLetters::TITLES[$type].' - '.preg_replace('/[^\pL\pN .()-]+/u', '', $company->name).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$file.'"',
        ]);
    }

    /** "Scan now": the Master Listing and Personal Listing. */
    public function scan(): RedirectResponse
    {
        CompanyRecords::scan('dashboard');

        return back()->with('status', CompanyRecords::fromDatabase()
            ? "Scan started: copying ComSec's database and building the Master Listing and Personal Listing from it (about 2 minutes)."
            : 'Scan started: the Master Listing and Personal Listing are queued for the worker (about 25 minutes).');
    }

    /** "Read Personal Listing": only the people, without the Master Listing (about 15 minutes). */
    public function readPeople(): RedirectResponse
    {
        if (CompanyRecords::fromDatabase()) {
            CompanyRecords::scan('dashboard');

            return back()->with('status', "Copying ComSec's database and building both listings from it (about 2 minutes).");
        }
        $pending = PersonalListingImporter::pending();
        PersonalListingImporter::queue();

        return back()->with('status', $pending
            ? 'A Personal Listing read is already waiting for the worker.'
            : 'Personal Listing read queued. The worker does it next (about 15 minutes).');
    }

    /** "Read now" for one company: its full record from ComSec, ahead of any scan reads. */
    public function readCompany(Company $company): RedirectResponse
    {
        $job = CompanyRecords::queueRead($company, background: false);

        return back()->with('status', $job
            ? "{$company->name} will be read from ComSec next (about 2 minutes once the worker starts it)."
            : "{$company->name} has no registration number to look it up by.");
    }

    public function refreshListing(): RedirectResponse
    {
        if (CompanyRecords::fromDatabase()) {
            CompanyRecords::scan('dashboard');

            return back()->with('status', "Copying ComSec's database and building both listings from it (about 2 minutes).");
        }
        $pending = ListingSync::pending();
        ListingImporter::queue('dashboard');

        return back()->with('status', $pending
            ? 'A Master Listing read is already waiting for the worker.'
            : 'Master Listing read queued. The worker will do it next (it takes a few minutes).');
    }
}
