//! Files dragged into the window from Explorer, which is the shell half of Phase 3's drag-in.
//!
//! No browser can do this on its own. An HTML5 `drop` hands JavaScript a `File` object with a
//! name and some bytes, never a path, and a file manager needs the path, because importing
//! moves or copies a file that already exists. The shell therefore reads `CF_HDROP` off the OLE
//! data object and forwards the real paths to the page.
//!
//! The drop target is this module's rather than Tauri's. `disable_drag_drop_handler()` is on,
//! as `main.rs` records, because wry's own handler registers a drop target that swallows every
//! drag over the window, including the in-page HTML5 drags twelve of this app's builders depend
//! on. Turning it off gives those back and costs the file drop, which this module puts back,
//! scoped to real files.
//!
//! Turning it off is not enough on its own. With no handler, wry never calls
//! `SetAllowExternalDrop(false)` either, because that call lives inside the
//! `drop_handler.map(...)` in its `webview2/mod.rs`. WebView2 then keeps its own drop target
//! registered on its child window and handles the drop itself, doing nothing useful with it.
//! Registering on the top-level window does not help, because OLE finds a target by
//! hit-testing the window under the cursor and WebView2's child is on top. Both halves are
//! needed, in this order:
//!
//! 1. `SetAllowExternalDrop(false)` on `ICoreWebView2Controller4`, so WebView2 stops taking
//!    external drops. Internal HTML5 drag and drop is unaffected, because that flag covers
//!    content arriving from outside the webview, which is what this intercepts.
//! 2. `RegisterDragDrop` on the webview's child windows, as wry does it, because that is the
//!    HWND the cursor is over.
//!
//! Nothing here may panic, which is the law `drag_out.rs` states. Every method below is called
//! by ole32 from inside the drag loop, across a C ABI frame on the main thread, and a Rust
//! panic cannot unwind out of one, so the abort guard fires whatever the panic strategy says
//! and the user loses their window mid-gesture. There is no `unwrap`, no `expect` and no
//! indexing that could be out of range. A step that cannot be completed refuses the drag, and
//! the cursor shows no entry, which is a legible answer.
//!
//! Four events cross to the page, and the over-stream is what makes live row targeting
//! possible, because the page has to learn where the cursor is during the drag rather than
//! only where it was released.
//!
//! | event | payload |
//! |---|---|
//! | `shell://drag-enter` | `{x, y, paths}` |
//! | `shell://drag-over`  | `{x, y, paths: []}` |
//! | `shell://drag-leave` | none |
//! | `shell://drag-drop`  | `{x, y, paths}` |
//!
//! `x` and `y` are physical client pixels. The page divides by `devicePixelRatio` to reach the
//! CSS pixels `elementFromPoint` wants, and it does so there rather than here, because that
//! ratio also carries the page zoom, which this process does not know.
//!
//! Everything above is the Windows target. Linux and macOS relay Tauri's own drag-drop events
//! into the same four events, and their arm below says what differs.

use serde::Serialize;

/// One moment of a drag over the window.
///
/// The field names cross into JavaScript, where a rename on either side raises no error.
/// `AppStartSurfaceDeploymentTest::testTheDropVocabularyMatchesOnBothSides` gates them.
#[derive(Serialize, Clone, Debug, Default)]
pub struct DragUpdate {
    /// Client x in physical pixels. See the module note on `devicePixelRatio`.
    pub x: i32,
    /// Client y in physical pixels.
    pub y: i32,
    /// The dragged files, on enter and drop. It is empty on the over-stream, which repeats too
    /// often to carry a path list nothing re-reads.
    pub paths: Vec<String>,
    /// Set when the drag carries this app's private clipboard format, which means these are
    /// rows dragged out of a Tabularr window rather than files from Explorer.
    ///
    /// It is an opaque string the page wrote and the page parses. internal_drag.rs records why
    /// the shell only carries it. It is `None` for every drag from anywhere else, which is the
    /// common case and means the drop is an import.
    ///
    /// It is carried on enter and drop only. The over-stream repeats many times a second and
    /// nothing re-reads it there.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub internal: Option<String>,
}

/// The event names, in one place because both sides have to agree on them.
pub const DRAG_ENTER: &str = "shell://drag-enter";
pub const DRAG_OVER: &str = "shell://drag-over";
pub const DRAG_LEAVE: &str = "shell://drag-leave";
pub const DRAG_DROP: &str = "shell://drag-drop";

/// Let files be dropped on this window.
///
/// It is best effort. A shell that could not register a drop target is a shell without
/// drag-in rather than one that fails to start. Everything else about the window works, and the
/// Import files picker delivers the same paths without a drag.
pub fn install(window: &tauri::WebviewWindow) {
    platform::install(window);
}

