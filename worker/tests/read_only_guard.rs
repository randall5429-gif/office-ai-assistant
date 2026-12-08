//! Enforces DECISIONS.md D-004/D-017: everything except `src/actions.rs` stays read-only.
//!
//! Scans every source file under `src/` for Windows APIs, window messages and UI
//! Automation methods that inject input or act on the target application. Text in
//! comments counts too, so describe forbidden calls generically in comments.

use std::fs;
use std::path::{Path, PathBuf};

/// Calls that would click, type, focus, move windows or act on a control.
const FORBIDDEN: &[&str] = &[
    "SendInput",
    "keybd_event",
    "mouse_event",
    "PostMessage",
    "SendNotifyMessage",
    "SetFocus",
    "SetForegroundWindow",
    "SetActiveWindow",
    "BringWindowToTop",
    "ShowWindow",
    "MoveWindow",
    "SetWindowPos",
    "SetWindowText",
    "SetWindowLong",
    "SetCursorPos",
    "Invoke()",
    "SetValue(",
    "DoDefaultAction",
    "Select()",
    "AddToSelection",
    "RemoveFromSelection",
    "Toggle()",
    "Expand()",
    "Collapse()",
    "ScrollIntoView",
    "Realize()",
    "SetDockPosition",
    "SetWindowVisualState",
    "Close()",
];

/// The only window messages the inspector may send.
const ALLOWED_MESSAGES: &[&str] = &["WM_GETTEXT", "WM_GETTEXTLENGTH"];

fn rust_files(dir: &Path, out: &mut Vec<PathBuf>) {
    for entry in fs::read_dir(dir).expect("read src dir") {
        let path = entry.expect("dir entry").path();
        if path.is_dir() {
            rust_files(&path, out);
        } else if path.extension().is_some_and(|e| e == "rs") {
            out.push(path);
        }
    }
}

/// `src/actions.rs` is the single place allowed to act (D-017); `tests/action_policy.rs`
/// checks it instead.
const ACTION_MODULE: &str = "actions.rs";

fn sources() -> Vec<(PathBuf, String)> {
    let mut files = Vec::new();
    rust_files(
        &Path::new(env!("CARGO_MANIFEST_DIR")).join("src"),
        &mut files,
    );
    assert!(!files.is_empty(), "no source files found");
    files.retain(|p| p.file_name().is_none_or(|n| n != ACTION_MODULE));
    files
        .into_iter()
        .map(|p| (p.clone(), fs::read_to_string(&p).expect("read source")))
        .collect()
}

#[test]
fn no_state_changing_calls() {
    let mut hits = Vec::new();
    for (path, text) in sources() {
        for (line_no, line) in text.lines().enumerate() {
            for token in FORBIDDEN {
                if line.contains(token) {
                    hits.push(format!("{}:{}: `{}`", path.display(), line_no + 1, token));
                }
            }
        }
    }
    assert!(
        hits.is_empty(),
        "read-only guard failed:\n{}",
        hits.join("\n")
    );
}

#[test]
fn only_text_read_messages() {
    let mut hits = Vec::new();
    for (path, text) in sources() {
        for (line_no, line) in text.lines().enumerate() {
            let mut rest = line;
            while let Some(pos) = rest.find("WM_") {
                let ident: String = rest[pos..]
                    .chars()
                    .take_while(|c| c.is_ascii_alphanumeric() || *c == '_')
                    .collect();
                if !ALLOWED_MESSAGES.contains(&ident.as_str()) {
                    hits.push(format!("{}:{}: `{}`", path.display(), line_no + 1, ident));
                }
                rest = &rest[pos + ident.len()..];
            }
        }
    }
    assert!(
        hits.is_empty(),
        "unexpected window messages:\n{}",
        hits.join("\n")
    );
}
