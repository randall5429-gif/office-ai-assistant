//! Turns a raw UIA tree and Win32 child list into the questions M1/M2 must answer:
//! which fields are readable, by which method, what grids expose, and which controls look
//! opaque (candidates for a screenshot fallback).

use std::collections::{BTreeMap, HashMap, HashSet};

use serde::Serialize;

use crate::uia::{UiaNode, UiaTree};
use crate::win32::{Rect, Win32Child};

const MAX_WIN32_ONLY: usize = 100;
const MAX_STATIC_TEXTS: usize = 500;

#[derive(Debug, Serialize)]
pub struct Analysis {
    pub framework_guess: String,
    pub uia_framework_ids: BTreeMap<String, usize>,
    pub win32_class_families: BTreeMap<String, usize>,
    pub uia_elements: usize,
    pub control_types: BTreeMap<String, usize>,
    pub uia_nodes_with_errors: usize,
    pub readable_fields: Vec<ReadableField>,
    pub static_texts: Vec<StaticText>,
    pub grids: Vec<GridSummary>,
    pub opaque_candidates: Vec<OpaqueCandidate>,
    pub password_fields_skipped: usize,
    pub win32_children: usize,
    pub win32_children_with_text: usize,
    /// Win32 text that no UIA element exposes as a name or value.
    pub win32_text_missing_from_uia: Vec<Win32OnlyText>,
}

#[derive(Debug, Serialize)]
pub struct ReadableField {
    pub node: usize,
    pub control_type: &'static str,
    /// Nearest label to the left (same row) or directly above. A heuristic only.
    pub label_guess: Option<String>,
    pub uia_name: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub automation_id: String,
    pub value: String,
    pub value_method: Option<&'static str>,
    /// Every method that returned a value, so methods can be compared.
    pub sources: BTreeMap<&'static str, String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub read_only: Option<bool>,
    pub rect: Option<Rect>,
}

#[derive(Debug, Serialize)]
pub struct StaticText {
    pub node: usize,
    pub text: String,
    pub rect: Option<Rect>,
}

#[derive(Debug, Serialize)]
pub struct GridSummary {
    pub node: usize,
    pub control_type: &'static str,
    pub class_name: String,
    pub rows: Option<i32>,
    pub columns: Option<i32>,
    pub column_headers: Vec<String>,
    pub child_elements: usize,
    pub children_truncated: bool,
    /// Cells read through GridPattern.GetItem (zero when the control has no Grid pattern).
    pub sample_cells_read: usize,
    pub sample_cells_with_text: usize,
    /// Leaf elements found by walking the tree under the grid (rows/cells as children).
    pub tree_cells: usize,
    pub tree_cells_with_text: usize,
    /// First rows rebuilt from tree cells: each cell's value, or its name when it has none.
    pub tree_row_sample: Vec<Vec<String>>,
}

#[derive(Debug, Serialize)]
pub struct OpaqueCandidate {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub node: Option<usize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub hwnd: Option<String>,
    pub control_type: String,
    pub class_name: String,
    pub rect: Option<Rect>,
    pub reason: &'static str,
}

#[derive(Debug, Serialize)]
pub struct Win32OnlyText {
    pub hwnd: String,
    pub class_name: String,
    pub text: String,
}

pub fn analyze(tree: Option<&UiaTree>, children: &[Win32Child], top_class: &str) -> Analysis {
    let empty: Vec<UiaNode> = Vec::new();
    let nodes = tree.map(|t| &t.nodes).unwrap_or(&empty);
    let by_hwnd: HashMap<&str, &Win32Child> =
        children.iter().map(|c| (c.hwnd.as_str(), c)).collect();

    let mut control_types = BTreeMap::new();
    let mut uia_framework_ids = BTreeMap::new();
    for n in nodes {
        *control_types.entry(n.control_type.to_string()).or_insert(0) += 1;
        if !n.framework_id.is_empty() {
            *uia_framework_ids.entry(n.framework_id.clone()).or_insert(0) += 1;
        }
    }

    let mut win32_class_families = BTreeMap::new();
    for class in std::iter::once(top_class).chain(children.iter().map(|c| c.class_name.as_str())) {
        *win32_class_families
            .entry(class_family(class).to_string())
            .or_insert(0) += 1;
    }

    // Separator labels such as the "-" between split fields (123456 - X) are not labels.
    let labels: Vec<(&str, Rect)> = nodes
        .iter()
        .filter(|n| n.control_type == "Text" && !n.in_data_container && has_alphanumeric(&n.name))
        .filter(|n| n.offscreen != Some(true))
        .filter_map(|n| n.rect.map(|r| (n.name.trim(), r)))
        .collect();

    let fields: Vec<ReadableField> = nodes
        .iter()
        .filter(|n| !n.in_data_container && !n.is_password)
        .filter_map(|n| readable_field(n, nodes, &by_hwnd, &labels))
        .collect();
    let mut readable_fields = merge_wrapped_fields(nodes, fields);
    readable_fields.extend(
        nodes
            .iter()
            .filter(|n| !n.in_data_container && n.control_type == "List")
            .filter_map(|n| radio_group_field(n, nodes, &labels)),
    );
    readable_fields.sort_by_key(|f| f.node);

    let static_texts = nodes
        .iter()
        .filter(|n| n.control_type == "Text" && !n.in_data_container && has_alphanumeric(&n.name))
        .take(MAX_STATIC_TEXTS)
        .map(|n| StaticText {
            node: n.id,
            text: n.name.clone(),
            rect: n.rect,
        })
        .collect();

    Analysis {
        framework_guess: framework_guess(&win32_class_families, &uia_framework_ids),
        uia_elements: nodes.len(),
        uia_nodes_with_errors: nodes.iter().filter(|n| !n.errors.is_empty()).count(),
        readable_fields,
        static_texts,
        grids: grids(nodes),
        opaque_candidates: opaque_candidates(nodes, children),
        password_fields_skipped: password_fields(nodes, children),
        win32_children: children.len(),
        win32_children_with_text: children.iter().filter(|c| c.text.is_some()).count(),
        win32_text_missing_from_uia: win32_only_text(nodes, children),
        control_types,
        uia_framework_ids,
        win32_class_families,
    }
}

