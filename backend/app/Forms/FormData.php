<?php

namespace App\Forms;

use App\Companies\CompanyRecords;
use App\Comsec\ComsecData;
use App\Comsec\ComsecMirror;
use App\Jobs\ProcessFormRun;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Everything a form can be filled from for one company, under plain names (paths for
 * FormValue): the Master Listing row, the full ComSec record (directors, members and their
 * shares, secretaries), the firm that handles it and today's date.
 *
 *   company    name, registration ("<new> (<old>)"), new_no, old_no, ref_no, incorporated_on,
 *              registered_address, email, tel, hp, type_of_shares, details_of_shares, year_end
 *   listing    every Master Listing column as read ("Tax File No", "MSIC Code(s)", …)
 *   firm       name, name_upper, registration, address, tel, email
 *   secretary  name, mia_no, practising_certificate_no, nric, address, phone, email
 *   members    one per person: name, id_type (MyKad / Passport / Company No.), id_no,
 *              passport_expiry ("-", or null for a passport holder: ComSec has no expiry date),
 *              nationality, country, date_of_birth (d/m/Y), race, gender, address, phone,
 *              email, is_company, shares.<category>.<cash|otherwise|total>.<units|amount>
 *              (category: ordinary, preference, …; also shares.all.…)
 *   directors  name, id_type, id_no, nationality, date_of_birth, race, gender, address, phone, email
 *   share_capital  <category>.<cash|otherwise|total>.<units|amount>, the members' totals
 *   today      Y-m-d
 *   record_read_at  when the full record was read
 *
 * Amounts: each Member-tab row is one share event with its units paid in cash (Share(C)) and
 * otherwise (Share(O)) and its consideration (Con Amt), shared between them by units.
 */
class FormData
{
    /** The data, or null if the company has no full record yet (members and secretaries are only there). */
    public static function for(Company $company): ?array
    {
        // The copy of ComSec's database first (D-032): every company, instantly.
        if ($fromDatabase = self::fromDatabase($company)) {
            return $fromDatabase;
        }
        $record = $company->comsec_record;
        if (! is_array($record) || ! isset($record['members'])) {
            return null;
        }

        return [
            ...self::listing($company),
            'secretary' => self::secretary($company, $record['secretaries'] ?? []),
            'members' => self::members($record['members'] ?? []),
            'directors' => array_values(array_map(fn ($p) => self::person($p, 'Name'), self::unique($record['directors'] ?? []))),
            'share_capital' => self::capital(self::members($record['members'] ?? [])),
            'record_read_at' => $company->record_read_at?->format('Y-m-d H:i'),
        ];
    }

    /**
     * A company's data for filling forms if it is recent enough to use: from the copy of
     * ComSec's database when it was copied within CompanyRecords::FRESH_HOURS (the scans copy
     * it three times a day), else from a full record read within ProcessFormRun::FRESH_DAYS.
     * Null when ComSec has to be read first.
     */
    public static function ready(Company $company): ?array
    {
        if (self::copyIsRecent() && ($data = self::fromDatabase($company))) {
            return $data;
        }
        $fresh = $company->record_read_at && $company->record_read_at->gt(now()->subDays(ProcessFormRun::FRESH_DAYS));

        return $fresh ? self::for($company) : null;
    }

    /** Whether ComSec has to be read for this company before its forms can be filled. */
    public static function needsRead(Company $company): bool
    {
        if (self::copyIsRecent() && ComsecData::current()?->compId($company) !== null) {
            return false;
        }

        return ! $company->record_read_at || $company->record_read_at->lte(now()->subDays(ProcessFormRun::FRESH_DAYS));
    }

    /**
     * Copies ComSec's database again when the copy is too old to use, so a run does not fall
     * back to reading ComSec's screens through the worker (a sample waited
     * for a worker that was not running, after the backend had been off for two days).
     * Returns a note for staff when the copy could not be made.
     */
    public static function freshenCopy(ComsecMirror $mirror): ?string
    {
        if (self::copyIsRecent() || ! $mirror->configured()) {
            return null;
        }
        try {
            $mirror->freshen(CompanyRecords::FRESH_HOURS * 3600, 'forms');

            return null;
        } catch (Throwable $e) {
            report($e);

            return "ComSec's database could not be copied just now (is the ComSec server PC on?).";
        }
    }

