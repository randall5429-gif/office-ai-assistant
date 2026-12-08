---
title: SSM PD 11 notice (shares and shareholders)
group: Accounts and yearly filings
aliases: PD 11, practice directive 11, notice to update shares and shareholders information, Table B, shareholders breakdown, serahsimpan dokumen, SSM cover letter
summary: Filling SSM's Practice Directive 11 notice (Section 2 capital table and Table B per shareholder) and the SSM cover letter, for many companies at once with fill_form. The office's rules from its review of the first runs.
---
## The set
Two Word files staff attach, filled in place for each company: SSM's notice ("Notice to update shares and shareholders information", with Annexure B "Table B (Local Company) - Shareholders Breakdown") and the SSM cover letter ("Serahsimpan Dokumen/Permohonan"). They are SSM's forms: fill them in place with `fill_form` (see "Filling in forms"), never redraft them.

## What you need
- The two Word files, attached by staff.
- The companies: as staff say, usually "Active Companies, Types of Shares: Ordinary, Details of Shares: Cash and otherwise": `select_companies` with Type Of Shares "Ordinary" and Details Of Shares "Cash/ Otherwise".

## Section 2 (capital)
- Fill only the rows of the company's share categories and kinds; a row with no shares stays empty (no 0 or 0.00).

## Table B, one per shareholder
- Each shareholder gets its own Sections 1, 2 and 3, in that order: repeat every section about one shareholder together (`repeat` for `members`).
- The Notes, the declaration and the signature come once, after the last shareholder's Section 3: they are not part of the repeated range.
- **Phone and email are compulsory** for every shareholder. Never write "-" for them: when the data has none, leave a gap (`gap:Phone`, `gap:Email`), so the company's forms come in the "needs details" set.
- **A company as shareholder** (`is_company`): Date of Birth, Race and Gender are "-"; Expired date is "-". Its corporate representative comes from the data (`represented_by`); a representative field the data does not have is a gap.
- **A person as shareholder:** the corporate representative fields are "-". Expired date is the passport expiry (`passport_expiry`), "-" when the ID is not a passport.

## Who signs
- **The "Signed:" blocks** (the declaration on the notice page and the one after the last shareholder) are signed by **a director, never the company secretary**:
  - "(*Secretary/Director)": strike out "Secretary" (edit with find "Secretary" and value "~~Secretary~~"), as the form's note "*strikethrough which are not applicable" asks;
  - Name: the first director in office (`{directors.0.name}`);
  - License No/ Membership No and SSM Practicing Certificate No: "-" (a director has none);
  - Date: today.
- **"LODGER INFORMATION (COMPANY SECRETARY ONLY)"** stays the company secretary, as its heading says: name, NRIC, address, phone and email from `secretary`.

## The cover letter
- The firm's block ("Diserahkan oleh") is the company's firm (`firm`): Firm A or Firm B, with that firm's email.
- Ruj. Kami stays blank, as in the office's form.
- Tarikh, Tarikh Dokumen and Event Date: today.
- Dokumen: "Notice to update shares and shareholders information".
