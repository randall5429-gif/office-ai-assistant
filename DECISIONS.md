# Decisions — AI Office Assistant

This file records important architectural and process decisions: why each was made, what it rules out and what it depends on. "Plan §" references point to the original project plan, which is not published; progress is tracked in [PROGRESS.md](PROGRESS.md).

To change a decision, add a new entry that supersedes it. Mark the old entry **Superseded by D-xxx** instead of deleting it.

**Status values:** Accepted · Provisional (accepted, but must be confirmed by a test or an office answer) · Superseded

| ID | Decision | Status | Date |
| --- | --- | --- | --- |
| [D-001](#d-001--rust-for-the-windows-worker-from-the-first-milestone) | Rust for the Windows worker from the first milestone | Accepted | 2026-10-12 |
| [D-002](#d-002--laravel-backend-react-dashboard-one-repository) | Laravel backend, React dashboard, one repository | Accepted | 2026-10-12 |
| [D-003](#d-003--comsec-integration-method-order-no-direct-database-writes) | ComSec integration method order; no direct database writes | Accepted | 2026-10-12 |
| [D-004](#d-004--comsec-is-read-only-until-the-read-workflow-is-proven) | ComSec is read-only until the read workflow is proven | Accepted | 2026-10-12 |
| [D-005](#d-005--laravel-is-authoritative-the-worker-pulls-work-over-outbound-connections) | Laravel is authoritative; the worker pulls work over outbound connections | Accepted | 2026-10-12 |
| [D-006](#d-006--claude-sonnet-55-default-opus-55-for-escalation-via-the-cloud-api) | Claude Sonnet 5.5 default, Opus 5.5 for escalation, via the cloud API | Provisional | 2026-10-12 |
| [D-007](#d-007--official-whatsapp-business-platform) | Official WhatsApp Business Platform | Provisional | 2026-10-11 |
| [D-008](#d-008--documents-are-written-from-scratch-no-fixed-templates) | Documents are written from scratch, with no fixed templates | Accepted | 2026-10-12 |
| [D-009](#d-009--separate-development-pc-built-artifacts-deployed-remotely-to-the-ai-pc) | Separate development PC; built artifacts deployed remotely to the AI PC | Accepted | 2026-10-12 |
| [D-010](#d-010--permissions-enforced-in-application-code-one-desktop-owner) | Permissions enforced in application code; one desktop owner | Accepted | 2026-10-12 |
| [D-011](#d-011--first-work-sequence) | First-work sequence | Accepted | 2026-10-12 |
| [D-012](#d-012--stop-planning-test-comsec-compatibility-with-code) | Stop planning; test ComSec compatibility with code | Accepted | 2026-10-12 |
| [D-013](#d-013--worker-ships-as-a-single-statically-linked-exe) | Worker ships as a single statically linked .exe | Accepted | 2026-10-12 |
| [D-014](#d-014--inspection-reads-three-ways-reports-stay-on-the-ai-pc-unless-redacted) | Inspection reads three ways; reports stay on the AI PC unless redacted | Accepted | 2026-10-12 |
| [D-015](#d-015--read-comsec-through-ui-automation-plus-win32-no-screenshot-reader-for-now) | Read ComSec through UI Automation plus Win32; no screenshot reader for now | Accepted | 2026-10-12 |
| [D-016](#d-016--worker-starts-comsec-and-logs-in-with-its-own-account) | Worker starts ComSec and logs in with its own account | Accepted | 2026-10-12 |
| [D-017](#d-017--the-worker-may-log-in-search-switch-tabs-and-cancel-nothing-else) | The worker may log in, search, switch tabs and Cancel; nothing else | Accepted | 2026-10-12 |
| [D-018](#d-018--the-backend-runs-on-the-ai-pc-laravel--sqlite-behind-a-tunnel) | The backend runs on the AI PC (Laravel + SQLite, behind a tunnel) | Accepted | 2026-10-12 |
| [D-019](#d-019--mock-whatsapp-chat-until-the-whatsapp-number-is-ready-claude-tool-loop-design) | Mock WhatsApp chat until the WhatsApp number is ready; Claude tool-loop design | Accepted | 2026-10-13 |
| [D-020](#d-020--claude-writes-the-content-the-backend-lays-it-out-as-docx-and-pdf-attachments-go-to-claude) | Claude writes the content; the backend lays it out as DOCX and PDF; attachments go to Claude | Accepted | 2026-10-13 |
| [D-021](#d-021--automatic-compliance-reminders-by-email-from-comsec-data) | Automatic compliance reminders by email from ComSec data | Accepted (design; not built) | 2026-10-13 |

---

## D-001 — Rust for the Windows worker from the first milestone

- **Decision:** Build the desktop worker in Rust with Cargo, targeting Windows MSVC and using Microsoft's `windows` crate for UI Automation, input and screen capture. The first inspection utility is also written in Rust.
- **Why:** This lets the prototype grow into the finished worker instead of being rewritten. Rust produces a single native executable with no interpreter to install on the AI PC, and it has direct access to the Windows APIs that ComSec automation needs.
- **Alternatives rejected:**
  - A Python worker: allowed only for throwaway experiments or tooling, not as a production dependency.
  - C++ application code: the C++ Build Tools are only a linker/SDK dependency.
- **Depends on:** Rust (via rustup), the MSVC Build Tools and the Windows SDK on the build machine. The target architecture must match the AI PC (unconfirmed).
- **Ref:** Plan §4.8, §4.10, [S7], [S8].

## D-002 — Laravel backend, React dashboard, one repository

- **Decision:**
  - Laravel/PHP runs the backend: webhooks, tasks, permissions, model calls and document generation.
  - React/TypeScript runs the dashboard.
  - A database-backed Laravel queue is used for the prototype, with Redis as a later option.
  - The Laravel app, the React frontend and a separate Cargo project for the worker live in one repository, connected by a versioned JSON contract.
- **Why:** Each part uses a conventional, well-supported tool. One repository keeps the backend–worker contract and its version changes together while the project is small.
- **Not decided yet:** The database engine and the backend host (AI PC or a separate always-on server).
- **Ref:** Plan §4.8, [S6].

## D-003 — ComSec integration method order; no direct database writes

- **Decision:** Use the most reliable supported interface for each operation, in this order:
  1. Vendor API or export/import.
  2. Authorized read-only database access.
  3. Windows UI Automation (accessible controls).
  4. Screenshot interpretation with native input.

  Never write directly to the ComSec SQL Server database without a vendor-supported specification.
- **Why:** No public ComSec API is known. Superior documents SQL Server storage, but that does not grant permission to integrate with the database, and direct writes could corrupt records or bypass business rules. UI Automation is the most likely practical route, which is why M1 tests it first.
- **Ref:** Plan §4.2, [S1].

## D-004 — ComSec is read-only until the read workflow is proven

- **Decision:** All early ComSec work only reads. The inspection utility must not click, type or invoke control patterns that could edit or save records. Record writes are deferred to Phase 4, after the read workflow passes its acceptance checks and the office defines who may authorize each change.
- **Why:** The Company Info screen is titled **Edit Company**, so opening it puts a live record in an editable form. A read-only first stage removes the risk of corrupting real company data while the automation is still unproven.
- **Ref:** Plan §3.3, §4.11, §4.12, §5.

## D-005 — Laravel is authoritative; the worker pulls work over outbound connections

- **Decision:** Laravel owns task state, permissions and the Claude conversation. The Rust worker opens authenticated outbound connections to claim leased execution requests, runs one bounded action at a time and returns structured results plus a heartbeat. It holds no independent task state.
- **Why:**
  - The AI PC does not need an inbound desktop-control port.
  - Leases prevent the same action from being executed twice.
  - Keeping a single source of truth makes recovery and reconciliation after a crash possible.
- **Applies from:** M3. M1/M2 run the utility standalone.
- **Ref:** Plan §4.9.

## D-006 — Claude Sonnet 5.5 default, Opus 5.5 for escalation, via the cloud API

- **Decision:**
  - Sonnet 5.5 (`claude-sonnet-5-5`) handles routine interpretation, extraction, tool use and drafting.
  - Opus 5.5 (`claude-opus-5-5`) handles difficult steps, within bounded escalation rules.
  - Both are accessed through the Claude API with usage-based billing.
  - Model IDs are configurable, and no local model is hosted.
- **Why:** Sonnet balances capability against cost, and Opus is kept for the hard cases. Using existing models through the API avoids any need for training.
- **Provisional because:** Account access, spending limits and whether the office's record-handling policy permits a cloud API are still unconfirmed (plan §10 Q9).
- **Ref:** Plan §4.6, §4.7, [S3]–[S5].

## D-007 — Official WhatsApp Business Platform

- **Decision:** Receive instructions and send replies through the official WhatsApp Business Platform, using a dedicated business number and webhooks into Laravel.
- **Why:** This is the supported integration. Automating personal WhatsApp or arbitrary groups is unsupported and fragile.
- **Provisional because:** Number setup, onboarding, outbound-messaging rules and whether instructions arrive one-to-one or in groups are unconfirmed (plan §10 Q7).
- **Ref:** Plan §4.2, [S2].

## D-008 — Documents are written from scratch, with no fixed templates

- **Decision:** The assistant composes each letter, resolution, invoice or agreement from the WhatsApp instruction and verified facts. Supplied `.doc`/`.docx` files are reference evidence only, never stored document bodies or a red-text substitution workflow. General presentation rules (letterhead, fonts, signature spacing) are configured separately.
- **Why:** The office needs to handle varied and previously unseen document types. Templates would leak example values (amounts, dates, Clause 34, names) into new jobs.
- **Ref:** Plan §3.5.
- **Since (2026-10-15/16):** the office's precedents guide the wording but stay guides, adapted to the facts (D-024). The one exception to "no templates" is statutory forms with prescribed wording, filled in on the office's own forms (D-026). Presentation rules are in [WRITING_RULES.md](WRITING_RULES.md).

## D-009 — Separate development PC; built artifacts deployed remotely to the AI PC

- **Decision:**
  - Code is written and built on the development PC.
  - Versioned release builds are deployed remotely to the office AI PC, which runs only built artifacts plus declared runtime dependencies.
  - The previous release is kept for rollback.
  - The operational system must not depend on the development PC being online.
- **Why:** This was confirmed by the user on 2026-10-12. It keeps toolchains off the production desktop and makes releases reproducible and reversible.
- **Not decided yet:** The remote access/deployment tool, the release folder layout and how the desktop session behaves after remote disconnection (plan §10 Q13).
- **Ref:** Plan §4.10–4.12.

## D-010 — Permissions enforced in application code; one desktop owner

- **Decision:** Sender identity, company access, permitted actions and approvals are enforced by Laravel's policy layer, not by prompts or hidden UI. One worker owns the desktop at a time, processes one interacting task at a time and pauses for human takeover. A local stop control exists from the first prototype.
- **Why:** Model output and retrieved content (pages, attachments, records) are untrusted data. Two automation sources acting on one desktop would race each other and could produce duplicate or corrupted actions.
- **Ref:** Plan §4.1, §4.3, §4.9, §5.

## D-011 — First-work sequence

- **Decision:** Build in this order:
  1. Create the Git repository containing the project plan and progress log.
  2. Build a Rust ComSec inspection utility that identifies windows and readable controls without changing records.
  3. Deploy it remotely to the office AI PC and compare its output with a manual company lookup.
  4. Connect the proven worker to a minimal Laravel backend, then add WhatsApp and Claude.

  Government portals, the React dashboard and ComSec writes come after this path works.
- **Why:** Every later component depends on the worker reading ComSec reliably. Proving that first, on the real machine, avoids building a backend around an integration that might not work as assumed.
- **Ref:** Plan §7 "Recommended programming sequence". Tracked as M0–M3 in PROGRESS.md.

## D-012 — Stop planning; test ComSec compatibility with code

- **Decision:** No further planning documents are needed before writing the inspection utility. ComSec's automation compatibility is the main remaining unknown, and the utility is how it gets answered.
- **Why:** The screenshots show the lookup path and visible fields, but they cannot show whether ComSec's grids, tabs and text fields expose UI Automation controls. Only a run on the real AI PC can settle this. The M2 result decides between accessible-control extraction and a screenshot/native-input fallback for each part of the lookup.
- **Consequence:** Supporting files from plan §9 (FIELD_MAP, RUNBOOK, WORKER_PROTOCOL, etc.) are created only when the work that needs them starts.

## D-013 — Worker ships as a single statically linked .exe

- **Decision:**
  - Release builds link the MSVC C runtime statically (`+crt-static` in `worker/.cargo/config.toml`).
  - The deliverable is one `.exe` that depends only on Windows system DLLs.
  - The default target is x64; ARM64 is added only if the AI PC needs it.
- **Why:** Remote deployment becomes a copy into a versioned folder, with nothing to install on the AI PC and nothing extra to roll back. The plan requires installing dependencies to be verified rather than assumed (§4.10, §4.12). `comsec-inspect.exe` 0.1.0 is 583 KB, and its only imports are kernel32, user32, advapi32, ole32, oleaut32, ntdll and bcryptprimitives.
- **Alternatives rejected:** Dynamic CRT plus the VC++ Redistributable, which is one more install and version to track on the AI PC.
- **Ref:** Plan §4.10, §4.12; DEVELOPMENT_SETUP.md.

## D-014 — Inspection reads three ways; reports stay on the AI PC unless redacted

- **Decision:**
  - `comsec-inspect` reads every control three independent ways:
    - UI Automation, using the raw view and patterns.
    - MSAA, through LegacyIAccessible.
    - Win32 `WM_GETTEXT`.
  - It reports which methods returned a value for each field. It also flags large controls with no readable content as screenshot-fallback candidates.
  - Password fields are never read.
  - Unredacted reports contain real company data and stay on the AI PC. Only `--redact` reports are brought back for development. These mask values in a format-preserving way and mask digits in labels.
- **Why:**
  - ComSec's UI framework is unknown, and each framework exposes data differently. Delphi VCL grids and labels are often invisible to UIA but partly reachable through MSAA or Win32, while WinForms exposes most data through UIA. Comparing all three methods in one run tells M2 which reader the worker should use for each screen, instead of guessing.
  - A Windows Forms stand-in with fake data (2026-10-12) read all four text fields through all three methods, and read grid rows through the UIA tree.
  - Keeping customer data on the AI PC follows plan §4.12 and §6.
- **Consequence:** The real ComSec run (M2) decides between a structured reader and a screenshot/visual fallback for each screen; the screenshot code is written only if M2 shows it is needed.
- **Ref:** Plan §4.2, §4.11, §4.12, §6; worker/README.md.

## D-015 — Read ComSec through UI Automation plus Win32; no screenshot reader for now

- **Decision:**
  - The worker's ComSec reader uses UI Automation (Value pattern, and the tree for grids) as the primary method, with Win32 `WM_GETTEXT` for date fields and for tab pages that are not in front.
  - The screenshot/visual fallback (plan §4.2 method 4) is not built until a screen is found that these methods cannot read.
- **Why (evidence from the first AI PC runs, 2026-10-12):**
  - ComSec 2026.19 (`Secretary.exe`, x64, not elevated) is a .NET Windows Forms application. Every ComSec window inspected reported 0 UIA read errors, and none was flagged as opaque. The only flagged area was the main window's empty MDI background.
  - **Search Company:** the search fields can be read. The result grid exposes its column headers and complete rows as UIA tree cells. It does not support the Grid pattern; the tree walk covers that.
  - **Edit Company, Company Info tab:** all visible fields can be read through the UIA Value pattern, MSAA and Win32. This includes the registration identifiers, reference number, contact fields and the Member/Director/Election resolution wording.
  - **Dates:** the date fields are date pickers. UIA shows the picker as a pane named with the long date, and Win32 gives the short form, which uses **d/m/yyyy**.
  - **Director window:** name, IC parts, personal details, service/residential addresses, state and contact fields can be read. The appointment date can be read through Win32.
  - **Hidden tabs:** with another tab in front, the Company Info controls disappear from UIA but stay readable through Win32. Tabs never opened have no controls at all, because Windows Forms creates a tab page's controls lazily.
- **Consequences:**
  - The lookup flow needs tab navigation: at least selecting a tab, and opening search results and Company Info. Navigation does not save or change a record, but it is still input to ComSec, so it needs its own decision. The bounded set of permitted actions will be defined before any navigation code is written; saving stays prohibited (D-004).
  - Text boxes are wrapped: one on-screen field appears as an outer Edit plus inner Edits with the same value. The reader treats them as one field (handled in `comsec-inspect` 0.1.1).
- **Locate fields by AutomationId (2026-10-12):** ComSec's UIA AutomationIds are the WinForms control names (e.g. `txtEmail`, `dtDateOfBirth`), present on every input inspected. The worker finds fields by AutomationId. It uses neither screen position nor UIA names (one combo box's UIA name comes from the wrong label). Picker values with a tick box are used only when MSAA reports them checked. See FIELD_MAP.md.
- **Status update (2026-10-12, second AI PC runs with 0.1.1):** the Address tab (company address, postcode, town and state) and the Secretary tab and detail window can also be read, with 0 read errors. Accepted; the manual value comparison is tracked in PROGRESS.md.
- **Ref:** Plan §4.2, §4.11; PROGRESS.md 2026-10-12 M2 entry.

---

## Pending decisions

These must be resolved before the milestone shown. Full list: plan §10.

| Needed by | Question |
| --- | --- |
| ~~M1~~ | ~~Development PC toolchain, target architecture~~: resolved 2026-10-12 (x64; see DEVELOPMENT_SETUP.md) |
| M3 | Release/rollback folder layout on the AI PC and desktop behavior after AnyDesk disconnects (remote tool: AnyDesk) |
| ~~M2~~ | ~~ComSec account and connectivity; test company~~: resolved 2026-10-12 (assistant's ComSec user created; M2 done) |
| ~~M3~~ | ~~Database engine; backend host~~: resolved 2026-10-12 (D-018) |
| M3 (WhatsApp) | Domain name on Cloudflare for the tunnel; WhatsApp Business number and Meta app |
| M3 | WhatsApp number/onboarding (Claude API access and record-handling: approved 2026-10-13, see D-019) |
| Phase 2 | Letterhead and presentation rules (whose letterhead, fonts, signature spacing); when a draft may be issued without the DRAFT mark |
| Phase 3 | First government portal and its field checklist |
| Phase 4 | Which ComSec writes are routine, and who authorizes them |

## D-016 — Worker starts ComSec and logs in with its own account

- **Decision:**
  - When a WhatsApp task needs ComSec and the worker finds it closed, the worker starts `Secretary.exe`, logs in with a ComSec account created for the assistant, confirms the main window shows the expected user and server, and continues the task. No human step is needed in the routine case (plan §4.3.1).
  - The credentials are set by office staff and stored only on the AI PC, in an OS-protected store (Windows Credential Manager or DPAPI-encrypted configuration). Deterministic worker code types them into the login fields.
  - Claude never sees, requests or handles the password. Neither do WhatsApp, logs, screenshots or diagnostic reports.
  - Failed logins stop after a small bounded number of attempts, mark the task `blocked` and notify the requester. An unknown dialog stops the operation instead of being clicked through.
- **Why:**
  - **User requirement (2026-10-12):** the assistant must keep working when ComSec has been closed, for example after a restart.
  - **Credential handling:** keeping the password in OS-protected storage and outside the model follows plan §4.3 and §6, and means a prompt injection in a document or message cannot extract it.
  - **Dedicated account:** ComSec records "Create By/Change By", so the assistant's work is attributable and its access can be limited separately from staff accounts.
- **Alternatives rejected:**
  - Reusing a staff login (no attribution, and shares a person's access).
  - Storing the password in the worker's config file in plain text, or in the backend database.
  - Letting Claude type the password through computer use.
- **Depends on:** The office creates the ComSec user and decides its role. The login window still needs inspecting (controls, error messages, remember-me options); `comsec-inspect` never reads password fields. The worker must run in the logged-in Windows desktop session. Windows sign-in and worker auto-start after a reboot remain a separate RUNBOOK item.
- **Ref:** Plan §4.3.1, §6, §8; D-010.

## D-017 — The worker may log in, search, switch tabs and Cancel; nothing else

- **Decision (user, 2026-10-12):** the worker may perform exactly these four groups of input in ComSec:
  1. Start ComSec and log in.
  2. Search for a company and open it: type into the search boxes, press Search, select the result, press Select.
  3. Switch Edit Company tabs and open director or secretary detail windows.
  4. Close windows with Cancel.

  Save, Delete and every other button stay blocked. Record writes remain a separate later decision (plan Phase 4).
- **Addition (2026-10-14, worker 0.8.3):** within group 1 (start and log in), the worker may **restore a minimized** ComSec main or login window, as clicking it on the taskbar would (`RestoreWindow`, `ShowWindow(SW_RESTORE)`). A minimized ComSec shows nothing to read. It changes no data.
- **Addition (approved by the user 2026-10-15, worker 0.9.0):** within group 1, the worker may press **OK** on ComSec's "Fatal Error" message, only when its text is the database-connection error ("…establishing a connection to SQL Server…"). This message appears when the ComSec server PC is off, and OK only closes it. It is the only OK button the worker may press; `tests/action_policy.rs` checks this.
- **Addition (approved by the user 2026-10-15, worker 0.10.0):** within group 4 (close with Cancel), the worker may press **Cancel** on **"Allotment Info (for Company)"**. Member → View opens this window, instead of "Initial Member Info", for a member that is a company. The worker reads it like the other detail windows and closes it without saving.
- **Addition (approved by the user 2026-10-15, worker 0.11.0):** a new group, *read Personal Listing (Active)*.
  - **What the worker may do:** choose Report → Personal Listing (Active), and **untick Merge Row** (`chkMergeRow`; it is ticked by default), so each row is one person in one company.
  - **Same controls as Master Listing:** Search, Close and the grid's scroll buttons.
  - **The only check box** the worker may change is Merge Row, and only on that report; `tests/action_policy.rs` checks this.
- **Addition (approved by the user 2026-10-15, worker 0.12.0):** a new group, *export a report through its Preview*. The steps, for Personal Listing (Active):
  1. press **Preview**;
  2. in the Preview toolbar, choose **Export Document… → XLS File**: the item is pressed directly, with no hover;
  3. **OK** on "XLS Export Options";
  4. in Windows' **Save As**, type the file path and press **Save**;
  5. **No** to "Do you want to open this file?";
  6. close the Preview.
  - **Only the export file is saved,** in the worker's own folder outside Dropbox (`%LOCALAPPDATA%\OfficeAI\exports`). It is deleted as soon as it has been read; no ComSec record is saved or changed.
  - **Cancel buttons:** Cancel on the XLS options, Save As and PDF options (the PDF one only if opened by mistake) is permitted, to tidy up after a failure.
  - **Containment:** `tests/action_policy.rs` keeps these permits to those windows and the XLS item only.
- **Addition (user, 2026-10-13: "Search for non-active as well"):** within group 2, the worker may set Search Company's Company Status filter (`cbCompanyStatus`) to "-All-". The filter defaults to Active, which hides struck-off and dormant companies.
  - **How (from 0.5.1):** the box takes no typing; typing into it (0.5.0) only filtered its list and left the list open. The worker presses the box's own "Open" button, chooses "-All-" in the list and reads the filter back.
  - **From 0.5.4:** a left click posted to the "-All-" item in the list window; the pointer does not move. On the AI PC this worked every time, both with ComSec just started and already open (0.5.3). The fallback is to highlight the item and then invoke it; invoking alone keeps the previously highlighted row.
  - **If that fails:** it closes the list with the box's "Close" button, searches with the filter unchanged, and reports a warning with the UIA details of the box and the list.
  - **Limits:** these three list actions are permitted only on this box in Search Company (`tests/action_policy.rs`).
- **Addition (user, 2026-10-14, "Yes"): reading the Master Listing by CSV export** (approval group `ExportMasterListing`, comsec-worker 0.6.0). The permitted steps:
  1. Report → Master Listing (menu path);
  2. its Search, Preview and Close buttons;
  3. in Preview, File → Export Document… → CSV File, then the title-bar Close;
  4. CSV Export Options: OK (options unchanged) or Cancel;
  5. Save As: the file name box (`1001`), Save (`1`) and Cancel (`2`). It saves only the export file, in the worker's own folder, which is deleted after reading;
  6. the "open this file?" prompt: No.

  `tests/action_policy.rs` limits the menu commands to these two paths and allows "OK"/"Save" only in their own windows. Approved at the same time: the Member tab, View and Cancel on "Initial Member Info" (for BO letters). That part was **built in worker 0.8.0**: Edit Company's "Member" tab, focusing rows of `gridControlMember`, View, and "Cancel" in "Initial Member Info". It is used only when a lookup asks for `members: true`.
- **Change, comsec-worker 0.7.0 (2026-10-14): the export was dropped; the worker pages through the grid.** This uses the paging fallback the user approved with the export.
  - **Why:** Preview's export submenu opens only on a real mouse hover, so the worker could not choose "CSV File". Clicking "Export Document..." started a PDF export instead (0.6.3).
  - **Permits now** (approval group `ReadMasterListing`, all in the main window that hosts Master Listing): the menu command Report → Master Listing, `btnSearch`, `btnClose`, and the scroll buttons "Page Up/Down/Left/Right" of `gridControl1` only (`Act::ScrollGrid`).
  - **Removed:** every Preview, export-dialog and Save As permit, and the hover code.
- **How it is enforced:**
  - All input lives in `worker/src/actions.rs`. Its `PERMITS` list names each permitted (window title, AutomationId, action) and links it to one of the four approvals. `set_text` and `press` check the list before acting and refuse anything else.
  - `tests/read_only_guard.rs` fails if any other module contains input calls.
  - `tests/action_policy.rs` checks that the input calls exist only in `actions.rs` and are permit-checked, that permits stay in the approved windows, and that no permitted control is a save, delete, OK or similar.
  - Permits are added only as each step is built: login first, then search, tabs and Cancel with the lookup (both 2026-10-12, `comsec-worker` 0.3.0).
  - Toolbar buttons and tabs have no AutomationId, so permits can also name a control by its exact UIA name within one window.
  - **How a permitted press is made (from 0.3.7).** Each permit says whether its control is an ordinary button (`Press`) or opens a modal window (`Open`).
    - **Ordinary buttons** (Login, Search, Select, Cancel) are pressed with UI Automation Invoke.
    - **Openers** (the Search Company toolbar button, the Company Info side-panel link, View) are pressed through MSAA's default action (`accDoDefaultAction`), called on a background thread.
    - **Why openers need this:** ComSec opens its windows as modal dialogs. While ComSec is handling a UI Automation Invoke that opened one, it answers *no* UI Automation request from any process. MSAA delivers the same press as a plain COM call outside UI Automation, so the worker can keep reading and typing in the dialog.
    - **Rejected:**
      - UIA Invoke on another thread, with a short timeout, or from a separate helper process: all were still blocked.
      - Posted mouse clicks: unreliable, because WinForms controls ignore them when another window covers the point or mouse capture is refused.
  - The reviewed set of pressable controls is Login, Search Company, Search, Select, Company Info, View, btnCancel and Cancel. The policy test fails if any other control becomes pressable, or if typing is permitted outside the login and Search Company boxes.
- **Why:** these are the minimum inputs an unattended lookup needs (plan §3.2, §4.11). None of them changes a record. A code-level list cannot be bypassed by a model instruction or by text in a document (plan §4.1 and §5; D-010).
- **Ref:** D-004, D-010, D-016; FIELD_MAP.md (AutomationIds).

## D-018 — The backend runs on the AI PC (Laravel + SQLite, behind a tunnel)

- **Decision (user, 2026-10-12):**
  - For the prototype, the Laravel backend runs on the office AI PC next to ComSec and the worker. That covers the WhatsApp webhook, tasks, worker jobs and later the Claude calls.
  - It uses SQLite as its database (one file, no database server).
  - The worker reaches the backend at `http://127.0.0.1:<port>`, authenticated with a per-worker token, so nothing listens on the office network.
  - WhatsApp reaches the webhook through an outbound-only secure tunnel (Cloudflare Tunnel) to a fixed HTTPS hostname. No inbound router ports are opened.
- **Why (user's choice):**
  - no server cost;
  - office data stays on the office machine;
  - one machine to deploy and look after.
- **Consequences:**
  - Everything stops while the AI PC is off or restarting. Windows auto-start of the backend, queue worker, tunnel and worker is a RUNBOOK item.
  - The AI PC needs a PHP runtime and the Laravel app's `vendor/` folder. Composer and Node are only needed on the development PC; built assets are deployed.
  - SQLite allows one writer at a time. That is enough for one requester and one worker; revisit for more users.
  - The worker protocol (plan §4.9) still uses HTTP with tokens and leases, so the backend can later move to a separate server without changing the worker.
  - The tunnel needs a domain name on Cloudflare (pending), because a temporary tunnel URL changes on every restart and WhatsApp needs a fixed one.
- **Alternatives considered:** a small cloud server (public HTTPS without a tunnel, survives AI PC restarts, but costs money and data leaves the office); another always-on office server.
- **Ref:** Plan §4.9, §4.10, §4.11; D-005, D-009.
- **Update (2026-10-19):** the tunnel is ngrok's free static domain instead of Cloudflare, so no domain is needed (D-031).

## D-019 — Mock WhatsApp chat until the WhatsApp number is ready; Claude tool-loop design

- **Decision (user, 2026-10-13):**
  - Postpone the WhatsApp integration until the office has a new number for it.
  - Meanwhile, staff talk to the assistant through a **mock WhatsApp**: a local chat page at `http://127.0.0.1:8000/chat` (AI PC only), plus `php artisan chat:send "<message>"` for the command line.
  - Messages go through the same pipeline WhatsApp will use: incoming message → `ProcessConversation` queue job → assistant → outgoing messages. WhatsApp will become a second channel on the same `conversations` / `chat_messages` tables.
- **How Claude is called:**
  - **Client:** official Anthropic PHP SDK (`anthropic-ai/sdk` 0.57) on the beta Messages endpoint. Model `claude-sonnet-5-5` (D-006), adaptive thinking (the model default), effort `medium` (configurable).
  - **Refusal fallback:** **server-side refusal fallback on** (`fallbacks: "default"`, beta `server-side-fallback-2026-07-01`).
  - **Prompt:** the system prompt lives in `backend/resources/prompts/assistant.md`, cached (`cache_control: ephemeral`).
  - **Loop:** a manual tool loop (`app/Assistant/Assistant.php`), at most 8 Claude calls per incoming message. Text blocks are posted to the chat as they arrive, e.g. "Checking ComSec…" before a lookup.
  - **Transcript:** stored per conversation in API wire format, **append-only and replayed unchanged**, so thinking blocks stay valid. Verified against a fake API: the thinking signature and `tool_use_id` round-trip exactly.
  - **Tool:** one tool so far, `lookup_company` (strict schema), backed by `WorkerCompanyLookup`. It queues a `comsec.lookup` job, waits up to 300 s for the worker, and reports `worker_offline` immediately if no worker has sent a heartbeat in the last 90 s. `ambiguous` and `not_found` are returned as normal results (not errors) so Claude asks the "which company?" question (plan §3.2.1).
- **Why:**
  - The user wants to test the assistant end to end now, without waiting for WhatsApp onboarding.
  - Keeping the pipeline channel-neutral means nothing is thrown away when WhatsApp arrives.
  - The manual loop with a persisted transcript survives restarts and long waits, such as the minutes between a "which company?" question and the reply. That suits a chat better than an in-memory tool runner.
- **Preserved thinking (2026-10-13):** the transcript is append-only and replayed unchanged, except that its thinking blocks are removed once when the model, system prompt or tools change (`conversations.prompt_hash`). The API rejects thinking blocks made under a different prefix with a 400 on newer accounts. Removing them once at a version boundary costs little reasoning; it is the documented recovery.
- **Record handling (plan §10 Q9, D-006):** lookup results, photos and PDFs sent to the Claude API include company and director personal data (IC numbers, addresses, contacts, IC copies). **The office approved this (user, 2026-10-13: "Office is fine with it").**
- **Remaining safeguards to consider:** retention clean-up of local copies on the AI PC, an API spending limit, and protecting the AI PC itself (remote access, disk encryption). The local copies are the larger exposure.
- **Ref:** Plan §3.1, §3.2, §3.2.1, §4.6, §4.9; D-006, D-017, D-018; WORKER_PROTOCOL.md.

## D-020 — Claude writes the content; the backend lays it out as DOCX and PDF; attachments go to Claude

- **Decision (2026-10-13):** documents are written from scratch by Claude (plan §3.3). The tool `create_document` takes the content as a list of blocks:
  - text blocks: title, heading, paragraph, bullet, numbered;
  - row blocks: details, table, signatures;
  - layout blocks: rule, page_break.

  Text may use inline marks: `**bold**`, `__underline__`, and `[[gap]]` for missing information. The backend renders the same blocks twice:
  - an editable **DOCX** with PhpWord;
  - a **PDF** with Dompdf (pure PHP, so the AI PC needs no Word or LibreOffice).

  Both are A4, marked DRAFT and page-numbered. Gaps are highlighted and returned to Claude as `unresolved`. A revision is a new document.
- **Attachments:** photos and PDFs sent in the chat are stored as received and given to Claude as image/document blocks:
  - Photos are turned upright from their EXIF orientation and scaled to at most 1568 px. Claude reads them at about that size anyway.
  - PDFs are sent unchanged; Claude reads both text and scans.
- **Office practice in the prompt:** the staff member's example of a disposal-of-motor-vehicle resolution (2026-10-13) is described in the system prompt as the office's usual layout and wording. It is a guide, not a fixed form, and none of the example's record data is stored.
- **Why:** no fixed templates (plan §3.3), a reliable layout from simple structured content, and no extra software on the AI PC.
- **Record handling:** sending IC copies and registration cards to the Claude API was approved by the office on 2026-10-13 (D-019).
- **Open:** letterhead and presentation rules are not yet agreed.

## D-021 — Automatic compliance reminders by email from ComSec data

- **Decision (user, 2026-10-13):** every year the assistant sends the FS, AR and BO reminder letters to every **Active** client company by **email, automatically**, CC'd to the assigned secretary.
  - **Data:** taken from ComSec's Master Listing and each company's member register. ComSec only supplies data; it sends nothing.
  - **Full rules:** REMINDERS.md.
- **Why automatic:** reminders are routine and date-driven, and the office wants them sent without being asked.
- **Safeguards:**
  - test mode first: every email from and to the test Gmail;
  - fixed office wording, with no AI writing;
  - sending by date with catch-up after outages;
  - at-most-once sending: an interrupted send is held for review, not repeated;
  - a long-overdue reminder is held for review;
  - an on/off switch, a daily cap and a 7-day preview.
- **Go-live rule:** reminders already past at switch-on are marked done, not sent.
- **Mail credentials (2026-10-14):** the Gmail App Password goes in `backend\.env` (`MAIL_PASSWORD`), like the Claude API key, not in Windows Credential Manager. PHP cannot read Credential Manager. `.env` is never committed, and the office types the password in itself.
- **Email wording:** a short fixed text ("Dear Customer, please find attached our reminder letter(s) for …", signed by the secretary and the firm), with the letters as PDF attachments, and Reply-To set to the firm's email. Sent only between 09:00 and 18:00 office time, at most 100 a day.
- **Dashboard (user, 2026-10-14):**
  - **Access:** AI PC only, with no logins for now.
  - **Purpose:** staff see what the AI PC did and when.
  - **Technology:** server-rendered Laravel pages rather than React (a change to D-002 for now): one PC, nothing extra to install. React can come later if the dashboard grows.
  - **Activity log:** one log written by every part of the system.
  - **Chat:** the assistant answers staff questions such as "when did you send the reminder?" from the same data, through a read-only tool.
- **Still to approve when built:** the ComSec actions for the Master Listing and the member register (D-017), and switching test mode off.

## D-022 — A stored copy of every company's ComSec record, scanned three times a day

- **Decided (user, 2026-10-14):** keep a full copy of each Active company's ComSec record in the backend, so drafting and reminders do not wait for ComSec to be opened.
  - **Contents:** company info, address, directors, secretaries and members, with their details.
  - **Source of truth:** ComSec stays the source, and the copy is only ever read from ComSec.
- **Scans:** every day at **9 am, 12 pm and 5 pm** office time (user). Each scan:
  - reads the Master Listing;
  - then reads every listed company in full, oldest copy first.
  - This replaces the nightly 02:00 Master Listing read.
- **When a scan is skipped or missed:** a scan skips companies read in the last 4 hours. The AI PC stays on 24/7, and a scan missed during a power cut runs at the next hourly check.
- **Priority:** scan reads are *background* worker jobs, given out only when nothing else is waiting. A chat lookup or a reminder waits at most for the one scan read in progress.
- **Drafting uses the stored copy** (user). The assistant says when it was read, and reads ComSec again only when staff ask for fresh data or say the record changed. Companies not in the copy (e.g. not active) are read from ComSec as before.
- **Reminders:** AR & BO use the stored copy if it was read within 36 hours; otherwise they read ComSec first.
- **Personal data (user):** the office accepts keeping directors' and members' personal details (IC numbers, addresses, emails) on the AI PC.
  - **Where they are kept:** in the backend database, one record per company.
  - **What is not kept:** scan jobs keep only a summary, not the record.
  - **Other lookups:** chat and reminder lookup results on worker jobs are covered by the retention proposal.
- **Every full lookup refreshes the copy.** That includes chat lookups with details, which now also read the members. The read is stored only if ComSec returned the company that was asked for.
- **When the ComSec server PC is off (user, 2026-10-15: staff sometimes switch it off):**
  - **What ComSec shows:** a "Fatal Error" message that it cannot connect to SQL Server.
  - **Worker 0.9.0:** closes the message with OK and reports `server_unreachable`.
  - **Work that can wait goes back to the queue instead of failing:** scan reads, the Master Listing, reminder reads and dashboard reads. Nothing more is given out until a retry 15 minutes later, so a scan does not fail all its companies.
  - **Chat lookups:** they still run, and a chat refresh falls back to the stored copy.
  - **Reminders:** AR & BO waiting for a read use the stored copy, however old, with a note.
  - **Visibility:** the outage and the recovery are each logged once, and Home shows the outage.

## D-023 — Code travels through Dropbox; the AI PC's data stays in C:\OfficeAI\data

- **Replaced (user, 2026-11-23):** the Dropbox copy was removed and everything (`.env`, the database, `storage`) is in the project folder. The rest of this entry is history.

- **Decided (user, 2026-10-15):** new backend code reaches the AI PC through Dropbox (`Dropbox\backend`) instead of a zip copied by hand.
- **Never in Dropbox:**
  - `.env`, which holds the Claude API key and the Gmail App Password;
  - the SQLite database, which holds client data (including directors' and members' IC numbers, D-022) and which Dropbox can lock or copy mid-write;
  - `storage`: logs, uploaded photos and PDFs, and drafted documents.
- **The AI PC keeps them in `C:\OfficeAI\data`** (`.env`, `database.sqlite`, `storage\`). Another folder can be named with `OFFICEAI_DATA`.
  - `bootstrap/app.php` uses that folder whenever it exists, for every way of running the backend (start script, artisan commands, queue, scheduler).
  - The development PC has no such folder, so nothing changes there.
- **`setup-ai-pc.cmd`** creates the folder. Given the backend folder used before, it also brings over that folder's `.env`, database and files, never overwriting.
- **`start-backend.cmd`** refuses to start from a Dropbox path until the data folder is set up.
- **`publish-to-dropbox.cmd`** (development PC, repository root) mirrors only the code into Dropbox, together with the worker build in `Dropbox\worker\<version>\`.
  - It removes any `.env`, database or `storage` an earlier copy left there.
  - **Running from Dropbox (user, 2026-10-15):** the AI PC runs the backend from `Dropbox\backend` and the worker from `Dropbox\worker\<version>`. Each version has its own folder, so Dropbox never has to replace a running program. The worker writes no files. Its settings and secrets are in Credential Manager.
  - **Data folder:** the AI PC's data folder is `C:\OfficeAI\data` for now, set with `setx OFFICEAI_DATA`.
  - **`comsec-inspect`:** it writes reports with client data into the folder it is run from. When that is Dropbox, they are deleted after review, as before.
- **First copy (2026-10-15):** the first, manual copy had put the development PC's `.env`, database, uploads and logs into Dropbox. They were exact copies of the development PC's files and were removed from Dropbox. Dropbox keeps deleted files in its history for a while; they can be removed for good on dropbox.com (Deleted files).
- **ComSec unavailable for other reasons (2026-10-15):**
  - **What happened:** the first scan on the AI PC failed every company within a minute. Member → View for a corporate member opened "Allotment Info (for Company)", which worker 0.9.0 did not know, and the window stayed open.
  - **Worker 0.10.0:**
    - reads that window and closes it with Cancel;
    - reports any failure while ComSec shows a window it did not expect as `blocked`, naming the window.
  - **The backend now waits instead of failing for three kinds of error, `server_unreachable`, `blocked` and `busy`:** the outage handling above applies to all three.
    - **`busy`:** a person is using ComSec's search or company windows on the AI PC.
    - **Home** names the problem, e.g. 'ComSec on the AI PC is showing "…", which a person needs to close.'
- **Scans read listings only (user, 2026-10-15):** reading every company one by one made a scan take most of the day.
  - **The 9 am / 12 pm / 5 pm scans:** they read the **Master Listing** and **Personal Listing (Active)**, about 25 minutes. Personal Listing covers every current director, alternate director, member and secretary of every company, with ID numbers and the email for each role.
  - **A company's full record** (Company Info, people's addresses and details, shares) is read one company at a time only:
    - two days before its AR & BO reminder (the BO letters need members' addresses, which no listing has);
    - when staff ask for fresh details (`refresh`), or when drafting needs a field only the full record has;
    - with "Read now", or with "Read all companies" on the dashboard (hours; other work goes first).
  - **No night-time reads:** the ComSec server PC is switched off at about 8 pm (user).
  - **The assistant** gets, for any company, the Master Listing details and the people at once. It also gets the full record when one is stored, with when each part was read.
  - **Columns Selector:** Personal Listing's hidden columns are CustomID, CustomText, Director Fax / H/P / Tel No, ICNumber and PassportNo. There is no address, so the BO letters still need the full record.
- **Keep everything read (user, 2026-10-15):** every column and field read from ComSec is stored, also those not used yet.
  - **Master Listing:** each company keeps its whole row in `companies.listing_row`, beside the columns the reminders use.
  - **Personal Listing:** each row is stored whole in `company_people.row`.
  - **Full records:** stored whole in `companies.comsec_record`.
  - **The assistant** sees all of them.
- **No bulk full reads (user, 2026-10-15):** the listings give what the scans need, so 'Read all companies' was removed from the dashboard. Full records are still read one company at a time: before an AR & BO reminder (members' addresses), when drafting needs them (resolution clause, shares, addresses), or with 'Read now'.

## D-024 — The office's precedents for company documents

- **Decided (user, 2026-10-15):** the assistant drafts the office's company-secretarial documents from its own precedents.
  - **Source:** the user's sample folder (about 106 documents in 25 matters). The '(got support)' / '(partial)' tags were Superior ComSec's old letter module.
  - **Precedents:** `backend/resources/precedents`, one Markdown file per matter (26) plus `_common.md` (house style). Each lists the set of documents, what is needed, and the wording with placeholders.
  - **Anonymised:** the office's wording is kept; every client detail is replaced. A test checks for IC, MIA and registration numbers. The sample folder itself is git-ignored.
- **Flexibility (user):** precedents are guides, not fixed forms. The assistant keeps only what the facts support, combines matters, adds what the facts need in the same style, and follows the staff member's instructions over the precedent.
- **The tool:** `precedent`. With no name it lists the matters; with a name or the staff member's words it returns the precedent and the house style.
- **Secretaries page:** has the MIA and practising certificate numbers that documents show (database, not code).
- **Not yet:** the statutory forms (Section 201, 236(3), 105, 36, 360, 550, PD 22017, Notice of Interest, share certificates, PDS 6, dividend warrant, solvency statement), and the bank-specific board-resolution templates.
- **Letterhead (user, 2026-10-15):** every document drafted for a company carries the letterhead of the firm that handles it (Firm B for Ref No K-/L-/W-, otherwise Firm A), even where the office's examples had none.
  - It is left off only when staff say so, or for a personal letter.
  - `create_document` has a `letterhead` option. Both the PDF and the Word file show the logo, name, registration and address line.
- **General letters (user, 2026-10-15):** letters with no precedent (an invitation, a thank-you, a follow-up) are written as normal letters, without the company-resolution house style.
  - The assistant asks who the letter is from and, when no company is involved, which letterhead.
  - It never invents facts.
- **Letterhead, revised (user, 2026-10-16):** only the automatic AR, BO and FS reminder letters carry the firm's letterhead. This supersedes the 2026-10-15 rule above.
  - **Drafted documents** never carry it: company documents have the company's own header (name, "<new no.> (<old no.>)", "(Incorporated in Malaysia)"), as in the office's samples.
  - **The `create_document` tool** no longer offers a letterhead. The renderers keep the support for later.
  - **Exception (user, 2026-10-16):** a drafted document carries the Firm A or Firm B letterhead when the staff member explicitly asks for it. The tool's `letterhead` is "none" by default.
- **Notice of payment of directors' remuneration (user, 2026-10-16):** goes on the firm's letterhead (the company's firm), as in the office's original, without being asked. Each member gets one; each shows one schedule of all directors (Name | RM, one total per director, a Total row) so every member sees what every director is paid.
- **Remuneration and fee (user, 2026-10-16):** different payments. The documents say "remuneration", "fee" or "remuneration and fee", as the facts are.

## D-025 — One PDF and one zip per request

- **Decided (user, 2026-10-16, option 3):** when the assistant drafts several documents in one reply, the chat gets one message instead of one per document:
  - all the PDFs in one file, to check and print (each document starts on a new page and has its own "Page X of Y");
  - all the Word files in one zip, to edit;
  - each document listed below, with its own PDF and Word links.
- **Named** after the matter (`create_document`'s `set`, e.g. "Adoption of Accounts") and the company: "Adoption of Accounts - ABC SDN. BHD (all documents).pdf" and "… (Word files).zip".
- **Posted** when the reply ends, above the closing text. A document created again in the same reply under the same name replaces the earlier one. A single document is sent as before.
- **Stored** in `document_bundles`; `documents.bundle_id` and `chat_messages.bundle_id` link them.

## D-026 — Statutory forms are filled in on the office's own Word files

- **Decided (2026-10-16):** a statutory form keeps its exact wording and layout, so the assistant does not write it. A new tool `create_form` takes only the details, and the backend fills them into the office's own form.
  - **Word file:** a template in `backend/resources/forms`, made from the office's blank form (no client details), filled with PhpWord's TemplateProcessor.
  - **PDF:** the same form drawn in HTML. It goes into the request's combined PDF like any other document.
- **First form: Section 201** (declaration before appointment as director), from the office's blank form in the `section 201` folder (git-ignored; the filled copies there hold client details).
  - **Struck out:** paragraphs 4 and 5 (court leave) and "Promoter", as on the office's form for a new director.
  - **Details:** company, company no. "<new> (<old>)", name, NRIC or passport no., and the date if given.
  - **Wording:** paragraph 2(b) reads "involving bribery, fraud or dishonesty", as on the blank form. The office's filled copies use an older wording ("fraud or dishonesty punishable on conviction with imprisonment for three months or more").
- **Next:** the other forms (105, PD 22017, 236(3), share certificates …) the same way, once the office's copies are in.

## D-027 — Drafted documents follow the office's own layout

- **Decided (user, 2026-10-16):** generated letters match the office's old documents as closely as possible. Measured from the 106 samples in `Current Procedure` (git-ignored; layout only, no content kept):
  - **Text:** Arial 10 pt (most documents), single-spaced, a blank line between paragraphs, justified; margins 2.5 cm.
  - **Company header:** centred; the name bold and a size larger (12 pt); the registration number bold; "(Incorporated in Malaysia)" plain.
  - **Title:** bold, centred, body size. No rule under it (66 of 106 samples have none).
  - **Closing:** "CONFIRMED BY THE BOARD OF DIRECTORS" underlined, not bold.
  - **A person named on their own line** in a resolution ("[NAME] (NRIC No.: …)"): centred (new `centred` block).
  - **Schedules:** amounts and the "Total" label right-aligned.
  - **Adoption of accounts:** the directors' resolution's numbered headings bold, not underlined. The covering letter has the company's name, number and address top-left with a line below, and an underlined (not bold) subject.
- **Not changed:** the firms' letterheads. The office's notice of payment has the logo on the left and the address in the footer; ours (shared with the reminder letters) is centred.
- **Letterhead, matched (user, 2026-10-16):** drafted documents on the firm's letterhead now follow the office's own letters: the logo on the left, the firm's name (16 pt bold) and registration number beside it, centred; the address, then phone (left) and email (right), in the footer of every page. Firm B uses the same layout in its serif type. The AR/BO/FS reminder letters keep their own layout (`resources/views/letters`).
- **Checklist for new members (user, 2026-10-16):** the document checklist applies to every new director and every new member. It is in the house style (`_common.md`), and the appointment, transfer, allotment and first-board precedents point to it.
- **Spacing, from the second bundle (2026-10-16):** a heading's text follows straight on (no blank line), as in the office's resolutions. The line before a signing block ("CONFIRMED BY …", "I/We … acknowledge") stays on the same page as it. The signing space is about 2.5 cm from the text above to the line, as measured on the office's documents (2.4–2.7 cm). It was 3.4 cm once the paragraph gap was added, which pushed signatures onto a page of their own.

## D-028 — Final copies without the DRAFT mark

- **Decided (user, 2026-10-16):** staff can ask for documents "without the draft". The assistant's new tool `issue_final` re-renders the stored drafts (by id) without the DRAFT mark and sends them like new documents. Nothing is rewritten, and the drafts are kept.
- **Never with gaps:** a draft that still has a [[gap]] is refused. The assistant asks for the missing detail, recreates the document complete, then issues it.
- **Marked as final:** the chat says "final"; a bundle of final copies is named "(final, all documents).pdf" and "(final Word files).zip".
- **The DRAFT mark** is now drawn per document in the PDF (as the footers are), so a combined PDF can hold drafts and final copies. In Word it is a page header, not a watermark (the assistant had told staff to look under Design > Watermark).
- **Three copies (user, 2026-10-16):** a final copy is issued three times, marked "Secretary File", "Client's Copy" and "Minutes Copy" at the top right (where DRAFT was; DRAFT in red, the copies in blue), with the copy in the file name. The combined PDF holds the sets one after another so each prints in one go. Documents start as drafts; staff ask for "the final copy" once the content is agreed. The copies are listed in `config/documents.php` (`final_copies`).

## D-029 — Every page of a multi-page document is signed

- **Decided (user, 2026-10-16):** "if second page got signature, the first page also need signature". A document that runs over more than one page and has a signing block gets the same signatories' signing lines at the foot of every page before the last.
- **Word:** a borderless table in the footer; each text in it is wrapped in `{ IF { PAGE } < { NUMPAGES } "…" "" }`, so it shows only while more pages follow (checked in Word 16 on the dev PC: page 1 has the lines, the last page none). LibreOffice does not recalculate these fields per page and shows them on every page.
- **PDF:** the document is laid out again with 2.6 cm kept free at the foot of each page, and the lines are drawn on every page but the last.
- **Combined PDF:** now the documents' own PDFs joined with FPDI (setasign/fpdi and setasign/fpdf, MIT), instead of one combined Dompdf layout, so each document keeps its own margins, page numbers, marks and footers.

## D-030 — Filling in forms someone else made, for one or many companies

- **Decided (user, 2026-10-16):** staff send a Word form that a government body or a bank made (e.g. SSM's PD 11/2026 notice and its cover letter) and say what to fill and for which companies. The assistant fills it in; it does not rewrite it.
  - **Fill everything it has the data for** (user), not only the red marks: red fields, dotted lines, empty cells beside a label, "Date :".
  - **The format must not change** (user): the backend edits the form's own Word file in place (`App\Forms\WordForm`). Only the filled text changes, in **black** (user); a value nobody has is a highlighted gap.
  - **Companies:** criteria like "Active Companies, Types of Shares: Ordinary, Details of Shares: Cash and otherwise" are the Master Listing's filters (user's screenshot: 47 companies). The listing's "Type Of Shares" and "Details Of Shares" are now their own company columns (user; values such as "Ordinary", "Cash", "Cash/ Otherwise").
- **How:**
  - **Outline:** a Word attachment reaches Claude as an outline. Body blocks are B<n>, every paragraph P<n> (also in tables, headers and footers), red runs ⟦F<n>: example⟧, and empty cells ∅.
  - **Plan:** Claude writes one plan per form. `edits` set a red field, add text after a paragraph's text, or replace text. `repeat` copies a block range per member or director. `remove` drops blocks, such as the example's other copies. Values are templates over the company's data (`FormValue`: number, money, dates incl. Malay, default, gap).
  - **Check:** every red field outside removed blocks needs a value. They hold another company's example data.
  - **Data** (`FormData`): the listing row, the full ComSec record (members grouped by person with their shares split into cash and otherwise from the Member tab's Share(C)/Share(O)/Con Amt, directors, the secretary's NRIC/address/phone), the firm, and today.
  - **Tools:** `select_companies`, `form_data`, `fill_form`. `fill_form` and `select_companies` are not strict: strict, they made the API's compiled grammar too large (400 on every request, 2026-10-16).
  - **Run:** `fill_form` starts a background run (`form_runs`, job `ProcessFormRun` on its own `forms` queue). A company without a full record read in the last 7 days gets one queued; the run looks again every 10 minutes, for up to 2 days. Then Word makes the PDFs and the chat gets one message: all forms in one PDF and one zip, with the gaps and the companies not filled.
  - **Sample first:** for many companies the assistant fills one first for staff to check.
- **Word on the AI PC (user: installed):** opens .doc forms (saved as .docx) and makes the PDFs of filled forms, through `resources/scripts/word-convert.ps1` (one Word session per batch, macros disabled). `assistant:check` reports whether Word is there.
- **Passport expiry:** not in ComSec; left as a gap for passport holders (user).
- **After the first real run (user, 2026-10-20):**
  - a zero share figure is left empty;
  - a company shareholder's date of birth, race and gender are "-";
  - results come in two sets (complete; needing details), with a company's forms kept together.
- **Strikethrough (2026-10-28):** a value "~~text~~" is written struck through, for forms that say to strike out what does not apply (PD 11's "(*Secretary/Director)", signed by a director).

## D-031 — WhatsApp through the Cloud API and an ngrok tunnel

- **Decided (user, 2026-10-19):** the office has a SIM for the assistant (a test number; a bought number or another Meta account may follow). Setup steps are in [WHATSAPP.md](WHATSAPP.md).
- **Public address:** **ngrok's free static domain** (user's choice) instead of the Cloudflare Tunnel in D-018, so no domain is needed. `start-backend.cmd` opens the tunnel when `WHATSAPP_PUBLIC_URL` is set and `ngrok.exe` is in `C:\ngrok`.
- **Only the webhook is public:** ngrok delivers its traffic from 127.0.0.1, so the IP check alone would have opened the dashboard and test chat to the internet. `TunnelGate` (global) lets a request with forwarding headers, or the public host name, reach only `api/webhooks/whatsapp` and signed `files/…` links; `LocalOnly` now refuses tunnel traffic too.
- **Webhook:** Meta's signature (`X-Hub-Signature-256`, the App Secret) is checked on every call; the GET verification uses `WHATSAPP_VERIFY_TOKEN`. A message delivered twice is recorded once (`chat_messages.external_id`).
- **Senders:** only numbers on Dashboard → WhatsApp (`allowed_senders`, user's choice). Any other number is told once a day that it is not set up and is listed as refused.
- **Same pipeline as the test chat (D-019):** each staff number has its own `whatsapp` conversation. Photos, PDFs and Word files are downloaded as attachments, and the message is marked read with "typing…".
- **Replies:** sent as they are posted (`Conversation::say` → `WhatsAppSender`).
  - **Text:** split at 4,096 characters.
  - **A document:** its PDF (with the message as caption), then its Word file.
  - **A set:** the combined PDF and a signed 7-day link to the zip of Word files, since WhatsApp does not carry zip files.
  - **Failures:** recorded on the message and shown on the dashboard, together with Meta's delivery reports.
- **All settings in `.env`:** number ID, permanent system-user token, App Secret, verify token and public address. A new number or account needs no code change.

## D-032 — Read ComSec's database directly, read-only (route A)

- **Decided (user, 2026-10-20):** copy ComSec's data into the internal database by reading its SQL Server database (instance `SPC` on the ComSec server PC, files `Secretary_data_000.mdf`/`.ldf` under `\COMSEC-SERVER\spc\ComSec Server\Database`), not through the screens alone.
- **How:** a dedicated SQL login, `officeai_reader`, that can only read (`db_datareader`, with INSERT/UPDATE/DELETE/EXECUTE/ALTER denied), created on the server by its administrator. The AI PC reads with Windows' built-in .NET SQL client (no new software). The password is kept in `.env`, like the mail password. Steps: [COMSEC_DATABASE.md](COMSEC_DATABASE.md).
- **Not chosen:** copying the `.mdf` files. They are live and locked; a copy is inconsistent; only SQL Server can read them.
- **Not chosen:** restoring backups (route B), which is less fresh and needs SQL Server Express on the AI PC.
- **Unchanged:** never writing to ComSec's database (D-003). The screen-reading worker stays as the fallback.
- **This changes D-003/D-004 for reads:** reading through the database is now allowed, read-only.
- **Open:** the login is created (by an administrator of the SQL Server; the assistant never reads with an administrator account); the vendor terms with Superior allow direct reads (office to check); the table layout is mapped once.
- **Noted:** the `spc` share exposes the live database files to the office network; consider sharing only the program folders.
- **Goal (user, 2026-10-20):** with the database, ComSec need not be opened at all. The assistant, reminders, forms and listings move to the copy of the database; the screen-reading worker becomes a backup, then is retired. Changing ComSec data stays with staff in ComSec.
- **The copy (built 2026-10-20):** every table and column as ComSec has it (minus passwords and stored files), in a SQLite file in the data folder, rebuilt whole at each refresh (scans, start-up, "Copy now"). Each refresh is a new file switched to when complete, because Windows cannot replace a database another process has open.
- **Passwords:** the read-only login is denied the six columns where ComSec keeps passwords (`protect-comsec-secrets.ps1`).

## D-033 — The assistant looks companies up in the database copy

- **Decided (2026-10-20), after the comparison:** every company, Master Listing column, director and member agrees between the copy and the screens, except one passport typo inside ComSec and one Y/E changed since the listing was read. So `lookup_company` answers from the copy first.
- **What it gives:** every company of every status, with the whole record at once: company info, addresses, tax file no., the resolution basis (`resolution_basis_director` / `_member` / `_election`), current and former directors and secretaries with full personal details, members with their current shares by category (cash, otherwise), auditors, tax agents, the firm and the secretary's numbers.
- **Refresh:** `refresh` makes a new copy first (about a minute) instead of reading the screens. A company not found in a copy older than 5 minutes triggers one new copy. Only one copy is made at a time; a lookup that finds one running waits for it. If ComSec's database cannot be read, the last copy is used and the result says so.
- **Fallback:** without a copy, the stored screen reads and the worker answer as before (D-022).
- **Next:** the reminders, then the Master and Personal Listings, read from the copy; then the worker is retired.

## D-034 — Scans build the listings from the database, without opening ComSec

- **Decided (2026-10-20), after the comparisons:** with the database copy set up, a scan (9 am, 12 pm, 5 pm, the hourly catch-up, "Scan now" and the dashboard's "Read" buttons) copies ComSec's database and builds the Master Listing and Personal Listing (Active) from the copy, every column as ComSec's reports show them. They are imported exactly as the worker's exports were (`ListingImporter`, `PersonalListingImporter`), so the reminders, forms and assistant see the same data. ComSec is not opened. It takes about 2 minutes instead of about 25.
- **How well it matches** (comsec:compare against the last screen reads, 2026-10-20):
  - Master Listing: all 32 columns agree for all 215 active companies. ComSec lists MSIC codes in no fixed order, so they are compared as a set.
  - Personal Listing: 800 of 801 people found, and every column agrees except Lodge By for 58 people. The listing shows a former secretary there, or one of another company, probably the secretary who lodged a past filing; the database gives the company's lodging secretary, or else its first secretary in office. Lodge By is not used.
  - Three cases inside ComSec's own data: a passport typo (CompId 313), two records of one person (CompId 21), and two people with different nationalities between their records (CompId 395).
- **Formats found:**
  - DI(M) is shown as the 1st of the incorporation month in 2011.
  - Employer's No has an E in front.
  - The records-kept addresses follow `BookKeptAddressUse` / `FinancialKeptAddressUse` (0 own, 1 registered, 2 business).
  - ID type "NRIC No" for MyKad; nationality as the country name; MSIC codes one per line.
- **Fallback:** if the database cannot be read, the scan queues the worker's screen reads as before.
- **Retries (2026-10-28):** a copy failed once on a dropped connection ("transport-level error … semaphore timeout").
  - The export now reads a table again on a fresh connection, up to four times.
  - A failed scan tries the database again in 10 minutes, three times in all.
  - Only then are ComSec's screens read, and only if the worker is running. Otherwise the next scan tries again.
  - Screen reads still waiting are cancelled once a copy succeeds.
  - With this, the worker is optional: the dashboard shows it as "Off, not needed" when the database copy is in use.
- **Form runs (D-030) too:** each company's data comes from the copy when it is under 36 hours old; ComSec is read first only when there is no recent copy.
- **Note:** after the switch, `comsec:compare` compares the copy with listings built from it, so it no longer checks against the screens.
- **AR/BO reminders (same day):** they take the directors in office and the current members, with their addresses and emails, from the copy when it is less than 36 hours old. They are sent at once without reading ComSec; the stored full record and the worker's lookup are the fallback. With this, nothing routine opens ComSec. The worker remains for the fallbacks and the assistant's lookups when there is no copy.

## D-035 — A folder per company: Drafted, Signed, Final

- **Decided (user, 2026-10-28):** every company has its own folder, kept in the office's **Google Drive** (synced on the AI PC with Google Drive for desktop).
  - **Folder name:** Ref No, company name and the 12-digit registration number. The number keeps the folder the same company's when its name changes.
- **Inside each company folder:**
  - **1 Drafted:** the three final copies (Secretary File, Client's Copy, Minutes Copy), in a folder per matter ("2026-10-28 Transfer of shares"). Saved automatically when staff ask for the final copy; bulk forms (e.g. PD 11) go to each company's own folder. The red DRAFT versions are not saved.
  - **2 Signed:** scans of the documents the client signed, per matter. Staff send them by WhatsApp or the chat, and the assistant files them with their matter.
  - **3 Final:** documents with the client's signature, submitted to SSM and approved. They are filed by the Secretary File's tabs, as on paper and in Google Drive:
    - A1 Acknowledgement, Memo in and out; A2 Correspondence & Letters; A3 Estimate, Invoice, Receipt & Unpaid Bills;
    - B SSM Correspondence; C Director resolution; D Member resolution;
    - E Form or section for DR, CO, CS (s201, 58, 236, 14, 46(3)); F Form or section for MR (s78, 84, 105, 51);
    - G AR and FS (s259(2), 68, MA); H Section 32 and constitution (s15, 17); I Cert, IC, TL etc.
- **A new Google Drive (user, 2026-10-28):** the structure starts fresh in a new Google Drive. Nothing is moved from the office's current Drive.
  - **The account:** a new Gmail account (free, 15 GB). Its password is kept with the office's.
  - **On the AI PC:** Google Drive for desktop, signed in to that account and set to mirror files, so the backend writes to an ordinary folder that Google syncs.
  - **Staff:** the Companies folder is shared with their Google accounts.
  - **Folders made all at once:** every active company's folder, with 1 Drafted, 2 Signed and 3 Final with its tabs, is made at the start. New companies get theirs when a scan finds them.
  - **A1–A3:** one folder each for what the paper index and the old Drive split differently: "A1 - Acknowledgement, Memo in and out", "A2 - Correspondence & Letters", "A3 - Estimate, Invoice, Receipt & Unpaid Bills".
- **Signed to Final:** when SSM approves (staff send the acknowledgement, filed in B), the signed documents **move** from 2 Signed into their tabs, so 2 Signed shows what is still waiting. Only the **Secretary File** copy is filed in Final.
- **Possible extra:** a "matters in progress" page on the dashboard, with each matter's stage and a warning when one is late (e.g. a director change signed but not lodged within SSM's 14 days).
- **Built (2026-10-28): the folders and 1 Drafted.**
  - `COMPANY_FOLDERS` in `.env` names the root, in single quotes: `COMPANY_FOLDERS='G:\My Drive\Companies'`. In double quotes the backslashes are read as escapes and the whole `.env` fails to load.
  - `artisan folders:make` makes every listed company's folder; each Master Listing import makes new companies' folders.
  - A folder is found again by the registration number at the end of its name, and renamed when the company's name or Ref No changes.
  - "Give me the final copy" saves the three copies (PDF and Word) into `1 Drafted\<date> <matter>\<copy>`. The same matter again on the same day replaces its files.
  - A form run saves each company's filled forms into `1 Drafted\<date> <run title>`.
- **Not built yet:** 2 Signed (filing staff's scans), 3 Final (moving on SSM's approval), the matters page.

## D-036 — Saved forms: a form and its approved plan, filled again by name

- **Decided (user, 2026-10-28):** forms the office fills again and again (PD 11 first) are kept, so staff need not send them each time.
- **What is saved:** the Word files of a form run staff approved, with its fill plan, under the name staff use ("PD 11"; a set such as PD 11's notice and cover letter is one saved form).
- **Saving:** staff say "save this as PD 11" after a run, and the assistant offers to after an approved result. Saving a name again replaces it, e.g. when SSM changes the form; the old version's files stay beside it.
- **Using:** "fill PD 11 for Active Companies, Ordinary, Cash" with nothing sent. The same plan is used, so it comes out as approved. No new plan and no sample are needed.
- **Where:**
  - in the backend (`form_templates` table, files under `storage/app/form-templates`);
  - a copy of each Word file in Google Drive's `Templates\<name>`, beside `Companies`, for staff to see;
  - listed on the dashboard's home page with when each was saved and how often used.
- **Tools:** `form_templates` (list, save) and `fill_form` with `template`. Both are non-strict (see D-030), so the number of strict tools does not grow.

## D-037 — PDF forms rebuilt in Word, looking the same

- **Decided (user, 2026-10-28):** a form that comes only as a PDF (e.g. straight from SSM) is rebuilt as a Word document that looks the same, then filled and saved like any Word form. It must work for any PDF.
- **Not chosen:**
  - **Word's own PDF conversion:** it stops on prompts (it hung unattended), and changes the layout (PD 11: 9 pages instead of 7, the blue box stretched, tables shifted).
  - **Filling the PDF itself:** that gives no Word file.
- **How (`resources/scripts/pdf-to-word.py`, Python with PyMuPDF):** every page becomes its own Word section with the page's size.
  - **Tables** are found from their ruling lines and become real Word tables, floating at their exact place: exact column widths and row heights, merged cells, borders and shading. Shaded strips are not taken as lines; a frame around the whole page or around other tables is not a table.
  - **Outlined boxes** (a place to write) become table cells too, split by the lines inside them.
  - **Other text** becomes paragraphs in frames at their exact place, with font, size, bold, italic and colour.
  - **Boxes and lines** become Word shapes; pictures, curves and anything else become pictures cut from the page with its text removed.
  - **Leaving things out:** boxes and pictures are listed as elements, grouped across pages (PD 11's blue box is one element on all 7 pages), and any of them can be left out.
- **The check:** Word renders the rebuilt form and each page is compared with the PDF.
  - The comparison gives a similarity score, with left-out elements not counted, and how far text landed by font size.
  - Text off by more than half a point is moved and the form rebuilt once.
  - Staff get the Word file with a PDF of each original page beside its rebuilt page.
- **Results (2026-10-28):**
  - SSM's PD 11: 7 pages to 7 pages, 0.92–0.99 per page, in 7 seconds, blue box left out.
  - SSM's annual return: 13 to 13.
  - ComSec's reminder letters and listings: 0.89–0.98.
  - Scanned PDFs are reported as scans: they come out as pictures, not as an editable form.
- **The assistant:** `recreate_in_word` (elements, build) returns the Word copy as an attachment of the same message, with its outline, so `fill_form` and `form_templates` take it like a Word form sent in the chat.
- **On the AI PC:** Python and PyMuPDF (`resources\scripts\install-pdf-tools.cmd`); `PDF_PYTHON` in `.env` if not `py -3`.
  - PyMuPDF is AGPL. That is fine for the office's own use on its PC, where it is not distributed.

## D-038 — Mail merge: one document for every row of a list

- **Decided (user, 2026-11-04):** a client's list can need far more letters than the assistant can write in one request (one list: 96 purchase resolutions and 91 letters of sale). So the assistant writes each letter once with blanks and gives the rows; the backend fills them in.
- **Why:**
  - One request has a limit of about 20 written documents, so a long list took many rounds of "continue" (estimated 30–45 minutes attended, $3–6).
  - A merge costs one letter's writing (estimated under 10 minutes, $0.50–1), and every letter has the same wording.
- **Flow (`mail_merge` tool, `App\Documents\MailMerge`, `ProcessMergeRun` on the forms queue):**
  - `prepare` stores the templates and rows, and posts a sample of each template with a table of all rows, for staff to check.
  - `update` changes only the fields that changed, by ref, e.g. when the client's details come back.
  - `run` makes everything in the background and posts two sets, complete and needs details, with a row's documents kept together.
  - `final` issues the office's three copies of the rows with nothing missing, and files them in the company's Google Drive folder (D-035).
- **Blanks:** `{field}`, with the same filters as forms (`{price|money}`, `{x|gap:Label}`). A blank with no value is a highlighted gap. `for_groups` limits a template to some rows (a letter of sale only for related and third-party sellers).
- **Measured (2026-11-04, on the development PC, without Claude):** 187 documents from a 96-row list in 8.4 seconds; the rows are about 11,000 characters of tool input.
- **Check list of what is missing (user, 2026-11-04):** the assistant gives a check list, staff fill it in and hand it back, and it offers "Generate anyway?" when details are still missing.
  - `checklist` makes a landscape Word file with boxes. Open points for the client go in as questions with an answer box. Details a seller shares are asked once per seller. A table per group has only what is missing, in page-sized parts that each carry their headings (the PDF library does not repeat headings; Word does).
  - `read_checklist` reads a filled Word check list by its tables' headings and each row's Ref or seller, with no retyping and no AI cost. A photo or PDF is read by the assistant and sent with `update`.
  - Trial with a 96-row list: 14 pages in both the PDF and Word, every table page with headings, no blank pages.
- **Office's answers to the check list (user, 2026-11-05):**
  - A hire purchase still running means the Company takes over the loan repayment; the check list asks per row "Will continue to pay? (Yes / No)", then the bank and branch, reference no., balance of loan, months left and monthly payment. A "No" makes it an ordinary purchase.
  - A settled hire purchase gets a letter. A third party that is a company gets no letter of sale. Everything transferred follows the one date. The owner signs a letter of sale.
  - Whether consideration happened on a transfer stays a question for the client.
  - The earlier-resolution wording is used only when there is an earlier related resolution.
  - The description comes from the registration certificate with the make in it, and stays a gap until the certificate is seen.
  - `ask_fields` carries per-row questions; `row_answers` brings them back without retyping.

