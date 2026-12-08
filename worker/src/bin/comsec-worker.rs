//! comsec-worker: the assistant's ComSec worker (M3 groundwork).
//!
//! Commands so far:
//!   credentials set|show|clear   manage the assistant's ComSec login in Credential Manager
//!   status [--details]           report what ComSec is showing (read-only)
//!   login                        start ComSec if needed and log in as the assistant
//!
//! Results are printed as one JSON object on stdout (for the backend later) with a
//! readable line on stderr. The password is never printed.

use std::io::{self, BufRead, Write};
use std::path::PathBuf;
use std::process::ExitCode;
use std::sync::atomic::{AtomicBool, Ordering};

use serde_json::json;
use windows::Win32::System::Console::{
    CONSOLE_MODE, ENABLE_ECHO_INPUT, GetConsoleMode, GetConsoleProcessList, GetStdHandle,
    STD_INPUT_HANDLE, SetConsoleMode,
};

use office_worker::comsec::{self, ComSecState};
use office_worker::config::WorkerConfig;
use office_worker::credentials::{self, Secret};
use office_worker::environment;
use office_worker::listing;
use office_worker::lookup;
use office_worker::runner;
use office_worker::uia::{Inspector, Limits, create_automation};
use office_worker::win32::hwnd_from_usize;

const HELP: &str = "\
comsec-worker - the AI Office Assistant's ComSec worker

USAGE:
    comsec-worker [GLOBAL OPTIONS] <COMMAND>

