# Automatic compliance reminders: specification

Status: **agreed in discussion 2026-10-13, not yet built** (decision D-021). This file holds the rules and design; FIELD_MAP.md holds the ComSec controls. It contains no client data.

## 1. What it does

Every year, without anyone asking, the assistant emails each active client company three compliance reminders:

- **Financial Statement (FS)**
- **Annual Return (AR)**
- **Beneficial Ownership (BO)**

Each email is CC'd to the firm's secretary assigned to that company, as proof the reminder was sent. ComSec is only read: the assistant takes the company details from it and sends nothing from ComSec.

## 2. Data

| Source | What | When |
|---|---|---|
| ComSec **Master Listing** (Report → Master Listing, Company Status **Active**) | Ref No, Company Name, Register No, New Register No, Y/E, Date Incorporate, Email, Secretary Name, Registered Address | With each company scan at 9 am, 12 pm and 5 pm (D-022); also at startup if the last good read is over 24 h old |
| ComSec **directors** of one company (the lookup the chat uses) | Each current director's name and email | On the morning a company's AR/BO reminder is due (only those companies) |
| ComSec **member register** of one company | Each member's name, address and email | On the morning a company's AR/BO reminder is due (only those companies) |
| **Secretaries** table (ours) | Secretary name → email | Seeded once from ComSec's secretary details; staff can edit it |

Database tables (backend, SQLite):

- `companies`
  - **Columns:** the listing fields above, `active`, `last_seen_at`, `first_seen_at`.
  - **Key:** the new registration number, falling back to the old registration number.
  - **Leaving the list:** a company that drops out of the Active listing stops getting reminders. Its history is kept.
- `secretaries`: name, email, active.
- `reminders`: one row per company × type (FS, ARBO) × cycle year.
  - **Fields:** `due_date`, `status`, timestamps, `note`.
  - **Status values:** `scheduled`, `sending`, `sent`, `done`, `skipped`, `review`, `failed`.
- `reminder_messages`: one row per email sent for a reminder.
  - **Fields:** to, cc, subject, attachments, status (`pending`, `sending`, `sent`, `review`, `failed`), `sent_at`, provider message id, error.
- `sync_runs`: each Master Listing read, with start, end, rows read, result and error.

The status page shows each company's **FS reminder status** and **AR & BO reminder status**.

## 3. When reminders are due

| Type | Due date each year | Example |
|---|---|---|
| FS | 1st day of the month **3 months after the Y/E month**. Only the month of Y/E is used; the year in "Jun-2025" is ignored. | Y/E "Jun-2025" → 1 September every year |
| AR + BO | The incorporation day and month, **one month earlier**. Days past the month's end are clamped. | Incorporated 15/7/2010 → 15 June every year; 31/3 → 28/29 February |

- Weekends and public holidays: **sent anyway**.
- **One reminder per type per year, with no follow-up.**
- The database alone decides what has been sent. ComSec's "Last Submit" dates are ignored.
- Only **Active** companies get reminders.
- **Missing data (decided 2026-10-14):** these companies are left out for now and listed on the dashboard as "skipped: missing data", with no email to anyone.
  - No **Y/E** in ComSec: no FS reminder. AR and BO still go out, since Date Incorporate is always filled.
  - No **Secretary Name** in ComSec: no reminders at all, because there is nobody to CC.

## 4. Letters

*Built in step 2 (2026-10-14): `App\Reminders\ReminderLetters` and `LetterDates`, views `resources/views/letters/`, settings `config/reminders.php`, preview links on the dashboard's Companies page.*

The wording follows the office's three sample letters. The text is fixed, with the details filled in automatically and no AI writing. Each letter uses the sending firm's letterhead (Firm A or Firm B, by Ref No), also in test mode: logo, firm name and registration number at the top, and an address/phone/email footer (not on BO, whose page 2 is the RoBO form).

- **Date:** the date the letter is sent (dd/mm/yyyy).
- **Signatory:** the company's assigned secretary (Secretary Name), above "Computer generated document. Need not to bear any signature".
- **FS letter:**
  - Addressed to "Board of Director", the company (name, both registration numbers) and its registered address.
  - Covers "the financial statements ended **last day of the Y/E month, in the most recent year before the send date**" (e.g. sent 1/9/2026 → ended 30/06/2026).
  - Deadline "not later than **year end + 6 months**" (e.g. ended 31/01/2026 → 31/07/2026). The office chose 6 months; the sample's 30/08/2027 was a typo.
  - Followed by the s248(1), s258 and s259 paragraphs.
- **AR letter:**
  - Addressed like the FS letter.
  - "Annual Return for the year **anniversary year** … not later than **anniversary + 30 days**".
  - Followed by the s68 paragraphs.
