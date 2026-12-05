// Copyright 2019-2023 Tauri Programme within The Commons Conservancy
// SPDX-License-Identifier: Apache-2.0
// SPDX-License-Identifier: MIT

#[cfg(feature = "semver")]
use crate::semver_compat::semver_compat_string;

use crate::SingleInstanceCallback;
use tauri::{
    plugin::{self, TauriPlugin},
    AppHandle, Manager, RunEvent, Runtime,
};
use windows_sys::Win32::{
    Foundation::{CloseHandle, GetLastError, ERROR_ALREADY_EXISTS, HWND, LPARAM, LRESULT, WPARAM},
    System::{
        DataExchange::COPYDATASTRUCT,
        LibraryLoader::GetModuleHandleW,
        Threading::{CreateMutexW, ReleaseMutex},
    },
    UI::WindowsAndMessaging::{
        self as w32wm, CreateWindowExW, DefWindowProcW, DestroyWindow, FindWindowW,
        RegisterClassExW, SendMessageW, CREATESTRUCTW, GWLP_USERDATA, GWL_STYLE,
        WINDOW_LONG_PTR_INDEX, WM_COPYDATA, WM_CREATE, WM_DESTROY, WNDCLASSEXW, WS_EX_LAYERED,
        WS_EX_NOACTIVATE, WS_EX_TOOLWINDOW, WS_EX_TRANSPARENT, WS_OVERLAPPED, WS_POPUP, WS_VISIBLE,
    },
};

/// The tag of a later launch's message. 2.4.3 used 1542 for its "|"-joined text, and this format
/// takes a tag of its own, so a process of either kind never reads the other's message as its own.
const WMCOPYDATA_SINGLE_INSTANCE_DATA: usize = 1543;

/// How long a later launch that finds the mutex waits for the running process's hidden window,
/// which the running process makes a moment after it takes the mutex.
const HIDDEN_WINDOW_WAIT: std::time::Duration = std::time::Duration::from_secs(10);

/// How often the wait looks for the hidden window.
const HIDDEN_WINDOW_POLL: std::time::Duration = std::time::Duration::from_millis(50);

struct MutexHandle(isize);

struct TargetWindowHandle(isize);

struct UserData<R: Runtime> {
    app: AppHandle<R>,
    callback: Box<SingleInstanceCallback<R>>,
}

impl<R: Runtime> UserData<R> {
    unsafe fn from_hwnd_raw(hwnd: HWND) -> *mut Self {
        GetWindowLongPtrW(hwnd, GWLP_USERDATA) as *mut Self
    }

    unsafe fn from_hwnd<'a>(hwnd: HWND) -> &'a mut Self {
        &mut *Self::from_hwnd_raw(hwnd)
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
                if !hwnd.is_null() || started.elapsed() >= HIDDEN_WINDOW_WAIT {
                    if !hwnd.is_null() {
                        let cwd = std::env::current_dir().unwrap_or_default();
                        let cwd = cwd.to_str().unwrap_or_default();
                        let data = encode_launch(cwd, &std::env::args().collect::<Vec<String>>());
                        let cds = COPYDATASTRUCT {
                            dwData: WMCOPYDATA_SINGLE_INSTANCE_DATA,
                            cbData: data.len() as _,
                            lpData: data.as_ptr() as _,
                        };
                        unsafe { SendMessageW(hwnd, WM_COPYDATA, 0, &cds as *const _ as _) };
                    }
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

            {
                app.manage(MutexHandle(hmutex as _));

                let userdata = UserData {
                    app: app.clone(),
                    callback,
                };
                let userdata = Box::into_raw(Box::new(userdata));
                let hwnd = create_event_target_window::<R>(&class_name, &window_name, userdata);
                app.manage(TargetWindowHandle(hwnd as _));
            }

            Ok(())
        })
        .on_event(|app, event| {
            if let RunEvent::Exit = event {
                destroy(app);
            }
        })
        .build()
}

pub fn destroy<R: Runtime, M: Manager<R>>(manager: &M) {
    if let Some(hmutex) = manager.try_state::<MutexHandle>() {
        unsafe {
            ReleaseMutex(hmutex.0 as _);
            CloseHandle(hmutex.0 as _);
        }
    }
    if let Some(hwnd) = manager.try_state::<TargetWindowHandle>() {
        unsafe { DestroyWindow(hwnd.0 as _) };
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
            let create_struct = &*(lparam as *const CREATESTRUCTW);
            let userdata = create_struct.lpCreateParams as *const UserData<R>;
            SetWindowLongPtrW(hwnd, GWLP_USERDATA, userdata as _);
            0
        }

        WM_COPYDATA => {
            let cds_ptr = lparam as *const COPYDATASTRUCT;
            // A message of no bytes may carry a null pointer, which is no slice, and is no launch.
            if (*cds_ptr).dwData == WMCOPYDATA_SINGLE_INSTANCE_DATA && (*cds_ptr).cbData > 0 && !(*cds_ptr).lpData.is_null() {
                let userdata = UserData::<R>::from_hwnd(hwnd);

                let data = std::slice::from_raw_parts((*cds_ptr).lpData as *const u8, (*cds_ptr).cbData as usize);
                if let Some((cwd, args)) = decode_launch(data) {
                    userdata.run_callback(args, cwd);
                }
            }
            1
        }

        WM_DESTROY => {
            let userdata = UserData::<R>::from_hwnd_raw(hwnd);
            drop(Box::from_raw(userdata));
            0
        }
        _ => DefWindowProcW(hwnd, msg, wparam, lparam),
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
/// fields of that format.
fn decode_launch(mut data: &[u8]) -> Option<(String, Vec<String>)> {
    let mut fields = Vec::new();
    while !data.is_empty() {
        let (length, rest) = data.split_first_chunk::<4>()?;
        let length = u32::from_le_bytes(*length) as usize;
        if rest.len() < length {
            return None;
        }
        fields.push(String::from_utf8_lossy(&rest[..length]).into_owned());
        data = &rest[length..];
    }
    let mut fields = fields.into_iter();
    let cwd = fields.next()?;

    Some((cwd, fields.collect()))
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
    w32wm::SetWindowLongW(hwnd, index, value as _) as _
}

#[cfg(target_pointer_width = "64")]
#[allow(non_snake_case)]
unsafe fn SetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX, value: isize) -> isize {
    w32wm::SetWindowLongPtrW(hwnd, index, value)
}

#[cfg(target_pointer_width = "32")]
#[allow(non_snake_case)]
unsafe fn GetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX) -> isize {
    w32wm::GetWindowLongW(hwnd, index) as _
}

#[cfg(target_pointer_width = "64")]
#[allow(non_snake_case)]
unsafe fn GetWindowLongPtrW(hwnd: HWND, index: WINDOW_LONG_PTR_INDEX) -> isize {
    w32wm::GetWindowLongPtrW(hwnd, index)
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

    /// Bytes cut short, or a length past their end, read as nothing rather than as a launch.
    #[test]
    fn a_message_cut_short_is_no_launch() {
        let sent = encode_launch("C:\\", &["TabularrShell.exe".to_string()]);

        assert_eq!(decode_launch(&sent[..sent.len() - 1]), None);
        assert_eq!(decode_launch(&sent[..2]), None);
        assert_eq!(decode_launch(&[]), None);
        assert_eq!(decode_launch(&[255, 255, 255, 255, b'a']), None);
    }
}