const STATE_SYSTEM_CHECKED: u32 = 0x0000_0010;
/// Date-time picker style: shows a tick box that can leave the date unset.
const DTS_SHOWNONE: u32 = 0x0002;

/// Parses the "0x..." MSAA state string stored in the report.
fn parse_state(s: &str) -> Option<u32> {
    u32::from_str_radix(s.trim_start_matches("0x"), 16).ok()
}

fn has_alphanumeric(s: &str) -> bool {
    s.chars().any(|c| c.is_alphanumeric())
}

fn win32_edit_text(n: &UiaNode, by_hwnd: &HashMap<&str, &Win32Child>) -> Option<String> {
    n.native_hwnd
        .as_deref()
        .and_then(|h| by_hwnd.get(h))
        .filter(|c| c.class_name.to_ascii_lowercase().contains("edit"))
        .and_then(|c| c.text.clone())
}

fn readable_field(
    n: &UiaNode,
    nodes: &[UiaNode],
    by_hwnd: &HashMap<&str, &Win32Child>,
    labels: &[(&str, Rect)],
) -> Option<ReadableField> {
    let mut sources = BTreeMap::new();
    let mut ordered: Vec<(&'static str, String)> = Vec::new();
    match n.control_type {
        // Standard WinForms DateTimePicker (dates and times). UIA has no Value pattern for
        // it; the value is the UIA name, the MSAA value and the Win32 text. Pickers with a
        // tick box report it as MSAA "checked": an unticked picker still shows a date, so
        // the worker must read `msaa_checked` before trusting the value.
        _ if n.class_name.contains("DateTimePick") => {
            if let Some(l) = n.legacy.as_ref().filter(|l| !l.value.is_empty()) {
                ordered.push(("msaa_value", l.value.clone()));
            }
            if has_alphanumeric(&n.name) {
                ordered.push(("uia_name", n.name.clone()));
            }
            if let Some(t) = n
                .native_hwnd
                .as_deref()
                .and_then(|h| by_hwnd.get(h))
                .and_then(|c| c.text.clone())
            {
                ordered.push(("win32_text", t));
            }
            let win32 = n.native_hwnd.as_deref().and_then(|h| by_hwnd.get(h));
            let has_tick_box = win32.is_some_and(|c| c.style & DTS_SHOWNONE != 0);
            if let Some(state) = n
                .legacy
                .as_ref()
                .filter(|_| has_tick_box)
                .and_then(|l| parse_state(&l.state))
            {
                let checked = state & STATE_SYSTEM_CHECKED != 0;
                sources.insert(
                    "msaa_checked",
                    if checked { "yes" } else { "no" }.to_string(),
                );
            }
        }
        // A native edit that UIA reports only as a pane, e.g. the text part of a date
        // picker. The picker wrapper's UIA name carries the same date in long form.
        "Pane" | "Custom" if win32_edit_text(n, by_hwnd).is_some() => {
            ordered.extend(win32_edit_text(n, by_hwnd).map(|t| ("win32_text", t)));
            let parent = n.parent.map(|p| &nodes[p]);
            if let Some(p) =
                parent.filter(|p| p.control_type == "Pane" && has_alphanumeric(&p.name))
            {
                ordered.push(("uia_parent_name", p.name.clone()));
            }
        }
        "Edit" | "ComboBox" | "Document" | "Spinner" => {
            if let Some(v) = &n.value {
                ordered.push(("uia_value", v.value.clone()));
            }
            if let Some(t) = &n.text {
                ordered.push(("uia_text", t.clone()));
            }
            if let Some(l) = n.legacy.as_ref().filter(|l| !l.value.is_empty()) {
                ordered.push(("msaa_value", l.value.clone()));
            }
            if let Some(t) = win32_edit_text(n, by_hwnd) {
                ordered.push(("win32_text", t));
            }
        }
        "CheckBox" => ordered.extend(n.toggle_state.map(|s| ("uia_toggle", s.to_string()))),
        "RadioButton" => ordered.extend(n.selected.map(|s| ("uia_selection_item", s.to_string()))),
        _ => return None,
    }
    for (method, value) in &ordered {
        sources.insert(*method, value.clone());
    }
    let first = ordered.iter().find(|(_, v)| !v.is_empty());
    // A check box or radio button carries its own caption; a nearby label belongs to
    // another field (e.g. "Removal" sits right of the "Resign on" label).
    let own_caption =
        matches!(n.control_type, "CheckBox" | "RadioButton") && has_alphanumeric(&n.name);
    Some(ReadableField {
        node: n.id,
        control_type: n.control_type,
        label_guess: if own_caption {
            Some(n.name.trim().to_string())
        } else {
            n.rect.and_then(|r| guess_label(&r, labels))
        },
        uia_name: n.name.clone(),
        automation_id: field_automation_id(n, nodes),
        value: first.map(|(_, v)| v.clone()).unwrap_or_default(),
        value_method: first.map(|(m, _)| *m),
        sources,
        read_only: n.value.as_ref().and_then(|v| v.read_only),
        rect: n.rect,
    })
}

fn is_control_name(aid: &str) -> bool {
    !aid.is_empty() && !aid.chars().all(|c| c.is_ascii_digit())
}

/// The developer control name for a field. A custom date edit's own id is a numeric
/// native control ID; its wrapper pane carries the name (e.g. `dtDateIncorporate`).
fn field_automation_id(n: &UiaNode, nodes: &[UiaNode]) -> String {
    if !is_control_name(&n.automation_id)
        && n.control_type == "Pane"
        && let Some(p) = n
            .parent
            .map(|p| &nodes[p])
            .filter(|p| is_control_name(&p.automation_id))
    {
        return p.automation_id.clone();
    }
    n.automation_id.clone()
}

/// A radio group exposed as a List of RadioButtons (e.g. `rShowSAddressEmailAR1`) is one
/// field whose value is the selected button's caption.
fn radio_group_field(
    list: &UiaNode,
    nodes: &[UiaNode],
    labels: &[(&str, Rect)],
) -> Option<ReadableField> {
    let buttons: Vec<&UiaNode> = descendants(nodes, list)
        .iter()
        .filter(|c| c.parent == Some(list.id) && c.control_type == "RadioButton")
        .collect();
    if buttons.is_empty() {
        return None;
    }
    let selected = buttons
        .iter()
        .find(|b| b.selected == Some(true))
        .map(|b| b.name.trim().to_string());
    let value = selected.clone().unwrap_or_default();
    let mut sources = BTreeMap::new();
    sources.insert("uia_selection_item", value.clone());
    Some(ReadableField {
        node: list.id,
        control_type: "RadioGroup",
        label_guess: list.rect.and_then(|r| guess_label(&r, labels)),
        uia_name: list.name.clone(),
        automation_id: list.automation_id.clone(),
        value,
        value_method: selected.map(|_| "uia_selection_item"),
        sources,
        read_only: None,
        rect: list.rect,
    })
}

/// Folds a field into an enclosing field with the same value. Wrapped editors expose an
/// outer Edit/ComboBox plus one or two inner Edits for a single on-screen field; the
/// outermost one keeps the label position and collects every method's source.
fn merge_wrapped_fields(nodes: &[UiaNode], fields: Vec<ReadableField>) -> Vec<ReadableField> {
    let mut out: Vec<ReadableField> = Vec::new();
    let mut index_by_node: HashMap<usize, usize> = HashMap::new();
    for f in fields {
        let mut ancestor = nodes[f.node].parent;
        let mut target = None;
        for _ in 0..3 {
            let Some(a) = ancestor else { break };
            if let Some(&i) = index_by_node.get(&a) {
                if out[i].value == f.value || f.value.is_empty() || out[i].value.is_empty() {
                    target = Some(i);
                }
                break;
            }
            ancestor = nodes[a].parent;
        }
        match target {
            Some(i) => {
                index_by_node.insert(f.node, i);
                let merged = &mut out[i];
                for (method, value) in f.sources {
                    merged.sources.entry(method).or_insert(value);
                }
                if merged.value.is_empty() && !f.value.is_empty() {
                    merged.value = f.value;
                    merged.value_method = f.value_method;
                }
            }
            None => {
                index_by_node.insert(f.node, out.len());
                out.push(f);
            }
        }
    }
    out
}

/// Nearest label on the same row to the left, otherwise the nearest one just above.
pub fn guess_label(target: &Rect, labels: &[(&str, Rect)]) -> Option<String> {
    let left = labels
        .iter()
        .filter(|(_, r)| r.center_y() >= target.top - 4 && r.center_y() <= target.bottom + 4)
        .filter(|(_, r)| r.right <= target.left + 8 && target.left - r.right <= 400)
        .min_by_key(|(_, r)| target.left - r.right);
    let above = || {
        labels
            .iter()
            .filter(|(_, r)| r.bottom <= target.top + 4 && target.top - r.bottom <= 40)
            .filter(|(_, r)| r.left < target.right && r.right > target.left)
            .min_by_key(|(_, r)| target.top - r.bottom)
    };
    left.or_else(above).map(|(text, _)| text.to_string())
}

/// Nodes are stored in depth-first order, so a node's descendants follow it contiguously.
fn descendants<'a>(nodes: &'a [UiaNode], n: &UiaNode) -> &'a [UiaNode] {
    let start = n.id + 1;
    let len = nodes[start..]
        .iter()
        .take_while(|d| d.depth > n.depth)
        .count();
    &nodes[start..start + len]
}

