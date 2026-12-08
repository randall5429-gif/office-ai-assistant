<?php

namespace App\Console\Commands;

use App\Assistant\Assistant;
use App\Assistant\ClaudeClient;
use App\Assistant\FailureExplainer;
use App\Forms\PdfRebuilder;
use App\Models\Worker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Checks what the assistant needs: the Claude API key and connection (one tiny
 * request), the configured model, and whether a ComSec worker is online.
 */
#[Signature('assistant:check')]
#[Description('Check the Claude API key, connection and ComSec worker')]
class AssistantCheck extends Command
{
    public function handle(ClaudeClient $claude): int
    {
        $ok = true;
        $this->line('Model: '.config('assistant.model').', effort: '.config('assistant.effort'));

        if (blank(config('assistant.api_key'))) {
            $this->error('ANTHROPIC_API_KEY is empty in .env. Put the office\'s Claude API key there, then run this again.');
            $ok = false;
        } else {
            try {
                $response = $claude->send([
                    'system' => 'Connectivity check. Reply with the single word OK. Do not use any tool.',
                    // The real tools, so a definition the API rejects shows up here.
                    'tools' => Assistant::tools(),
                    'messages' => [['role' => 'user', 'content' => 'Check']],
                ]);
                $text = collect($response['content'] ?? [])->where('type', 'text')->pluck('text')->implode(' ');
                $this->info('Claude API: connected, tools accepted, reply "'.trim($text).'" (stop: '.($response['stop_reason'] ?? '?').')');
            } catch (Throwable $e) {
                $this->error('Claude API: '.FailureExplainer::explain($e));
                $this->line('  Details: '.class_basename($e).': '.mb_substr($e->getMessage(), 0, 300));
                $ok = false;
            }
        }

        // Documents need zip/xml (Word files), dom/mbstring (PDF) and gd (photos).
        $missing = array_filter(['zip', 'xmlwriter', 'dom', 'mbstring', 'gd'], fn ($e) => ! extension_loaded($e));
        if ($missing) {
            $this->error('PHP extensions missing: '.implode(', ', $missing).'. Enable them in php.ini (extension=...).');
            $ok = false;
        } else {
            $this->info('PHP extensions for documents and photos: OK');
        }
        $upload = ini_parse_quantity(ini_get('upload_max_filesize') ?: '2M');
        $post = ini_parse_quantity(ini_get('post_max_size') ?: '8M');
        if (min($upload, $post) < 25 * 1024 * 1024) {
            $this->warn('php.ini allows uploads of only '.ini_get('upload_max_filesize').' (post '.ini_get('post_max_size').'); set upload_max_filesize=25M and post_max_size=100M for PDFs and photos.');
        }

        // PDF forms are rebuilt in Word with Python and PyMuPDF (D-037).
        if (app(PdfRebuilder::class)->available()) {
            $this->info('PDF forms: Python with PyMuPDF found ('.config('documents.python').')');
        } else {
            $this->warn('PDF forms: Python with PyMuPDF not found ('.config('documents.python').'), so PDF forms cannot be rebuilt in Word. Run resources\scripts\install-pdf-tools.cmd once.');
        }

        // Filling in forms (D-030) opens .doc files and makes PDFs with Microsoft Word.
        $word = new Process(['reg', 'query', 'HKCR\\Word.Application\\CurVer']);
        $word->run();
        if ($word->isSuccessful()) {
            $this->info('Microsoft Word for forms: '.trim((string) preg_replace('/.*REG_SZ\s+/s', '', $word->getOutput())));
        } else {
            $this->warn('Microsoft Word not found: forms can be filled as .docx, but .doc forms cannot be opened and no PDFs of filled forms are made.');
        }

        $online = Worker::where('enabled', true)
            ->where('last_seen_at', '>=', now()->subSeconds(config('assistant.worker_online_seconds')))
            ->pluck('name');
        if ($online->isEmpty()) {
            $this->warn('ComSec worker: none online. Start comsec-worker (menu option 8) on this PC.');
        } else {
            $this->info('ComSec worker online: '.$online->implode(', '));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
