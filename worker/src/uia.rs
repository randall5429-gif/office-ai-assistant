//! Read-only UI Automation tree inspection.
//!
//! Each element is fetched with a cache request (one cross-process round trip for its
//! basic properties and pattern availability). Values are then read only from patterns
//! the element reports as available. Only property getters and pattern getters are
//! called; no pattern method that acts on the application is used.

use std::collections::HashSet;
use std::time::Instant;

use serde::Serialize;
use windows::Win32::Foundation::HWND;
use windows::Win32::System::Com::{
    CLSCTX_INPROC_SERVER, COINIT_MULTITHREADED, CoCreateInstance, CoInitializeEx,
};
use windows::Win32::System::Variant::{VARIANT, VT_BOOL};
use windows::Win32::UI::Accessibility::*;
use windows::core::{BSTR, Interface, Result};

use crate::clip;
use crate::win32::{Rect, hwnd_hex};

const STATE_SYSTEM_READONLY: u32 = 0x0000_0040;
const STATE_SYSTEM_PROTECTED: u32 = 0x2000_0000;

/// Pattern names and the cached property that says whether each is available.
const PATTERNS: &[(&str, UIA_PROPERTY_ID)] = &[
    ("Invoke", UIA_IsInvokePatternAvailablePropertyId),
    ("Selection", UIA_IsSelectionPatternAvailablePropertyId),
    ("Value", UIA_IsValuePatternAvailablePropertyId),
    ("RangeValue", UIA_IsRangeValuePatternAvailablePropertyId),
    ("Scroll", UIA_IsScrollPatternAvailablePropertyId),
    (
        "ExpandCollapse",
        UIA_IsExpandCollapsePatternAvailablePropertyId,
    ),
    ("Grid", UIA_IsGridPatternAvailablePropertyId),
    ("GridItem", UIA_IsGridItemPatternAvailablePropertyId),
    ("MultipleView", UIA_IsMultipleViewPatternAvailablePropertyId),
    ("Window", UIA_IsWindowPatternAvailablePropertyId),
    (
        "SelectionItem",
        UIA_IsSelectionItemPatternAvailablePropertyId,
    ),
    ("Dock", UIA_IsDockPatternAvailablePropertyId),
    ("Table", UIA_IsTablePatternAvailablePropertyId),
    ("TableItem", UIA_IsTableItemPatternAvailablePropertyId),
    ("Text", UIA_IsTextPatternAvailablePropertyId),
    ("Toggle", UIA_IsTogglePatternAvailablePropertyId),
    ("Transform", UIA_IsTransformPatternAvailablePropertyId),
    ("ScrollItem", UIA_IsScrollItemPatternAvailablePropertyId),
    (
        "LegacyIAccessible",
        UIA_IsLegacyIAccessiblePatternAvailablePropertyId,
    ),
    (
        "ItemContainer",
        UIA_IsItemContainerPatternAvailablePropertyId,
    ),
    (
        "VirtualizedItem",
        UIA_IsVirtualizedItemPatternAvailablePropertyId,
    ),
];

const BASE_PROPERTIES: &[UIA_PROPERTY_ID] = &[
    UIA_NamePropertyId,
    UIA_ControlTypePropertyId,
    UIA_AutomationIdPropertyId,
    UIA_ClassNamePropertyId,
    UIA_FrameworkIdPropertyId,
    UIA_BoundingRectanglePropertyId,
    UIA_IsEnabledPropertyId,
    UIA_IsOffscreenPropertyId,
    UIA_IsPasswordPropertyId,
    UIA_NativeWindowHandlePropertyId,
];

#[derive(Debug, Clone, Copy)]
pub struct Limits {
    pub max_depth: usize,
    pub max_nodes: usize,
    /// Children read per element; stops a long result grid from using the node budget.
    pub max_children: usize,
    pub grid_rows: usize,
    pub grid_cols: usize,
    pub max_text: usize,
}

#[derive(Debug, Serialize)]
pub struct UiaTree {
    pub view: &'static str,
    pub nodes: Vec<UiaNode>,
    /// True when `max_nodes` stopped the walk early.
    pub truncated: bool,
    pub max_depth_seen: usize,
    pub elapsed_ms: u128,
}

fn is_false(b: &bool) -> bool {
    !*b
}

