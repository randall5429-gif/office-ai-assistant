<?php

namespace App\Documents;

use App\Companies\CompanyRecords;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * A folder per company in the office's Google Drive (D-035), synced on the AI PC by Google
 * Drive for desktop: "1 Drafted" (the final copies, a folder per matter), "2 Signed" (what
 * the client signed, per matter) and "3 Final" (approved, by the Secretary File's tabs).
 * Off until COMPANY_FOLDERS (.env) names the root, e.g. G:\My Drive\Companies.
 */
class CompanyFolders
{
    public const DRAFTED = '1 Drafted';

    public const SIGNED = '2 Signed';

    public const FINAL = '3 Final';

    /** The Secretary File's tabs (paper index and the office's old Drive). */
    public const TABS = [
        'A1 - Acknowledgement, Memo in and out',
        'A2 - Correspondence & Letters',
        'A3 - Estimate, Invoice, Receipt & Unpaid Bills',
        'B - SSM Correspondence',
        'C - Director resolution',
        'D - Member resolution',
        'E - Form or section for DR, CO, CS (s201, 58, 236, 14, 46(3))',
        'F - Form or section for MR (s78, 84, 105, 51)',
        'G - AR and FS (s259(2), 68, MA)',
        'H - Section 32 and constitution (s15, 17)',
        'I - Cert, IC, TL etc',
    ];

    /** Company folder names by the registration number at their end, read once. @var array<string, string>|null */
    private ?array $existing = null;

    public function __construct(private ?string $root = null)
    {
        $this->root ??= config('documents.company_folders');
    }

    public function enabled(): bool
    {
        return filled($this->root);
    }

    public function root(): ?string
    {
        return $this->root ? rtrim($this->root, '\\/') : null;
    }

    /**
     * The company's folder, made with its stage folders and tabs if needed. A folder found by
     * the company's registration number is renamed when the company's name or Ref No changed.
     */
    public function ensure(Company $company): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        $name = self::folderName($company);
        $path = $this->root().DIRECTORY_SEPARATOR.$name;
        $found = $this->existing()[self::number($company)] ?? null;
        if ($found !== null && $found !== $name && ! is_dir($path)) {
            @rename($this->root().DIRECTORY_SEPARATOR.$found, $path);
        }
        foreach ([self::DRAFTED, self::SIGNED, ...array_map(fn ($tab) => self::FINAL.DIRECTORY_SEPARATOR.$tab, self::TABS)] as $sub) {
            File::ensureDirectoryExists($path.DIRECTORY_SEPARATOR.$sub);
        }
        $this->existing[self::number($company)] = $name;

        return $path;
    }

    /** Folders for every company in the Master Listing; returns how many were new. */
    public function ensureAll(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        File::ensureDirectoryExists($this->root());
        $made = 0;
        foreach (Company::where('in_listing', true)->orderBy('name')->get() as $company) {
            $new = ! isset($this->existing()[self::number($company)]);
            $this->ensure($company);
            $made += $new ? 1 : 0;
        }

        return $made;
    }

    /**
     * Saves documents (PDF and Word) into the company's "1 Drafted", in a folder for the matter
     * ("2026-10-28 Transfer of shares"), with a folder per copy (Secretary File …) when they
     * are final copies. The same matter again on the same day replaces its files. Returns the
     * matter folder, relative to the root.
     *
     * @param  list<Document>  $documents
     */
    public function saveDrafted(Company $company, string $matter, array $documents): ?string
    {
        $folder = $this->ensure($company);
        if ($folder === null || $documents === []) {
            return null;
        }
        $today = now()->timezone(config('assistant.timezone'))->format('Y-m-d');
        $matterFolder = self::DRAFTED.DIRECTORY_SEPARATOR.self::clean(mb_substr("{$today} ".trim($matter ?: 'Documents'), 0, 70));
        $disk = Storage::disk('local');
        foreach ($documents as $document) {
            $copy = trim((string) ($document->spec['copy'] ?? ''));
            $dir = $folder.DIRECTORY_SEPARATOR.$matterFolder.($copy !== '' ? DIRECTORY_SEPARATOR.self::clean($copy) : '');
            File::ensureDirectoryExists($dir);
            foreach ([$document->pdf_path, $document->docx_path] as $file) {
                if ($file && $disk->exists($file)) {
                    File::copy($disk->path($file), $dir.DIRECTORY_SEPARATOR.self::clean(basename($file)));
                }
            }
        }

        return basename($folder).DIRECTORY_SEPARATOR.$matterFolder;
    }

    /**
     * The company a document names (spec "company"), among the office's companies: by its
     * exact name, else the one company a search finds.
     */
    public static function companyFor(Document $document): ?Company
    {
        $name = trim((string) ($document->spec['company'] ?? ''));
        if ($name === '') {
            return null;
        }
        $exact = Company::whereRaw('upper(name) = ?', [mb_strtoupper($name)])->get();
        if ($exact->count() === 1) {
            return $exact->first();
        }
        $found = CompanyRecords::find($name);

        return $found->count() === 1 ? $found->first() : null;
    }

    /** "A001 CONTOH TEST SDN. BHD. (202001000001)". */
    public static function folderName(Company $company): string
    {
        return self::clean(trim(trim((string) $company->ref_no).' '.mb_substr(trim($company->name), 0, 80)).' ('.self::number($company).')');
    }

    /** The number at the end of a company's folder name, which never changes. */
    private static function number(Company $company): string
    {
        return trim((string) ($company->new_registration_no ?: $company->registration_no ?: 'no number '.$company->id));
    }

    /** @return array<string, string> */
    private function existing(): array
    {
        if ($this->existing === null) {
            $this->existing = [];
            foreach (is_dir((string) $this->root()) ? File::directories($this->root()) : [] as $dir) {
                if (preg_match('/\(([^()]+)\)$/', basename($dir), $m)) {
                    $this->existing[$m[1]] = basename($dir);
                }
            }
        }

        return $this->existing;
    }

    /** A name Windows and Google Drive accept: no \ / : * ? " < > |, no trailing dots or spaces. */
    public static function clean(string $name): string
    {
        $name = preg_replace(['#[\\\\/:*?"<>|]+#', '/\s+/'], ['-', ' '], $name);

        return rtrim(trim($name), '. ') ?: 'Untitled';
    }

    /** For a reply: where something was filed. */
    public static function describe(string $relative): string
    {
        return 'Google Drive → Companies → '.str_replace(DIRECTORY_SEPARATOR, ' → ', $relative);
    }
}
