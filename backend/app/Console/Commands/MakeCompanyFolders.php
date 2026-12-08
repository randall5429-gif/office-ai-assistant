<?php

namespace App\Console\Commands;

use App\Documents\CompanyFolders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes every listed company's folder in Google Drive (D-035): 1 Drafted, 2 Signed and 3 Final
 * with the Secretary File's tabs. Scans also do it for new companies; this is for the start.
 */
#[Signature('folders:make')]
#[Description("Make every company's folder (Drafted, Signed, Final tabs) in Google Drive")]
class MakeCompanyFolders extends Command
{
    public function handle(CompanyFolders $folders): int
    {
        if (! $folders->enabled()) {
            $this->error('COMPANY_FOLDERS is not set in .env (e.g. COMPANY_FOLDERS="G:\\My Drive\\Companies").');

            return self::FAILURE;
        }
        $made = $folders->ensureAll();
        $this->info("Done: {$made} new company folders in {$folders->root()}.");

        return self::SUCCESS;
    }
}
