//! ComSec session management: detect its state, start it, log in (plan §4.3.1, D-016).
//!
//! Detection only reads. The login itself goes through `actions`, which permits exactly
//! the login name, the password and the Login button on the login window.

use std::collections::BTreeSet;
use std::thread::sleep;
use std::time::{Duration, Instant};

use serde::Serialize;
use windows::Win32::Foundation::{CloseHandle, HWND};
use windows::Win32::System::Diagnostics::ToolHelp::{
    CreateToolhelp32Snapshot, PROCESSENTRY32W, Process32FirstW, Process32NextW, TH32CS_SNAPPROCESS,
};
use windows::Win32::System::Variant::VARIANT;
use windows::Win32::UI::Accessibility::{IUIAutomation, TreeScope_Descendants, UIA_NamePropertyId};
use windows::Win32::UI::WindowsAndMessaging::IsHungAppWindow;
use windows::core::BSTR;

use crate::actions::{self, Request};
use crate::config::WorkerConfig;
use crate::credentials;
use crate::uia::{Inspector, Limits, current_value, find_by_automation_id};
use crate::win32::{self, TopLevelWindow, hwnd_from_usize};

const POLL: Duration = Duration::from_millis(500);

/// A small helper window ComSec keeps open while logged in (246x67, title "Form1").
const KNOWN_HELPER_TITLES: &[&str] = &["Form1"];


#[derive(Debug, Clone, Serialize)]
#[serde(tag = "state", rename_all = "snake_case")]
pub enum ComSecState {
    NotRunning,
    /// The process exists but has not shown a window yet.
    Starting {
        pids: Vec<u32>,
    },
    LoginScreen {
        hwnd: String,
    },
    LoggedIn {
        hwnd: String,
        title: String,
    },
    /// A window that is not part of the expected flow (error, update prompt, message box).
    UnexpectedWindow {
        hwnd: String,
        title: String,
        class_name: String,
        text: Vec<String>,
    },
    NotResponding {
        hwnd: String,
        title: String,
    },
}

#[derive(Debug, Serialize)]
pub struct LoginOutcome {
    /// False when ComSec was already logged in as the assistant.
    pub started_comsec: bool,
    pub logged_in_now: bool,
    /// Seconds from starting (or finding) ComSec until its login window or main window
    /// was ready, and from pressing Login until the main window showed.
    pub start_secs: u64,
    pub login_secs: u64,
    pub user_shown: String,
    pub server_shown: String,
    pub main_window_title: String,
}

/// Process IDs whose executable name equals `process_name` (case-insensitive).
pub fn running_pids(process_name: &str) -> Vec<u32> {
    let mut pids = Vec::new();
    let Ok(snapshot) = (unsafe { CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0) }) else {
        return pids;
    };
    let mut entry = PROCESSENTRY32W {
        dwSize: std::mem::size_of::<PROCESSENTRY32W>() as u32,
        ..Default::default()
    };
    let mut ok = unsafe { Process32FirstW(snapshot, &mut entry) }.is_ok();
    while ok {
        let len = entry
            .szExeFile
            .iter()
            .position(|&c| c == 0)
            .unwrap_or(entry.szExeFile.len());
        if String::from_utf16_lossy(&entry.szExeFile[..len]).eq_ignore_ascii_case(process_name) {
            pids.push(entry.th32ProcessID);
        }
        ok = unsafe { Process32NextW(snapshot, &mut entry) }.is_ok();
    }
    unsafe {
        let _ = CloseHandle(snapshot);
    }
    pids
}

/// Visible top-level windows that belong to ComSec processes.
pub fn comsec_windows(cfg: &WorkerConfig) -> (Vec<u32>, Vec<TopLevelWindow>) {
    let pids: BTreeSet<u32> = running_pids(&cfg.process_name()).into_iter().collect();
    let windows = win32::list_top_level(false)
        .into_iter()
        .filter(|w| pids.contains(&w.pid) && !w.rect.is_empty())
        .collect();
    (pids.into_iter().collect(), windows)
}