    /** Whether a run will copy ComSec's database first (it is set up and the copy is old). */
    public static function willCopy(ComsecMirror $mirror): bool
    {
        return ! self::copyIsRecent() && $mirror->configured();
    }

    private static function copyIsRecent(): bool
    {
        $copied = ComsecMirror::status()['refreshed_at'] ?? null;

        return $copied !== null && CarbonImmutable::parse($copied)->gt(now()->subHours(CompanyRecords::FRESH_HOURS));
    }

    /**
     * The same data from the copy of ComSec's database (ComsecData), with more than the
     * screens give (the passport expiry date, all addresses, past officers); null if there is
     * no copy or ComSec has no such company.
     */
    public static function fromDatabase(Company $company): ?array
    {
        $comsec = ComsecData::current();
        $compId = $comsec?->compId($company);
        $record = $compId !== null ? $comsec->record($compId) : null;
        if (! $record) {
            return null;
        }
        $base = self::listing($company);
        $current = fn (array $people) => array_values(array_filter($people, fn ($p) => $p['in_office']));
        $secretary = $current($record['secretaries'])[0] ?? null;
        $assigned = $company->secretary;

        return [
            ...$base,
            'company' => [...$base['company'], ...array_filter($record['company'], fn ($v) => $v !== null),
                'name' => $base['company']['name'] ?: $record['company']['name'],
                'registration' => $base['company']['registration'] ?: trim(($record['company']['new_no'] ?? '').' ('.($record['company']['old_no'] ?? '').')')],
            'secretary' => [
                'name' => $assigned->name ?? ($secretary['name'] ?? $company->secretary_name),
                'mia_no' => $assigned->mia_no ?? ($secretary['licence_no'] ?? null),
                'practising_certificate_no' => $assigned->practising_certificate_no ?? ($secretary['practising_certificate_no'] ?? null),
                'nric' => $secretary['id_no'] ?? null,
                'address' => $secretary['address'] ?? null,
                'phone' => $secretary['phone'] ?? null,
                'email' => $assigned->email ?? ($secretary['email'] ?? null),
            ],
            'members' => $record['members'],
            'directors' => $current($record['directors']),
            'past_directors' => array_values(array_filter($record['directors'], fn ($p) => ! $p['in_office'])),
            'secretaries' => $current($record['secretaries']),
            'auditors' => $record['auditors'],
            'tax_agents' => $record['tax_agents'],
            'share_capital' => self::capital($record['members']),
            'record_read_at' => $record['read_at'],
            'source' => 'ComSec database',
        ];
    }

    /** What is known without the full record: the company, its listing row, the firm and today. */
    public static function listing(Company $company): array
    {
        $firm = config('reminders.firms.'.$company->sender(), []);
        $new = (string) $company->new_registration_no;
        $old = (string) $company->registration_no;

        return [
            'company' => [
                'name' => $company->name,
                'registration' => trim($new.($old !== '' ? " ({$old})" : '')),
                'new_no' => $new,
                'old_no' => $old,
                'ref_no' => $company->ref_no,
                'incorporated_on' => $company->incorporated_on?->format('d/m/Y'),
                'registered_address' => self::oneLine((string) $company->registered_address),
                'email' => $company->email,
                'tel' => $company->tel,
                'hp' => $company->hp,
                'year_end' => $company->year_end,
                'type_of_shares' => $company->type_of_shares,
                'details_of_shares' => $company->details_of_shares,
            ],
            'listing' => $company->listing_row ?? [],
            'firm' => [
                'name' => $firm['name'] ?? null,
                'name_upper' => isset($firm['name']) ? mb_strtoupper($firm['name']) : null,
                'registration' => $firm['registration'] ?? null,
                'address' => $firm['address'] ?? null,
                'tel' => $firm['tel'] ?? null,
                'email' => $firm['email'] ?? null,
            ],
            'today' => Date::now(config('assistant.timezone'))->format('Y-m-d'),
        ];
    }

