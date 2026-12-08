<?php

namespace App\Jobs;

use App\Companies\CompanyRecords;
use App\Comsec\ComsecMirror;
use App\Documents\CompanyFolders;
use App\Documents\DocumentWriter;
use App\Forms\FormData;
use App\Forms\WordConverter;
use App\Forms\WordForm;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Document;
use App\Models\FormRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Throwable;

/**
 * Fills a run's forms for each of its companies (D-030), on the "forms" queue so the chat
 * is not held up. A company's data comes from the copy of ComSec's database when it is
 * recent (D-034), else from a full ComSec record read in the last FRESH_DAYS. With neither, a
 * read is queued and the run looks again in RECHECK_MINUTES, until every company is done or
 * the deadline passes. Then Word makes
 * the PDFs, and the chat gets one message: the forms of every company in one PDF and one zip.
 */
class ProcessFormRun implements ShouldQueue
{
    use Queueable;

    public const FRESH_DAYS = 7;

    public const RECHECK_MINUTES = 10;

    /** A company whose read failed this many times is left out (and named in the report). */
    private const MAX_READS = 3;

    public int $timeout = 3600;

    public int $tries = 1;

    /** Word makes the PDFs this many at a time. */
    private const PDF_BATCH = 10;

    /** A run with at least this many forms tells staff when the PDFs start. */
    private const TELL_FROM = 20;

    public function __construct(public int $runId)
    {
        $this->onQueue('forms');
    }

    public function handle(WordConverter $word, DocumentWriter $writer): void
    {
        $run = FormRun::find($this->runId);
        if (! $run || $run->status !== FormRun::RUNNING) {
            return;
        }
        // An old copy of ComSec's database is made again first, so the worker is not needed.
        $run->note('copying');
        $copyProblem = FormData::freshenCopy(app(ComsecMirror::class));
        $results = $run->results ?? [];
        $waiting = 0;
        $companies = Company::whereIn('id', $run->company_ids)->orderBy('name')->get();
        foreach ($companies as $n => $company) {
            $key = (string) $company->id;
            $run->note('filling', $n, $companies->count());
            if (isset($results[$key]['files']) || isset($results[$key]['skipped'])) {
                continue;
            }
            // The database copy if recent (D-034), else a recent full record; otherwise read ComSec first.
            $data = FormData::ready($company);
            if ($data === null) {
                $reads = (int) ($results[$key]['reads'] ?? 0);
                $pending = CompanyRecords::queueRead($company, count($run->company_ids) > 1);
                if ($pending === null || ($pending->wasRecentlyCreated && $reads >= self::MAX_READS)) {
                    $results[$key] = ['skipped' => $pending === null ? 'it has no registration number' : 'its ComSec record could not be read'];
                } else {
                    $results[$key] = ['reads' => $reads + ($pending->wasRecentlyCreated ? 1 : 0)];
                    $waiting++;
                }

                continue;
            }
            $results[$key] = $this->fill($run, $company, $data);
            $run->update(['results' => $results]);
        }
        $run->update(['results' => $results]);
        if ($waiting > 0 && now()->lt($run->deadline_at)) {
            // Staff are told once why nothing has arrived, and what to do about it.
            if (Cache::add("forms.run.{$run->id}.waiting", true, now()->addDays(8))) {
                $run->conversation?->say(($copyProblem ?? "The copy of ComSec's database is not recent enough to use.")
                    ." So {$waiting} ".($waiting === 1 ? 'company is' : 'companies are').' waiting for ComSec to be read through the worker. '
                    .'I check again every '.self::RECHECK_MINUTES.' minutes and send the forms when they are ready. '
                    .'If the worker is not running, press "Scan now" on the dashboard once the ComSec server PC is on, then ask me again.');
            }
            $run->note('waiting', $waiting, $companies->count());
            self::dispatch($run->id)->delay(now()->addMinutes(self::RECHECK_MINUTES));

            return;
        }
        $this->finish($run, $companies->keyBy('id'), $word, $writer);
    }