#[derive(Debug, Default, Serialize)]
pub struct UiaNode {
    pub id: usize,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub parent: Option<usize>,
    pub depth: usize,
    pub control_type: &'static str,
    pub name: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub automation_id: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub class_name: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub framework_id: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub native_hwnd: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub rect: Option<Rect>,
    pub enabled: Option<bool>,
    pub offscreen: Option<bool>,
    #[serde(skip_serializing_if = "is_false")]
    pub is_password: bool,
    /// Inside a grid, table, list or tree: content is record data, not a form label.
    #[serde(skip_serializing_if = "is_false")]
    pub in_data_container: bool,
    pub patterns: Vec<&'static str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub value: Option<ValueRead>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub legacy: Option<LegacyRead>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub text: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub toggle_state: Option<&'static str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub expand_state: Option<&'static str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub selected: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub range_value: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub grid: Option<GridRead>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub table_headers: Option<Vec<String>>,
    pub child_count: usize,
    #[serde(skip_serializing_if = "is_false")]
    pub children_truncated: bool,
    /// A window inspected as its own target (e.g. an owned dialog): its subtree is not repeated here.
    #[serde(skip_serializing_if = "is_false")]
    pub separate_target: bool,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub errors: Vec<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct ValueRead {
    pub value: String,
    pub read_only: Option<bool>,
}

#[derive(Debug, Clone, Serialize)]
pub struct LegacyRead {
    pub name: String,
    pub value: String,
    pub role: u32,
    pub role_name: &'static str,
    pub state: String,
    pub read_only: bool,
    pub protected: bool,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub description: String,
    /// What MSAA says the control's default action is ("Press", "Focus", ...). Only read.
    #[serde(skip_serializing_if = "String::is_empty")]
    pub default_action: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct GridRead {
    pub rows: i32,
    pub columns: i32,
    /// First rows/columns read through GridPattern.GetItem, independent of tree children.
    pub sample: Vec<Vec<CellRead>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sample_error: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct CellRead {
    pub name: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub value: Option<String>,
}

/// Initializes COM (multithreaded) and creates the UI Automation client, with timeouts
/// so a busy target cannot block the caller indefinitely.
pub fn create_automation(
    connection_timeout_ms: u32,
    transaction_timeout_ms: u32,
) -> Result<IUIAutomation> {
    unsafe {
        CoInitializeEx(None, COINIT_MULTITHREADED).ok()?;
        let automation: IUIAutomation =
            match CoCreateInstance(&CUIAutomation8, None, CLSCTX_INPROC_SERVER) {
                Ok(a) => a,
                Err(_) => CoCreateInstance(&CUIAutomation, None, CLSCTX_INPROC_SERVER)?,
            };
        if let Ok(a2) = automation.cast::<IUIAutomation2>() {
            let _ = a2.SetConnectionTimeout(connection_timeout_ms);
            let _ = a2.SetTransactionTimeout(transaction_timeout_ms);
        }
        Ok(automation)
    }
}

/// First descendant of `hwnd`'s element whose AutomationId is `automation_id`. Read-only.
pub fn find_by_automation_id(
    automation: &IUIAutomation,
    hwnd: HWND,
    automation_id: &str,
) -> std::result::Result<IUIAutomationElement, String> {
    unsafe {
        let root = automation
            .ElementFromHandle(hwnd)
            .map_err(|e| format!("window not accessible: {e}"))?;
        let condition = automation
            .CreatePropertyCondition(UIA_AutomationIdPropertyId, &VARIANT::from(automation_id))
            .map_err(|e| format!("condition: {e}"))?;
        root.FindFirst(TreeScope_Descendants, &condition)
            .map_err(|e| format!("control {automation_id} not found: {e}"))
    }
}

/// The Value pattern's current value of `element`, if it has one. Read-only.
pub fn current_value(element: &IUIAutomationElement) -> Option<String> {
    unsafe {
        element
            .GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId)
            .and_then(|p| p.CurrentValue())
            .ok()
            .map(|b| b.to_string())
    }
}

pub struct Inspector {
    automation: IUIAutomation,
    walker: IUIAutomationTreeWalker,
    cache: IUIAutomationCacheRequest,
    limits: Limits,
    view: &'static str,
}

impl Inspector {
    pub fn new(
        control_view: bool,
        limits: Limits,
        connection_timeout_ms: u32,
        transaction_timeout_ms: u32,
    ) -> Result<Self> {
        let automation = create_automation(connection_timeout_ms, transaction_timeout_ms)?;
        unsafe {
            let walker = if control_view {
                automation.ControlViewWalker()?
            } else {
                automation.RawViewWalker()?
            };
            let cache = automation.CreateCacheRequest()?;
            for property in BASE_PROPERTIES {
                cache.AddProperty(*property)?;
            }
            for (_, property) in PATTERNS {
                cache.AddProperty(*property)?;
            }
            Ok(Inspector {
                automation,
                walker,
                cache,
                limits,
                view: if control_view { "control" } else { "raw" },
            })
        }
    }