/// A cell's text: its Value when it has the Value pattern (even if empty: an empty
/// DataGridView cell is named like "RR Date row 0", which is not content), otherwise
/// the MSAA value, otherwise the name (headers, list items).
fn cell_text(n: &UiaNode) -> String {
    if let Some(v) = &n.value {
        return v.value.clone();
    }
    n.legacy
        .as_ref()
        .map(|l| l.value.clone())
        .filter(|v| !v.is_empty())
        .unwrap_or_else(|| n.name.clone())
}

/// Leaf cells under a grid grouped by parent (row), skipping headers and scrollbars.
fn tree_rows(cells: &[UiaNode]) -> (Vec<String>, Vec<Vec<&UiaNode>>) {
    let is_header = |n: &UiaNode| matches!(n.control_type, "Header" | "HeaderItem");
    let mut groups: Vec<(Option<usize>, Vec<&UiaNode>)> = Vec::new();
    for c in cells.iter().filter(|c| c.child_count == 0) {
        if matches!(c.control_type, "ScrollBar" | "Thumb" | "Button" | "Image") {
            continue;
        }
        match groups.last_mut() {
            Some((parent, row)) if *parent == c.parent => row.push(c),
            _ => groups.push((c.parent, vec![c])),
        }
    }
    let mut headers = Vec::new();
    let mut rows = Vec::new();
    for (_, row) in groups {
        let header_cells: Vec<&UiaNode> = row.iter().copied().filter(|c| is_header(c)).collect();
        let data_cells: Vec<&UiaNode> = row.iter().copied().filter(|c| !is_header(c)).collect();
        if data_cells.is_empty() && headers.is_empty() && header_cells.len() >= 2 {
            headers = header_cells
                .iter()
                .map(|c| cell_text(c))
                .filter(|t| !t.is_empty())
                .collect();
        } else if !data_cells.is_empty() {
            rows.push(data_cells);
        }
    }
    (headers, rows)
}