/// The open drop-down list of a lookup editor whose screen rectangle is `editor`.
///
/// ComSec's lookup editors (DevExpress) show their list in an untitled top-level window
/// opened directly below the editor (or above it near the screen edge), with a separate
/// "SysShadow" window for the shadow (observed on the AI PC).
pub fn dropdown_popup(pid: u32, editor: &win32::Rect) -> Option<TopLevelWindow> {
    win32::list_top_level(false).into_iter().find(|w| {
        w.pid == pid
            && w.title.is_empty()
            && !matches!(w.class_name.as_str(), "#32770" | "SysShadow")
            && (w.rect.left - editor.left).abs() <= 12
            && ((w.rect.top - editor.bottom).abs() <= 12 || (w.rect.bottom - editor.top).abs() <= 12)
    })
}

/// Un-minimizes a ComSec window (no-op if it is not minimized). A minimized ComSec showed
/// the worker a 160×28 window with nothing in it.
fn restore(automation: &IUIAutomation, hwnd: &str) {
    let handle = hwnd_from_usize(usize::from_str_radix(hwnd.trim_start_matches("0x"), 16).unwrap_or(0));
    let _ = actions::perform(automation, handle, Request::RestoreWindow);
}

/// The title of ComSec's message when it cannot reach its database server (the ComSec
/// server PC is off or not on the network). Seen on the AI PC after Login:
/// "A network-related or instance-specific error occurred while establishing a connection
/// to SQL Server. ..." with one OK button.
pub const SERVER_ERROR_TITLE: &str = "Fatal Error";

/// Whether a window is ComSec's "cannot reach the database server" message.
pub fn is_server_error(title: &str, text: &[String]) -> bool {
    title == SERVER_ERROR_TITLE && text.iter().any(|t| t.contains("SQL Server"))
}

/// Why logging in to ComSec failed.
#[derive(Debug)]
pub enum LoginError {
    /// ComSec could not reach its database server; its message was closed with OK. Nothing
    /// a person needs to do in ComSec: retry when the server is back.
    ServerUnreachable(String),
    Failed(String),
}

impl std::fmt::Display for LoginError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            LoginError::ServerUnreachable(text) => write!(
                f,
                "ComSec cannot reach its database server (is the ComSec server PC on?): {text}"
            ),
            LoginError::Failed(reason) => f.write_str(reason),
        }
    }
}

impl From<String> for LoginError {
    fn from(reason: String) -> Self {
        LoginError::Failed(reason)
    }
}

impl From<LoginError> for String {
    fn from(e: LoginError) -> Self {
        e.to_string()
    }
}

/// If ComSec is showing its "cannot reach the database server" message, closes it with OK
/// (it only reports the error) and returns its text.
pub fn dismiss_server_error(cfg: &WorkerConfig, automation: &IUIAutomation) -> Option<String> {
    let ComSecState::UnexpectedWindow { hwnd, title, text, .. } = detect(cfg) else {
        return None;
    };
    if !is_server_error(&title, &text) {
        return None;
    }
    let handle = hwnd_from_usize(usize::from_str_radix(hwnd.trim_start_matches("0x"), 16).unwrap_or(0));
    let _ = actions::perform(automation, handle, Request::PressNamed { name: "OK" });
    let start = Instant::now();
    while find_any_window(cfg, SERVER_ERROR_TITLE).is_some() && start.elapsed() < Duration::from_secs(10) {
        sleep(POLL);
    }
    Some(text.join(" "))
}

/// The ComSec window with exactly this title, of any class (also standard dialogs such as
/// "Save As").
pub fn find_any_window(cfg: &WorkerConfig, title: &str) -> Option<TopLevelWindow> {
    comsec_windows(cfg).1.into_iter().find(|w| w.title == title)
}

/// The ComSec window with exactly this title (not a message box).
pub fn find_window(cfg: &WorkerConfig, title: &str) -> Option<TopLevelWindow> {
    comsec_windows(cfg)
        .1
        .into_iter()
        .find(|w| w.title == title && w.class_name != "#32770")
}