/// Take the window's drops again once its page has loaded.
///
/// On a fresh Windows 11 guest on 2026-12-03 the first window took no file dragged in from
/// Explorer, while six later windows took every one. The windows that took drops held a target
/// on WebView2's browser window, and the first held none there, so a drop met whatever target
/// sat further up. WebView2 makes and remakes its windows while a page loads, after
/// [`install`] ran once, so the targets are registered again at each page load, which costs one
/// pass over a handful of child windows. Off Windows Tauri relays the drops, and this does
/// nothing.
pub fn register_again(window: &tauri::WebviewWindow) {
    platform::register_again(window);
}

/// The class of the window WebView2 makes in this process to hold its browser window, the one
/// whose drop target a drag from Explorer meets first in a window that takes drops.
#[cfg_attr(not(any(windows, test)), allow(dead_code))]
pub const BROWSER_WINDOW_CLASS: &str = "Chrome_WidgetWin_0";

/// The start log's line about one registration, or `None` when the browser window took a
/// target. `when` says which registration it was, and `windows` holds each child window's class
/// with whether it took a target, so a line names the step a refusal came from.
#[cfg_attr(not(any(windows, test)), allow(dead_code))]
pub fn registration_note(when: &str, windows: &[(String, bool)]) -> Option<String> {
    if windows.iter().any(|(class, took)| *took && class == BROWSER_WINDOW_CLASS) {
        return None;
    }
    let listed = if windows.is_empty() {
        "the window had no child windows".to_string()
    } else {
        windows
            .iter()
            .map(|(class, took)| format!("{class} {}", if *took { "took one" } else { "did not" }))
            .collect::<Vec<_>>()
            .join(", ")
    };

    Some(format!(
        "drag-in: no WebView2 browser window took a drop target {when}, so files dragged in may not be taken ({listed})"
    ))
}

/// Which of the window's targets a drag of files met as it entered.
#[cfg_attr(not(any(windows, test)), allow(dead_code))]
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DragEntry {
    /// A target on a window of the page, the usual way in.
    Page,
    /// The top-level window's fallback, over the window's own edge. Windows 11 gives a window an
    /// invisible resize border outside its frame, and the page does not cover it, so a drag that
    /// crosses the window's side in small steps meets the top-level window there first, and the
    /// page's target a moment later. On guest 923 every drag that did so found every window of the
    /// page holding its target, so nothing is wrong and nothing is said.
    Frame,
    /// The top-level window's fallback over a window of the page, which held no target.
    NoTarget,
}

#[cfg_attr(not(any(windows, test)), allow(dead_code))]
impl DragEntry {
    /// Whether the targets are registered again, which only a window of the page without one asks
    /// for.
    pub fn registers_again(self) -> bool {
        self == DragEntry::NoTarget
    }
}

/// What a drag that reached the top-level window's fallback met: `under` is the window under the
/// pointer, as `WindowFromPoint` names it, and `top` the top-level window. The top-level window
/// itself under the pointer is its own edge, and any other window, or none, is a window of the
/// page that held no target.
#[cfg_attr(not(any(windows, test)), allow(dead_code))]
pub fn fallback_entry(under: Option<isize>, top: isize) -> DragEntry {
    if under == Some(top) {
        DragEntry::Frame
    } else {
        DragEntry::NoTarget
    }
}

/// The start log's line when a drag of files reaches one of the window's targets, so a drag
/// that leaves no such line never reached this window's targets. A drag that only crosses the
/// window's own edge on its way to the page writes none, because the page's target writes its line
/// a moment later.
#[cfg_attr(not(any(windows, test)), allow(dead_code))]
pub fn drag_note(files: usize, entry: DragEntry) -> Option<String> {
    let what = if files == 1 { "1 file".to_string() } else { format!("{files} files") };
    match entry {
        DragEntry::Page => Some(format!("drag-in: a drag of {what} entered the window")),
        DragEntry::Frame => None,
        DragEntry::NoTarget => Some(format!(
            "drag-in: a drag of {what} reached the window itself, because the window of the page under the pointer held no drop target, so the targets are registered again"
        )),
    }
}

#[cfg(windows)]
mod platform {
    use super::{DragUpdate, DRAG_DROP, DRAG_ENTER, DRAG_LEAVE, DRAG_OVER};

    use std::cell::Cell;
    use std::ffi::c_void;
    use std::os::windows::ffi::OsStringExt;
    use std::ptr;

    use tauri::{Emitter, WebviewWindow};
    use webview2_com::Microsoft::Web::WebView2::Win32::ICoreWebView2Controller4;
    use windows::core::{implement, Interface, Ref, BOOL};
    use windows::Win32::Foundation::{DRAGDROP_E_INVALIDHWND, HWND, LPARAM, POINT, POINTL};
    use windows::Win32::Graphics::Gdi::ScreenToClient;
    use windows::Win32::System::Com::{
        IDataObject, DVASPECT_CONTENT, FORMATETC, TYMED_HGLOBAL,
    };
    use windows::Win32::System::Ole::{
        IDropTarget, IDropTarget_Impl, RegisterDragDrop, ReleaseStgMedium, RevokeDragDrop,
        CF_HDROP, DROPEFFECT, DROPEFFECT_COPY, DROPEFFECT_NONE,
    };
    use windows::Win32::System::SystemServices::MODIFIERKEYS_FLAGS;
    use windows::Win32::UI::Shell::{DragQueryFileW, HDROP};
    use windows::Win32::UI::WindowsAndMessaging::{EnumChildWindows, GetClassNameW, WindowFromPoint};