/// A grid's column headers and data rows, read from its UIA tree cells.
#[derive(Debug, Clone, Serialize)]
pub struct GridTable {
    pub headers: Vec<String>,
    pub rows: Vec<Vec<String>>,
}

impl GridTable {
    /// Row `i` as header → value pairs.
    pub fn record(&self, i: usize) -> BTreeMap<String, String> {
        self.headers
            .iter()
            .cloned()
            .zip(self.rows[i].iter().cloned())
            .collect()
    }
}

/// Reads the grid whose AutomationId is `automation_id` (e.g. `dgCompanies`). Only rows
/// made of data cells count, so header rows and DevExpress's "Group Panel" are skipped.
pub fn grid_table(nodes: &[UiaNode], automation_id: &str) -> Option<GridTable> {
    let grid = nodes.iter().find(|n| n.automation_id == automation_id)?;
    let (headers, rows) = tree_rows(descendants(nodes, grid));
    let headers: Vec<String> = headers
        .into_iter()
        .filter(|h| !h.starts_with("Top Left Header"))
        .collect();
    let rows = rows
        .into_iter()
        .filter(|r| r.iter().any(|c| c.control_type == "DataItem"))
        .enumerate()
        .map(|(i, r)| {
            r.iter()
                .enumerate()
                .map(|(col, c)| {
                    let text = cell_text(c);
                    // An empty cell without a Value pattern exposes only its accessible
                    // name, "<column> row <n>" (DataGridView and DevExpress): not content.
                    let placeholder = headers
                        .get(col)
                        .is_some_and(|h| text == format!("{h} row {i}"));
                    if placeholder { String::new() } else { text }
                })
                .collect()
        })
        .collect();
    Some(GridTable { headers, rows })
}

fn grids(nodes: &[UiaNode]) -> Vec<GridSummary> {
    nodes
        .iter()
        .filter(|n| n.grid.is_some() || matches!(n.control_type, "DataGrid" | "Table" | "List"))
        .map(|n| {
            let cells: Vec<_> = n
                .grid
                .iter()
                .flat_map(|g| g.sample.iter().flatten())
                .collect();
            let (tree_headers, rows) = tree_rows(descendants(nodes, n));
            let tree_cells: Vec<&UiaNode> = rows.iter().flatten().copied().collect();
            let headers = n
                .table_headers
                .clone()
                .filter(|h| !h.is_empty())
                .unwrap_or(tree_headers);
            GridSummary {
                tree_cells: tree_cells.len(),
                tree_cells_with_text: tree_cells
                    .iter()
                    .filter(|c| !cell_text(c).trim().is_empty())
                    .count(),
                tree_row_sample: rows
                    .iter()
                    .take(5)
                    .map(|r| r.iter().map(|c| cell_text(c)).collect())
                    .collect(),
                node: n.id,
                control_type: n.control_type,
                class_name: n.class_name.clone(),
                rows: n.grid.as_ref().map(|g| g.rows),
                columns: n.grid.as_ref().map(|g| g.columns),
                column_headers: headers,
                child_elements: n.child_count,
                children_truncated: n.children_truncated,
                sample_cells_read: cells.len(),
                sample_cells_with_text: cells
                    .iter()
                    .filter(|c| {
                        !c.name.is_empty() || c.value.as_deref().is_some_and(|v| !v.is_empty())
                    })
                    .count(),
            }
        })
        .collect()
}

