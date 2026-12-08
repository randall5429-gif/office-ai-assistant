//! `--redact`: masks record data so a report can leave the AI PC for development.
//!
//! Field values, grid cells and data-bearing control names are fully masked with a
//! format-preserving mask (letters -> x/X, digits -> 9), so field shapes stay visible.
//! Labels, headers and window titles keep their letters but have every digit masked,
//! which hides IC, registration and phone numbers. Labels or titles can still contain a
//! company name, so treat redacted reports as internal documents.

use crate::report::Report;
use crate::uia::UiaNode;

pub fn mask_full(s: &str) -> String {
    s.chars()
        .map(|c| {
            if c.is_numeric() {
                '9'
            } else if c.is_uppercase() {
                'X'
            } else if c.is_alphabetic() {
                'x'
            } else {
                c
            }
        })
        .collect()
}

pub fn mask_digits(s: &str) -> String {
    s.chars()
        .map(|c| if c.is_numeric() { '9' } else { c })
        .collect()
}

fn is_data_node(n: &UiaNode) -> bool {
    n.in_data_container
        || matches!(
            n.control_type,
            "Edit"
                | "ComboBox"
                | "Document"
                | "Spinner"
                | "DataItem"
                | "ListItem"
                | "TreeItem"
                | "Custom"
        )
}

/// Win32 classes whose text is record data rather than a caption.
fn is_data_class(class: &str) -> bool {
    let lower = class.to_ascii_lowercase();
    ["edit", "memo", "combo", "list", "grid", "rich", "text"]
        .iter()
        .any(|k| lower.contains(k))
}

fn mask_node(n: &mut UiaNode) {
    let data = is_data_node(n);
    let name_mask: fn(&str) -> String = if data { mask_full } else { mask_digits };
    n.name = name_mask(&n.name);
    if let Some(v) = n.value.as_mut() {
        v.value = mask_full(&v.value);
    }
    if let Some(l) = n.legacy.as_mut() {
        l.name = name_mask(&l.name);
        l.value = mask_full(&l.value);
        l.description = mask_digits(&l.description);
    }
    if let Some(t) = n.text.as_mut() {
        *t = mask_full(t);
    }
    if let Some(g) = n.grid.as_mut() {
        for cell in g.sample.iter_mut().flatten() {
            cell.name = mask_full(&cell.name);
            cell.value = cell.value.as_deref().map(mask_full);
        }
    }
    if let Some(h) = n.table_headers.as_mut() {
        h.iter_mut().for_each(|s| *s = mask_digits(s));
    }
}

pub fn apply(report: &mut Report) {
    report.options.redacted = true;
    for t in &mut report.targets {
        t.window.title = mask_digits(&t.window.title);
        if let Some(tree) = t.uia.as_mut() {
            tree.nodes.iter_mut().for_each(mask_node);
        }
        for c in &mut t.win32_children {
            let mask: fn(&str) -> String = if is_data_class(&c.class_name) {
                mask_full
            } else {
                mask_digits
            };
            c.text = c.text.as_deref().map(mask);
        }
        let a = &mut t.analysis;
        for f in &mut a.readable_fields {
            f.value = mask_full(&f.value);
            f.uia_name = mask_full(&f.uia_name);
            f.label_guess = f.label_guess.as_deref().map(mask_digits);
            f.sources.values_mut().for_each(|v| *v = mask_full(v));
        }
        for s in &mut a.static_texts {
            s.text = mask_digits(&s.text);
        }
        for g in &mut a.grids {
            g.column_headers
                .iter_mut()
                .for_each(|h| *h = mask_digits(h));
            g.tree_row_sample
                .iter_mut()
                .flatten()
                .for_each(|c| *c = mask_full(c));
        }
        for w in &mut a.win32_text_missing_from_uia {
            w.text = if is_data_class(&w.class_name) {
                mask_full(&w.text)
            } else {
                mask_digits(&w.text)
            };
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn full_mask_preserves_shape() {
        assert_eq!(
            mask_full("ABC Sdn. Bhd. 199901012345 (123456-X)"),
            "XXX Xxx. Xxx. 999999999999 (999999-X)"
        );
    }

    #[test]
    fn digit_mask_keeps_letters() {
        assert_eq!(mask_digits("Company No: 123456-X"), "Company No: 999999-X");
    }
}
