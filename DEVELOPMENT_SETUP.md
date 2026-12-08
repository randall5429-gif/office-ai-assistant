# Development Setup

These are the toolchain versions verified on the development PC. PHP and Composer are for the backend, Rust and the MSVC tools for the ComSec worker. Node is not used. Plan reference: §4.10.

## Development PC (verified 2026-10-12)

| Tool | Version | Notes |
| --- | --- | --- |
| Windows | 11 Home Single Language 25H2, build 26200, x64 | |
| Git | 2.56.0 | Default branch `master` |
| Rust (rustup) | rustup 1.29.1, rustc and cargo 1.99.0 | Default toolchain `stable-x86_64-pc-windows-msvc`, edition 2024 |
| MSVC build tools | Visual Studio Community 2026 (18.10, MSVC 14.51.36231) with "Desktop development with C++" | VS Community 2022 (MSVC 14.44.35207) is also present |
| Windows SDK | 10.0.26100 | x64, x86 and ARM64 desktop libraries |
| PHP | 8.5.1 (ZTS, x64) | For M3 |
| Composer | 2.10.3 | For M3 |
| Node.js | 24.18.0 | For the dashboard (later) |

## Rust worker

The worker lives in `worker/`. See [worker/README.md](worker/README.md) for usage.

```bash
cd worker
```

```bash
cargo test
```

```bash
cargo clippy --all-targets
```

```bash
cargo build --release
```

Notes:
- Dependencies are pinned in `worker/Cargo.lock`, which is committed. Main dependencies: `windows` 0.62.2, `serde` 1.0, `serde_json` 1.0.
- The release build links the C runtime statically (`worker/.cargo/config.toml`), so the output `.exe` depends only on system DLLs.
- Edition 2024 requires `unsafe extern "system"` for FFI blocks, and unsafe operations inside `unsafe fn` need their own `unsafe {}` block.
- `cargo test` includes `tests/read_only_guard.rs`, which fails if state-changing Windows/UIA calls appear in the inspection code.

## Backend (`backend/`, Laravel 13 + SQLite; D-018)

Created 2026-10-12 with `composer create-project laravel/laravel` (Laravel 13.35, PHP 8.5.1). The template's `CLAUDE.md`/`AGENTS.md` are kept as shipped; their suggestion to install Laravel Boost was not followed, and Boost is optional.

Setup on a fresh clone:

```bash
cd backend
```

```bash
composer install
```

```bash
copy .env.example .env
```

```bash
php artisan key:generate
```

```bash
php artisan migrate
```

Run the tests, which use an in-memory SQLite database:

```bash
php artisan test
```

Run locally:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Register a worker (the token is printed once):

```bash
php artisan worker:create ai-pc
```

If the worker logs "backend refused the worker token (401)", the database no longer has its token, for example after the database was copied or recreated. Issue a new one, then save it with comsec-worker menu option 7:

```bash
php artisan worker:create ai-pc --new-token
```

Queue a lookup by hand (until WhatsApp is connected) and wait up to 3 minutes:

```bash
php artisan comsec:lookup "123456-X" --wait=180
```

Mock WhatsApp (D-019). Set `ANTHROPIC_API_KEY` in `.env` first; it is never committed. Then:
- Start the queue worker, which answers chat messages:
  ```bash
  php artisan queue:work --timeout=1800 --tries=1
  ```
- Open `http://127.0.0.1:8000/chat`, or send a message from the command line (this runs the assistant in the same process, so no queue worker is needed):
  ```bash
  php artisan chat:send "Write a letter for Firm A"
  ```
- On the AI PC, `start-backend.cmd` starts both the server and the queue worker.
- Check the Claude API key, connection and worker:
  ```bash
  php artisan assistant:check
  ```
- `assistant:check` also checks the PHP extensions that documents and photos need (zip, xmlwriter, dom, mbstring, gd) and the upload size limits.
- Documents use PhpWord (Word files), Dompdf (PDFs) and FPDI with FPDF (joining a request's PDFs into one file, D-029); all are Composer packages in `vendor`, copied with the backend.
- Filling in forms (D-030) uses **Microsoft Word** on the AI PC (installed, user 2026-10-16) through `resources/scripts/word-convert.ps1`: .doc → .docx, and filled forms → PDF. `assistant:check` reports it. Form runs have their own queue worker (`queue:work --queue=forms`), opened by `start-backend.cmd`.
- `start-backend.cmd` runs `php artisan migrate --force` on every start, so database changes in a new version are applied automatically.
- PHP for Windows has no trusted-certificate list. The backend therefore verifies HTTPS against `composer/ca-bundle`'s Mozilla bundle; no `php.ini` change is needed.

Notes:
- `.env` (app key, Claude API key), `database/database.sqlite`, `vendor/` and logs are git-ignored.
- `.env` needs `DB_QUEUE_RETRY_AFTER=1900` (in `.env.example`), so a conversation that runs for minutes is not retried while still running.
- The API is under `/api/worker/v1/` (WORKER_PROTOCOL.md). There is no web UI yet.
- The default `users`, `cache` and `jobs` migrations are kept for the WhatsApp and Claude work.

## Installing on the AI PC

Since the handover (2026-11-23) the AI PC runs from one folder that holds the code, `.env`, the database and `storage`; there is no separate data folder and no Dropbox copy. See README.md, "Install it on the AI PC". To put a new version in place, stop the backend, replace the code but keep `.env`, `database\database.sqlite` and `storage\`, then start `start-backend.cmd` (it applies database updates).

## AI PC (observed by `comsec-inspect` on 2026-10-12)

| Item | Value |
| --- | --- |
| Computer name | AI-PC |
| Windows | 10 Home Single Language 22H2, build 19045, x64 (Intel) |
| Display | 1366x768, 1 monitor, 96 DPI (100% scaling) |
| Session | Console session 1. The tool and ComSec ran in the same session; the session was reached through AnyDesk |
| Remote access | AnyDesk |
| ComSec | 2026.19, process `Secretary.exe`, x64, .NET Windows Forms, not elevated; server `192.168.1.10` |

Still to decide: the release folder layout and rollback paths, which go in RUNBOOK.md.

The AI PC runs only the built `.exe`. It does not need Rust or Visual Studio.

## Reminder emails (Gmail, test account)

1. On the test Google account, turn on **2-Step Verification**, then create an **App Password** at myaccount.google.com/apppasswords.
2. On the AI PC, add these to `backend\.env`. Type them yourself, never send them in chat, and write the App Password without spaces:
   ```
   MAIL_USERNAME=reminders-test@example.com
   MAIL_PASSWORD=<the 16-letter App Password>
   MAIL_FROM_ADDRESS=reminders-test@example.com
   REMINDERS_TEST_MODE=true
   ```
3. Check it:
   ```bash
   php artisan reminders:test-email
   ```
4. Switch reminders on at Dashboard → Reminders. They run every 15 minutes through the scheduler window that `start-backend.cmd` opens.

## WhatsApp

The WhatsApp channel (D-031) needs, on the AI PC: ngrok in `C:
grok` with its authtoken, the Meta app and number, and five `WHATSAPP_*` lines in `.env`. All steps are in [WHATSAPP.md](WHATSAPP.md). In development, the tests fake the Cloud API (`tests/Feature/WhatsAppTest.php`).
