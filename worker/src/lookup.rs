//! Company lookup in ComSec (plan §3.2, §4.11; D-017).
//!
//! Flow:
//!   1. Make sure the assistant is logged in.
//!   2. Search Company → type the criteria → Search.
//!   3. Require exactly one result that matches the query.
//!   4. Select → Edit Company.
//!   5. Read Company Info, Address, Director and Secretary by AutomationId, opening each
//!      director/secretary with View and checking the window shows the same name.
//!   6. Close everything with Cancel.
//!
//! Every input goes through `actions::perform`. All reading uses the read-only
//! inspector. If ComSec shows anything unexpected, the lookup stops and reports it.

use std::collections::BTreeMap;
use std::thread::sleep;
use std::time::{Duration, Instant};

use serde::Serialize;
use windows::Win32::Foundation::HWND;
use windows::Win32::UI::Accessibility::IUIAutomation;
use windows::core::BSTR;

use crate::actions::{self, Request};
use crate::analysis::{GridTable, analyze, grid_table};
use crate::comsec::{self, ComSecState, LoginOutcome};
use crate::config::WorkerConfig;
use crate::uia::{Inspector, Limits};
use crate::win32::{self, TopLevelWindow, hwnd_from_usize};

const WINDOW_TIMEOUT: Duration = Duration::from_secs(30);
const SEARCH_TIMEOUT: Duration = Duration::from_secs(60);
const SETTLE: Duration = Duration::from_millis(800);

/// Windows that mean someone (or an earlier run) is mid-lookup.
/// The detail window View opens for a member that is a company (a corporate shareholder),
/// instead of "Initial Member Info".
pub const CORPORATE_MEMBER_WINDOW: &str = "Allotment Info (for Company)";

const LOOKUP_WINDOWS: &[&str] = &[
    CORPORATE_MEMBER_WINDOW,
    "Search Company",
    "Edit Company",
    "Director",
    "Secretary",
    "Initial Member Info",
];

/// The search boxes on Search Company, cleared before each search.
/// Search Company's Company Status filter. It defaults to "Active", which hides struck-off,
/// dormant and other inactive companies (plan 4.11), so the lookup widens it first.
const STATUS_FILTER: &str = "cbCompanyStatus";
/// The filter's item that includes every status (its list on the AI PC: -All-,
/// Active, Cease Office, Dissolved (Client), Dissolved (SSM), Non-Active, Strike Off,
/// Transfered Out, Vacated, Winding Up).
const ALL_STATUSES: &str = "-All-";

const SEARCH_BOXES: &[&str] = &[
    "txtName",
    "txtReferenceNo",
    "txtBusRegisterNo0",
    "txtBusRegisterNo1",
    "txtNewBusRegisterNumber",
];

#[derive(Debug, Clone, Serialize)]
#[serde(tag = "by", content = "value", rename_all = "snake_case")]
pub enum Query {
    /// Old-format company number, e.g. "1525268-K".
    CompanyNo(String),
    /// 12-digit new registration number.
    NewRegistrationNo(String),
    Name(String),
}

#[derive(Debug, Clone, Serialize)]
pub struct Field {
    pub value: String,
    /// False when a date picker's tick box is off: the shown date is not in use.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub in_use: Option<bool>,
}

#[derive(Debug, Serialize)]
pub struct Person {
    /// The row as shown in the tab's grid (header → value).
    pub listed: BTreeMap<String, String>,
    /// Fields from the detail window, by AutomationId. None if not opened.
    pub details: Option<BTreeMap<String, Field>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<String>,
    /// The detail window, when it was not the tab's usual one (e.g. a corporate member's
    /// "Allotment Info (for Company)").
    #[serde(skip_serializing_if = "Option::is_none")]
    pub detail_window: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct LookupResult {
    pub query: Query,
    pub login: LoginOutcome,
    /// The Company Status filter the search ran with ("-All-" when widened).
    pub status_filter: String,
    /// Key facts under plain names; the full field maps follow.
    pub company: BTreeMap<&'static str, String>,
    pub company_info: BTreeMap<String, Field>,
    pub address: BTreeMap<String, Field>,
    pub directors: Vec<Person>,
    pub secretaries: Vec<Person>,
    /// Members (shareholders), only when asked for (`members`): one entry per row of the
    /// Member tab, i.e. per share event, so the same person can appear more than once.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub members: Vec<Person>,
    pub warnings: Vec<String>,
    pub steps: Vec<Step>,
}

#[derive(Debug, Serialize)]
pub struct Step {
    pub step: String,
    pub ms: u128,
}

/// Lookup failures the backend can act on (ask the requester, retry later, take over).
#[derive(Debug, Serialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum LookupError {
    NotFound {
        query: Query,
        note: String,
    },
    Ambiguous {
        query: Query,
        candidates: Vec<BTreeMap<String, String>>,
    },
    Busy {
        reason: String,
    },
    /// ComSec cannot reach its database server (the ComSec server PC is off): retry later.
    ServerUnreachable {
        reason: String,
    },
    Failed {
        step: String,
        reason: String,
    },
}

