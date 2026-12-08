//! Reads ComSec's report listings: Master Listing (REMINDERS.md §8, D-021) and Personal Listing (Active) (every director, member and secretary of every
//! company; D-022). Controls in FIELD_MAP.md.
//!
//! Both are exported through their Preview to an XLS file (Preview → the toolbar's Export
//! Document… → XLS File → OK → Save As → No), which takes seconds
//! instead of paging the grid for minutes. If any export step fails, or the export lacks
//! a column the backend imports, the grid is paged as before.
//!
//! Flow:
//!   1. Make sure the assistant is logged in and nothing else is open.
//!   2. Report → Master Listing (closing an open one first, so its filters are the
//!      defaults); check Company Status is "Active"; Search; read "N record(s) found."
//!   3. The grid shows about 6 rows and 12 columns at a time, and exposes only those. For
//!      each set of columns (Page Right), go to the top (Page Up) and read every page
//!      (Page Down) until rows 0 … N-1 have all been seen. Cells are named
//!      "<column> row <n>" with the absolute row number, so nothing is missed or doubled.
//!   4. Close Master Listing; check every row was read.
//!
//! The Preview's CSV export was tried first (worker 0.6.0–0.6.4) but its DevExpress
//! menus could not be driven: the export submenu only opens on a real hover. Every input
//! goes through `actions::perform`; nothing is saved or changed.

use std::collections::{BTreeMap, BTreeSet};
use std::fs;
use std::path::{Path, PathBuf};
use std::thread::sleep;
use std::time::{Duration, Instant};

use calamine::{Data, Reader, Xls, open_workbook};
use serde::Serialize;
use windows::Win32::Foundation::HWND;
use windows::Win32::UI::Accessibility::IUIAutomation;

use crate::actions::{self, Request};
use crate::analysis::analyze;
use crate::comsec::{self, LoginOutcome};
use crate::config::WorkerConfig;
use crate::uia::{Inspector, Limits, find_by_automation_id};
use crate::win32::{self, TopLevelWindow, hwnd_from_usize};

/// One of ComSec's report listings, opened from the Report menu inside the main window.
#[derive(Debug, Clone, Copy)]
pub struct Report {
    pub name: &'static str,
    menu: &'static str,
    /// What the main window's title shows while the report is open.
    title_tag: &'static str,
    /// How long Search may take.
    search_timeout: Duration,
    /// The column every data row has (finds the header row of an export).
    key_column: &'static str,
    /// Read through the Preview's XLS export (falling back to paging the grid).
    export: bool,
    /// Columns the backend imports: an export without any of them is not used.
    required_columns: &'static [&'static str],
    /// Columns the grid shows as "Jun-2025" but the export gives as a date.
    month_year_columns: &'static [&'static str],
}

pub const MASTER_LISTING: Report = Report {
    name: "Master Listing",
    menu: "Report/Master Listing",
    title_tag: "[Master Listing]",
    search_timeout: Duration::from_secs(60),
    key_column: "Company Name",
    export: true,
    required_columns: &[
        "Ref No",
        "Company Name",
        "Register No",
        "New Register No",
        "Y/E",
        "Date Incorporate",
        "Email",
        "Secretary Name",
        "Registered Address",
        "Tel Number",
        "HP Number",
    ],
    month_year_columns: &["Y/E"],
};

/// Every current director, alternate director, member and secretary of every company, one
/// row per person per company (with Merge Row unticked). Its Search takes 2–3 minutes on the
/// AI PC.
pub const PERSONAL_LISTING: Report = Report {
    name: "Personal Listing (Active)",
    menu: "Report/Personal Listing (Active)",
    title_tag: "[Personal Listing (Active)]",
    search_timeout: Duration::from_secs(600),
    key_column: "Person Name",
    export: true,
    required_columns: &[
        "Person Name",
        "ID Type",
        "Identification Number",
        "Nationality",
        "Company Name",
        "(C) Company No",
        "(C) New Registration No",
        "Director",
        "Alt Dir",
        "Director Email",
        "Member",
        "Member Email",
        "Secretary",
        "Secretary Email",
    ],
    month_year_columns: &[],
};

const REPORTS: &[Report] = &[MASTER_LISTING, PERSONAL_LISTING];
const STATUS_FILTER: &str = "cbCompanyStatus";
const MERGE_ROW: &str = "chkMergeRow";
const GRID: &str = "gridControl1";
const EXPECTED_STATUS: &str = "Active";
/// Windows that mean someone (or an interrupted run) is in the middle of something.
const BUSY_WINDOWS: &[&str] = &[
    "Confirm Save As",
    "Preview",
    "XLS Export Options",
    "Save As",
    "Export",
    "Search Company",
    "Edit Company",
    "Director",
    "Secretary",
    "Initial Member Info",
    "Allotment Info (for Company)",
];
const SHORT: Duration = Duration::from_secs(30);
const POLL: Duration = Duration::from_millis(700);
/// After a scroll button press, before reading the grid again.
const SCROLL_SETTLE: Duration = Duration::from_millis(350);
/// Upper bounds, so a grid that stops scrolling cannot loop forever.
const MAX_PAGES: usize = 400;
const MAX_COLUMN_SETS: usize = 8;

#[derive(Debug, Serialize)]
pub struct ListingResult {
    pub login: LoginOutcome,
    pub report: &'static str,
    /// The report's record count ("N record(s) found.", "Total record(s) : N"), when read.
    pub record_count: Option<usize>,
    pub status_filter: String,
    pub columns: Vec<String>,
    /// One map (column header → value) per company, in listing order.
    pub rows: Vec<BTreeMap<String, String>>,
    pub warnings: Vec<String>,
    pub steps: Vec<Step>,
}