/// Password controls seen by UIA, plus Win32 password edits UIA did not report.
fn password_fields(nodes: &[UiaNode], children: &[Win32Child]) -> usize {
    let uia: HashSet<&str> = nodes
        .iter()
        .filter(|n| n.is_password)
        .filter_map(|n| n.native_hwnd.as_deref())
        .collect();
    nodes.iter().filter(|n| n.is_password).count()
        + children
            .iter()
            .filter(|c| c.password && !uia.contains(c.hwnd.as_str()))
            .count()
}

fn has_readable_content(n: &UiaNode) -> bool {
    !n.name.trim().is_empty()
        || n.value.as_ref().is_some_and(|v| !v.value.is_empty())
        || n.text.as_ref().is_some_and(|t| !t.trim().is_empty())
        || n.legacy.as_ref().is_some_and(|l| !l.value.is_empty())
}

fn opaque_candidates(nodes: &[UiaNode], children: &[Win32Child]) -> Vec<OpaqueCandidate> {
    let mut out: Vec<OpaqueCandidate> = nodes
        .iter()
        .filter(|n| n.depth > 0 && n.child_count == 0 && !n.children_truncated)
        .filter(|n| {
            matches!(
                n.control_type,
                "Pane" | "Custom" | "DataGrid" | "Table" | "List" | "Tree" | "Document" | "Group"
            )
        })
        .filter(|n| n.offscreen != Some(true) && !has_readable_content(n))
        .filter(|n| n.rect.is_some_and(|r| r.width() >= 80 && r.height() >= 30))
        .map(|n| OpaqueCandidate {
            node: Some(n.id),
            hwnd: n.native_hwnd.clone(),
            control_type: n.control_type.to_string(),
            class_name: n.class_name.clone(),
            rect: n.rect,
            reason: "no UIA children and no readable name/value",
        })
        .collect();

    // Grid-like Win32 windows whose UIA element has no children (e.g. owner-drawn grids).
    let uia_children_by_hwnd: HashMap<&str, usize> = nodes
        .iter()
        .filter_map(|n| n.native_hwnd.as_deref().map(|h| (h, n.child_count)))
        .collect();
    let already: HashSet<String> = out.iter().filter_map(|c| c.hwnd.clone()).collect();
    for c in children
        .iter()
        .filter(|c| c.visible && !already.contains(&c.hwnd))
    {
        let class = c.class_name.to_ascii_lowercase();
        let grid_like = ["grid", "listview", "virtualtree", "spread"]
            .iter()
            .any(|k| class.contains(k));
        if grid_like
            && uia_children_by_hwnd
                .get(c.hwnd.as_str())
                .copied()
                .unwrap_or(0)
                == 0
        {
            out.push(OpaqueCandidate {
                node: None,
                hwnd: Some(c.hwnd.clone()),
                control_type: "Win32".into(),
                class_name: c.class_name.clone(),
                rect: Some(c.rect),
                reason: "grid-like Win32 class with no UIA child elements",
            });
        }
    }
    out
}

fn win32_only_text(nodes: &[UiaNode], children: &[Win32Child]) -> Vec<Win32OnlyText> {
    let mut seen: HashSet<&str> = HashSet::new();
    for n in nodes {
        seen.insert(n.name.trim());
        if let Some(v) = &n.value {
            seen.insert(v.value.trim());
        }
        if let Some(l) = &n.legacy {
            seen.insert(l.name.trim());
            seen.insert(l.value.trim());
        }
        if let Some(t) = &n.text {
            seen.insert(t.trim());
        }
    }
    children
        .iter()
        .filter_map(|c| c.text.as_ref().map(|t| (c, t)))
        .filter(|(_, t)| !t.trim().is_empty() && !seen.contains(t.trim()))
        .take(MAX_WIN32_ONLY)
        .map(|(c, t)| Win32OnlyText {
            hwnd: c.hwnd.clone(),
            class_name: c.class_name.clone(),
            text: t.clone(),
        })
        .collect()
}

