<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Reminders\LetterDates;
use App\Reminders\ReminderLetters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** Reminders step 2: the letters' dates, wording and preview. All data invented. */
class ReminderLettersTest extends TestCase
{
    use RefreshDatabase;

    private function company(array $extra = []): Company
    {
        return Company::create([
            'name' => 'CONTOH TEST SDN. BHD.', 'new_registration_no' => '202001000001', 'registration_no' => '100001-A',
            'ref_no' => 'A001', 'year_end' => 'Jun-2025', 'incorporated_on' => '2010-07-15', 'email' => 'info@example.test',
            'secretary_name' => 'TAN DUMMY', 'registered_address' => "Lot 1, Jalan Ujian,\nTaman Contoh,\nSabah", ...$extra,
        ]);
    }

    private function letter(string $view, array $data): string
    {
        return (new ReminderLetters)->html($view, [
            'firm' => ReminderLetters::letterhead('Firm A'), 'date' => '01/09/2026', 'company' => 'CONTOH TEST SDN. BHD.',
            'registration' => '202001000001 (100001-A)', 'address' => ['Lot 1, Jalan Ujian,', 'Sabah'], 'signatory' => 'TAN DUMMY', ...$data,
        ]);
    }

    public function test_fs_dates_follow_the_year_end(): void
    {
        $this->assertSame('2026-06-30', LetterDates::financialYearEnd(6, CarbonImmutable::create(2026, 9, 1))->toDateString());
        $this->assertSame('2025-10-31', LetterDates::financialYearEnd(10, CarbonImmutable::create(2026, 1, 1))->toDateString());
        $this->assertSame('2026-12-30', LetterDates::financialStatementsDue(CarbonImmutable::create(2026, 6, 30))->toDateString()); // as ComSec's Acc. Next Due
        $this->assertSame('2026-07-31', LetterDates::financialStatementsDue(CarbonImmutable::create(2026, 1, 31))->toDateString());
    }

    public function test_ar_dates_follow_the_anniversary(): void
    {
        $incorporated = CarbonImmutable::create(2010, 7, 15);
        $anniversary = LetterDates::anniversary($incorporated, CarbonImmutable::create(2026, 6, 15));
        $this->assertSame('2026-07-15', $anniversary->toDateString());
        $this->assertSame('2026-08-14', LetterDates::annualReturnDue($anniversary)->toDateString());
        // The office's sample: anniversary 11/8 → "not later than 10/09/2026".
        $this->assertSame('2026-09-10', LetterDates::annualReturnDue(CarbonImmutable::create(2026, 8, 11))->toDateString());
        $this->assertSame('2027-02-28', LetterDates::anniversary(CarbonImmutable::create(2012, 2, 29), CarbonImmutable::create(2027, 1, 28))->toDateString());
    }

    public function test_fs_letter_wording(): void
    {
        $html = $this->letter('letters.fs', ['yearEnd' => '30/06/2026', 'due' => '30/12/2026']);
        foreach (['Example Management PLT', 'Board of Director', 'CONTOH TEST SDN. BHD.', '202001000001 (100001-A)',
            'SECTION 248(1), SECTION 258 AND SECTION 259', 'financial statements ended <strong>30/06/2026</strong>',
            'not later than 30/12/2026', 'Section 259, a company shall', 'Need not to bear any signature', 'TAN DUMMY'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_ar_and_bo_letter_wording(): void
    {
        $ar = $this->letter('letters.ar', ['year' => 2026, 'due' => '14/08/2026']);
        $this->assertStringContainsString('SECTION 68', $ar);
        $this->assertStringContainsString('Annual Return for the year <strong>2026</strong> to Registrar <strong>not later than 14/08/2026</strong>', $ar);

        $bo = $this->letter('letters.bo', ['member' => 'ALI BIN TEST', 'memberAddress' => ['Lot 9, Jalan Contoh']]);
        foreach (['ALI BIN TEST', 'Member of CONTOH TEST SDN. BHD.', 'Re: CONTOH TEST SDN. BHD. ("Company")',
            'subsection 60C(1)', 'For and on behalf of', 'The beneficial ownership information', 'Criteria F', 'Page 2 of 2'] as $text) {
            $this->assertStringContainsString($text, $bo);
        }
    }

    public function test_pdfs_are_produced(): void
    {
        $letters = new ReminderLetters;
        $company = $this->company();
        $sent = CarbonImmutable::create(2026, 9, 1);
        $this->assertStringStartsWith('%PDF', $letters->financialStatement($company, $sent));
        $this->assertStringStartsWith('%PDF', $letters->annualReturn($company, $sent));
        $this->assertStringStartsWith('%PDF', $letters->beneficialOwnership($company, ['name' => 'ALI BIN TEST', 'address' => "Lot 9\nSabah"], $sent));
    }

    public function test_each_company_gets_its_firms_letterhead_also_in_test_mode(): void
    {
        $firmB = $this->company(['ref_no' => 'K-A002']);
        $this->assertSame('Firm B', ReminderLetters::firmFor($firmB));
        $this->assertSame('Firm A', ReminderLetters::firmFor($this->company(['ref_no' => 'A003', 'new_registration_no' => '202001000003'])));

        config(['reminders.test_mode' => false]);
        $this->assertSame('Firm B', ReminderLetters::firmFor($firmB));
        $this->assertSame('Sample Services Sdn. Bhd.', ReminderLetters::letterhead('Firm B')['name']);
        $this->assertStringStartsWith('data:image/png;base64,', ReminderLetters::letterhead('Firm B')['logo_uri']);
        $this->assertStringStartsWith('data:image/png;base64,', ReminderLetters::letterhead('Firm A')['logo_uri']);
        $this->assertStringStartsWith('%PDF', (new ReminderLetters)->annualReturn($firmB, CarbonImmutable::create(2026, 6, 15)));
        // The BO letter has the logo too, and still fits on two pages.
        $bo = (new ReminderLetters)->beneficialOwnership($firmB, ['name' => 'ALI BIN TEST',
            'address' => ['10-03 Blok Contoh', 'Jalan Ujian', 'Taman Contoh', '88400 Kota Kinabalu,', 'Sabah']], CarbonImmutable::create(2026, 6, 15));
        $this->assertStringContainsString('/Subtype /Image', $bo);
        $this->assertSame(2, preg_match_all('#/Type\s*/Page\b(?!s)#', $bo));

        config(['reminders.firms.Firm B.name' => null]);
        $this->expectException(RuntimeException::class);
        ReminderLetters::letterhead('Firm B');
    }

    public function test_fs_needs_a_year_end(): void
    {
        $this->expectException(RuntimeException::class);
        (new ReminderLetters)->financialStatement($this->company(['year_end' => null]), CarbonImmutable::create(2026, 9, 1));
    }

    public function test_dashboard_previews(): void
    {
        $company = $this->company();
        foreach (['fs', 'ar', 'bo'] as $type) {
            $this->get("/dashboard/companies/{$company->id}/letters/{$type}")
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->get("/dashboard/companies/{$company->id}/letters/fs?date=2026-09-01")->assertOk();
        $this->get('/dashboard/companies')->assertSee("/dashboard/companies/{$company->id}/letters/bo");

        $noYearEnd = $this->company(['name' => 'DUMMY TRADING SDN. BHD.', 'new_registration_no' => '202001000002', 'year_end' => null]);
        $this->get("/dashboard/companies/{$noYearEnd->id}/letters/fs")->assertStatus(422);
    }
}
