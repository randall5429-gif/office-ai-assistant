<?php

namespace App\Models;

use App\Documents\CompanyFolders;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A set of final documents sent to a client: which company, which
 * matter, on which date, and the date it was settled. Logged when final copies are issued;
 * marked done by staff in the chat or on the dashboard. Until then the chat reminds staff.
 */
#[Fillable(['company_id', 'company_name', 'matter', 'documents', 'conversation_id', 'sent_on', 'done_on', 'done_via', 'note'])]
class SentLetter extends Model
{
    /** The chat's reminder lists this many, oldest first; the rest are on the dashboard. */
    private const REMIND_MAX = 10;

    protected function casts(): array
    {
        return ['documents' => 'array', 'sent_on' => 'date', 'done_on' => 'date'];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** The office's date today, as a plain date like the stored ones (no time zone shift). */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(config('assistant.timezone'))->format('Y-m-d'));
    }

    /**
     * Logs final copies as sent today, one entry for each company and matter. Issuing the
     * same matter again in the same chat while it is still open updates that entry.
     *
     * @param  list<Document>  $finals
     * @return list<array{id: int, company: string, matter: string, sent_on: string}>
     */
    public static function log(Conversation $conversation, array $finals): array
    {
        $logged = [];
        $groups = collect($finals)->groupBy(fn (Document $d) => mb_strtoupper(trim((string) ($d->spec['company'] ?? '')))
            .'|'.mb_strtoupper(trim((string) ($d->spec['set'] ?? '')) ?: $d->title));
        foreach ($groups as $group) {
            $first = $group->first();
            $company = CompanyFolders::companyFor($first);
            $name = $company?->name ?? (trim((string) ($first->spec['company'] ?? '')) ?: '(no company named)');
            $matter = trim((string) ($first->spec['set'] ?? '')) ?: $first->title;
            $titles = $group->pluck('title')->unique()->values()->all();
            $open = self::whereNull('done_on')->where('conversation_id', $conversation->id)
                ->where('company_name', $name)->where('matter', $matter)->first();
            if ($open) {
                $open->update(['documents' => array_values(array_unique([...$open->documents, ...$titles])), 'sent_on' => self::today()]);
            } else {
                $open = self::create(['company_id' => $company?->id, 'company_name' => $name, 'matter' => $matter, 'documents' => $titles,
                    'conversation_id' => $conversation->id, 'sent_on' => self::today()]);
                Activity::record('document', "Logged as sent to the client: \"{$matter}\"", company: $company, subject: $name, details: ['sent_letter_id' => $open->id]);
            }
            $logged[] = $open->summary();
        }

        return $logged;
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('done_on');
    }

    public function settle(string $via, ?CarbonImmutable $on = null, ?string $note = null): void
    {
        $this->update(['done_on' => $on ?? self::today(), 'done_via' => $via, 'note' => $note ?: $this->note]);
        Activity::record('document', "Marked done ({$via}): \"{$this->matter}\"", company: $this->company, subject: $this->company_name, details: ['sent_letter_id' => $this->id]);
    }

    public function reopen(): void
    {
        $this->update(['done_on' => null, 'done_via' => null]);
    }

    /** @return array{id: int, company: string, matter: string, documents: list<string>, sent_on: string, days_out: int, done_on: ?string, note: ?string} */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'company' => $this->company_name,
            'matter' => $this->matter,
            'documents' => $this->documents,
            'sent_on' => $this->sent_on->format('j/n/Y'),
            'days_out' => (int) $this->sent_on->diffInDays($this->done_on ?? self::today()),
            'done_on' => $this->done_on?->format('j/n/Y'),
            'note' => $this->note,
        ];
    }

    /**
     * The assistant's tool: list what was sent, mark entries done or not done, or correct
     * the date something was sent.
     */
    public static function tool(array $input): array
    {
        $action = (string) ($input['action'] ?? 'list');
        $date = null;
        if (filled($input['date'] ?? null)) {
            try {
                $date = CarbonImmutable::parse((string) $input['date'])->startOfDay();
            } catch (Throwable) {
                return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'date must be YYYY-MM-DD']];
            }
            if ($date->gt(self::today())) {
                return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'the date is in the future']];
            }
        }
        if ($action === 'list') {
            $company = trim((string) ($input['company'] ?? ''));
            $letters = self::query()
                ->when($company !== '', fn ($q) => $q->where('company_name', 'like', "%{$company}%"))
                ->when($company === '', fn ($q) => $q->where(fn ($w) => $w->whereNull('done_on')->orWhere('done_on', '>=', self::today()->subDays(30))))
                ->orderByRaw('done_on is not null')->orderBy('sent_on')->limit(60)->get();

            return ['ok' => true, 'today' => self::today()->format('j/n/Y'), 'not_done' => self::open()->count(),
                'letters' => $letters->map(fn (self $l) => $l->summary())->all()];
        }
        $letters = self::whereIn('id', array_map('intval', (array) ($input['ids'] ?? [])))->get();
        if ($letters->isEmpty()) {
            return ['ok' => false, 'error' => ['kind' => 'not_found', 'reason' => 'No entry with these ids; call with action "list" for the ids.']];
        }
        foreach ($letters as $letter) {
            match ($action) {
                'done' => $letter->settle('chat', $date, trim((string) ($input['note'] ?? '')) ?: null),
                'not_done' => $letter->reopen(),
                'change_sent_date' => $date ? $letter->update(['sent_on' => $date]) : null,
                default => null,
            };
        }
        if ($action === 'change_sent_date' && ! $date) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'give the date the letters were sent']];
        }

        return ['ok' => true, 'updated' => $letters->map(fn (self $l) => $l->fresh()->summary())->all(), 'not_done' => self::open()->count()];
    }

    /**
     * Reminds a chat, once each office day, of the letters sent before today and not yet
     * marked done. Posted by the backend after the assistant's reply, so it is never missed.
     */
    public static function remind(Conversation $conversation): ?ChatMessage
    {
        $open = self::open()->where('sent_on', '<', self::today())->orderBy('sent_on')->orderBy('id')->get();
        if ($open->isEmpty() || ! Cache::add("sent_letters.reminded.{$conversation->id}.".self::today()->format('Y-m-d'), true, now()->addDays(2))) {
            return null;
        }
        $lines = $open->take(self::REMIND_MAX)->map(function (self $l) {
            $days = (int) $l->sent_on->diffInDays(self::today());

            return "#{$l->id} {$l->company_name}: {$l->matter}, sent {$l->sent_on->format('j/n/Y')} ({$days} ".($days === 1 ? 'day' : 'days').' ago)';
        })->all();
        $more = $open->count() - count($lines);

        return $conversation->say("📮 *Letters sent, not yet marked done* ({$open->count()}):\n".implode("\n", $lines)
            .($more > 0 ? "\nand {$more} more on the dashboard (Sent)." : '')
            ."\nWhen one is settled, reply for example \"#{$open->first()->id} done\", or mark it on the dashboard.");
    }
}
