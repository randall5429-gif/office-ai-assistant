<?php

namespace App\Forms;

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Converts Word files with Microsoft Word on the AI PC (Word is installed
 * there): a form sent as .doc becomes .docx so it can be filled, and filled forms become
 * PDFs, both through resources/scripts/word-convert.ps1 in one Word session per batch.
 */
class WordConverter
{
    /** @return bool whether Word converted the file */
    public function toDocx(string $doc, string $docx): bool
    {
        return $this->run('docx', [$doc => $docx])[$doc] ?? false;
    }

    /**
     * @param  array<string, string>  $files  docx path => pdf path
     * @return array<string, bool> docx path => converted
     */
    public function toPdf(array $files): array
    {
        return $this->run('pdf', $files);
    }

    /** @return array<string, bool> */
    private function run(string $to, array $files): array
    {
        if ($files === []) {
            return [];
        }
        $list = storage_path('framework/cache/word-'.Str::uuid().'.json');
        file_put_contents($list, json_encode(array_map(fn ($from, $out) => ['from' => self::windows($from), 'to' => self::windows($out)],
            array_keys($files), $files), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        try {
            $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', resource_path('scripts/word-convert.ps1'), '-List', $list, '-To', $to]);
            // About 3 s a file; generous so a long batch is not cut off.
            $process->setTimeout(120 + 20 * count($files));
            $process->run();
            $output = $process->getOutput();
        } finally {
            @unlink($list);
        }
        $done = [];
        foreach ($files as $from => $out) {
            $done[$from] = str_contains($output, 'ok '.self::windows($out)) && is_file($out) && filesize($out) > 0;
        }
        if (in_array(false, $done, true)) {
            report(new \RuntimeException('Word conversion: '.trim($output.' '.$process->getErrorOutput())));
        }

        return $done;
    }

    private static function windows(string $path): string
    {
        return str_replace('/', '\\', $path);
    }
}
