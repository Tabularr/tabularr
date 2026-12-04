//! A cut that learns when another program pastes it, so the library can catch up.
//!
//! Ctrl+X puts a data object of this module's own on the clipboard through `OleSetClipboard`.
//! A program that pastes a cut reports back by calling `SetData` on the clipboard's data object,
//! which reaches this process only when the clipboard holds a live object rather than raw
//! formats. When a report arrives, the sources are checked on disk, and the paths that are gone
//! go to the page, which queues a scan of the folders they left.
//! See docs/DESKTOP.md "The clipboard".
//!
//! What Explorer reports, measured 2026-11-08 by pasting with the folder view Explorer windows
//! host, and with Explorer itself on Windows 11:
//!
//! | clipboard | Windows 10 22H2 | Windows 11 25H2 |
//! |---|---|---|
//! | raw `SetClipboardData` | nothing, and the clipboard is left as it was | the same |
//! | an `OleSetClipboard` object | "Logical Performed DropEffect" and "Performed DropEffect" set to move, then "Paste Succeeded" set to 0, then the clipboard is emptied | the two performed formats set to move, and the clipboard is left holding the object |
//!
//! Every report arrived after the sources were gone, on one volume and across volumes. A
//! report is a reason to look rather than a verdict, because a clipboard watcher such as
//! Directory Opus calls `SetData` too, so only a source the file system says is gone counts.
//! Nothing here deletes anything, including when a paster asks for delete-on-paste.
//!
//! Each step runs on a particular thread.
//!
//! | step | thread | why |
//! |---|---|---|
//! | `OleSetClipboard`, the clipboard window, `OleFlushClipboard` | `paste-witness`, one per cut | OLE ties the clipboard to the thread that set it, and that thread pumps messages for as long as the cut is on the clipboard |
//! | `IDataObject` calls from other programs | COM's RPC threads | the object is agile, so a paster never waits on a busy thread of this process |
//! | the check on disk | `paste-witness-check` | a stat on a dead mount blocks for the SMB timeout |
//!
//! Nothing here may panic. The data object's methods are entered from another program across a
//! C ABI frame, where a panic aborts the process.
//! `AppStartSurfaceDeploymentTest::testThePasteWitnessCanNeverPanic` gates it.
//!
//! On Linux nothing reports a paste. Nautilus and Dolphin take the clipboard after pasting a
//! cut, and GTK then frees the cut it held, so [`CutWatch`] reads that as the reason to look.
//! The report formats compile on Windows and in tests only.

use std::collections::HashSet;
use std::path::Path;
use std::path::PathBuf;

/// The event the page hears when a paste took cut files away. The payload is a [`CutPasted`].
///
/// `AppStartSurfaceDeploymentTest::testTheClipboardVocabularyMatchesOnBothSides` gates the name.
pub const CUT_PASTED: &str = "shell://cut-pasted";

/// The paths a paste took away, in the server form the page sent with the cut.
///
/// The field name crosses into JavaScript. The page needs server form, because it asks the
/// server to scan the folders these paths left, and the shell knows only the client form.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct CutPasted {
    pub paths: Vec<String>,
}

/// One file or folder of a cut: where this machine finds it, and the path the library knows.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CutFile {
    pub client: PathBuf,
    pub library: String,
}

/// Pairs the paths the clipboard carries with the paths the library knows them by.
///
/// The page sends both lists in one order. A count that differs is a page that lost track of
/// which path is which, and pairing them anyway would scan the wrong folders.
pub fn pair(clients: Vec<PathBuf>, libraries: Vec<String>) -> Result<Vec<CutFile>, String> {
    if clients.len() != libraries.len() {
        return Err("The page sent a different number of library paths than files.".into());
    }

    Ok(clients
        .into_iter()
        .zip(libraries)
        .map(|(client, library)| CutFile { client, library })
        .collect())
}

