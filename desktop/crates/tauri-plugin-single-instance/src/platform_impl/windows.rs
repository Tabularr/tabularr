// Copyright 2019-2023 Tauri Programme within The Commons Conservancy
// SPDX-License-Identifier: Apache-2.0
// SPDX-License-Identifier: MIT

#[cfg(feature = "semver")]
use crate::semver_compat::semver_compat_string;

use crate::{SingleInstanceCallback, manage_instance_lock};
use tauri::{
    AppHandle, Resource, Runtime,
    plugin::{self, TauriPlugin},
};
use windows_sys::Win32::{
    Foundation::{CloseHandle, ERROR_ALREADY_EXISTS, GetLastError, HWND, LPARAM, LRESULT, WPARAM},
    System::{
        DataExchange::COPYDATASTRUCT,
        LibraryLoader::GetModuleHandleW,
        Threading::{CreateMutexW, ReleaseMutex},
    },
    UI::WindowsAndMessaging::{
        self as w32wm, AllowSetForegroundWindow, CREATESTRUCTW, CreateWindowExW, DefWindowProcW,
        DestroyWindow, FindWindowW, GWL_STYLE, GWLP_USERDATA, GetWindowThreadProcessId,
        RegisterClassExW, SMTO_NORMAL, SendMessageTimeoutW, WINDOW_LONG_PTR_INDEX, WM_COPYDATA,
        WM_CREATE, WM_DESTROY, WNDCLASSEXW, WS_EX_LAYERED, WS_EX_NOACTIVATE, WS_EX_TOOLWINDOW,
        WS_EX_TRANSPARENT, WS_OVERLAPPED, WS_POPUP, WS_VISIBLE,
    },
};

/// The "|"-joined text of 2.4.3 and older, which splits any argument that holds a "|". It is still
/// read from a later launch of an older build.
const WMCOPYDATA_SINGLE_INSTANCE_DATA: usize = 1542;
/// Tabularr's format: the working folder and each argument as its length and its text, which
/// `encode_launch` writes. The published 2.5.5 sends its arguments split by NUL under the same tag,
/// and this copy never reads that, because every launch it answers is a Tabularr build that sends
/// fields with their lengths.
const WMCOPYDATA_SINGLE_INSTANCE_DATA_FIELDS: usize = 1543;

/// How long the second instance waits for the first instance to take its arguments.
const FORWARD_TIMEOUT_MS: u32 = 10_000;

/// How long a later launch that finds the mutex waits for the running process's hidden window,
/// which the running process makes a moment after it takes the mutex. The published 2.5.5 waits
/// 1 s and then ends with the launch lost.
const HIDDEN_WINDOW_WAIT: std::time::Duration = std::time::Duration::from_secs(10);

/// How often the wait looks for the hidden window.
const HIDDEN_WINDOW_POLL: std::time::Duration = std::time::Duration::from_millis(50);

/// Owns the named mutex and the event target window, released when the app exits
/// (see [`crate::destroy`]).
struct InstanceLock {
    mutex: isize,
    window: isize,
}

impl Resource for InstanceLock {}

impl Drop for InstanceLock {
    fn drop(&mut self) {
        unsafe {
            ReleaseMutex(self.mutex as _);
            CloseHandle(self.mutex as _);
            DestroyWindow(self.window as _);
        }
    }
}

struct UserData<R: Runtime> {
    app: AppHandle<R>,
    callback: Box<SingleInstanceCallback<R>>,
}

impl<R: Runtime> UserData<R> {
    unsafe fn from_hwnd_raw(hwnd: HWND) -> *mut Self {
        unsafe { GetWindowLongPtrW(hwnd, GWLP_USERDATA) as *mut Self }
    }

    unsafe fn from_hwnd<'a>(hwnd: HWND) -> &'a mut Self {
        unsafe { &mut *Self::from_hwnd_raw(hwnd) }
    }

    fn run_callback(&mut self, args: Vec<String>, cwd: String) {
        (self.callback)(&self.app, args, cwd)
    }
}