    private static function secretary(Company $company, array $rows): array
    {
        $assigned = $company->secretary;
        $name = $assigned->name ?? $company->secretary_name;
        $match = null;
        $secretaries = self::unique($rows);
        foreach ($secretaries as $row) {
            if ($name && self::key(self::value($row, 'txtName') ?: ($row['listed']['Name'] ?? '')) === self::key($name)) {
                $match = $row;
            }
        }
        // No secretary named in the listing: the record's only one.
        if (! $match && ! $name && count($secretaries) === 1) {
            $match = $secretaries[0];
            $name = self::person($match, 'Name')['name'];
        }
        $person = $match ? self::person($match, 'Name') : [];

        return [
            'name' => $name,
            'mia_no' => $assigned->mia_no ?? null,
            'practising_certificate_no' => $assigned->practising_certificate_no ?? null,
            'nric' => $person['id_no'] ?? null,
            'address' => $person['address'] ?? null,
            'phone' => $person['phone'] ?? null,
            'email' => $assigned->email ?? ($person['email'] ?? null),
        ];
    }

    /** One entry per person, their share events added up. @return list<array> */
    private static function members(array $rows): array
    {
        $people = [];
        foreach ($rows as $row) {
            $key = self::personKey($row, 'Name');
            if ($key === null) {
                continue;
            }
            $people[$key] ??= [...self::person($row, 'Name'), 'shares' => []];
            $listed = $row['listed'] ?? [];
            $category = self::category((string) ($listed['Share Category'] ?? 'Ordinary'));
            $cash = self::number($listed['Share(C)'] ?? 0);
            $other = self::number($listed['Share(O)'] ?? 0);
            $units = self::number($listed['Total Share'] ?? 0) ?: $cash + $other;
            $amount = self::number($listed['Con Amt'] ?? 0);
            $cashAmount = $units > 0 ? round($amount * $cash / $units, 2) : 0;
            foreach ([$category, 'all'] as $cat) {
                foreach (['cash' => [$cash, $cashAmount], 'otherwise' => [$other, round($amount - $cashAmount, 2)], 'total' => [$cash + $other, $amount]] as $kind => [$u, $a]) {
                    $people[$key]['shares'][$cat][$kind]['units'] = ($people[$key]['shares'][$cat][$kind]['units'] ?? 0) + $u;
                    $people[$key]['shares'][$cat][$kind]['amount'] = round(($people[$key]['shares'][$cat][$kind]['amount'] ?? 0) + $a, 2);
                }
            }
        }

        return array_values($people);
    }

    /** @param  list<array>  $members */
    private static function capital(array $members): array
    {
        $capital = [];
        foreach ($members as $member) {
            foreach ($member['shares'] as $cat => $kinds) {
                foreach ($kinds as $kind => $v) {
                    $capital[$cat][$kind]['units'] = ($capital[$cat][$kind]['units'] ?? 0) + $v['units'];
                    $capital[$cat][$kind]['amount'] = round(($capital[$cat][$kind]['amount'] ?? 0) + $v['amount'], 2);
                }
            }
        }

        return $capital;
    }