impl std::fmt::Display for LookupError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            LookupError::NotFound { note, .. } => write!(f, "company not found: {note}"),
            LookupError::Ambiguous { candidates, .. } => {
                write!(
                    f,
                    "{} companies match; ask the requester which one (plan 3.2.1)",
                    candidates.len()
                )
            }
            LookupError::Busy { reason } => write!(f, "ComSec is busy: {reason}"),
            LookupError::ServerUnreachable { reason } => f.write_str(reason),
            LookupError::Failed { step, reason } => write!(f, "{step}: {reason}"),
        }
    }
}

impl Query {
    /// Classifies free text: "1525268-K" → company no, 12 digits → new registration no,
    /// anything else → name.
    pub fn parse(text: &str) -> Query {
        let t = text.trim();
        let digits: String = t.chars().filter(|c| !c.is_whitespace()).collect();
        if digits.len() == 12 && digits.chars().all(|c| c.is_ascii_digit()) {
            return Query::NewRegistrationNo(digits);
        }
        let compact = digits.to_ascii_uppercase();
        let looks_like_company_no = compact
            .split_once('-')
            .map(|(n, check)| {
                n.chars().all(|c| c.is_ascii_digit())
                    && !n.is_empty()
                    && check.len() == 1
                    && check.chars().all(|c| c.is_ascii_alphabetic())
            })
            .unwrap_or(false);
        if looks_like_company_no {
            Query::CompanyNo(compact)
        } else {
            Query::Name(t.to_string())
        }
    }

    /// (AutomationId, text) pairs to type into Search Company.
    fn search_inputs(&self) -> Vec<(&'static str, String)> {
        match self {
            Query::CompanyNo(no) => {
                let (n, check) = no.split_once('-').unwrap_or((no.as_str(), ""));
                vec![
                    ("txtBusRegisterNo0", n.to_string()),
                    ("txtBusRegisterNo1", check.to_string()),
                ]
            }
            Query::NewRegistrationNo(no) => vec![("txtNewBusRegisterNumber", no.clone())],
            Query::Name(name) => vec![("txtName", name.clone())],
        }
    }

    /// Whether a result row (header → value) is this company.
    fn matches(&self, row: &BTreeMap<String, String>) -> bool {
        let norm = |s: &str| {
            s.chars()
                .filter(|c| c.is_ascii_alphanumeric())
                .collect::<String>()
                .to_ascii_uppercase()
        };
        let col = |name: &str| row.get(name).map(String::as_str).unwrap_or("");
        match self {
            Query::CompanyNo(no) => norm(col("Company No")) == norm(no),
            Query::NewRegistrationNo(no) => norm(col("New Register No")) == norm(no),
            Query::Name(name) => col("Company Name")
                .to_uppercase()
                .contains(&name.to_uppercase()),
        }
    }
}

struct Session<'a> {
    cfg: &'a WorkerConfig,
    automation: &'a IUIAutomation,
    inspector: Inspector,
    steps: Vec<Step>,
    started: Instant,
    status_filter: String,
}

struct WindowRead {
    fields: BTreeMap<String, Field>,
    texts: Vec<String>,
    nodes: Vec<crate::uia::UiaNode>,
}

fn handle(w: &TopLevelWindow) -> HWND {
    hwnd_from_usize(w.handle)
}

fn is_control_name(id: &str) -> bool {
    !id.is_empty() && !id.chars().all(|c| c.is_ascii_digit())
}

