# office-worker

The Rust Windows worker for the AI Office Assistant. It builds two programs:

- **`comsec-worker`**: the assistant's worker. So far it can store its ComSec login, report ComSec's state, and start ComSec and log in (plan §4.3.1, D-016, D-017). The company lookup comes next.
- **`comsec-inspect`**: the read-only M1 inspection utility, which tests whether Superior ComSec exposes readable controls (plan §4.11–4.12, [PROGRESS.md](../PROGRESS.md)).

## `comsec-worker` on the AI PC

Copy `comsec-worker.exe` to the AI PC, for example `C:\OfficeAI\worker-0.2.1\`. Run every command **as the Windows user the assistant runs as**, in the desktop session ComSec uses: Credential Manager entries belong to one Windows user.

There are two ways to run it:
- **Double-click** `comsec-worker.exe`. A menu opens (save the login, show it, check status, log in, delete the login) and the window stays open until you choose 0.
- **Command prompt:** in Explorer, open the folder, type `cmd` in the address bar and press Enter, then type the commands below. The backend will use this form later.

### 1. Store the assistant's ComSec login (once, and whenever the password changes)

Open a command prompt in the worker folder and run:

```bash
comsec-worker.exe credentials set
```

It asks for the login name, then the password twice. The password is not shown while you type. It is saved in Windows Credential Manager as `OfficeAI/ComSec`. It is never shown again, never written to a file and never sent anywhere.

Check what is stored (shows the login name only):

```bash
comsec-worker.exe credentials show
```

To change the password, run `credentials set` again. To remove the login, run `credentials clear`.

### 2. Check ComSec's state (read-only)

```bash
comsec-worker.exe status --details
```

This reports `not_running`, `login_screen`, `logged_in`, `unexpected_window` or `not_responding`. With `--details` and ComSec logged in, it also lists the main window's buttons and menus, which the lookup step needs.

### 3. Log in

```bash
comsec-worker.exe login
```

What it does:
- If ComSec is closed, it starts `C:\Program Files (x86)\SPC\Superior ComSec\ComSecApplication\Secretary.exe` and waits for the login window.
- It checks that the server shows `192.168.1.10\SPC`.
- It fills in the login name and password and presses Login, then confirms the main window shows the assistant's user and the server.
- If ComSec is already logged in as the assistant, it does nothing.

It **stops without retrying** (so the account cannot be locked out) and reports why when:
- the password is rejected, or an error or update window appears;
- ComSec is logged in as someone else;
- the server is wrong;
- ComSec does not respond.

Each command prints one JSON line, for the backend later. A readable error also goes to the console. Exit code 0 means success; 1 means failed or blocked.

### 4. Look up a company

```bash
comsec-worker.exe lookup --company "123456-X"
```

The company can be given as an old company number (`123456-X`), a 12-digit new registration number, or a name. Menu option 6 does the same.

The worker:
1. Logs in if needed.
2. Presses **Search Company** and types the criteria (clearing the other boxes), then presses Search.
3. Requires **exactly one** result that matches.
4. Presses Select to open Edit Company and checks the company number shown.
5. Reads Company Info, then the Address, Director and Secretary tabs.
6. Opens each director and secretary with **View**. It keeps their details only if the window shows the same name as the grid row.
7. Closes everything with **Cancel**.

The output is one JSON object:
- `company`: key facts under plain names.
- `company_info` and `address`: every field by AutomationId.
- `directors` and `secretaries`: the grid row plus the detail fields.
- `steps`: timings.

`--no-details` reads the director and secretary lists without opening each person.

It stops instead of guessing:
- **Several companies match:** `lookup_error.kind = "ambiguous"`, with every candidate (name, company no, new registration no, status). The backend asks the requester which one in WhatsApp (plan §3.2.1), then looks up the chosen one by its registration number.
- **Nothing found:** `not_found`. ComSec's search shows only *Active* companies by default.
- **A lookup window is already open** (Search Company, Edit Company, Director or Secretary): `busy`. A person may be working, so the worker does not take over.
- **Anything unexpected** (a message box, a mismatch): `failed`, naming the step. Windows the worker opened are closed with Cancel, unless an unexpected window is showing, which is left for a person.

### 5. Work for the backend (`run`)

The backend (Laravel, D-018) queues jobs, and `comsec-worker run` collects and runs them. See WORKER_PROTOCOL.md.

1. On the backend, register the worker. It prints a token once:
   ```bash
   php artisan worker:create ai-pc
   ```
2. On the AI PC, store that token. Menu option 7 does the same. The token is hidden while typing and kept in Credential Manager as `OfficeAI/Backend`:
   ```bash
   comsec-worker.exe backend set-token
   ```
3. Start the worker. Menu option 8 does the same:
   ```bash
   comsec-worker.exe run
   ```

The worker then works in a loop:
- It sends a heartbeat with ComSec's state every 30 s.
- It claims one job at a time, runs it (e.g. a lookup) and reports the result to the backend.
- Its log lines show only job IDs, outcomes and timings. Company data goes to the backend, not the console.
- Ctrl+C or closing the window stops it.
- `run --once` handles at most one job and exits.

### Settings

The defaults match the AI PC. To change them, put a `comsec-worker.json` next to the exe:

```json
{
  "comsec_exe": "C:\\Program Files (x86)\\SPC\\Superior ComSec\\ComSecApplication\\Secretary.exe",
  "server": "192.168.1.10\\SPC",
  "credential_target": "OfficeAI/ComSec",
  "start_timeout_secs": 120,
  "login_timeout_secs": 90,
  "backend_url": "http://127.0.0.1:8000",
  "backend_credential_target": "OfficeAI/Backend",
  "poll_secs": 5
}
```

### What it is allowed to do

All input to ComSec goes through `actions::perform` in `src/actions.rs`. It checks each request against the `PERMITS` list (D-017) before acting.

What is permitted:
- **Typing** only into the login boxes and the five Search Company boxes.
- **Pressing** only Login, Search, Select and Cancel (UI Automation Invoke), and Search Company, Company Info (side panel) and View, which open modal windows (MSAA default action on a background thread; see D-017).
- **Selecting** only the Company Info, Address, Director and Secretary tabs.
- **Focusing** only rows of the director and secretary grids.

Everything else, including every Save, Delete and Create, is refused. `tests/action_policy.rs` fails if the press list grows beyond the reviewed set, if typing is permitted anywhere else, or if input code appears outside `actions.rs`.

## What `comsec-inspect` does

It is **read-only**:
- It sends no clicks or keystrokes.
- It does not move focus or windows.
- It does not use any UI Automation pattern method that acts on a control.
- The only window messages it sends are `WM_GETTEXT` and `WM_GETTEXTLENGTH`.
- `tests/read_only_guard.rs` fails the build-test if a state-changing API appears anywhere in `src/` (DECISIONS.md D-004).

For each ComSec window it records:
- **Environment:** computer, Windows build, desktop session (console or Remote Desktop), screen/DPI, tool architecture and elevation.
- **Process:** executable, architecture (a 32-bit ComSec shows as `x86`), elevation and session.
- **UI Automation tree (raw view):** for every element, its control type, name, AutomationId, class, framework, bounding rectangle, enabled/offscreen state and supported patterns. It also reads values through Value, Text, LegacyIAccessible (MSAA), Toggle, SelectionItem, ExpandCollapse, RangeValue, Grid (sampled cells) and Table (headers).
- **Win32 child windows:** class, control ID, rectangle and text via `WM_GETTEXT`.
- **Analysis:**
  - Framework guess (WinForms, Delphi VCL, VB6, WPF and others).
  - Readable input fields, each with a guessed label and every method that returned a value.
  - Static texts.
  - Grids, with headers and the first rows rebuilt from their cells.
  - **Possibly opaque controls**, meaning large panes or grids with no readable children. These are candidates for the screenshot fallback.
  - Text that only Win32 could read.

Password fields are never read. A field counts as a password field when UIA `IsPassword`, the MSAA protected state, or `ES_PASSWORD` on an edit control is set.

## Build (development PC)

Requirements: Rust (stable, `x86_64-pc-windows-msvc`), the Visual Studio C++ build tools and the Windows SDK. See [DEVELOPMENT_SETUP.md](../DEVELOPMENT_SETUP.md).

```bash
cargo test
```

```bash
cargo build --release
```

The release build is `target\release\comsec-inspect.exe`. It is a single file: the C runtime is linked statically (`.cargo/config.toml`), so the AI PC does not need the Visual C++ Redistributable. Its only dependencies are system DLLs.

The default build is x64. If the AI PC turns out to be ARM64, add the target with `rustup target add aarch64-pc-windows-msvc` and build with `--target aarch64-pc-windows-msvc`.

## Running it on the AI PC (milestone M2)

1. Copy `comsec-inspect.exe` to a tools folder on the AI PC, for example `C:\OfficeAI\tools\comsec-inspect-0.1.0\`. Keep each version in its own folder.
2. Sign in to the **same desktop session ComSec runs in**. The tool reports a warning if the sessions differ.
3. Open ComSec and get to the screen to inspect. Run the tool once per screen:
   - the main window
   - **Search Company**, with a search for the chosen test company typed in
   - the **result grid** showing that company
   - **Company Info / Edit Company** for that company
   - **Address**: open this tab at least once. Windows Forms creates a tab's controls only when the tab is first shown, so an unopened tab's fields are missing from the report. Once a tab has been opened, its fields stay readable through Win32 even when another tab is in front.
   - any other tab needed, such as Address or Director
4. Open a command prompt in the tool folder and run:

   ```bash
   comsec-inspect.exe
   ```

   By default it matches the ComSec process (`Secretary.exe`, or any process with "comsec" in its name) and windows titled "Superior ComSec". Explorer is never matched by default. If nothing matches, it lists the visible windows and exits with code 2. Pick the right one with `--process <exe name>`, `--title <text>`, `--pid <n>` or `--hwnd <0x...>`. `comsec-inspect.exe --list` shows the window list on its own.
5. If ComSec runs as administrator, the tool prints a UIPI warning. Run the tool from an elevated prompt as well.
6. The reports go to `.\diagnostics\comsec-inspect-<COMPUTER>-<timestamp>.json` and `.txt`. **The unredacted files contain real company data.** Keep them on the AI PC.
7. For development, also produce a redacted copy and send that one:

   ```bash
   comsec-inspect.exe --redact
   ```

   Redaction masks every value, grid cell and data-control name, keeping its format (letters become `x`/`X`, digits become `9`), and masks every digit in labels and titles. Labels and titles can still contain a company name, so treat redacted reports as internal too.
8. For M2, compare the field values in the unredacted `.txt` with a manual lookup of the same company. Record in PROGRESS.md, for each field, whether it matched and which method read it.

### Useful options

| Option | Use |
| --- | --- |
| `--list` | Show visible top-level windows (process, class, title) and exit |
| `--control-view` | Walk the UIA control view instead of the raw view |
| `--no-win32-text` | Skip `WM_GETTEXT` and use UIA only |
| `--max-nodes`, `--max-children`, `--max-depth` | Raise these if the summary reports truncation |
| `--grid-rows <n>` | Rows sampled through the Grid pattern (default 5) |
| `--out <dir>` | Report folder |
| `--quiet` | Write files without printing the summary |

Exit codes: `0` inspected, `1` error, `2` no matching window.

## Reading the result

| Summary shows | Meaning for the worker design |
| --- | --- |
| Field values read via `uia_value` / `msaa_value` / `win32_text` | Structured reading works for that field; no OCR needed |
| Grid "tree cells with text" > 0, or Grid-pattern sample cells with text | Search results can be read row by row |
| "Possibly opaque controls" covering the grid or fields | That control needs the screenshot/visual fallback |
| Text readable only through Win32 | UIA misses it, but `WM_GETTEXT` reaches it; keep the Win32 reader |
| Few elements and a UIPI or session warning | The result is not valid yet; fix elevation or session and re-run |

## Layout

```
src/
  bin/comsec-worker.rs    worker command line: credentials, status, login
  bin/comsec-inspect.rs   inspector command line, target selection, report files
  actions.rs              the ONLY input code: permit list + set_text/press (D-017)
  comsec.rs               ComSec state detection, start, login (read-only except via actions)
  credentials.rs          Credential Manager storage; Secret type (never printed, wiped)
  config.rs               worker settings (no secrets)
  environment.rs          machine/session facts, DPI awareness
  win32.rs                windows, processes, WM_GETTEXT reader
  uia.rs                  UI Automation client, tree walk, pattern reads, find by AutomationId
  analysis.rs             fields, labels, grids, opaque candidates
  redact.rs               --redact masking
  report.rs               JSON report and text summary
tests/read_only_guard.rs  everything except actions.rs stays read-only (D-004)
tests/action_policy.rs    permit list stays within the approved actions (D-017)
```
