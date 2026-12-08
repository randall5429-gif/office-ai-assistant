//! Enforces DECISIONS.md D-017: ComSec input happens only in `src/actions.rs`, only for
//! permitted controls, through one permit check, and never saves or deletes.

use std::fs;
use std::path::{Path, PathBuf};

use office_worker::actions::{Act, Approval, PERMITS, SCROLL_BUTTONS, Target};

/// Every control the worker may press, reviewed by hand. Adding one is a policy change.
const PRESSABLE: &[&str] = &[
    "btnLogin",       // log in
    "Search Company", // main toolbar: open Search Company
    "btnSearch",      // run the search
    "btnSelect",      // open the single matching company
    "Company Info",   // main side panel: open Edit Company if Select does not
    "View",           // Edit Company: open the focused director/secretary
    "btnCancel",      // close Search Company / Edit Company without saving
    "Cancel",         // close a Director/Secretary window without saving
    // Master Listing (FIELD_MAP.md):
    "btnClose", // Master Listing: close it
    // ComSec server unreachable:
    "OK", // close the "Fatal Error" message about the database connection
    // Report export through the Preview:
    "btnPreview", // open the report's Preview
    "Close",      // close the Preview (its title bar Close button)
    "btnOK",      // XLS Export Options: keep the options, continue
    "1",          // Save As: Save (writes only the export file)
    "2",          // Save As: Cancel
    "&No",        // "Do you want to open this file?": No
    "No",              // Confirm Save As: never replace an existing file
    "CommandButton_7", // the same No button, by its id
];

/// Menu commands the worker may choose (Act::OpenMenu), by path.
const MENU_COMMANDS: &[(&str, &str)] = &[
    ("Superior ComSec", "Report/Master Listing"),
    ("Superior ComSec", "Report/Personal Listing (Active)"),
];

/// Windows the approved actions (D-017) may touch.
const APPROVED_WINDOWS: &[&str] = &[
    "Login to Superior ComSec",
    "Superior ComSec",
    "Search Company",
    "Edit Company",
    "Director",
    "Secretary",
    "Initial Member Info",
    "Allotment Info (for Company)",
    "Fatal Error",
    "Preview",
    "XLS Export Options",
    "Save As",
    "Export",
    "PDF Export Options",
    "Confirm Save As",
];

/// Input calls that must appear nowhere but `src/actions.rs`.
const INPUT_CALLS: &[&str] = &[".SetValue(", ".Invoke()", ".Select(", "PostMessage", "ShowWindow(", ".Toggle("];

fn target_text(t: &Target) -> &'static str {
    match t {
        Target::Id(s) | Target::Name(s) => s,
    }
}

fn src_files(dir: &Path, out: &mut Vec<PathBuf>) {
    for entry in fs::read_dir(dir).expect("read src") {
        let path = entry.expect("entry").path();
        if path.is_dir() {
            src_files(&path, out);
        } else if path.extension().is_some_and(|e| e == "rs") {
            out.push(path);
        }
    }
}

#[test]
fn only_reviewed_controls_can_be_pressed() {
    for p in PERMITS
        .iter()
        .filter(|p| matches!(p.act, Act::Press | Act::Open))
    {
        let t = target_text(&p.target);
        assert!(
            PRESSABLE.contains(&t),
            "permit to press unreviewed control {t}"
        );
        // The one reviewed exception: OK on ComSec's "cannot reach the database server"
        // message, which only reports the error.
        if t == "OK" && p.window.text() == "Fatal Error" {
            continue;
        }
        // Reviewed: OK on the XLS export's options only continues the export.
        if t == "btnOK" && p.window.text() == "XLS Export Options" {
            continue;
        }
        let lower = t.to_ascii_lowercase();
        for word in [
            "save", "delete", "remove", "create", "new", "post", "submit", "print", "ok", "yes",
            "switch", "reload", "exit",
        ] {
            assert!(
                !lower
                    .split(|c: char| !c.is_ascii_alphanumeric())
                    .any(|w| w == word || w == format!("btn{word}")),
                "{t} looks like a '{word}' control"
            );
        }
    }
}