impl Session<'_> {
    fn mark(&mut self, step: &str) {
        self.steps.push(Step {
            step: step.to_string(),
            ms: self.started.elapsed().as_millis(),
        });
    }

    fn fail(&self, step: &str, reason: impl Into<String>) -> LookupError {
        LookupError::Failed {
            step: step.to_string(),
            reason: reason.into(),
        }
    }

    fn act(&self, w: &TopLevelWindow, request: Request, step: &str) -> Result<(), LookupError> {
        actions::perform(self.automation, handle(w), request).map_err(|e| self.fail(step, e))
    }

    /// The first of `titles` to appear (View can open different windows for one tab).
    fn any_window(&self, titles: &[&str], step: &str) -> Result<TopLevelWindow, LookupError> {
        comsec::wait_window(self.cfg, &titles.join("\" or \""), WINDOW_TIMEOUT, || {
            titles.iter().find_map(|t| comsec::find_window(self.cfg, t))
        })
        .map_err(|e| self.fail(step, e))
    }

    fn window(&self, title: &str, step: &str) -> Result<TopLevelWindow, LookupError> {
        comsec::wait_window(self.cfg, title, WINDOW_TIMEOUT, || {
            comsec::find_window(self.cfg, title)
        })
        .map_err(|e| self.fail(step, e))
    }

    /// Reads every named field and text of a window (the tab in front, for UIA).
    fn read(&self, w: &TopLevelWindow) -> Result<WindowRead, String> {
        let tree = self.inspector.inspect(handle(w), &Default::default())?;
        let children = win32::child_windows(handle(w), true, 500);
        let analysis = analyze(Some(&tree), &children, &w.class_name);
        let mut fields = BTreeMap::new();
        for f in analysis.readable_fields {
            if !is_control_name(&f.automation_id) || fields.contains_key(&f.automation_id) {
                continue;
            }
            let in_use = f.sources.get("msaa_checked").map(|c| c == "yes");
            fields.insert(
                f.automation_id.clone(),
                Field {
                    value: f.value,
                    in_use,
                },
            );
        }
        // UIA names plus Win32 control text: a status bar's text may only be in the latter.
        let texts = tree
            .nodes
            .iter()
            .map(|n| n.name.trim().to_string())
            .chain(children.iter().filter_map(|c| c.text.clone()))
            .filter(|t| !t.is_empty())
            .collect();
        Ok(WindowRead {
            fields,
            texts,
            nodes: tree.nodes,
        })
    }

    /// Reads until `ready` holds (controls on a newly shown tab take a moment to appear).
    fn read_when(
        &self,
        w: &TopLevelWindow,
        step: &str,
        ready: impl Fn(&WindowRead) -> bool,
    ) -> Result<WindowRead, LookupError> {
        let start = Instant::now();
        loop {
            sleep(SETTLE);
            let read = self.read(w).map_err(|e| self.fail(step, e))?;
            if ready(&read) || start.elapsed() >= WINDOW_TIMEOUT {
                return Ok(read);
            }
        }
    }

    fn ensure_no_unexpected(&self, step: &str) -> Result<(), LookupError> {
        match comsec::detect(self.cfg) {
            ComSecState::UnexpectedWindow { title, text, .. } if comsec::is_server_error(&title, &text) => {
                let text = comsec::dismiss_server_error(self.cfg, self.automation).unwrap_or_else(|| text.join(" "));
                Err(LookupError::ServerUnreachable {
                    reason: comsec::LoginError::ServerUnreachable(text).to_string(),
                })
            }
            ComSecState::UnexpectedWindow { title, text, .. } => Err(self.fail(
                step,
                format!("ComSec showed \"{title}\": {}", text.join(" | ")),
            )),
            ComSecState::NotResponding { title, .. } => {
                Err(self.fail(step, format!("\"{title}\" is not responding")))
            }
            _ => Ok(()),
        }
    }

    /// Best-effort tidy-up after a failure: Cancel whatever lookup windows are open,
    /// innermost first. Never touches an unexpected window.
    fn close_lookup_windows(&self) {
        if matches!(
            comsec::detect(self.cfg),
            ComSecState::UnexpectedWindow { .. }
        ) {
            return;
        }
        for (title, request) in [
            ("Director", Request::PressNamed { name: "Cancel" }),
            ("Secretary", Request::PressNamed { name: "Cancel" }),
            ("Initial Member Info", Request::PressNamed { name: "Cancel" }),
            (CORPORATE_MEMBER_WINDOW, Request::PressNamed { name: "Cancel" }),
            ("Edit Company", Request::PressId { id: "btnCancel" }),
            ("Search Company", Request::PressId { id: "btnCancel" }),
        ] {
            if let Some(w) = comsec::find_window(self.cfg, title)
                && actions::perform(self.automation, handle(&w), request).is_ok()
            {
                let _ = comsec::wait_closed(self.cfg, title, Duration::from_secs(10));
            }
        }
    }
}