    /// Walks the tree under `hwnd`. Elements whose native window is in `skip` (other
    /// targets, such as owned dialogs UIA nests under the main window) are not descended.
    pub fn inspect(
        &self,
        hwnd: HWND,
        skip: &HashSet<String>,
    ) -> std::result::Result<UiaTree, String> {
        let start = Instant::now();
        let root = unsafe {
            self.automation
                .ElementFromHandleBuildCache(hwnd, &self.cache)
        }
        .map_err(|e| format!("ElementFromHandle failed: {e}"))?;
        let mut tree = UiaTree {
            view: self.view,
            nodes: Vec::new(),
            truncated: false,
            max_depth_seen: 0,
            elapsed_ms: 0,
        };
        self.visit(&root, None, 0, false, skip, &mut tree);
        tree.elapsed_ms = start.elapsed().as_millis();
        Ok(tree)
    }

    fn visit(
        &self,
        element: &IUIAutomationElement,
        parent: Option<usize>,
        depth: usize,
        in_container: bool,
        skip: &HashSet<String>,
        tree: &mut UiaTree,
    ) {
        let id = tree.nodes.len();
        let node = self.read_node(element, id, parent, depth, in_container);
        let children_in_container = in_container || is_data_container(&node);
        tree.nodes.push(node);
        tree.max_depth_seen = tree.max_depth_seen.max(depth);
        if depth > 0
            && tree.nodes[id]
                .native_hwnd
                .as_ref()
                .is_some_and(|h| skip.contains(h))
        {
            tree.nodes[id].separate_target = true;
            return;
        }
        if depth >= self.limits.max_depth {
            tree.nodes[id].children_truncated = true;
            return;
        }

        let mut child = unsafe {
            self.walker
                .GetFirstChildElementBuildCache(element, &self.cache)
        };
        loop {
            match child {
                Ok(c) => {
                    if tree.nodes.len() >= self.limits.max_nodes {
                        tree.truncated = true;
                        tree.nodes[id].children_truncated = true;
                        return;
                    }
                    if tree.nodes[id].child_count >= self.limits.max_children {
                        tree.nodes[id].children_truncated = true;
                        return;
                    }
                    tree.nodes[id].child_count += 1;
                    self.visit(&c, Some(id), depth + 1, children_in_container, skip, tree);
                    child = unsafe { self.walker.GetNextSiblingElementBuildCache(&c, &self.cache) };
                }
                // A null element (no more children) arrives as an error with a success code.
                Err(e) if e.code().is_ok() => break,
                Err(e) => {
                    tree.nodes[id]
                        .errors
                        .push(format!("child enumeration: {e}"));
                    break;
                }
            }
        }
    }

    fn read_node(
        &self,
        el: &IUIAutomationElement,
        id: usize,
        parent: Option<usize>,
        depth: usize,
        in_container: bool,
    ) -> UiaNode {
        let max = self.limits.max_text;
        let mut n = unsafe {
            UiaNode {
                id,
                parent,
                depth,
                control_type: control_type_name(el.CachedControlType().map(|c| c.0).unwrap_or(0)),
                name: clip(bstr(el.CachedName()), max),
                automation_id: bstr(el.CachedAutomationId()),
                class_name: bstr(el.CachedClassName()),
                framework_id: bstr(el.CachedFrameworkId()),
                native_hwnd: el
                    .CachedNativeWindowHandle()
                    .ok()
                    .filter(|h| !h.0.is_null())
                    .map(hwnd_hex),
                rect: el
                    .CachedBoundingRectangle()
                    .ok()
                    .map(Rect::from)
                    .filter(|r| !r.is_empty()),
                enabled: el.CachedIsEnabled().ok().map(|b| b.as_bool()),
                offscreen: el.CachedIsOffscreen().ok().map(|b| b.as_bool()),
                is_password: el.CachedIsPassword().map(|b| b.as_bool()).unwrap_or(false),
                in_data_container: in_container,
                ..Default::default()
            }
        };
        for (name, property) in PATTERNS {
            if let Ok(v) = unsafe { el.GetCachedPropertyValue(*property) }
                && variant_bool(&v)
            {
                n.patterns.push(name);
            }
        }
        self.read_patterns(el, &mut n);
        n
    }

