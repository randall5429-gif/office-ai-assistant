//! Win32 window enumeration, process details and read-only text retrieval.

use std::collections::HashMap;
use std::ffi::c_void;

use serde::Serialize;
use windows::Win32::Foundation::WAIT_OBJECT_0;
use windows::Win32::Foundation::{CloseHandle, HANDLE, HWND, LPARAM, RECT, WPARAM};
use windows::Win32::Security::{GetTokenInformation, TOKEN_ELEVATION, TOKEN_QUERY, TokenElevation};
use windows::Win32::System::RemoteDesktop::ProcessIdToSessionId;
use windows::Win32::System::SystemInformation::{IMAGE_FILE_MACHINE, IMAGE_FILE_MACHINE_UNKNOWN};
use windows::Win32::System::Threading::{
    CREATE_NO_WINDOW, CreateProcessW, GetCurrentProcess, GetExitCodeProcess, IsWow64Process2,
    OpenProcess, OpenProcessToken, PROCESS_INFORMATION, PROCESS_NAME_WIN32,
    PROCESS_QUERY_LIMITED_INFORMATION, QueryFullProcessImageNameW, STARTUPINFOW,
    WaitForSingleObject,
};
use windows::Win32::UI::WindowsAndMessaging::{
    ES_PASSWORD, EnumChildWindows, EnumWindows, GA_PARENT, GWL_STYLE, GetAncestor, GetClassNameW,
    GetDlgCtrlID, GetWindowLongW, GetWindowRect, GetWindowTextW, GetWindowThreadProcessId,
    IsWindowVisible, SMTO_ABORTIFHUNG, SendMessageTimeoutW, WM_GETTEXT, WM_GETTEXTLENGTH,
    WS_DISABLED,
};
use windows::core::{BOOL, HSTRING, PCWSTR, PWSTR};

use crate::clip;

/// Longest control text retrieved through WM_GETTEXT, in UTF-16 units.
const MAX_WIN32_TEXT: usize = 4096;

#[derive(Debug, Clone, Copy, Serialize, PartialEq, Eq)]
pub struct Rect {
    pub left: i32,
    pub top: i32,
    pub right: i32,
    pub bottom: i32,
}

impl Rect {
    pub fn width(&self) -> i32 {
        self.right - self.left
    }
    pub fn height(&self) -> i32 {
        self.bottom - self.top
    }
    pub fn is_empty(&self) -> bool {
        self.width() <= 0 || self.height() <= 0
    }
    pub fn center_y(&self) -> i32 {
        (self.top + self.bottom) / 2
    }
}

impl From<RECT> for Rect {
    fn from(r: RECT) -> Self {
        Rect {
            left: r.left,
            top: r.top,
            right: r.right,
            bottom: r.bottom,
        }
    }
}

pub fn hwnd_hex(hwnd: HWND) -> String {
    format!("0x{:08X}", hwnd.0 as usize)
}

pub fn hwnd_from_usize(value: usize) -> HWND {
    HWND(value as *mut c_void)
}

#[derive(Debug, Clone, Serialize)]
pub struct TopLevelWindow {
    pub hwnd: String,
    #[serde(skip)]
    pub handle: usize,
    pub pid: u32,
    pub process_name: Option<String>,
    pub title: String,
    pub class_name: String,
    pub visible: bool,
    pub rect: Rect,
}