/// Sets Search Company's Company Status filter to "-All-" so inactive companies are found.
///
/// The filter is a lookup that takes no typing: the worker opens its list with the
/// editor's own button and chooses "-All-", first with a click posted to the item, then
/// (if the filter still does not read "-All-") by highlighting and invoking it, on the
/// list as it is or reopened. The filter is read back after each attempt, and the list
/// is closed at the end if it is still open. If both attempts fail, the search runs with
/// the filter as it is, and a warning records each attempt with the UIA details of the
/// editor and its list, so the method can be fixed.
///
/// On the AI PC (worker 0.5.3) the posted click chose "-All-" both with
/// ComSec just started and already running; highlight + invoke left the list open.
fn widen_status_filter(
    s: &mut Session,
    search: &TopLevelWindow,
    warnings: &mut Vec<String>,
) -> Result<(), LookupError> {
    let filter = |s: &Session| -> Result<(String, Vec<crate::uia::UiaNode>), LookupError> {
        let read = s.read(search).map_err(|e| s.fail("status filter", e))?;
        let value = read
            .fields
            .get(STATUS_FILTER)
            .map(|f| f.value.clone())
            .unwrap_or_default();
        Ok((value, read.nodes))
    };
    let (mut now, nodes) = filter(s)?;
    let Some(rect) = nodes
        .iter()
        .find(|n| n.automation_id == STATUS_FILTER)
        .and_then(|n| n.rect)
    else {
        s.status_filter = now;
        warnings.push(format!("{STATUS_FILTER} not found; searched with the default status filter"));
        return Ok(());
    };
    let mut attempts = Vec::new();
    // The posted click first: on the AI PC it chose "-All-" every time, while highlight +
    // invoke left the list open (worker 0.5.3).
    for click in [true, false] {
        if now == ALL_STATUSES {
            break;
        }
        let outcome = pick_from_list(s, search, &rect, click);
        sleep(SETTLE);
        now = filter(s)?.0;
        let how = if click { "posted click" } else { "highlight + invoke" };
        attempts.push(match outcome {
            Ok(()) => format!("{how}: filter reads \"{now}\""),
            Err(e) => format!("{how}: {e}; filter reads \"{now}\""),
        });
    }
    if comsec::dropdown_popup(search.pid, &rect).is_some() {
        let closed = s.act(search, Request::CloseList { id: "cbCompanyStatus" }, "status filter");
        sleep(SETTLE);
        if let Some(popup) = comsec::dropdown_popup(search.pid, &rect) {
            return Err(s.fail(
                "status filter",
                format!(
                    "the Company Status list stayed open (window {}); press Esc in ComSec and Cancel Search Company. Attempts: {}. Closing: {}",
                    popup.hwnd,
                    attempts.join("; "),
                    closed.err().map(|e| e.to_string()).unwrap_or_default()
                ),
            ));
        }
        now = filter(s)?.0;
    }
    s.ensure_no_unexpected("status filter")?;
    s.status_filter = now.clone();
    if now == ALL_STATUSES {
        s.mark(&format!("status filter widened ({})", attempts.join("; ")));
        return Ok(());
    }
    let (_, nodes) = filter(s)?;
    let warning = format!(
        "Could not set Search Company's Company Status filter to \"{ALL_STATUSES}\", so only \"{now}\" companies were searched. Attempts: {}. Control: {}",
        attempts.join("; "),
        describe_control(&nodes, STATUS_FILTER).join(" | ")
    );
    // Also on the console: a not-found or ambiguous result carries no warnings.
    eprintln!("warning: {warning}");
    warnings.push(warning);
    Ok(())
}

/// Chooses "-All-" in the Company Status list, opening the list first unless it is
/// already open (see `widen_status_filter`). Leaves the list as it is on failure; the
/// error includes the list's UIA details.
fn pick_from_list(
    s: &Session,
    search: &TopLevelWindow,
    editor: &crate::win32::Rect,
    click: bool,
) -> Result<(), String> {
    let popup = match comsec::dropdown_popup(search.pid, editor) {
        Some(p) => p,
        None => {
            s.act(search, Request::OpenList { id: "cbCompanyStatus" }, "status filter")
                .map_err(|e| e.to_string())?;
            let start = Instant::now();
            loop {
                if let Some(p) = comsec::dropdown_popup(search.pid, editor) {
                    break p;
                }
                if start.elapsed() > Duration::from_secs(5) {
                    return Err("the list did not open".into());
                }
                sleep(Duration::from_millis(250));
            }
        }
    };
    s.act(
        search,
        Request::ChooseListItem {
            id: "cbCompanyStatus",
            item: "-All-",
            click,
        },
        "status filter",
    )
    .map_err(|e| {
        let list = s
            .inspector
            .inspect(handle(&popup), &Default::default())
            .map(|t| describe_nodes(&t.nodes))
            .unwrap_or_default();
        format!("{e}; list: {}", list.join(" | "))
    })
}