const COMMON_WIN32: &[&str] = &[
    "button",
    "edit",
    "static",
    "combobox",
    "comboboxex32",
    "combolbox",
    "listbox",
    "scrollbar",
    "syslistview32",
    "systreeview32",
    "systabcontrol32",
    "toolbarwindow32",
    "msctls_statusbar32",
    "msctls_progress32",
    "msctls_updown32",
    "msctls_trackbar32",
    "sysdatetimepick32",
    "sysmonthcal32",
    "richedit20w",
    "richedit50w",
    "sysheader32",
    "#32770",
    "mdiclient",
    "tooltips_class32",
    "rebarwindow32",
    "syslink",
];

pub fn class_family(class: &str) -> &'static str {
    let lower = class.to_ascii_lowercase();
    if class.starts_with("WindowsForms10.") {
        "WinForms (.NET)"
    } else if class.starts_with("HwndWrapper[") {
        "WPF"
    } else if class.starts_with("Thunder") {
        "VB6"
    } else if class.starts_with("Afx:") {
        "MFC"
    } else if class.starts_with("Qt") {
        "Qt"
    } else if class.starts_with("Chrome_") {
        "Chromium/Electron"
    } else if class.starts_with("SunAwt") {
        "Java AWT/Swing"
    } else if class.starts_with("SWT_") {
        "Java SWT"
    } else if class.starts_with("Windows.UI.")
        || class.starts_with("WinUI")
        || class.starts_with("Microsoft.UI.")
    {
        "WinUI/XAML"
    } else if COMMON_WIN32.contains(&lower.as_str()) {
        "Win32 common control"
    } else if is_delphi_class(class) {
        "Delphi/C++Builder VCL"
    } else {
        "Other"
    }
}

/// VCL classes are the Pascal type names: "T" followed by an identifier (TForm1, TDBGrid).
fn is_delphi_class(class: &str) -> bool {
    let b = class.as_bytes();
    b.len() >= 3
        && b[0] == b'T'
        && b[1].is_ascii_uppercase()
        && b.iter().all(|c| c.is_ascii_alphanumeric() || *c == b'_')
}

