# Worker Protocol — v1

This is how the Laravel backend (`backend/`) hands desktop operations to `comsec-worker` (`worker/`) and gets the results back. It refers to plan §4.9 and decisions D-005, D-010 and D-018.

## Principles

- **The backend is authoritative.** It owns tasks, permissions and job state. The worker keeps no task state of its own.
- **The worker pulls.** It makes outbound HTTP requests to the backend and never listens on a port. With D-018 the backend is on the same PC: `http://127.0.0.1:8000`.
- **One desktop, one operation at a time.** A worker that holds an unexpired lease is given no new job.
- **Leases, not locks.** A claimed job has a lease (900 s since 2026-10-13: starting and logging in to ComSec on the AI PC can take minutes). If the worker stops reporting, the lease expires and the job goes back to the queue, up to `max_attempts` (2). After that it fails with `lease_expired`. A late result for a job whose lease was lost is refused (409).
- **Retries are safe for reads only.** `comsec.lookup` only reads ComSec, so running it twice changes nothing. A future job type that writes must reconcile the actual ComSec state before any retry (plan §4.4). It must not rely on the lease alone.

## Authentication

- Each worker is registered on the backend with `php artisan worker:create <name>`, which prints a token once (`ow_…`). The backend stores only its SHA-256 hash and can disable a worker (`workers.enabled`).
- On the AI PC the token is stored in Windows Credential Manager under `OfficeAI/Backend` with `comsec-worker backend set-token` (hidden input). It is never written to a file or log.
- Every request carries `Authorization: Bearer <token>`, `Accept: application/json` and `X-Worker-Version: <worker version>`.
- A missing, unknown or disabled token gets `401 {"error":"unauthorized"}`.

## Endpoints

All are `POST`, under `/api/worker/v1/`, with JSON bodies.

| Endpoint | Body | Replies |
| --- | --- | --- |
| `heartbeat` | `{"status": {"comsec": <ComSec state>}}` | `200 {"protocol": 1, "server_time": "…"}`. The worker checks `protocol` |
| `claim` | `{"types": ["comsec.lookup"]}` | `200 {"job": {"id", "type", "payload", "attempt", "lease_expires_at"}}`, or `204` if none |
| `jobs/{id}/progress` | `{"step": "directors"}` | `200` and a new `lease_expires_at`; `409` if the lease is not held |
| `jobs/{id}/result` | `{"ok": true, "result": {…}}` or `{"ok": false, "error": {…}}` | `200 {"id", "status"}`; `409` if the lease is not held |

The worker sends a heartbeat at start and every 30 s, and polls `claim` every 5 s when idle.

`claim` hands out the oldest waiting job, except that **background** jobs come after all others (D-022). Background jobs are the company scan's full reads (`comsec.lookup` with `details` and `members`). The worker does not see the difference.

## Job type `comsec.lookup`

**Payload**

```json
{ "company": "123456-X", "details": true }
```

`company` is an old company number (`123456-X`), a 12-digit new registration number, or a name. `details: false` reads the director and secretary lists without opening each person's window. `members: true` (worker 0.8.0) also opens every row of the Member tab and returns `members` (one entry per share event, the same shape as `directors`). Reminders use it; chat lookups do not.

**Result (`ok: true`)** is the `lookup` JSON of `comsec-worker`:
- `company`: key facts under plain names (name, status, company_no, new_registration_no, former_name, reference_no, date_of_incorporation, email, tel, registered address, post code, town, state).
- `company_info` and `address`: every field by ComSec AutomationId (see FIELD_MAP.md), as `{"value": "…", "in_use": bool?}`.
- `directors` and `secretaries`: lists of `{"listed": {column: value}, "details": {AutomationId: field} | null, "error"?}`. Details are kept only when the opened window shows the same name as the grid row.
- `login`, `query`, `warnings` and `steps` (timings).

**Errors (`ok: false`)**: `error.kind` is one of the following.