/// The UIA details of one control and its children (type, name, patterns, value), for
/// warnings that help fix how the worker uses it. Control details only, no record data.
fn describe_control(nodes: &[crate::uia::UiaNode], automation_id: &str) -> Vec<String> {
    let Some(control) = nodes.iter().find(|n| n.automation_id == automation_id) else {
        return vec![format!("{automation_id} not found")];
    };
    describe_nodes(
        nodes
            .iter()
            .filter(|n| n.id == control.id || n.parent == Some(control.id)),
    )
}

/// One line per UIA element: type, name, AutomationId, class, patterns, value, MSAA
/// default action (at most 30 elements).
fn describe_nodes<'a>(nodes: impl IntoIterator<Item = &'a crate::uia::UiaNode>) -> Vec<String> {
    nodes
        .into_iter()
        .take(30)
        .map(|n| {
            let value = n
                .value
                .as_ref()
                .map(|v| format!(" value=\"{}\"", v.value))
                .unwrap_or_default();
            let action = n
                .legacy
                .as_ref()
                .map(|l| format!(" action=\"{}\"", l.default_action))
                .unwrap_or_default();
            format!(
                "{} \"{}\" id={} class={} patterns={:?}{value}{action}",
                n.control_type, n.name, n.automation_id, n.class_name, n.patterns
            )
        })
        .collect()
}

/// Text like "3 Record(s) Found" in a window's status bar.
/// Text like "5 Record(s) Found." in Search Company's status bar (with or without the
/// full stop the real ComSec shows).
fn record_count(texts: &[String]) -> Option<usize> {
    texts.iter().find_map(|t| {
        let (before, _) = t.split_once("Record(s) Found")?;
        before.split_whitespace().last()?.parse().ok()
    })
}

pub fn lookup(
    cfg: &WorkerConfig,
    automation: &IUIAutomation,
    query: Query,
    details: bool,
    members: bool,
) -> Result<LookupResult, LookupError> {
    let login = comsec::ensure_logged_in(cfg, automation).map_err(|e| match e {
        e @ comsec::LoginError::ServerUnreachable(_) => LookupError::ServerUnreachable {
            reason: e.to_string(),
        },
        comsec::LoginError::Failed(reason) => LookupError::Failed {
            step: "login".into(),
            reason,
        },
    })?;

    // Someone (or an interrupted run) is in the middle of a lookup: do not take over.
    let (_, windows) = comsec::comsec_windows(cfg);
    if let Some(w) = windows
        .iter()
        .find(|w| LOOKUP_WINDOWS.contains(&w.title.as_str()))
    {
        return Err(LookupError::Busy {
            reason: format!(
                "\"{}\" is already open in ComSec; a person may be using it",
                w.title
            ),
        });
    }

    let limits = Limits {
        max_depth: 30,
        max_nodes: 4000,
        max_children: 400,
        grid_rows: 0,
        grid_cols: 0,
        max_text: 4000,
    };
    let inspector =
        Inspector::new(false, limits, 2000, 10000).map_err(|e| LookupError::Failed {
            step: "start".into(),
            reason: e.to_string(),
        })?;
    let mut s = Session {
        cfg,
        automation,
        inspector,
        steps: Vec::new(),
        started: Instant::now(),
        status_filter: String::new(),
    };
    let mut warnings = Vec::new();

    let result = run(&mut s, &query, details, members, &mut warnings);
    match result {
        Ok((company_info, address, directors, secretaries, members)) => {
            let company = summary(&company_info, &address);
            Ok(LookupResult {
                query,
                login,
                status_filter: s.status_filter,
                company,
                company_info,
                address,
                directors,
                secretaries,
                members,
                warnings,
                steps: s.steps,
            })
        }
        Err(e) => {
            s.close_lookup_windows();
            Err(e)
        }
    }
}

type Tabs = (
    BTreeMap<String, Field>,
    BTreeMap<String, Field>,
    Vec<Person>,
    Vec<Person>,
    Vec<Person>,
);