    fn read_patterns(&self, el: &IUIAutomationElement, n: &mut UiaNode) {
        let max = self.limits.max_text;
        let has = |p: &str| n.patterns.contains(&p);
        let (legacy, value, text, toggle, expand, sel_item, range, grid, table) = (
            has("LegacyIAccessible"),
            has("Value"),
            has("Text"),
            has("Toggle"),
            has("ExpandCollapse"),
            has("SelectionItem"),
            has("RangeValue"),
            has("Grid"),
            has("Table"),
        );

        // Read MSAA state first: a protected (password) field must not have its value read.
        if legacy {
            match unsafe {
                el.GetCurrentPatternAs::<IUIAutomationLegacyIAccessiblePattern>(
                    UIA_LegacyIAccessiblePatternId,
                )
            } {
                Ok(p) => unsafe {
                    let state = p.CurrentState().unwrap_or(0);
                    let protected = state & STATE_SYSTEM_PROTECTED != 0;
                    n.is_password |= protected;
                    let role = p.CurrentRole().unwrap_or(0);
                    n.legacy = Some(LegacyRead {
                        name: clip(bstr(p.CurrentName()), max),
                        value: if n.is_password {
                            String::new()
                        } else {
                            clip(bstr(p.CurrentValue()), max)
                        },
                        role,
                        role_name: msaa_role_name(role),
                        state: format!("0x{state:08X}"),
                        read_only: state & STATE_SYSTEM_READONLY != 0,
                        protected,
                        description: clip(bstr(p.CurrentDescription()), max),
                        default_action: bstr(p.CurrentDefaultAction()),
                    });
                },
                Err(e) => note(n, "LegacyIAccessible", e),
            }
        }
        if value && !n.is_password {
            match unsafe { el.GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId) }
            {
                Ok(p) => unsafe {
                    n.value = Some(ValueRead {
                        value: clip(bstr(p.CurrentValue()), max),
                        read_only: p.CurrentIsReadOnly().ok().map(|b| b.as_bool()),
                    });
                },
                Err(e) => note(n, "Value", e),
            }
        }
        if text && !n.is_password {
            let read = unsafe {
                el.GetCurrentPatternAs::<IUIAutomationTextPattern>(UIA_TextPatternId)
                    .and_then(|p| p.DocumentRange())
                    .and_then(|r| r.GetText(max as i32))
            };
            match read {
                Ok(t) => n.text = Some(t.to_string()),
                Err(e) => note(n, "Text", e),
            }
        }
        if toggle
            && let Ok(p) =
                unsafe { el.GetCurrentPatternAs::<IUIAutomationTogglePattern>(UIA_TogglePatternId) }
        {
            n.toggle_state = unsafe { p.CurrentToggleState() }.ok().map(|s| match s.0 {
                0 => "off",
                1 => "on",
                _ => "indeterminate",
            });
        }
        if expand
            && let Ok(p) = unsafe {
                el.GetCurrentPatternAs::<IUIAutomationExpandCollapsePattern>(
                    UIA_ExpandCollapsePatternId,
                )
            }
        {
            n.expand_state = unsafe { p.CurrentExpandCollapseState() }
                .ok()
                .map(|s| match s.0 {
                    0 => "collapsed",
                    1 => "expanded",
                    2 => "partially_expanded",
                    _ => "leaf",
                });
        }
        if sel_item
            && let Ok(p) = unsafe {
                el.GetCurrentPatternAs::<IUIAutomationSelectionItemPattern>(
                    UIA_SelectionItemPatternId,
                )
            }
        {
            n.selected = unsafe { p.CurrentIsSelected() }.ok().map(|b| b.as_bool());
        }
        if range
            && let Ok(p) = unsafe {
                el.GetCurrentPatternAs::<IUIAutomationRangeValuePattern>(UIA_RangeValuePatternId)
            }
        {
            n.range_value = unsafe { p.CurrentValue() }.ok();
        }
        if grid {
            match unsafe { el.GetCurrentPatternAs::<IUIAutomationGridPattern>(UIA_GridPatternId) } {
                Ok(p) => n.grid = Some(self.read_grid(&p)),
                Err(e) => note(n, "Grid", e),
            }
        }
        if table {
            let headers = unsafe {
                el.GetCurrentPatternAs::<IUIAutomationTablePattern>(UIA_TablePatternId)
                    .and_then(|p| p.GetCurrentColumnHeaders())
            };
            match headers {
                Ok(arr) => {
                    let len = unsafe { arr.Length() }.unwrap_or(0).min(100);
                    n.table_headers = Some(
                        (0..len)
                            .map(|i| {
                                unsafe { arr.GetElement(i) }
                                    .map(|h| bstr(unsafe { h.CurrentName() }))
                                    .unwrap_or_default()
                            })
                            .collect(),
                    );
                }
                Err(e) => note(n, "Table headers", e),
            }
        }
    }