- **BO letter, one per member:**
  - Addressed to the member by name with "Member of the company" and the member's address.
  - The s60C notice ("within 30 days from the date of this notice").
  - "For and on behalf of the company".
  - Page 2: the beneficial ownership information form.

## 5. Who receives what

Agreed 2026-10-14:

| Letter | Sent to | CC |
|---|---|---|
| FS | The **company** email | Assigned secretary |
| AR | The **company** email and **each director's** email | Assigned secretary |
| BO | **Each member** (shareholder) gets **their own** BO letter at their email. The company email also gets **every** member's BO letter with its AR (confirmed 2026-10-14). | Assigned secretary |

- **AR and BO** are due on the same day and go out together.
- **Combining emails:** each email address receives **one** email holding all the letters meant for it. A person who is both a director and a member gets the AR and their own BO letter in one email (confirmed 2026-10-14).
- **No company email in ComSec:** the secretary gets an email saying the company has no email, and which reminder could not be sent to it.
- **A director or member without an email:** skipped; the secretary is told the same way. Everyone else with an email still receives theirs.
- **Secretary without an email in our table:** the reminder is held (`review`) and shown on the status page.
- **Sender:** Ref No starting **K-, L- or W-** → Firm B; everything else (no prefix, PLT-, T-, …) → Firm A. PLT- companies get the same three reminders. Test emails also use the company's own firm (changed 2026-10-14 once Firm B's letterhead was in).

## 6. Test mode (until switched off)

- Every email is sent **from and to the test Gmail** (reminders-test@example.com). No client or secretary receives anything.
- The subject starts with "[TEST]". The body begins with the intended To and CC addresses, so each email can be checked.
- Sending uses Gmail SMTP with an **App Password**:
  - The office sets up 2-Step Verification and the App Password on the test account.
  - Someone types it into `backend\.env` on the AI PC (`MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`), like the Claude API key. Credential Manager is not readable from PHP.
  - It is never sent in chat or committed.
  - `php artisan reminders:test-email` checks the login.

## 7. Schedule and reliability (power failures, PC off)

- **Sending is by date, not clock time.** At 09:00, at every backend start, and every hour, the sender sends everything **due today or earlier** that is still `scheduled`. A PC that was off on the due date sends as soon as it is back. The letter is dated the actual send day.
- **Go-live:** the first time reminders are switched on, every reminder due earlier in the current year is marked **`done`** without sending. This happens only once; a later missed reminder is sent late.
- **Long outage:** a reminder more than **14 days** overdue is not sent automatically. It is set to `review` and listed on the status page for staff to send or mark done.
- **Never twice:**
  - A message is marked `sending` before the SMTP call and `sent` after.
  - After a crash or power cut, a message left in `sending` may or may not have gone out, so it is set to `review`, never resent automatically.
  - The other messages of the same reminder continue.
  - Database constraints make each (company, type, cycle year) reminder unique.
- **Missed scan:** runs at the next hourly check or start. Sending uses the latest company data.
- **Safety switches:** a global on/off switch, a daily email cap, and a preview of the next 7 days of reminders.
- **Machine setup** (RUNBOOK, to write):
  - BIOS "restore on AC power loss";
  - Windows automatic logon for the assistant's account, needed for the worker to use ComSec;
  - the backend, queue, scheduler and worker started automatically at logon;
  - clock synchronisation;
  - optionally a UPS.

## 7a. Dashboard and activity log (agreed 2026-10-14)

- **The dashboard** is server-rendered pages in the backend, like the test chat. It is **AI PC only** (local access, no logins) until other PCs need it.
  - **Its purpose:** staff can see **what the AI PC did and when**.
  - **Pages:**
    - **Home:** health of the backend, worker, ComSec and Claude, plus the last Master Listing read;
    - **Activity;**
    - **Reminders:** status per company, next 7 days, review queue, test-mode banner, on/off switch;
    - **Companies;**
    - **Secretaries:** editable;
    - **Chat.**
- **The activity log** is one table written by every part of the system.
  - **Each entry:** time, kind, company, summary and outcome.
  - **Kinds:**
    - reminder sent, skipped or held, with recipients, CC and letters;
    - Master Listing read, with counts and changes;
    - ComSec lookup;
    - document drafted;
    - ComSec started or logged in;
    - errors.
  - **Retention:** the Activity page shows it newest first, filterable by company, kind and date. It is kept for at least the life of the reminder cycle.
- **Questions in the chat (later WhatsApp):** Claude gets a **read-only** tool over the reminders and the activity log. It can answer questions such as "When did you send the reminder for ABC?", "What is due next week?" and "What did you do yesterday?". It cannot send, change or release anything through this tool.
- **Build order:**
  1. Dashboard shell, activity log, Companies and Secretaries, with the nightly Master Listing read filling them.
  2. Letters as PDFs, with a preview page.
  3. Sender, Reminders page and the chat tool. The member register is needed before step 3.