fn run(
    s: &mut Session,
    query: &Query,
    details: bool,
    members: bool,
    warnings: &mut Vec<String>,
) -> Result<Tabs, LookupError> {
    // 1. Open Search Company from the main window's toolbar.
    let main =
        comsec::main_window(s.cfg).ok_or_else(|| s.fail("open search", "main window not found"))?;
    s.act(
        &main,
        Request::PressNamed {
            name: "Search Company",
        },
        "open search",
    )?;
    let search = s.window("Search Company", "open search")?;
    s.mark("search window open");

    // 2. Clear every search box, type the criteria and search.
    let before = s.read(&search).map_err(|e| s.fail("search", e))?;
    let empty = BSTR::new();
    for id in SEARCH_BOXES {
        s.act(&search, Request::SetText { id, value: &empty }, "search")?;
    }
    widen_status_filter(s, &search, warnings)?;
    for (id, text) in query.search_inputs() {
        s.act(
            &search,
            Request::SetText {
                id,
                value: &BSTR::from(text.as_str()),
            },
            "search",
        )?;
    }
    s.act(&search, Request::PressId { id: "btnSearch" }, "search")?;

    // 3. Wait for the result count, then read the results grid.
    let start = Instant::now();
    let previous = record_count(&before.texts);
    let mut last_rows: Option<Vec<Vec<String>>> = None;
    let mut unchanged = 0;
    let (results, total): (GridTable, Option<usize>) = loop {
        sleep(SETTLE);
        s.ensure_no_unexpected("search")?;
        let read = s.read(&search).map_err(|e| s.fail("search", e))?;
        let count = record_count(&read.texts);
        let grid = grid_table(&read.nodes, "dgCompanies").unwrap_or(GridTable {
            headers: vec![],
            rows: vec![],
        });
        if last_rows.as_ref() == Some(&grid.rows) {
            unchanged += 1;
        } else {
            unchanged = 0;
            last_rows = Some(grid.rows.clone());
        }
        let fresh = count != previous || start.elapsed() > Duration::from_secs(3);
        // Normal case: the count matches the rows read. A long result list may expose
        // fewer rows than the count (virtualized grid); accept once it stops changing.
        // Without any count, accept rows that have stayed the same for ~2.5 s.
        let settled = match count {
            Some(c) => fresh && (c == grid.rows.len() || (c > grid.rows.len() && unchanged >= 2)),
            None => start.elapsed() > Duration::from_secs(4) && unchanged >= 3,
        };
        if settled {
            break (grid, count);
        }
        if start.elapsed() >= SEARCH_TIMEOUT {
            return Err(s.fail(
                "search",
                format!("no result count after {} s", SEARCH_TIMEOUT.as_secs()),
            ));
        }
    };
    s.mark("search done");

    let records: Vec<BTreeMap<String, String>> =
        (0..results.rows.len()).map(|i| results.record(i)).collect();
    if total.is_some_and(|t| t > records.len()) {
        warnings.push(format!(
            "Search Company reports {} results but only {} rows could be read",
            total.unwrap_or(0),
            records.len()
        ));
    }
    match total.unwrap_or(records.len()).max(records.len()) {
        0 => {
            return Err(LookupError::NotFound {
                query: query.clone(),
                note: if s.status_filter == ALL_STATUSES {
                    "Search Company found nothing with any company status; the name or number may be spelled differently in ComSec".into()
                } else {
                    format!(
                        "Search Company found nothing with its Company Status filter \"{}\" (it could not be widened); the company may have another status or the details may differ",
                        s.status_filter
                    )
                },
            });
        }
        1 if records.len() == 1 => {}
        1 => {
            return Err(s.fail(
                "search",
                "Search Company reports 1 result but its row could not be read",
            ));
        }
        _ => {
            return Err(LookupError::Ambiguous {
                query: query.clone(),
                candidates: records,
            });
        }
    }
    if !query.matches(&records[0]) {
        return Err(s.fail(
            "search",
            format!("the only result does not match the query: {:?}", records[0]),
        ));
    }
    let found = records[0].clone();

    // 4. Select. In ComSec this closes Search Company and makes the company current
    //    (main title "Superior ComSec - <name>"); Edit Company is then opened from the
    //    side panel's "Company Info". If Select opens Edit Company itself, use that.
    s.act(
        &search,
        Request::PressId { id: "btnSelect" },
        "open company",
    )?;
    let expected_name = found.get("Company Name").cloned().unwrap_or_default();
    let current_title = format!("{} - {}", s.cfg.main_window_title_prefix, expected_name);
    let opened = comsec::wait_window(s.cfg, "the selected company", WINDOW_TIMEOUT, || {
        comsec::find_window(s.cfg, "Edit Company").or_else(|| {
            comsec::main_window(s.cfg).filter(|m| {
                m.title.trim().eq_ignore_ascii_case(current_title.trim())
                    && comsec::find_window(s.cfg, "Search Company").is_none()
            })
        })
    })
    .map_err(|e| s.fail("open company", e))?;
    let edit = if opened.title == "Edit Company" {
        opened
    } else {
        s.act(
            &opened,
            Request::PressNamed {
                name: "Company Info",
            },
            "open company",
        )?;
        s.window("Edit Company", "open company")?
    };
    s.mark("edit company open");

    // 5a. Company Info (the tab in front when Edit Company opens). Confirm the identity.
    let info = s.read_when(&edit, "company info", |r| r.fields.contains_key("txtName"))?;
    let company_no = format!(
        "{}-{}",
        info.fields
            .get("txtBusRegisterNo0")
            .map(|f| f.value.as_str())
            .unwrap_or(""),
        info.fields
            .get("txtBusRegisterNo1")
            .map(|f| f.value.as_str())
            .unwrap_or("")
    );
    let norm = |s: &str| {
        s.chars()
            .filter(|c| c.is_ascii_alphanumeric())
            .collect::<String>()
            .to_ascii_uppercase()
    };
    if norm(&company_no) != norm(found.get("Company No").map(String::as_str).unwrap_or("")) {
        return Err(s.fail(
            "company info",
            format!(
                "Edit Company shows company no {company_no}, but the search result was {:?}",
                found.get("Company No")
            ),
        ));
    }
    s.mark("company info read");

    // 5b. Address tab (Registered Address is the sub-tab in front).
    s.act(&edit, Request::SelectTab { name: "Address" }, "address")?;
    let address = s.read_when(&edit, "address", |r| r.fields.contains_key("txtRegAddress"))?;
    if !address.fields.contains_key("txtRegAddress") {
        warnings.push("Address tab: registered address field not found".into());
    }
    s.mark("address read");

    // 5c/5d. Directors and secretaries.
    let directors = people(
        s,
        &edit,
        "Director",
        "dgDirectors",
        "Director Name",
        &["Director"],
        details,
        warnings,
    )?;
    s.mark("directors read");
    let secretaries = people(
        s,
        &edit,
        "Secretary",
        "dgSecretarys",
        "Secretary Name",
        &["Secretary"],
        details,
        warnings,
    )?;
    s.mark("secretaries read");

    // 5e. Members (for BO letters): every row opened, as each is a separate share event.
    let members = if members {
        let read = people(
            s,
            &edit,
            "Member",
            "gridControlMember",
            "Name",
            &["Initial Member Info", CORPORATE_MEMBER_WINDOW],
            true,
            warnings,
        )?;
        s.mark("members read");
        read
    } else {
        Vec::new()
    };

    // 6. Close Edit Company (and Search Company if it stayed open) with Cancel.
    s.act(&edit, Request::PressId { id: "btnCancel" }, "close")?;
    comsec::wait_closed(s.cfg, "Edit Company", WINDOW_TIMEOUT).map_err(|e| s.fail("close", e))?;
    if let Some(search) = comsec::find_window(s.cfg, "Search Company") {
        s.act(&search, Request::PressId { id: "btnCancel" }, "close")?;
        comsec::wait_closed(s.cfg, "Search Company", WINDOW_TIMEOUT)
            .map_err(|e| s.fail("close", e))?;
    }
    s.ensure_no_unexpected("close")?;
    s.mark("closed");

    Ok((info.fields, address.fields, directors, secretaries, members))
}

