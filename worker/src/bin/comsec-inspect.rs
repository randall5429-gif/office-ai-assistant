//! comsec-inspect: read-only inspection of Superior ComSec windows (milestone M1).
//!
//! Run it in the AI PC's ComSec desktop session with ComSec open on the screen to be
//! inspected (main window, Search Company, results or Company Info). It writes a JSON
//! report and a text summary and never changes anything in ComSec.

use std::collections::{BTreeSet, HashMap, HashSet};
use std::fs;
use std::io::BufWriter;
use std::path::PathBuf;
use std::process::ExitCode;

use office_worker::analysis::analyze;
use office_worker::environment::{self, TOOL_NAME, TOOL_VERSION};
use office_worker::redact;
use office_worker::report::{Options, REPORT_SCHEMA, Report, TargetReport, summary};
use office_worker::uia::{Inspector, Limits};
use office_worker::win32::{self, TopLevelWindow, hwnd_from_usize};

/// ComSec 2026.19 runs as Secretary.exe (observed on the AI PC).
const DEFAULT_PROCESS_MATCH: &[&str] = &["secretary", "comsec"];
const DEFAULT_TITLE_MATCH: &[&str] = &["superior comsec"];

/// Never selected by the default match: a folder or document named after ComSec would
/// otherwise pull in every Explorer window, the taskbar and the desktop.
const DEFAULT_EXCLUDED_PROCESSES: &[&str] = &["explorer.exe", "comsec-inspect.exe"];

/// Window classes that are never useful targets.
const IGNORED_CLASSES: &[&str] = &["IME", "MSCTFIME UI", "tooltips_class32", "TApplication"];

const HELP: &str = "\
comsec-inspect - read-only inspection of Superior ComSec windows

USAGE:
    comsec-inspect [OPTIONS]

With no target option, inspects every visible window of each process whose executable
name contains \"secretary\" or \"comsec\", or that owns a window titled \"Superior ComSec\"
(case-insensitive; Explorer is never matched by default).