    pub fn install(window: &WebviewWindow) {
        let owner = window.clone();

        // Both halves run on the main thread, and `with_webview` is what reaches it with the
        // controller in hand. Calling it from `setup()` queues the closure, because the event
        // loop has not started, so this is not a re-entrant dispatch.
        let _ = window.with_webview(move |webview| {
            unsafe {
                // Half one. A failure is ignored, because an older WebView2 runtime with no
                // `ICoreWebView2Controller4` keeps its own drop target and the registration
                // below then finds nothing to do. Drag-in is missing on such a machine and
                // nothing else is.
                let _ = webview
                    .controller()
                    .cast::<ICoreWebView2Controller4>()
                    .and_then(|controller| controller.SetAllowExternalDrop(false));
            }

            let Ok(handle) = owner.hwnd() else {
                return;
            };
            let parent = HWND(handle.0 as *mut c_void);

            // The top-level window's own target is a fallback, which a drag reaches over the
            // window's own edge, or over a window of the page that holds no target. It takes the
            // drag as the others do, and registers them again in the second case alone.
            let fallback: IDropTarget = DropTarget::fallback(parent, owner.clone()).into();
            unsafe {
                let _ = RevokeDragDrop(parent);
                let _ = RegisterDragDrop(parent, &fallback);
            }

            let windows = register_on_children(parent, &owner);
            if let Some(line) = super::registration_note("when the window opened", &windows) {
                crate::note_drag_in(&owner, &line);
            }
        });
    }

    /// Register the targets on every child of the window again, as [`super::register_again`]
    /// describes, on the main thread where `with_webview` runs its closure.
    pub fn register_again(window: &WebviewWindow) {
        let owner = window.clone();
        let _ = window.with_webview(move |_| {
            let Ok(handle) = owner.hwnd() else {
                return;
            };
            let windows = register_on_children(HWND(handle.0 as *mut c_void), &owner);
            if let Some(line) = super::registration_note("after the page loaded", &windows) {
                crate::note_drag_in(&owner, &line);
            }
        });
    }

    /// Register a target on every child of the window, the way wry does, and return each child's
    /// class with whether it took the target.
    ///
    /// The top-level window holds only the fallback. OLE picks a drop target by hit-testing
    /// the window under the cursor and walking up to the first window that holds one, and the
    /// WebView2 child covers the whole client area. `RevokeDragDrop` runs first, because
    /// WebView2 may still hold a registration on that child and registering over one fails with
    /// `DRAGDROP_E_ALREADYREGISTERED` rather than replacing it. A child of WebView2's browser
    /// process belongs to another process, where both calls fail and leave its target alone.
    fn register_on_children(parent: HWND, window: &WebviewWindow) -> Vec<(String, bool)> {
        let mut windows: Vec<(String, bool)> = Vec::new();
        let mut visit = |child: HWND| {
            if let Some(adopted) = adopt(child, window) {
                windows.push(adopted);
            }
            true
        };
        let mut as_trait: &mut dyn FnMut(HWND) -> bool = &mut visit;
        let lparam = LPARAM(&mut as_trait as *mut _ as isize);

        unsafe extern "system" fn each(child: HWND, lparam: LPARAM) -> BOOL {
            // The pointer is the one built two lines above, ole32 never calls this with
            // anything else, and no path here can panic.
            unsafe {
                let visit = &mut *(lparam.0 as *mut &mut dyn FnMut(HWND) -> bool);
                visit(child).into()
            }
        }

        unsafe {
            let _ = EnumChildWindows(Some(parent), Some(each), lparam);
        }

        windows
    }

    /// Take over one child window's drops, and return its class with whether it took the
    /// target, or `None` for a window that is gone.
    fn adopt(child: HWND, window: &WebviewWindow) -> Option<(String, bool)> {
        let target: IDropTarget = DropTarget::new(child, window.clone()).into();

        unsafe {
            // An invalid HWND is the one answer worth skipping. Nothing registered is the
            // ordinary case.
            if RevokeDragDrop(child) == Err(DRAGDROP_E_INVALIDHWND.into()) {
                return None;
            }

            // Nothing keeps `target` alive here. `RegisterDragDrop` takes its own reference,
            // so the object outlives this scope and dropping the local handle returns the
            // count to one. A later registration revokes it, which releases that reference.
            let took = RegisterDragDrop(child, &target).is_ok();

            Some((class_of(child), took))
        }
    }