/// Reads one person tab: the grid, then (with `details`) each row's detail window.
#[allow(clippy::too_many_arguments)]
fn people(
    s: &mut Session,
    edit: &TopLevelWindow,
    tab: &'static str,
    grid_id: &'static str,
    name_column: &str,
    window_titles: &'static [&'static str],
    details: bool,
    warnings: &mut Vec<String>,
) -> Result<Vec<Person>, LookupError> {
    let step = tab.to_lowercase();
    s.act(edit, Request::SelectTab { name: tab }, &step)?;
    let read = s.read_when(edit, &step, |r| grid_table(&r.nodes, grid_id).is_some())?;
    let Some(grid) = grid_table(&read.nodes, grid_id) else {
        warnings.push(format!("{tab} tab: grid {grid_id} not found"));
        return Ok(Vec::new());
    };
    let mut people: Vec<Person> = (0..grid.rows.len())
        .map(|i| Person {
            listed: grid.record(i),
            details: None,
            error: None,
            detail_window: None,
        })
        .collect();
    if !details {
        return Ok(people);
    }

    for (i, person) in people.iter_mut().enumerate() {
        let listed_name = person.listed.get(name_column).cloned().unwrap_or_default();
        if let Err(e) = s.act(edit, Request::FocusRow { grid_id, row: i }, &step) {
            person.error = Some(e.to_string());
            warnings.push(format!(
                "{tab} {}: could not select the row; details not read",
                i + 1
            ));
            break;
        }
        sleep(SETTLE);
        s.act(edit, Request::PressNamed { name: "View" }, &step)?;
        let window = s.any_window(window_titles, &step)?;
        let usual = window.title == window_titles[0];
        // The usual window is ready when its name field is; another one (whose fields are
        // not mapped yet) when it shows a few fields.
        let detail = s.read_when(&window, &step, |r| {
            r.fields.contains_key("txtName") || (!usual && r.fields.len() >= 8)
        })?;
        s.act(&window, Request::PressNamed { name: "Cancel" }, &step)?;
        comsec::wait_closed(s.cfg, &window.title, WINDOW_TIMEOUT).map_err(|e| s.fail(&step, e))?;

        // Only keep details from the window if it is the person (or company) on this row.
        let shown = detail
            .fields
            .get("txtName")
            .map(|f| f.value.trim().to_string())
            .unwrap_or_default();
        let listed = listed_name.trim();
        let matches = shown.eq_ignore_ascii_case(listed)
            || (!usual && detail.fields.values().any(|f| f.value.trim().eq_ignore_ascii_case(listed)));
        if matches {
            person.details = Some(detail.fields);
            if !usual {
                person.detail_window = Some(window.title.clone());
            }
        } else if !usual {
            // Its fields are not mapped yet: keep the row, skip its details, go on.
            person.error = Some(format!(
                "\"{}\" did not show \"{listed}\"; details not kept",
                window.title
            ));
            warnings.push(format!("{tab} {}: details not kept ({})", i + 1, window.title));
        } else {
            person.error = Some(format!(
                "View opened \"{shown}\", not row {} (\"{listed_name}\"); details discarded",
                i + 1
            ));
            warnings.push(format!(
                "{tab}: selecting rows does not work as expected; stopped reading details"
            ));
            break;
        }
    }
    Ok(people)
}