#[derive(Debug, Serialize)]
pub struct Step {
    pub step: String,
    pub ms: u128,
}

#[derive(Debug, Serialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum ListingError {
    Busy { reason: String },
    /// ComSec cannot reach its database server (the ComSec server PC is off): retry later.
    ServerUnreachable { reason: String },
    Failed { step: String, reason: String },
}

impl std::fmt::Display for ListingError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            ListingError::Busy { reason } => write!(f, "ComSec is busy: {reason}"),
            ListingError::ServerUnreachable { reason } => f.write_str(reason),
            ListingError::Failed { step, reason } => write!(f, "{step}: {reason}"),
        }
    }
}

struct Session<'a> {
    cfg: &'a WorkerConfig,
    automation: &'a IUIAutomation,
    inspector: Inspector,
    steps: Vec<Step>,
    started: Instant,
    /// Warnings found on the way (e.g. the export failed and the grid was paged instead).
    notes: Vec<String>,
    /// Fail when the export fails, instead of paging the grid.
    export_only: bool,
}

/// Cells read from the grid: row number → column → value.
type Cells = BTreeMap<usize, BTreeMap<String, String>>;

impl Session<'_> {
    fn mark(&mut self, step: &str) {
        self.steps.push(Step {
            step: step.into(),
            ms: self.started.elapsed().as_millis(),
        });
    }

    fn fail(step: &str, reason: impl Into<String>) -> ListingError {
        ListingError::Failed {
            step: step.into(),
            reason: reason.into(),
        }
    }

    fn act(&self, w: &TopLevelWindow, request: Request, step: &str) -> Result<(), ListingError> {
        actions::perform(self.automation, hwnd_from_usize(w.handle), request)
            .map_err(|e| Self::fail(step, e))
    }

    /// The main window once its title does (or does not) show the report.
    fn main_with_listing(
        &self,
        report: &Report,
        open: bool,
        timeout: Duration,
        step: &str,
    ) -> Result<TopLevelWindow, ListingError> {
        comsec::wait_window(self.cfg, report.name, timeout, || {
            comsec::main_window(self.cfg).filter(|m| m.title.contains(report.title_tag) == open)
        })
        .map_err(|e| Self::fail(step, e))
    }

    /// Field values (by AutomationId) and all texts (UIA names, values, Win32 text).
    fn read(
        &self,
        w: &TopLevelWindow,
    ) -> Result<(BTreeMap<String, String>, Vec<String>), String> {
        let hwnd = hwnd_from_usize(w.handle);
        let tree = self.inspector.inspect(hwnd, &Default::default())?;
        let children = win32::child_windows(hwnd, true, 500);
        let analysis = analyze(Some(&tree), &children, &w.class_name);
        let fields = analysis
            .readable_fields
            .into_iter()
            .filter(|f| !f.automation_id.is_empty())
            .map(|f| (f.automation_id, f.value))
            .collect();
        let texts = tree
            .nodes
            .iter()
            .flat_map(|n| {
                let value = n.value.as_ref().map(|v| v.value.trim().to_string());
                std::iter::once(n.name.trim().to_string()).chain(value)
            })
            .chain(children.iter().filter_map(|c| c.text.clone()))
            .filter(|t| !t.is_empty())
            .collect();
        Ok((fields, texts))
    }

    /// The grid's visible cells: (row number, column, value) for each "<column> row <n>".
    /// A caption used twice ("(H)" in Personal Listing) is named by the column header
    /// above the cell and its neighbours (`header_label`).
    fn read_grid(&self, grid: HWND) -> Result<Vec<(usize, String, String)>, String> {
        let tree = self.inspector.inspect(grid, &Default::default())?;
        let mut headers: Vec<(i32, i32, String)> = tree
            .nodes
            .iter()
            .filter(|n| n.control_type == "Header")
            .filter_map(|n| n.rect.map(|r| (r.left, r.right, n.name.trim().to_string())))
            .collect();
        headers.sort();
        let labels: Vec<(i32, i32, String)> = headers
            .iter()
            .enumerate()
            .map(|(i, (l, r, name))| {
                let left = i.checked_sub(1).map(|j| headers[j].2.as_str());
                let right = headers.get(i + 1).map(|h| h.2.as_str());
                (*l, *r, header_label(name, left, right))
            })
            .collect();
        Ok(tree
            .nodes
            .iter()
            .filter(|n| n.control_type == "DataItem")
            .filter_map(|n| {
                let (mut column, row) = grid_cell(&n.name)?;
                if DUPLICATE_CAPTIONS.contains(&column.as_str()) {
                    let x = n.rect.map(|r| (r.left + r.right) / 2)?;
                    column = labels
                        .iter()
                        .find(|(l, r, _)| *l <= x && x < *r)
                        .map(|(_, _, label)| label.clone())?;
                }
                let value = n.value.as_ref().map(|v| v.value.clone()).unwrap_or_default();
                Some((row, column, value))
            })
            .collect())
    }
}

/// Column captions a report shows more than once.
const DUPLICATE_CAPTIONS: &[&str] = &["(H)"];

/// A column's name: its caption, except that Personal Listing's two "(H)" columns (one in
/// the Director group, one in the Secretary group) are named by their neighbours.
fn header_label(caption: &str, left: Option<&str>, right: Option<&str>) -> String {
    if caption != "(H)" {
        return caption.to_string();
    }
    match (left, right) {
        (_, Some("Director")) | (Some("(C) Email"), _) => "Director (H)".into(),
        (_, Some("Secretary")) | (Some("Member Email"), _) => "Secretary (H)".into(),
        _ => caption.to_string(),
    }
}

/// "Company Name row 19" → ("Company Name", 19).
fn grid_cell(name: &str) -> Option<(String, usize)> {
    let (column, row) = name.rsplit_once(" row ")?;
    Some((column.trim().to_string(), row.trim().parse().ok()?))
}

