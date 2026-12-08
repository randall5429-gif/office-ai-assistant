# Office AI Assistant

An AI assistant for a company-secretarial office in Malaysia. It runs on one Windows PC in the office, reads the company records kept in **Superior ComSec** without ever changing them, sends the yearly compliance reminders by email, and drafts and fills documents when staff ask for them in a chat.

Built as a prototype in October and November 2026. Every company, person and firm in this repository, the screenshots included, is invented.

![The dashboard](docs/screenshots/dashboard.png)

## What it does

- **Reads ComSec, read only.** Three times a day it copies Superior ComSec's SQL Server database through a read-only login, plus the Master Listing. Every company, director, member, secretary and share movement is then available without opening ComSec. A Rust worker that reads ComSec's screens through UI Automation remains as a fallback.
- **Compliance reminders.** It plans the FS (financial statements) and AR & BO (annual return and beneficial ownership) reminders for every company from its year end and incorporation date, builds the letters on the right firm's letterhead, and emails them through Gmail. Reminders can be held, released and tested from the dashboard, and a test mode sends everything to one address.
- **Drafting in a chat.** Staff ask in their own words ("close the Public Bank account for Contoh Test") or send "menu" for a numbered list of 27 events. Claude looks the company up, asks for anything missing, and drafts the set from the office's precedents: resolutions, letters to banks, JPJ or SSM, extracts, check lists and a memo listing every document. Drafts are Word and PDF files marked DRAFT; final copies come in three marked sets and are filed in the company's Google Drive folder.
- **Form filling.** A Word form someone else made (for example SSM's PD 11 notice) is filled in place for one company or hundreds, keeping its layout, in the background with a progress bar. PDF forms are rebuilt in Word first. Forms used often are saved by name ("fill PD 11 for cash ordinary companies").
- **Mail merge.** One letter per row of a list, such as one resolution per vehicle, with a check list of what is missing that comes back filled in.
- **Letters sent.** Every set of final copies is logged with the company and date. The chat reminds staff once a day of what is not settled, and staff mark sets done in the chat ("#12 done") or on the dashboard.
- **WhatsApp.** Staff can use a WhatsApp number instead of the chat page (WhatsApp Cloud API, through an ngrok tunnel).

## Screenshots

**The chat:** a request, a question back, the drafted set, final copies, and a form run with its progress bar.

![The chat](docs/screenshots/chat.png)

**Compliance reminders:** held, in progress, coming up and sent.

![Reminders](docs/screenshots/reminders.png)

**A reminder letter** as generated, on the firm's letterhead.

![A reminder letter](docs/screenshots/reminder-letter.png)

**Letters sent** to clients and not yet settled.

![Letters sent](docs/screenshots/sent.png)

**The precedents** the assistant drafts from, with what it needs for each.

![Letters the assistant can draft](docs/screenshots/letters.png)

## How it fits together

```
 Staff ──► chat page or WhatsApp ──► Laravel backend ──► Claude (tool use)
                                          │
                                          ├── SQLite: companies, reminders, chats, documents
                                          ├── read-only copy of ComSec's SQL Server database
                                          ├── comsec-worker.exe (fallback: reads ComSec's screens)
                                          ├── Word on the PC: .doc to .docx, filled forms to PDF
                                          ├── Gmail: reminder emails
                                          └── Google Drive for desktop: company folders
```

- **`backend/`:** Laravel 13 on PHP 8.5, with SQLite, database queues and the scheduler. The assistant is a Claude tool loop (`app/Assistant/Assistant.php`) with tools to look up companies, draft documents, fill forms, run mail merges and read the office's records. Documents are written as a block structure and rendered to Word (PHPWord) and PDF (Dompdf).
- **`worker/`:** Rust, for Windows. `comsec-inspect` maps ComSec's screens without touching them; `comsec-worker` logs in, searches and reads a company. Only an approved list of actions is possible, and tests guard that it never saves or changes a record.
- **`backend/resources/precedents/`:** one Markdown file per matter, in plain text. This is where the office's wording lives, so most changes to what the assistant drafts need no code.

## Running it

Requirements: Windows, PHP 8.5, Microsoft Word for form filling and PDFs, and a Claude API key. The ComSec copy is read through PowerShell (.NET SqlClient). Composer is needed to install the PHP libraries, and Rust only to build the worker.

```bash
cd backend
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate
```

Try it with invented data, without ComSec:

```bash
php artisan db:seed --class=DemoSeeder
php artisan serve
```

Then open `http://127.0.0.1:8000/dashboard` and `http://127.0.0.1:8000/chat`. The dashboard and chat only answer requests from the PC itself.

On the office PC, `backend/setup-ai-pc.cmd` sets everything up once and `backend/start-backend.cmd` starts the web server, the scheduler, both queues and the WhatsApp tunnel. Every setting is described in `backend/.env.example`.

### Configuration

| Setting | For |
| --- | --- |
| `ANTHROPIC_API_KEY` | The assistant (Claude) |
| `COMSEC_DB_SERVER`, `COMSEC_DB_USERNAME`, `COMSEC_DB_PASSWORD` | The read-only copy of ComSec's database ([COMSEC_DATABASE.md](COMSEC_DATABASE.md)) |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `REMINDERS_TEST_MODE` | Reminder emails through Gmail ([REMINDERS.md](REMINDERS.md)) |
| `COMPANY_FOLDERS` | Filing final copies in Google Drive |
| `WHATSAPP_*` | WhatsApp ([WHATSAPP.md](WHATSAPP.md)) |

The firms' names, letterheads and the rule for which firm sends a company's reminders are in `backend/config/reminders.php`.

## Tests

```bash
cd backend
php artisan test
```

177 tests, all with invented data. The Claude API is replaced by a fake in tests, so they need no key.

## State of the project

A working prototype; development has stopped. Not finished:

- **WhatsApp sending** needs a verified Meta business account; the code works up to sending.
- **Some flows were built but not used in the office yet:** the menu, the letters sent log and the chat logs.
- **One PC, SQLite, no off-site backup.** Back up the `backend` folder: `.env`, `database/` and `storage/` hold everything apart from ComSec.

## Documents

| File | What it covers |
| --- | --- |
| [DECISIONS.md](DECISIONS.md) | Every design decision and why |
| [PROGRESS.md](PROGRESS.md) | What was built, in order, and the problems met |
| [REMINDERS.md](REMINDERS.md) | How the compliance reminders are planned and sent |
| [COMSEC_DATABASE.md](COMSEC_DATABASE.md) | The read-only copy of ComSec's database |
| [FIELD_MAP.md](FIELD_MAP.md) | ComSec's screens and fields, as the worker reads them |
| [WORKER_PROTOCOL.md](WORKER_PROTOCOL.md) | How the worker and the backend talk |
| [WHATSAPP.md](WHATSAPP.md) | WhatsApp setup, step by step |
| [WRITING_RULES.md](WRITING_RULES.md) | The house style for documents and messages |
| [DEVELOPMENT_SETUP.md](DEVELOPMENT_SETUP.md) | Tools needed to build and test it |
| [worker/README.md](worker/README.md) | The ComSec worker and inspection tool |
| [backend/README.md](backend/README.md) | The backend's layout |

Superior ComSec is a product of its own vendor; this project is not affiliated with it.