#[derive(Debug, Clone, Serialize)]
pub struct ProcessInfo {
    pub pid: u32,
    pub name: Option<String>,
    pub path: Option<String>,
    /// Architecture the process runs as: x86 for a 32-bit process on 64-bit Windows.
    pub architecture: Option<String>,
    pub elevated: Option<bool>,
    pub session_id: Option<u32>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub errors: Vec<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Win32Child {
    pub hwnd: String,
    pub parent: String,
    pub class_name: String,
    pub control_id: i32,
    /// Window style bits (GWL_STYLE), e.g. DTS_SHOWNONE on a date picker with a tick box.
    pub style: u32,
    pub rect: Rect,
    pub visible: bool,
    pub enabled: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub password: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub text: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub text_error: Option<String>,
}

unsafe extern "system" fn collect_hwnd(hwnd: HWND, lparam: LPARAM) -> BOOL {
    let list = unsafe { &mut *(lparam.0 as *mut Vec<HWND>) };
    list.push(hwnd);
    BOOL(1)
}

fn enum_top_level() -> Vec<HWND> {
    let mut list: Vec<HWND> = Vec::new();
    unsafe {
        let _ = EnumWindows(
            Some(collect_hwnd),
            LPARAM(&mut list as *mut Vec<HWND> as isize),
        );
    }
    list
}

/// All descendant windows of `parent`, in the order EnumChildWindows reports them.
fn enum_descendants(parent: HWND) -> Vec<HWND> {
    let mut list: Vec<HWND> = Vec::new();
    unsafe {
        let _ = EnumChildWindows(
            Some(parent),
            Some(collect_hwnd),
            LPARAM(&mut list as *mut Vec<HWND> as isize),
        );
    }
    list
}

pub fn class_name(hwnd: HWND) -> String {
    let mut buf = [0u16; 256];
    let len = unsafe { GetClassNameW(hwnd, &mut buf) };
    String::from_utf16_lossy(&buf[..len.max(0) as usize])
}

/// Caption of a top-level window. Reads the cached title without messaging the target.
pub fn window_title(hwnd: HWND) -> String {
    let mut buf = vec![0u16; 1024];
    let len = unsafe { GetWindowTextW(hwnd, &mut buf) };
    String::from_utf16_lossy(&buf[..len.max(0) as usize])
}

pub fn window_rect(hwnd: HWND) -> Rect {
    let mut r = RECT::default();
    unsafe {
        let _ = GetWindowRect(hwnd, &mut r);
    }
    r.into()
}

pub fn window_pid(hwnd: HWND) -> u32 {
    let mut pid = 0u32;
    unsafe {
        GetWindowThreadProcessId(hwnd, Some(&mut pid));
    }
    pid
}

pub fn is_visible(hwnd: HWND) -> bool {
    unsafe { IsWindowVisible(hwnd).as_bool() }
}

fn window_style(hwnd: HWND) -> u32 {
    unsafe { GetWindowLongW(hwnd, GWL_STYLE) as u32 }
}

/// Reads a control's text with WM_GETTEXTLENGTH/WM_GETTEXT. Both messages only read;
/// SMTO_ABORTIFHUNG keeps a busy target from blocking the inspection.
pub fn control_text(hwnd: HWND, timeout_ms: u32) -> Result<String, String> {
    unsafe {
        let mut len: usize = 0;
        let ok = SendMessageTimeoutW(
            hwnd,
            WM_GETTEXTLENGTH,
            WPARAM(0),
            LPARAM(0),
            SMTO_ABORTIFHUNG,
            timeout_ms,
            Some(&mut len),
        );
        if ok.0 == 0 {
            return Err("WM_GETTEXTLENGTH timed out or failed".into());
        }
        if len == 0 {
            return Ok(String::new());
        }
        let cap = len.min(MAX_WIN32_TEXT) + 1;
        let mut buf = vec![0u16; cap];
        let mut copied: usize = 0;
        let ok = SendMessageTimeoutW(
            hwnd,
            WM_GETTEXT,
            WPARAM(cap),
            LPARAM(buf.as_mut_ptr() as isize),
            SMTO_ABORTIFHUNG,
            timeout_ms,
            Some(&mut copied),
        );
        if ok.0 == 0 {
            return Err("WM_GETTEXT timed out or failed".into());
        }
        Ok(String::from_utf16_lossy(&buf[..copied.min(cap - 1)]))
    }
}

/// Visible (or all, with `include_hidden`) top-level windows with their owning process names.
pub fn list_top_level(include_hidden: bool) -> Vec<TopLevelWindow> {
    let mut names: HashMap<u32, Option<String>> = HashMap::new();
    enum_top_level()
        .into_iter()
        .filter(|&h| include_hidden || is_visible(h))
        .map(|h| {
            let pid = window_pid(h);
            let process_name = names
                .entry(pid)
                .or_insert_with(|| process_path(pid).ok().map(file_name))
                .clone();
            describe_top_level(h, pid, process_name)
        })
        .collect()
}

pub fn describe_top_level(hwnd: HWND, pid: u32, process_name: Option<String>) -> TopLevelWindow {
    TopLevelWindow {
        hwnd: hwnd_hex(hwnd),
        handle: hwnd.0 as usize,
        pid,
        process_name,
        title: window_title(hwnd),
        class_name: class_name(hwnd),
        visible: is_visible(hwnd),
        rect: window_rect(hwnd),
    }
}

/// Every descendant window of `parent`. Text is read unless `read_text` is false; edit
/// controls with ES_PASSWORD are never read.
pub fn child_windows(parent: HWND, read_text: bool, timeout_ms: u32) -> Vec<Win32Child> {
    enum_descendants(parent)
        .into_iter()
        .map(|h| {
            let class = class_name(h);
            let style = window_style(h);
            let password =
                class.to_ascii_lowercase().contains("edit") && style & ES_PASSWORD as u32 != 0;
            let (text, text_error) = if read_text && !password {
                match control_text(h, timeout_ms) {
                    Ok(t) if t.is_empty() => (None, None),
                    Ok(t) => (Some(clip(t, MAX_WIN32_TEXT)), None),
                    Err(e) => (None, Some(e)),
                }
            } else {
                (None, None)
            };
            Win32Child {
                hwnd: hwnd_hex(h),
                parent: hwnd_hex(unsafe { GetAncestor(h, GA_PARENT) }),
                class_name: class,
                control_id: unsafe { GetDlgCtrlID(h) },
                style,
                rect: window_rect(h),
                visible: is_visible(h),
                enabled: style & WS_DISABLED.0 == 0,
                password,
                text,
                text_error,
            }
        })
        .collect()
}

struct OwnedHandle(HANDLE);

impl Drop for OwnedHandle {
    fn drop(&mut self) {
        unsafe {
            let _ = CloseHandle(self.0);
        }
    }
}

fn open_process(pid: u32) -> Result<OwnedHandle, String> {
    unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, pid) }
        .map(OwnedHandle)
        .map_err(|e| format!("OpenProcess({pid}): {e}"))
}