    /// The class name of `window`, or an empty one when it cannot be read.
    fn class_of(window: HWND) -> String {
        let mut buffer = [0u16; 256];
        let length = unsafe { GetClassNameW(window, &mut buffer) };
        let length = usize::try_from(length).unwrap_or(0).min(buffer.len());

        String::from_utf16_lossy(&buffer[..length])
    }

    /// The window's answer to a drag, moment by moment.
    ///
    /// It uses `Cell` rather than plain fields, because every method takes `&self`, since
    /// ole32 owns the object and calls it through the vtable. It is single-threaded, because an
    /// apartment object is called only on the thread that created it.
    #[implement(IDropTarget)]
    struct DropTarget {
        hwnd: HWND,
        window: WebviewWindow,
        /// Whether the current drag carries files. A drag of something else, such as a
        /// selection of text or an Outlook message, leaves the page alone.
        accepting: Cell<bool>,
        /// The last point the page was told about.
        last: Cell<(i32, i32)>,
        /// Whether this is the top-level window's fallback, which a drag reaches over the
        /// window's own edge or over a window of the page that held no target. See
        /// `super::DragEntry`.
        fallback: bool,
    }

    impl DropTarget {
        fn new(hwnd: HWND, window: WebviewWindow) -> Self {
            Self {
                hwnd,
                window,
                accepting: Cell::new(false),
                last: Cell::new((i32::MIN, i32::MIN)),
                fallback: false,
            }
        }

        fn fallback(hwnd: HWND, window: WebviewWindow) -> Self {
            Self { fallback: true, ..Self::new(hwnd, window) }
        }

        /// Screen coordinates to this window's client area, in physical pixels.
        fn client_point(&self, point: &POINTL) -> (i32, i32) {
            let mut converted = POINT { x: point.x, y: point.y };

            // A failure leaves the point untouched, which is a wrong highlight rather than a
            // broken drag, and there is nothing better to substitute.
            unsafe {
                let _ = ScreenToClient(self.hwnd, &mut converted);
            }

            (converted.x, converted.y)
        }

        /// Tell this window's page and no other.
        ///
        /// It is `emit_to(self.window.label(), ...)` rather than `emit(...)`. Tauri's plain
        /// `emit` goes to every window in the process. With one window the two are the same.
        /// With two, dragging over window A lights the drop highlight in window B as well, and
        /// a drop is handled twice: once by the window the files were dropped on, and once by a
        /// window whose cursor coordinates mean nothing. The coordinates are this window's
        /// client pixels, so another window resolves them against its own layout and highlights
        /// whatever is there.
        fn tell(&self, event: &str, update: DragUpdate) {
            // The page may have navigated or gone, and a drag is not worth a complaint.
            let _ = self.window.emit_to(self.window.label(), event, update);
        }

        /// The same rule for the payload-free events.
        fn tell_bare(&self, event: &str) {
            let _ = self.window.emit_to(self.window.label(), event, ());
        }
    }

    /// This app's private format, when the drag carries it.
    ///
    /// It never fails. A drag without the mark is every drag from every other program, and it
    /// reads as `None`.
    unsafe fn internal_mark(data: &Ref<'_, IDataObject>) -> Option<String> {
        crate::internal_drag::read(data.as_ref()?)
    }

    /// The dragged files, or `None` when the drag carries something that is not files.
    ///
    /// It calls `ReleaseStgMedium` rather than `DragFinish`. wry calls the latter, and a
    /// medium obtained from `GetData` is owned by the caller as a medium, so
    /// `ReleaseStgMedium` is the call that frees whichever arm of the union it turned out to
    /// be. Calling both is a double free.
    unsafe fn dropped_paths(data: &Ref<'_, IDataObject>) -> Option<Vec<String>> {
        let object = data.as_ref()?;

        let wanted = FORMATETC {
            cfFormat: CF_HDROP.0,
            ptd: ptr::null_mut(),
            dwAspect: DVASPECT_CONTENT.0,
            lindex: -1,
            tymed: TYMED_HGLOBAL.0 as u32,
        };

        // `DV_E_FORMATETC` here is the ordinary answer for a drag that is not files.
        let mut medium = unsafe { object.GetData(&wanted) }.ok()?;
        let drop_handle = HDROP(unsafe { medium.u.hGlobal }.0);

        // 0xFFFFFFFF asks for the count rather than for a name.
        let count = unsafe { DragQueryFileW(drop_handle, 0xFFFF_FFFF, None) };
        let mut paths = Vec::with_capacity(count as usize);

        for index in 0..count {
            // The length first, because a path may be longer than MAX_PATH.
            let length = unsafe { DragQueryFileW(drop_handle, index, None) } as usize;
            if length == 0 {
                continue;
            }

            let mut buffer = vec![0u16; length + 1];
            unsafe { DragQueryFileW(drop_handle, index, Some(&mut buffer)) };

            // Slicing to `length` is in range, because the buffer was sized from it a line
            // ago.
            paths.push(
                std::ffi::OsString::from_wide(&buffer[..length])
                    .to_string_lossy()
                    .into_owned(),
            );
        }

        unsafe { ReleaseStgMedium(&mut medium) };

        if paths.is_empty() {
            None
        } else {
            Some(paths)
        }
    }

