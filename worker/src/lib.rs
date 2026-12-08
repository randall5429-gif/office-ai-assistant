//! Windows desktop worker for the AI Office Assistant.
//!
//! `comsec-inspect` (M1) reads ComSec without changing anything. `comsec-worker` adds
//! the approved inputs (D-017): log in now; search, tabs and Cancel with the lookup.
//! All input lives in `actions`, behind an explicit permit list. Every other module only
//! reads properties, reads pattern values and sends WM_GETTEXT/WM_GETTEXTLENGTH, which
//! `tests/read_only_guard.rs` and `tests/action_policy.rs` enforce.

pub mod actions;
pub mod analysis;
pub mod backend;
pub mod comsec;
pub mod config;
pub mod credentials;
pub mod environment;
pub mod listing;
pub mod lookup;
pub mod redact;
pub mod report;
pub mod runner;
pub mod uia;
pub mod win32;

/// Truncates `s` to at most `max` characters, marking the cut with an ellipsis.
pub fn clip(s: String, max: usize) -> String {
    if s.chars().count() <= max {
        return s;
    }
    let mut out: String = s.chars().take(max).collect();
    out.push('…');
    out
}