/// The library paths of the files that are gone and not yet reported, marking them reported.
///
/// A file is reported once. Explorer reports one paste through several formats, and the user
/// can paste the rest of a partly pasted cut later, which reports again.
pub fn newly_gone(
    files: &[CutFile],
    is_gone: impl Fn(&Path) -> bool,
    reported: &mut HashSet<usize>,
) -> Vec<String> {
    let mut gone = Vec::new();
    for (index, file) in files.iter().enumerate() {
        if reported.contains(&index) || !is_gone(&file.client) {
            continue;
        }
        reported.insert(index);
        gone.push(file.library.clone());
    }

    gone
}

/// The formats a paster writes into the data object after a paste, by their registered names.
///
/// They are the shell's `CFSTR_LOGICALPERFORMEDDROPEFFECT`, `CFSTR_PERFORMEDDROPEFFECT` and
/// `CFSTR_PASTESUCCEEDED`. Their values are not read, because Windows 10 reports a finished
/// move with "Paste Succeeded" set to 0, and the disk answers what moved.
#[cfg(any(windows, test))]
pub const PASTE_REPORTS: [&str; 3] = [
    "Logical Performed DropEffect",
    "Performed DropEffect",
    "Paste Succeeded",
];

/// True only when the file system says the path does not exist.
///
/// Any other error, such as a share that stopped answering, proves nothing about a paste, and
/// reading it as gone would scan a folder whose files never moved.
pub fn is_gone(path: &Path) -> bool {
    matches!(
        std::fs::symlink_metadata(path),
        Err(error) if error.kind() == std::io::ErrorKind::NotFound
    )
}

/// Tells the page that a paste took these library paths away.
///
/// The window that cut gets the event. When it has closed since, another window does, because
/// the scan is about the library rather than about one window.
pub fn announce(app: &tauri::AppHandle, label: &str, paths: Vec<String>) {
    use tauri::{Emitter, Manager};

    let window = app
        .get_webview_window(label)
        .or_else(|| app.webview_windows().into_values().next());

    if let Some(window) = window {
        let _ = window.emit_to(window.label(), CUT_PASTED, CutPasted { paths });
    }
}

#[cfg(windows)]
pub use platform::{flush_on_exit, publish};

/// Off Windows a cut lives in this process's clipboard closure. KDE's Klipper keeps a copy of a
/// file clipboard, cut mark included, when its owner exits, and nothing else is asked.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub fn flush_on_exit() {}

/// When to look at the sources after another program takes the clipboard, in seconds since.
///
/// A paste takes the clipboard before the move finishes, and a move across file systems copies
/// first, so the checks run often for half a minute and then every ten seconds for half an hour.
/// They stop once every source has gone.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub fn check_times() -> impl Iterator<Item = u64> {
    (1..=15).map(|step| step * 2).chain((4..=180).map(|step| step * 10))
}

/// A cut on the Linux clipboard. GTK drops it when another program takes the clipboard, and the
/// drop starts the checks on disk.
///
/// The drop is a reason to look rather than a verdict, like a report on Windows, because any
/// later copy anywhere also takes the clipboard. Only a source the file system says is gone is
/// announced.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub struct CutWatch {
    files: Vec<CutFile>,
    notify: Option<Box<dyn Fn(Vec<String>) + Send + Sync>>,
}

#[cfg(any(target_os = "linux", target_os = "macos"))]
impl CutWatch {
    pub fn new(files: Vec<CutFile>, notify: Box<dyn Fn(Vec<String>) + Send + Sync>) -> Self {
        Self { files, notify: Some(notify) }
    }
}

#[cfg(any(target_os = "linux", target_os = "macos"))]
impl Drop for CutWatch {
    /// It runs on the main thread inside GTK's clear handler, so the checks go to a thread of
    /// their own. A stat on a dead mount blocks for its timeout.
    fn drop(&mut self) {
        let files = std::mem::take(&mut self.files);
        let Some(notify) = self.notify.take() else {
            return;
        };

        let _ = std::thread::Builder::new()
            .name("paste-witness-check".into())
            .spawn(move || {
                let started = std::time::Instant::now();
                let mut reported = HashSet::new();

                for due in check_times() {
                    let wait = std::time::Duration::from_secs(due).saturating_sub(started.elapsed());
                    std::thread::sleep(wait);

                    let gone = newly_gone(&files, is_gone, &mut reported);
                    if !gone.is_empty() {
                        notify(gone);
                    }
                    if reported.len() == files.len() {
                        return;
                    }
                }
            });
    }
}