fn image_path(handle: HANDLE) -> Result<String, String> {
    let mut buf = vec![0u16; 1024];
    let mut size = buf.len() as u32;
    unsafe {
        QueryFullProcessImageNameW(
            handle,
            PROCESS_NAME_WIN32,
            PWSTR(buf.as_mut_ptr()),
            &mut size,
        )
    }
    .map_err(|e| format!("QueryFullProcessImageName: {e}"))?;
    Ok(String::from_utf16_lossy(&buf[..size as usize]))
}

pub fn process_path(pid: u32) -> Result<String, String> {
    let handle = open_process(pid)?;
    image_path(handle.0)
}

pub fn file_name(path: String) -> String {
    path.rsplit(['\\', '/']).next().unwrap_or(&path).to_string()
}

fn machine_name(m: IMAGE_FILE_MACHINE) -> String {
    match m.0 {
        0x014c => "x86".into(),
        0x8664 => "x64".into(),
        0xAA64 => "arm64".into(),
        0x01c4 => "arm".into(),
        other => format!("machine 0x{other:04X}"),
    }
}

fn architecture(handle: HANDLE) -> Result<String, String> {
    let mut process = IMAGE_FILE_MACHINE::default();
    let mut native = IMAGE_FILE_MACHINE::default();
    unsafe { IsWow64Process2(handle, &mut process, Some(&mut native)) }
        .map_err(|e| format!("IsWow64Process2: {e}"))?;
    // UNKNOWN means the process is not running under WOW64, so it is native.
    Ok(machine_name(if process == IMAGE_FILE_MACHINE_UNKNOWN {
        native
    } else {
        process
    }))
}

fn elevated(handle: HANDLE) -> Result<bool, String> {
    let mut token = HANDLE::default();
    unsafe { OpenProcessToken(handle, TOKEN_QUERY, &mut token) }
        .map_err(|e| format!("OpenProcessToken: {e}"))?;
    let token = OwnedHandle(token);
    let mut elevation = TOKEN_ELEVATION::default();
    let mut returned = 0u32;
    unsafe {
        GetTokenInformation(
            token.0,
            TokenElevation,
            Some(&mut elevation as *mut TOKEN_ELEVATION as *mut c_void),
            std::mem::size_of::<TOKEN_ELEVATION>() as u32,
            &mut returned,
        )
    }
    .map_err(|e| format!("GetTokenInformation: {e}"))?;
    Ok(elevation.TokenIsElevated != 0)
}

