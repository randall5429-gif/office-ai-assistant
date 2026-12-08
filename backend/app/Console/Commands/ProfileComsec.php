<?php

namespace App\Console\Commands;

use App\Comsec\ComsecMirror;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For mapping ComSec's tables (D-032): writes ComSec's code tables (race, status, share and
 * event types …) and counts of how its fields are used, from the copy, to a text file for the
 * developer. No client data: only code tables and counts, never names, numbers or addresses.
 */
#[Signature('comsec:profile {--out= : Where to write it (default: comsec-profile.txt in the Dropbox folder)}')]
#[Description("Write ComSec's code tables and field-use counts (no client data) for mapping")]
class ProfileComsec extends Command
{
    /** Code tables and the columns shown (no client data in these). */
    private const CODES = [
        'CompanyStatus' => ['CompanyStatusId', 'CompanyStatusName'],
        'StatusOfCompany' => ['StatusId', 'Name'],
        'Identifier' => ['IdentId', 'Name', 'SName'],
        'Race' => ['RaceId', 'Name', 'IsNative'],
        'ShareCategory' => ['SCatId', 'Name'],
        'ShareType' => ['STypeId', 'Name'],
        'ShareHeld' => ['SHeldId', 'Name'],
        'CertificateType' => null,
        'EventMember' => ['EventId', 'EventName', 'PreFix'],
        'EventDirector' => ['EventId', 'EventName'],
        'EventSecretary' => ['EventId', 'EventName'],
        'EventAuditor' => ['EventId', 'EventName'],
        'EventBeneficial' => ['EventId', 'EventName'],
        'BeneficialType' => null,
        'BeneficialToIDType' => null,
        'Country' => ['CountryId', 'Name', 'Adjective', 'CountryCode'],
    ];

