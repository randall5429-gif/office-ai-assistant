<?php

namespace App\Forms;

use App\Companies\CompanyRecords;
use App\Comsec\ComsecMirror;
use App\Jobs\ProcessFormRun;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\FormRun;
use App\Models\FormTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The assistant's form tools (D-030): choosing companies by Master Listing columns
 * (select_companies), one company's data for a plan (form_data), and starting a run that
 * fills forms for them (fill_form, done by ProcessFormRun).
 */
class FormCompanies
{
    /** How long a run waits for ComSec reads before reporting the companies it could not do. */
    private const DEADLINE_DAYS = 2;

    /** @param  list<array{column: string, value: string}>  $filters */
    public static function select(array $filters): array
    {
        $filters = self::filters($filters);
        $active = Company::where('in_listing', true)->orderBy('name')->get();
        $hits = self::matching($active, $filters);
        $values = [];
        foreach ($filters as $filter) {
            $values[$filter['column']] = $active->map(fn (Company $c) => self::column($c, $filter['column']) ?? '(empty)')
                ->countBy()->sortDesc()->take(25)->all();
        }

        return [
            'ok' => true,
            'count' => $hits->count(),
            'of_active' => $active->count(),
            'companies' => $hits->take(40)->pluck('name')->all(),
            'values' => $values,
            'columns' => array_keys($active->first()?->listing_row ?? []),
        ];
    }

    public static function data(string $query): array
    {
        $found = CompanyRecords::find($query);
        if ($found->count() !== 1) {
            return ['ok' => false, 'error' => ['kind' => $found->isEmpty() ? 'not_found' : 'ambiguous',
                'reason' => $found->isEmpty() ? "No stored company matches \"{$query}\"." : 'Several companies match: '.$found->take(10)->pluck('name')->implode('; ')]];
        }
        $company = $found->first();
        $data = FormData::for($company);

        return $data
            ? ['ok' => true, 'data' => $data]
            : ['ok' => true, 'data' => FormData::listing($company),
                'note' => 'No full ComSec record yet: members, directors, secretary details and share_capital are read when the form is filled.'];
    }