/// Reads the Master Listing (Company Status Active) and returns its rows.
pub fn export_master_listing(
    cfg: &WorkerConfig,
    automation: &IUIAutomation,
) -> Result<ListingResult, ListingError> {
    read_report(cfg, automation, &MASTER_LISTING, false)
}

/// The listings the worker reads (for jobs and the menu).
pub fn report(kind: &str) -> Option<&'static Report> {
    match kind {
        "comsec.master_listing" => Some(&MASTER_LISTING),
        "comsec.personal_listing" => Some(&PERSONAL_LISTING),
        _ => None,
    }
}

/// Reads a report listing and returns its rows (one map per row).
/// With `export_only`, a failed export ends the job with its error instead of paging the
/// grid (dashboard: "Test export only").
pub fn read_report(
    cfg: &WorkerConfig,
    automation: &IUIAutomation,
    report: &Report,
    export_only: bool,
) -> Result<ListingResult, ListingError> {
    let login = comsec::ensure_logged_in(cfg, automation).map_err(|e| match e {
        e @ comsec::LoginError::ServerUnreachable(_) => ListingError::ServerUnreachable {
            reason: e.to_string(),
        },
        comsec::LoginError::Failed(reason) => Session::fail("login", reason),
    })?;
    let (_, windows) = comsec::comsec_windows(cfg);
    if let Some(w) = windows
        .iter()
        .find(|w| BUSY_WINDOWS.contains(&w.title.as_str()))
    {
        return Err(ListingError::Busy {
            reason: format!(
                "\"{}\" is already open in ComSec; a person may be using it",
                w.title
            ),
        });
    }

    let limits = Limits {
        max_depth: 30,
        max_nodes: 6000,
        max_children: 400,
        grid_rows: 0,
        grid_cols: 0,
        max_text: 2000,
    };
    let inspector = Inspector::new(false, limits, 2000, 10000)
        .map_err(|e| Session::fail("start", e.to_string()))?;
    let mut s = Session {
        cfg,
        automation,
        inspector,
        steps: Vec::new(),
        started: Instant::now(),
        notes: Vec::new(),
        export_only,
    };

    let outcome = run(&mut s, report);
    // Leave ComSec as it was found: close the report even after a failure.
    if let Some(main) = comsec::main_window(cfg).filter(|m| m.title.contains(report.title_tag)) {
        let _ = s.act(&main, Request::PressId { id: "btnClose" }, "close");
        let _ = s.main_with_listing(report, false, SHORT, "close");
    }
    let (record_count, status_filter, cells) = outcome?;
    s.mark("closed");

    let mut warnings = std::mem::take(&mut s.notes);
    let expected = match record_count {
        Some(n) => n,
        None => {
            warnings.push(format!("{}'s record count could not be read; rows were not cross-checked", report.name));
            cells.len()
        }
    };
    let missing: Vec<usize> = (0..expected).filter(|i| !cells.contains_key(i)).collect();
    if !missing.is_empty() || cells.len() != expected {
        return Err(Session::fail(
            "read",
            format!(
                "read {} of {expected} rows; missing rows {:?}",
                cells.len(),
                missing.iter().take(20).collect::<Vec<_>>()
            ),
        ));
    }
    let mut columns: Vec<String> = Vec::new();
    for row in cells.values() {
        for c in row.keys() {
            if !columns.contains(c) {
                columns.push(c.clone());
            }
        }
    }
    let rows = cells
        .into_values()
        .map(|row| {
            row.into_iter()
                .map(|(k, v)| (k, v.replace("\r\n", "\n").trim().to_string()))
                .collect()
        })
        .collect();
    Ok(ListingResult {
        login,
        report: report.name,
        record_count,
        status_filter,
        columns,
        rows,
        warnings,
        steps: s.steps,
    })
}