fn summary(
    info: &BTreeMap<String, Field>,
    address: &BTreeMap<String, Field>,
) -> BTreeMap<&'static str, String> {
    let get = |m: &BTreeMap<String, Field>, id: &str| {
        m.get(id).map(|f| f.value.clone()).unwrap_or_default()
    };
    let joined = |a: String, b: String| if b.is_empty() { a } else { format!("{a}-{b}") };
    let mut out = BTreeMap::new();
    out.insert("name", get(info, "txtName"));
    out.insert("status", get(info, "cbCompanyStatus"));
    out.insert(
        "company_no",
        joined(
            get(info, "txtBusRegisterNo0"),
            get(info, "txtBusRegisterNo1"),
        ),
    );
    out.insert("new_registration_no", get(info, "txtNewBusRegisterNumber"));
    out.insert("former_name", get(info, "txtExCompanyName"));
    out.insert("reference_no", get(info, "txtReferenceNo"));
    out.insert("date_of_incorporation", get(info, "dtDateIncorporate"));
    out.insert("email", get(info, "txtEmail"));
    out.insert(
        "tel",
        joined(get(info, "txtTelNo0"), get(info, "txtTelNo1")),
    );
    out.insert("registered_address", get(address, "txtRegAddress"));
    out.insert("registered_postcode", get(address, "txtRegPostCode"));
    out.insert("registered_town", get(address, "txtRegTown"));
    out.insert("registered_state", get(address, "cbRegState"));
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn query_kinds() {
        assert!(matches!(Query::parse("123456-X"), Query::CompanyNo(n) if n == "123456-X"));
        assert!(matches!(Query::parse(" 123456 - x "), Query::CompanyNo(n) if n == "123456-X"));
        assert!(matches!(
            Query::parse("202001012345"),
            Query::NewRegistrationNo(_)
        ));
        assert!(matches!(
            Query::parse("Contoh Test Sdn Bhd"),
            Query::Name(_)
        ));
        assert!(matches!(Query::parse("12-34"), Query::Name(_)));
    }

    #[test]
    fn result_matching() {
        let row: BTreeMap<String, String> = [
            ("Company Name", "CONTOH TEST SDN. BHD."),
            ("Company No", "123456-X"),
            ("New Register No", "202001012345"),
        ]
        .into_iter()
        .map(|(k, v)| (k.to_string(), v.to_string()))
        .collect();
        assert!(Query::parse("123456-x").matches(&row));
        assert!(!Query::parse("123457-X").matches(&row));
        assert!(Query::parse("202001012345").matches(&row));
        assert!(Query::parse("contoh test").matches(&row));
    }

    #[test]
    fn status_bar_count() {
        assert_eq!(record_count(&["1 Record(s) Found".to_string()]), Some(1));
        assert_eq!(record_count(&["5 Record(s) Found.".to_string()]), Some(5));
        assert_eq!(
            record_count(&["Total 12 Record(s) Found.".to_string()]),
            Some(12)
        );
        assert_eq!(record_count(&["Other".to_string()]), None);
    }
}