    public static function start(Conversation $conversation, array $input): array
    {
        $problems = [];
        $forms = [];
        // A saved form (D-036): its Word files and the plan staff approved, nothing sent.
        $saved = null;
        if (trim((string) ($input['template'] ?? '')) !== '') {
            $saved = FormTemplate::named((string) $input['template']);
            if (! $saved) {
                return ['ok' => false, 'error' => ['kind' => 'not_found', 'reason' => 'no saved form is called "'.$input['template'].'"',
                    'saved' => array_column(FormTemplates::list()['saved'], 'name')]];
            }
            foreach (FormTemplates::forms($saved) as $form) {
                $forms[] = $form;
            }
            $input['forms'] = [];
            $input['title'] = trim((string) ($input['title'] ?? '')) ?: $saved->title;
        }
        foreach (array_filter((array) ($input['forms'] ?? []), 'is_array') as $i => $form) {
            $attachment = Attachment::find((int) ($form['attachment_id'] ?? 0));
            if (! $attachment || $attachment->message?->conversation_id !== $conversation->id || ! $attachment->isWord()) {
                $problems[] = "form {$i}: attachment ".($form['attachment_id'] ?? '?').' is not a Word file sent in this chat';

                continue;
            }
            $template = $attachment->docxPath();
            if ($template === null) {
                $problems[] = "form {$i}: {$attachment->original_name} could not be opened";

                continue;
            }
            // The tool is not strict (D-030): every part is checked here.
            $plan = [
                'edits' => array_values(array_map(fn ($e) => ['target' => (string) ($e['target'] ?? ''), 'find' => (string) ($e['find'] ?? ''), 'value' => (string) ($e['value'] ?? '')],
                    array_filter((array) ($form['edits'] ?? []), 'is_array'))),
                'repeat' => array_values(array_filter((array) ($form['repeat'] ?? []), 'is_array')),
                'remove' => array_values(array_filter((array) ($form['remove'] ?? []), 'is_array')),
            ];
            try {
                WordForm::open(Storage::disk('local')->path($template))->check($plan);
            } catch (Throwable $e) {
                $problems[] = "form {$i} ({$attachment->original_name}): {$e->getMessage()}";

                continue;
            }
            $forms[] = ['attachment_id' => $attachment->id, 'file_name' => trim((string) ($form['file_name'] ?? '')) ?: pathinfo($attachment->original_name, PATHINFO_FILENAME),
                'template' => $template, 'plan' => $plan, 'source_name' => $attachment->original_name];
        }
        if ($forms === [] && $problems === []) {
            $problems[] = 'no forms given';
        }

        $companies = collect();
        foreach ((array) ($input['companies'] ?? []) as $query) {
            $found = CompanyRecords::find((string) $query);
            $found->count() === 1 ? $companies->push($found->first())
                : $problems[] = "company \"{$query}\": ".($found->isEmpty() ? 'not found' : 'several match ('.$found->take(5)->pluck('name')->implode('; ').')');
        }
        if (($input['companies'] ?? []) === []) {
            $companies = self::matching(Company::where('in_listing', true)->orderBy('name')->get(), self::filters($input['filters'] ?? []));
            if ($companies->isEmpty()) {
                $problems[] = 'no active company matches the filters (check the values with select_companies)';
            }
        }
        if ($problems) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => implode('; ', $problems)]];
        }

        $companies = $companies->unique('id')->values();
        $run = FormRun::create([
            'conversation_id' => $conversation->id,
            'title' => trim((string) ($input['title'] ?? '')) ?: 'Forms',
            'forms' => $forms,
            'company_ids' => $companies->pluck('id')->all(),
            'filters' => ($input['companies'] ?? []) === [] ? self::filters($input['filters'] ?? []) : null,
            'status' => FormRun::RUNNING,
            'deadline_at' => now()->addDays(self::DEADLINE_DAYS),
        ]);
        ProcessFormRun::dispatch($run->id);
        $saved?->update(['used' => $saved->used + 1, 'last_used_at' => now()]);
        // With ComSec's database set up, the run copies it again itself when the copy is old.
        $copying = FormData::willCopy(app(ComsecMirror::class));
        $toRead = $copying ? 0 : $companies->filter(fn (Company $c) => FormData::needsRead($c))->count();

        return [
            'ok' => true,
            'run_id' => $run->id,
            'saved_form' => $saved?->name,
            'companies' => $companies->count(),
            'names' => $companies->take(10)->pluck('name')->all(),
            'to_read' => $toRead,
            'note' => $toRead > 0
                ? "{$toRead} of them need their full ComSec record read first (about 1 to 3 minutes each, while the ComSec server PC is on); the forms are sent when all are done."
                : ($copying
                    ? "ComSec's database is being copied first (about a minute, without opening ComSec); the forms are filled straight after and sent."
                    : 'The forms are being filled now and will be sent shortly.'),
        ];
    }

    /**
     * Companies whose Master Listing columns match every filter (case, spaces and
     * punctuation ignored).
     *
     * @param  Collection<int, Company>  $companies
     * @param  list<array{column: string, value: string}>  $filters
     * @return Collection<int, Company>
     */
    private static function matching(Collection $companies, array $filters): Collection
    {
        return $companies->filter(function (Company $c) use ($filters) {
            foreach ($filters as $filter) {
                if (self::key((string) self::column($c, $filter['column'])) !== self::key($filter['value'])) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /** A Master Listing column of the company, by its name as listed ("Type Of Shares") or any spelling of it. */
    private static function column(Company $company, string $column): ?string
    {
        $wanted = self::key($column);
        $own = ['typeofshares' => $company->type_of_shares, 'detailsofshares' => $company->details_of_shares];
        if (array_key_exists($wanted, $own) && $own[$wanted] !== null) {
            return $own[$wanted];
        }
        foreach ($company->listing_row ?? [] as $name => $value) {
            if (self::key((string) $name) === $wanted) {
                $value = trim((string) $value);

                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    /** @return list<array{column: string, value: string}> the well-formed filters */
    private static function filters(mixed $filters): array
    {
        return array_values(array_map(fn ($f) => ['column' => (string) $f['column'], 'value' => (string) $f['value']],
            array_filter((array) $filters, fn ($f) => is_array($f) && isset($f['column'], $f['value']))));
    }

    private static function key(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($text));
    }
}