TARGET:
    --list                 List visible top-level windows and exit (find ComSec's process/title)
    --process <text>       Match processes whose executable name contains <text>
    --title <text>         Match processes owning a window whose title contains <text>
    --pid <n>              Inspect the visible windows of process <n>
    --hwnd <0xHEX>         Inspect exactly this top-level window
    --include-hidden       Also consider hidden windows (with --list or for targets)

OUTPUT:
    --out <dir>            Report directory (default: .\\diagnostics)
    --redact               Mask record data in the report and summary (for sending off the AI PC)
    --list-limit <n>       Fields/controls listed per section in the summary (default 60)
    --quiet                Do not print the summary (files are still written)

INSPECTION:
    --control-view         Walk the UIA control view instead of the raw view
    --no-win32-text        Do not read control text with WM_GETTEXT
    --max-depth <n>        Maximum tree depth (default 40)
    --max-nodes <n>        Maximum UIA elements per window (default 5000)
    --max-children <n>     Maximum children read per element (default 150)
    --grid-rows <n>        Grid rows sampled through GridPattern (default 5)
    --timeout-ms <n>       Per-message Win32 timeout (default 500)

    -h, --help             Show this help
    -V, --version          Show the version

EXIT CODES: 0 inspected, 1 error, 2 no matching window found.
";

struct Args {
    list: bool,
    process: Option<String>,
    title: Option<String>,
    pid: Option<u32>,
    hwnd: Option<usize>,
    include_hidden: bool,
    out: PathBuf,
    redact: bool,
    list_limit: usize,
    quiet: bool,
    control_view: bool,
    win32_text: bool,
    max_depth: usize,
    max_nodes: usize,
    max_children: usize,
    grid_rows: usize,
    timeout_ms: u32,
}

enum Parsed {
    Run(Args),
    Exit(ExitCode),
}

fn parse_args() -> Result<Parsed, String> {
    let mut a = Args {
        list: false,
        process: None,
        title: None,
        pid: None,
        hwnd: None,
        include_hidden: false,
        out: PathBuf::from("diagnostics"),
        redact: false,
        list_limit: 60,
        quiet: false,
        control_view: false,
        win32_text: true,
        max_depth: 40,
        max_nodes: 5000,
        max_children: 150,
        grid_rows: 5,
        timeout_ms: 500,
    };
    let mut it = std::env::args().skip(1);
    while let Some(arg) = it.next() {
        let mut value = |name: &str| it.next().ok_or_else(|| format!("{name} needs a value"));
        fn num<T: std::str::FromStr>(name: &str, v: String) -> Result<T, String> {
            v.parse().map_err(|_| format!("{name}: not a number: {v}"))
        }
        match arg.as_str() {
            "-h" | "--help" => {
                print!("{HELP}");
                return Ok(Parsed::Exit(ExitCode::SUCCESS));
            }
            "-V" | "--version" => {
                println!("{TOOL_NAME} {TOOL_VERSION}");
                return Ok(Parsed::Exit(ExitCode::SUCCESS));
            }
            "--list" => a.list = true,
            "--process" => a.process = Some(value("--process")?.to_lowercase()),
            "--title" => a.title = Some(value("--title")?.to_lowercase()),
            "--pid" => a.pid = Some(num("--pid", value("--pid")?)?),
            "--hwnd" => {
                let v = value("--hwnd")?;
                let digits = v.trim_start_matches("0x").trim_start_matches("0X");
                a.hwnd = Some(
                    usize::from_str_radix(digits, 16)
                        .map_err(|_| format!("--hwnd: not hex: {v}"))?,
                );
            }
            "--include-hidden" => a.include_hidden = true,
            "--out" => a.out = PathBuf::from(value("--out")?),
            "--redact" => a.redact = true,
            "--list-limit" => a.list_limit = num("--list-limit", value("--list-limit")?)?,
            "--quiet" => a.quiet = true,
            "--control-view" => a.control_view = true,
            "--no-win32-text" => a.win32_text = false,
            "--max-depth" => a.max_depth = num("--max-depth", value("--max-depth")?)?,
            "--max-nodes" => a.max_nodes = num("--max-nodes", value("--max-nodes")?)?,
            "--max-children" => a.max_children = num("--max-children", value("--max-children")?)?,
            "--grid-rows" => a.grid_rows = num("--grid-rows", value("--grid-rows")?)?,
            "--timeout-ms" => a.timeout_ms = num("--timeout-ms", value("--timeout-ms")?)?,
            other => return Err(format!("unknown option: {other} (see --help)")),
        }
    }
    Ok(Parsed::Run(a))
}

fn main() -> ExitCode {
    match parse_args() {
        Ok(Parsed::Exit(code)) => code,
        Ok(Parsed::Run(args)) => match run(args) {
            Ok(code) => code,
            Err(e) => {
                eprintln!("error: {e}");
                ExitCode::from(1)
            }
        },
        Err(e) => {
            eprintln!("error: {e}");
            ExitCode::from(1)
        }
    }
}

fn print_window_list(windows: &[TopLevelWindow], redact_titles: bool) {
    println!(
        "{:<12} {:>7}  {:<28} {:<32} TITLE",
        "HWND", "PID", "PROCESS", "CLASS"
    );
    for w in windows {
        let title = if redact_titles {
            redact::mask_digits(&w.title)
        } else {
            w.title.clone()
        };
        println!(
            "{:<12} {:>7}  {:<28} {:<32} {}",
            w.hwnd,
            w.pid,
            w.process_name.as_deref().unwrap_or("?"),
            w.class_name,
            title
        );
    }
}

/// Picks target windows and describes how they were chosen.
fn select_targets(args: &Args, windows: &[TopLevelWindow]) -> (Vec<TopLevelWindow>, String) {
    if let Some(h) = args.hwnd {
        let hwnd = hwnd_from_usize(h);
        let pid = win32::window_pid(hwnd);
        if pid == 0 {
            return (Vec::new(), format!("--hwnd 0x{h:08X} (not a window)"));
        }
        let name = win32::process_path(pid).ok().map(win32::file_name);
        return (
            vec![win32::describe_top_level(hwnd, pid, name)],
            format!("--hwnd 0x{h:08X}"),
        );
    }

    let (selection, pids): (String, BTreeSet<u32>) = if let Some(pid) = args.pid {
        (format!("--pid {pid}"), BTreeSet::from([pid]))
    } else {
        let process_terms: Vec<String> = match &args.process {
            Some(p) => vec![p.clone()],
            None if args.title.is_none() => DEFAULT_PROCESS_MATCH
                .iter()
                .map(|s| s.to_string())
                .collect(),
            None => Vec::new(),
        };
        let title_terms: Vec<String> = match &args.title {
            Some(t) => vec![t.clone()],
            None if args.process.is_none() => {
                DEFAULT_TITLE_MATCH.iter().map(|s| s.to_string()).collect()
            }
            None => Vec::new(),
        };
        let default_mode = args.process.is_none() && args.title.is_none();
        let pids = windows
            .iter()
            .filter(|w| {
                !default_mode
                    || !DEFAULT_EXCLUDED_PROCESSES.iter().any(|x| {
                        w.process_name
                            .as_deref()
                            .is_some_and(|p| p.eq_ignore_ascii_case(x))
                    })
            })
            .filter(|w| {
                let process = w.process_name.as_deref().unwrap_or("").to_lowercase();
                let title = w.title.to_lowercase();
                process_terms.iter().any(|t| process.contains(t.as_str()))
                    || title_terms.iter().any(|t| title.contains(t.as_str()))
            })
            .map(|w| w.pid)
            .filter(|&pid| pid != std::process::id())
            .collect();
        let how = match (&args.process, &args.title) {
            (None, None) => {
                format!(
                    "default match: process {DEFAULT_PROCESS_MATCH:?} or title {DEFAULT_TITLE_MATCH:?}"
                )
            }
            (p, t) => [("--process", p), ("--title", t)]
                .iter()
                .filter_map(|(flag, v)| v.as_ref().map(|v| format!("{flag} \"{v}\"")))
                .collect::<Vec<_>>()
                .join(" "),
        };
        (how, pids)
    };

    let targets = windows
        .iter()
        .filter(|w| pids.contains(&w.pid))
        .filter(|w| !IGNORED_CLASSES.contains(&w.class_name.as_str()))
        .filter(|w| !w.rect.is_empty())
        .cloned()
        .collect();
    (targets, selection)
}

fn run(args: Args) -> Result<ExitCode, String> {
    environment::enable_dpi_awareness();
    let windows = win32::list_top_level(args.include_hidden);

    if args.list {
        print_window_list(&windows, args.redact);
        return Ok(ExitCode::SUCCESS);
    }

    let (targets, selection) = select_targets(&args, &windows);
    if targets.is_empty() {
        eprintln!("No matching window found ({selection}). Visible top-level windows:\n");
        print_window_list(&windows, args.redact);
        eprintln!(
            "\nOpen ComSec in this desktop session, or choose a target with --process, --title, --pid or --hwnd."
        );
        return Ok(ExitCode::from(2));
    }

    let env = environment::collect();
    let limits = Limits {
        max_depth: args.max_depth,
        max_nodes: args.max_nodes,
        max_children: args.max_children,
        grid_rows: args.grid_rows,
        grid_cols: 30,
        max_text: 2000,
    };
    let inspector = Inspector::new(args.control_view, limits, 2000, 5000)
        .map_err(|e| format!("could not start UI Automation: {e}"))?;

    // Owned dialogs (Search Company, Edit Company, Director) are also nested under the
    // main window in the UIA tree; inspect each one only as its own target.
    let target_hwnds: HashSet<String> = targets.iter().map(|w| w.hwnd.clone()).collect();
    let mut processes = HashMap::new();
    let mut reports = Vec::new();
    for (i, window) in targets.into_iter().enumerate() {
        eprintln!(
            "Inspecting window {} ({}, class {})...",
            i + 1,
            window.hwnd,
            window.class_name
        );
        let hwnd = hwnd_from_usize(window.handle);
        let process = processes
            .entry(window.pid)
            .or_insert_with(|| win32::process_info(window.pid))
            .clone();
        let mut skip = target_hwnds.clone();
        skip.remove(&window.hwnd);
        let (uia, uia_error) = match inspector.inspect(hwnd, &skip) {
            Ok(tree) => (Some(tree), None),
            Err(e) => (None, Some(e)),
        };
        let children = win32::child_windows(hwnd, args.win32_text, args.timeout_ms);
        let analysis = analyze(uia.as_ref(), &children, &window.class_name);
        reports.push(TargetReport {
            window,
            process,
            uia,
            uia_error,
            win32_children: children,
            analysis,
        });
    }

    let mut report = Report {
        schema: REPORT_SCHEMA,
        environment: env,
        options: Options {
            selection,
            redacted: false,
            view: if args.control_view { "control" } else { "raw" },
            max_depth: args.max_depth,
            max_nodes: args.max_nodes,
            max_children: args.max_children,
            grid_rows: args.grid_rows,
            win32_text: args.win32_text,
        },
        targets: reports,
    };
    if args.redact {
        redact::apply(&mut report);
    }

    fs::create_dir_all(&args.out)
        .map_err(|e| format!("cannot create {}: {e}", args.out.display()))?;
    let stamp = environment::local_time().1;
    let computer = report
        .environment
        .computer_name
        .clone()
        .unwrap_or_else(|| "unknown".into());
    let base = format!(
        "{TOOL_NAME}-{computer}-{stamp}{}",
        if args.redact { "-redacted" } else { "" }
    );
    let json_path = args.out.join(format!("{base}.json"));
    let txt_path = args.out.join(format!("{base}.txt"));

    let file = fs::File::create(&json_path)
        .map_err(|e| format!("cannot write {}: {e}", json_path.display()))?;
    serde_json::to_writer_pretty(BufWriter::new(file), &report)
        .map_err(|e| format!("cannot write JSON: {e}"))?;
    let text = summary(&report, args.list_limit);
    fs::write(&txt_path, &text).map_err(|e| format!("cannot write {}: {e}", txt_path.display()))?;

    if !args.quiet {
        println!("{text}");
    }
    println!(
        "Report: {}\nSummary: {}",
        json_path.display(),
        txt_path.display()
    );
    Ok(ExitCode::SUCCESS)
}