## 8. ComSec actions needed (to approve when built, D-017)

- **Master Listing, read by paging through its grid (from worker 0.7.0).** The CSV export described below could not be driven reliably, because Preview's export submenu opens only on a real hover; see FIELD_MAP.md. The approved actions now in use: Report → Master Listing, Search, the grid's Page Up/Down/Left/Right buttons, and Close.
- *The original export plan (kept for reference):*
  1. Report → Master Listing; leave Company Status at **Active**; press **Search**.
  2. Press **Preview**, then File → Export Document → **CSV File**.
  3. CSV Export Options: press **OK**.
  4. Save As: type the worker's own path, e.g. `…\OfficeAI\exports\master-listing-<timestamp>.csv`, and press **Save**.
  5. The "open this file?" prompt: press **No**.
  6. Close Preview; **Close** Master Listing.
  - **Afterwards:** the worker reads the file, checks the row count against "N record(s) found.", sends the rows to the backend, and **deletes the file** (it holds personal data).
  - **Fallback:** if the export fails, the worker pages through the grid instead (the scroll buttons; rows are numbered, so gaps can be detected).
- **Member register** of a company: to inspect first (Edit Company → Member tab, or the Member link).

## 9. Open items

1. Inspect the member register (where it is, fields, member emails), and possibly the Master Listing's Preview/export.
2. The test Gmail App Password (office). Both letterheads are done (2026-10-14).
3. Machine setup for unattended restarts (RUNBOOK).
4. WhatsApp delivery and the mock chat's "Client" tab: later, with the WhatsApp number. Real WhatsApp requires Meta-approved templates for business-started messages.

## 10. Built (step 3, 2026-10-14)

- **Tables:** `reminders` (company × type × due date, unique) and `reminder_messages` (one per email). `settings` holds the on/off switch and the go-live date.
- **`App\Reminders\ReminderRunner`** (`php artisan reminders:run`, scheduled every 15 minutes) does each run:
  1. recovers interrupted sends (set to review, not resent);
  2. plans reminders due within the last year or the next 7 days (those before go-live are done);
  3. holds reminders more than 14 days overdue;
  4. between 09:00 and 18:00 office time, sends what is due, up to the daily cap of 100. FS goes immediately. AR & BO first queues a ComSec lookup with `members: true` (worker 0.8.0), then sends when it returns. Without members, or if the lookup fails, the reminder is held.
- **`App\Reminders\Recipients`:**
  - FS goes to the company email.
  - AR & BO: the company email gets the AR and every member's BO letter; directors get the AR; members get their own BO letter; a director who is also a member gets both in one email.
  - Members are merged from the Member tab's share events by IC number, then passport, then name.
  - Anyone without an email → a notice to the secretary.
- **Test mode:** each email goes to the test address only, with the subject prefixed "[TEST]" and the intended To/CC at the top of the body. Letters use the company's own firm.
- **Dashboard → Reminders:**
  - an on/off switch (the first switch-on sets go-live);
  - mode, sent-today and cap, "Run now";
  - **Needs attention**, with **Send now** (sends even if overdue) and **Mark done**;
  - in progress, coming up (7 days), recently sent or done.
  - Companies shows each company's last FS and AR & BO status.
- **Send test now** (Companies page; added 2026-10-14). Each company has **FS** and **AR & BO** test buttons.
  - A test runs the real process today: it reads ComSec for AR & BO, makes the letters and works out the recipients.
  - Every email goes only to the test address, even once test mode is off. The intended To/CC are shown at the top of the body.
  - A test runs whether reminders are on or off, at any hour. It is stored as a test reminder (`is_test`), so it never counts as the company's real reminder.
  - Pressing a test again the same day replaces that day's earlier test. A test that is still running is not started twice.
  - When the worker returns a lookup that a reminder is waiting for, a reminders run starts at once (real reminders too), instead of waiting up to 15 minutes.
- **The assistant:** a read-only `office_records` tool over reminders, upcoming dates and the activity log.
- **Company details (D-022, 2026-10-14):** AR & BO use the company's stored ComSec record when it was read within 36 hours (the scans read every company several times a day). Only when it is older do they read ComSec first.
- **From ComSec's database (D-034, 2026-10-20):** AR & BO now take the directors in office and the current members (with their addresses and emails) from the copy of ComSec's database when it was copied within 36 hours (the scans copy it three times a day). The reminder goes out at once and ComSec is not opened. The stored record and the worker's lookup are only the fallback.