/// Steps 2–3. Returns the record count, the status filter and the cells read.
fn run(s: &mut Session, report: &Report) -> Result<(Option<usize>, String, Cells), ListingError> {
    // 2. Open the report with its default filters (closing any report open first).
    let main =
        comsec::main_window(s.cfg).ok_or_else(|| Session::fail("open", "main window not found"))?;
    if let Some(open) = REPORTS.iter().find(|r| main.title.contains(r.title_tag)) {
        s.act(&main, Request::PressId { id: "btnClose" }, "open")?;
        s.main_with_listing(open, false, SHORT, "open")?;
    }
    let main = comsec::main_window(s.cfg)
        .ok_or_else(|| Session::fail("open", "main window not found"))?;
    s.act(&main, Request::MenuPath { path: report.menu }, "open")?;
    let main = s.main_with_listing(report, true, SHORT, "open")?;
    s.mark(&format!("{} open", report.name));

    let mut status_filter = String::new();
    if report.title_tag == MASTER_LISTING.title_tag {
        let (fields, _) =
            read_when(s, &main, "open", SHORT, |f, _| f.contains_key(STATUS_FILTER))?;
        status_filter = fields.get(STATUS_FILTER).cloned().unwrap_or_default();
        if status_filter != EXPECTED_STATUS {
            return Err(Session::fail(
                "search",
                format!("Company Status shows \"{status_filter}\", expected \"{EXPECTED_STATUS}\""),
            ));
        }
    } else {
        // One row per person per company: untick Merge Row (ticked by default).
        read_when(s, &main, "open", SHORT, |f, _| f.contains_key(MERGE_ROW))?;
        s.act(&main, Request::SetCheckBox { id: "chkMergeRow", on: false }, "open")?;
        let (fields, _) = read_when(s, &main, "open", SHORT, |f, _| {
            f.get(MERGE_ROW).is_some_and(|v| v == "off")
        })?;
        if fields.get(MERGE_ROW).map(String::as_str) != Some("off") {
            return Err(Session::fail("search", "Merge Row could not be unticked"));
        }
    }
    s.act(&main, Request::PressId { id: "btnSearch" }, "search")?;
    let count = if report.title_tag == PERSONAL_LISTING.title_tag {
        wait_search_done(s, &main, report.search_timeout)?
    } else {
        let (_, texts) =
            read_when(s, &main, "search", report.search_timeout, |_, t| record_count(t).is_some())?;
        record_count(&texts)
    };
    s.mark("search done");

    // 3a. Export through the Preview (seconds), when the report allows it.
    if report.export {
        match export(s, &main, report) {
            Ok(rows) if count.is_none_or(|n| n == rows.len()) => {
                s.mark(&format!("exported {} rows", rows.len()));
                return Ok((count, status_filter, rows.into_iter().enumerate().collect()));
            }
            Ok(rows) => {
                let why = format!("the export had {} rows but the report shows {}", rows.len(), count.unwrap_or(0));
                if s.export_only {
                    return Err(Session::fail("export", why));
                }
                s.notes.push(format!("{why}; the grid was read instead"));
            }
            Err(e) => {
                tidy_up_export(s);
                if s.export_only {
                    return Err(e);
                }
                s.notes.push(format!("the export failed ({e}); the grid was read instead"));
            }
        }
        s.mark("export not used; paging the grid");
    }
    let main = comsec::main_window(s.cfg)
        .filter(|m| m.title.contains(report.title_tag))
        .ok_or_else(|| Session::fail("read", format!("{} is no longer open", report.name)))?;

    // 3b. Page through the grid, one set of columns at a time.
    let grid = grid_hwnd(s, &main)?;
    let read = |s: &Session| s.read_grid(grid).map_err(|e| Session::fail("read", e));
    let target = count.unwrap_or(usize::MAX);
    let mut cells: Cells = BTreeMap::new();
    let mut seen_columns: BTreeSet<String> = BTreeSet::new();
    let mut pages_down = 0;
    for set in 0..MAX_COLUMN_SETS {
        // Back to the top: as many Page Ups as Page Downs (plus a couple), then check.
        if pages_down > 0 {
            for _ in 0..pages_down + 2 {
                scroll(s, &main, "Page Up")?;
            }
            sleep(SCROLL_SETTLE);
        }
        for _ in 0..MAX_PAGES {
            let visible = read(s)?;
            if visible.is_empty() || visible.iter().any(|(row, _, _)| *row == 0) {
                break;
            }
            scroll(s, &main, "Page Up")?;
            sleep(SCROLL_SETTLE);
        }
        // Down, page by page, until every row has been seen for these columns.
        pages_down = 0;
        let mut set_columns: BTreeSet<String> = BTreeSet::new();
        let mut set_rows: BTreeSet<usize> = BTreeSet::new();
        let mut last_page: Option<BTreeSet<usize>> = None;
        for _ in 0..MAX_PAGES {
            let visible = read(s)?;
            let page_rows: BTreeSet<usize> = visible.iter().map(|(r, _, _)| *r).collect();
            for (row, column, value) in visible {
                set_columns.insert(column.clone());
                set_rows.insert(row);
                cells.entry(row).or_default().insert(column, value);
            }
            if set_rows.len() >= target || last_page.as_ref() == Some(&page_rows) {
                break; // every row seen, or the grid did not move (the end)
            }
            last_page = Some(page_rows);
            scroll(s, &main, "Page Down")?;
            pages_down += 1;
            sleep(SCROLL_SETTLE);
        }
        let new_columns = set_columns.difference(&seen_columns).count();
        seen_columns.extend(set_columns);
        s.mark(&format!(
            "columns set {}: {} rows, {new_columns} new columns, {pages_down} pages",
            set + 1,
            set_rows.len()
        ));
        // More columns to the right? Look before paging through every row again.
        scroll(s, &main, "Page Right")?;
        sleep(SCROLL_SETTLE);
        let visible = read(s)?;
        if visible.iter().all(|(_, column, _)| seen_columns.contains(column)) {
            break;
        }
    }
    Ok((count, status_filter, cells))
}

/// How long the Preview may take to build its pages, and the export to write its file.
const LONG: Duration = Duration::from_secs(300);

/// Exports the report through its Preview to an XLS file in the worker's own folder (not
/// Dropbox), reads the rows, and deletes the file (it holds everyone's details).
fn export(
    s: &mut Session,
    main: &TopLevelWindow,
    report: &Report,
) -> Result<Vec<BTreeMap<String, String>>, ListingError> {
    let folder = export_folder();
    fs::create_dir_all(&folder)
        .map_err(|e| Session::fail("export", format!("{}: {e}", folder.display())))?;
    remove_old_exports(&folder);
    let file = folder.join(format!("{EXPORT_PREFIX}{}.xls", stamp()));
    let result = export_to(s, main, &file).and_then(|()| {
        read_xls(&file, report.key_column).map_err(|e| Session::fail("read export", e))
    });
    let _ = fs::remove_file(&file);
    let mut rows = result?;
    for row in &mut rows {
        for column in report.month_year_columns {
            if let Some(value) = row.get_mut(*column) {
                *value = month_year(value);
            }
        }
    }
    // Every column the backend imports must be there, or it would blank that field.
    let have: BTreeSet<&str> = rows.first().map(|r| r.keys().map(String::as_str).collect()).unwrap_or_default();
    let missing: Vec<&str> = report.required_columns.iter().copied().filter(|c| !have.contains(c)).collect();
    if !missing.is_empty() {
        return Err(Session::fail(
            "read export",
            format!("the export lacks the columns {missing:?} (it has {have:?})"),
        ));
    }
    Ok(rows)
}

