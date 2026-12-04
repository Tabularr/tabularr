//! Noticing that Windows itself is going down.
//!
//! Tauri's `WindowEvent::CloseRequested` carries no close reason. WinForms carried
//! `CloseReason.WindowsShutDown`, and the C# shell this replaces keyed its most important
//! close rule on it. During a logoff or a shutdown the window does not cancel the close to ask
//! a question, because canceling is what puts the app on the "these apps are preventing you
//! from signing out" screen, and the question cannot be answered anyway. The page may already
//! be gone, and a dialog needs somebody still at a desktop that is being torn down.
//!
//! Losing that rule in the port is a regression that shows up only on a real machine at
//! logoff, so the reason is recovered by watching for `WM_QUERYENDSESSION` on the window.
//!
//! Nothing is latched on the way out. `WM_QUERYENDSESSION` can arrive for a shutdown the user
//! or another app then cancels, so the flag is cleared again by the `WM_ENDSESSION` that
//! reports the cancellation. The C# shell measured the alternative: a sticky flag left the
//! window unable to stop the app it owns for the rest of the session.

#![cfg(windows)]

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Mutex;

use windows_sys::Win32::Foundation::{HWND, LPARAM, LRESULT, WPARAM};
use windows_sys::Win32::UI::WindowsAndMessaging::{
    CallWindowProcW, SetWindowLongPtrW, GWLP_WNDPROC, WM_ENDSESSION, WM_NCDESTROY,
    WM_QUERYENDSESSION,
};

/// Set while Windows is asking to end the session, cleared if the session end is canceled.
static SESSION_IS_ENDING: AtomicBool = AtomicBool::new(false);

/// The window procedure tao installed for each watched window, which every message is still
/// handed to.
///
/// There is one entry per window. A single `AtomicIsize` is correct only while there is one
/// window. The moment a second is chained, its `SetWindowLongPtrW` returns a different
/// original procedure and overwrites the stored one, so window A's messages are then forwarded
/// to window B's tao procedure. That hands a window's input to another window's message
/// handler, in a callback that runs across a C ABI frame where nothing may panic.
///
/// It is a Vec rather than a map, because there are a handful of windows at most, this is read
/// on the UI thread for every message, and a linear scan of three pairs beats hashing. The
/// lock is released before the chained call, because holding it across `CallWindowProcW` lets
/// a re-entrant message deadlock the UI thread.
static PREVIOUS_PROCS: Mutex<Vec<(isize, isize)>> = Mutex::new(Vec::new());

pub fn session_is_ending() -> bool {
    SESSION_IS_ENDING.load(Ordering::SeqCst)
}

/// Chain a watcher onto the window's procedure.
///
/// Call it once per window. Everything is still forwarded to tao's own procedure, and this
/// reads two messages on the way past and consumes none.
pub fn watch(hwnd: isize) {
    // Through the fn-pointer type rather than casting the fn item straight to an integer,
    // because the direct cast is a lint and the pointer says what is meant.
    let replacement: unsafe extern "system" fn(HWND, u32, WPARAM, LPARAM) -> LRESULT = watcher;
    let previous =
        unsafe { SetWindowLongPtrW(hwnd as HWND, GWLP_WNDPROC, replacement as isize) };

    remember(hwnd, previous);
}

/// Record this window's original procedure, replacing any entry for the same HWND.
///
/// Windows reuses HWND values once a window is destroyed, so a stale entry for a recycled
/// handle sends a new window's messages to a dead one's procedure. The replace stops that, and
/// `forget()` on `WM_NCDESTROY` keeps the list from growing for the life of the process.
fn remember(hwnd: isize, previous: isize) {
    let Ok(mut procs) = PREVIOUS_PROCS.lock() else {
        // A poisoned lock means another thread panicked while holding it, and nothing here
        // may panic in turn. The cost of giving up is that this window does not chain, which
        // the `previous == 0` branch below handles.
        return;
    };

    if let Some(entry) = procs.iter_mut().find(|(known, _)| *known == hwnd) {
        entry.1 = previous;

        return;
    }

    procs.push((hwnd, previous));
}

fn previous_proc(hwnd: isize) -> isize {
    let Ok(procs) = PREVIOUS_PROCS.lock() else {
        return 0;
    };

    procs
        .iter()
        .find(|(known, _)| *known == hwnd)
        .map(|(_, previous)| *previous)
        .unwrap_or(0)
}

fn forget(hwnd: isize) {
    let Ok(mut procs) = PREVIOUS_PROCS.lock() else {
        return;
    };

    procs.retain(|(known, _)| *known != hwnd);
}

unsafe extern "system" fn watcher(
    hwnd: HWND,
    message: u32,
    wparam: WPARAM,
    lparam: LPARAM,
) -> LRESULT {
    match message {
        WM_QUERYENDSESSION => {
            SESSION_IS_ENDING.store(true, Ordering::SeqCst);
        }
        WM_ENDSESSION => {
            // wparam is FALSE when the session end was canceled after all. Clearing the flag
            // stops a canceled shutdown from leaving this window unable to stop the app it
            // owns.
            if wparam == 0 {
                SESSION_IS_ENDING.store(false, Ordering::SeqCst);
            }
        }
        _ => {}
    }

    // The entry is read before it is dropped, and dropped only after the chained call. This
    // is the last message a window receives, and tao's own procedure still has teardown to do
    // with it, so forgetting first sends WM_NCDESTROY nowhere.
    let previous = previous_proc(hwnd as isize);
    if message == WM_NCDESTROY {
        forget(hwnd as isize);
    }

    if previous == 0 {
        // There is nothing to chain to. Returning 0 for WM_QUERYENDSESSION vetoes the
        // shutdown, which is what this module exists to avoid, so it answers yes.
        return if message == WM_QUERYENDSESSION { 1 } else { 0 };
    }

    let chained: unsafe extern "system" fn(HWND, u32, WPARAM, LPARAM) -> LRESULT =
        std::mem::transmute(previous);

    CallWindowProcW(Some(chained), hwnd, message, wparam, lparam)
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The multi-window regression, asserted on the bookkeeping rather than on real windows,
    /// which no unit test can create.
    ///
    /// A single stored procedure is correct only while there is one window. With two, the
    /// second `watch()` overwrote the first's, and window A's messages were then forwarded to
    /// window B's tao procedure.
    #[test]
    fn each_window_keeps_its_own_previous_procedure() {
        remember(0x1001, 0xAAAA);
        remember(0x1002, 0xBBBB);

        assert_eq!(previous_proc(0x1001), 0xAAAA, "the first window's procedure was overwritten");
        assert_eq!(previous_proc(0x1002), 0xBBBB);

        forget(0x1001);
        forget(0x1002);
    }

    /// Windows reuses HWND values. A stale entry for a recycled handle hands a new window's
    /// messages to a destroyed window's procedure.
    #[test]
    fn a_recycled_handle_replaces_its_entry_rather_than_adding_a_second() {
        remember(0x2001, 0xAAAA);
        remember(0x2001, 0xCCCC);

        assert_eq!(previous_proc(0x2001), 0xCCCC);

        forget(0x2001);
        assert_eq!(previous_proc(0x2001), 0, "the entry outlived the window");
    }

    /// An unwatched window chains to nothing rather than to another window's procedure.
    #[test]
    fn an_unknown_window_has_no_procedure_to_chain_to() {
        assert_eq!(previous_proc(0x3001), 0);
    }
}