#[cfg(windows)]
mod platform {
    use super::{is_gone, newly_gone, CutFile, PASTE_REPORTS};

    use std::collections::HashSet;
    use std::os::windows::ffi::OsStrExt;
    use std::sync::atomic::{AtomicBool, Ordering};
    use std::sync::mpsc::{sync_channel, Receiver, SyncSender};
    use std::sync::{Arc, Mutex};
    use std::time::Duration;

    use windows::core::{implement, Interface, Ref, BOOL, HRESULT, PCWSTR};
    use windows::Win32::Foundation::{GlobalFree, HWND, LPARAM, LRESULT, WPARAM};
    use windows::Win32::System::Com::{
        IAdviseSink, IDataObject, IDataObject_Impl, IEnumFORMATETC, IEnumSTATDATA, DVASPECT_CONTENT,
        FORMATETC, STGMEDIUM, TYMED_HGLOBAL,
    };
    use windows::Win32::System::DataExchange::{
        AddClipboardFormatListener, GetClipboardOwner, RegisterClipboardFormatW,
        RemoveClipboardFormatListener,
    };
    use windows::Win32::System::Memory::{GlobalAlloc, GlobalLock, GlobalUnlock, GMEM_MOVEABLE};
    use windows::Win32::System::Ole::{
        OleFlushClipboard, OleInitialize, OleSetClipboard, OleUninitialize, CF_HDROP,
    };
    use windows::Win32::System::Threading::GetCurrentThreadId;
    use windows::Win32::UI::Shell::SHCreateDataObject;
    use windows::Win32::UI::WindowsAndMessaging::{
        CreateWindowExW, DefWindowProcW, DestroyWindow, DispatchMessageW, GetMessageW,
        GetWindowThreadProcessId, PostMessageW, PostQuitMessage, RegisterClassW, TranslateMessage,
        HWND_MESSAGE, MSG, WINDOW_EX_STYLE, WINDOW_STYLE, WM_APP, WM_CLIPBOARDUPDATE, WNDCLASSW,
    };

    /// The message the exiting process posts to ask the witness to leave the cut behind.
    const WM_FLUSH: u32 = WM_APP + 1;

    /// How long a check waits after a report, so one paste's several reports cost one check.
    ///
    /// Explorer's three reports for one paste arrived within 5 ms of each other on both systems.
    const SETTLE: Duration = Duration::from_millis(250);

    /// How long an exiting process waits for the witness to flush the cut.
    const FLUSH_PATIENCE: Duration = Duration::from_secs(2);

    /// How many times to ask for the clipboard, and how long to wait between asks.
    ///
    /// `OleSetClipboard` opens the clipboard, which fails while another process holds it. The
    /// numbers match `clipboard.rs`, 200 ms worst case.
    const OPEN_TRIES: u32 = 10;
    const OPEN_WAIT: Duration = Duration::from_millis(20);

    /// The witness the process flushes at exit. Only the newest cut is on the clipboard.
    static CURRENT: Mutex<Option<Current>> = Mutex::new(None);

    struct Current {
        window: isize,
        /// Disconnects when the witness thread ends, which is how a flush is awaited.
        ended: Receiver<()>,
    }

    /// What every thread that touches one cut shares.
    struct Cut {
        files: Vec<CutFile>,
        /// Indexes into `files` already sent to the page. The lock also keeps checks in order.
        reported: Mutex<HashSet<usize>>,
        /// Set while a check is scheduled and not yet started.
        scheduled: AtomicBool,
        notify: Box<dyn Fn(Vec<String>) + Send + Sync>,
    }

