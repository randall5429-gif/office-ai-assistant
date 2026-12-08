<?php

namespace App\Forms;

use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Document;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Rebuilds a PDF form as a Word document that looks the same (D-037), so a form that only
 * comes as PDF can be filled like a Word form (fill_form) and saved (form_templates):
 * resources/scripts/pdf-to-word.py (Python with PyMuPDF) rebuilds it, Word renders the
 * result, and the two are compared page by page. Text that landed off by more than half a
 * point is moved and the form rebuilt once more. Staff get the Word file with a PDF of each
 * original page beside its rebuilt page.
 */
class PdfRebuilder
{
    /** Text off by more than this (points) is moved and the form rebuilt. */
    private const OFFSET_LIMIT = 0.5;

    public function __construct(private WordConverter $word) {}

    /** Whether Python and PyMuPDF are there (assistant:check). */
    public function available(): bool
    {
        try {
            $this->python(['-c', 'import pymupdf'], 60);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** The boxes and pictures of a PDF that can be left out. */
    public function elements(Attachment $pdf): array
    {
        return $this->script(['elements', Storage::disk('local')->path($pdf->path)]);
    }

    /**
     * Rebuilds a PDF sent in a chat, leaving out the given elements. The Word copy is kept
     * as an attachment of the same message (so fill_form can use it) and posted with the
     * side-by-side comparison.
     *
     * @param  list<string>  $remove  element ids, e.g. ["E1"]
     */
    public function rebuild(Conversation $conversation, Attachment $pdf, array $remove, string $name): array
    {
        $disk = Storage::disk('local');
        $name = trim($name) !== '' ? trim($name) : pathinfo($pdf->original_name, PATHINFO_FILENAME);
        $dir = "attachments/{$conversation->id}/rebuilt-".Str::uuid();
        $disk->makeDirectory($dir);
        $source = $disk->path($pdf->path);
        $docx = $disk->path("{$dir}/{$name}.docx");
        $rendered = $disk->path("{$dir}/rendered.pdf");
        $sideBySide = $disk->path("{$dir}/{$name} (original and Word side by side).pdf");
        $removeArg = implode(',', array_map(fn ($id) => preg_replace('/[^A-Za-z0-9]/', '', (string) $id), $remove));

        $built = $this->script(['build', $source, $docx, '--remove', $removeArg]);
        // What was left out on purpose does not count in the comparison.
        $mask = $disk->path("{$dir}/mask.json");
        file_put_contents($mask, json_encode((object) ($built['mask'] ?? [])));
        $compared = $this->render($source, $docx, $rendered, $sideBySide, $mask);
        // Text that landed off: moved, and the form rebuilt once more.
        $off = array_filter($compared['offsets'] ?? [], fn ($o) => abs($o[0]) > self::OFFSET_LIMIT || abs($o[1]) > self::OFFSET_LIMIT);
        if ($off) {
            $adjust = $disk->path("{$dir}/adjust.json");
            file_put_contents($adjust, json_encode($compared['offsets']));
            $built = $this->script(['build', $source, $docx, '--remove', $removeArg, '--adjust', $adjust]);
            $compared = $this->render($source, $docx, $rendered, $sideBySide, $mask);
        }

        $relative = fn (string $path) => $dir.'/'.basename($path);
        $attachment = $pdf->message->attachments()->create([
            'original_name' => "{$name}.docx",
            'media_type' => Attachment::WORD_TYPES['docx'],
            'size' => filesize($docx),
            'path' => $relative($docx),
        ]);
        $document = Document::create([
            'conversation_id' => $conversation->id,
            'title' => "{$name} (rebuilt in Word)",
            'file_name' => $name,
            'spec' => ['rebuilt' => true, 'filled' => true, 'final' => true, 'blocks' => []],
            'unresolved' => [],
            'pages' => (int) ($compared['pages_rebuilt'] ?? 0),
            'docx_path' => $relative($docx),
            'pdf_path' => $relative($sideBySide),
        ]);
        Activity::record('document', "Rebuilt \"{$pdf->original_name}\" in Word", subject: $name,
            details: ['attachment_id' => $attachment->id, 'similarity' => $compared['similarity'] ?? null]);

        return [
            'ok' => true,
            'attachment_id' => $attachment->id,
            'document' => $document,
            'pages_pdf' => $compared['pages_original'] ?? null,
            'pages_word' => $compared['pages_rebuilt'] ?? null,
            'similarity' => $compared['similarity'] ?? null,
            'pages' => array_map(fn ($p) => ['page' => $p['page'], 'similarity' => $p['similarity'], 'same_size' => $p['same_size'] ?? null], $compared['pages'] ?? []),
            'removed' => $built['removed'] ?? [],
            'scanned_pages' => $built['scanned_pages'] ?? [],
            'elements' => $built['elements'] ?? [],
        ];
    }

    /** Word renders the rebuilt form; the result is compared with the original. */
    private function render(string $source, string $docx, string $rendered, string $sideBySide, string $mask): array
    {
        @unlink($rendered);
        if (! ($this->word->toPdf([$docx => $rendered])[$docx] ?? false)) {
            throw new RuntimeException('Word could not open the rebuilt form');
        }

        return $this->script(['compare', $source, $rendered, $sideBySide, $mask]);
    }

    private function script(array $args): array
    {
        $out = $this->python([resource_path('scripts/pdf-to-word.py'), ...$args], 300);
        $result = json_decode($out, true);
        if (! is_array($result) || ! ($result['ok'] ?? false)) {
            throw new RuntimeException('pdf-to-word: '.($result['error'] ?? mb_substr($out, 0, 300)));
        }

        return $result;
    }

    private function python(array $args, int $timeout): string
    {
        $command = preg_split('/\s+/', trim((string) config('documents.python', 'py -3')));
        $process = new Process([...$command, ...$args], env: ['PYTHONIOENCODING' => 'utf-8']);
        $process->setTimeout($timeout);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Python: '.mb_substr(trim($process->getErrorOutput() ?: $process->getOutput()), -400));
        }

        return $process->getOutput();
    }
}
