<?php

namespace App\Forms;

use App\Documents\CompanyFolders;
use App\Models\Activity;
use App\Models\Conversation;
use App\Models\FormRun;
use App\Models\FormTemplate;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The saved forms (D-036): staff approve a form run, say "save this as PD 11", and the run's
 * Word forms and fill plans are kept under that name. Filling "PD 11" again needs nothing
 * sent and uses the same plan, so it comes out as approved. Saving a name again replaces it
 * (the old files are kept beside it). A copy of each form is put in Google Drive's Templates
 * folder, beside Companies, for staff to see.
 */
class FormTemplates
{
    /** @return array{ok: true, saved: list<array>} */
    public static function list(): array
    {
        return ['ok' => true, 'saved' => FormTemplate::orderBy('name')->get()->map(fn (FormTemplate $t) => [
            'name' => $t->name,
            'title' => $t->title,
            'forms' => array_column($t->forms, 'file_name'),
            'saved_on' => $t->updated_at?->timezone(config('assistant.timezone'))->format('j/n/Y'),
            'used' => $t->used,
        ])->all()];
    }

    /** Saves a run of this chat's forms and plans under a name. */
    public static function save(Conversation $conversation, string $name, int $runId): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        $run = FormRun::find($runId);
        if ($name === '' || ! $run || $run->conversation_id !== $conversation->id) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => $name === '' ? 'no name given' : "form run {$runId} is not one of this chat's"]];
        }
        $disk = Storage::disk('local');
        $existing = FormTemplate::named($name);
        $dir = 'form-templates/'.Str::slug($existing->name ?? $name);
        // The version it replaces stays beside it.
        if ($existing && $disk->exists($dir)) {
            $disk->move($dir, $dir.'-replaced-'.now()->format('Ymd-His'));
        }
        $forms = [];
        foreach ($run->forms as $i => $form) {
            $file = "{$dir}/{$i} ".CompanyFolders::clean($form['file_name']).'.docx';
            $disk->put($file, $disk->get($form['template']));
            $forms[] = ['file_name' => $form['file_name'], 'template' => $file, 'plan' => $form['plan'], 'source_name' => $form['source_name'] ?? null];
        }
        $template = FormTemplate::updateOrCreate(['id' => $existing?->id], [
            'name' => $existing->name ?? $name, 'title' => $run->title, 'forms' => $forms, 'form_run_id' => $run->id,
        ]);
        self::toDrive($template);
        Activity::record('document', ($existing ? 'Replaced' : 'Saved')." the form \"{$template->name}\" (".count($forms).' Word '.(count($forms) === 1 ? 'file' : 'files').')',
            subject: $template->name, details: ['form_template_id' => $template->id, 'form_run_id' => $run->id]);

        return ['ok' => true, 'saved' => $template->name, 'replaced' => (bool) $existing, 'forms' => array_column($forms, 'file_name')];
    }

    /**
     * A saved form's forms as a run takes them.
     *
     * @return list<array{file_name: string, template: string, plan: array, template_id: int}>
     */
    public static function forms(FormTemplate $template): array
    {
        return array_map(fn (array $f) => ['file_name' => $f['file_name'], 'template' => $f['template'], 'plan' => $f['plan'], 'template_id' => $template->id], $template->forms);
    }

    /** A copy for staff in Google Drive: Templates\<name>\<file>.docx, beside Companies. */
    private static function toDrive(FormTemplate $template): void
    {
        $folders = new CompanyFolders;
        if (! $folders->enabled()) {
            return;
        }
        try {
            $dir = dirname((string) $folders->root()).DIRECTORY_SEPARATOR.'Templates'.DIRECTORY_SEPARATOR.CompanyFolders::clean($template->name);
            File::ensureDirectoryExists($dir);
            foreach (File::files($dir) as $old) {
                File::delete($old->getPathname());
            }
            foreach ($template->forms as $form) {
                File::copy(Storage::disk('local')->path($form['template']), $dir.DIRECTORY_SEPARATOR.CompanyFolders::clean($form['file_name']).'.docx');
            }
        } catch (Throwable $e) {
            report($e); // the saved form is kept on the AI PC either way
        }
    }
}
