<?php

namespace App\Comsec;

use App\Models\Company;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;

/**
 * ComSec's records in plain terms, read from the copy of its database (D-032): a company,
 * its directors and secretaries (current and past), its members with their current holdings
 * split into cash and otherwise, auditors and tax agents. Codes become words through ComSec's
 * own code tables (Race, Country, CompanyStatus, ShareCategory …).
 *
 * What ComSec's tables mean (comsec-profile.txt):
 *   Company.CompanyStatusId 0 = Active (215, as the Master Listing).
 *   CompanyDirector.IsRRRR 0 = in office (1 resigned/removed/retired, 2 other, with RRRRDate).
 *   CompanySecretary.IsRR 0 = in office.
 *   CompanyCertificate: one row per share certificate; one with no DateOut is in force (a
 *   transfer, split or loss cancels it and sets DateOut). UnitShareCash / UnitShareOtherwise
 *   are its units paid in cash and otherwise; ConsiderAmt the consideration, shared between
 *   them by units. (MemberActivity is the event log; see members().)
 */
class ComsecData
{
    public function __construct(private Connection $db) {}

    /** Over the current copy, or null if there is none. */
    public static function current(): ?self
    {
        $db = ComsecMirror::db();

        return $db ? new self($db) : null;
    }

    /** The ComSec company (CompId) for one of ours, by its new or old registration number. */
    public function compId(Company $company): ?int
    {
        $new = preg_replace('/\D/', '', (string) $company->new_registration_no);
        if ($new !== '') {
            $id = $this->db->table('Company')->where('NewBusRegisterNumber', $new)->value('CompId');
            if ($id !== null) {
                return (int) $id;
            }
        }
        if (preg_match('/^\s*(\d+)\s*-?\s*([A-Z])\s*$/i', (string) $company->registration_no, $m)) {
            $id = $this->db->table('Company')->where('BusRegisterNo0', $m[1])->where('BusRegisterNo1', strtoupper($m[2]))->value('CompId');
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * A company's Master Listing columns as our companies table keeps them, from the database:
     * Y/E is the last accounts' made-up date as "Jun-2025"; Type Of Shares the share
     * categories of the certificates in force; Details Of Shares whether they were paid in cash,
     * otherwise or both ("Cash", "Otherwise", "Cash/ Otherwise").
     */
    public function listing(int $compId): ?array
    {
        $record = $this->record($compId);
        if (! $record) {
            return null;
        }
        $c = $record['company'];
        $secretary = collect($record['secretaries'])->firstWhere('in_office', true);
        $shares = collect($record['members'])->pluck('shares');
        $categories = $shares->flatMap(fn ($s) => array_keys(array_diff_key($s, ['all' => 0])))->unique()->map(fn ($k) => ucfirst($k))->sort()->values();
        $from = $categories->isEmpty() ? null : 'certificates';
        // No certificate in force yet: the company's share capital entries, then its share events.
        foreach (['CompanyShareInfo' => 'share capital', 'MemberActivity' => 'share events'] as $table => $source) {
            if ($categories->isEmpty()) {
                $categories = $this->db->table($table)->where('CompId', $compId)->distinct()->pluck('SCatId')
                    ->map(fn ($id) => ucfirst(strtolower(strtok((string) $this->code('ShareCategory', 'SCatId', 'Name', $id), ' ') ?: '')))
                    ->filter()->unique()->sort()->values();
                $from = $categories->isEmpty() ? null : $source;
            }
        }
        // No share records at all: ComSec's Master Listing shows these as Ordinary (checked against the listing).
        if ($categories->isEmpty()) {
            [$categories, $from] = [collect(['Ordinary']), 'no share records (Ordinary, as ComSec shows)'];
        }
        $cash = $shares->sum(fn ($s) => $s['all']['cash']['units'] ?? 0) > 0;
        $otherwise = $shares->sum(fn ($s) => $s['all']['otherwise']['units'] ?? 0) > 0;
        $made = $this->db->table('Company')->where('CompId', $compId)->value('LastAccMadeDate');

        return [
            'name' => $c['name'],
            'ref_no' => $c['ref_no'],
            'registration_no' => $c['old_no'],
            'new_registration_no' => $c['new_no'],
            'year_end' => preg_match('/^(\d{4})-(\d{2})-\d{2}/', (string) $made, $m) && $m[1] > 1900 ? date('M', mktime(0, 0, 0, (int) $m[2], 1)).'-'.$m[1] : null,
            'incorporated_on' => $c['incorporated_on'],
            'email' => $c['email'],
            'secretary_name' => $secretary['name'] ?? null,
            'registered_address' => $c['registered_address'],
            'tel' => $c['tel'],
            'hp' => $c['hp'],
            'type_of_shares' => $categories->isEmpty() ? null : $categories->implode(' & '),
            'type_of_shares_from' => $from,
            'details_of_shares' => match (true) {
                $cash && $otherwise => 'Cash/ Otherwise',
                $cash => 'Cash',
                $otherwise => 'Otherwise',
                default => null,
            },
        ];
    }

    /**
     * The companies (CompIds) matching what a staff member gave, of every status: a 12-digit
     * new number, an old number (123456-X), a Ref No, or a name (exact first, then the name
     * starting with it, then containing it).
     *
     * @return list<int>
     */
    public function find(string $query): array
    {
        $query = trim(preg_replace('/\s+/', ' ', $query));
        if ($query === '') {
            return [];
        }
        $rows = $this->db->table('Company')->get(['CompId', 'Name', 'ReferenceNo', 'NewBusRegisterNumber', 'BusRegisterNo0', 'BusRegisterNo1']);
        $compact = strtoupper(preg_replace('/[\s-]+/', '', $query));
        $upper = mb_strtoupper($query);
        $name = fn ($r) => mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $r->Name)));
        $tiers = match (true) {
            (bool) preg_match('/^\d{12}$/', $compact) => [fn ($r) => preg_replace('/\D/', '', (string) $r->NewBusRegisterNumber) === $compact],
            (bool) preg_match('/^\d{1,8}[A-Z]$/', $compact) => [fn ($r) => self::oldNumber($r->BusRegisterNo0, $r->BusRegisterNo1) !== null
                && str_replace('-', '', strtoupper(self::oldNumber($r->BusRegisterNo0, $r->BusRegisterNo1))) === $compact],
            default => [
                fn ($r) => strtoupper(trim((string) $r->ReferenceNo)) === $upper,
                fn ($r) => $name($r) === $upper,
                fn ($r) => preg_match('/^'.preg_quote($upper, '/').'\b/u', $name($r)) === 1,
                fn ($r) => str_starts_with($name($r), $upper),
                fn ($r) => str_contains($name($r), $upper),
            ],
        };
        foreach ($tiers as $tier) {
            $hits = $rows->filter($tier);
            if ($hits->isNotEmpty()) {
                return $hits->pluck('CompId')->map(fn ($id) => (int) $id)->values()->all();
            }
        }