    #[allow(non_snake_case)]
    impl IDropTarget_Impl for DropTarget_Impl {
        fn DragEnter(
            &self,
            pDataObj: Ref<'_, IDataObject>,
            _grfKeyState: MODIFIERKEYS_FLAGS,
            pt: &POINTL,
            pdwEffect: *mut DROPEFFECT,
        ) -> windows::core::Result<()> {
            let paths = unsafe { dropped_paths(&pDataObj) };
            self.accepting.set(paths.is_some());

            let effect = if paths.is_some() {
                DROPEFFECT_COPY
            } else {
                DROPEFFECT_NONE
            };

            // The pointer comes from ole32. A null one would be a broken caller, and reading
            // through it unchecked is the one step here that could fault.
            if !pdwEffect.is_null() {
                unsafe { *pdwEffect = effect };
            }

            let Some(paths) = paths else {
                return Ok(());
            };

            let entry = if self.fallback {
                // The window under the pointer tells the window's own edge from a window of the
                // page. See `super::DragEntry`.
                let under = unsafe { WindowFromPoint(POINT { x: pt.x, y: pt.y }) };
                super::fallback_entry((!under.0.is_null()).then_some(under.0 as isize), self.hwnd.0 as isize)
            } else {
                super::DragEntry::Page
            };
            if let Some(line) = super::drag_note(paths.len(), entry) {
                crate::note_drag_in(&self.window, &line);
            }
            if entry.registers_again() {
                // It is queued for the main thread's next turn rather than done inside this
                // callback, which ole32 makes from within the drag loop.
                register_again(&self.window);
            }

            let (x, y) = self.client_point(pt);
            self.last.set((x, y));
            // It is carried on enter as well as on drop, and nothing reads it there. The page
            // highlights a folder row the same way whichever kind of drag is overhead, and only
            // its drop handler asks whose rows these are. It is sent because the answer costs
            // one GetData once per drag, on an event that fires once, and because a highlight
            // that distinguished an internal move from an import would otherwise need a
            // protocol change rather than a page-side one.
            let internal = unsafe { internal_mark(&pDataObj) };
            self.tell(DRAG_ENTER, DragUpdate { x, y, paths, internal });

            Ok(())
        }

        fn DragOver(
            &self,
            _grfKeyState: MODIFIERKEYS_FLAGS,
            pt: &POINTL,
            pdwEffect: *mut DROPEFFECT,
        ) -> windows::core::Result<()> {
            let accepting = self.accepting.get();

            if !pdwEffect.is_null() {
                unsafe {
                    *pdwEffect = if accepting {
                        DROPEFFECT_COPY
                    } else {
                        DROPEFFECT_NONE
                    }
                };
            }

            if !accepting {
                return Ok(());
            }

            let (x, y) = self.client_point(pt);

            // The dedupe is the whole throttle, and a time-based one would be worse.
            //
            // Windows calls DragOver continuously while a drag sits over the window, whether
            // the cursor moves or not, dozens of times a second at a standstill. Dropping the
            // repeats removes almost all of that traffic and costs nothing, because a point the
            // page has already been told about cannot change what it highlights.
            //
            // A millisecond throttle on top reintroduces the defect this cannot have. The user
            // stops moving just inside a folder row, the last position falls in the dead
            // window, and the highlight stays on the row above while the drop lands on the row
            // below.
            if self.last.get() == (x, y) {
                return Ok(());
            }

            self.last.set((x, y));
            self.tell(DRAG_OVER, DragUpdate { x, y, paths: Vec::new(), internal: None });

            Ok(())
        }

        fn DragLeave(&self) -> windows::core::Result<()> {
            if self.accepting.replace(false) {
                self.tell_bare(DRAG_LEAVE);
            }
            self.last.set((i32::MIN, i32::MIN));

            Ok(())
        }

