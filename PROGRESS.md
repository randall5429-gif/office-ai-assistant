# Build history

What was built, in what order, and what was checked on the AI PC. Start with [README.md](README.md); the reasons behind each design choice are in [DECISIONS.md](DECISIONS.md) (D-numbers below). The day-by-day log is in the Git history.

Never record passwords, tokens, full client records or IC numbers here.

**State:** development stopped in November 2026. 177 backend tests pass.

## Timeline

| Dates (2026) | Built | Decisions |
| --- | --- | --- |
| 12 Oct | Project plan, Git repository, `comsec-inspect` (a read-only inspector for ComSec's screens). Checked on the AI PC against a manual lookup, field by field. | D-011 to D-015 |
| 12–13 Oct | `comsec-worker`: starts ComSec, logs in with its own limited user, searches and reads a company. Only an approved list of actions is possible. | D-016, D-017 |
| 13 Oct | Laravel backend (SQLite, queues, scheduler, dashboard), the test chat, and the Claude tool loop. | D-018, D-019 |
| 13–16 Oct | Documents drafted by Claude and laid out as Word and PDF; photos and PDFs read; the precedent library; one PDF and one zip per request; final copies in three marked sets; Section 201 on the office's form; letterheads. | D-020, D-024 to D-029 |
| 14 Oct | AR, BO and FS reminder emails, in test mode. | D-021 |
| 14–15 Oct | Every company stored from the Master Listing and Personal Listing, three scans a day. | D-022 |
| 16 Oct | Word forms filled in place for one or many companies, in the background. | D-030 |
| 19–20 Oct | WhatsApp channel; read-only copy of ComSec's database, checked against the screens on every Master Listing column. Lookups, scans and forms now come from the copy, so ComSec need not be open. | D-031 to D-034 |
| 20 Oct | First real form run: PD 11 notice and cover letter for 47 companies. | |
| 28 Oct | Company folders in Google Drive; saved forms ("PD 11"); PDF forms rebuilt in Word. | D-035 to D-037 |
| 4–5 Nov | Mail merge (one document per row) with a check list that comes back filled; the office's check lists; vehicle purchase and hire purchase precedents. | D-038 |
| 10 Nov | WhatsApp connected and receiving; sending blocked by Meta (below). | |
| 11–12 Nov | Change of company secretary with its scenarios and the nine-document take-over set; memo output with every set; numbered menu and SOP; progress bar for form runs; letters sent log with daily reminders; chat logs; earlier test chats kept. | |
| 23 Nov | One project folder (`.env`, database and files inside it). | |

## Checked on the AI PC

- Worker reads of ComSec (company, directors, secretaries, listings).
- The database copy and the scans at 9 am, 12 pm and 5 pm.
- Drafting and final copies in the test chat.
- Form runs, including PD 11 for 155 companies, and the progress bar.
- WhatsApp messages arriving and the assistant replying (sending refused by Meta).
- Reminder emails in test mode.

## Built and tested here, not yet used on the AI PC

- The menu and SOP flow; the take-over-as-secretary set.
- The letters sent log and its reminders.
- Chat logs and reading earlier test chats.
- The vehicle check list round trip.

## Problems met and how they were solved

These are worth knowing before changing the code.

- **"Database is locked":** several processes write the one SQLite file. Fixed with a busy timeout, WAL and IMMEDIATE transactions (`config/database.php`).
- **HTTPS from PHP on Windows:** PHP has no trusted-certificate list there, so calls to Claude, Meta and Gmail failed (cURL error 60). Every HTTP call and the Gmail connection use the bundled CA list (`AppServiceProvider`).
- **"The compiled grammar is too large":** the Claude API refuses requests when too many tools are strict. The large tools (`fill_form`, `select_companies`, `sent_letters`) are not strict and check their own input; a test keeps the count of strict tools down.
- **An enum must match its type:** a tool enum with a null value under a string type was refused. A test checks every tool's schema.
- **Old database copy:** when the backend was off for a day the copy went stale, and a form run waited for the worker without saying so. A run now copies the database itself and tells staff if it has to wait.
- **Messages shown twice in the test chat:** two refreshes overlapped. Only one runs at a time.
- **Gap highlights in centred lines:** the PDF library drew them in the wrong place. Each gap is now its own box.

## Not finished

See README.md, "State of the project".