    fn read_grid(&self, p: &IUIAutomationGridPattern) -> GridRead {
        let rows = unsafe { p.CurrentRowCount() }.unwrap_or(-1);
        let columns = unsafe { p.CurrentColumnCount() }.unwrap_or(-1);
        let mut sample = Vec::new();
        let mut sample_error = None;
        'rows: for r in 0..rows.clamp(0, self.limits.grid_rows as i32) {
            let mut row = Vec::new();
            for c in 0..columns.clamp(0, self.limits.grid_cols as i32) {
                match unsafe { p.GetItem(r, c) } {
                    Ok(cell) => row.push(self.read_cell(&cell)),
                    Err(e) => {
                        sample_error = Some(format!("GetItem({r},{c}): {e}"));
                        sample.push(row);
                        break 'rows;
                    }
                }
            }
            sample.push(row);
        }
        GridRead {
            rows,
            columns,
            sample,
            sample_error,
        }
    }

    fn read_cell(&self, cell: &IUIAutomationElement) -> CellRead {
        let max = self.limits.max_text;
        let value =
            unsafe { cell.GetCurrentPatternAs::<IUIAutomationValuePattern>(UIA_ValuePatternId) }
                .and_then(|p| unsafe { p.CurrentValue() })
                .ok()
                .map(|v| clip(v.to_string(), max));
        CellRead {
            name: clip(bstr(unsafe { cell.CurrentName() }), max),
            value,
        }
    }
}

fn note(n: &mut UiaNode, what: &str, e: windows::core::Error) {
    // A null pattern (success code) just means "not actually available".
    if e.code().is_err() {
        n.errors.push(format!("{what}: {e}"));
    }
}

fn bstr(r: Result<BSTR>) -> String {
    r.map(|b| b.to_string()).unwrap_or_default()
}

fn variant_bool(v: &VARIANT) -> bool {
    v.vt() == VT_BOOL && unsafe { v.Anonymous.Anonymous.Anonymous.boolVal.0 != 0 }
}

pub fn is_data_container(n: &UiaNode) -> bool {
    matches!(n.control_type, "DataGrid" | "Table" | "List" | "Tree") || n.patterns.contains(&"Grid")
}

pub fn control_type_name(id: i32) -> &'static str {
    match id {
        50000 => "Button",
        50001 => "Calendar",
        50002 => "CheckBox",
        50003 => "ComboBox",
        50004 => "Edit",
        50005 => "Hyperlink",
        50006 => "Image",
        50007 => "ListItem",
        50008 => "List",
        50009 => "Menu",
        50010 => "MenuBar",
        50011 => "MenuItem",
        50012 => "ProgressBar",
        50013 => "RadioButton",
        50014 => "ScrollBar",
        50015 => "Slider",
        50016 => "Spinner",
        50017 => "StatusBar",
        50018 => "Tab",
        50019 => "TabItem",
        50020 => "Text",
        50021 => "ToolBar",
        50022 => "ToolTip",
        50023 => "Tree",
        50024 => "TreeItem",
        50025 => "Custom",
        50026 => "Group",
        50027 => "Thumb",
        50028 => "DataGrid",
        50029 => "DataItem",
        50030 => "Document",
        50031 => "SplitButton",
        50032 => "Window",
        50033 => "Pane",
        50034 => "Header",
        50035 => "HeaderItem",
        50036 => "Table",
        50037 => "TitleBar",
        50038 => "Separator",
        50039 => "SemanticZoom",
        50040 => "AppBar",
        _ => "Unknown",
    }
}

fn msaa_role_name(role: u32) -> &'static str {
    match role {
        1 => "titlebar",
        2 => "menubar",
        3 => "scrollbar",
        9 => "window",
        10 => "client",
        11 => "popupmenu",
        12 => "menuitem",
        16 => "pane",
        18 => "dialog",
        20 => "grouping",
        22 => "toolbar",
        23 => "statusbar",
        24 => "table",
        25 => "columnheader",
        26 => "rowheader",
        27 => "column",
        28 => "row",
        29 => "cell",
        30 => "link",
        33 => "list",
        34 => "listitem",
        35 => "outline",
        36 => "outlineitem",
        37 => "pagetab",
        40 => "graphic",
        41 => "statictext",
        42 => "text",
        43 => "pushbutton",
        44 => "checkbutton",
        45 => "radiobutton",
        46 => "combobox",
        52 => "spinbutton",
        60 => "pagetablist",
        _ => "other",
    }
}
