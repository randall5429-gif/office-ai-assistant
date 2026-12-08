<?php

namespace App\Jobs;

use App\Documents\CompanyFolders;
use App\Documents\DocumentWriter;
use App\Documents\MailMerge;
use App\Models\Activity;
use App\Models\Document;
use App\Models\MergeRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Makes a mail merge's documents in the background (D-038), on the "forms" queue, then posts
 * them as two sets: rows with nothing missing, and rows still needing details. A row's documents
 * stay together. With FINALS it issues the complete rows' final copies and files them.
 */
class ProcessMergeRun implements ShouldQueue
{
    use Queueable;

    public const DRAFTS = 'drafts';

    public const FINALS = 'finals';

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $runId, public string $mode = self::DRAFTS)
    {
        $this->onQueue('forms');
    }

    public function handle(DocumentWriter $writer): void
    {
        $run = MergeRun::find($this->runId);
        if (! $run) {
            return;
        }
        try {
            $this->mode === self::FINALS ? $this->finals($run, $writer) : $this->drafts($run, $writer);
        } catch (Throwable $e) {
            report($e);
            $run->conversation->say("⚠️ *{$run->title}*: the documents could not all be made ({$e->getMessage()}).");
            Activity::record('document', "Mail merge \"{$run->title}\" failed: {$e->getMessage()}", Activity::ERROR, subject: $run->title);
        }
        $run->update(['status' => MergeRun::DONE, 'finished_at' => now()]);
    }

    private function drafts(MergeRun $run, DocumentWriter $writer): void
    {
        $conversation = $run->conversation;
        $byRow = [];
        foreach ($run->rows as $row) {
            foreach ($run->templates as $template) {
                if (MailMerge::applies($template, $row)) {
                    $byRow[$row['ref']][] = $writer->write($conversation, MailMerge::fill($template, $row, $run->title));
                }
            }
        }
        $run->update(['results' => [...($run->results ?? []), 'documents' => array_map(fn ($docs) => array_map(fn (Document $d) => $d->id, $docs), $byRow)]]);

        $rows = collect($byRow)->map(fn ($docs) => collect($docs));
        [$needs, $complete] = $rows->partition(fn (Collection $docs) => $docs->contains(fn (Document $d) => $d->unresolved !== []));
        $gaps = [];
        foreach ($needs as $docs) {
            foreach ($docs->flatMap(fn (Document $d) => $d->unresolved)->unique() as $gap) {
                $gaps[$gap] = ($gaps[$gap] ?? 0) + 1;
            }
        }
        $report = ["📝 *{$run->title}*: made ".$rows->flatten()->count().' documents for '.$rows->count().' rows.'];
        if ($gaps) {
            arsort($gaps);
            $report[] = 'Still missing: '.implode('; ', array_map(fn ($gap, $n) => "{$gap} ({$n} ".($n === 1 ? 'row' : 'rows').')', array_keys($gaps), $gaps)).'.';
        }
        $conversation->say(implode("\n", $report));
        foreach ($this->parts($complete, $needs) as [$part, $group]) {
            $docs = $group->flatten()->all();
            $bundle = $writer->bundle($conversation, $docs, $part);
            $what = $part === 'needs details' ? 'with highlighted details to fill' : 'nothing left to fill';
            $conversation->say('📦 *'.$bundle->title.'* ('.count($docs).' documents for '.$group->count().' '.($group->count() === 1 ? 'row' : 'rows').", {$what}, {$bundle->pages} pages)", bundle: $bundle);
        }
        Activity::record('document', "Mail merge \"{$run->title}\": ".$rows->flatten()->count().' documents', subject: $run->title, details: ['merge_run_id' => $run->id]);
    }

    /** The complete rows' final copies, in the office's three copies, posted and filed (D-035). */
    private function finals(MergeRun $run, DocumentWriter $writer): void
    {
        $conversation = $run->conversation;
        $rows = collect($run->results['documents'] ?? [])->map(fn ($ids) => Document::whereIn('id', $ids)->orderBy('id')->get());
        [$held, $ready] = $rows->partition(fn (Collection $docs) => $docs->contains(fn (Document $d) => $d->unresolved !== []));
        if ($ready->isEmpty()) {
            $conversation->say("*{$run->title}*: no final copies yet: all {$held->count()} rows still have details missing.");

            return;
        }
        $finals = [];
        foreach (config('documents.final_copies') ?: [null] as $copy) {
            foreach ($ready->flatten() as $draft) {
                $finals[] = $writer->finalCopy($conversation, $draft, $copy);
            }
        }
        $bundle = $writer->bundle($conversation, $finals);
        $conversation->say('📦 *'.$bundle->title.'* (final, '.count($finals).' documents for '.$ready->count()." rows, {$bundle->pages} pages)".($held->isNotEmpty() ? "\nHeld back, details still missing: {$held->count()} rows." : ''), bundle: $bundle);
        if ($filed = $this->file($run, $finals)) {
            $conversation->say($filed);
        }
        Activity::record('document', "Mail merge \"{$run->title}\": final copies for {$ready->count()} rows", subject: $run->title, details: ['merge_run_id' => $run->id]);
    }

    /** @return list<array{0: ?string, 1: Collection}> two sets when some rows are complete and some not */
    private function parts(Collection $complete, Collection $needs): array
    {
        if ($needs->isEmpty()) {
            return [[null, $complete]];
        }

        return $complete->isEmpty() ? [['needs details', $needs]] : [['complete', $complete], ['needs details', $needs]];
    }

    /** Saves the final copies in the company's "1 Drafted" folder. Returns a line for the chat. */
    private function file(MergeRun $run, array $finals): ?string
    {
        $folders = app(CompanyFolders::class);
        if (! $folders->enabled()) {
            return null;
        }
        $company = CompanyFolders::companyFor($finals[0]);
        if (! $company) {
            return "Not saved in Google Drive: {$finals[0]->spec['company']} is not among the office's companies.";
        }
        try {
            return 'Saved in Google Drive: '.CompanyFolders::describe((string) $folders->saveDrafted($company, $run->title, $finals)).'.';
        } catch (Throwable $e) {
            report($e);

            return 'Not saved in Google Drive: '.mb_substr($e->getMessage(), 0, 200);
        }
    }
}