    /** A run that stops with an error says so, instead of leaving staff waiting. */
    public function failed(?Throwable $e): void
    {
        $run = FormRun::find($this->runId);
        if (! $run || $run->status !== FormRun::RUNNING) {
            return;
        }
        $progress = $run->progress();
        $run->update(['status' => FormRun::FAILED, 'finished_at' => now()]);
        $run->conversation?->say("⚠️ *{$run->title}* stopped with an error at this step: {$progress['step']}. "
            ."{$progress['filled']} of {$progress['companies']} companies were filled and nothing was sent. Ask me to run it again.");
        Activity::record('document', '"'.$run->title.'" stopped with an error', subject: $run->title, outcome: 'failed',
            details: ['form_run_id' => $run->id, 'error' => $e?->getMessage()]);
    }

    /** Fills every form of the run for one company. */
    private function fill(FormRun $run, Company $company, array $data): array
    {
        $disk = Storage::disk('local');
        $files = [];
        foreach ($run->forms as $i => $form) {
            try {
                $filled = WordForm::open($disk->path($form['template']));
                $gaps = $filled->fill($form['plan'], $data);
                $name = DocumentWriter::fileName(DocumentWriter::withCompany($form['file_name'], $company->name));
                $docx = "documents/{$run->conversation_id}/forms/{$run->id}/{$company->id}/{$i} {$name}.docx";
                $disk->makeDirectory(dirname($docx));
                $filled->save($disk->path($docx));
                $files[] = ['form' => $i, 'name' => $name, 'docx' => $docx, 'gaps' => $gaps];
            } catch (Throwable $e) {
                report($e);

                return ['skipped' => "the form could not be filled ({$e->getMessage()})"];
            }
        }

        return ['files' => $files, 'read_at' => $data['record_read_at'] ?? null];
    }

    private function finish(FormRun $run, $companies, WordConverter $word, DocumentWriter $writer): void
    {
        $disk = Storage::disk('local');
        $results = $run->results ?? [];
        // Companies still waiting at the deadline are reported, not filled.
        foreach ($results as $key => $result) {
            if (! isset($result['files']) && ! isset($result['skipped'])) {
                $results[$key] = ['skipped' => 'its ComSec record was not read in time (is the ComSec server PC on?)'];
            }
        }
        $pdfs = [];
        foreach ($results as $result) {
            foreach ($result['files'] ?? [] as $file) {
                $pdfs[$disk->path($file['docx'])] = $disk->path(preg_replace('/\.docx$/', '.pdf', $file['docx']));
            }
        }
        $conversation = $run->conversation;
        // A long run says where it is, since the PDFs are the slow part.
        if (count($pdfs) >= self::TELL_FROM) {
            $conversation->say('⏳ *'.$run->title.'*: the forms are filled. Word is now making the '.count($pdfs).' PDFs, about '
                .max(1, (int) ceil(count($pdfs) * 4 / 60)).' minutes, then I send them.');
        }
        // In batches, so the progress moves and one bad file does not cost the whole run.
        $made = [];
        foreach (array_chunk($pdfs, self::PDF_BATCH, true) as $batch) {
            $run->note('pdf', count($made), count($pdfs));
            $made += $word->toPdf($batch);
        }
        $documents = [];
        $byCompany = [];
        $gaps = [];
        foreach ($results as $key => $result) {
            $company = $companies[(int) $key] ?? null;
            foreach ($result['files'] ?? [] as $file) {
                $pdf = preg_replace('/\.docx$/', '.pdf', $file['docx']);
                $converted = $made[$disk->path($file['docx'])] ?? false;
                $documents[] = $byCompany[$key][] = Document::create([
                    'conversation_id' => $conversation->id,
                    'title' => $file['name'],
                    'file_name' => $file['name'],
                    'spec' => ['filled' => true, 'final' => true, 'set' => $run->title, 'company' => $company?->name, 'blocks' => []],
                    'unresolved' => $file['gaps'],
                    'pages' => $converted ? self::pages($disk->path($pdf)) : 0,
                    'docx_path' => $file['docx'],
                    'pdf_path' => $converted ? $pdf : '',
                ]);
                foreach ($file['gaps'] as $gap) {
                    $gaps[$gap][] = $company?->name;
                }
            }
        }
        $run->update(['results' => $results]);
        $filed = $this->file($run, $companies, $byCompany);
        $run->note('bundling');
        $run->update(['status' => FormRun::DONE, 'finished_at' => now()]);

        $filled = count(array_filter($results, fn ($r) => isset($r['files'])));
        $skipped = array_filter(array_map(fn ($r, $key) => isset($r['skipped']) ? ($companies[(int) $key]->name ?? "#{$key}").': '.$r['skipped'] : null, $results, array_keys($results)));
        $report = ["📝 *{$run->title}*: filled for {$filled} ".($filled === 1 ? 'company' : 'companies').'.'];
        if ($gaps) {
            $report[] = 'Left to fill by hand (highlighted): '.implode('; ', array_map(fn ($gap, $names) => $gap.' ('.self::names(array_unique($names)).')', array_keys($gaps), $gaps)).'.';
        }
        if ($skipped) {
            $report[] = 'Not filled: '.implode('; ', array_slice($skipped, 0, 10)).(count($skipped) > 10 ? '; and '.(count($skipped) - 10).' more' : '').'.';
        }
        if (in_array(false, $made, true)) {
            $report[] = 'Word could not make the PDF of some forms; their Word files are there.';
        }
        if ($filed) {
            $report[] = $filed;
        }
        $conversation->say(implode("\n", $report));
        Activity::record('document', "Filled \"{$run->title}\" for {$filled} companies", subject: $run->title, details: ['form_run_id' => $run->id]);

        if (count($documents) === 1) {
            $conversation->say("📄 *{$documents[0]->title}* (filled)", $documents[0]);

            return;
        }
        // Two sets: the companies whose forms are complete, and those with
        // details still to fill by hand; a company's forms stay together.
        $byCompany = collect($documents)->groupBy(fn (Document $d) => (string) ($d->spec['company'] ?? ''));
        [$needs, $complete] = $byCompany->partition(fn ($docs) => $docs->contains(fn (Document $d) => $d->unresolved !== []));
        $parts = $needs->isEmpty() || $complete->isEmpty() ? [[null, $byCompany]] : [['complete', $complete], ['needs details', $needs]];
        foreach ($parts as [$part, $group]) {
            $docs = $group->flatten()->all();
            $bundle = $writer->bundle($conversation, $docs, $part);
            $what = $part === 'needs details' ? 'with highlighted details to fill by hand' : ($part === 'complete' ? 'nothing left to fill' : 'filled');
            $conversation->say('📦 *'.$bundle->title.'* ('.count($docs).' forms for '.$group->count().' '.($group->count() === 1 ? 'company' : 'companies').", {$what}, ".$bundle->pages.' pages)', bundle: $bundle);
        }
    }