    /** How fields are used: table => [label => SQL over the copy returning value/count rows]. */
    private const USE = [
        'Company' => [
            'CompanyStatusId' => 'SELECT CompanyStatusId AS v, COUNT(*) AS n FROM Company GROUP BY 1',
            'StatusId' => 'SELECT StatusId AS v, COUNT(*) AS n FROM Company GROUP BY 1',
            'IsNonActive' => 'SELECT IsNonActive AS v, COUNT(*) AS n FROM Company GROUP BY 1',
            'IdentId' => 'SELECT IdentId AS v, COUNT(*) AS n FROM Company GROUP BY 1',
            'TypeId' => 'SELECT TypeId AS v, COUNT(*) AS n FROM Company GROUP BY 1',
            'has NewBusRegisterNumber' => "SELECT (NewBusRegisterNumber IS NOT NULL AND NewBusRegisterNumber <> '') AS v, COUNT(*) AS n FROM Company GROUP BY 1",
            'ReferenceNo prefix' => "SELECT CASE WHEN instr(ReferenceNo, '-') > 0 THEN substr(ReferenceNo, 1, instr(ReferenceNo, '-')) ELSE '(none)' END AS v, COUNT(*) AS n FROM Company GROUP BY 1",
            'has ArticleNo' => "SELECT (ArticleNo IS NOT NULL AND ArticleNo <> '') AS v, COUNT(*) AS n FROM Company GROUP BY 1",
        ],
        'CompanyDirector' => [
            'IsRRRR' => 'SELECT IsRRRR AS v, COUNT(*) AS n FROM CompanyDirector GROUP BY 1',
            'IsRRRR × has RRRRDate' => 'SELECT IsRRRR || \' / \' || (RRRRDate IS NOT NULL) AS v, COUNT(*) AS n FROM CompanyDirector GROUP BY 1',
            'IsAltDirector' => 'SELECT IsAltDirector AS v, COUNT(*) AS n FROM CompanyDirector GROUP BY 1',
            'IsCease / IsDeceased' => 'SELECT IsCease || \' / \' || IsDeceased AS v, COUNT(*) AS n FROM CompanyDirector GROUP BY 1',
            'has MPostDate' => 'SELECT (MPostDate IS NOT NULL) AS v, COUNT(*) AS n FROM CompanyDirector GROUP BY 1',
        ],
        'CompanySecretary' => [
            'IsRR × has RRDate' => 'SELECT IsRR || \' / \' || (RRDate IS NOT NULL) AS v, COUNT(*) AS n FROM CompanySecretary GROUP BY 1',
        ],
        'MemberActivity' => [
            'EventId' => 'SELECT EventId AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'IsNew' => 'SELECT IsNew AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'has DateOut' => 'SELECT (DateOut IS NOT NULL) AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'IsNew × has DateOut' => 'SELECT IsNew || \' / \' || (DateOut IS NOT NULL) AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'IsFirstTime' => 'SELECT IsFirstTime AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'SCatId / STypeId / SHeldId' => 'SELECT SCatId || \' / \' || STypeId || \' / \' || SHeldId AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'IsCompany' => 'SELECT IsCompany AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'cash / otherwise units used' => 'SELECT (UnitShareCash > 0) || \' / \' || (UnitShareOtherwise > 0) AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'has PassportNoExpiryDate' => 'SELECT (PassportNoExpiryDate IS NOT NULL) AS v, COUNT(*) AS n FROM MemberActivity GROUP BY 1',
            'rows per MPostId (max)' => 'SELECT \'max\' AS v, MAX(c) AS n FROM (SELECT COUNT(*) AS c FROM MemberActivity GROUP BY CompId, MPostDate, MPostId)',
        ],
        'CompanyCertificate' => [
            'has DateOut' => 'SELECT (DateOut IS NOT NULL) AS v, COUNT(*) AS n FROM CompanyCertificate GROUP BY 1',
            'IsHistory × has DateOut' => "SELECT IsHistory || ' / ' || (DateOut IS NOT NULL) AS v, COUNT(*) AS n FROM CompanyCertificate GROUP BY 1",
            'IsRedemption / IsInitial / IsOpeningItem' => "SELECT IsRedemption || ' / ' || IsInitial || ' / ' || IsOpeningItem AS v, COUNT(*) AS n FROM CompanyCertificate GROUP BY 1",
            'EventId' => 'SELECT EventId AS v, COUNT(*) AS n FROM CompanyCertificate GROUP BY 1',
        ],
        'CompanyShareInfo' => [
            'EventId' => 'SELECT EventId AS v, COUNT(*) AS n FROM CompanyShareInfo GROUP BY 1',
            'IsTransfer / HaveTransfer' => 'SELECT IsTransfer || \' / \' || HaveTransfer AS v, COUNT(*) AS n FROM CompanyShareInfo GROUP BY 1',
            'IsSplit / HaveSplit / IsRedemption' => 'SELECT IsSplit || \' / \' || HaveSplit || \' / \' || IsRedemption AS v, COUNT(*) AS n FROM CompanyShareInfo GROUP BY 1',
        ],
        'Personal' => [
            'IsCompany' => 'SELECT IsCompany AS v, COUNT(*) AS n FROM Personal GROUP BY 1',
            'has PassportNo / expiry' => "SELECT (PassportNo IS NOT NULL AND PassportNo <> '') || ' / ' || (PassportNoExpiryDate IS NOT NULL) AS v, COUNT(*) AS n FROM Personal GROUP BY 1",
            'addresses per person (max)' => "SELECT 'max' AS v, MAX(c) AS n FROM (SELECT COUNT(*) AS c FROM PersonalAddress GROUP BY PersonId)",
        ],
        'CompanyBeneficialOwner' => [
            'IsHistory' => 'SELECT IsHistory AS v, COUNT(*) AS n FROM CompanyBeneficialOwner GROUP BY 1',
            'IsBeneficialOwner' => 'SELECT IsBeneficialOwner AS v, COUNT(*) AS n FROM CompanyBeneficialOwner GROUP BY 1',
        ],
    ];

    public function handle(): int
    {
        $db = ComsecMirror::db();
        if (! $db) {
            $this->error('There is no copy of ComSec\'s database yet: run comsec:mirror first.');

            return self::FAILURE;
        }
        $out = ['ComSec code tables and field use (no client data), from the copy of '.now()->format('Y-m-d H:i'), ''];
        foreach (self::CODES as $table => $columns) {
            try {
                $rows = $db->table($table)->select($columns ?? ['*'])->get();
            } catch (\Throwable $e) {
                $out[] = "## {$table}: not in the copy";

                continue;
            }
            $out[] = "## {$table} ({$rows->count()})";
            foreach ($rows as $row) {
                $row = (array) $row;
                unset($row['TrackId']);
                $out[] = '  '.implode(' | ', array_map(fn ($v) => $v === null ? '∅' : (string) $v, $row));
            }
            $out[] = '';
        }
        $out[] = '# How fields are used (value: count)';
        foreach (self::USE as $table => $queries) {
            $out[] = "## {$table}";
            foreach ($queries as $label => $sql) {
                try {
                    $counts = collect($db->select($sql))->map(fn ($r) => ($r->v === null ? '∅' : $r->v).': '.$r->n)->implode(', ');
                } catch (\Throwable $e) {
                    $counts = 'n/a ('.mb_substr($e->getMessage(), 0, 80).')';
                }
                $out[] = "  {$label} → {$counts}";
            }
        }
        $path = $this->option('out') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir()).DIRECTORY_SEPARATOR.'Dropbox'.DIRECTORY_SEPARATOR.'comsec-profile.txt';
        file_put_contents($path, implode("\n", $out)."\n");
        $this->info("Written to {$path}");

        return self::SUCCESS;
    }
}
