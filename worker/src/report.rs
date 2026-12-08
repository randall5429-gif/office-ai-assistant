//! Inspection report: the JSON written to disk and the human-readable summary.

use std::fmt::Write;

use serde::Serialize;

use crate::analysis::Analysis;
use crate::environment::Environment;
use crate::uia::UiaTree;
use crate::win32::{ProcessInfo, TopLevelWindow, Win32Child};

/// Bump when the JSON layout changes incompatibly.
pub const REPORT_SCHEMA: &str = "comsec-inspect/1";

#[derive(Debug, Serialize)]
pub struct Report {
    pub schema: &'static str,
    pub environment: Environment,
    pub options: Options,
    pub targets: Vec<TargetReport>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Options {
    /// How the target windows were chosen, e.g. `default match "comsec"/"superior"`.
    pub selection: String,
    pub redacted: bool,
    pub view: &'static str,
    pub max_depth: usize,
    pub max_nodes: usize,
    pub max_children: usize,
    pub grid_rows: usize,
    pub win32_text: bool,
}

#[derive(Debug, Serialize)]
pub struct TargetReport {
    pub window: TopLevelWindow,
    pub process: ProcessInfo,
    pub uia: Option<UiaTree>,
    pub uia_error: Option<String>,
    pub win32_children: Vec<Win32Child>,
    pub analysis: Analysis,
}

fn yes_no(b: Option<bool>) -> &'static str {
    match b {
        Some(true) => "yes",
        Some(false) => "no",
        None => "unknown",
    }
}

fn short(s: &str, max: usize) -> String {
    let one_line = s.replace(['\r', '\n'], " ");
    crate::clip(one_line, max)
}

/// Warnings that explain an empty or partial inspection.
pub fn warnings(report: &Report, t: &TargetReport) -> Vec<String> {
    let mut w = Vec::new();
    let tool = &report.environment.tool_process;
    if t.process.elevated == Some(true) && tool.elevated == Some(false) {
        w.push("Target runs elevated but this tool does not: Windows (UIPI) can hide its controls. Re-run from an elevated prompt.".into());
    }
    if let (Some(a), Some(b)) = (t.process.session_id, report.environment.session_id)
        && a != b
    {
        w.push(format!("Target is in session {a} but this tool is in session {b}: run the tool inside the ComSec desktop session."));
    }
    if let Some(e) = &t.uia_error {
        w.push(format!("UI Automation failed: {e}"));
    }
    if t.uia.as_ref().is_some_and(|u| u.truncated) {
        w.push("UIA walk stopped at --max-nodes; raise it for a complete tree.".into());
    }
    if t.window.rect.is_empty() || t.window.rect.left <= -30000 {
        w.push("Window is minimized or has no size: restore it so controls are realized and bounding rectangles are meaningful.".into());
    }
    w
}