    /**
     * Saves each company's filled forms into its "1 Drafted" folder in Google Drive (D-035),
     * in a folder named after the run. Returns a line for the report, or null when off.
     *
     * @param  array<string, list<Document>>  $byCompany
     */
    private function file(FormRun $run, $companies, array $byCompany): ?string
    {
        $folders = app(CompanyFolders::class);
        if (! $folders->enabled() || $byCompany === []) {
            return null;
        }
        $failed = [];
        $where = null;
        foreach (array_keys($byCompany) as $n => $key) {
            $docs = $byCompany[$key];
            $company = $companies[(int) $key] ?? null;
            $run->note('saving', $n, count($byCompany));
            try {
                $where = $company ? $folders->saveDrafted($company, $run->title, $docs) : null;
            } catch (Throwable $e) {
                report($e);
                $failed[] = $company?->name ?? "#{$key}";
            }
        }
        $saved = count($byCompany) - count($failed);
        $line = $saved > 0 ? "Saved in each company's Google Drive folder ({$saved}): ".CompanyFolders::DRAFTED.' → '.basename((string) $where).'.' : '';

        return trim($line.($failed ? ' Not saved (Google Drive could not be written): '.self::names($failed).'.' : ''));
    }

    private static function pages(string $pdf): int
    {
        try {
            return (new Fpdi)->setSourceFile($pdf);
        } catch (Throwable) {
            return 0;
        }
    }

    /** @param  list<?string>  $names */
    private static function names(array $names): string
    {
        $names = array_values(array_filter($names));

        return count($names) <= 5 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 5)).' and '.(count($names) - 5).' more';
    }
}