#[test]
fn permits_stay_in_approved_windows() {
    for p in PERMITS {
        assert!(
            APPROVED_WINDOWS.contains(&p.window.text()),
            "permit in unapproved window {}",
            p.window.text()
        );
        if p.window.text() == "Login to Superior ComSec" {
            assert_eq!(p.approval, Approval::StartAndLogIn);
        }
    }
}

#[test]
fn text_is_typed_only_into_login_and_search_boxes() {
    for p in PERMITS.iter().filter(|p| p.act == Act::SetText) {
        assert!(
            matches!(
                p.window.text(),
                "Login to Superior ComSec" | "Search Company"
            ) || (p.window.text() == "Save As" && target_text(&p.target) == "1001"),
            "typing permitted outside login/search: {:?}",
            p
        );
    }
}

#[test]
fn input_calls_only_in_actions_module_behind_one_check() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).join("src");
    let mut files = Vec::new();
    src_files(&root, &mut files);
    for path in files {
        let text = fs::read_to_string(&path).expect("read");
        let is_actions = path.file_name().is_some_and(|n| n == "actions.rs");
        for call in INPUT_CALLS {
            if !is_actions {
                assert!(
                    !text.contains(call),
                    "{} contains input call {call}",
                    path.display()
                );
            }
        }
        if is_actions {
            assert_eq!(
                text.matches("check(hwnd, &request)?").count(),
                1,
                "perform must check the permit list once, first"
            );
            assert_eq!(text.matches("pub fn perform(").count(), 1);
            let public: Vec<&str> = text
                .match_indices("pub fn ")
                .map(|(i, _)| text[i + 7..].split('(').next().unwrap_or(""))
                .collect();
            assert_eq!(
                public,
                ["text", "perform"],
                "only perform may act; everything else stays private"
            );
        }
    }
}

/// Every input the worker code requests must have a permit, otherwise it would be
/// refused at run time (as "Company Info" was on the AI PC on 2026-10-12).
#[test]
fn every_requested_input_has_a_permit() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).join("src");
    let mut files = Vec::new();
    src_files(&root, &mut files);
    let kinds = [
        ("PressId", Act::Press),
        ("PressNamed", Act::Press),
        ("SetText", Act::SetText),
        ("SelectTab", Act::SelectTab),
        ("FocusRow", Act::FocusRow),
        ("MenuPath", Act::OpenMenu),
        ("ScrollGrid", Act::ScrollGrid),
        ("OpenList", Act::OpenList),
        ("ChooseListItem", Act::ChooseListItem),
        ("CloseList", Act::CloseList),
        ("SetCheckBox", Act::SetCheckBox),
        ("ToolbarItem", Act::ChooseToolbarItem),
        ("TypeText", Act::SetText),
    ];
    let mut checked = 0;
    for path in files
        .iter()
        .filter(|p| p.file_name().is_some_and(|n| n != "actions.rs"))
    {
        let text = fs::read_to_string(path).expect("read");
        for (kind, act) in kinds {
            let needle = format!("Request::{kind} {{");
            for (i, _) in text.match_indices(&needle) {
                let rest = &text[i + needle.len()..];
                let body = &rest[..rest.find('}').unwrap_or(rest.len())];
                // The literal control name, if the request names one directly.
                let Some(start) = body.find('"') else {
                    continue;
                };
                let literal = &body[start + 1..];
                let literal = &literal[..literal.find('"').unwrap_or(0)];
                let permitted = PERMITS.iter().any(|p| {
                    (p.act == act || (act == Act::Press && p.act == Act::Open))
                        && target_text(&p.target) == literal
                });
                assert!(
                    permitted,
                    "{} requests {kind} \"{literal}\" but no permit allows it",
                    path.display()
                );
                checked += 1;
            }
        }
    }
    assert!(
        checked >= 8,
        "expected to find the lookup's literal requests, found {checked}"
    );
}

/// Drop-down lists may be used only on Search Company's Company Status filter
/// ("Search for non-active as well").
#[test]
fn lists_are_used_only_for_the_company_status_filter() {
    for p in PERMITS.iter().filter(|p| {
        matches!(
            p.act,
            Act::OpenList | Act::ChooseListItem | Act::CloseList
        )
    }) {
        assert_eq!(p.window.text(), "Search Company");
        assert_eq!(target_text(&p.target), "cbCompanyStatus");
    }
}