pub fn summary(report: &Report, max_listed: usize) -> String {
    let mut s = String::new();
    let e = &report.environment;
    let o = &report.options;
    let _ = writeln!(
        s,
        "{} {} - read-only ComSec inspection (schema {})",
        e.tool, e.tool_version, report.schema
    );
    let _ = writeln!(
        s,
        "Time {}  Computer {}  OS {} {} (build {})",
        e.local_time,
        e.computer_name.as_deref().unwrap_or("?"),
        e.os.product_name.as_deref().unwrap_or("?"),
        e.os.display_version.as_deref().unwrap_or(""),
        e.os.current_build.as_deref().unwrap_or("?"),
    );
    let _ = writeln!(
        s,
        "Session {} ({}; console session is {})  Screen {}x{}, {} monitor(s), {} DPI",
        e.session_id.map(|i| i.to_string()).unwrap_or("?".into()),
        if e.remote_session {
            "remote desktop"
        } else {
            "console/local"
        },
        e.console_session_id,
        e.primary_screen.0,
        e.primary_screen.1,
        e.monitors,
        e.system_dpi,
    );
    let _ = writeln!(
        s,
        "Tool process: {}, elevated: {}  Options: {} view, depth<={}, nodes<={}, children<={}, Win32 text: {}, redacted: {}",
        e.tool_process.architecture.as_deref().unwrap_or("?"),
        yes_no(e.tool_process.elevated),
        o.view,
        o.max_depth,
        o.max_nodes,
        o.max_children,
        if o.win32_text { "on" } else { "off" },
        if o.redacted { "yes" } else { "no" },
    );
    let _ = writeln!(s, "Selection: {}", o.selection);

    for (i, t) in report.targets.iter().enumerate() {
        let a = &t.analysis;
        let _ = writeln!(
            s,
            "\n== Target {} of {}: \"{}\" ==",
            i + 1,
            report.targets.len(),
            short(&t.window.title, 100)
        );
        let _ = writeln!(
            s,
            "Window {}  class {}  pid {} ({}, {}, elevated: {})  {}x{} at ({},{})",
            t.window.hwnd,
            t.window.class_name,
            t.process.pid,
            t.process.name.as_deref().unwrap_or("?"),
            t.process.architecture.as_deref().unwrap_or("?"),
            yes_no(t.process.elevated),
            t.window.rect.width(),
            t.window.rect.height(),
            t.window.rect.left,
            t.window.rect.top,
        );
        for warning in warnings(report, t) {
            let _ = writeln!(s, "  ! {warning}");
        }
        let _ = writeln!(s, "Framework guess: {}", a.framework_guess);
        if !a.uia_framework_ids.is_empty() {
            let ids: Vec<String> = a
                .uia_framework_ids
                .iter()
                .map(|(k, v)| format!("{k} {v}"))
                .collect();
            let _ = writeln!(s, "UIA framework ids: {}", ids.join(", "));
        }
        if let Some(u) = &t.uia {
            let _ = writeln!(
                s,
                "UIA: {} elements, depth {}, {} ms, {} with read errors{}",
                a.uia_elements,
                u.max_depth_seen,
                u.elapsed_ms,
                a.uia_nodes_with_errors,
                if u.truncated { " (TRUNCATED)" } else { "" },
            );
            let mut types: Vec<(&String, &usize)> = a.control_types.iter().collect();
            types.sort_by(|x, y| y.1.cmp(x.1));
            let types: Vec<String> = types.iter().map(|(k, v)| format!("{k} {v}")).collect();
            let _ = writeln!(s, "  Control types: {}", types.join(", "));
        }
        let _ = writeln!(
            s,
            "Win32 child windows: {} ({} returned text)",
            a.win32_children, a.win32_children_with_text
        );

        let _ = writeln!(s, "Readable input fields: {}", a.readable_fields.len());
        for f in a.readable_fields.iter().take(max_listed) {
            let label = f
                .label_guess
                .clone()
                .filter(|l| !l.is_empty())
                .or_else(|| Some(f.uia_name.clone()).filter(|n| !n.is_empty()))
                .or_else(|| Some(f.automation_id.clone()).filter(|n| !n.is_empty()))
                .unwrap_or_else(|| "(unlabelled)".into());
            let methods: Vec<&str> = f
                .sources
                .iter()
                .filter(|(k, v)| !v.is_empty() && **k != "msaa_checked")
                .map(|(k, _)| *k)
                .collect();
            // Developer control names (txtEmail, dtDateOfBirth) are the stable way to find a
            // field; numeric ids are native control IDs and say nothing.
            let id = Some(f.automation_id.as_str())
                .filter(|a| !a.is_empty() && !a.chars().all(|c| c.is_ascii_digit()))
                .map(|a| format!(" {a}"))
                .unwrap_or_default();
            let ticked = match f.sources.get("msaa_checked").map(String::as_str) {
                Some("no") => " (tick box OFF: value not in use)",
                _ => "",
            };
            let _ = writeln!(
                s,
                "  [{}{}] {} = \"{}\"{}   via {}",
                f.control_type,
                id,
                short(&label, 40),
                short(&f.value, 80),
                ticked,
                if methods.is_empty() {
                    "nothing (empty)".to_string()
                } else {
                    methods.join(", ")
                },
            );
        }
        if a.readable_fields.len() > max_listed {
            let _ = writeln!(
                s,
                "  ... {} more in the JSON report",
                a.readable_fields.len() - max_listed
            );
        }

        let _ = writeln!(
            s,
            "Static texts (labels or displayed values): {}",
            a.static_texts.len()
        );
        for st in a.static_texts.iter().take(max_listed / 2) {
            let _ = writeln!(s, "  \"{}\"", short(&st.text, 80));
        }

        let _ = writeln!(s, "Grids/tables: {}", a.grids.len());
        for g in &a.grids {
            let pattern = match (g.rows, g.columns) {
                (Some(r), Some(c)) => format!(
                    "Grid pattern {r} rows x {c} cols, sampled cells with text {}/{}",
                    g.sample_cells_with_text, g.sample_cells_read
                ),
                _ => "no Grid pattern".to_string(),
            };
            let _ = writeln!(
                s,
                "  [{} {}] {}; {} child elements{}; tree cells with text {}/{}",
                g.control_type,
                g.class_name,
                pattern,
                g.child_elements,
                if g.children_truncated {
                    "+ (truncated)"
                } else {
                    ""
                },
                g.tree_cells_with_text,
                g.tree_cells,
            );
            if !g.column_headers.is_empty() {
                let _ = writeln!(
                    s,
                    "    headers: {}",
                    short(&g.column_headers.join(" | "), 120)
                );
            }
            for row in g.tree_row_sample.iter().take(3) {
                let _ = writeln!(s, "    row: {}", short(&row.join(" | "), 120));
            }
        }

        let _ = writeln!(
            s,
            "Possibly opaque controls (screenshot fallback candidates): {}",
            a.opaque_candidates.len()
        );
        for c in a.opaque_candidates.iter().take(max_listed) {
            let r = c.rect.unwrap_or(crate::win32::Rect {
                left: 0,
                top: 0,
                right: 0,
                bottom: 0,
            });
            let _ = writeln!(
                s,
                "  [{} {}] {}x{} at ({},{}): {}",
                c.control_type,
                c.class_name,
                r.width(),
                r.height(),
                r.left,
                r.top,
                c.reason,
            );
        }

        let _ = writeln!(
            s,
            "Text readable only through Win32 (missing from UIA): {}",
            a.win32_text_missing_from_uia.len()
        );
        for w in a.win32_text_missing_from_uia.iter().take(max_listed / 2) {
            let _ = writeln!(s, "  [{}] \"{}\"", w.class_name, short(&w.text, 80));
        }
        let _ = writeln!(s, "Password fields skipped: {}", a.password_fields_skipped);
    }
    s
}