pub fn init<R: Runtime>(callback: Box<SingleInstanceCallback<R>>) -> TauriPlugin<R> {
    plugin::Builder::new("single-instance")
        .setup(|app, _api| {
            #[allow(unused_mut)]
            let mut id = app.config().identifier.clone();
            #[cfg(feature = "semver")]
            {
                id.push('_');
                id.push_str(semver_compat_string(&app.package_info().version).as_str());
            }

            let class_name = encode_wide(format!("{id}-sic"));
            let window_name = encode_wide(format!("{id}-siw"));
            let mutex_name = encode_wide(format!("{id}-sim"));

            let mut hmutex =
                unsafe { CreateMutexW(std::ptr::null(), true.into(), mutex_name.as_ptr()) };

            // A process that finds the mutex hands its launch to the running process's hidden
            // window. The running process takes the mutex a moment before it makes that window, so
            // a launch at the same moment waits for the window rather than going on as a second
            // full instance. While it waits, the running process may end, and the launch then
            // takes the mutex and is the first. A running process that never makes its window
            // within the wait keeps the mutex, and the launch ends rather than run beside it.
            let started = std::time::Instant::now();
            while unsafe { GetLastError() } == ERROR_ALREADY_EXISTS {
                let hwnd = unsafe { FindWindowW(class_name.as_ptr(), window_name.as_ptr()) };
                if !hwnd.is_null() {
                    forward_launch(hwnd);
                    app.cleanup_before_exit();
                    std::process::exit(0);
                }
                if started.elapsed() >= HIDDEN_WINDOW_WAIT {
                    tracing::warn!(
                        "single_instance detected an existing instance mutex, but the target window was not found within {}s",
                        HIDDEN_WINDOW_WAIT.as_secs()
                    );
                    app.cleanup_before_exit();
                    std::process::exit(0);
                }
                std::thread::sleep(HIDDEN_WINDOW_POLL);
                // This process's handle keeps the mutex alive, so it lets go before it asks again.
                unsafe {
                    CloseHandle(hmutex);
                    hmutex = CreateMutexW(std::ptr::null(), true.into(), mutex_name.as_ptr());
                }
            }

            let userdata = UserData {
                app: app.clone(),
                callback,
            };
            let userdata = Box::into_raw(Box::new(userdata));
            let hwnd = create_event_target_window::<R>(&class_name, &window_name, userdata);
            manage_instance_lock(
                app,
                InstanceLock {
                    mutex: hmutex as _,
                    window: hwnd as _,
                },
            );

            Ok(())
        })
        .build()
}

/// Hands this launch's working folder and arguments to the running process's hidden window.
fn forward_launch(hwnd: HWND) {
    unsafe {
        // Windows lets us bring a window to the front, but not the first instance. Hand that right
        // over before we exit, so focusing a window from the callback works. Windows takes it back
        // if the user switches to another app in the meantime.
        let mut pid = 0;
        GetWindowThreadProcessId(hwnd, &mut pid);
        if pid != 0 {
            AllowSetForegroundWindow(pid);
        }

        let cwd = std::env::current_dir().unwrap_or_default().to_string_lossy().into_owned();
        let args = std::env::args_os()
            .map(|arg| arg.to_string_lossy().into_owned())
            .collect::<Vec<String>>();
        let data = encode_launch(&cwd, &args);
        let cds = COPYDATASTRUCT {
            dwData: WMCOPYDATA_SINGLE_INSTANCE_DATA_FIELDS,
            cbData: data.len() as _,
            lpData: data.as_ptr() as _,
        };

        let sent = SendMessageTimeoutW(
            hwnd,
            WM_COPYDATA,
            0,
            &cds as *const _ as _,
            SMTO_NORMAL,
            FORWARD_TIMEOUT_MS,
            std::ptr::null_mut(),
        );
        if sent == 0 {
            tracing::warn!(
                "single_instance failed to forward arguments to the running instance within {FORWARD_TIMEOUT_MS}ms (error {})",
                GetLastError()
            );
        }
    }
}