/// Only the controls that open a modal window are pressed through MSAA's default action
/// (Act::Open); everything else uses UIA Invoke.
#[test]
fn only_modal_openers_use_posted_clicks() {
    let openers: Vec<&str> = PERMITS
        .iter()
        .filter(|p| p.act == Act::Open)
        .map(|p| target_text(&p.target))
        .collect();
    assert_eq!(openers, ["Search Company", "Company Info", "View", "btnPreview", "btnOK", "1"]);
}

/// Menu commands are limited to the two reviewed paths, each in its own window.
#[test]
fn only_reviewed_menu_commands() {
    let menus: Vec<(&str, &str)> = PERMITS
        .iter()
        .filter(|p| p.act == Act::OpenMenu)
        .map(|p| (p.window.text(), target_text(&p.target)))
        .collect();
    assert_eq!(menus, MENU_COMMANDS);
}

/// The Master Listing permits stay in the main window (which hosts it), under their own
/// approval, and the only scrolling allowed is the Master Listing grid's.
#[test]
fn master_listing_permits_are_contained() {
    for p in PERMITS
        .iter()
        .filter(|p| p.approval == Approval::ReadMasterListing)
    {
        assert_eq!(p.window.text(), "Superior ComSec", "{p:?}");
        assert!(
            matches!(
                target_text(&p.target),
                "Report/Master Listing" | "btnSearch" | "btnClose" | "gridControl1"
            ),
            "unexpected Master Listing control: {p:?}"
        );
    }
    let scrolling: Vec<&str> = PERMITS
        .iter()
        .filter(|p| p.act == Act::ScrollGrid)
        .map(|p| target_text(&p.target))
        .collect();
    assert_eq!(scrolling, ["gridControl1"]);
    assert_eq!(
        SCROLL_BUTTONS,
        ["Page Up", "Page Down", "Page Left", "Page Right"]
    );
}

/// The "Fatal Error" message may only be closed with OK, and OK may be pressed nowhere else.
#[test]
fn ok_only_closes_the_server_error_message() {
    for p in PERMITS.iter() {
        if p.window.text() == "Fatal Error" {
            assert!(p.act == Act::Press && target_text(&p.target) == "OK", "{p:?}");
        }
        if target_text(&p.target) == "OK" {
            assert_eq!(p.window.text(), "Fatal Error", "{p:?}");
        }
    }
}

/// The only check box the worker may change is Personal Listing's Merge Row (user,
/// 2026-10-15), and the Personal Listing permits stay in the main window.
#[test]
fn personal_listing_permits_are_contained() {
    let boxes: Vec<(&str, &str)> = PERMITS
        .iter()
        .filter(|p| p.act == Act::SetCheckBox)
        .map(|p| (p.window.text(), target_text(&p.target)))
        .collect();
    assert_eq!(boxes, [("Superior ComSec", "chkMergeRow")]);
    for p in PERMITS
        .iter()
        .filter(|p| p.approval == Approval::ReadPersonalListing)
    {
        assert_eq!(p.window.text(), "Superior ComSec", "{p:?}");
        assert!(
            matches!(
                target_text(&p.target),
                "Report/Personal Listing (Active)" | "chkMergeRow"
            ),
            "unexpected Personal Listing control: {p:?}"
        );
    }
}

/// The export permits stay in the report, its Preview and the export's own dialogs, and the
/// only toolbar item is the XLS export.
#[test]
fn export_permits_are_contained() {
    for p in PERMITS.iter().filter(|p| p.approval == Approval::ExportListing) {
        assert!(
            matches!(
                (p.window.text(), target_text(&p.target)),
                ("Superior ComSec", "btnPreview")
                    | ("Preview", "Export Document.../XLS File" | "Close")
                    | ("XLS Export Options", "btnOK" | "btnCancel")
                    | ("Save As", "1001" | "1" | "2")
                    | ("Export", "&No")
                    | ("PDF Export Options", "btnCancel")
                    | ("Confirm Save As", "No" | "CommandButton_7")
            ),
            "unexpected export permit: {p:?}"
        );
    }
    let items: Vec<&str> = PERMITS
        .iter()
        .filter(|p| p.act == Act::ChooseToolbarItem)
        .map(|p| target_text(&p.target))
        .collect();
    assert_eq!(items, ["Export Document.../XLS File"]);
}
