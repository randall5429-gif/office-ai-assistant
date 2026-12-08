//! The only module that may act on ComSec (DECISIONS.md D-017).
//!
//! Every input is a `Request` passed to `perform`, which checks the target window's
//! current title and the control against `PERMITS` before doing anything. A request
//! outside the list is refused with an error. Nothing here saves or deletes;
//! `tests/action_policy.rs` checks that the list stays within the approved set and that
//! no other module performs input.

use std::sync::mpsc;
use std::thread;
use std::time::Duration;

use windows::Win32::Foundation::{HWND, LPARAM, POINT, WPARAM};
use windows::Win32::Graphics::Gdi::ScreenToClient;
use windows::Win32::System::Com::{COINIT_MULTITHREADED, CoInitializeEx};
use windows::Win32::System::Variant::VARIANT;
use windows::Win32::UI::Accessibility::{
    IUIAutomation, IUIAutomationElement, IUIAutomationInvokePattern,
    IUIAutomationLegacyIAccessiblePattern, IUIAutomationSelectionItemPattern,
    IUIAutomationTogglePattern, IUIAutomationValuePattern, ToggleState_On, UIA_TogglePatternId, TreeScope_Children, TreeScope_Descendants, UIA_ButtonControlTypeId,
    UIA_AutomationIdPropertyId, UIA_ControlTypePropertyId, UIA_HyperlinkControlTypeId, UIA_InvokePatternId,
    UIA_LegacyIAccessiblePatternId, UIA_MenuItemControlTypeId, UIA_NamePropertyId,
    UIA_SelectionItemPatternId,
    UIA_TabItemControlTypeId, UIA_ValuePatternId,
};
use windows::Win32::UI::WindowsAndMessaging::{
    IsIconic, PostMessageW, SW_RESTORE, ShowWindow, WM_CHAR, WM_KEYDOWN, WM_KEYUP, WM_LBUTTONDOWN,
    WM_LBUTTONUP, WM_MOUSEMOVE,
};
use windows::core::{AgileReference, BSTR};

use crate::uia::{control_type_name, find_by_automation_id};
use crate::win32::{Rect, hwnd_from_usize, window_pid, window_title};

/// MSAA accSelect flags: move focus to the item and make it the selection.
const SELFLAG_TAKEFOCUS: i32 = 0x1;
const SELFLAG_TAKESELECTION: i32 = 0x2;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Act {
    /// Replace a text box's contents (UIA Value pattern).
    SetText,
    /// Press a button that runs an action or closes a window (UIA Invoke).
    Press,
    /// Press a button or link that opens a modal window (MSAA default action on a
    /// background thread; see `open`).
    Open,
    /// Bring a tab page to the front (UIA SelectionItem pattern).
    SelectTab,
    /// Focus one row of a grid so "View" opens it (SelectionItem or MSAA accSelect).
    FocusRow,
    /// Open a lookup editor's drop-down list with its own "Open" button.
    OpenList,
    /// Choose one item in a lookup editor's open drop-down list.
    ChooseListItem,
    /// Close a lookup editor's drop-down list without choosing: its "Close" button, then
    /// Esc sent to the list.
    CloseList,
    /// Choose a menu command by its path, e.g. "Report/Master Listing" (MSAA default
    /// action on a background thread, as for `Open`: the command may open a window).
    OpenMenu,
    /// Press one of a grid's own scroll buttons (`SCROLL_BUTTONS`), to bring more of a
    /// virtualized grid's rows or columns on screen for reading.
    ScrollGrid,
    /// Restore a minimized window (as clicking it on the taskbar): a minimized window shows
    /// UI Automation nothing, and grids only expose rows on screen.
    RestoreWindow,
    /// Tick or untick a report's filter check box (UIA Toggle), only if it is not already
    /// in that state.
    SetCheckBox,
    /// Choose one item of a toolbar button's drop-down ("Export Document.../XLS File"):
    /// the items are exposed even while the drop-down is closed. Pressed through MSAA's
    /// default action on a background thread, as it opens a modal window.
    ChooseToolbarItem,
}

/// The target of a whole-window action (`RestoreWindow`).
pub const WHOLE_WINDOW: &str = "(the window itself)";

/// The scroll buttons `ScrollGrid` may press.
pub const SCROLL_BUTTONS: &[&str] = &["Page Up", "Page Down", "Page Left", "Page Right"];