/// Preview → Export Document… → XLS File → OK → Save As (the file) → No → close Preview.
fn export_to(s: &mut Session, main: &TopLevelWindow, file: &Path) -> Result<(), ListingError> {
    s.act(main, Request::PressId { id: "btnPreview" }, "preview")?;
    let preview = wait_any(s, "Preview", LONG, "preview")?;
    // The Preview builds its pages first: wait until "Page 1 of N" stops changing.
    let mut last = None;
    let start = Instant::now();
    loop {
        sleep(Duration::from_secs(2));
        let pages = s
            .read(&preview)
            .ok()
            .and_then(|(_, t)| t.into_iter().find(|t| t.starts_with("Page ") && t.contains(" of ")));
        if pages.is_some() && pages == last || start.elapsed() > Duration::from_secs(120) {
            break;
        }
        last = pages;
    }
    s.mark(&format!("preview ready ({})", last.as_deref().unwrap_or("page count not seen")));

    s.act(
        &preview,
        Request::ToolbarItem {
            path: "Export Document.../XLS File",
        },
        "export",
    )?;
    let options = wait_any(s, "XLS Export Options", SHORT, "export")?;
    s.act(&options, Request::PressId { id: "btnOK" }, "export")?;
    let save_as = wait_any(s, "Save As", SHORT, "export")?;
    let path = file.to_string_lossy().to_string();
    s.act(&save_as, Request::TypeText { id: "1001", value: &path }, "export")?;
    s.act(&save_as, Request::PressId { id: "1" }, "export")?;
    let prompt = wait_any(s, "Export", LONG, "export")?;
    s.act(&prompt, Request::PressNamed { name: "&No" }, "export")?;
    wait_file(file).map_err(|e| Session::fail("export", e))?;
    s.mark("exported");

    let preview = wait_any(s, "Preview", SHORT, "close")?;
    s.act(&preview, Request::PressId { id: "Close" }, "close")?;
    comsec::wait_closed(s.cfg, "Preview", SHORT).map_err(|e| Session::fail("close", e))?;
    Ok(())
}

/// Waits for a ComSec window with exactly this title, of any class (Save As is a standard
/// dialog). A PDF export's options mean the wrong format was chosen.
fn wait_any(
    s: &Session,
    title: &str,
    timeout: Duration,
    step: &str,
) -> Result<TopLevelWindow, ListingError> {
    let start = Instant::now();
    loop {
        if let Some(w) = comsec::find_any_window(s.cfg, title) {
            return Ok(w);
        }
        if comsec::find_any_window(s.cfg, "PDF Export Options").is_some() {
            return Err(Session::fail(step, "the PDF export opened instead of XLS"));
        }
        if comsec::find_any_window(s.cfg, "Confirm Save As").is_some() {
            return Err(Session::fail(
                step,
                "Save As asked to replace an existing file (it did not take the typed name)",
            ));
        }
        if start.elapsed() > timeout {
            return Err(Session::fail(
                step,
                format!("\"{title}\" did not appear within {} s", timeout.as_secs()),
            ));
        }
        sleep(POLL);
    }
}

/// After a failed export: close what it opened, innermost first, without saving anything.
/// The report itself stays open (its grid is read next).
fn tidy_up_export(s: &Session) {
    let close = |title: &str, request: Request| {
        if let Some(w) = comsec::find_any_window(s.cfg, title)
            && actions::perform(s.automation, hwnd_from_usize(w.handle), request).is_ok()
        {
            let _ = comsec::wait_closed(s.cfg, title, Duration::from_secs(10));
        }
    };
    close("Confirm Save As", Request::PressNamed { name: "No" });
    close("Export", Request::PressNamed { name: "&No" });
    close("Save As", Request::PressId { id: "2" });
    close("XLS Export Options", Request::PressId { id: "btnCancel" });
    close("PDF Export Options", Request::PressId { id: "btnCancel" });
    close("Preview", Request::PressId { id: "Close" });
}

const EXPORT_PREFIX: &str = "comsec-listing-";

/// The worker's own folder for exports, outside Dropbox: %LOCALAPPDATA%\OfficeAI\exports.
fn export_folder() -> PathBuf {
    std::env::var_os("LOCALAPPDATA")
        .map(PathBuf::from)
        .unwrap_or_else(std::env::temp_dir)
        .join("OfficeAI")
        .join("exports")
}

/// Exports left behind by an interrupted run hold everyone's details: remove them.
fn remove_old_exports(folder: &Path) {
    if let Ok(entries) = fs::read_dir(folder) {
        for entry in entries.flatten() {
            if entry.file_name().to_string_lossy().starts_with(EXPORT_PREFIX) {
                let _ = fs::remove_file(entry.path());
            }
        }
    }
}

fn stamp() -> String {
    std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_millis())
        .unwrap_or(0)
        .to_string()
}

/// Waits until the export file exists and its size has stopped changing.
fn wait_file(file: &Path) -> Result<(), String> {
    let start = Instant::now();
    let mut last = 0;
    loop {
        let size = fs::metadata(file).map(|m| m.len()).unwrap_or(0);
        if size > 0 && size == last {
            return Ok(());
        }
        last = size;
        if start.elapsed() > LONG {
            return Err(format!("{} was not written", file.display()));
        }
        sleep(Duration::from_secs(1));
    }
}

/// The rows of an exported XLS report: one map (column → value) per data row.
fn read_xls(file: &Path, key_column: &str) -> Result<Vec<BTreeMap<String, String>>, String> {
    let mut workbook: Xls<_> = open_workbook(file).map_err(|e| format!("cannot open the export: {e}"))?;
    let range = workbook
        .worksheet_range_at(0)
        .ok_or("the export has no sheet")?
        .map_err(|e| format!("cannot read the export: {e}"))?;
    let grid: Vec<Vec<String>> = range.rows().map(|r| r.iter().map(cell_text).collect()).collect();
    table_rows(&grid, key_column)
}