fn framework_guess(
    families: &BTreeMap<String, usize>,
    uia_ids: &BTreeMap<String, usize>,
) -> String {
    let distinctive = families
        .iter()
        .filter(|(f, _)| f.as_str() != "Win32 common control" && f.as_str() != "Other")
        .max_by_key(|(_, count)| **count);
    match distinctive {
        Some((family, count)) => format!("{family} ({count} windows with that class family)"),
        None if uia_ids.contains_key("WinForm") => "WinForms (.NET) (from UIA framework id)".into(),
        None if uia_ids.contains_key("WPF") => "WPF (from UIA framework id)".into(),
        None if families.contains_key("Win32 common control") => {
            "Win32 with standard controls".into()
        }
        None => "Unknown".into(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::uia::ValueRead;

    fn node(id: usize, parent: Option<usize>, depth: usize, control_type: &'static str) -> UiaNode {
        UiaNode {
            id,
            parent,
            depth,
            control_type,
            ..Default::default()
        }
    }

    fn edit(id: usize, parent: usize, depth: usize, value: &str, hwnd: Option<&str>) -> UiaNode {
        UiaNode {
            value: Some(ValueRead {
                value: value.into(),
                read_only: Some(false),
            }),
            native_hwnd: hwnd.map(String::from),
            rect: Some(r(150, 20, 300, 40)),
            ..node(id, Some(parent), depth, "Edit")
        }
    }

    fn win32_edit(hwnd: &str, text: &str) -> Win32Child {
        Win32Child {
            hwnd: hwnd.into(),
            parent: "0x00000001".into(),
            class_name: "WindowsForms10.EDIT.app.0.test".into(),
            control_id: 0,
            style: 0,
            rect: r(150, 20, 300, 40),
            visible: true,
            enabled: true,
            password: false,
            text: Some(text.into()),
            text_error: None,
        }
    }

    /// Shape seen in ComSec 2026.19: wrapper Edit -> native EDIT + inner Edit, same value.
    #[test]
    fn wrapped_editor_is_one_field_with_all_sources() {
        let label = UiaNode {
            name: "Tax File No".into(),
            rect: Some(r(20, 22, 120, 38)),
            ..node(1, Some(0), 1, "Text")
        };
        let nodes = vec![
            node(0, None, 0, "Window"),
            label,
            edit(2, 0, 1, "TF-001", Some("0x00000010")),
            edit(3, 2, 2, "TF-001", Some("0x00000011")),
            edit(4, 2, 2, "TF-001", None),
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 2,
            elapsed_ms: 0,
        };
        let a = analyze(
            Some(&tree),
            &[win32_edit("0x00000011", "TF-001")],
            "WindowsForms10.Window",
        );
        assert_eq!(a.readable_fields.len(), 1);
        let f = &a.readable_fields[0];
        assert_eq!(f.node, 2);
        assert_eq!(f.value, "TF-001");
        assert_eq!(f.label_guess.as_deref(), Some("Tax File No"));
        assert!(f.sources.contains_key("uia_value") && f.sources.contains_key("win32_text"));
    }

    /// Shape seen in ComSec 2026.19: date picker wrapper Pane (long date as name) whose
    /// native EDIT child UIA reports as a Pane with no value.
    #[test]
    fn date_picker_pane_is_read_through_win32() {
        let nodes = vec![
            node(0, None, 0, "Window"),
            UiaNode {
                name: "Friday, 1 March, 2024".into(),
                ..node(1, Some(0), 1, "Pane")
            },
            UiaNode {
                native_hwnd: Some("0x00000020".into()),
                rect: Some(r(150, 60, 250, 80)),
                ..node(2, Some(1), 2, "Pane")
            },
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 2,
            elapsed_ms: 0,
        };
        let a = analyze(
            Some(&tree),
            &[win32_edit("0x00000020", "1/3/2024")],
            "WindowsForms10.Window",
        );
        assert_eq!(a.readable_fields.len(), 1);
        let f = &a.readable_fields[0];
        assert_eq!(f.value, "1/3/2024");
        assert_eq!(f.value_method, Some("win32_text"));
        assert_eq!(
            f.sources.get("uia_parent_name").map(String::as_str),
            Some("Friday, 1 March, 2024")
        );
    }

    fn date_picker(id: usize, value: &str, state: &str, hwnd: &str) -> UiaNode {
        UiaNode {
            name: value.into(),
            class_name: "WindowsForms10.SysDateTimePick32.app.0.test".into(),
            native_hwnd: Some(hwnd.into()),
            rect: Some(r(150, 20, 250, 40)),
            legacy: Some(crate::uia::LegacyRead {
                name: value.into(),
                value: value.into(),
                role: 0,
                role_name: "other",
                state: state.into(),
                read_only: false,
                protected: false,
                description: String::new(),
                default_action: String::new(),
            }),
            ..node(id, Some(0), 1, "Pane")
        }
    }

    fn win32_picker(hwnd: &str, text: &str, style: u32) -> Win32Child {
        Win32Child {
            class_name: "WindowsForms10.SysDateTimePick32.app.0.test".into(),
            style,
            ..win32_edit(hwnd, text)
        }
    }

    /// Shape seen in ComSec 2026.19: Date of Birth / working hours are standard
    /// DateTimePickers. A ticked picker reports MSAA state 0x00100010.
    #[test]
    fn date_picker_value_and_tick_box() {
        let nodes = vec![
            node(0, None, 0, "Window"),
            date_picker(1, "14/3/1971", "0x00100010", "0x00000031"),
            date_picker(2, "1/1/2000", "0x00100000", "0x00000032"),
            date_picker(3, "9:00:00 AM", "0x00100000", "0x00000033"),
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 1,
            elapsed_ms: 0,
        };
        let children = [
            win32_picker("0x00000031", "14/3/1971", DTS_SHOWNONE),
            win32_picker("0x00000032", "1/1/2000", DTS_SHOWNONE),
            win32_picker("0x00000033", "9:00:00 AM", 0),
        ];
        let a = analyze(Some(&tree), &children, "WindowsForms10.Window");
        let f: Vec<_> = a
            .readable_fields
            .iter()
            .map(|f| {
                (
                    f.value.as_str(),
                    f.sources.get("msaa_checked").map(String::as_str),
                )
            })
            .collect();
        assert_eq!(
            f,
            vec![
                ("14/3/1971", Some("yes")),
                ("1/1/2000", Some("no")),
                ("9:00:00 AM", None)
            ]
        );
    }

    /// Shape seen in ComSec 2026.19: the custom date edit's own id is numeric; the
    /// wrapper pane carries the control name (`dtAppointDate`).
    #[test]
    fn custom_date_edit_takes_wrapper_name() {
        let nodes = vec![
            node(0, None, 0, "Window"),
            UiaNode {
                name: "Monday, 1 April, 2024".into(),
                automation_id: "dtAppointDate".into(),
                ..node(1, Some(0), 1, "Pane")
            },
            UiaNode {
                automation_id: "788424".into(),
                native_hwnd: Some("0x00000040".into()),
                rect: Some(r(150, 60, 250, 80)),
                ..node(2, Some(1), 2, "Pane")
            },
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 2,
            elapsed_ms: 0,
        };
        let a = analyze(
            Some(&tree),
            &[win32_edit("0x00000040", "1/4/2024")],
            "WindowsForms10.Window",
        );
        assert_eq!(a.readable_fields[0].automation_id, "dtAppointDate");
    }

    /// Shape seen in ComSec 2026.19: a DevExpress radio group is a List of RadioButtons.
    #[test]
    fn radio_group_is_one_field() {
        let radio = |id, name: &str, selected| UiaNode {
            name: name.into(),
            selected: Some(selected),
            ..node(id, Some(1), 2, "RadioButton")
        };
        let nodes = vec![
            node(0, None, 0, "Window"),
            UiaNode {
                automation_id: "rShowSAddressEmailAR1".into(),
                rect: Some(r(10, 10, 200, 80)),
                ..node(1, Some(0), 1, "List")
            },
            radio(2, "Both", true),
            radio(3, "Email", false),
        ];
        let mut nodes = nodes;
        nodes[2].in_data_container = true;
        nodes[3].in_data_container = true;
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 2,
            elapsed_ms: 0,
        };
        let a = analyze(Some(&tree), &[], "WindowsForms10.Window");
        assert_eq!(a.readable_fields.len(), 1);
        assert_eq!(a.readable_fields[0].automation_id, "rShowSAddressEmailAR1");
        assert_eq!(a.readable_fields[0].value, "Both");
    }

    /// An empty DataGridView cell is named "<column> row N"; that name is not content.
    #[test]
    fn empty_grid_cell_is_empty() {
        let empty = UiaNode {
            name: "RR Date row 0".into(),
            value: Some(ValueRead {
                value: String::new(),
                read_only: Some(true),
            }),
            ..node(1, Some(0), 1, "DataItem")
        };
        assert_eq!(cell_text(&empty), "");
        // Without a Value pattern, grid_table blanks "<column> row <n>" placeholders.
        let grid = UiaNode {
            automation_id: "dgDirectors".into(),
            ..node(0, None, 0, "Table")
        };
        let hdr = |id, name: &str| UiaNode {
            name: name.into(),
            ..node(id, Some(1), 2, "HeaderItem")
        };
        let cell = |id, name: &str| UiaNode {
            name: name.into(),
            ..node(id, Some(4), 2, "DataItem")
        };
        let nodes = vec![
            grid,
            node(1, Some(0), 1, "Custom"),
            hdr(2, "Director Name"),
            hdr(3, "RR Date"),
            node(4, Some(0), 1, "Custom"),
            cell(5, "Person A"),
            cell(6, "RR Date row 0"),
        ];
        let table = grid_table(&nodes, "dgDirectors").expect("grid");
        assert_eq!(
            table.rows,
            vec![vec!["Person A".to_string(), String::new()]]
        );
        let header = UiaNode {
            name: "Director Name".into(),
            ..node(2, Some(0), 1, "Header")
        };
        assert_eq!(cell_text(&header), "Director Name");
    }

    #[test]
    fn check_box_uses_own_caption() {
        let nodes = vec![
            node(0, None, 0, "Window"),
            UiaNode {
                name: "Resign on".into(),
                rect: Some(r(10, 20, 100, 40)),
                ..node(1, Some(0), 1, "Text")
            },
            UiaNode {
                name: "Removal".into(),
                toggle_state: Some("off"),
                rect: Some(r(110, 20, 180, 40)),
                ..node(2, Some(0), 1, "CheckBox")
            },
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 1,
            elapsed_ms: 0,
        };
        let a = analyze(Some(&tree), &[], "WindowsForms10.Window");
        assert_eq!(a.readable_fields[0].label_guess.as_deref(), Some("Removal"));
    }

    #[test]
    fn separator_is_not_a_label() {
        let nodes = vec![
            node(0, None, 0, "Window"),
            UiaNode {
                name: "Company No".into(),
                rect: Some(r(10, 20, 100, 40)),
                ..node(1, Some(0), 1, "Text")
            },
            UiaNode {
                name: "-".into(),
                rect: Some(r(260, 20, 270, 40)),
                ..node(2, Some(0), 1, "Text")
            },
            UiaNode {
                rect: Some(r(275, 20, 300, 40)),
                ..edit(3, 0, 1, "K", None)
            },
        ];
        let tree = UiaTree {
            view: "raw",
            nodes,
            truncated: false,
            max_depth_seen: 1,
            elapsed_ms: 0,
        };
        let a = analyze(Some(&tree), &[], "WindowsForms10.Window");
        assert_eq!(
            a.readable_fields[0].label_guess.as_deref(),
            Some("Company No")
        );
    }

    fn r(left: i32, top: i32, right: i32, bottom: i32) -> Rect {
        Rect {
            left,
            top,
            right,
            bottom,
        }
    }

    #[test]
    fn class_families() {
        assert_eq!(class_family("TDBGrid"), "Delphi/C++Builder VCL");
        assert_eq!(class_family("TForm1"), "Delphi/C++Builder VCL");
        assert_eq!(class_family("ToolbarWindow32"), "Win32 common control");
        assert_eq!(
            class_family("WindowsForms10.EDIT.app.0.141b42a_r6_ad1"),
            "WinForms (.NET)"
        );
        assert_eq!(class_family("ThunderRT6FormDC"), "VB6");
        assert_eq!(class_family("Edit"), "Win32 common control");
    }

    #[test]
    fn label_left_preferred_over_above() {
        let labels = [
            ("Company No", r(10, 100, 90, 120)),
            ("Header", r(100, 70, 300, 90)),
        ];
        assert_eq!(
            guess_label(&r(100, 98, 300, 122), &labels).as_deref(),
            Some("Company No")
        );
    }

    #[test]
    fn label_above_when_none_left() {
        let labels = [("Address", r(100, 70, 160, 88))];
        assert_eq!(
            guess_label(&r(100, 92, 300, 112), &labels).as_deref(),
            Some("Address")
        );
    }

    #[test]
    fn no_label_when_far() {
        let labels = [("Far away", r(10, 500, 90, 520))];
        assert_eq!(guess_label(&r(100, 98, 300, 122), &labels), None);
    }
}