/// The main ComSec window ("Superior ComSec" or "Superior ComSec - <company>").
pub fn main_window(cfg: &WorkerConfig) -> Option<TopLevelWindow> {
    largest(
        comsec_windows(cfg)
            .1
            .into_iter()
            .filter(|w| w.title.starts_with(&cfg.main_window_title_prefix) && w.class_name != "#32770"),
    )
}

/// The largest window: ComSec's main window, when small windows of ComSec also have
/// "Superior ComSec" in their title (seen on the AI PC with ComSec open for a while:
/// the identity check read a small one and found no server).
fn largest(windows: impl Iterator<Item = TopLevelWindow>) -> Option<TopLevelWindow> {
    windows.max_by_key(|w| i64::from(w.rect.width().max(0)) * i64::from(w.rect.height().max(0)))
}

/// Waits until `find` returns a window, or reports a ComSec dialog that appeared instead.
pub fn wait_window(
    cfg: &WorkerConfig,
    what: &str,
    timeout: Duration,
    find: impl Fn() -> Option<TopLevelWindow>,
) -> Result<TopLevelWindow, String> {
    let start = Instant::now();
    loop {
        if let Some(w) = find() {
            return Ok(w);
        }
        if let ComSecState::UnexpectedWindow { title, text, .. } = detect(cfg) {
            return Err(format!(
                "ComSec showed \"{title}\" while waiting for {what}: {}",
                text.join(" | ")
            ));
        }
        if start.elapsed() >= timeout {
            return Err(format!(
                "{what} did not appear within {} s",
                timeout.as_secs()
            ));
        }
        sleep(POLL);
    }
}

/// Waits until no ComSec window has this title.
pub fn wait_closed(cfg: &WorkerConfig, title: &str, timeout: Duration) -> Result<(), String> {
    let start = Instant::now();
    while find_window(cfg, title).is_some() {
        if let ComSecState::UnexpectedWindow { title: t, text, .. } = detect(cfg) {
            return Err(format!(
                "ComSec showed \"{t}\" while closing \"{title}\": {}",
                text.join(" | ")
            ));
        }
        if start.elapsed() >= timeout {
            return Err(format!(
                "\"{title}\" did not close within {} s",
                timeout.as_secs()
            ));
        }
        sleep(POLL);
    }
    Ok(())
}

fn is_hung(w: &TopLevelWindow) -> bool {
    unsafe { IsHungAppWindow(hwnd_from_usize(w.handle)).as_bool() }
}

fn window_texts(w: &TopLevelWindow) -> Vec<String> {
    win32::child_windows(hwnd_from_usize(w.handle), true, 500)
        .into_iter()
        .filter(|c| c.visible && !c.password)
        .filter_map(|c| c.text)
        .filter(|t| !t.trim().is_empty())
        .collect()
}

/// Classifies what ComSec is showing. Only reads.
pub fn detect(cfg: &WorkerConfig) -> ComSecState {
    let (pids, windows) = comsec_windows(cfg);
    if pids.is_empty() {
        return ComSecState::NotRunning;
    }
    if let Some(w) = windows.iter().find(|w| is_hung(w)) {
        return ComSecState::NotResponding {
            hwnd: w.hwnd.clone(),
            title: w.title.clone(),
        };
    }
    // Message boxes use the standard dialog class and often reuse the app's title
    // ("Superior ComSec"), so the class decides, not the title.
    let is_dialog = |w: &TopLevelWindow| w.class_name == "#32770";
    let is_login = |w: &TopLevelWindow| !is_dialog(w) && w.title == cfg.login_window_title;
    let is_main =
        |w: &TopLevelWindow| !is_dialog(w) && w.title.starts_with(&cfg.main_window_title_prefix);
    let is_helper = |w: &TopLevelWindow| KNOWN_HELPER_TITLES.contains(&w.title.as_str());
    let is_owned_dialog_of_lookup = |w: &TopLevelWindow| {
        matches!(
            w.title.as_str(),
            "Search Company"
                | "Edit Company"
                | "Director"
                | "Secretary"
                | "Initial Member Info"
                | "Allotment Info (for Company)"
                | "Preview"
                | "XLS Export Options"
                | "Save As"
                | "Confirm Save As"
                | "Export"
        )
    };
    if let Some(w) = windows
        .iter()
        .find(|w| !is_login(w) && !is_main(w) && !is_helper(w) && !is_owned_dialog_of_lookup(w))
    {
        return ComSecState::UnexpectedWindow {
            hwnd: w.hwnd.clone(),
            title: w.title.clone(),
            class_name: w.class_name.clone(),
            text: window_texts(w),
        };
    }
    if let Some(w) = windows.iter().find(|w| is_login(w)) {
        return ComSecState::LoginScreen {
            hwnd: w.hwnd.clone(),
        };
    }
    if let Some(w) = largest(windows.iter().filter(|w| is_main(w)).cloned()) {
        return ComSecState::LoggedIn {
            hwnd: w.hwnd,
            title: w.title,
        };
    }
    ComSecState::Starting { pids }
}