unsafe extern "system" fn single_instance_window_proc<R: Runtime>(
    hwnd: HWND,
    msg: u32,
    wparam: WPARAM,
    lparam: LPARAM,
) -> LRESULT {
    match msg {
        WM_CREATE => {
            let create_struct = unsafe { &*(lparam as *const CREATESTRUCTW) };
            let userdata = create_struct.lpCreateParams as *const UserData<R>;
            unsafe { SetWindowLongPtrW(hwnd, GWLP_USERDATA, userdata as _) };
            0
        }

        WM_COPYDATA => {
            let cds = unsafe { &*(lparam as *const COPYDATASTRUCT) };
            if cds.dwData != WMCOPYDATA_SINGLE_INSTANCE_DATA_FIELDS
                && cds.dwData != WMCOPYDATA_SINGLE_INSTANCE_DATA
            {
                return 1;
            }

            // A message of no bytes may carry a null pointer, which is no slice, and is no launch.
            let bytes = if cds.lpData.is_null() {
                &[][..]
            } else {
                unsafe { std::slice::from_raw_parts(cds.lpData as *const u8, cds.cbData as _) }
            };
            let launch = if cds.dwData == WMCOPYDATA_SINGLE_INSTANCE_DATA_FIELDS {
                decode_launch(bytes)
            } else {
                decode_joined_launch(bytes)
            };

            if let Some((cwd, args)) = launch {
                let userdata = unsafe { UserData::<R>::from_hwnd(hwnd) };
                userdata.run_callback(args, cwd);
            }
            1
        }

        WM_DESTROY => {
            let userdata = unsafe { UserData::<R>::from_hwnd_raw(hwnd) };
            drop(unsafe { Box::from_raw(userdata) });
            0
        }
        _ => unsafe { DefWindowProcW(hwnd, msg, wparam, lparam) },
    }
}

/// The bytes a later launch sends: its working folder and then each argument, each as its length in
/// bytes, four bytes little-endian, followed by its UTF-8 text. No character is a separator, so an
/// argument that holds "|", as a URL can, or any other character arrives whole.
fn encode_launch(cwd: &str, args: &[String]) -> Vec<u8> {
    let mut data = Vec::new();
    for field in std::iter::once(cwd).chain(args.iter().map(String::as_str)) {
        data.extend_from_slice(&(field.len() as u32).to_le_bytes());
        data.extend_from_slice(field.as_bytes());
    }

    data
}

/// The working folder and the arguments a later launch sent, or None when the bytes are not whole
/// fields of that format or a field is not UTF-8.
fn decode_launch(mut data: &[u8]) -> Option<(String, Vec<String>)> {
    let mut fields = Vec::new();
    while !data.is_empty() {
        let (length, rest) = data.split_first_chunk::<4>()?;
        let length = u32::from_le_bytes(*length) as usize;
        if rest.len() < length {
            return None;
        }
        fields.push(String::from_utf8(rest[..length].to_vec()).ok()?);
        data = &rest[length..];
    }
    let mut fields = fields.into_iter();
    let cwd = fields.next()?;

    Some((cwd, fields.collect()))
}

/// The working folder and the arguments of an older build's "|"-joined text, which ends at its NUL,
/// or None when it holds nothing or is not UTF-8.
fn decode_joined_launch(data: &[u8]) -> Option<(String, Vec<String>)> {
    let text = data.split(|byte| *byte == 0).next().unwrap_or_default();
    if text.is_empty() {
        return None;
    }
    let text = std::str::from_utf8(text).ok()?;
    let mut parts = text.split('|');
    let cwd = parts.next().unwrap_or_default().to_string();

    Some((cwd, parts.map(str::to_string).collect()))
}

fn create_event_target_window<R: Runtime>(
    class_name: &[u16],
    window_name: &[u16],
    userdata: *const UserData<R>,
) -> HWND {
    unsafe {
        let class = WNDCLASSEXW {
            cbSize: std::mem::size_of::<WNDCLASSEXW>() as u32,
            style: 0,
            lpfnWndProc: Some(single_instance_window_proc::<R>),
            cbClsExtra: 0,
            cbWndExtra: 0,
            hInstance: GetModuleHandleW(std::ptr::null()),
            hIcon: std::ptr::null_mut(),
            hCursor: std::ptr::null_mut(),
            hbrBackground: std::ptr::null_mut(),
            lpszMenuName: std::ptr::null(),
            lpszClassName: class_name.as_ptr(),
            hIconSm: std::ptr::null_mut(),
        };

        RegisterClassExW(&class);

        let hwnd = CreateWindowExW(
            WS_EX_NOACTIVATE
            | WS_EX_TRANSPARENT
            | WS_EX_LAYERED
            // WS_EX_TOOLWINDOW prevents this window from ever showing up in the taskbar, which
            // we want to avoid. If you remove this style, this window won't show up in the
            // taskbar *initially*, but it can show up at some later point. This can sometimes
            // happen on its own after several hours have passed, although this has proven
            // difficult to reproduce. Alternatively, it can be manually triggered by killing
            // `explorer.exe` and then starting the process back up.
            // It is unclear why the bug is triggered by waiting for several hours.
            | WS_EX_TOOLWINDOW,
            class_name.as_ptr(),
            window_name.as_ptr(),
            WS_OVERLAPPED,
            0,
            0,
            0,
            0,
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            GetModuleHandleW(std::ptr::null()),
            userdata as _,
        );
        SetWindowLongPtrW(
            hwnd,
            GWL_STYLE,
            // The window technically has to be visible to receive WM_PAINT messages (which are used
            // for delivering events during resizes), but it isn't displayed to the user because of
            // the LAYERED style.
            (WS_VISIBLE | WS_POPUP) as isize,
        );
        hwnd
    }
}