fn cell_text(cell: &Data) -> String {
    match cell {
        Data::Empty => String::new(),
        Data::String(s) => s.clone(),
        // Whole numbers without ".0" (registration numbers may be stored as numbers).
        Data::Float(f) if f.fract() == 0.0 && f.abs() < 1e15 => format!("{}", *f as i64),
        Data::DateTime(d) => excel_date(d.as_f64()),
        other => other.to_string(),
    }
}

/// "30/6/2025" → "Jun-2025" (how the Master Listing grid shows Y/E); anything else as it is.
fn month_year(value: &str) -> String {
    const MONTHS: [&str; 12] = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
    let parts: Vec<&str> = value.trim().split('/').collect();
    if let [_, month, year] = parts.as_slice()
        && let (Ok(month), Ok(year)) = (month.parse::<usize>(), year.parse::<u32>())
        && (1..=12).contains(&month)
        && year >= 1900
    {
        return format!("{}-{year}", MONTHS[month - 1]);
    }
    value.to_string()
}

/// An Excel date serial as d/m/yyyy, as ComSec shows dates.
fn excel_date(serial: f64) -> String {
    // Days since 1970-01-01 (Excel's day 25569), then the civil date (H. Hinnant's method).
    let z = serial.floor() as i64 - 25569 + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z - era * 146_097;
    let yoe = (doe - doe / 1460 + doe / 36524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let day = doy - (153 * mp + 2) / 5 + 1;
    let month = if mp < 10 { mp + 3 } else { mp - 9 };
    let year = yoe + era * 400 + i64::from(month <= 2);
    format!("{day}/{month}/{year}")
}

/// Finds the header row (the first with `key_column` and at least three captions) and turns
/// every following row with a value under `key_column` into column → value. The two "(H)"
/// columns are named by their neighbours, as in the grid.
fn table_rows(grid: &[Vec<String>], key_column: &str) -> Result<Vec<BTreeMap<String, String>>, String> {
    let header_at = grid
        .iter()
        .position(|r| {
            r.iter().any(|c| c.trim() == key_column) && r.iter().filter(|c| !c.trim().is_empty()).count() >= 3
        })
        .ok_or_else(|| format!("no header row with \"{key_column}\" in the export"))?;
    let captions: Vec<(usize, String)> = grid[header_at]
        .iter()
        .enumerate()
        .filter(|(_, c)| !c.trim().is_empty())
        .map(|(i, c)| (i, c.trim().to_string()))
        .collect();
    let columns: Vec<(usize, String)> = captions
        .iter()
        .enumerate()
        .map(|(k, (i, caption))| {
            let left = k.checked_sub(1).map(|j| captions[j].1.as_str());
            let right = captions.get(k + 1).map(|c| c.1.as_str());
            (*i, header_label(caption, left, right))
        })
        .collect();
    let key_at = columns
        .iter()
        .find(|(_, name)| name == key_column)
        .map(|(i, _)| *i)
        .ok_or("the key column is missing")?;
    Ok(grid[header_at + 1..]
        .iter()
        .filter(|r| {
            let key = r.get(key_at).map(|v| v.trim()).unwrap_or("");
            !key.is_empty() && key != key_column
        })
        .map(|r| {
            columns
                .iter()
                .map(|(i, name)| {
                    let value = r.get(*i).map(|v| v.replace("\r\n", "\n").trim().to_string());
                    (name.clone(), value.unwrap_or_default())
                })
                .collect()
        })
        .collect())
}

/// Waits for Personal Listing's Search, which runs for minutes with the Search button
/// disabled. A hidden "Stop" button stays in the window afterwards, so it is not the signal
/// (worker 0.11.0 waited for it to go and gave up after 10 minutes).
/// Done when Search is enabled again after having been disabled, or when the record count
/// shows while it is enabled. Returns the count, if it could be read.
fn wait_search_done(
    s: &Session,
    main: &TopLevelWindow,
    timeout: Duration,
) -> Result<Option<usize>, ListingError> {
    let start = Instant::now();
    let mut was_disabled = false;
    loop {
        sleep(Duration::from_secs(2));
        match search_enabled(s, main) {
            Some(false) => was_disabled = true,
            Some(true) => {
                let (_, texts) = s.read(main).map_err(|e| Session::fail("search", e))?;
                let count = record_count(&texts);
                if was_disabled || count.is_some_and(|n| n > 0) {
                    return Ok(count);
                }
            }
            None => {}
        }
        if start.elapsed() > timeout {
            return Err(Session::fail(
                "search",
                format!("Search did not finish within {} s", timeout.as_secs()),
            ));
        }
    }
}

/// Whether the report's Search button is enabled (None if it cannot be found).
fn search_enabled(s: &Session, main: &TopLevelWindow) -> Option<bool> {
    let element = find_by_automation_id(s.automation, hwnd_from_usize(main.handle), "btnSearch").ok()?;
    unsafe { element.CurrentIsEnabled() }.ok().map(|b| b.as_bool())
}

/// Presses one of the Master Listing grid's scroll buttons.
fn scroll(s: &Session, main: &TopLevelWindow, button: &'static str) -> Result<(), ListingError> {
    s.act(
        main,
        Request::ScrollGrid {
            grid_id: GRID,
            button,
        },
        "read",
    )
}

/// The grid's own window, so each read covers only the grid (fast) and not the whole
/// main window with its menus.
fn grid_hwnd(s: &Session, main: &TopLevelWindow) -> Result<HWND, ListingError> {
    let element = find_by_automation_id(s.automation, hwnd_from_usize(main.handle), GRID)
        .map_err(|e| Session::fail("read", e))?;
    let native = unsafe { element.CurrentNativeWindowHandle() }
        .map_err(|e| Session::fail("read", e.to_string()))?;
    if native.is_invalid() {
        return Err(Session::fail("read", "the grid has no window handle"));
    }
    Ok(native)
}

/// Reads `w` until `ready` holds (or `timeout` passes), returning the last read.
fn read_when(
    s: &Session,
    w: &TopLevelWindow,
    step: &str,
    timeout: Duration,
    ready: impl Fn(&BTreeMap<String, String>, &[String]) -> bool,
) -> Result<(BTreeMap<String, String>, Vec<String>), ListingError> {
    let start = Instant::now();
    loop {
        sleep(POLL);
        let read = s.read(w).map_err(|e| Session::fail(step, e))?;
        if ready(&read.0, &read.1) || start.elapsed() > timeout {
            return Ok(read);
        }
    }
}

/// The record count in a report's status text: "215 record(s) found." (Master Listing) or
/// "Total record(s) : 802  Total Person(s) : 446" (Personal Listing).
fn record_count(texts: &[String]) -> Option<usize> {
    texts.iter().find_map(|t| {
        let (before, after) = t.split_once("record(s)")?;
        match after.trim_start().strip_prefix(':') {
            Some(rest) => rest.split_whitespace().next()?.parse().ok(),
            None if after.trim_start().starts_with("found") => {
                before.split_whitespace().last()?.parse().ok()
            }
            None => None,
        }
    })
}

/// A CSV export's column headers and its rows (header → value). Kept for a Master Listing
/// CSV file (see FIELD_MAP.md), although the worker now reads the grid.
pub type Listing = (Vec<String>, Vec<BTreeMap<String, String>>);

/// Windows-1252 bytes as text (the export's encoding).
pub fn decode_cp1252(bytes: &[u8]) -> String {
    const HIGH: [char; 32] = [
        '€', '\u{81}', '‚', 'ƒ', '„', '…', '†', '‡', 'ˆ', '‰', 'Š', '‹', 'Œ', '\u{8d}', 'Ž',
        '\u{8f}', '\u{90}', '‘', '’', '“', '”', '•', '–', '—', '˜', '™', 'š', '›', 'œ',
        '\u{9d}', 'ž', 'Ÿ',
    ];
    bytes
        .iter()
        .map(|&b| match b {
            0x80..=0x9F => HIGH[(b - 0x80) as usize],
            _ => b as char,
        })
        .collect()
}

/// Parses CSV text: comma-separated, fields optionally in double quotes ("" inside quotes
/// is a quote), quoted fields may contain commas and line breaks.
pub fn parse_csv(text: &str) -> Vec<Vec<String>> {
    let mut rows = Vec::new();
    let mut row = Vec::new();
    let mut field = String::new();
    let mut quoted = false;
    let mut chars = text.chars().peekable();
    while let Some(c) = chars.next() {
        if quoted {
            match c {
                '"' if chars.peek() == Some(&'"') => {
                    field.push('"');
                    chars.next();
                }
                '"' => quoted = false,
                _ => field.push(c),
            }
            continue;
        }
        match c {
            '"' => quoted = true,
            ',' => row.push(std::mem::take(&mut field)),
            '\r' => {}
            '\n' => {
                row.push(std::mem::take(&mut field));
                rows.push(std::mem::take(&mut row));
            }
            _ => field.push(c),
        }
    }
    if !field.is_empty() || !row.is_empty() {
        row.push(field);
        rows.push(row);
    }
    rows
}

/// The companies in a Master Listing export: the header row is the one starting with
/// "Ref No" and "Company Name"; rows above it (print date, page, title) are skipped, as
/// are empty spacer columns and blank rows. Values are trimmed; line breaks inside a
/// value (addresses) are kept as "\n".
pub fn listing_rows(text: &str) -> Result<Listing, String> {
    let rows = parse_csv(text);
    let header_at = rows
        .iter()
        .position(|r| r.first().map(String::as_str) == Some("Ref No") && r.iter().any(|c| c == "Company Name"))
        .ok_or("no header row (\"Ref No\", \"Company Name\") in the export")?;
    let header: Vec<String> = rows[header_at].iter().map(|h| h.trim().to_string()).collect();
    let columns: Vec<String> = header.iter().filter(|h| !h.is_empty()).cloned().collect();
    let mut out = Vec::new();
    for r in &rows[header_at + 1..] {
        if r.iter().all(|c| c.trim().is_empty()) {
            continue;
        }
        let mut map = BTreeMap::new();
        for (i, name) in header.iter().enumerate() {
            if name.is_empty() {
                continue;
            }
            let value = r.get(i).map(|v| v.replace("\r\n", "\n")).unwrap_or_default();
            map.insert(name.clone(), value.trim().to_string());
        }
        out.push(map);
    }
    Ok((columns, out))
}

#[cfg(test)]
mod tests {
    use super::*;

    const SAMPLE: &str = ",,Print : ,,14/10/2026\r\n,,,Page ,1 of 2\r\nMaster Listing Report,,,,\r\nRef No,Company Name,Register No,,Y/E,Registered Address,Email\r\nA001,\"CONTOH TEST SDN. BHD.\",100001-A,,Jun-2025,\"Lot 1, Jalan Ujian,\r\nTaman Contoh\",info@example.test\r\nK-002,\"DUMMY \"\"QUOTED\"\" BHD.\",100002-B,,,\"Lot 2\",\r\n,,,,,,\r\n";

    #[test]
    fn csv_quotes_commas_and_line_breaks() {
        let rows = parse_csv("a,\"b,c\",\"d\r\ne\",\"f\"\"g\"\r\nh,,i\r\n");
        assert_eq!(rows[0], ["a", "b,c", "d\r\ne", "f\"g"]);
        assert_eq!(rows[1], ["h", "", "i"]);
        assert_eq!(rows.len(), 2);
    }

    #[test]
    fn listing_rows_by_header() {
        let (columns, rows) = listing_rows(SAMPLE).unwrap();
        assert_eq!(
            columns,
            ["Ref No", "Company Name", "Register No", "Y/E", "Registered Address", "Email"]
        );
        assert_eq!(rows.len(), 2);
        assert_eq!(rows[0]["Company Name"], "CONTOH TEST SDN. BHD.");
        assert_eq!(rows[0]["Registered Address"], "Lot 1, Jalan Ujian,\nTaman Contoh");
        assert_eq!(rows[0]["Y/E"], "Jun-2025");
        assert_eq!(rows[1]["Company Name"], "DUMMY \"QUOTED\" BHD.");
        assert_eq!(rows[1]["Y/E"], "");
        assert!(!rows[0].contains_key(""));
    }

    #[test]
    fn no_header_is_an_error() {
        assert!(listing_rows("a,b\r\n1,2\r\n").is_err());
    }

    #[test]
    fn cp1252_text() {
        assert_eq!(decode_cp1252(b"Caf\xe9 \x93x\x94 \x96"), "Café “x” –");
    }

    /// A real export, if LISTING_CSV names one (never committed: it holds client data).
    #[test]
    #[ignore]
    fn real_export_from_env() {
        let Ok(path) = std::env::var("LISTING_CSV") else {
            return;
        };
        let text = decode_cp1252(&std::fs::read(path).unwrap());
        let (columns, rows) = listing_rows(&text).unwrap();
        println!("columns {}: {columns:?}", columns.len());
        println!("rows {}", rows.len());
        let filled = |c: &str| rows.iter().filter(|r| !r[c].is_empty()).count();
        for c in ["Ref No", "Y/E", "Date Incorporate", "Email", "Secretary Name", "Registered Address"] {
            println!("{c}: {} filled", filled(c));
        }
    }

    #[test]
    fn grid_cell_names() {
        assert_eq!(grid_cell("Company Name row 19"), Some(("Company Name".into(), 19)));
        assert_eq!(grid_cell("AR. Next Due row 0"), Some(("AR. Next Due".into(), 0)));
        assert_eq!(grid_cell("Row 3"), None);
        assert_eq!(grid_cell("Email row x"), None);
    }

    #[test]
    fn status_bar_count() {
        assert_eq!(record_count(&["215 record(s) found.".to_string()]), Some(215));
        assert_eq!(record_count(&["Other".to_string()]), None);
        // Personal Listing.
        assert_eq!(
            record_count(&["Total record(s) : 802  Total Person(s) : 446".to_string()]),
            Some(802)
        );
    }

    #[test]
    fn export_table_rows() {
        let row = |cells: &[&str]| cells.iter().map(|c| c.to_string()).collect::<Vec<_>>();
        let grid = vec![
            row(&["", "", "Print : ", "15/10/2026"]),
            row(&["Personal Listing (Active) Report", "", "", "", "", "", ""]),
            row(&["Personal Info", "", "Company Info", "", "Director", "", "Secretary", "", ""]),
            row(&["Person Name", "ID Type", "Company Name", "(H)", "Director", "", "(H)", "Secretary", "Secretary Email"]),
            row(&["ALI BIN TEST", "NRIC No", "CONTOH SATU SDN. BHD.", "Unchecked", "Checked", "", "Unchecked", "Unchecked", ""]),
            row(&["", "", "", "", "", "", "", "", ""]),
            row(&["SITI BINTI CONTOH", "Passport No", "CONTOH DUA SDN. BHD.", "Unchecked", "Unchecked", "", "Unchecked", "Checked", "siti@example.test"]),
        ];
        let rows = table_rows(&grid, "Person Name").unwrap();
        assert_eq!(rows.len(), 2);
        assert_eq!(rows[0]["Person Name"], "ALI BIN TEST");
        assert_eq!(rows[0]["Director"], "Checked");
        assert_eq!(rows[0]["Director (H)"], "Unchecked");
        assert_eq!(rows[1]["Secretary (H)"], "Unchecked");
        assert_eq!(rows[1]["Secretary"], "Checked");
        assert_eq!(rows[1]["Secretary Email"], "siti@example.test");
        assert!(table_rows(&grid, "Company No").is_err());
    }

    #[test]
    fn year_end_as_the_grid_shows_it() {
        assert_eq!(month_year("30/6/2025"), "Jun-2025");
        assert_eq!(month_year("31/12/2024"), "Dec-2024");
        assert_eq!(month_year("Jun-2025"), "Jun-2025");
        assert_eq!(month_year(""), "");
    }

    #[test]
    fn excel_dates() {
        assert_eq!(excel_date(42499.0), "9/5/2016");
        assert_eq!(excel_date(46310.0), "15/10/2026");
        assert_eq!(cell_text(&Data::Float(201701037217.0)), "201701037217");
    }

    #[test]
    fn the_two_h_columns_are_named_by_their_neighbours() {
        assert_eq!(header_label("(H)", Some("(C) Email"), Some("Director")), "Director (H)");
        assert_eq!(header_label("(H)", None, Some("Director")), "Director (H)");
        assert_eq!(header_label("(H)", Some("(C) Email"), None), "Director (H)");
        assert_eq!(header_label("(H)", Some("Member Email"), Some("Secretary")), "Secretary (H)");
        assert_eq!(header_label("(H)", Some("Member Email"), None), "Secretary (H)");
        assert_eq!(header_label("Member", Some("Director Email"), None), "Member");
    }
}