COMMANDS:
    credentials set      Store the assistant's ComSec login name and password (asks for them;
                         the password is not shown while typing)
        --login <name>       Login name (otherwise asked)
        --password-stdin     Read the password from the first line of standard input
    credentials show     Show the stored login name (never the password)
    credentials clear    Delete the stored login
    status               Report what ComSec is showing (read-only)
        --details            Also list the main window's toolbar buttons and menus
    login                Start ComSec if it is closed and log in as the assistant
    lookup               Find one company and read its details (logs in first if needed)
    listing              Read the Master Listing (Active) by paging through its grid;
                         prints counts only
        --company <text>     Company no (123456-X), 12-digit new registration no, or name
        --no-details         Read the director/secretary lists but not each person's window
        --members            Also read every member (Member tab, each row's window)
    backend set-token    Store this worker's backend name and token (from: php artisan worker:create)
        --login <name>       Worker name (otherwise asked)
        --password-stdin     Read the token from the first line of standard input
    backend show         Show the stored worker name (never the token)
    backend clear        Delete the stored token
    run                  Work for the backend: heartbeat, claim a job, run it, report (Ctrl+C stops)
        --once               Handle at most one job, then exit

GLOBAL OPTIONS:
    --config <file>              Settings file (default: comsec-worker.json beside the exe, if present)
    --credential-target <name>   Credential Manager entry (default: OfficeAI/ComSec)
    --exe <path>                 ComSec executable
    --exe-arg <arg>              Extra argument for the executable (repeatable)
    --server <name>              Server the login screen must show (default: 192.168.1.10\\SPC)
    -h, --help / -V, --version

EXIT CODES: 0 success, 1 failed or blocked (see the JSON \"error\"), 2 usage error.
";

struct Cli {
    command: Vec<String>,
    flags: Vec<(String, Option<String>)>,
    config: Option<PathBuf>,
}

fn parse() -> Result<Cli, String> {
    let mut cli = Cli {
        command: Vec::new(),
        flags: Vec::new(),
        config: None,
    };
    let mut args = std::env::args().skip(1);
    let takes_value = [
        "--config",
        "--credential-target",
        "--exe",
        "--exe-arg",
        "--server",
        "--login",
        "--company",
    ];
    while let Some(a) = args.next() {
        if a.starts_with('-') {
            let value = if takes_value.contains(&a.as_str()) {
                Some(args.next().ok_or_else(|| format!("{a} needs a value"))?)
            } else {
                None
            };
            if a == "--config" {
                cli.config = value.map(PathBuf::from);
            } else {
                cli.flags.push((a, value));
            }
        } else {
            cli.command.push(a);
        }
    }
    Ok(cli)
}

impl Cli {
    fn has(&self, flag: &str) -> bool {
        self.flags.iter().any(|(f, _)| f == flag)
    }
    fn value(&self, flag: &str) -> Option<String> {
        self.flags
            .iter()
            .rev()
            .find(|(f, _)| f == flag)
            .and_then(|(_, v)| v.clone())
    }
    fn values(&self, flag: &str) -> Vec<String> {
        self.flags
            .iter()
            .filter(|(f, _)| f == flag)
            .filter_map(|(_, v)| v.clone())
            .collect()
    }
}

fn config(cli: &Cli) -> Result<WorkerConfig, String> {
    let (mut cfg, _) = WorkerConfig::load(cli.config.as_deref())?;
    if let Some(t) = cli.value("--credential-target") {
        cfg.credential_target = t;
    }
    if let Some(e) = cli.value("--exe") {
        cfg.comsec_exe = PathBuf::from(e);
    }
    let extra = cli.values("--exe-arg");
    if !extra.is_empty() {
        cfg.comsec_args = extra;
    }
    if let Some(s) = cli.value("--server") {
        cfg.server = s;
    }
    Ok(cfg)
}

/// Set in menu mode: print results indented for people instead of one JSON line.
static PRETTY: AtomicBool = AtomicBool::new(false);

fn print_json(value: serde_json::Value) {
    if PRETTY.load(Ordering::Relaxed) {
        println!(
            "{}",
            serde_json::to_string_pretty(&value).unwrap_or_default()
        );
    } else {
        println!("{value}");
    }
}

fn emit(command: &str, result: Result<serde_json::Value, String>) -> ExitCode {
    match result {
        Ok(value) => {
            print_json(json!({ "ok": true, "command": command, "result": value }));
            ExitCode::SUCCESS
        }
        Err(error) => {
            eprintln!("comsec-worker {command}: {error}");
            print_json(json!({ "ok": false, "command": command, "error": error }));
            ExitCode::from(1)
        }
    }
}

/// Windows PowerShell pipes text to programs with a UTF-8 byte-order mark; it is not
/// part of the value.
fn strip_bom(s: &str) -> &str {
    s.trim_start_matches('\u{feff}')
}

/// Reads one line from the console without echoing it.
fn read_hidden(prompt: &str) -> Result<String, String> {
    eprint!("{prompt}");
    io::stderr().flush().ok();
    let handle = unsafe { GetStdHandle(STD_INPUT_HANDLE) }.map_err(|e| e.to_string())?;
    let mut mode = CONSOLE_MODE::default();
    let console = unsafe { GetConsoleMode(handle, &mut mode) }.is_ok();
    if console {
        unsafe {
            let _ = SetConsoleMode(handle, mode & !ENABLE_ECHO_INPUT);
        }
    }
    let mut line = String::new();
    let read = io::stdin().lock().read_line(&mut line);
    if console {
        unsafe {
            let _ = SetConsoleMode(handle, mode);
        }
        eprintln!();
    }
    read.map_err(|e| e.to_string())?;
    Ok(line.trim_end_matches(['\r', '\n']).to_string())
}

/// Labels for the two secrets kept in Credential Manager.
struct SecretKind {
    name_prompt: &'static str,
    secret_prompt: &'static str,
}

const COMSEC_LOGIN: SecretKind = SecretKind {
    name_prompt: "ComSec login name for the assistant: ",
    secret_prompt: "Password",
};
const BACKEND_TOKEN: SecretKind = SecretKind {
    name_prompt: "Worker name (as registered with worker:create): ",
    secret_prompt: "Backend token",
};

fn credentials_set(
    cli: &Cli,
    target: &str,
    kind: &SecretKind,
) -> Result<serde_json::Value, String> {
    let login = match cli.value("--login") {
        Some(l) => l,
        None => {
            eprint!("{}", kind.name_prompt);
            io::stderr().flush().ok();
            let mut l = String::new();
            io::stdin()
                .lock()
                .read_line(&mut l)
                .map_err(|e| e.to_string())?;
            strip_bom(l.trim()).to_string()
        }
    };
    let password = if cli.has("--password-stdin") {
        let mut line = String::new();
        io::stdin()
            .lock()
            .read_line(&mut line)
            .map_err(|e| e.to_string())?;
        let secret = Secret::new(strip_bom(line.trim_end_matches(['\r', '\n'])));
        line.clear();
        secret
    } else {
        let first = read_hidden(&format!("{}: ", kind.secret_prompt))?;
        let second = read_hidden(&format!("Repeat {}: ", kind.secret_prompt.to_lowercase()))?;
        if first != second {
            return Err("the two entries do not match; nothing saved".into());
        }
        Secret::new(strip_bom(&first))
    };
    credentials::store(target, &login, &password)?;
    Ok(json!({ "target": target, "login_name": login, "secret": "stored" }))
}

fn credentials_show(target: &str) -> Result<serde_json::Value, String> {
    Ok(match credentials::load(target)? {
        Some(stored) => json!({
            "target": target,
            "login_name": stored.login_name,
            "secret": if stored.password.is_empty() { "empty" } else { "stored" },
        }),
        None => json!({ "target": target, "stored": false }),
    })
}

fn status(cli: &Cli, cfg: &WorkerConfig) -> Result<serde_json::Value, String> {
    let env = environment::collect();
    let state = comsec::detect(cfg);
    let mut out = json!({
        "comsec": state,
        "session": { "id": env.session_id, "remote": env.remote_session, "console_session": env.console_session_id },
        "credential_stored": credentials::load(&cfg.credential_target)?.is_some(),
        "comsec_exe": cfg.comsec_exe,
        "comsec_exe_exists": cfg.comsec_exe.exists(),
    });
    if cli.has("--details")
        && let ComSecState::LoggedIn { hwnd, .. } = &state
    {
        out["main_window"] = main_window_controls(hwnd)?;
    }
    Ok(out)
}

/// Toolbar buttons, menus and status texts of the main window, for planning navigation.
fn main_window_controls(hwnd: &str) -> Result<serde_json::Value, String> {
    let handle =
        hwnd_from_usize(usize::from_str_radix(hwnd.trim_start_matches("0x"), 16).unwrap_or(0));
    let limits = Limits {
        max_depth: 8,
        max_nodes: 1500,
        max_children: 200,
        grid_rows: 0,
        grid_cols: 0,
        max_text: 200,
    };
    let inspector = Inspector::new(false, limits, 2000, 5000).map_err(|e| e.to_string())?;
    let tree = inspector.inspect(handle, &Default::default())?;
    let pick = |types: &[&str]| -> Vec<serde_json::Value> {
        tree.nodes
            .iter()
            .filter(|n| types.contains(&n.control_type) && !n.name.trim().is_empty())
            .map(|n| json!({ "type": n.control_type, "name": n.name, "automation_id": n.automation_id, "depth": n.depth, "patterns": n.patterns }))
            .collect()
    };
    Ok(json!({
        "buttons": pick(&["Button", "SplitButton", "Hyperlink"]),
        "menu_items": pick(&["MenuItem"]),
        "list_items": pick(&["ListItem"]),
        "texts": pick(&["Text"]),
    }))
}

/// Looks up one company. Errors carry a machine-readable `lookup_error` (not_found,
/// ambiguous with the candidate list, busy, failed) so the backend can ask the requester.
fn lookup(cli: &Cli, cfg: &WorkerConfig) -> ExitCode {
    let Some(text) = cli
        .value("--company")
        .or_else(|| cli.command.get(1).cloned())
    else {
        eprintln!(
            "usage: comsec-worker lookup --company \"<company no, new registration no or name>\" [--no-details]"
        );
        return ExitCode::from(2);
    };
    environment::enable_dpi_awareness();
    let automation = match create_automation(2000, 10000) {
        Ok(a) => a,
        Err(e) => return emit("lookup", Err(format!("UI Automation: {e}"))),
    };
    let query = lookup::Query::parse(&text);
    match lookup::lookup(cfg, &automation, query, !cli.has("--no-details"), cli.has("--members")) {
        Ok(result) => emit(
            "lookup",
            serde_json::to_value(result).map_err(|e| e.to_string()),
        ),
        Err(error) => {
            eprintln!("comsec-worker lookup: {error}");
            print_json(
                json!({ "ok": false, "command": "lookup", "error": error.to_string(), "lookup_error": error }),
            );
            ExitCode::from(1)
        }
    }
}

/// Reads the Master Listing like the nightly job and prints counts only (never the
/// companies' details), to check the reading on this PC.
fn listing_summary(cfg: &WorkerConfig) -> Result<serde_json::Value, String> {
    environment::enable_dpi_awareness();
    let automation =
        create_automation(2000, 10000).map_err(|e| format!("UI Automation: {e}"))?;
    let r = listing::export_master_listing(cfg, &automation).map_err(|e| e.to_string())?;
    let filled = |c: &str| r.rows.iter().filter(|row| row.get(c).is_some_and(|v| !v.is_empty())).count();
    Ok(json!({
        "record_count": r.record_count,
        "companies_read": r.rows.len(),
        "status_filter": r.status_filter,
        "columns": r.columns.len(),
        "filled": {
            "Y/E": filled("Y/E"),
            "Date Incorporate": filled("Date Incorporate"),
            "Email": filled("Email"),
            "Secretary Name": filled("Secretary Name"),
        },
        "login": r.login,
        "warnings": r.warnings,
        "steps": r.steps,
    }))
}

fn login(cfg: &WorkerConfig) -> Result<serde_json::Value, String> {
    environment::enable_dpi_awareness();
    let automation = create_automation(2000, 5000).map_err(|e| format!("UI Automation: {e}"))?;
    let outcome = comsec::ensure_logged_in(cfg, &automation)?;
    serde_json::to_value(outcome).map_err(|e| e.to_string())
}

fn main() -> ExitCode {
    let cli = match parse() {
        Ok(c) => c,
        Err(e) => {
            eprintln!("error: {e}");
            return ExitCode::from(2);
        }
    };
    if cli.has("-V") || cli.has("--version") {
        println!("comsec-worker {}", env!("CARGO_PKG_VERSION"));
        return ExitCode::SUCCESS;
    }
    if cli.has("-h") || cli.has("--help") {
        print!("{HELP}");
        return ExitCode::SUCCESS;
    }
    if cli.command.is_empty() {
        if started_by_double_click() {
            return menu(cli);
        }
        print!("{HELP}");
        return ExitCode::from(2);
    }
    run_command(&cli)
}

fn run_command(cli: &Cli) -> ExitCode {
    let cfg = match config(cli) {
        Ok(c) => c,
        Err(e) => return emit("config", Err(e)),
    };
    let words: Vec<&str> = cli.command.iter().map(String::as_str).collect();
    match words.as_slice() {
        ["credentials", "set"] => emit(
            "credentials set",
            credentials_set(cli, &cfg.credential_target, &COMSEC_LOGIN),
        ),
        ["credentials", "show"] => {
            emit("credentials show", credentials_show(&cfg.credential_target))
        }
        ["backend", "set-token"] => emit(
            "backend set-token",
            credentials_set(cli, &cfg.backend_credential_target, &BACKEND_TOKEN),
        ),
        ["backend", "show"] => emit(
            "backend show",
            credentials_show(&cfg.backend_credential_target),
        ),
        ["backend", "clear"] => emit(
            "backend clear",
            credentials::clear(&cfg.backend_credential_target).map(
                |deleted| json!({ "target": cfg.backend_credential_target, "deleted": deleted }),
            ),
        ),
        ["run"] => match runner::run(&cfg, cli.has("--once")) {
            Ok(()) => ExitCode::SUCCESS,
            Err(e) => emit("run", Err(e)),
        },
        ["credentials", "clear"] => emit(
            "credentials clear",
            credentials::clear(&cfg.credential_target)
                .map(|deleted| json!({ "target": cfg.credential_target, "deleted": deleted })),
        ),
        ["status"] => emit("status", status(cli, &cfg)),
        ["login"] => emit("login", login(&cfg)),
        ["lookup", ..] => lookup(cli, &cfg),
        ["listing"] => emit("listing", listing_summary(&cfg)),
        _ => {
            eprintln!("unknown command: {} (see --help)", words.join(" "));
            ExitCode::from(2)
        }
    }
}

/// True when this process owns its console window, i.e. it was started from Explorer
/// rather than from a command prompt. Windows then closes the window as soon as we exit.
fn started_by_double_click() -> bool {
    let mut pids = [0u32; 4];
    unsafe { GetConsoleProcessList(&mut pids) == 1 }
}

/// Simple menu for staff who double-click the exe; keeps the window open.
fn menu(base: Cli) -> ExitCode {
    PRETTY.store(true, Ordering::Relaxed);
    let choices: [(&str, &[&str], &[&str]); 9] = [
        (
            "Save the assistant's ComSec login (name and password)",
            &["credentials", "set"],
            &[],
        ),
        ("Show the saved login name", &["credentials", "show"], &[]),
        (
            "Check ComSec status (with main window details)",
            &["status"],
            &["--details"],
        ),
        (
            "Log in to ComSec now (starts ComSec if it is closed)",
            &["login"],
            &[],
        ),
        ("Delete the saved login", &["credentials", "clear"], &[]),
        (
            "Look up a company (company no, new registration no or name)",
            &["lookup"],
            &[],
        ),
        (
            "Save the backend token for this worker",
            &["backend", "set-token"],
            &[],
        ),
        (
            "Run the worker (take jobs from the backend; Ctrl+C stops)",
            &["run"],
            &[],
        ),
        (
            "Read the Master Listing now (pages through it; shows counts only)",
            &["listing"],
            &[],
        ),
    ];
    loop {
        println!(
            "\ncomsec-worker {} - AI Office Assistant",
            env!("CARGO_PKG_VERSION")
        );
        for (i, (label, _, _)) in choices.iter().enumerate() {
            println!("  {}  {label}", i + 1);
        }
        println!("  0  Exit");
        print!("Choose a number and press Enter: ");
        io::stdout().flush().ok();
        let mut line = String::new();
        if io::stdin().lock().read_line(&mut line).is_err() || line.is_empty() {
            return ExitCode::SUCCESS;
        }
        let picked = match line.trim().parse::<usize>() {
            Ok(0) => return ExitCode::SUCCESS,
            Ok(n) if n <= choices.len() => &choices[n - 1],
            _ => {
                println!("Please type a number from the list.");
                continue;
            }
        };
        let mut flags: Vec<(String, Option<String>)> = base
            .flags
            .iter()
            .cloned()
            .chain(picked.2.iter().map(|f| (f.to_string(), None)))
            .collect();
        if picked.1 == ["lookup"] {
            print!("Company to look up: ");
            io::stdout().flush().ok();
            let mut company = String::new();
            if io::stdin().lock().read_line(&mut company).is_err() || company.trim().is_empty() {
                continue;
            }
            flags.push(("--company".into(), Some(company.trim().to_string())));
        }
        let cli = Cli {
            command: picked.1.iter().map(|s| s.to_string()).collect(),
            flags,
            config: base.config.clone(),
        };
        println!();
        let ok = run_command(&cli) == ExitCode::SUCCESS;
        println!(
            "\n{}",
            if ok {
                "Done."
            } else {
                "Stopped - see the message above (for a lookup, \"several companies match\" is the expected answer to a partial name)."
            }
        );
        print!("Press Enter to return to the menu...");
        io::stdout().flush().ok();
        let _ = io::stdin().lock().read_line(&mut String::new());
    }
}