fn wait_for(
    cfg: &WorkerConfig,
    timeout: Duration,
    done: impl Fn(&ComSecState) -> bool,
) -> ComSecState {
    let start = Instant::now();
    loop {
        let state = detect(cfg);
        if done(&state) || start.elapsed() >= timeout {
            return state;
        }
        sleep(POLL);
    }
}

/// States that pass while ComSec starts or logs in on a slow PC: a window that is busy
/// loading ("not responding") or an untitled loading window. Waits continue through them;
/// a message box (`#32770`) or any titled window still stops the wait.
fn passing(state: &ComSecState) -> bool {
    match state {
        ComSecState::NotResponding { .. } => true,
        ComSecState::UnexpectedWindow {
            title, class_name, ..
        } => title.trim().is_empty() && class_name != "#32770",
        _ => false,
    }
}

/// How long the login window may take to fill in its fields after it appears.
const LOGIN_READY: Duration = Duration::from_secs(30);

/// The value of a control, waiting up to `timeout` for it to be non-empty (it is read
/// once more at the end; an empty or missing value is returned as "").
fn wait_value(automation: &IUIAutomation, hwnd: HWND, id: &str, timeout: Duration) -> String {
    let start = Instant::now();
    loop {
        let value = find_by_automation_id(automation, hwnd, id)
            .ok()
            .and_then(|e| current_value(&e))
            .unwrap_or_default();
        if !value.trim().is_empty() || start.elapsed() >= timeout {
            return value;
        }
        sleep(POLL);
    }
}

fn settled(state: &ComSecState) -> bool {
    !matches!(
        state,
        ComSecState::NotRunning | ComSecState::Starting { .. }
    )
}

/// Starts ComSec from the configured path, in this desktop session, detached from our
/// pipes (see `win32::spawn_detached`).
pub fn launch(cfg: &WorkerConfig) -> Result<u32, String> {
    let args: Vec<&str> = cfg.comsec_args.iter().map(String::as_str).collect();
    win32::spawn_detached(&cfg.comsec_exe, &args).map(|p| p.pid)
}

/// The user and server the main window displays ("<user>", "Server : <host>").
/// The texts that identify the session: the logged-in user and "Server : <host>".
///
/// They are in the main window's bottom strip (`toolStrip2`), which is read on its own: a
/// read of the whole window with a 600-element limit missed it when Master Listing or
/// another screen was open inside the main window (worker 0.8.0 on the AI PC:
/// "ComSec is connected to \"\""). If the strip is not found, the whole window is read with
/// a much larger limit.
fn main_window_identity(
    automation: &IUIAutomation,
    hwnd: HWND,
    login_name: &str,
) -> Result<(Vec<String>, String), String> {
    let mut texts = status_strip_texts(automation, hwnd).unwrap_or_default();
    let complete = texts.iter().any(|t| t.starts_with("Server :"))
        && texts.iter().any(|t| t.eq_ignore_ascii_case(login_name));
    if !complete {
        let limits = Limits {
            max_depth: 30,
            max_nodes: 8000,
            max_children: 400,
            grid_rows: 0,
            grid_cols: 0,
            max_text: 200,
        };
        let inspector = Inspector::new(false, limits, 2000, 10000)
            .map_err(|e| format!("UI Automation: {e}"))?;
        let tree = inspector.inspect(hwnd, &Default::default())?;
        texts = tree
            .nodes
            .iter()
            .filter(|n| n.control_type == "Text" && !n.name.trim().is_empty())
            .map(|n| n.name.trim().to_string())
            .collect();
    }
    let server = texts
        .iter()
        .find(|t| t.starts_with("Server :"))
        .cloned()
        .unwrap_or_default();
    Ok((texts, server))
}