    /** A director, secretary or member from a lookup row and its detail window. */
    private static function person(array $row, string $nameColumn): array
    {
        $v = fn (string $id) => self::value($row, $id);
        $ic = preg_replace('/\D/', '', $v('txtICNo0').$v('txtICNo1').$v('txtICNo2'));
        $passport = $v('txtPassportNo');
        $company = ($row['detail_window'] ?? null) !== null && str_contains((string) $row['detail_window'], 'for Company');
        [$type, $number] = match (true) {
            $company => ['Company No.', trim($v('txtNewRegistrationNo') ?: $v('txtCompanyNo'))],
            strlen($ic) === 12 => ['MyKad', substr($ic, 0, 6).'-'.substr($ic, 6, 2).'-'.substr($ic, 8)],
            $passport !== '' => ['Passport', $passport],
            $v('txtOldICNo') !== '' => ['Old IC', $v('txtOldICNo')],
            default => [null, null],
        };
        $address = self::oneLine(implode("\n", array_filter([
            $v('txtAddress'),
            trim($v('txtPostCode').' '.$v('txtTown')),
            $v('cbState'),
        ])));
        $phone = self::phone($v('txtHPNo0'), $v('txtHPNo1')) ?: self::phone($v('txtTelNo0'), $v('txtTelNo1'));

        return [
            'name' => $v('txtName') ?: trim((string) ($row['listed'][$nameColumn] ?? '')),
            'id_type' => $type,
            'id_no' => $number,
            'passport_expiry' => $type === 'Passport' ? null : '-',
            'nationality' => $v('cbCountryResId') ?: null,
            'country' => $v('lupRCountry') ?: null,
            // Not applicable to a company: "-", not a gap.
            'date_of_birth' => $company ? '-' : self::dob($row),
            'race' => $company ? '-' : ($v('cbRace') ?: null),
            'gender' => $company ? '-' : ($v('cbIsMale') ?: null),
            'address' => $address !== '' ? $address : null,
            'phone' => $phone,
            'email' => str_contains($v('txtEmail'), '@') ? $v('txtEmail') : null,
            'is_company' => $company,
        ];
    }

    /** Rows of the same person once (the Member tab has one row per share event). */
    private static function unique(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (($key = self::personKey($row, 'Name')) !== null) {
                $out[$key] ??= $row;
            }
        }

        return array_values($out);
    }

    private static function personKey(array $row, string $nameColumn): ?string
    {
        $ic = preg_replace('/\D/', '', self::value($row, 'txtICNo0').self::value($row, 'txtICNo1').self::value($row, 'txtICNo2'));
        if (strlen($ic) >= 6) {
            return "ic:{$ic}";
        }
        if (($pp = self::value($row, 'txtPassportNo')) !== '') {
            return 'pp:'.strtoupper($pp);
        }
        $name = self::value($row, 'txtName') ?: trim((string) ($row['listed'][$nameColumn] ?? ''));

        return $name === '' ? null : 'name:'.self::key($name);
    }

    private static function value(array $row, string $id): string
    {
        return trim((string) ($row['details'][$id]['value'] ?? ''));
    }

    /** ComSec's date of birth (d/m/yyyy) as dd/mm/yyyy, unless its tick box is off. */
    private static function dob(array $row): ?string
    {
        $field = $row['details']['dtDateOfBirth'] ?? null;
        if (! is_array($field) || ($field['in_use'] ?? true) === false) {
            return null;
        }
        if (! preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', trim((string) ($field['value'] ?? '')), $m)) {
            return null;
        }

        return sprintf('%02d/%02d/%04d', $m[1], $m[2], $m[3]);
    }

    private static function phone(string $a, string $b): ?string
    {
        $phone = trim($a.($a !== '' && $b !== '' ? '-' : '').$b);

        return $phone !== '' ? $phone : null;
    }

    /** "ORDINARY SHARE", "Ordinary" → "ordinary". */
    private static function category(string $category): string
    {
        $first = strtolower((string) strtok(trim($category), ' '));

        return $first !== '' ? $first : 'ordinary';
    }

    private static function number(mixed $value): float
    {
        $n = str_replace([',', 'RM', ' '], '', (string) $value);

        return is_numeric($n) ? (float) $n : 0.0;
    }

    private static function key(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    }

    /** Address lines as one line: "Lot 1, Jalan Contoh, 88000 Kota Kinabalu, Sabah." */
    private static function oneLine(string $text): string
    {
        $lines = array_values(array_filter(array_map(fn ($l) => trim($l, " \t,"), preg_split('/\R/', $text))));

        return $lines ? rtrim(implode(', ', $lines), '.').'.' : '';
    }
}