    impl Cut {
        /// Look at the disk soon, on a thread of its own, unless a look is already on its way.
        fn check_after(self: &Arc<Self>, delay: Duration) {
            if self.scheduled.swap(true, Ordering::SeqCst) {
                return;
            }

            let cut = Arc::clone(self);
            let spawned = std::thread::Builder::new()
                .name("paste-witness-check".into())
                .spawn(move || {
                    std::thread::sleep(delay);
                    // Cleared before the stat, so a report that lands during a slow stat
                    // schedules another look rather than being absorbed by this one.
                    cut.scheduled.store(false, Ordering::SeqCst);

                    let gone = {
                        let mut reported = match cut.reported.lock() {
                            Ok(guard) => guard,
                            Err(poisoned) => poisoned.into_inner(),
                        };
                        newly_gone(&cut.files, is_gone, &mut reported)
                    };

                    if !gone.is_empty() {
                        (cut.notify)(gone);
                    }
                });

            if spawned.is_err() {
                self.scheduled.store(false, Ordering::SeqCst);
            }
        }
    }

    /// The clipboard's data object: the shell's own store, with the paste reports watched.
    ///
    /// Every call goes through to the store under one lock, because pasters call from several
    /// RPC threads at once and the shell's object expects one caller at a time.
    #[implement(IDataObject)]
    struct WitnessedData {
        store: Mutex<IDataObject>,
        reports: Vec<u16>,
        cut: Arc<Cut>,
    }