        fn Drop(
            &self,
            pDataObj: Ref<'_, IDataObject>,
            _grfKeyState: MODIFIERKEYS_FLAGS,
            pt: &POINTL,
            pdwEffect: *mut DROPEFFECT,
        ) -> windows::core::Result<()> {
            let accepting = self.accepting.replace(false);
            self.last.set((i32::MIN, i32::MIN));

            // It answers copy and never move, which keeps the user's file.
            //
            // What goes back here is what the drag source acts on. Explorer deletes the
            // original when a drop reports move, so answering move has Explorer remove the
            // user's file the moment the page accepts it, before the import task has copied a
            // byte and whatever the user later picks in the confirm popover. A move import is
            // performed by `App\Tasks\User\Manage\ImportFiles`, which unlinks the source only after
            // the copy is verified. The outbound drag keeps the same rule, at `DoDragDrop` in
            // drag_out.rs.
            if !pdwEffect.is_null() {
                unsafe { *pdwEffect = DROPEFFECT_COPY };
            }

            if !accepting {
                return Ok(());
            }

            let Some(paths) = (unsafe { dropped_paths(&pDataObj) }) else {
                // The files went away between the enter and the release. The page is still
                // holding a highlight, so it is told the gesture is over.
                self.tell_bare(DRAG_LEAVE);

                return Ok(());
            };

            let (x, y) = self.client_point(pt);
            let internal = unsafe { internal_mark(&pDataObj) };
            self.tell(DRAG_DROP, DragUpdate { x, y, paths, internal });

            Ok(())
        }
    }
}

/// Tauri's drag-drop events on Linux and macOS. The private mark arrives differently: GTK hands
/// it over on request during the drag, and macOS has it on the drag pasteboard, read on enter.
#[cfg(any(target_os = "linux", target_os = "macos"))]
mod platform {
    use super::{DragUpdate, DRAG_DROP, DRAG_ENTER, DRAG_LEAVE, DRAG_OVER};

    #[cfg(target_os = "linux")]
    use std::cell::RefCell;
    use std::path::PathBuf;
    #[cfg(target_os = "linux")]
    use std::rc::Rc;
    use std::sync::{Arc, Mutex};

    #[cfg(target_os = "linux")]
    use gtk::gdk::DragContext;
    #[cfg(target_os = "linux")]
    use gtk::prelude::*;
    use tauri::{DragDropEvent, Emitter, WebviewWindow, WindowEvent};

    /// One window's view of the drag over it.
    ///
    /// It sits behind a `Mutex` because Tauri requires a window-event callback to be `Send`.
    /// Both of its users run on the main thread, so the lock is never contended, and a poisoned
    /// lock reads as no drag rather than as a panic.
    #[derive(Default)]
    struct Overhead {
        /// Whether the current drag carries local files. A link dragged inside the page reaches
        /// Tauri's events too, and it leaves the page alone.
        accepting: bool,
        /// The last point the page was told about.
        last: Option<(i32, i32)>,
        /// The private mark, once GTK has delivered it.
        mark: Option<String>,
    }

    /// Tauri relays the drops here and keeps its own handler, so nothing is registered again.
    pub fn register_again(_window: &WebviewWindow) {}

    pub fn install(window: &WebviewWindow) {
        let overhead = Arc::new(Mutex::new(Overhead::default()));

        #[cfg(target_os = "linux")]
        watch_for_the_mark(window, overhead.clone());

        let owner = window.clone();
        window.on_window_event(move |event| {
            if let WindowEvent::DragDrop(drag) = event {
                // The drag pasteboard holds the mark for the whole drag, so it is read once, on
                // enter, on the main thread this event arrives on.
                #[cfg(target_os = "macos")]
                if matches!(drag, DragDropEvent::Enter { .. }) {
                    if let Ok(mut state) = overhead.lock() {
                        state.mark = crate::appkit::drag_mark();
                    }
                }
                relay(&owner, drag, &overhead);
            }
        });
    }

    /// Fetch the private mark on each drag that offers it, and keep what arrives.
    ///
    /// Tauri's events carry paths alone, and WebKit requests only the types it reads, so the
    /// mark is asked for here on a drag's first motion. Its reply stops at this handler.
    /// WebKit counts every reply against the requests it made, and one extra ends its count
    /// early.
    ///
    /// Each new drag clears the mark before asking, so a drop that outruns the reply, or a
    /// drag from another program, never carries an earlier drag's rows.
    #[cfg(target_os = "linux")]
    fn watch_for_the_mark(window: &WebviewWindow, overhead: Arc<Mutex<Overhead>>) {
        let _ = window.with_webview(move |webview| {
            let view = webview.inner();

            if let Some(list) = view.drag_dest_get_target_list() {
                crate::internal_drag::offer(&list);
            }

            let received = overhead.clone();
            view.connect_drag_data_received(move |view, _, _, _, data, info, _| {
                if info != crate::internal_drag::MARK_INFO {
                    return;
                }
                view.stop_signal_emission_by_name("drag-data-received");
                if let (Some(mark), Ok(mut state)) = (crate::internal_drag::read(data), received.lock()) {
                    state.mark = Some(mark);
                }
            });

            // GTK reuses one context for a whole drag, including a leave and a return, so
            // the leave below forgets it and the return asks again.
            let asked: Rc<RefCell<Option<DragContext>>> = Rc::default();
            let forget = asked.clone();
            let name = gtk::gdk::Atom::intern(crate::internal_drag::MIME_TYPE);
            view.connect_drag_motion(move |view, context, _, _, time| {
                if asked.borrow().as_ref() != Some(context) {
                    asked.replace(Some(context.clone()));
                    if let Ok(mut state) = overhead.lock() {
                        state.mark = None;
                    }
                    if context.list_targets().contains(&name) {
                        view.drag_get_data(context, &name, time);
                    }
                }

                // False leaves the motion to wry's handler and to WebKit.
                false
            });
            view.connect_drag_leave(move |_, _, _| {
                forget.replace(None);
            });
        });
    }