| kind | Meaning | What the backend should do |
| --- | --- | --- |
| `ambiguous` | Several companies match; `candidates` lists each one (name, company no, new reg no, status, …) | Ask the requester which one in WhatsApp (plan §3.2.1), then queue a new lookup by the chosen registration number |
| `not_found` | No company found (ComSec's default filter shows Active companies only) | Ask for the registration number or exact name |
| `busy` | A ComSec lookup window is already open; a person may be using it | Retry later, or tell the operator |
| `blocked` | A step failed while ComSec shows a window the worker did not expect (`window` names it); it is left open for a person (worker 0.10.0) | Like `server_unreachable`: work that can wait goes back to the queue; Home asks a person to close the window |
| `server_unreachable` | ComSec cannot reach its database server: the ComSec server PC is off (worker 0.9.0 closes ComSec's "Fatal Error" message with OK) | Scan, listing, reminder and dashboard reads go back to the queue and wait 15 minutes (D-022); a chat lookup fails, and staff are told to switch the server PC on |
| `failed` | A step failed (`step`, `reason`); windows the worker opened were closed with Cancel unless an unexpected window was showing | Report; may need a person |
| `bad_request` / `unsupported` | Payload missing `company`, or unknown job type | Backend bug |
| `lease_expired` | Set by the backend after the worker stopped reporting twice | Report; check the AI PC |

## Job type `comsec.master_listing` (from comsec-worker 0.6.0)

**Payload:** `{}`. The worker reads ComSec's Master Listing (Company Status **Active**) by paging through its grid (from 0.7.0; 0.6.x tried the Preview's CSV export). Steps: FIELD_MAP.md; approval: D-017, 2026-10-14.

**Result (`ok: true`)**:
- `record_count`: Master Listing's "N record(s) found.", or null if unreadable. The worker fails the job if any row 0 … N-1 was not read.
- `status_filter` ("Active");
- `columns`: the 32 headers;
- `rows`: one object per company, keyed by column header ("Ref No", "Company Name", "New Register No", "Y/E", "Date Incorporate", "Email", "Secretary Name", "Registered Address", …), values trimmed, line breaks kept as `\n`;
- `login`, `warnings`, `steps`.

**After the import** (`App\Reminders\ListingImporter`), the backend replaces the stored result with a summary, because the rows hold every client's details.

**Errors (`ok: false`):**
- `busy`: a lookup or export window is already open.
- `server_unreachable`: ComSec cannot reach its database server (the job is put back to wait, D-022).
- `failed`: with `step` and `reason`. Master Listing is closed again; nothing is saved.

**Queued by:** each company scan (`php artisan comsec:scan`: 9 am, 12 pm and 5 pm office time, D-022), `php artisan comsec:sync-listing` (hourly with `--if-stale`), and the dashboard's "Read now".

## Job type `comsec.personal_listing` (worker 0.11.0)

**Payload:** `{}`.

**Result:**
- **Rows:** `rows` holds one map per row (column header → value): Person Name, ID Type, Identification Number, Nationality, Lodge By, Company Name, (C) Company No, (C) New Registration No, (C) Email, Director (H), Director, Alt Dir, Director Email, Member, Member Email, Secretary (H), Secretary, Secretary Email.
- **Check-box columns** read "Checked" or "Unchecked".
- **Other fields:** `report`, `record_count`, `columns`, `warnings`, `steps`.

**Errors:** as `comsec.master_listing`.

**Queued by:** each company scan (D-022), as a background job. The backend replaces `company_people` with the rows and keeps only a summary on the job.

## Versioning

- The protocol number is in the URL (`v1`) and in the heartbeat reply. A change that breaks compatibility gets `v2`, and the backend serves both until every worker is updated.
- Adding new optional fields to payloads or results does not need a new version.
- Each worker reports its version in `X-Worker-Version`, and the backend stores it on the `workers` row.

## Not in v1 yet

- **Job cancellation**, and **pausing** while a person uses the AI PC.
- **Progress reports** during a lookup. One lookup takes about 80 s. Starting and logging in to ComSec first can take several minutes on the AI PC, which still fits inside the 900 s lease.
- **TLS.** Not needed on `127.0.0.1`. If the backend moves to another machine (D-018 consequences), the worker needs `ureq`'s TLS feature and an `https://` backend URL.
