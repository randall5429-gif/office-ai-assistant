<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Forms someone else made, filled in for one or many companies in the background (D-030):
 * `forms` are the Word files with the assistant's plans, `results` what was made per company.
 */
#[Fillable(['conversation_id', 'title', 'forms', 'company_ids', 'filters', 'status', 'results', 'deadline_at', 'finished_at'])]
class FormRun extends Model
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** A running run with no step noted for this long has probably stopped. */
    public const STALLED_MINUTES = 15;

    protected function casts(): array
    {
        return [
            'forms' => 'array',
            'company_ids' => 'array',
            'filters' => 'array',
            'results' => 'array',
            'deadline_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * The runs staff may ask about: every running one, and those that ended in the last day.
     *
     * @return list<array<string, mixed>>
     */
    public static function current(?int $conversationId = null): array
    {
        return self::query()
            ->when($conversationId, fn ($q) => $q->where('conversation_id', $conversationId))
            ->where(fn ($q) => $q->where('status', self::RUNNING)->orWhere('finished_at', '>', now()->subDay()))
            ->latest('id')->limit(10)->get()
            ->map(fn (self $run) => $run->progress())->all();
    }

    /** Notes the step the run is at, for the progress shown to staff. */
    public function note(string $stage, int $done = 0, int $of = 0): void
    {
        Cache::put("forms.run.{$this->id}.progress", ['stage' => $stage, 'done' => $done, 'of' => $of, 'at' => now()->timestamp], now()->addDays(8));
    }

    /**
     * Where the run is: the step in words, a percentage for the bar, and whether it looks
     * stopped. Filling is the first 40%, Word's PDFs up to 85%, saving and the sets the rest.
     *
     * @return array{run_id: int, title: string, status: string, companies: int, filled: int, not_filled: int, step: string, percent: int, started_at: string, last_progress_at: ?string, stalled: bool}
     */
    public function progress(): array
    {
        $tz = config('assistant.timezone');
        $total = count($this->company_ids ?? []);
        $results = $this->results ?? [];
        $filled = count(array_filter($results, fn ($r) => isset($r['files'])));
        $skipped = count(array_filter($results, fn ($r) => isset($r['skipped'])));
        $noted = Cache::get("forms.run.{$this->id}.progress") ?? ['stage' => 'queued', 'done' => 0, 'of' => 0, 'at' => null];
        $part = $noted['of'] > 0 ? $noted['done'] / $noted['of'] : 0;
        $count = "{$noted['done']} of {$noted['of']}";
        [$step, $percent] = match (true) {
            $this->status === self::DONE => ['Finished', 100],
            $this->status === self::FAILED => ['Stopped with an error', 0],
            $noted['stage'] === 'copying' => ["Copying ComSec's database", 2],
            $noted['stage'] === 'filling' => ["Filling the forms: {$count} companies", 3 + 37 * $part],
            $noted['stage'] === 'waiting' => ["Waiting for ComSec to be read: {$count} companies still to read", 40 * ($total ? ($filled + $skipped) / $total : 0)],
            $noted['stage'] === 'pdf' => ["Word is making the PDFs: {$count} forms", 40 + 45 * $part],
            $noted['stage'] === 'saving' => ["Saving in Google Drive: {$count} companies", 85 + 10 * $part],
            $noted['stage'] === 'bundling' => ['Putting the sets together to send', 96],
            default => ['Waiting for its turn in the forms queue', 0],
        };
        $at = $noted['at'] ?? null;

        return [
            'run_id' => $this->id,
            'title' => $this->title,
            'status' => $this->status,
            'companies' => $total,
            'filled' => $filled,
            'not_filled' => $skipped,
            'step' => $step,
            'percent' => (int) round($percent),
            'started_at' => $this->created_at->timezone($tz)->format('j/n/Y g:i a'),
            'last_progress_at' => $at ? now()->setTimestamp($at)->timezone($tz)->format('j/n/Y g:i a') : null,
            // A run waiting for ComSec looks again every few minutes; any other step should move.
            'stalled' => $this->status === self::RUNNING
                && now()->timestamp - ($at ?? $this->created_at->timestamp) > self::STALLED_MINUTES * 60,
        ];
    }
}
