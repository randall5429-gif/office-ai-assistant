<?php

namespace App\Reminders;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

/**
 * The three reminder letters (REMINDERS.md §4) as PDFs, in the office's fixed wording and
 * the sending firm's letterhead. No AI writes them.
 */
class ReminderLetters
{
    public const FS = 'fs';

    public const AR = 'ar';

    public const BO = 'bo';

    public const TITLES = [
        self::FS => 'Reminder Letter - Financial Statement',
        self::AR => 'Reminder Letter - Annual Return',
        self::BO => 'Reminder Letter - Beneficial Ownership',
    ];

    /** The firm whose letterhead and mailbox a company's reminders use. */
    public static function firmFor(Company $company): string
    {
        return $company->sender();
    }

    /** @return array<string, mixed> the firm's letterhead, with its logo as a data URI */
    public static function letterhead(string $firm): array
    {
        $details = config("reminders.firms.{$firm}");
        if (! $details || blank($details['name'] ?? null)) {
            throw new RuntimeException("The {$firm} letterhead is not set up yet (config/reminders.php).");
        }
        $logo = resource_path('letterheads/'.($details['logo'] ?? ''));
        $details['logo_uri'] = ($details['logo'] ?? null) && is_file($logo)
            ? 'data:image/png;base64,'.base64_encode(file_get_contents($logo))
            : null;

        return $details;
    }

    /** The view data shared by all three letters. */
    private function common(Company $company, CarbonInterface $sent): array
    {
        $registration = $company->new_registration_no
            ? $company->new_registration_no.($company->registration_no ? " ({$company->registration_no})" : '')
            : (string) $company->registration_no;

        return [
            'firm' => self::letterhead(self::firmFor($company)),
            'date' => CarbonImmutable::instance($sent)->format('d/m/Y'),
            'company' => $company->name,
            'registration' => $registration,
            'address' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $company->registered_address)))),
            'signatory' => $company->secretary_name ?: '[secretary]',
        ];
    }

    public function financialStatement(Company $company, CarbonInterface $sent): string
    {
        $month = $company->yearEndMonth() ?? throw new RuntimeException("{$company->name} has no Y/E in ComSec.");
        $yearEnd = LetterDates::financialYearEnd($month, $sent);

        return $this->pdf('letters.fs', [
            ...$this->common($company, $sent),
            'yearEnd' => $yearEnd->format('d/m/Y'),
            'due' => LetterDates::financialStatementsDue($yearEnd)->format('d/m/Y'),
        ]);
    }

    public function annualReturn(Company $company, CarbonInterface $sent): string
    {
        $incorporated = $company->incorporated_on ?? throw new RuntimeException("{$company->name} has no incorporation date.");
        $anniversary = LetterDates::anniversary($incorporated, $sent);

        return $this->pdf('letters.ar', [
            ...$this->common($company, $sent),
            'year' => $anniversary->year,
            'due' => LetterDates::annualReturnDue($anniversary)->format('d/m/Y'),
        ]);
    }

    /**
     * @param  array{name: string, address?: list<string>|string}  $member
     */
    public function beneficialOwnership(Company $company, array $member, CarbonInterface $sent): string
    {
        $address = $member['address'] ?? [];

        return $this->pdf('letters.bo', [
            ...$this->common($company, $sent),
            'member' => $member['name'],
            'memberAddress' => is_array($address)
                ? $address
                : array_values(array_filter(array_map('trim', preg_split('/\R/', $address)))),
        ]);
    }

    public function html(string $view, array $data): string
    {
        return view($view, $data)->render();
    }

    private function pdf(string $view, array $data): string
    {
        $pdf = new Dompdf(new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'fontCache' => storage_path('framework/cache'),
            'tempDir' => storage_path('framework/cache'),
            'defaultPaperSize' => 'a4',
        ]));
        $pdf->loadHtml($this->html($view, $data), 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }
}