/// How a permit identifies its control.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Target {
    /// AutomationId (the WinForms control name), e.g. `btnSearch`.
    Id(&'static str),
    /// Exact UIA name, for controls without an AutomationId (toolbar buttons, tabs, links).
    Name(&'static str),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum WindowMatch {
    Exact(&'static str),
    /// The main window's title is "Superior ComSec" or "Superior ComSec - <company>".
    Prefix(&'static str),
}

impl WindowMatch {
    fn matches(&self, title: &str) -> bool {
        match self {
            WindowMatch::Exact(t) => title == *t,
            WindowMatch::Prefix(p) => title.starts_with(p),
        }
    }

    pub fn text(&self) -> &'static str {
        match self {
            WindowMatch::Exact(t) | WindowMatch::Prefix(t) => t,
        }
    }
}

/// The four approved action groups (D-017).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Approval {
    StartAndLogIn,
    SearchAndOpenCompany,
    SwitchTabsAndOpenDetails,
    CloseWithCancel,
    /// Read the Master Listing by paging through its grid.
    ReadMasterListing,
    /// Read Personal Listing (Active) the same way, with Merge Row off.
    ReadPersonalListing,
    /// Export a report through its Preview to an XLS file.
    ExportListing,
}

#[derive(Debug, Clone, Copy)]
pub struct Permit {
    pub window: WindowMatch,
    pub target: Target,
    pub act: Act,
    pub approval: Approval,
}

const fn permit(window: WindowMatch, target: Target, act: Act, approval: Approval) -> Permit {
    Permit {
        window,
        target,
        act,
        approval,
    }
}

use Act::{
    ChooseListItem, ChooseToolbarItem, CloseList, FocusRow, Open, OpenList, OpenMenu, Press,
    RestoreWindow, ScrollGrid, SelectTab, SetCheckBox, SetText,
};
use Approval::{
    CloseWithCancel, ExportListing, ReadMasterListing, ReadPersonalListing, SearchAndOpenCompany,
    StartAndLogIn, SwitchTabsAndOpenDetails,
};
use Target::{Id, Name};

const LOGIN: WindowMatch = WindowMatch::Exact("Login to Superior ComSec");
const MAIN: WindowMatch = WindowMatch::Prefix("Superior ComSec");
const SEARCH: WindowMatch = WindowMatch::Exact("Search Company");
const EDIT: WindowMatch = WindowMatch::Exact("Edit Company");
const DIRECTOR: WindowMatch = WindowMatch::Exact("Director");
const SECRETARY: WindowMatch = WindowMatch::Exact("Secretary");
const MEMBER: WindowMatch = WindowMatch::Exact("Initial Member Info");
/// The detail window of a member that is a company (`lookup::CORPORATE_MEMBER_WINDOW`).
const CORPORATE_MEMBER: WindowMatch = WindowMatch::Exact("Allotment Info (for Company)");
/// The report export (listing.rs): the Preview, its XLS options, the standard Save As dialog,
/// the "Do you want to open this file?" question, and the PDF options (only to cancel them).
const PREVIEW: WindowMatch = WindowMatch::Exact("Preview");
const XLS_OPTIONS: WindowMatch = WindowMatch::Exact("XLS Export Options");
const SAVE_AS: WindowMatch = WindowMatch::Exact("Save As");
const EXPORT_PROMPT: WindowMatch = WindowMatch::Exact("Export");
const PDF_OPTIONS: WindowMatch = WindowMatch::Exact("PDF Export Options");
/// "<file> already exists. Do you want to replace it?": answered No only.
const CONFIRM_SAVE_AS: WindowMatch = WindowMatch::Exact("Confirm Save As");
/// ComSec's "cannot reach the database server" message (`comsec::SERVER_ERROR_TITLE`).
const SERVER_ERROR: WindowMatch = WindowMatch::Exact("Fatal Error");

/// Every permitted input. Anything not listed is refused.
pub const PERMITS: &[Permit] = &[
    // Start and log in.
    permit(LOGIN, Id("txtLoginName"), SetText, StartAndLogIn),
    permit(LOGIN, Id("txtPassword"), SetText, StartAndLogIn),
    permit(LOGIN, Id("btnLogin"), Press, StartAndLogIn),
    // Un-minimize ComSec before working (part of starting and logging in).
    permit(LOGIN, Name(WHOLE_WINDOW), RestoreWindow, StartAndLogIn),
    permit(MAIN, Name(WHOLE_WINDOW), RestoreWindow, StartAndLogIn),
    // Close ComSec's "cannot reach the database server" message, which only reports the
    // error (the ComSec server PC is sometimes off). The worker presses
    // it only after checking the message is that one (`comsec::is_server_error`).
    permit(SERVER_ERROR, Name("OK"), Press, StartAndLogIn),
    // Search for a company and open it.
    permit(MAIN, Name("Search Company"), Open, SearchAndOpenCompany),
    permit(SEARCH, Id("txtName"), SetText, SearchAndOpenCompany),
    permit(SEARCH, Id("txtReferenceNo"), SetText, SearchAndOpenCompany),
    permit(
        SEARCH,
        Id("txtBusRegisterNo0"),
        SetText,
        SearchAndOpenCompany,
    ),
    permit(
        SEARCH,
        Id("txtBusRegisterNo1"),
        SetText,
        SearchAndOpenCompany,
    ),
    permit(
        SEARCH,
        Id("txtNewBusRegisterNumber"),
        SetText,
        SearchAndOpenCompany,
    ),
    // Company Status filter: set to "-All-" from its list so inactive companies are found
    // ("Search for non-active as well"). The box takes no typing.
    permit(SEARCH, Id("cbCompanyStatus"), OpenList, SearchAndOpenCompany),
    permit(
        SEARCH,
        Id("cbCompanyStatus"),
        ChooseListItem,
        SearchAndOpenCompany,
    ),
    permit(SEARCH, Id("cbCompanyStatus"), CloseList, SearchAndOpenCompany),
    permit(SEARCH, Id("btnSearch"), Press, SearchAndOpenCompany),
    permit(SEARCH, Id("btnSelect"), Press, SearchAndOpenCompany),
    // Select only makes the company current; its side-panel link opens Edit Company.
    permit(MAIN, Name("Company Info"), Open, SearchAndOpenCompany),
    // Switch Edit Company tabs and open director/secretary details.
    permit(
        EDIT,
        Name("Company Info"),
        SelectTab,
        SwitchTabsAndOpenDetails,
    ),
    permit(EDIT, Name("Address"), SelectTab, SwitchTabsAndOpenDetails),
    permit(EDIT, Name("Director"), SelectTab, SwitchTabsAndOpenDetails),
    permit(EDIT, Name("Secretary"), SelectTab, SwitchTabsAndOpenDetails),
    // Members, for the BO reminder letters.
    permit(EDIT, Name("Member"), SelectTab, SwitchTabsAndOpenDetails),
    permit(EDIT, Id("dgDirectors"), FocusRow, SwitchTabsAndOpenDetails),
    permit(EDIT, Id("dgSecretarys"), FocusRow, SwitchTabsAndOpenDetails),
    permit(
        EDIT,
        Id("gridControlMember"),
        FocusRow,
        SwitchTabsAndOpenDetails,
    ),
    permit(EDIT, Name("View"), Open, SwitchTabsAndOpenDetails),
    // Close with Cancel (never Save).
    permit(SEARCH, Id("btnCancel"), Press, CloseWithCancel),
    permit(EDIT, Id("btnCancel"), Press, CloseWithCancel),
    permit(DIRECTOR, Name("Cancel"), Press, CloseWithCancel),
    permit(SECRETARY, Name("Cancel"), Press, CloseWithCancel),
    permit(MEMBER, Name("Cancel"), Press, CloseWithCancel),
    permit(CORPORATE_MEMBER, Name("Cancel"), Press, CloseWithCancel),
    // Read the Master Listing by paging through its grid (FIELD_MAP.md).
    // The main window hosts Master Listing, so its controls are in MAIN.
    permit(
        MAIN,
        Name("Report/Master Listing"),
        OpenMenu,
        ReadMasterListing,
    ),
    permit(MAIN, Id("btnSearch"), Press, ReadMasterListing),
    permit(MAIN, Id("btnClose"), Press, ReadMasterListing),
    permit(MAIN, Id("gridControl1"), ScrollGrid, ReadMasterListing),
    // Personal Listing (Active): every director, member and secretary of every company
    //. It uses the same Search, Close and grid as Master Listing (above);
    // Merge Row is unticked so each row is one person in one company.
    permit(
        MAIN,
        Name("Report/Personal Listing (Active)"),
        OpenMenu,
        ReadPersonalListing,
    ),
    permit(MAIN, Id("chkMergeRow"), SetCheckBox, ReadPersonalListing),
    // Export a report through its Preview to an XLS file in the worker's own folder.
    // Save As saves only that file; no ComSec record is saved or changed.
    permit(MAIN, Id("btnPreview"), Open, ExportListing),
    permit(
        PREVIEW,
        Name("Export Document.../XLS File"),
        ChooseToolbarItem,
        ExportListing,
    ),
    permit(PREVIEW, Id("Close"), Press, ExportListing),
    permit(XLS_OPTIONS, Id("btnOK"), Open, ExportListing),
    permit(XLS_OPTIONS, Id("btnCancel"), Press, ExportListing),
    // The standard Save As dialog: the file name box, Save (button 1) and Cancel (2).
    permit(SAVE_AS, Id("1001"), SetText, ExportListing),
    permit(SAVE_AS, Id("1"), Open, ExportListing),
    permit(SAVE_AS, Id("2"), Press, ExportListing),
    permit(EXPORT_PROMPT, Name("&No"), Press, ExportListing),
    // Only to cancel a PDF export opened by mistake.
    permit(PDF_OPTIONS, Id("btnCancel"), Press, ExportListing),
    // Never replace an existing file: answer No (button 7 of the standard message box).
    permit(CONFIRM_SAVE_AS, Id("CommandButton_7"), Press, ExportListing),
    permit(CONFIRM_SAVE_AS, Name("No"), Press, ExportListing),
];

/// One input to perform. Text values may be secret: they never appear in errors.
pub enum Request<'a> {
    SetText { id: &'a str, value: &'a BSTR },
    PressId { id: &'a str },
    PressNamed { name: &'a str },
    SelectTab { name: &'a str },
    FocusRow { grid_id: &'a str, row: usize },
    OpenList { id: &'a str },
    ChooseListItem { id: &'a str, item: &'a str, click: bool },
    CloseList { id: &'a str },
    /// A menu command by its path ("Report/Master Listing"), chosen directly: the main
    /// menu's items are exposed even while their menu is closed.
    MenuPath { path: &'a str },
    /// One of a grid's scroll buttons, by name (`SCROLL_BUTTONS`).
    ScrollGrid { grid_id: &'a str, button: &'a str },
    /// Restore the window if it is minimized.
    RestoreWindow,
    /// Set a check box to ticked (`on`) or unticked.
    SetCheckBox { id: &'a str, on: bool },
    /// An item of a toolbar button's drop-down, as "<button>/<item>".
    ToolbarItem { path: &'a str },
    /// Type text into a box character by character, as a person would (a standard Save As
    /// dialog ignores a name set directly). Permitted as SetText.
    TypeText { id: &'a str, value: &'a str },
}

impl Request<'_> {
    fn act(&self) -> Act {
        match self {
            Request::SetText { .. } | Request::TypeText { .. } => SetText,
            // Press or Open: the permit decides how the press is made.
            Request::PressId { .. } | Request::PressNamed { .. } => Press,
            Request::SelectTab { .. } => SelectTab,
            Request::FocusRow { .. } => FocusRow,
            Request::OpenList { .. } => OpenList,
            Request::ChooseListItem { .. } => ChooseListItem,
            Request::CloseList { .. } => CloseList,
            Request::MenuPath { .. } => OpenMenu,
            Request::ScrollGrid { .. } => ScrollGrid,
            Request::RestoreWindow => RestoreWindow,
            Request::SetCheckBox { .. } => SetCheckBox,
            Request::ToolbarItem { .. } => ChooseToolbarItem,
        }
    }

    fn target_matches(&self, target: &Target) -> bool {
        match (self, target) {
            (Request::SetText { id, .. }, Id(t))
            | (Request::TypeText { id, .. }, Id(t))
            | (Request::PressId { id }, Id(t)) => id == t,
            (Request::FocusRow { grid_id, .. }, Id(t)) => grid_id == t,
            (Request::OpenList { id }, Id(t))
            | (Request::ChooseListItem { id, .. }, Id(t))
            | (Request::CloseList { id }, Id(t)) => id == t,
            (Request::PressNamed { name }, Name(t))
            | (Request::SelectTab { name }, Name(t))
            | (Request::MenuPath { path: name }, Name(t)) => name == t,
            (Request::ScrollGrid { grid_id, .. }, Id(t)) => grid_id == t,
            (Request::RestoreWindow, Name(t)) => *t == WHOLE_WINDOW,
            (Request::SetCheckBox { id, .. }, Id(t)) => id == t,
            (Request::ToolbarItem { path }, Name(t)) => path == t,
            _ => false,
        }
    }

    fn describe(&self) -> String {
        match self {
            Request::SetText { id, .. } | Request::TypeText { id, .. } => format!("type into {id}"),
            Request::PressId { id } => format!("press {id}"),
            Request::PressNamed { name } => format!("press \"{name}\""),
            Request::SelectTab { name } => format!("select tab \"{name}\""),
            Request::FocusRow { grid_id, row } => format!("focus row {row} of {grid_id}"),
            Request::OpenList { id } => format!("open the list of {id}"),
            Request::ChooseListItem { id, item, click } => format!(
                "choose \"{item}\" in the list of {id}{}",
                if *click { " (click)" } else { "" }
            ),
            Request::CloseList { id } => format!("close the list of {id}"),
            Request::MenuPath { path } => format!("choose menu \"{path}\""),
            Request::ScrollGrid { grid_id, button } => format!("press \"{button}\" on {grid_id}"),
            Request::RestoreWindow => "restore the window".to_string(),
            Request::SetCheckBox { id, on } => {
                format!("{} {id}", if *on { "tick" } else { "untick" })
            }
            Request::ToolbarItem { path } => format!("choose toolbar item \"{path}\""),
        }
    }
}

fn check(hwnd: HWND, request: &Request) -> Result<&'static Permit, String> {
    let title = window_title(hwnd);
    PERMITS
        .iter()
        .find(|p| {
            let act_matches = p.act == request.act() || (p.act == Open && request.act() == Press);
            p.window.matches(&title) && act_matches && request.target_matches(&p.target)
        })
        .ok_or_else(|| {
            format!(
                "refused: {} in window \"{title}\" is not a permitted action (D-017)",
                request.describe()
            )
        })
}

/// Performs one permitted input in the window `hwnd`.
pub fn perform(automation: &IUIAutomation, hwnd: HWND, request: Request) -> Result<(), String> {
    let permit = check(hwnd, &request)?;
    let what = request.describe();
    let opens_modal = permit.act == Open;
    unsafe {
        match request {
            Request::SetText { id, value } => {
                let element = find_by_automation_id(automation, hwnd, id)?;
                element
                    .GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId)
                    .and_then(|p| p.SetValue(value))
                    .map_err(|e| format!("could not {what}: {e}"))
            }
            Request::TypeText { id, value } => {
                let element = find_by_automation_id(automation, hwnd, id)?;
                let edit = element
                    .CurrentNativeWindowHandle()
                    .ok()
                    .filter(|h| !h.is_invalid())
                    .ok_or_else(|| format!("could not {what}: the box has no window"))?;
                let pattern = element
                    .GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId)
                    .map_err(|e| format!("could not {what}: {e}"))?;
                // Clear it, then type each character (WM_CHAR), as the keyboard would.
                pattern.SetValue(&BSTR::new()).map_err(|e| format!("could not {what}: {e}"))?;
                for unit in value.encode_utf16() {
                    PostMessageW(Some(edit), WM_CHAR, WPARAM(usize::from(unit)), LPARAM(1))
                        .map_err(|e| format!("could not {what}: {e}"))?;
                }
                // Typed when the box shows exactly the text.
                for _ in 0..50 {
                    thread::sleep(Duration::from_millis(100));
                    if pattern.CurrentValue().map(|v| v.to_string()).ok().as_deref() == Some(value) {
                        return Ok(());
                    }
                }
                Err(format!("could not {what}: the box does not show the typed text"))
            }
            Request::PressId { id } => {
                let element = find_button_by_id(automation, hwnd, id)
                    .or_else(|_| find_by_automation_id(automation, hwnd, id))?;
                if opens_modal {
                    open(&element, &what)
                } else {
                    press(&element, &what)
                }
            }
            Request::PressNamed { name } => {
                let element = find_named(
                    automation,
                    hwnd,
                    name,
                    &[UIA_ButtonControlTypeId.0, UIA_HyperlinkControlTypeId.0],
                )?;
                if opens_modal {
                    open(&element, &what)
                } else {
                    press(&element, &what)
                }
            }
            Request::SelectTab { name } => {
                let element = find_named(automation, hwnd, name, &[UIA_TabItemControlTypeId.0])?;
                element
                    .GetCurrentPatternAs::<IUIAutomationSelectionItemPattern>(
                        UIA_SelectionItemPatternId,
                    )
                    .and_then(|p| p.Select())
                    .map_err(|e| format!("could not {what}: {e}"))
            }
            Request::FocusRow { grid_id, row } => focus_row(automation, hwnd, grid_id, row, &what),
            Request::OpenList { id } => {
                let editor = find_by_automation_id(automation, hwnd, id)?;
                // Through MSAA in the background, in case the list opens modally.
                open(&editor_button(automation, &editor, "Open")?, &what)
            }
            Request::CloseList { id } => close_list(automation, hwnd, id, &what),
            Request::RestoreWindow => {
                if IsIconic(hwnd).as_bool() {
                    let _ = ShowWindow(hwnd, SW_RESTORE);
                    thread::sleep(Duration::from_millis(1500));
                }
                Ok(())
            }
            Request::MenuPath { path } => {
                let segments: Vec<&str> = path.split('/').collect();
                open(&find_menu_item(automation, hwnd, &segments, &what)?, &what)
            }
            Request::ToolbarItem { path } => {
                let (button, item) = path
                    .split_once('/')
                    .ok_or_else(|| format!("refused: \"{path}\" is not \"<button>/<item>\""))?;
                let owner = find_named(automation, hwnd, button, &[UIA_ButtonControlTypeId.0])?;
                let by_name = automation
                    .CreatePropertyCondition(UIA_NamePropertyId, &VARIANT::from(item))
                    .map_err(|e| e.to_string())?;
                let found = owner
                    .FindAll(TreeScope_Descendants, &by_name)
                    .map_err(|e| e.to_string())?;
                let element = (0..found.Length().unwrap_or(0))
                    .filter_map(|i| found.GetElement(i).ok())
                    .find(|e| {
                        e.CurrentControlType().map(|c| c.0).unwrap_or(0) == UIA_MenuItemControlTypeId.0
                    })
                    .ok_or_else(|| format!("could not {what}: \"{button}\" has no item \"{item}\""))?;
                open(&element, &what)
            }
            Request::SetCheckBox { id, on } => {
                let element = find_by_automation_id(automation, hwnd, id)?;
                let toggle = element
                    .GetCurrentPatternAs::<IUIAutomationTogglePattern>(UIA_TogglePatternId)
                    .map_err(|e| format!("could not {what}: {e}"))?;
                let state = toggle
                    .CurrentToggleState()
                    .map_err(|e| format!("could not {what}: {e}"))?;
                if (state == ToggleState_On) != on {
                    toggle.Toggle().map_err(|e| format!("could not {what}: {e}"))?;
                }
                Ok(())
            }
            Request::ScrollGrid { grid_id, button } => {
                if !SCROLL_BUTTONS.contains(&button) {
                    return Err(format!("refused: \"{button}\" is not a scroll button (D-017)"));
                }
                let grid = find_by_automation_id(automation, hwnd, grid_id)?;
                let by_name = automation
                    .CreatePropertyCondition(UIA_NamePropertyId, &VARIANT::from(button))
                    .map_err(|e| e.to_string())?;
                let found = grid
                    .FindAll(TreeScope_Descendants, &by_name)
                    .map_err(|e| e.to_string())?;
                let element = (0..found.Length().unwrap_or(0))
                    .filter_map(|i| found.GetElement(i).ok())
                    .find(|e| {
                        e.CurrentControlType().map(|c| c.0).unwrap_or(0) == UIA_ButtonControlTypeId.0
                    })
                    .ok_or_else(|| format!("could not {what}: the grid has no \"{button}\" button"))?;
                press(&element, &what)
            }
            Request::ChooseListItem { id, item, click } => {
                choose_list_item(automation, hwnd, id, item, click, &what)
            }
        }
    }
}

/// MSAA state bits that mark the current row: focused (DevExpress) or selected
/// (DataGridView).
const ROW_CURRENT: u32 = 0x0000_0004 | 0x0000_0002;

/// Makes `row` the current row of a grid and confirms it from the row's MSAA state.
///
/// Grids differ. ComSec's DevExpress grids ignore MSAA select, but each cell's default
/// action is "Focus" and each non-current row's is "Activate" (observed on the AI PC).
/// A WinForms DataGridView accepts MSAA select. So the methods are tried in
/// turn and the row's state is read after each; it only counts once the row is marked
/// focused or selected. Default actions use the background MSAA call (`open`) in case one
/// opens a window.
unsafe fn focus_row(
    automation: &IUIAutomation,
    hwnd: HWND,
    grid_id: &str,
    row: usize,
    what: &str,
) -> Result<(), String> {
    let legacy = |e: &IUIAutomationElement| unsafe {
        e.GetCurrentPatternAs::<IUIAutomationLegacyIAccessiblePattern>(
            UIA_LegacyIAccessiblePatternId,
        )
        .ok()
    };
    let current_row = || -> Result<IUIAutomationElement, String> {
        let grid = find_by_automation_id(automation, hwnd, grid_id)?;
        let rows = grid_rows(automation, &grid)?;
        rows.get(row)
            .cloned()
            .ok_or_else(|| format!("could not {what}: the grid has {} rows", rows.len()))
    };
    let is_current = || -> bool {
        current_row()
            .ok()
            .and_then(|r| legacy(&r))
            .and_then(|p| unsafe { p.CurrentState() }.ok())
            .is_some_and(|state| state & ROW_CURRENT != 0)
    };
    if is_current() {
        return Ok(());
    }
    let element = current_row()?;
    let settle = || thread::sleep(Duration::from_millis(400));

    // 1. UIA SelectionItem, where the grid offers it.
    if let Ok(p) = unsafe {
        element.GetCurrentPatternAs::<IUIAutomationSelectionItemPattern>(UIA_SelectionItemPatternId)
    } && unsafe { p.Select() }.is_ok()
    {
        settle();
        if is_current() {
            return Ok(());
        }
    }
    // 2. A cell whose MSAA default action is "Focus" (DevExpress).
    let all = unsafe { automation.CreateTrueCondition() }.map_err(|e| e.to_string())?;
    if let Ok(cells) = unsafe { element.FindAll(TreeScope_Children, &all) } {
        let first_focusable = (0..unsafe { cells.Length() }.unwrap_or(0))
            .filter_map(|i| unsafe { cells.GetElement(i) }.ok())
            .find(|c| {
                legacy(c)
                    .and_then(|p| unsafe { p.CurrentDefaultAction() }.ok())
                    .is_some_and(|a| a == "Focus")
            });
        if let Some(cell) = first_focusable
            && unsafe { open(&cell, what) }.is_ok()
        {
            settle();
            if is_current() {
                return Ok(());
            }
        }
    }
    // 3. The row's own MSAA default action, if it is "Activate" (DevExpress).
    if legacy(&element)
        .and_then(|p| unsafe { p.CurrentDefaultAction() }.ok())
        .is_some_and(|a| a == "Activate")
        && unsafe { open(&element, what) }.is_ok()
    {
        settle();
        if is_current() {
            return Ok(());
        }
    }
    // 4. MSAA select (WinForms DataGridView).
    if let Some(p) = legacy(&current_row()?)
        && unsafe { p.Select(SELFLAG_TAKEFOCUS | SELFLAG_TAKESELECTION) }.is_ok()
    {
        settle();
        if is_current() {
            return Ok(());
        }
    }
    Err(format!(
        "could not {what}: the row did not become the current row"
    ))
}

/// The MenuItem at `path`, found top-down as a person opens menus: a MenuItem named like
/// the first segment anywhere in the window, then one named like the next segment inside
/// it, and so on. Toolbar buttons and items of other menus with the same name do not
/// match. "…" and "..." compare equal.
///
/// Top-down because the Preview's menus (DevExpress, bridged from MSAA) list their children
/// but do not always report their parent (comsec-worker 0.6.0 on the AI PC). A submenu that
/// has been opened may show its items only in its own popup window (untitled, same
/// process), so a segment not found inside the window is looked for there.
fn find_menu_item(
    automation: &IUIAutomation,
    hwnd: HWND,
    path: &[&str],
    what: &str,
) -> Result<IUIAutomationElement, String> {
    let norm = |s: &str| s.replace('\u{2026}', "...").trim().to_string();
    unsafe {
        let menu_items = automation
            .CreatePropertyCondition(
                UIA_ControlTypePropertyId,
                &VARIANT::from(UIA_MenuItemControlTypeId.0),
            )
            .map_err(|e| e.to_string())?;
        let items_in = |scope: &IUIAutomationElement| -> Vec<IUIAutomationElement> {
            scope
                .FindAll(TreeScope_Descendants, &menu_items)
                .map(|all| {
                    (0..all.Length().unwrap_or(0))
                        .filter_map(|i| all.GetElement(i).ok())
                        .collect()
                })
                .unwrap_or_default()
        };
        let named = |items: &[IUIAutomationElement], wanted: &str| {
            items
                .iter()
                .find(|item| {
                    item.CurrentName()
                        .is_ok_and(|name| norm(&name.to_string()) == wanted)
                })
                .cloned()
        };
        let mut scope = automation
            .ElementFromHandle(hwnd)
            .map_err(|e| format!("window not accessible: {e}"))?;
        for (depth, segment) in path.iter().enumerate() {
            let wanted = norm(segment);
            let inside = items_in(&scope);
            if let Some(found) = named(&inside, &wanted) {
                scope = found;
                continue;
            }
            // An opened submenu's popup window (untitled, same process, on top).
            let pid = window_pid(hwnd);
            let popup = crate::win32::list_top_level(false)
                .into_iter()
                .filter(|w| {
                    w.pid == pid
                        && w.title.is_empty()
                        && !matches!(w.class_name.as_str(), "#32770" | "SysShadow")
                })
                .filter_map(|w| automation.ElementFromHandle(hwnd_from_usize(w.handle)).ok())
                .find_map(|root| named(&items_in(&root), &wanted));
            if let Some(found) = popup {
                scope = found;
                continue;
            }
            let seen: Vec<String> = inside
                .iter()
                .take(20)
                .filter_map(|i| i.CurrentName().ok().map(|n| n.to_string()))
                .collect();
            return Err(format!(
                "could not {what}: no menu item \"{}\" (menu items under \"{}\": {})",
                path[..=depth].join("/"),
                if depth == 0 { "the window".to_string() } else { path[..depth].join("/") },
                if seen.is_empty() { "none".to_string() } else { seen.join(", ") }
            ));
        }
        Ok(scope)
    }
}

/// A lookup editor's own drop-down button: "Open" while the list is closed, "Close"
/// while it is open.
fn editor_button(
    automation: &IUIAutomation,
    editor: &IUIAutomationElement,
    name: &str,
) -> Result<IUIAutomationElement, String> {
    unsafe {
        let by_name = automation
            .CreatePropertyCondition(UIA_NamePropertyId, &VARIANT::from(name))
            .map_err(|e| e.to_string())?;
        let found = editor
            .FindAll(TreeScope_Children, &by_name)
            .map_err(|e| e.to_string())?;
        for i in 0..found.Length().unwrap_or(0) {
            if let Ok(element) = found.GetElement(i)
                && element.CurrentControlType().map(|c| c.0).unwrap_or(0) == UIA_ButtonControlTypeId.0
            {
                return Ok(element);
            }
        }
    }
    Err(format!("the editor has no \"{name}\" button"))
}

/// Chooses `item` in the open drop-down list of the editor `id` and waits for the list
/// to close. The caller reads the editor back to confirm the choice.
///
/// The list is a separate untitled window below the editor. Each row ("Row N", MSAA
/// default action "Activate") holds one DataItem whose value is the item's text, with UIA
/// Invoke and MSAA "Activate" (observed on the AI PC). Invoking an item
/// closes the list but keeps the *highlighted* row (0.5.1 left "Active" in place), so:
/// - `click: false` highlights the item's row first (MSAA "Activate" on the row, then on
///   the item), checks the row is focused, then invokes the item;
/// - `click: true` posts a left click on the item to the list window, as a person's click
///   would arrive (the mouse pointer does not move).
unsafe fn choose_list_item(
    automation: &IUIAutomation,
    hwnd: HWND,
    id: &str,
    item: &str,
    click: bool,
    what: &str,
) -> Result<(), String> {
    let editor = find_by_automation_id(automation, hwnd, id)?;
    let r = unsafe { editor.CurrentBoundingRectangle() }.map_err(|e| e.to_string())?;
    let rect = Rect {
        left: r.left,
        top: r.top,
        right: r.right,
        bottom: r.bottom,
    };
    let pid = window_pid(hwnd);
    let popup = crate::comsec::dropdown_popup(pid, &rect)
        .ok_or_else(|| format!("could not {what}: the list is not open"))?;
    let list = hwnd_from_usize(popup.handle);
    let cell = unsafe {
        let root = automation
            .ElementFromHandle(list)
            .map_err(|e| format!("could not {what}: {e}"))?;
        let all = automation.CreateTrueCondition().map_err(|e| e.to_string())?;
        let nodes = root
            .FindAll(TreeScope_Descendants, &all)
            .map_err(|e| e.to_string())?;
        (0..nodes.Length().unwrap_or(0))
            .filter_map(|i| nodes.GetElement(i).ok())
            .find(|e| {
                e.GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId)
                    .and_then(|p| p.CurrentValue())
                    .is_ok_and(|v| v == item)
            })
            .ok_or_else(|| format!("could not {what}: the list has no \"{item}\""))?
    };
    let is_open = || crate::comsec::dropdown_popup(pid, &rect).is_some();
    let closed = || {
        for _ in 0..8 {
            thread::sleep(Duration::from_millis(250));
            if !is_open() {
                return true;
            }
        }
        false
    };

    if click {
        let r = unsafe { cell.CurrentBoundingRectangle() }.map_err(|e| e.to_string())?;
        let mut point = POINT {
            x: (r.left + r.right) / 2,
            y: (r.top + r.bottom) / 2,
        };
        unsafe {
            let _ = ScreenToClient(list, &mut point);
            let at = LPARAM((((point.y as u32 & 0xFFFF) << 16) | (point.x as u32 & 0xFFFF)) as isize);
            for (message, keys) in [
                (WM_MOUSEMOVE, 0usize),
                (WM_LBUTTONDOWN, MK_LBUTTON),
                (WM_LBUTTONUP, 0),
            ] {
                PostMessageW(Some(list), message, WPARAM(keys), at)
                    .map_err(|e| format!("could not {what}: {e}"))?;
                thread::sleep(Duration::from_millis(60));
            }
        }
        return if closed() {
            Ok(())
        } else {
            Err(format!("could not {what}: the list stayed open after the click"))
        };
    }

    let row = unsafe {
        automation
            .RawViewWalker()
            .and_then(|w| w.GetParentElement(&cell))
            .map_err(|e| format!("could not {what}: {e}"))?
    };
    let focused = || unsafe {
        row.GetCurrentPatternAs::<IUIAutomationLegacyIAccessiblePattern>(
            UIA_LegacyIAccessiblePatternId,
        )
        .and_then(|p| p.CurrentState())
        .is_ok_and(|state| state & ROW_CURRENT != 0)
    };
    for target in [&row, &cell] {
        if focused() || !is_open() {
            break;
        }
        let _ = unsafe { open(target, what) };
        thread::sleep(Duration::from_millis(400));
    }
    if !is_open() {
        // Activating the row may itself accept it and close the list.
        return Ok(());
    }
    if !focused() {
        return Err(format!("could not {what}: the item's row did not become highlighted"));
    }
    if let Ok(p) =
        unsafe { cell.GetCurrentPatternAs::<IUIAutomationInvokePattern>(UIA_InvokePatternId) }
    {
        let _ = unsafe { p.Invoke() };
    }
    if closed() {
        Ok(())
    } else {
        Err(format!("could not {what}: the list stayed open"))
    }
}

/// Closes the editor's open drop-down list without choosing: the editor's "Close" button
/// through MSAA (as the openers are pressed), then Esc sent to the list window.
unsafe fn close_list(
    automation: &IUIAutomation,
    hwnd: HWND,
    id: &str,
    what: &str,
) -> Result<(), String> {
    let editor = find_by_automation_id(automation, hwnd, id)?;
    let r = unsafe { editor.CurrentBoundingRectangle() }.map_err(|e| e.to_string())?;
    let rect = Rect {
        left: r.left,
        top: r.top,
        right: r.right,
        bottom: r.bottom,
    };
    let pid = window_pid(hwnd);
    let open_list = || crate::comsec::dropdown_popup(pid, &rect);
    let wait_closed = || {
        for _ in 0..6 {
            thread::sleep(Duration::from_millis(250));
            if open_list().is_none() {
                return true;
            }
        }
        false
    };
    if open_list().is_none() {
        return Ok(());
    }
    if let Ok(button) = editor_button(automation, &editor, "Close")
        && unsafe { open(&button, what) }.is_ok()
        && wait_closed()
    {
        return Ok(());
    }
    if let Some(list) = open_list() {
        let list = hwnd_from_usize(list.handle);
        unsafe {
            for message in [WM_KEYDOWN, WM_KEYUP] {
                PostMessageW(Some(list), message, WPARAM(VK_ESCAPE), LPARAM(0))
                    .map_err(|e| format!("could not {what}: {e}"))?;
            }
        }
        if wait_closed() {
            return Ok(());
        }
    }
    Err(format!("could not {what}: the list stayed open"))
}

/// Virtual-key code of Esc.
const VK_ESCAPE: usize = 0x1B;

/// MSAA/Win32 left-button flag for a posted mouse message.
const MK_LBUTTON: usize = 0x0001;

/// A permitted press with UIA Invoke.
unsafe fn press(element: &IUIAutomationElement, what: &str) -> Result<(), String> {
    let result = unsafe {
        element
            .GetCurrentPatternAs::<IUIAutomationInvokePattern>(UIA_InvokePatternId)
            .and_then(|p| p.Invoke())
    };
    match result {
        Ok(()) => Ok(()),
        // UIA "target not responding" (0x80040201) or timeout (UIA_E_TIMEOUT): the press
        // was delivered but the handler has not returned. The caller verifies the outcome.
        Err(e) if matches!(e.code().0 as u32, 0x8004_0201 | 0x8013_1505) => Ok(()),
        Err(e) => Err(format!("could not {what}: {e}")),
    }
}

/// How long to wait for an opener's default action to return before assuming it opened a
/// modal window (it then returns only when that window closes).
const OPEN_GRACE: Duration = Duration::from_millis(1500);

/// Presses a control that opens a modal window, through MSAA's default action on a
/// background thread.
///
/// ComSec opens Search Company, Edit Company and the person windows as modal dialogs. A
/// UI Automation Invoke does not return until that dialog closes, and while ComSec is
/// handling it, ComSec answers no UI Automation request from any process (observed on
/// the AI PC and confirmed with a separate helper process). The MSAA default
/// action is the same press delivered as a plain COM call, outside UI Automation, so the
/// worker can keep reading and typing in the dialog while the call waits. The caller
/// verifies the expected window appears.
unsafe fn open(element: &IUIAutomationElement, what: &str) -> Result<(), String> {
    let msaa = unsafe {
        element
            .GetCurrentPatternAs::<IUIAutomationLegacyIAccessiblePattern>(
                UIA_LegacyIAccessiblePatternId,
            )
            .and_then(|legacy| Ok((legacy.GetIAccessible()?, legacy.CurrentChildId().unwrap_or(0))))
    };
    // Standard Windows dialogs (Save As) give UI Automation no MSAA object (an empty one,
    // reported as "The operation completed successfully"): press through
    // UIA Invoke instead, also on a background thread.
    let Ok((accessible, child)) = msaa else {
        return unsafe { invoke_in_background(element, what) };
    };
    let agile = AgileReference::new(&accessible).map_err(|e| format!("could not {what}: {e}"))?;
    let (sender, receiver) = mpsc::channel();
    thread::spawn(move || {
        let result = unsafe {
            let _ = CoInitializeEx(None, COINIT_MULTITHREADED);
            agile
                .resolve()
                .and_then(|a| a.accDoDefaultAction(&VARIANT::from(child)))
        };
        let _ = sender.send(result.map_err(|e| e.to_string()));
    });
    match receiver.recv_timeout(OPEN_GRACE) {
        Ok(Ok(())) => Ok(()),
        Ok(Err(e)) => Err(format!("could not {what}: {e}")),
        // Still inside the action: the modal window is open.
        Err(_) => Ok(()),
    }
}

/// UIA Invoke on a background thread, for a press that opens a modal window or starts
/// long work, when the control has no MSAA object (see `open`).
unsafe fn invoke_in_background(element: &IUIAutomationElement, what: &str) -> Result<(), String> {
    let agile = AgileReference::new(element).map_err(|e| format!("could not {what}: {e}"))?;
    let (sender, receiver) = mpsc::channel();
    thread::spawn(move || {
        let result = unsafe {
            let _ = CoInitializeEx(None, COINIT_MULTITHREADED);
            agile.resolve().and_then(|e| {
                e.GetCurrentPatternAs::<IUIAutomationInvokePattern>(UIA_InvokePatternId)?
                    .Invoke()
            })
        };
        let _ = sender.send(result.map_err(|e| (e.code().0 as u32, e.to_string())));
    });
    match receiver.recv_timeout(OPEN_GRACE) {
        Ok(Ok(())) => Ok(()),
        // Delivered, but the handler has not returned (target not responding / timeout).
        Ok(Err((code, _))) if matches!(code, 0x8004_0201 | 0x8013_1505) => Ok(()),
        Ok(Err((_, e))) => Err(format!("could not {what}: {e}")),
        // Still inside the action: the modal window is open.
        Err(_) => Ok(()),
    }
}

/// The first button with this AutomationId (a standard dialog can also give the id to other
/// elements, e.g. items of its file list).
fn find_button_by_id(
    automation: &IUIAutomation,
    hwnd: HWND,
    id: &str,
) -> Result<IUIAutomationElement, String> {
    unsafe {
        let root = automation
            .ElementFromHandle(hwnd)
            .map_err(|e| format!("window not accessible: {e}"))?;
        let by_id = automation
            .CreatePropertyCondition(UIA_AutomationIdPropertyId, &VARIANT::from(id))
            .map_err(|e| e.to_string())?;
        let button = automation
            .CreatePropertyCondition(UIA_ControlTypePropertyId, &VARIANT::from(UIA_ButtonControlTypeId.0))
            .map_err(|e| e.to_string())?;
        let both = automation.CreateAndCondition(&by_id, &button).map_err(|e| e.to_string())?;
        root.FindFirst(TreeScope_Descendants, &both)
            .map_err(|e| format!("button {id} not found: {e}"))
    }
}

/// First descendant with exactly this UIA name and one of the given control types.
fn find_named(
    automation: &IUIAutomation,
    hwnd: HWND,
    name: &str,
    types: &[i32],
) -> Result<IUIAutomationElement, String> {
    unsafe {
        let root = automation
            .ElementFromHandle(hwnd)
            .map_err(|e| format!("window not accessible: {e}"))?;
        let by_name = automation
            .CreatePropertyCondition(UIA_NamePropertyId, &VARIANT::from(name))
            .map_err(|e| e.to_string())?;
        let found = root
            .FindAll(TreeScope_Descendants, &by_name)
            .map_err(|e| e.to_string())?;
        for i in 0..found.Length().unwrap_or(0) {
            let Ok(element) = found.GetElement(i) else {
                continue;
            };
            let ct = element.CurrentControlType().map(|c| c.0).unwrap_or(0);
            if types.contains(&ct) {
                return Ok(element);
            }
        }
        Err(format!(
            "no {} named \"{name}\" in this window",
            types
                .iter()
                .map(|t| control_type_name(*t))
                .collect::<Vec<_>>()
                .join("/")
        ))
    }
}

/// The data rows of a grid, in order: children that contain cells (skips header rows and
/// DevExpress's "Group Panel").
fn grid_rows(
    automation: &IUIAutomation,
    grid: &IUIAutomationElement,
) -> Result<Vec<IUIAutomationElement>, String> {
    unsafe {
        let all = automation
            .CreateTrueCondition()
            .map_err(|e| e.to_string())?;
        let children = grid
            .FindAll(TreeScope_Children, &all)
            .map_err(|e| e.to_string())?;
        let data_item = automation
            .CreatePropertyCondition(
                UIA_ControlTypePropertyId,
                &VARIANT::from(control_type_id("DataItem")),
            )
            .map_err(|e| e.to_string())?;
        let mut rows = collect_rows(&children, &data_item);
        if rows.is_empty() {
            // Some grids nest rows one level down (e.g. under a data panel).
            let deeper = grid
                .FindAll(TreeScope_Descendants, &all)
                .map_err(|e| e.to_string())?;
            rows = collect_rows(&deeper, &data_item);
        }
        Ok(rows)
    }
}

unsafe fn collect_rows(
    candidates: &windows::Win32::UI::Accessibility::IUIAutomationElementArray,
    data_item: &windows::Win32::UI::Accessibility::IUIAutomationCondition,
) -> Vec<IUIAutomationElement> {
    let mut rows = Vec::new();
    unsafe {
        for i in 0..candidates.Length().unwrap_or(0) {
            let Ok(child) = candidates.GetElement(i) else {
                continue;
            };
            if child.FindFirst(TreeScope_Children, data_item).is_ok() {
                rows.push(child);
            }
        }
    }
    rows
}

fn control_type_id(name: &str) -> i32 {
    (50000..=50040)
        .find(|id| control_type_name(*id) == name)
        .unwrap_or(0)
}