    /// One Tauri drag event, as the page's event.
    ///
    /// Each one is addressed to this window, for the reason `tell` gives on Windows.
    fn relay(window: &WebviewWindow, drag: &DragDropEvent, overhead: &Mutex<Overhead>) {
        let Ok(mut state) = overhead.lock() else {
            return;
        };
        let scale = window.scale_factor().unwrap_or(1.0);
        let label = window.label();

        match drag {
            DragDropEvent::Enter { paths, position } => {
                let Some(paths) = local_files(paths) else {
                    state.accepting = false;
                    return;
                };
                let (x, y) = physical(position.x, position.y, scale);
                state.accepting = true;
                state.last = Some((x, y));
                let internal = state.mark.clone();
                let _ = window.emit_to(label, DRAG_ENTER, DragUpdate { x, y, paths, internal });
            }
            DragDropEvent::Over { position } => {
                let (x, y) = physical(position.x, position.y, scale);
                // The dedupe is the same one the Windows target states, and it has no time
                // throttle for the same reason.
                if !state.accepting || state.last == Some((x, y)) {
                    return;
                }
                state.last = Some((x, y));
                let _ = window.emit_to(label, DRAG_OVER, DragUpdate { x, y, paths: Vec::new(), internal: None });
            }
            DragDropEvent::Drop { paths, position } => {
                let accepting = std::mem::take(&mut state.accepting);
                let internal = state.mark.take();
                state.last = None;
                let Some(paths) = local_files(paths).filter(|_| accepting) else {
                    return;
                };
                let (x, y) = physical(position.x, position.y, scale);
                let _ = window.emit_to(label, DRAG_DROP, DragUpdate { x, y, paths, internal });
            }
            DragDropEvent::Leave => {
                let accepting = std::mem::take(&mut state.accepting);
                state.mark = None;
                state.last = None;
                if accepting {
                    let _ = window.emit_to(label, DRAG_LEAVE, ());
                }
            }
            // Tauri's enum is non-exhaustive, and an event it adds later is not one the page
            // has a word for.
            _ => {}
        }
    }

    /// The dragged paths, or `None` when any item is not a file on this machine.
    ///
    /// wry strips `file://` and passes every other URI through, so a link or a Dolphin
    /// `smb://` item arrives as a relative path. Importing part of a selection would leave the
    /// rest behind with no word about it.
    pub(super) fn local_files(paths: &[PathBuf]) -> Option<Vec<String>> {
        if paths.is_empty() || paths.iter().any(|path| !path.is_absolute()) {
            return None;
        }

        Some(paths.iter().map(|path| path.to_string_lossy().into_owned()).collect())
    }

