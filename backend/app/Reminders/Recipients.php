<?php

namespace App\Reminders;

use App\Models\Company;

/**
 * Who receives which letters (REMINDERS.md §5), from a company and, for AR & BO, the
 * ComSec lookup of its directors and members:
 * - FS: the company email.
 * - AR & BO: the company email gets the AR and every member's BO letter; each director
 *   gets the AR; each member gets their own BO letter; a director who is also a member
 *   gets both in one email. One email per address.
 * Anyone without an email is listed for a notice to the secretary instead.
 */
final class Recipients
{
    /**
     * @return array{emails: list<array{email: string, names: list<string>, roles: list<string>, letters: list<array>}>, missing: list<string>}
     */
    public static function forFs(Company $company): array
    {
        $out = ['emails' => [], 'missing' => []];
        if (self::email($company->email)) {
            $out['emails'][] = ['email' => self::email($company->email), 'names' => [$company->name], 'roles' => ['company'], 'letters' => [['type' => 'fs']]];
        } else {
            $out['missing'][] = "{$company->name} (the company): Financial Statement reminder";
        }

        return $out;
    }

    /**
     * @param  array  $lookup  the worker's lookup result (directors and members with details)
     * @return array{emails: list<array>, missing: list<string>, members: list<array>, directors: list<array>}
     */
    public static function forArBo(Company $company, array $lookup): array
    {
        return self::arBo($company, self::people($lookup['directors'] ?? [], 'Director Name'), self::people($lookup['members'] ?? [], 'Name'));
    }

    /**
     * The same from ComSec's database (D-034): a ComsecData record's directors in office and
     * current members.
     *
     * @return array{emails: list<array>, missing: list<string>, members: list<array>, directors: list<array>}
     */
    public static function forArBoFromDatabase(Company $company, array $record): array
    {
        $person = fn (array $p) => [
            'key' => match (true) {
                $p['id_type'] === 'MyKad' => 'ic:'.preg_replace('/\D/', '', (string) $p['id_no']),
                $p['id_type'] === 'Passport' => 'pp:'.strtoupper((string) $p['id_no']),
                default => 'name:'.self::name($p['name']),
            },
            'name' => $p['name'],
            'email' => self::email($p['email']),
            'address' => $p['address_lines'] ?? [],
        ];

        return self::arBo($company,
            array_map($person, array_values(array_filter($record['directors'] ?? [], fn ($d) => $d['in_office']))),
            array_map($person, $record['members'] ?? []));
    }

    /**
     * @param  list<array{key: string, name: string, email: ?string, address: list<string>}>  $directors
     * @param  list<array{key: string, name: string, email: ?string, address: list<string>}>  $members
     */
    private static function arBo(Company $company, array $directors, array $members): array
    {

        $byEmail = [];
        $missing = [];
        $add = function (?string $email, string $name, string $role, array $letters) use (&$byEmail) {
            $key = strtolower($email);
            $byEmail[$key] ??= ['email' => $email, 'names' => [], 'roles' => [], 'letters' => []];
            $entry = &$byEmail[$key];
            if (! in_array($name, $entry['names'], true)) {
                $entry['names'][] = $name;
            }
            if (! in_array($role, $entry['roles'], true)) {
                $entry['roles'][] = $role;
            }
            foreach ($letters as $letter) {
                if (! in_array($letter, $entry['letters'], true)) {
                    $entry['letters'][] = $letter;
                }
            }
        };
        $bo = fn (array $member) => ['type' => 'bo', 'member' => ['name' => $member['name'], 'address' => $member['address']]];

        // The company: AR and every member's BO letter.
        if ($email = self::email($company->email)) {
            $add($email, $company->name, 'company', [['type' => 'ar'], ...array_map($bo, $members)]);
        } else {
            $missing[] = "{$company->name} (the company): Annual Return and all members' Beneficial Ownership letters";
        }

        // People: directors get the AR, members their own BO; both if both.
        $people = [];
        foreach ($directors as $d) {
            $people[$d['key']] = ['name' => $d['name'], 'email' => $d['email'], 'letters' => [['type' => 'ar']], 'roles' => ['director']];
        }
        foreach ($members as $m) {
            if (isset($people[$m['key']])) {
                $people[$m['key']]['letters'][] = $bo($m);
                $people[$m['key']]['roles'][] = 'member';
                $people[$m['key']]['email'] ??= $m['email'];
            } else {
                $people[$m['key']] = ['name' => $m['name'], 'email' => $m['email'], 'letters' => [$bo($m)], 'roles' => ['member']];
            }
        }
        foreach ($people as $p) {
            if ($p['email']) {
                foreach ($p['roles'] as $role) {
                    $add($p['email'], $p['name'], $role, $p['letters']);
                }
            } else {
                $what = implode(' and ', array_map(fn ($r) => $r === 'director' ? 'Annual Return' : 'Beneficial Ownership letter', $p['roles']));
                $missing[] = "{$p['name']} (".implode(' and ', $p['roles'])."): {$what}";
            }
        }

        return ['emails' => array_values($byEmail), 'missing' => $missing, 'members' => $members, 'directors' => $directors];
    }

    /**
     * People from a lookup tab, one per person (the Member tab lists one row per share
     * event): matched by IC number, else passport, else name.
     *
     * @return list<array{key: string, name: string, email: ?string, address: list<string>}>
     */
    public static function people(array $rows, string $nameColumn): array
    {
        $people = [];
        foreach ($rows as $row) {
            $d = $row['details'] ?? [];
            $value = fn (string $id) => trim((string) ($d[$id]['value'] ?? ''));
            $name = $value('txtName') ?: trim((string) ($row['listed'][$nameColumn] ?? ''));
            if ($name === '') {
                continue;
            }
            $ic = preg_replace('/\D/', '', $value('txtICNo0').$value('txtICNo1').$value('txtICNo2'));
            $key = strlen($ic) >= 6 ? "ic:{$ic}"
                : ($value('txtPassportNo') !== '' ? 'pp:'.strtoupper($value('txtPassportNo')) : 'name:'.self::name($name));
            if (isset($people[$key])) {
                $people[$key]['email'] ??= self::email($value('txtEmail'));

                continue;
            }
            $address = array_values(array_filter(array_map('trim', preg_split('/\R/', $value('txtAddress')))));
            $place = trim($value('txtPostCode').' '.$value('txtTown'));
            if ($place !== '') {
                $address[] = $place.',';
            }
            if ($value('cbState') !== '') {
                $address[] = $value('cbState');
            }
            $people[$key] = ['key' => $key, 'name' => $name, 'email' => self::email($value('txtEmail')), 'address' => $address];
        }

        return array_values($people);
    }

    private static function name(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    }

    private static function email(?string $email): ?string
    {
        $email = trim((string) $email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
