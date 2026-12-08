<?php

namespace App\Documents;

use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * Statutory forms filled from the office's own Word files (resources/forms), so the Word
 * file keeps the form's exact wording and layout; the PDF draws the same form.
 *
 * A form document's spec has `form` (a key of FORMS) and `fields` instead of blocks.
 */
class Forms
{
    /**
     * Each form: its title, Word template and the fields it needs.
     *
     * section_201: "Declaration by a person before appointment as director" (Companies Act
     * 2016, s.201), from the office's blank form. Paragraphs 4 and 5 (court
     * leave) and "Promoter" are struck out, as on the office's form for a new director.
     */
    public const FORMS = [
        'section_201' => [
            'title' => 'Section 201 Declaration',
            'template' => 'section-201.docx',
            'fields' => ['company', 'company_no', 'name', 'id_type', 'id_no', 'date'],
        ],
    ];

    public const ID_TYPES = ['NRIC', 'Passport'];

    /** @return list<string> what is wrong with a form's details */
    public static function problems(string $form, array $fields): array
    {
        if (! isset(self::FORMS[$form])) {
            return ['form must be one of '.implode(', ', array_keys(self::FORMS))];
        }
        $problems = [];
        foreach (self::FORMS[$form]['fields'] as $field) {
            if ($field !== 'date' && trim((string) ($fields[$field] ?? '')) === '') {
                $problems[] = "{$field} is empty";
            }
        }
        if (! in_array($fields['id_type'] ?? null, self::ID_TYPES, true)) {
            $problems[] = 'id_type must be NRIC or Passport';
        }

        return $problems;
    }

    /** The form's fields as printed: a blank date stays a gap to fill in by hand. */
    private static function values(array $fields): array
    {
        return [
            'company' => trim($fields['company']),
            'company_no' => trim($fields['company_no']),
            'name' => trim($fields['name']),
            'id_label' => $fields['id_type'] === 'Passport' ? 'Passport No.' : 'NRIC No.',
            'id_no' => trim($fields['id_no']),
            'date' => trim((string) ($fields['date'] ?? '')),
        ];
    }

    public static function docx(array $spec, string $path): void
    {
        Settings::setOutputEscapingEnabled(true); // the values are escaped for XML
        $template = new TemplateProcessor(resource_path('forms/'.self::FORMS[$spec['form']]['template']));
        foreach (self::values($spec['fields']) as $name => $value) {
            $template->setValue($name, $value);
        }
        $template->saveAs($path);
    }

    /** The form laid out for the PDF, like the Word file. */
    public static function html(array $spec): string
    {
        $v = array_map(fn ($s) => e($s), self::values($spec['fields']));
        $dots = str_repeat('…', 18);
        $date = $v['date'];

        return <<<HTML
<div class="form201">
<p class="label">Company No.</p>
<div class="no">{$v['company_no']}</div>
<p class="c b">COMPANIES ACT 2016</p>
<p class="c b">Section 201</p>
<p class="c b">DECLARATION BY A PERSON BEFORE APPOINTMENT AS DIRECTOR, OR BY A PROMOTER BEFORE INCORPORATION OF CORPORATION</p>
<p class="c b co">{$v['company']}</p>
<table class="box">
<tr><td colspan="2" class="c b">DECLARATION</td></tr>
<tr><td colspan="2">I solemnly and sincerely declare that:</td></tr>
<tr><td class="n">1.</td><td>I am not an undischarged bankrupt.</td></tr>
<tr><td class="n">2.</td><td>I have not been convicted whether within or outside Malaysia of any offence:<br>
(a) in connection with the promotion, formation or management of a corporation;<br>
(b) involving bribery, fraud or dishonesty; or<br>
(c) under section 213, 217, 218, 228 or 539, within a period of five years preceding the date of this declaration.</td></tr>
<tr><td class="n">3.</td><td class="j">I have not been imprisoned for any offence referred to in paragraph 2 within the period of five years immediately preceding the date of this declaration.</td></tr>
<tr><td class="n">4.</td><td class="j"><s>*I am an undischarged bankrupt but have been granted leave by the court under section 198(3)(b) to act as a director of {$dots}. (name of corporation)</s></td></tr>
<tr><td class="n">5.</td><td class="j"><s>*I have been granted leave by Court under section 198 to be a director of {$dots}. (name of corporation) or a promoter of a proposed corporation {$dots}. (name of proposed corporation) or both a director of {$dots}. (name of corporation) and a promoter of {$dots}. (name of proposed corporation). I attach herewith an office copy of the court order.</s><br><span class="small">*Strike out whichever is inapplicable</span></td></tr>
<tr><td class="n">6.</td><td class="j six">I hereby consent to act as Director of <b>{$v['company']}</b></td></tr>
<tr><td colspan="2" class="sign">I confirm that the facts and information stated in this document are true.<br>
Sign by Director / <s>Promoter</s> :
<div class="space"></div>
_________________________________<br>
Name : {$v['name']}<br>
{$v['id_label']} : {$v['id_no']}<br>
Date of Declaration : {$date}</td></tr>
</table>
<div class="foot">*Strike out whichever is inapplicable</div>
</div>
HTML;
    }

    /** Styles for html(), added to the PDF's stylesheet. */
    public const CSS = <<<'CSS'
.form201 { font-family: Helvetica, Arial, sans-serif; font-size: 10pt; line-height: 1.2; }
.form201 p { margin: 0 0 6pt; }
.form201 .c { text-align: center; }
.form201 .b { font-weight: bold; }
.form201 .label { font-weight: bold; margin-bottom: 2pt; }
.form201 .no { border: 0.6pt solid #000; width: 5.5cm; padding: 2pt 4pt; font-weight: bold; margin-bottom: 10pt; }
.form201 .co { margin: 10pt 0 12pt; }
.form201 table.box { border-collapse: collapse; width: 100%; }
.form201 table.box td { border: 0.6pt solid #000; padding: 3pt 4pt; vertical-align: top; }
.form201 table.box td.n { width: 0.6cm; text-align: center; }
.form201 .j { text-align: justify; }
.form201 .six { height: 0.8cm; }
.form201 .small { font-size: 8pt; }
.form201 .sign { line-height: 1.5; }
.form201 .space { height: 2.2cm; }
.form201 .foot { margin-top: 0.8cm; border-top: 0.6pt solid #000; font-size: 7pt; padding-top: 2pt; }
CSS;
}