    /// wry's point, in the physical pixels the page divides by `devicePixelRatio`.
    ///
    /// Tauri labels the point physical, and wry takes it from GTK's signal, which reports
    /// layout pixels. At a display scale of 2 the page would otherwise halve it and highlight
    /// the wrong row.
    pub(super) fn physical(x: f64, y: f64, scale: f64) -> (i32, i32) {
        ((x * scale).round() as i32, (y * scale).round() as i32)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// These event names and field names are the contract with drop-import.js. serde spells
    /// the payload from the struct, so a rename here raises no error on either side and the
    /// page stops seeing drags.
    #[test]
    fn the_update_serializes_in_the_vocabulary_the_page_reads() {
        let update = DragUpdate {
            x: 12,
            y: 34,
            paths: vec![r"C:\Downloads\a.mkv".into()],
            internal: None,
        };

        let json = serde_json::to_string(&update).expect("serializes");
        // `internal` is absent rather than null when there is none. Every drag from every
        // other program takes that branch, so the field would be dead weight on a stream that
        // repeats many times a second, and the page tests it for truthiness either way.
        assert_eq!(json, r#"{"x":12,"y":34,"paths":["C:\\Downloads\\a.mkv"]}"#);
    }

    /// It is carried when the drag is this app's, which is the half that matters, because
    /// without it every internal move becomes an import.
    #[test]
    fn our_own_drag_carries_its_mark() {
        let update = DragUpdate {
            x: 1,
            y: 2,
            paths: vec![],
            internal: Some(r#"{"origin":"http://localhost:7676"}"#.into()),
        };

        let json = serde_json::to_string(&update).expect("serializes");

        assert!(json.contains(r#""internal":"#), "the page never sees the mark: {json}");
        assert!(json.contains("localhost:7676"), "the payload was not carried: {json}");
    }

    /// The over-stream carries no paths, and that survives as an empty array rather than as an
    /// absent field, because the page reads `.paths.length` on every update.
    #[test]
    fn the_over_stream_carries_an_empty_path_array() {
        let json = serde_json::to_string(&DragUpdate::default()).expect("serializes");
        assert_eq!(json, r#"{"x":0,"y":0,"paths":[]}"#);
    }

    /// A link dragged inside the page reaches Tauri's events as well, as a relative path, and
    /// it must not raise an import. Neither does a selection holding one remote item.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn only_local_files_count_as_a_file_drag() {
        use std::path::PathBuf;

        let path = |value: &str| PathBuf::from(value);

        assert_eq!(
            platform::local_files(&[path("/home/me/a b.mkv"), path("/home/me/c.mkv")]),
            Some(vec!["/home/me/a b.mkv".to_string(), "/home/me/c.mkv".to_string()]),
        );
        assert_eq!(platform::local_files(&[path("http://localhost:7676/media")]), None);
        assert_eq!(platform::local_files(&[path("/home/me/a.mkv"), path("smb://nas/b.mkv")]), None);
        assert_eq!(platform::local_files(&[]), None);
    }

    /// GTK reports layout pixels and the page divides by `devicePixelRatio`, which was 2 at
    /// `GDK_SCALE=2` when measured. Unscaled, the page reads half the real position.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn a_point_is_scaled_to_the_physical_pixels_the_page_expects() {
        assert_eq!(platform::physical(190.0, 136.0, 1.0), (190, 136));
        assert_eq!(platform::physical(190.0, 136.0, 2.0), (380, 272));
    }

    /// A registration that gave WebView2's browser window a target writes nothing, and one that
    /// did not names each child window and what it took, so the next refusal names its step.
    #[test]
    fn a_registration_is_logged_only_when_the_browser_window_took_no_target() {
        let took = |class: &str, took: bool| (class.to_string(), took);

        assert_eq!(
            registration_note("after the page loaded", &[took("WRY_WEBVIEW", true), took("Chrome_WidgetWin_0", true)]),
            None,
        );
        assert_eq!(
            registration_note("when the window opened", &[took("WRY_WEBVIEW", true), took("Chrome_WidgetWin_0", false), took("Chrome_WidgetWin_1", false)]),
            Some("drag-in: no WebView2 browser window took a drop target when the window opened, so files dragged in may not be taken (WRY_WEBVIEW took one, Chrome_WidgetWin_0 did not, Chrome_WidgetWin_1 did not)".to_string()),
        );
        assert_eq!(
            registration_note("when the window opened", &[]),
            Some("drag-in: no WebView2 browser window took a drop target when the window opened, so files dragged in may not be taken (the window had no child windows)".to_string()),
        );
    }

    /// A drag that reached a target of the page says so, and one that reached the top-level
    /// window over a window of the page says that window held none.
    #[test]
    fn a_drag_that_enters_names_its_files_and_whether_it_reached_the_fallback() {
        assert_eq!(drag_note(1, DragEntry::Page).as_deref(), Some("drag-in: a drag of 1 file entered the window"));
        assert_eq!(drag_note(3, DragEntry::Page).as_deref(), Some("drag-in: a drag of 3 files entered the window"));
        assert!(drag_note(2, DragEntry::NoTarget)
            .is_some_and(|line| line.starts_with("drag-in: a drag of 2 files reached the window itself, because the window of the page under the pointer held no drop target")));
    }

    /// On Windows 11 guest 923 on 2026-12-04, a drag from Explorer that crossed the window's left
    /// edge in small steps first met the top-level window at x 520, its invisible resize border
    /// outside the page, and the page's own target 40 ms later. Every window of the page held its
    /// target. Such a drag writes no line and registers nothing again, and only a window of the page
    /// under the pointer counts as one with no target.
    #[test]
    fn a_drag_that_crosses_the_windows_own_edge_writes_no_line() {
        assert_eq!(drag_note(1, DragEntry::Frame), None);
        assert!(!DragEntry::Frame.registers_again());
        assert!(DragEntry::NoTarget.registers_again());
        assert!(!DragEntry::Page.registers_again());

        let top = 0x5035e;
        assert_eq!(fallback_entry(Some(top), top), DragEntry::Frame);
        assert_eq!(fallback_entry(Some(0x50396), top), DragEntry::NoTarget);
        assert_eq!(fallback_entry(None, top), DragEntry::NoTarget);
    }

    #[test]
    fn the_event_names_are_the_ones_the_page_listens_for() {
        assert_eq!(DRAG_ENTER, "shell://drag-enter");
        assert_eq!(DRAG_OVER, "shell://drag-over");
        assert_eq!(DRAG_LEAVE, "shell://drag-leave");
        assert_eq!(DRAG_DROP, "shell://drag-drop");
    }
}