        return [];
    }

    /** When the copy was read from ComSec ("2026-10-20 10:00:00", the AI PC's local time). */
    public function copiedAt(): ?string
    {
        return $this->db->table('_mirror')->where('key', 'exported_at')->value('value');
    }

    /**
     * A company's whole Master Listing row from the database, every column as ComSec's
     * listing shows it, so the listing need not be read from the screens (`comsec:columns`
     * found where each column is).
     *
     * @return array<string, string>
     */
    public function masterListingRow(int $compId): ?array
    {
        $c = $this->db->table('Company')->where('CompId', $compId)->first();
        if (! $c) {
            return null;
        }
        $record = $this->record($compId);
        $listing = $this->listing($compId);
        $co = $record['company'];
        $day = fn ($v) => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $v, $m) && $m[1] > 1900 ? ((int) $m[3]).'/'.((int) $m[2]).'/'.$m[1] : '';
        $agm = $this->db->table('AGMAct')->where('CompId', $compId)->max('StartDateTime');
        $msic = $this->db->table('CompanyNatureBusiness')->where('CompId', $compId)->orderBy('OrderId')->pluck('MSICId')
            ->map(fn ($id) => $this->code('MSIC', 'MSICId', 'MSICCode', $id))->filter(fn ($code) => preg_match('/^\d/', (string) $code))->unique()->implode("\n");
        $kept = fn ($use, ?string $own) => match ((int) $use) {
            self::ADDRESS_USE_REGISTERED => $co['registered_address'],
            self::ADDRESS_USE_BUSINESS => $co['business_address'],
            default => $own, // 0: its own address
        };
        $struck = $co['status'] !== null && stripos($co['status'], 'strike') !== false;

        return array_map(fn ($v) => (string) ($v ?? ''), [
            'Ref No' => $co['ref_no'],
            'Company Name' => $co['name'],
            'Register No' => $co['old_no'],
            'New Register No' => $co['new_no'],
            'Y/E' => $listing['year_end'],
            'Date Incorporate' => $day($c->DateIncorporate),
            'Acc. Last Submit' => $day($c->LastAccMadeDate),
            'Acc. Next Due' => $day($c->NextAccDueDate),
            'AR. Last Submit' => $day($c->LastARMadeDate),
            'AR. Next Due' => $day($c->NextARDueDate),
            'AGM Date' => $day($agm),
            'Auditor Name' => implode(', ', $record['auditors']),
            'Secretary Name' => $listing['secretary_name'],
            'Tax Agent Name' => implode(', ', $record['tax_agents']),
            'DI(D)' => preg_match('/^\d{4}-\d{2}-(\d{2})/', (string) $c->DateIncorporate, $m) ? (string) (int) $m[1] : '',
            // ComSec shows the month of incorporation as a date: the 1st of that month in 2011.
            'DI(M)' => preg_match('/^\d{4}-(\d{2})/', (string) $c->DateIncorporate, $m) ? '1/'.((int) $m[1]).'/2011' : '',
            'Registered Address' => $co['registered_address'],
            'Business Address' => $co['business_address'],
            'Register Book kept Address' => $kept($c->BookKeptAddressUse ?? null, $co['books_kept_address']),
            'Financial records kept Address' => $kept($c->FinancialKeptAddressUse ?? null, $co['financial_records_address']),
            'Email' => $co['email'],
            'GST Register No' => trim((string) ($c->GSTRegisterNo ?? '')),
            'Tel Number' => $co['tel'],
            'HP Number' => $co['hp'],
            'Fax Number' => self::phone($c->FaxNo0 ?? null, $c->FaxNo1 ?? null),
            'Category List' => '',
            'MSIC Code(s)' => $msic,
            'Tax File No' => $co['tax_file_no'],
            "Employer's No" => $co['employer_no'] !== null && ctype_digit($co['employer_no']) ? 'E'.$co['employer_no'] : $co['employer_no'],
            'Strike Off Date' => $struck ? $day($c->CompanyStatusDate ?? null) : '',
            'Details Of Shares' => $listing['details_of_shares'],
            'Type Of Shares' => $listing['type_of_shares'],
        ]);
    }

    /** Company.BookKeptAddressUse / FinancialKeptAddressUse: 0 its own address, 1 the registered, 2 the business address (comsec:compare). */
    private const ADDRESS_USE_REGISTERED = 1;

    private const ADDRESS_USE_BUSINESS = 2;

    /**
     * A company's Personal Listing (Active) rows from the database, as ComSec lists them with
     * "Merge Row": one row per person, with their roles (people only, no corporate members).
     *
     * @return list<array<string, string>>
     */
    public function personalListingRows(int $compId): array
    {
        $record = $this->record($compId);
        if (! $record) {
            return [];
        }
        $co = $record['company'];
        $people = [];
        $roles = [
            'Director' => array_filter($record['directors'], fn ($d) => $d['in_office'] && ! $d['alternate']),
            'Alt Dir' => array_filter($record['directors'], fn ($d) => $d['in_office'] && $d['alternate']),
            'Member' => array_filter($record['members'], fn ($m) => ! ($m['listed_as_company'] ?? $m['is_company'])),
            'Secretary' => array_filter($record['secretaries'], fn ($s) => $s['in_office']),
        ];
        foreach ($roles as $role => $list) {
            foreach ($list as $p) {
                $key = $p['person_id'] ?? $p['id_no'] ?? $p['name'];
                $people[$key] ??= ['person' => $p, 'roles' => [], 'emails' => []];
                $people[$key]['roles'][$role] = true;
                $people[$key]['emails'][$role] = $p['email'];
            }
        }
        // "Lodge By": the company's lodging secretary (SignLodger), else its first secretary in office.
        $secretary = trim((string) $this->db->table('SignLodger')->where('CompId', $compId)->value('SecretaryName'))
            ?: (collect($roles['Secretary'])->first()['name'] ?? '');
        $rows = [];
        foreach ($people as $key => ['person' => $p, 'roles' => $has, 'emails' => $emails]) {
            $name = is_int($key) ? ($this->db->table('Personal')->where('PersonId', $key)->value('Name') ?? $p['name']) : $p['name'];
            $rows[] = array_map(fn ($v) => (string) ($v ?? ''), [
                'Person Name' => trim((string) $name),
                'ID Type' => self::ID_TYPES[$p['id_type']] ?? $p['id_type'],
                'Identification Number' => $p['id_no'],
                'Nationality' => $p['nationality_country'],
                'Lodge By' => $secretary,
                'Company Name' => $co['name'],
                '(C) Company No' => $co['old_no'],
                '(C) New Registration No' => $co['new_no'],
                '(C) Email' => $co['email'],
                'Director' => isset($has['Director']) ? 'Checked' : 'Unchecked',
                'Alt Dir' => isset($has['Alt Dir']) ? 'Checked' : 'Unchecked',
                'Director Email' => $emails['Director'] ?? $emails['Alt Dir'] ?? '',
                'Member' => isset($has['Member']) ? 'Checked' : 'Unchecked',
                'Member Email' => $emails['Member'] ?? '',
                'Secretary' => isset($has['Secretary']) ? 'Checked' : 'Unchecked',
                'Secretary Email' => $emails['Secretary'] ?? '',
            ]);
        }

        return $rows;
    }

    /** Our ID types as the Personal Listing names them. */
    private const ID_TYPES = ['MyKad' => 'NRIC No', 'Passport' => 'Passport No', 'Old IC' => 'Old IC'];

    /** A company's MSIC codes in one order (for comsec:compare, to find ComSec's). @return list<string> */
    public function msicCodes(int $compId, string $by = 'OrderId', string $dir = 'asc'): array
    {
        $rows = $this->db->table('CompanyNatureBusiness')->where('CompId', $compId)->get()
            ->map(fn ($r) => ['OrderId' => (int) $r->OrderId, 'NBName' => (string) ($r->NBName ?? ''), 'MSICId' => (int) $r->MSICId,
                'code' => (string) $this->code('MSIC', 'MSICId', 'MSICCode', $r->MSICId)])
            ->filter(fn ($r) => preg_match('/^\d/', $r['code']));
        $rows = $dir === 'desc' ? $rows->sortByDesc($by) : $rows->sortBy($by);

        return $rows->pluck('code')->unique()->values()->all();
    }

    /** The company's lodging secretaries (SignLodger), as ComSec stores them. @return list<string> */
    public function lodgers(int $compId): array
    {
        return $this->db->table('SignLodger')->where('CompId', $compId)->pluck('SecretaryName')->map(fn ($n) => trim((string) $n))->all();
    }

    /**
     * Names that "Lodge By" might come from, by where they are (for comsec:compare).
     *
     * @return array<string, list<string>>
     */
    public function lodgeSources(int $compId): array
    {
        $c = (array) $this->db->table('Company')->where('CompId', $compId)->first();
        $sources = ['SignLodger' => $this->lodgers($compId)];
        foreach (['SLodgeName', 'SLodgeContactPerson', 'UDName', 'UDContactPerson', 'ConfirmLetterCompanyName'] as $column) {
            $sources["Company.{$column}"] = [trim((string) ($c[$column] ?? ''))];
        }
        $sources['a former secretary'] = $this->db->table('CompanySecretary')->where('CompId', $compId)->where('IsRR', '<>', 0)->pluck('SecretaryName')->map(fn ($n) => trim((string) $n))->all();
        foreach (['ConfirmLetterSecretaryId', 'ConfirmLetterSignPersonId'] as $column) {
            $sources["Personal by Company.{$column}"] = [trim((string) $this->db->table('Personal')->where('PersonId', $c[$column] ?? null)->value('Name'))];
        }
        // Any secretary of any company (e.g. a firm-wide default).
        $sources['a secretary of another company'] = $this->db->table('CompanySecretary')->distinct()->pluck('SecretaryName')->map(fn ($n) => trim((string) $n))->all();

        return $sources;
    }

    /** One column of a company's row in ComSec's Company table. */
    public function companyValue(int $compId, string $column): mixed
    {
        return $this->db->table('Company')->where('CompId', $compId)->value($column);
    }

    /** How many rows a table has for one company (for comsec:compare's explanations). */
    public function rows(string $table, int $compId): int
    {
        return $this->db->table($table)->where('CompId', $compId)->count();
    }

    /** ComSec's Active companies (the Master Listing's "Active" filter), by name. @return list<int> */
    public function activeCompIds(): array
    {
        $active = $this->db->table('CompanyStatus')->where('CompanyStatusName', 'Active')->value('CompanyStatusId') ?? 0;

        return $this->db->table('Company')->where('CompanyStatusId', $active)->orderBy('Name')->pluck('CompId')->map(fn ($id) => (int) $id)->all();
    }

    /** How many companies ComSec has as Active (the Master Listing's "Active" filter). */
    public function activeCount(): int
    {
        $active = $this->db->table('CompanyStatus')->where('CompanyStatusName', 'Active')->value('CompanyStatusId') ?? 0;

        return $this->db->table('Company')->where('CompanyStatusId', $active)->count();
    }

    /** One company's whole record, or null if ComSec has no such company. */
    public function record(int $compId): ?array
    {
        $c = $this->db->table('Company')->where('CompId', $compId)->first();
        if (! $c) {
            return null;
        }
        $directors = $this->db->table('CompanyDirector')->where('CompId', $compId)->orderBy('OrderNo')->orderBy('AppointDate')->get();
        $secretaries = $this->db->table('CompanySecretary')->where('CompId', $compId)->orderBy('OrderNo')->orderBy('AppointDate')->get();

        return [
            'company' => [
                'comp_id' => (int) $c->CompId,
                'name' => trim((string) $c->Name),
                'ref_no' => trim((string) $c->ReferenceNo) ?: null,
                'new_no' => trim((string) $c->NewBusRegisterNumber) ?: null,
                'old_no' => self::oldNumber($c->BusRegisterNo0, $c->BusRegisterNo1),
                'status' => $this->code('CompanyStatus', 'CompanyStatusId', 'CompanyStatusName', $c->CompanyStatusId),
                'incorporated_on' => self::date($c->DateIncorporate),
                'registered_address' => self::address($c->RegAddress, $c->RegPostCode, $c->RegTown, $c->RegState),
                'business_address' => self::address($c->BusAddress, $c->BusPostCode, $c->BusTown, $c->BusState),
                'books_kept_address' => self::address($c->BookKeptAddress, $c->BookKeptPostCode, $c->BookKeptTown, $c->BookKeptState),
                'financial_records_address' => self::address($c->FinancialKeptAddress, $c->FinancialKeptPostCode, $c->FinancialKeptTown, $c->FinancialKeptState),
                'email' => trim((string) $c->Email) ?: null,
                'tel' => self::phone($c->TelNo0, $c->TelNo1),
                'hp' => self::phone($c->HPNo0, $c->HPNo1),
                // ComSec's "Resolution: Director / Member / Election" basis (the clause or article).
                'resolution_basis_director' => trim((string) $c->ArticleNo) ?: null,
                'resolution_basis_member' => trim((string) ($c->MemberArticleNo ?? '')) ?: null,
                'resolution_basis_election' => trim((string) ($c->ElectionArticleNo ?? '')) ?: null,
                'last_accounts_made_up' => self::date($c->LastAccMadeDate),
                'next_accounts_due' => self::date($c->NextAccDueDate),
                'last_annual_return' => self::date($c->LastARMadeDate),
                'next_annual_return_due' => self::date($c->NextARDueDate),
                'tax_file_no' => trim(($c->TaxRefNo0 ?? '').($c->TaxRefNo1 ?? '')) ?: null,
                'employer_no' => trim(($c->EmployerNo0 ?? '').($c->EmployerNo1 ?? '')) ?: null,
                'authorised_capital_ordinary' => $c->AuthoriseCapitalOrdinary !== null ? (float) $c->AuthoriseCapitalOrdinary : null,
                'remark' => trim((string) $c->Remark) ?: null,
            ],
            'directors' => $directors->map(fn ($d) => [
                ...$this->person($d, (string) $d->DirectorName),
                'appointed_on' => self::date($d->AppointDate),
                'in_office' => (int) $d->IsRRRR === 0 && ! (int) $d->IsDeceased,
                'left_on' => self::date($d->RRRRDate),
                'managing_director' => (bool) $d->IsManDirector,
                'alternate' => (bool) $d->IsAltDirector,
            ])->values()->all(),
            'secretaries' => $secretaries->map(fn ($s) => [
                ...$this->person($s, (string) $s->SecretaryName),
                'appointed_on' => self::date($s->AppointDate),
                'in_office' => (int) $s->IsRR === 0,
                'left_on' => self::date($s->RRDate),
                'licence_no' => trim((string) $s->SecretaryLicenseNo) ?: null,
                'practising_certificate_no' => trim((string) $s->SecretaryCertificateNo) ?: null,
                'firm' => trim((string) $s->FirmName) ?: null,
            ])->values()->all(),
            'members' => $this->members($compId),
            'auditors' => $this->db->table('CompanyAuditor')->where('CompId', $compId)->where('IsRR', 0)->pluck('AuditorName')->map(fn ($n) => trim($n))->values()->all(),
            'tax_agents' => $this->db->table('CompanyTaxAgent')->where('CompId', $compId)->where('IsRR', 0)->pluck('TaxAgentName')->map(fn ($n) => trim($n))->values()->all(),
            'read_at' => $this->db->table('_mirror')->where('key', 'exported_at')->value('value'),
        ];
    }

    /**
     * The current members, one per person: their details (from their latest certificate) and
     * holdings by category (ordinary, preference …) and kind (cash, otherwise, total).
     *
     * From the share certificates (CompanyCertificate), not the event log: a certificate in
     * force has no DateOut. MemberActivity keeps the issuing row of a transferred certificate
     * without a DateOut (its cancellation is a separate row), so reading holdings there
     * counted transferred shares twice (comsec:compare).
     */
    private function members(int $compId): array
    {
        $rows = $this->db->table('CompanyCertificate')->where('CompId', $compId)->whereNull('DateOut')
            ->orderBy('DateIn')->orderBy('CertNo')->get();
        $members = [];
        foreach ($rows as $row) {
            $key = (string) $row->PersonId;
            $members[$key] ??= ['shares' => []];
            // The latest event's details are the member's current ones.
            $members[$key] = [...$members[$key], ...$this->person($row, (string) $row->MemberName)];
            if ((bool) $row->IsCompany) {
                $members[$key]['id_type'] = 'Company No.';
                $members[$key]['id_no'] = trim((string) ($row->NewBusRegisterNumber ?? '')) ?: self::oldNumber($row->BusRegisterNo0, $row->BusRegisterNo1);
                $members[$key]['represented_by'] = trim((string) $row->RepresentBy) ?: null;
            }
            $category = strtolower(strtok((string) $this->code('ShareCategory', 'SCatId', 'Name', $row->SCatId), ' ') ?: 'ordinary');
            $cash = (float) $row->UnitShareCash;
            $other = (float) $row->UnitShareOtherwise;
            $amount = (float) $row->ConsiderAmt;
            $cashAmount = $cash + $other > 0 ? round($amount * $cash / ($cash + $other), 2) : 0.0;
            foreach ([$category, 'all'] as $cat) {
                foreach (['cash' => [$cash, $cashAmount], 'otherwise' => [$other, round($amount - $cashAmount, 2)], 'total' => [$cash + $other, $amount]] as $kind => [$u, $a]) {
                    $members[$key]['shares'][$cat][$kind]['units'] = ($members[$key]['shares'][$cat][$kind]['units'] ?? 0) + $u;
                    $members[$key]['shares'][$cat][$kind]['amount'] = round(($members[$key]['shares'][$cat][$kind]['amount'] ?? 0) + $a, 2);
                }
            }
        }

        return array_values($members);
    }

    /** The person fields shared by director, secretary and member rows. */
    private function person(object $row, string $name): array
    {
        $ic = preg_replace('/\D/', '', ($row->ICNo0 ?? '').($row->ICNo1 ?? '').($row->ICNo2 ?? ''));
        $passport = trim((string) ($row->PassportNo ?? ''));
        // Another kind of ID (e.g. MyPR) is kept in ComSec's "custom ID" fields (comsec:compare).
        $custom = (bool) ($row->UseCustomID ?? false) && trim((string) ($row->CustomID ?? '')) !== '';
        [$type, $number] = match (true) {
            $custom => [trim((string) ($row->CustomText ?? '')) ?: 'Other ID', trim((string) $row->CustomID)],
            strlen($ic) === 12 => ['MyKad', substr($ic, 0, 6).'-'.substr($ic, 6, 2).'-'.substr($ic, 8)],
            $passport !== '' => ['Passport', $passport],
            trim((string) ($row->OldICNo ?? '')) !== '' => ['Old IC', trim((string) $row->OldICNo)],
            default => [null, null],
        };
        $country = $this->db->table('Country')->where('CountryId', $row->CountryResId ?? null)->first();
        // A corporate shareholder is sometimes entered as a person with a custom ID such as
        // "Company Registration" (PD 11 run): treat it as a company too.
        $listedAsCompany = (bool) ($row->IsCompany ?? false);
        $isCompany = $listedAsCompany || ($custom && (preg_match('/compan|registration|syarikat|business|SSM|ROC/i', (string) $type)
            || preg_match('/^\d{12}\b|^\d{4,7}-?[A-Z]\b/', (string) $number)));

        return [
            'person_id' => isset($row->PersonId) ? (int) $row->PersonId : (isset($row->MemberId) ? (int) $row->MemberId : null),
            'name' => trim($name),
            'id_type' => $type,
            'id_no' => $number,
            'passport_expiry' => $type === 'Passport' ? self::date($row->PassportNoExpiryDate ?? null) : '-',
            'nationality' => $country->Adjective ?? null,
            'nationality_country' => $country->Name ?? null,
            'country' => $this->db->table('Country')->where('CountryId', $row->CountryId ?? $row->RCountryId ?? null)->value('Name') ?? ($country->Name ?? null),
            // Not applicable to a company: "-", as forms write it, not a gap.
            'date_of_birth' => $isCompany ? '-' : self::date($row->DateOfBirth ?? null),
            'race' => $isCompany ? '-' : $this->code('Race', 'RaceId', 'Name', $row->RaceId ?? null),
            'gender' => $isCompany ? '-' : ((bool) ($row->IsMale ?? false) ? 'Male' : 'Female'),
            'occupation' => trim((string) ($row->Occupation ?? '')) ?: null,
            'address' => self::address($row->Address ?? null, $row->PostCode ?? null, $row->Town ?? null, $row->State ?? null),
            // As the letters print it: the address lines, "postcode town,", state.
            'address_lines' => array_values(array_filter([
                ...array_map('trim', preg_split('/\R/', (string) ($row->Address ?? ''))),
                ($place = trim(trim((string) ($row->PostCode ?? '')).' '.trim((string) ($row->Town ?? '')))) !== '' ? $place.',' : '',
                trim((string) ($row->State ?? '')),
            ])),
            'phone' => self::phone($row->HPNo0 ?? null, $row->HPNo1 ?? null) ?? self::phone($row->TelNo0 ?? null, $row->TelNo1 ?? null),
            'email' => str_contains((string) ($row->Email ?? ''), '@') ? trim($row->Email) : null,
            'is_company' => $isCompany,
            // As ComSec flags it (its Personal Listing lists everyone not flagged).
            'listed_as_company' => $listedAsCompany,
        ];
    }

    /** @var array<string, Collection> */
    private array $codes = [];

    private function code(string $table, string $key, string $label, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $this->codes[$table] ??= $this->db->table($table)->pluck($label, $key);
        $text = trim((string) ($this->codes[$table][$value] ?? ''));

        return $text !== '' ? $text : null;
    }

    /** "2020-01-02 00:00:00" → "02/01/2020". */
    public static function date(mixed $value): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m) && $m[1] > 1900 ? "{$m[3]}/{$m[2]}/{$m[1]}" : null;
    }

    private static function oldNumber(mixed $digits, mixed $letter): ?string
    {
        $digits = trim((string) $digits);

        return $digits !== '' ? $digits.(trim((string) $letter) !== '' ? '-'.strtoupper(trim((string) $letter)) : '') : null;
    }

    private static function phone(mixed $prefix, mixed $number): ?string
    {
        $prefix = trim((string) $prefix);
        $number = trim((string) $number);

        return $number === '' ? null : ($prefix !== '' ? "{$prefix}-{$number}" : $number);
    }

    /** Address lines with post code, town and state, as one line: "Lot 1, Jalan Contoh, 88000 Kota Kinabalu, Sabah." */
    public static function address(mixed $lines, mixed $postcode, mixed $town, mixed $state): ?string
    {
        $parts = array_values(array_filter(array_map(fn ($l) => trim($l, " \t,."), [
            ...preg_split('/\R/', (string) $lines),
            trim(trim((string) $postcode).' '.trim((string) $town)),
            (string) $state,
        ])));

        return $parts ? implode(', ', $parts).'.' : null;
    }
}