    impl WitnessedData {
        fn store(&self) -> std::sync::MutexGuard<'_, IDataObject> {
            match self.store.lock() {
                Ok(guard) => guard,
                Err(poisoned) => poisoned.into_inner(),
            }
        }
    }

    impl IDataObject_Impl for WitnessedData_Impl {
        fn GetData(&self, format: *const FORMATETC) -> windows::core::Result<STGMEDIUM> {
            unsafe { self.store().GetData(format) }
        }

        fn GetDataHere(&self, format: *const FORMATETC, medium: *mut STGMEDIUM) -> windows::core::Result<()> {
            unsafe { self.store().GetDataHere(format, medium) }
        }

        fn QueryGetData(&self, format: *const FORMATETC) -> HRESULT {
            unsafe { self.store().QueryGetData(format) }
        }

        fn GetCanonicalFormatEtc(&self, format: *const FORMATETC, out: *mut FORMATETC) -> HRESULT {
            unsafe { self.store().GetCanonicalFormatEtc(format, out) }
        }

        fn SetData(
            &self,
            format: *const FORMATETC,
            medium: *const STGMEDIUM,
            release: BOOL,
        ) -> windows::core::Result<()> {
            // The format is read before the store takes the medium, and a null pointer from a
            // misbehaving caller is not a report.
            let reported = !format.is_null() && self.reports.contains(&unsafe { (*format).cfFormat });

            let stored = unsafe { self.store().SetData(format, medium, release.as_bool()) };

            if reported {
                self.cut.check_after(SETTLE);
            }

            stored
        }

        fn EnumFormatEtc(&self, direction: u32) -> windows::core::Result<IEnumFORMATETC> {
            unsafe { self.store().EnumFormatEtc(direction) }
        }

        fn DAdvise(&self, format: *const FORMATETC, flags: u32, sink: Ref<'_, IAdviseSink>) -> windows::core::Result<u32> {
            unsafe { self.store().DAdvise(format, flags, sink.as_ref()) }
        }

        fn DUnadvise(&self, connection: u32) -> windows::core::Result<()> {
            unsafe { self.store().DUnadvise(connection) }
        }

        fn EnumDAdvise(&self) -> windows::core::Result<IEnumSTATDATA> {
            unsafe { self.store().EnumDAdvise() }
        }
    }

    /// Put a cut on the clipboard and watch it until it is replaced or the app exits.
    ///
    /// `hdrop` and `effect` are the two blocks `clipboard.rs` writes for a raw cut. It returns
    /// once the clipboard holds the cut, or with a sentence for the page when it could not.
    pub fn publish(
        files: Vec<CutFile>,
        hdrop: Vec<u8>,
        effect: u32,
        notify: Box<dyn Fn(Vec<String>) + Send + Sync>,
    ) -> Result<(), String> {
        let (ready_tx, ready_rx) = sync_channel(1);
        let cut = Arc::new(Cut {
            files,
            reported: Mutex::new(HashSet::new()),
            scheduled: AtomicBool::new(false),
            notify,
        });

        std::thread::Builder::new()
            .name("paste-witness".into())
            .spawn(move || witness(cut, hdrop, effect, ready_tx))
            .map_err(|error| format!("The clipboard could not be watched ({error})."))?;

        ready_rx
            .recv()
            .map_err(|_| "The clipboard could not be written.".to_string())?
    }

    /// Leave the newest cut on the clipboard as plain formats, before the process ends.
    ///
    /// OLE's clipboard window dies with the process, and with it the cut, unless the object is
    /// flushed. A flushed cut still pastes, and a paste after exit reports to nobody.
    pub fn flush_on_exit() {
        let current = match CURRENT.lock() {
            Ok(mut guard) => guard.take(),
            Err(poisoned) => poisoned.into_inner().take(),
        };
        let Some(current) = current else {
            return;
        };

        let posted = unsafe {
            PostMessageW(Some(HWND(current.window as *mut _)), WM_FLUSH, WPARAM(0), LPARAM(0))
        };
        if posted.is_ok() {
            let _ = current.ended.recv_timeout(FLUSH_PATIENCE);
        }
    }

    /// OLE held for the thread's life, released however the thread leaves.
    struct Ole;

    impl Ole {
        fn hold() -> Result<Self, String> {
            unsafe { OleInitialize(None) }
                .map_err(|error| format!("Windows would not start OLE for the clipboard ({error})."))?;

            Ok(Self)
        }
    }

    impl Drop for Ole {
        fn drop(&mut self) {
            unsafe { OleUninitialize() };
        }
    }

    thread_local! {
        /// The object this thread put on the clipboard, read by its window procedure.
        static PUBLISHED: std::cell::RefCell<Option<(IDataObject, Arc<Cut>)>> =
            const { std::cell::RefCell::new(None) };
    }

    /// The `paste-witness` thread, from publishing the cut to the moment it leaves the clipboard.
    fn witness(cut: Arc<Cut>, hdrop: Vec<u8>, effect: u32, ready: SyncSender<Result<(), String>>) {
        // Declared first so it drops last, after every interface below is released.
        let _ole = match Ole::hold() {
            Ok(ole) => ole,
            Err(reason) => {
                let _ = ready.send(Err(reason));
                return;
            }
        };

        let window = match message_window() {
            Ok(window) => window,
            Err(reason) => {
                let _ = ready.send(Err(reason));
                return;
            }
        };

        let data = match data_object(&hdrop, effect, Arc::clone(&cut)) {
            Ok(data) => data,
            Err(reason) => {
                unsafe { let _ = DestroyWindow(window); };
                let _ = ready.send(Err(reason));
                return;
            }
        };

        if let Err(reason) = set_clipboard(&data) {
            unsafe { let _ = DestroyWindow(window); };
            let _ = ready.send(Err(reason));
            return;
        }

        let (ended_tx, ended_rx) = sync_channel::<()>(0);
        if let Ok(mut current) = CURRENT.lock() {
            *current = Some(Current { window: window.0 as isize, ended: ended_rx });
        }
        PUBLISHED.with(|published| *published.borrow_mut() = Some((data, cut)));
        let _ = ready.send(Ok(()));

        // A listener that could not be added leaves the cut watched for reports and flushed at
        // exit. Only its replacement goes unnoticed, so the thread lives until the app exits.
        let listening = unsafe { AddClipboardFormatListener(window) }.is_ok();

        // The clipboard may have changed before the listener existed, and this asks once.
        if listening {
            unsafe { let _ = PostMessageW(Some(window), WM_CLIPBOARDUPDATE, WPARAM(0), LPARAM(0)); };
        }

        let mut message = MSG::default();
        while unsafe { GetMessageW(&mut message, None, 0, 0) }.as_bool() {
            unsafe {
                let _ = TranslateMessage(&message);
                DispatchMessageW(&message);
            }
        }

        unsafe {
            if listening {
                let _ = RemoveClipboardFormatListener(window);
            }
            let _ = DestroyWindow(window);
        }

        if let Ok(mut current) = CURRENT.lock() {
            if current.as_ref().is_some_and(|known| known.window == window.0 as isize) {
                *current = None;
            }
        }
        PUBLISHED.with(|published| published.borrow_mut().take());
        drop(ended_tx);
    }

    /// The window procedure: a replaced clipboard ends the cut, and so does the app's exit.
    unsafe extern "system" fn procedure(window: HWND, message: u32, wparam: WPARAM, lparam: LPARAM) -> LRESULT {
        match message {
            WM_CLIPBOARDUPDATE => {
                let ended = PUBLISHED.with(|published| match published.borrow().as_ref() {
                    Some((data, cut)) if !still_ours(data) => {
                        // A paster that never reports, followed by anything else on the
                        // clipboard, still leaves a gone source, and this is the last look.
                        cut.check_after(Duration::ZERO);
                        true
                    }
                    _ => false,
                });
                if ended {
                    unsafe { PostQuitMessage(0) };
                }

                LRESULT(0)
            }
            WM_FLUSH => {
                PUBLISHED.with(|published| {
                    if let Some((data, _)) = published.borrow().as_ref() {
                        if still_ours(data) {
                            unsafe { let _ = OleFlushClipboard(); };
                        }
                    }
                });
                unsafe { PostQuitMessage(0) };

                LRESULT(0)
            }
            _ => unsafe { DefWindowProcW(window, message, wparam, lparam) },
        }
    }

    /// Whether the clipboard still holds this thread's cut.
    ///
    /// Both halves are needed. Windows 10's Explorer empties the clipboard after a paste, and
    /// `OleIsCurrentClipboard` goes on answering yes for an object whose formats are gone.
    fn still_ours(data: &IDataObject) -> bool {
        let current = unsafe {
            windows_sys::Win32::System::Ole::OleIsCurrentClipboard(data.as_raw())
        };
        if current != windows_sys::Win32::Foundation::S_OK {
            return false;
        }

        let Ok(owner) = (unsafe { GetClipboardOwner() }) else {
            return false;
        };

        unsafe { GetWindowThreadProcessId(owner, None) == GetCurrentThreadId() }
    }

    /// A message-only window, which receives clipboard updates and the exit's flush.
    fn message_window() -> Result<HWND, String> {
        // The name outlives both calls, because each one reads it through a raw pointer.
        let name = wide("TabularrPasteWitness");
        let class = PCWSTR::from_raw(name.as_ptr());

        unsafe {
            let description = WNDCLASSW {
                lpfnWndProc: Some(procedure),
                lpszClassName: class,
                ..Default::default()
            };
            // A second registration fails because the class exists, which is the case after
            // the first cut, so the result is not an error by itself.
            RegisterClassW(&description);

            CreateWindowExW(
                WINDOW_EX_STYLE::default(),
                class,
                PCWSTR::from_raw(name.as_ptr()),
                WINDOW_STYLE::default(),
                0,
                0,
                0,
                0,
                Some(HWND_MESSAGE),
                None,
                None,
                None,
            )
            .map_err(|error| format!("Windows would not create the clipboard's window ({error})."))
        }
    }

    /// The shell's data object holding the two blocks a cut carries, wrapped to watch reports.
    fn data_object(hdrop: &[u8], effect: u32, cut: Arc<Cut>) -> Result<IDataObject, String> {
        let store: IDataObject = unsafe { SHCreateDataObject(None, None, None) }
            .map_err(|error| format!("Windows would not prepare the clipboard ({error})."))?;

        store_block(&store, CF_HDROP.0, hdrop)?;
        store_block(&store, register("Preferred DropEffect")?, &effect.to_ne_bytes())?;

        let mut reports = Vec::with_capacity(PASTE_REPORTS.len());
        for name in PASTE_REPORTS {
            reports.push(register(name)?);
        }

        Ok(WitnessedData { store: Mutex::new(store), reports, cut }.into())
    }

    /// Hand one block to the store under `format`.
    ///
    /// The allocation is the store's once `SetData` succeeds with release set, and this
    /// process's to free when it fails.
    fn store_block(store: &IDataObject, format: u16, bytes: &[u8]) -> Result<(), String> {
        unsafe {
            let memory = GlobalAlloc(GMEM_MOVEABLE, bytes.len())
                .map_err(|_| "Windows would not allocate memory for the clipboard.".to_string())?;

            let locked = GlobalLock(memory);
            if locked.is_null() {
                let _ = GlobalFree(Some(memory));

                return Err("Windows would not lock the clipboard's memory.".into());
            }
            std::ptr::copy_nonoverlapping(bytes.as_ptr(), locked as *mut u8, bytes.len());
            let _ = GlobalUnlock(memory);

            let wanted = FORMATETC {
                cfFormat: format,
                ptd: std::ptr::null_mut(),
                dwAspect: DVASPECT_CONTENT.0,
                lindex: -1,
                tymed: TYMED_HGLOBAL.0 as u32,
            };
            let mut medium = STGMEDIUM { tymed: TYMED_HGLOBAL.0 as u32, ..Default::default() };
            medium.u.hGlobal = memory;

            if store.SetData(&wanted, &medium, true).is_err() {
                let _ = GlobalFree(Some(memory));

                return Err("Windows would not put the files on the clipboard.".into());
            }
        }

        Ok(())
    }

    /// Put the object on the clipboard, retrying while another program holds it.
    fn set_clipboard(data: &IDataObject) -> Result<(), String> {
        for attempt in 0..OPEN_TRIES {
            if unsafe { OleSetClipboard(data) }.is_ok() {
                return Ok(());
            }
            if attempt + 1 < OPEN_TRIES {
                std::thread::sleep(OPEN_WAIT);
            }
        }

        Err("Another program is holding the clipboard. Try again in a moment.".into())
    }

    fn register(name: &str) -> Result<u16, String> {
        let id = unsafe { RegisterClipboardFormatW(PCWSTR::from_raw(wide(name).as_ptr())) };
        if id == 0 {
            return Err(format!("Windows would not register the clipboard format {name}."));
        }

        Ok(id as u16)
    }

    fn wide(value: &str) -> Vec<u16> {
        std::ffi::OsStr::new(value)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn file(client: &str, library: &str) -> CutFile {
        CutFile { client: PathBuf::from(client), library: library.into() }
    }

    /// The page reads `paths`, and a rename here reads as `undefined` there, so no scan runs.
    #[test]
    fn the_report_serializes_in_the_vocabulary_the_page_reads() {
        let report = CutPasted { paths: vec!["/media/tv/a.mkv".into()] };

        assert_eq!(
            serde_json::to_string(&report).expect("serializes"),
            r#"{"paths":["/media/tv/a.mkv"]}"#,
        );
    }

    /// Only the gone files go to the page, in the library's spelling rather than the client's.
    #[test]
    fn a_paste_reports_the_library_paths_of_the_files_that_left() {
        let files = [file(r"Z:\tv\a.mkv", "/media/tv/a.mkv"), file(r"Z:\tv\b.mkv", "/media/tv/b.mkv")];
        let mut reported = HashSet::new();

        let gone = newly_gone(&files, |path| path == Path::new(r"Z:\tv\b.mkv"), &mut reported);

        assert_eq!(gone, vec!["/media/tv/b.mkv".to_string()]);
    }

    /// Explorer reports one paste three times, and each report must not queue another scan.
    #[test]
    fn a_file_is_reported_once_however_many_reports_arrive() {
        let files = [file(r"Z:\tv\a.mkv", "/media/tv/a.mkv")];
        let mut reported = HashSet::new();

        assert_eq!(newly_gone(&files, |_| true, &mut reported).len(), 1);
        assert!(newly_gone(&files, |_| true, &mut reported).is_empty(), "already reported");
    }

    /// Pasting the rest of a partly pasted cut reports the rest.
    #[test]
    fn a_later_paste_reports_what_the_first_one_left_behind() {
        let files = [file(r"Z:\a.mkv", "/m/a.mkv"), file(r"Z:\b.mkv", "/m/b.mkv")];
        let mut reported = HashSet::new();

        let first = newly_gone(&files, |p| p == Path::new(r"Z:\a.mkv"), &mut reported);
        assert_eq!(first, vec!["/m/a.mkv"]);
        assert_eq!(newly_gone(&files, |_| true, &mut reported), vec!["/m/b.mkv"]);
    }

    /// A cut that was never pasted, or was pasted as a copy, reports nothing.
    #[test]
    fn nothing_is_reported_while_every_source_is_still_there() {
        let files = [file(r"Z:\a.mkv", "/m/a.mkv")];
        let mut reported = HashSet::new();

        assert!(newly_gone(&files, |_| false, &mut reported).is_empty());
    }

    /// The three formats a paster writes after a paste, spelled as Windows registers them.
    #[test]
    fn the_paste_reports_are_the_formats_explorer_writes() {
        for name in ["Performed DropEffect", "Logical Performed DropEffect", "Paste Succeeded"] {
            assert!(PASTE_REPORTS.contains(&name), "{name} is how a paste reports");
        }

        // Directory Opus writes this back as soon as the cut appears, long before any paste,
        // and Explorer writes the other two while it only looks at the clipboard.
        for name in ["Preferred DropEffect", "DropDescription", "TargetCLSID"] {
            assert!(!PASTE_REPORTS.contains(&name), "{name} is not a paste");
        }
    }

    /// Each library path stays with its own file, or the scan lands on the wrong folder.
    #[test]
    fn the_two_lists_pair_up_in_order_and_refuse_to_pair_when_they_differ() {
        let paired = pair(
            vec![PathBuf::from(r"Z:\a.mkv"), PathBuf::from(r"Z:\b.mkv")],
            vec!["/m/a.mkv".into(), "/m/b.mkv".into()],
        )
        .expect("pairs");
        assert_eq!(paired[1], file(r"Z:\b.mkv", "/m/b.mkv"));

        assert!(pair(vec![PathBuf::from(r"Z:\a.mkv")], vec![]).is_err());
    }

    /// Only a missing path counts as gone. An unreadable one proves nothing about a paste.
    #[test]
    fn only_a_path_the_file_system_says_is_missing_is_gone() {
        let here = std::env::current_dir().expect("a working directory");

        assert!(!is_gone(&here));
        assert!(is_gone(&here.join("no-such-file-for-the-paste-witness-test")));
    }

    /// The checks start soon, end after half an hour, and never go back in time.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn the_linux_checks_run_often_at_first_and_stop_after_half_an_hour() {
        let times: Vec<u64> = check_times().collect();

        assert_eq!(times[0], 2);
        assert_eq!(*times.last().expect("some checks"), 1800);
        assert!(times.windows(2).all(|pair| pair[0] < pair[1]));
    }

    /// Losing the clipboard looks at the disk, and a source that went is announced once.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn a_linux_cut_announces_a_source_that_left_once_the_clipboard_changes_owner() {
        let dir = std::env::temp_dir().join(format!("tabularr-shell-cut-{}", std::process::id()));
        std::fs::create_dir_all(&dir).expect("a scratch folder");
        let (moved, stayed) = (dir.join("moved.mkv"), dir.join("stayed.mkv"));
        std::fs::write(&moved, b"x").expect("a file");
        std::fs::write(&stayed, b"x").expect("a file");

        let (sender, receiver) = std::sync::mpsc::channel();
        let sender = std::sync::Mutex::new(sender);
        let watch = CutWatch::new(
            vec![
                CutFile { client: moved.clone(), library: "/lib/moved.mkv".into() },
                CutFile { client: stayed, library: "/lib/stayed.mkv".into() },
            ],
            Box::new(move |gone| {
                let _ = sender.lock().map(|sender| sender.send(gone));
            }),
        );

        std::fs::remove_file(&moved).expect("the paste");
        drop(watch);

        let gone = receiver.recv_timeout(std::time::Duration::from_secs(10)).expect("an announcement");
        assert_eq!(gone, ["/lib/moved.mkv"]);
        std::fs::remove_dir_all(&dir).ok();
    }
}