fn session_id(pid: u32) -> Option<u32> {
    let mut id = 0u32;
    unsafe { ProcessIdToSessionId(pid, &mut id) }
        .ok()
        .map(|_| id)
}

fn describe_process(pid: u32, handle: HANDLE, errors: &mut Vec<String>) -> ProcessInfo {
    let path = image_path(handle).map_err(|e| errors.push(e)).ok();
    let architecture = architecture(handle).map_err(|e| errors.push(e)).ok();
    let elevated = elevated(handle).map_err(|e| errors.push(e)).ok();
    ProcessInfo {
        pid,
        name: path.clone().map(file_name),
        path,
        architecture,
        elevated,
        session_id: session_id(pid),
        errors: Vec::new(),
    }
}

pub fn process_info(pid: u32) -> ProcessInfo {
    let mut errors = Vec::new();
    let mut info = match open_process(pid) {
        Ok(handle) => describe_process(pid, handle.0, &mut errors),
        Err(e) => {
            errors.push(e);
            ProcessInfo {
                pid,
                name: None,
                path: None,
                architecture: None,
                elevated: None,
                session_id: session_id(pid),
                errors: Vec::new(),
            }
        }
    };
    info.errors = errors;
    info
}

pub fn current_process_info() -> ProcessInfo {
    let mut errors = Vec::new();
    // The pseudo-handle from GetCurrentProcess must not be closed.
    let mut info = describe_process(
        std::process::id(),
        unsafe { GetCurrentProcess() },
        &mut errors,
    );
    info.errors = errors;
    info
}

/// A process started by `spawn_detached`; the handle is closed on drop.
pub struct SpawnedProcess {
    pub pid: u32,
    handle: OwnedHandle,
}

impl SpawnedProcess {
    /// Waits up to `timeout` for the process to exit: `Some(exit code)`, or `None` if it is
    /// still running.
    pub fn wait(&self, timeout: std::time::Duration) -> Option<u32> {
        let ms = timeout.as_millis().min(u32::MAX as u128) as u32;
        if unsafe { WaitForSingleObject(self.handle.0, ms) } != WAIT_OBJECT_0 {
            return None;
        }
        let mut code = 0u32;
        unsafe { GetExitCodeProcess(self.handle.0, &mut code) }
            .ok()
            .map(|_| code)
    }
}

/// Starts `exe` with `args`, in the exe's folder, without a console window and with handle
/// inheritance off. (`std::process::Command` lets the child inherit every inheritable
/// handle, including our stdout pipe, so a caller reading our output would wait until the
/// child exits.)
pub fn spawn_detached(exe: &std::path::Path, args: &[&str]) -> Result<SpawnedProcess, String> {
    let quote = |s: &str| format!("\"{}\"", s.replace('"', "\\\""));
    let line = std::iter::once(quote(&exe.to_string_lossy()))
        .chain(args.iter().map(|a| quote(a)))
        .collect::<Vec<_>>()
        .join(" ");
    let mut command_line: Vec<u16> = line.encode_utf16().chain([0]).collect();
    let exe_w = HSTRING::from(exe.as_os_str());
    let dir = exe
        .parent()
        .filter(|d| !d.as_os_str().is_empty())
        .map(|d| HSTRING::from(d.as_os_str()));
    let startup = STARTUPINFOW {
        cb: std::mem::size_of::<STARTUPINFOW>() as u32,
        ..Default::default()
    };
    let mut info = PROCESS_INFORMATION::default();
    unsafe {
        CreateProcessW(
            &exe_w,
            Some(PWSTR(command_line.as_mut_ptr())),
            None,
            None,
            false,
            CREATE_NO_WINDOW,
            None,
            dir.as_ref()
                .map(|d| PCWSTR(d.as_ptr()))
                .unwrap_or(PCWSTR::null()),
            &startup,
            &mut info,
        )
    }
    .map_err(|e| format!("could not start {}: {e}", exe.display()))?;
    unsafe {
        let _ = CloseHandle(info.hThread);
    }
    Ok(SpawnedProcess {
        pid: info.dwProcessId,
        handle: OwnedHandle(info.hProcess),
    })
}