/// The names of everything in the main window's bottom strip (`toolStrip2`), if found.
fn status_strip_texts(automation: &IUIAutomation, hwnd: HWND) -> Option<Vec<String>> {
    unsafe {
        let root = automation.ElementFromHandle(hwnd).ok()?;
        let by_name = automation
            .CreatePropertyCondition(UIA_NamePropertyId, &VARIANT::from("toolStrip2"))
            .ok()?;
        let strip = root.FindFirst(TreeScope_Descendants, &by_name).ok()?;
        let all = automation.CreateTrueCondition().ok()?;
        let items = strip.FindAll(TreeScope_Descendants, &all).ok()?;
        Some(
            (0..items.Length().unwrap_or(0))
                .filter_map(|i| items.GetElement(i).ok())
                .filter_map(|e| e.CurrentName().ok().map(|n| n.to_string().trim().to_string()))
                .filter(|n| !n.is_empty())
                .collect(),
        )
    }
}

fn verify_main_window(
    cfg: &WorkerConfig,
    automation: &IUIAutomation,
    hwnd: &str,
    title: &str,
    login_name: &str,
) -> Result<LoginOutcome, String> {
    let handle =
        hwnd_from_usize(usize::from_str_radix(hwnd.trim_start_matches("0x"), 16).unwrap_or(0));
    let (texts, server) = main_window_identity(automation, handle, login_name)?;
    let user = texts
        .iter()
        .find(|t| t.eq_ignore_ascii_case(login_name))
        .cloned();
    if !server.contains(cfg.server_host()) {
        let r = win32::window_rect(handle);
        return Err(format!(
            "ComSec is connected to \"{server}\", expected server {} (read from window \"{title}\" {hwnd}, {}x{}; {} texts)",
            cfg.server_host(),
            r.width(),
            r.height(),
            texts.len()
        ));
    }
    match user {
        Some(user) => Ok(LoginOutcome {
            started_comsec: false,
            start_secs: 0,
            login_secs: 0,
            logged_in_now: false,
            user_shown: user,
            server_shown: server,
            main_window_title: title.to_string(),
        }),
        None => Err(format!(
            "ComSec is logged in, but not as \"{login_name}\" (main window shows: {}). Not switching users (plan §4.3.1).",
            texts.join(" | ")
        )),
    }
}