pub fn encode_wide(string: impl AsRef<std::ffi::OsStr>) -> Vec<u16> {
    std::os::windows::prelude::OsStrExt::encode_wide(string.as_ref())
        .chain(std::iter::once(0))
        .collect()
}

#[cfg(target_pointer_width = "32")]
#[allow(non_snake_case)]
unsafe fn SetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX, value: isize) -> isize {
    unsafe { w32wm::SetWindowLongW(hwnd, index, value as _) as _ }
}

#[cfg(target_pointer_width = "64")]
#[allow(non_snake_case)]
unsafe fn SetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX, value: isize) -> isize {
    unsafe { w32wm::SetWindowLongPtrW(hwnd, index, value) }
}

#[cfg(target_pointer_width = "32")]
#[allow(non_snake_case)]
unsafe fn GetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX) -> isize {
    unsafe { w32wm::GetWindowLongW(hwnd, index) as _ }
}

#[cfg(target_pointer_width = "64")]
#[allow(non_snake_case)]
unsafe fn GetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX) -> isize {
    unsafe { w32wm::GetWindowLongPtrW(hwnd, index) }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A later launch's arguments arrive as it sent them, each whole, also one that holds the
    /// separator the plugin used to join them with, as a URL can, an empty one, and a working
    /// folder that holds it.
    #[test]
    fn a_later_launchs_arguments_arrive_whole() {
        let args: Vec<String> = [r"C:\Program Files\Tabularr\TabularrShell.exe", "tabularr://open?a=1|b=2", "", "--port=9", "naïve ✓"]
            .iter()
            .map(|arg| arg.to_string())
            .collect();
        let sent = encode_launch(r"C:\Users\a|b", &args);

        assert_eq!(decode_launch(&sent), Some((r"C:\Users\a|b".to_string(), args)));
    }

    /// An empty last argument is kept, which a format ended by its separator would lose.
    #[test]
    fn an_empty_last_argument_arrives() {
        let args = vec!["TabularrShell.exe".to_string(), String::new()];

        assert_eq!(decode_launch(&encode_launch("C:\\", &args)), Some(("C:\\".to_string(), args)));
    }

    /// Bytes cut short, or a length past their end, read as nothing rather than as a launch.
    #[test]
    fn a_message_cut_short_is_no_launch() {
        let sent = encode_launch("C:\\", &["TabularrShell.exe".to_string()]);

        assert_eq!(decode_launch(&sent[..sent.len() - 1]), None);
        assert_eq!(decode_launch(&sent[..2]), None);
        assert_eq!(decode_launch(&[]), None);
        assert_eq!(decode_launch(&[255, 255, 255, 255, b'a']), None);
    }

    /// Bytes that are not UTF-8 are no launch, as the Mac's socket and the Linux session bus refuse
    /// them, rather than a launch whose arguments carry replacement characters.
    #[test]
    fn a_message_that_is_not_utf8_is_no_launch() {
        let mut sent = encode_launch("C:\\", &["TabularrShell.exe".to_string(), "--focus".to_string()]);
        let last = sent.len() - 1;
        sent[last] = 0xFF;

        assert_eq!(decode_launch(&sent), None);
        assert_eq!(decode_joined_launch(b"C:\\|TabularrShell.exe|--focu\xFF\0"), None);
    }

    /// An older build's "|"-joined text still reaches the running process, as far as it can say.
    #[test]
    fn an_older_builds_joined_launch_is_read() {
        assert_eq!(
            decode_joined_launch(b"C:\\|TabularrShell.exe|--focus\0"),
            Some(("C:\\".to_string(), vec!["TabularrShell.exe".to_string(), "--focus".to_string()]))
        );
        assert_eq!(decode_joined_launch(b"\0"), None);
        assert_eq!(decode_joined_launch(b""), None);
    }
}