/// Makes sure ComSec is running and logged in as the assistant (plan §4.3.1).
/// Never retries a rejected login, so the account cannot be locked out.
pub fn ensure_logged_in(
    cfg: &WorkerConfig,
    automation: &IUIAutomation,
) -> Result<LoginOutcome, LoginError> {
    // A "cannot reach the server" message left from an earlier try (or a person's) is
    // closed first; this attempt then finds out whether the server is back.
    let login = credentials::load(&cfg.credential_target)?.ok_or_else(|| {
        format!(
            "no ComSec login stored in Credential Manager under \"{}\"; run: comsec-worker credentials set",
            cfg.credential_target
        )
    })?;

    dismiss_server_error(cfg, automation);
    let mut started = false;
    let begun = Instant::now();
    let mut state = detect(cfg);
    if matches!(state, ComSecState::NotRunning) {
        launch(cfg)?;
        started = true;
    }
    if !settled(&state) || started || passing(&state) {
        state = wait_for(cfg, Duration::from_secs(cfg.start_timeout_secs), |s| {
            settled(s) && !passing(s)
        });
    }

    match state {
        ComSecState::LoggedIn { hwnd, title } => {
            restore(automation, &hwnd);
            let mut outcome = verify_main_window(cfg, automation, &hwnd, &title, &login.login_name)?;
            outcome.started_comsec = started;
            outcome.start_secs = begun.elapsed().as_secs();
            Ok(outcome)
        }
        ComSecState::LoginScreen { hwnd } => {
            restore(automation, &hwnd);
            let handle = hwnd_from_usize(
                usize::from_str_radix(hwnd.trim_start_matches("0x"), 16).unwrap_or(0),
            );
            // On a slow PC the login window shows before its fields are filled in.
            let server = wait_value(automation, handle, "cbServerName", LOGIN_READY);
            if !server.eq_ignore_ascii_case(&cfg.server) {
                return Err(format!(
                    "login screen shows server \"{server}\", expected \"{}\"; not logging in",
                    cfg.server
                )
                .into());
            }
            let login_name = BSTR::from(login.login_name.as_str());
            actions::perform(
                automation,
                handle,
                Request::SetText {
                    id: "txtLoginName",
                    value: &login_name,
                },
            )?;
            {
                let password = login.password.to_bstr();
                actions::perform(
                    automation,
                    handle,
                    Request::SetText {
                        id: "txtPassword",
                        value: &password,
                    },
                )?;
            }
            let start_secs = begun.elapsed().as_secs();
            // A slow login can outlast UIA's transaction timeout; the state check below decides.
            let _ = actions::perform(automation, handle, Request::PressId { id: "btnLogin" });
            let pressed = Instant::now();

            let after = wait_for(cfg, Duration::from_secs(cfg.login_timeout_secs), |s| {
                !matches!(
                    s,
                    ComSecState::LoginScreen { .. } | ComSecState::Starting { .. }
                ) && !passing(s)
            });
            match after {
                ComSecState::LoggedIn { hwnd, title } => {
                    let mut outcome = verify_main_window(cfg, automation, &hwnd, &title, &login.login_name)?;
                    outcome.started_comsec = started;
                    outcome.logged_in_now = true;
                    outcome.start_secs = start_secs;
                    outcome.login_secs = pressed.elapsed().as_secs();
                    Ok(outcome)
                }
                ComSecState::UnexpectedWindow { title, text, .. } if is_server_error(&title, &text) => {
                    Err(LoginError::ServerUnreachable(
                        dismiss_server_error(cfg, automation).unwrap_or_else(|| text.join(" ")),
                    ))
                }
                ComSecState::UnexpectedWindow { title, text, .. } => Err(format!(
                    "ComSec showed \"{title}\" after Login: {}. Left open for a person; not retrying.",
                    text.join(" | ")
                )
                .into()),
                ComSecState::LoginScreen { .. } => {
                    Err("still on the login screen after the timeout; login not confirmed, not retrying".to_string().into())
                }
                ComSecState::NotResponding { title, .. } => Err(format!(
                    "\"{title}\" was still not responding {} s after Login",
                    cfg.login_timeout_secs
                )
                .into()),
                other => Err(format!("unexpected state after Login: {other:?}").into()),
            }
        }
        ComSecState::UnexpectedWindow { title, text, .. } if is_server_error(&title, &text) => {
            Err(LoginError::ServerUnreachable(
                dismiss_server_error(cfg, automation).unwrap_or_else(|| text.join(" ")),
            ))
        }
        ComSecState::UnexpectedWindow { title, text, .. } => Err(format!(
            "ComSec is showing \"{title}\" ({}); needs a person before the assistant can continue",
            text.join(" | ")
        )
        .into()),
        ComSecState::NotResponding { title, .. } => {
            Err(format!("ComSec window \"{title}\" is not responding").into())
        }
        ComSecState::NotRunning | ComSecState::Starting { .. } => Err(format!(
            "ComSec did not show its login window within {} s (it may still be starting; the next lookup waits for it again)",
            cfg.start_timeout_secs
        )
        .into()),
    }
}

#[cfg(test)]
mod server_error_tests {
    use super::is_server_error;

    #[test]
    fn recognises_only_the_database_connection_message() {
        let text = vec![
            "A network-related or instance-specific error occurred while establishing a connection to SQL Server.".to_string(),
            "OK".to_string(),
        ];
        assert!(is_server_error("Fatal Error", &text));
        assert!(!is_server_error("Fatal Error", &["Something else went wrong".to_string()]));
        assert!(!is_server_error("Superior ComSec", &text));
    }
}
