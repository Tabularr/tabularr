//! Files on the system clipboard, in the format every file manager already speaks.
//!
//! The other programs are the point. Copy rows here and paste them in Explorer, in an upload
//! dialog, in 7-Zip, or in anything that takes files, and copy files anywhere else and paste
//! them into a library folder here. That is `CF_HDROP`, the clipboard format the drag carries,
//! so neither side needs to know about Tabularr. On Linux it is three selection targets, which
//! the Linux `platform` module describes, and the rest of this header is about Windows.
//!
//! There are two formats, and the second is not optional. `CF_HDROP` says which files. It does
//! not say whether the user pressed Copy or Cut, which lives in a separate registered format
//! named "Preferred DropEffect", a single `DWORD`. Write only `CF_HDROP` and Explorer assumes
//! copy, so a cut degrades into a second copy with no error and nothing moved. Read only
//! `CF_HDROP` and a cut from Explorer reads here as a copy.
//!
//! A cut is a proposal until something pastes it. A copy goes on the clipboard as raw formats,
//! and a cut goes on as a live data object from `paste_witness.rs`, because a program that
//! pastes a cut reports back only to such an object. Explorer's report is what lets the page
//! queue a scan of the folders the files left. This module deletes nothing and marks nothing
//! as gone.
//!
//! Ownership is where clipboard code leaks or crashes.
//!
//! | handle | owned by | rule |
//! |---|---|---|
//! | the `HGLOBAL` allocated here | this process, until `SetClipboardData` succeeds | free it on every failing path, and never after success |
//! | the handle from `GetClipboardData` | the clipboard, always | read it, copy out, never free, never `ReleaseStgMedium` |
//!
//! Both directions fail the same way, with no error. A free after a successful
//! `SetClipboardData` corrupts whatever the clipboard hands out next, and a free of the read
//! handle corrupts another process's data.

/// Which of the two things the user asked for.
///
/// It crosses into JavaScript, and it has no serde default for the reason `DragButton` has
/// none. The two answers mean different things to whatever pastes, and one of them is the user
/// asking for the originals to be taken away.
/// `AppStartSurfaceDeploymentTest::testTheClipboardVocabularyMatchesOnBothSides` gates it.
#[derive(Debug, Clone, Copy, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum ClipboardIntent {
    /// Leave the originals where they are.
    Copy,
    /// Offer them to be moved. Nothing is moved here; see the module header.
    Cut,
}

/// Put files on the clipboard for other programs to paste.
///
/// `library_paths` is the server form of each of `paths`, in the same order. A cut hands the
/// gone ones back to the page in `paste_witness::CUT_PASTED` once a paste took them, and a copy
/// does not use them.
///
/// It returns `Err` with a sentence for the page to toast. Every failure here is worth
/// reporting, because a clipboard write that did nothing looks like a keyboard shortcut that is
/// not wired up, and the user finds out by pasting the previous clipboard contents somewhere.
#[tauri::command]
pub async fn copy_files_to_clipboard(
    window: tauri::WebviewWindow,
    paths: Vec<String>,
    library_paths: Vec<String>,
    intent: ClipboardIntent,
) -> Result<(), String> {
    if paths.is_empty() {
        return Err("Nothing was selected to copy.".into());
    }

    // The check every desktop command shares: absolute, and spelled the way this OS spells
    // paths. A relative or forward-slash path lands on the clipboard looking correct and fails
    // in whatever program pastes it.
    let mut targets = Vec::with_capacity(paths.len());
    for path in &paths {
        targets.push(crate::commands::validated(path)?);
    }

    if intent == ClipboardIntent::Cut {
        let files = crate::paste_witness::pair(targets, library_paths)?;
        let app = tauri::Manager::app_handle(&window).clone();
        let label = window.label().to_string();
        let notify = move |gone: Vec<String>| crate::paste_witness::announce(&app, &label, gone);

        #[cfg(windows)]
        let cut = move || platform::cut(files, Box::new(notify));
        #[cfg(any(target_os = "linux", target_os = "macos"))]
        let cut = move || platform::cut(&window, files, Box::new(notify));

        return tauri::async_runtime::spawn_blocking(cut)
            .await
            .map_err(|error| error.to_string())?;
    }

    // Off the async runtime's thread and onto a blocking one, because `OpenClipboard` can be
    // refused while another process holds the clipboard and the retry below sleeps. On Linux
    // the files are opened there first, and a dead mount blocks for its timeout.
    #[cfg(windows)]
    let write = move || platform::write(&targets, intent);
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    let write = move || platform::write(&window, &targets, intent);

    tauri::async_runtime::spawn_blocking(write)
        .await
        .map_err(|error| error.to_string())?
}

/// What the clipboard is offering: the files, and whether they were cut rather than copied.
///
/// The `cut` flag is the half that is easy to throw away. A user who presses Ctrl+X in Explorer
/// and pastes here is asking for those files to be moved. Read only `CF_HDROP` and the intent
/// is gone, the import dialog offers Copy here as its primary, and taking it leaves the
/// originals where the user believes they no longer are. That is the degradation the write side
/// refuses, as the module header records.
///
/// Both field names cross into JavaScript through serde.
/// `AppStartSurfaceDeploymentTest::testTheClipboardVocabularyMatchesOnBothSides` gates them.
#[derive(Debug, Default, PartialEq, Eq, serde::Serialize)]
pub struct ClipboardFiles {
    /// The paths, in the order the clipboard lists them. It is empty for a clipboard holding
    /// anything that is not files.
    pub paths: Vec<String>,
    /// Whether "Preferred DropEffect" asked for a move. It is false whenever the format is
    /// absent, which is the platform's convention for a copy.
    pub cut: bool,
}

/// Read whatever files are on the clipboard, and how they got there.
///
/// An empty answer is not an error. A clipboard holding text, an image or nothing is the
/// ordinary case for Ctrl+V pressed out of habit, and the page does nothing. Only a clipboard
/// that could not be opened is worth a sentence.
#[tauri::command]
pub async fn files_from_clipboard(window: tauri::WebviewWindow) -> Result<ClipboardFiles, String> {
    #[cfg(windows)]
    let read = {
        let _ = window;
        platform::read
    };
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    let read = move || platform::read(&window);

    tauri::async_runtime::spawn_blocking(read)
        .await
        .map_err(|error| error.to_string())?
}

#[cfg(windows)]
mod platform {
    use super::{ClipboardFiles, ClipboardIntent};

    use std::os::windows::ffi::{OsStrExt, OsStringExt};
    use std::path::PathBuf;

    use windows::core::PCWSTR;
    // `GlobalFree` is in Foundation rather than Memory, where its three siblings live. In
    // windows 0.61 importing it beside GlobalAlloc fails with an "unresolved import" that
    // reads as a missing Cargo feature rather than a wrong module.
    use windows::Win32::Foundation::{GlobalFree, HANDLE, HGLOBAL};
    use windows::Win32::System::DataExchange::{
        CloseClipboard, EmptyClipboard, GetClipboardData, OpenClipboard, RegisterClipboardFormatW,
        SetClipboardData,
    };
    use windows::Win32::System::Memory::{
        GlobalAlloc, GlobalLock, GlobalSize, GlobalUnlock, GMEM_MOVEABLE,
    };
    use windows::Win32::System::Ole::{CF_HDROP, DROPEFFECT_COPY, DROPEFFECT_MOVE};
    use windows::Win32::UI::Shell::{DragQueryFileW, DROPFILES, HDROP};

    /// The registered format carrying copy against cut. Its name is the Windows constant
    /// `CFSTR_PREFERREDDROPEFFECT` in all but spelling, and every file manager registers the
    /// same string to get the same format id.
    const PREFERRED_DROP_EFFECT: &str = "Preferred DropEffect";

    /// How many times to ask for the clipboard, and how long to wait between asks.
    ///
    /// `OpenClipboard` fails while another process holds it, and something usually does.
    /// Clipboard managers, remote-desktop agents and Office all poll it. A single attempt works
    /// on a quiet machine and not on a busy one, which reproduces for nobody. Ten tries at
    /// 20 ms is 200 ms worst case, under the point where a keystroke feels dropped.
    const OPEN_TRIES: u32 = 10;
    const OPEN_WAIT: std::time::Duration = std::time::Duration::from_millis(20);

    /// Hold the clipboard open, and close it however the caller leaves.
    ///
    /// It is a `Drop` guard rather than a call at the end. Every path below can fail, and a
    /// clipboard left open locks the clipboard for the whole desktop until this process exits,
    /// so nothing can paste anywhere.
    struct Clipboard;

    impl Clipboard {
        fn open() -> Result<Self, String> {
            for attempt in 0..OPEN_TRIES {
                if unsafe { OpenClipboard(None) }.is_ok() {
                    return Ok(Self);
                }

                if attempt + 1 < OPEN_TRIES {
                    std::thread::sleep(OPEN_WAIT);
                }
            }

            Err("Another program is holding the clipboard. Try again in a moment.".into())
        }
    }

    impl Drop for Clipboard {
        fn drop(&mut self) {
            unsafe { let _ = CloseClipboard(); };
        }
    }

    /// Put a cut on the clipboard as a data object that hears the paste.
    ///
    /// It carries the same two blocks `write` puts down for a cut, so whatever pastes it reads
    /// the same files and the same move.
    pub fn cut(
        files: Vec<crate::paste_witness::CutFile>,
        notify: Box<dyn Fn(Vec<String>) + Send + Sync>,
    ) -> Result<(), String> {
        let targets: Vec<PathBuf> = files.iter().map(|file| file.client.clone()).collect();

        crate::paste_witness::publish(files, hdrop_bytes(&targets), effect_for(ClipboardIntent::Cut), notify)
    }

    pub fn write(targets: &[PathBuf], intent: ClipboardIntent) -> Result<(), String> {
        let files = hdrop_bytes(targets);

        let _clipboard = Clipboard::open()?;

        unsafe {
            EmptyClipboard().map_err(|error| format!("The clipboard would not clear ({error})."))?;
        }

        // CF_HDROP is what makes this a file clipboard, so it goes first and its failure is
        // fatal. The effect refines it.
        //
        // Failing before this point leaves an empty clipboard, which reports the truth.
        // Failing after it does not, which is what `abandon` is for.
        put(CF_HDROP.0 as u32, &files)?;

        let effect = effect_for(intent);

        let format = unsafe { RegisterClipboardFormatW(PCWSTR::from_raw(wide(PREFERRED_DROP_EFFECT).as_ptr())) };
        if format == 0 {
            // This is not best effort. Without the format Explorer assumes copy, so a cut
            // becomes a second copy, the user's files stay where they were, and nothing says
            // so. Refusing is the accurate answer.
            return abandon("Windows would not register the copy-or-move clipboard format.");
        }

        match put(format, &effect.to_ne_bytes()) {
            Ok(()) => Ok(()),
            Err(reason) => abandon(&reason),
        }
    }

    /// Clear a half-written clipboard, then report the failure that got us here.
    ///
    /// A refused write leaves nothing on the clipboard. By the time either caller reaches this,
    /// `CF_HDROP` is on the clipboard and only the copy-or-move half failed. Returning an error
    /// without clearing gives the user a failure toast over a clipboard that holds their files
    /// as a copy, so their next Ctrl+V pastes a copy of what they asked to cut, which is the
    /// degradation the format above prevents. The toast said the operation did not happen, so
    /// nothing remains of it.
    ///
    /// The caller's guard still holds the clipboard open, so `EmptyClipboard` is valid here. It
    /// is best effort, because there is no better answer when the clear fails, and the sentence
    /// the user needs is the original one either way.
    fn abandon(reason: &str) -> Result<(), String> {
        unsafe {
            let _ = EmptyClipboard();
        }

        Err(reason.into())
    }

    /// The DWORD that goes in "Preferred DropEffect".
    ///
    /// One line decides whether a paste keeps the user's originals. It is a separate function
    /// because inline nothing reaches it: `write()` needs a live clipboard, so a mutation
    /// swapping cut's answer for copy's passed the whole suite. That mutation escaped before
    /// this function existed.
    pub(super) fn effect_for(intent: ClipboardIntent) -> u32 {
        match intent {
            ClipboardIntent::Copy => DROPEFFECT_COPY.0,
            ClipboardIntent::Cut => DROPEFFECT_MOVE.0,
        }
    }

    /// Hand one block of bytes to the clipboard under `format`.
    ///
    /// The allocation changes owner halfway through this function. Until `SetClipboardData`
    /// returns Ok it belongs to this process and is freed on every failing path, and once it
    /// returns Ok it belongs to the clipboard and freeing it corrupts whatever is pasted next.
    /// The free therefore lives on the error arms and nowhere else.
    fn put(format: u32, bytes: &[u8]) -> Result<(), String> {
        unsafe {
            let Ok(memory) = GlobalAlloc(GMEM_MOVEABLE, bytes.len()) else {
                return Err("Windows would not allocate memory for the clipboard.".into());
            };

            let locked = GlobalLock(memory);
            if locked.is_null() {
                let _ = GlobalFree(Some(memory));

                return Err("Windows would not lock the clipboard's memory.".into());
            }

            std::ptr::copy_nonoverlapping(bytes.as_ptr(), locked as *mut u8, bytes.len());
            let _ = GlobalUnlock(memory);

            if SetClipboardData(format, Some(HANDLE(memory.0))).is_err() {
                let _ = GlobalFree(Some(memory));

                return Err("Windows would not put the files on the clipboard.".into());
            }
        }

        Ok(())
    }

    pub fn read() -> Result<ClipboardFiles, String> {
        let _clipboard = Clipboard::open()?;

        // An Err here means the clipboard holds something that is not files, which is the
        // ordinary answer rather than a failure worth a sentence.
        let Ok(handle) = (unsafe { GetClipboardData(CF_HDROP.0 as u32) }) else {
            return Ok(ClipboardFiles::default());
        };

        if handle.is_invalid() {
            return Ok(ClipboardFiles::default());
        }

        // The handle is not this process's to free, and it is not a medium either.
        // `GetClipboardData` lends a handle that stays the clipboard's, so everything is
        // copied out before the guard closes it.
        let paths = unsafe { paths_in(HDROP(handle.0)) };

        // The second format is read while the same clipboard is open. It is asked for only
        // once there are files, because a "Preferred DropEffect" beside text is not this
        // module's to interpret.
        let cut = !paths.is_empty() && unsafe { asked_for_a_move() };

        Ok(ClipboardFiles { paths, cut })
    }

    /// Does the clipboard's "Preferred DropEffect" say the files were cut?
    ///
    /// Every uncertain answer is no, which is correct here rather than merely safe. The format
    /// is optional, and a file clipboard without one means copy by the platform's convention.
    /// The write direction is the opposite, where a default would put words in the user's
    /// mouth, which is why `ClipboardIntent` has no serde default.
    ///
    /// The handle belongs to the clipboard. It is locked and unlocked, and never freed.
    unsafe fn asked_for_a_move() -> bool {
        let format =
            unsafe { RegisterClipboardFormatW(PCWSTR::from_raw(wide(PREFERRED_DROP_EFFECT).as_ptr())) };
        if format == 0 {
            return false;
        }

        let Ok(handle) = (unsafe { GetClipboardData(format) }) else {
            return false;
        };
        if handle.is_invalid() {
            return false;
        }

        // The size check is load-bearing. This block is written by whatever program owns the
        // clipboard, so its length is that program's claim, and reading four bytes out of a
        // shorter one is an out-of-bounds read in another process's allocation.
        let memory = HGLOBAL(handle.0);
        if unsafe { GlobalSize(memory) } < 4 {
            return false;
        }

        let locked = unsafe { GlobalLock(memory) };
        if locked.is_null() {
            return false;
        }

        let mut raw = [0u8; 4];
        unsafe { std::ptr::copy_nonoverlapping(locked as *const u8, raw.as_mut_ptr(), 4) };
        let _ = unsafe { GlobalUnlock(memory) };

        effect_says_move(u32::from_ne_bytes(raw))
    }

    /// Whether a DWORD from "Preferred DropEffect" means the source cut its files.
    ///
    /// It is separate for the reason `effect_for` is. Inline, it sits behind a live clipboard
    /// belonging to another process, so nothing catches a mutation that flips the test or drops
    /// the mask so that a plain copy reads as a move. Getting it backwards offers to move files
    /// the user only copied.
    ///
    /// It is a mask rather than an equality. Sources publish `COPY | MOVE` to say either is
    /// acceptable, and Explorer ORs in `DROPEFFECT_LINK`, so `== DROPEFFECT_MOVE` reads all of
    /// those as a copy.
    pub(super) fn effect_says_move(effect: u32) -> bool {
        effect & DROPEFFECT_MOVE.0 != 0
    }

    /// The paths inside an HDROP. It has the same shape as `drop_in::dropped_paths` and is not
    /// shared code, because that one owns and releases a `STGMEDIUM` and this one frees
    /// nothing.
    unsafe fn paths_in(drop_handle: HDROP) -> Vec<String> {
        // 0xFFFFFFFF asks for the count rather than for a name.
        let count = unsafe { DragQueryFileW(drop_handle, 0xFFFF_FFFF, None) };
        let mut paths = Vec::with_capacity(count as usize);

        for index in 0..count {
            // The length comes first, because a path may be longer than MAX_PATH.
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

        paths
    }

    fn wide(value: &str) -> Vec<u16> {
        std::ffi::OsStr::new(value)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect()
    }

    /// A `CF_HDROP` payload: a `DROPFILES` header, then the names, then one extra NUL.
    ///
    /// The double NUL at the end is the terminator and it is easy to lose. Each name carries
    /// its own NUL and the list is ended by one more, so the last name is followed by two.
    /// Without it `DragQueryFileW` walks off the end of the block, which does not fault
    /// reliably and returns garbage names, so the symptom is a paste of files nobody named.
    ///
    /// `pFiles` is the byte offset from the start of the struct to the first name, and `fWide`
    /// says the names are UTF-16. A zero `fWide` with wide names reads every path as its first
    /// letter.
    fn hdrop_bytes(targets: &[PathBuf]) -> Vec<u8> {
        let mut names: Vec<u16> = Vec::new();
        for target in targets {
            names.extend(target.as_os_str().encode_wide());
            names.push(0);
        }
        names.push(0);

        let header = DROPFILES {
            pFiles: std::mem::size_of::<DROPFILES>() as u32,
            pt: windows::Win32::Foundation::POINT { x: 0, y: 0 },
            fNC: false.into(),
            fWide: true.into(),
        };

        let mut bytes = Vec::with_capacity(std::mem::size_of::<DROPFILES>() + names.len() * 2);
        // The header is a plain #[repr(C)] POD, and this is the documented way to lay it into
        // the block the clipboard expects.
        bytes.extend_from_slice(unsafe {
            std::slice::from_raw_parts(
                (&header as *const DROPFILES) as *const u8,
                std::mem::size_of::<DROPFILES>(),
            )
        });
        for unit in names {
            bytes.extend_from_slice(&unit.to_le_bytes());
        }

        bytes
    }

    #[allow(dead_code)]
    pub(super) fn hdrop_bytes_for_tests(targets: &[PathBuf]) -> Vec<u8> {
        hdrop_bytes(targets)
    }
}

/// The Linux clipboard, which X11 and Wayland both reach through GTK.
///
/// A file clipboard there is three selection targets rather than one format. `text/uri-list`
/// says which files, and every file manager reads it. Copy against cut lives elsewhere:
/// Nautilus and the GTK file managers read the first line of `x-special/gnome-copied-files`,
/// and Dolphin reads `application/x-kde-cutselection`, which a cut sets to `1`. A copy offers the
/// first two, and a cut offers all three. Either file manager then reads its own mark.
///
/// GTK runs on the main thread, so each call is handed to the event loop and its answer comes
/// back on a channel. The clipboard holds no data until something asks, so this process answers
/// each request from the closure GTK keeps, and GTK frees that closure when another program
/// takes the clipboard. That free is how a cut learns of a paste. See `paste_witness::CutWatch`.
#[cfg(target_os = "linux")]
mod platform {
    use super::{ClipboardFiles, ClipboardIntent};

    use std::path::PathBuf;
    use std::sync::mpsc;
    use std::time::Duration;

    use gtk::{gdk, glib};

    use crate::paste_witness::{CutFile, CutWatch};

    pub const URI_LIST: &str = "text/uri-list";
    pub const GNOME_FILES: &str = "x-special/gnome-copied-files";
    pub const KDE_CUT: &str = "application/x-kde-cutselection";

    /// How long a call waits for the event loop, and a read for the program that owns the
    /// clipboard. GTK gives up on a silent owner after about ten seconds.
    const ANSWER_WAIT: Duration = Duration::from_secs(12);

    pub fn write(window: &tauri::WebviewWindow, targets: &[PathBuf], intent: ClipboardIntent) -> Result<(), String> {
        let uris = file_uris(targets)?;

        own(window, Offer::new(&uris, intent), None)
    }

    pub fn cut(
        window: &tauri::WebviewWindow,
        files: Vec<CutFile>,
        notify: Box<dyn Fn(Vec<String>) + Send + Sync>,
    ) -> Result<(), String> {
        let targets: Vec<PathBuf> = files.iter().map(|file| file.client.clone()).collect();
        let uris = file_uris(&targets)?;

        own(window, Offer::new(&uris, ClipboardIntent::Cut), Some(CutWatch::new(files, notify)))
    }

    /// The bytes each target answers with, built once.
    #[derive(Debug, PartialEq, Eq)]
    pub(super) struct Offer {
        uri_list: Vec<u8>,
        gnome: Vec<u8>,
        cut: bool,
    }

    impl Offer {
        /// RFC 2483 ends each line of `text/uri-list` with CRLF. Nautilus writes
        /// `x-special/gnome-copied-files` as the word, then one URI per line, with no newline
        /// after the last.
        pub(super) fn new(uris: &[String], intent: ClipboardIntent) -> Self {
            let cut = intent == ClipboardIntent::Cut;
            let uri_list: String = uris.iter().map(|uri| format!("{uri}\r\n")).collect();
            let word = if cut { "cut" } else { "copy" };

            Self {
                uri_list: uri_list.into_bytes(),
                gnome: format!("{word}\n{}", uris.join("\n")).into_bytes(),
                cut,
            }
        }

        /// The targets and the info number GTK hands back for each.
        pub(super) fn targets(&self) -> Vec<(&'static str, u32)> {
            let mut targets = vec![(URI_LIST, 0), (GNOME_FILES, 1)];
            if self.cut {
                targets.push((KDE_CUT, 2));
            }

            targets
        }

        pub(super) fn bytes(&self, info: u32) -> &[u8] {
            match info {
                0 => &self.uri_list,
                1 => &self.gnome,
                2 if self.cut => b"1",
                _ => b"",
            }
        }
    }

    /// Take the clipboard with `offer`, holding `watch` for as long as this process owns it.
    fn own(window: &tauri::WebviewWindow, offer: Offer, watch: Option<CutWatch>) -> Result<(), String> {
        let (sender, receiver) = mpsc::sync_channel(1);

        window
            .run_on_main_thread(move || {
                let clipboard = gtk::Clipboard::get(&gdk::SELECTION_CLIPBOARD);
                let entries: Vec<gtk::TargetEntry> = offer
                    .targets()
                    .into_iter()
                    .map(|(name, info)| gtk::TargetEntry::new(name, gtk::TargetFlags::empty(), info))
                    .collect();

                // GTK keeps this closure while this process owns the clipboard and frees it
                // when another owner takes over, which drops the watch with it.
                let held = clipboard.set_with_data(&entries, move |_clipboard, selection, info| {
                    let _keep = watch.as_ref();
                    selection.set(&selection.target(), 8, offer.bytes(info));
                });
                let _ = sender.send(held);
            })
            .map_err(|error| error.to_string())?;

        match receiver.recv_timeout(ANSWER_WAIT) {
            Ok(true) => Ok(()),
            Ok(false) => Err("The desktop would not let this window take the clipboard.".into()),
            Err(_) => Err("The window did not answer in time to put the files on the clipboard.".into()),
        }
    }

    pub fn read(window: &tauri::WebviewWindow) -> Result<ClipboardFiles, String> {
        let (sender, receiver) = mpsc::sync_channel(1);

        window
            .run_on_main_thread(move || ask(sender))
            .map_err(|error| error.to_string())?;

        receiver
            .recv_timeout(ANSWER_WAIT)
            .map_err(|_| "The program holding the clipboard did not answer.".to_string())
    }

    /// Ask for the GNOME target, then the URI list and Dolphin's mark. Each request answers on a
    /// later turn of the event loop, so each asks the next from its callback.
    fn ask(sender: mpsc::SyncSender<ClipboardFiles>) {
        let clipboard = gtk::Clipboard::get(&gdk::SELECTION_CLIPBOARD);

        clipboard.request_contents(&gdk::Atom::intern(GNOME_FILES), move |clipboard, selection| {
            if let Some((cut, uris)) = gnome_parts(&bytes_of(selection)) {
                let paths = local_paths(&uris);
                if !paths.is_empty() {
                    let _ = sender.send(ClipboardFiles { paths, cut });
                    return;
                }
            }

            clipboard.request_contents(&gdk::Atom::intern(URI_LIST), move |clipboard, selection| {
                let paths = local_paths(&uris_in_list(&bytes_of(selection)));
                if paths.is_empty() {
                    let _ = sender.send(ClipboardFiles::default());
                    return;
                }

                clipboard.request_contents(&gdk::Atom::intern(KDE_CUT), move |_clipboard, selection| {
                    let cut = kde_says_cut(&bytes_of(selection));
                    let _ = sender.send(ClipboardFiles { paths, cut });
                });
            });
        });
    }

    /// A reply's bytes. A target the clipboard's holder does not offer comes back with a length of -1.
    fn bytes_of(selection: &gtk::SelectionData) -> Vec<u8> {
        if selection.length() <= 0 {
            return Vec::new();
        }

        selection.data()
    }

    /// The URIs of `text/uri-list`, which skips blank lines and `#` comments.
    pub(super) fn uris_in_list(bytes: &[u8]) -> Vec<String> {
        String::from_utf8_lossy(bytes)
            .lines()
            .map(str::trim)
            .filter(|line| !line.is_empty() && !line.starts_with('#'))
            .map(String::from)
            .collect()
    }

    /// Whether `x-special/gnome-copied-files` says cut, and its URIs. None when the first line
    /// is neither word, which is not this target.
    pub(super) fn gnome_parts(bytes: &[u8]) -> Option<(bool, Vec<String>)> {
        let text = String::from_utf8_lossy(bytes);
        let mut lines = text.lines().map(str::trim);
        let cut = match lines.next()? {
            "cut" => true,
            "copy" => false,
            _ => return None,
        };

        Some((cut, lines.filter(|line| !line.is_empty()).map(String::from).collect()))
    }

    /// Dolphin writes `1` for a cut. Anything else, or nothing, is a copy.
    pub(super) fn kde_says_cut(bytes: &[u8]) -> bool {
        bytes.first() == Some(&b'1')
    }

    /// The local files among `uris`. A remote location from KIO or GVfs, such as `smb://`, has
    /// no path on this machine and is left out.
    pub(super) fn local_paths(uris: &[String]) -> Vec<String> {
        uris.iter()
            .filter_map(|uri| glib::filename_from_uri(uri).ok())
            .filter(|(_, host)| host.as_deref().map_or(true, |host| host.is_empty() || host == "localhost"))
            .map(|(path, _)| path.to_string_lossy().into_owned())
            .collect()
    }

    /// Each path as a `file://` URI, or a sentence naming the first one this account cannot
    /// read. It is the drag's check, for the reason `drag_out.rs` gives.
    fn file_uris(targets: &[PathBuf]) -> Result<Vec<String>, String> {
        let mut uris = Vec::with_capacity(targets.len());

        for target in targets {
            if let Err(error) = std::fs::File::open(target) {
                if error.kind() == std::io::ErrorKind::PermissionDenied {
                    return Err(format!("Your account needs read permission on {} to copy it.", target.display()));
                }

                return Err(format!("{} could not be copied ({error}).", target.display()));
            }

            match glib::filename_to_uri(target, None) {
                Ok(uri) => uris.push(uri.to_string()),
                Err(error) => return Err(format!("{} could not be copied ({error}).", target.display())),
            }
        }

        Ok(uris)
    }
}

/// The macOS pasteboard: one file URL per item, which Finder writes and reads.
///
/// Finder has no cut. Its Paste copies, and Option with Paste moves, so a cut here puts the same
/// items on the pasteboard and checks the sources on disk for half an hour, because nothing
/// reports a paste. A paste reads the file URLs and never a cut.
#[cfg(target_os = "macos")]
mod platform {
    use super::{ClipboardFiles, ClipboardIntent};

    use std::path::PathBuf;
    use std::sync::mpsc;
    use std::time::Duration;

    use crate::paste_witness::{CutFile, CutWatch};

    /// How long a call waits for the event loop.
    const ANSWER_WAIT: Duration = Duration::from_secs(12);

    pub fn write(window: &tauri::WebviewWindow, targets: &[PathBuf], _intent: ClipboardIntent) -> Result<(), String> {
        readable(targets)?;
        let paths = targets.to_vec();

        on_main(window, move || crate::appkit::write_files(&paths))?
    }

    pub fn cut(
        window: &tauri::WebviewWindow,
        files: Vec<CutFile>,
        notify: Box<dyn Fn(Vec<String>) + Send + Sync>,
    ) -> Result<(), String> {
        let targets: Vec<PathBuf> = files.iter().map(|file| file.client.clone()).collect();
        write(window, &targets, ClipboardIntent::Cut)?;

        // Dropping the watch starts its checks, which is what another program taking the
        // clipboard does on Linux.
        drop(CutWatch::new(files, notify));

        Ok(())
    }

    pub fn read(window: &tauri::WebviewWindow) -> Result<ClipboardFiles, String> {
        let paths = on_main(window, crate::appkit::read_files)??;

        Ok(ClipboardFiles { paths, cut: false })
    }

    fn on_main<T: Send + 'static>(
        window: &tauri::WebviewWindow,
        work: impl FnOnce() -> T + Send + 'static,
    ) -> Result<T, String> {
        let (sender, receiver) = mpsc::sync_channel(1);
        window
            .run_on_main_thread(move || {
                let _ = sender.send(work());
            })
            .map_err(|error| error.to_string())?;

        receiver
            .recv_timeout(ANSWER_WAIT)
            .map_err(|_| String::from("The window did not answer in time to use the clipboard."))
    }

    /// The drag's check, for the reason `drag_out.rs` gives.
    fn readable(targets: &[PathBuf]) -> Result<(), String> {
        for target in targets {
            if let Err(error) = std::fs::File::open(target) {
                if error.kind() == std::io::ErrorKind::PermissionDenied {
                    return Err(format!("Your account needs read permission on {} to copy it.", target.display()));
                }

                return Err(format!("{} could not be copied ({error}).", target.display()));
            }
        }

        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Both words cross into JavaScript, where a rename raises nothing on this side and
    /// nothing on the other. The command fails in argument deserialization, which presents as
    /// the keyboard shortcut doing nothing.
    #[test]
    fn the_intent_is_read_in_the_vocabulary_the_page_writes() {
        let copy: ClipboardIntent = serde_json::from_str(r#""copy""#).expect("deserializes");
        assert_eq!(copy, ClipboardIntent::Copy);

        let cut: ClipboardIntent = serde_json::from_str(r#""cut""#).expect("deserializes");
        assert_eq!(cut, ClipboardIntent::Cut);
    }

    /// There is no default. One of these two answers is the user asking for the originals to
    /// be taken away, and guessing it from a page's silence is not a leniency worth having.
    #[test]
    fn a_missing_or_unknown_intent_is_refused_rather_than_guessed() {
        assert!(serde_json::from_str::<ClipboardIntent>("null").is_err(), "absent");
        assert!(serde_json::from_str::<ClipboardIntent>(r#""""#).is_err(), "empty");
        assert!(serde_json::from_str::<ClipboardIntent>(r#""Cut""#).is_err(), "case matters");
        assert!(serde_json::from_str::<ClipboardIntent>(r#""move""#).is_err(), "unknown");
    }

    /// Whether Ctrl+X moves or copies, in one assertion.
    ///
    /// The two answers differ by one bit in one DWORD, in a format that looks like metadata. It
    /// is the instruction the pasting program obeys, and getting it backwards either loses the
    /// user's files or refuses to move them with no error.
    #[cfg(windows)]
    #[test]
    fn cut_and_copy_ask_the_paster_for_different_things() {
        use windows::Win32::System::Ole::{DROPEFFECT_COPY, DROPEFFECT_MOVE};

        assert_eq!(
            platform::effect_for(ClipboardIntent::Copy),
            DROPEFFECT_COPY.0,
            "a copy must leave the originals alone",
        );
        assert_eq!(
            platform::effect_for(ClipboardIntent::Cut),
            DROPEFFECT_MOVE.0,
            "a cut that advertises COPY silently does not move anything",
        );
        assert_ne!(
            platform::effect_for(ClipboardIntent::Copy),
            platform::effect_for(ClipboardIntent::Cut),
            "one answer for both is the bug this whole format exists to prevent",
        );
    }

    /// The block layout, which nothing else can check. A wrong offset, a missing terminator
    /// or a zero `fWide` each produce a clipboard that another program reads as garbage names,
    /// with no error anywhere, and the failure surfaces in Explorer rather than here.
    #[cfg(windows)]
    #[test]
    fn the_hdrop_block_is_laid_out_the_way_every_file_manager_reads_it() {
        use std::path::PathBuf;
        use windows::Win32::UI::Shell::DROPFILES;

        let header = std::mem::size_of::<DROPFILES>();
        let bytes = platform::hdrop_bytes_for_tests(&[
            PathBuf::from(r"C:\a.mkv"),
            PathBuf::from(r"C:\b.mkv"),
        ]);

        // The names begin where `pFiles` says they do.
        let offset = u32::from_le_bytes(bytes[0..4].try_into().expect("four bytes")) as usize;
        assert_eq!(offset, header, "pFiles must be the offset to the first name");

        // `fWide` is the last DWORD of the header and is non-zero, or every path reads as its
        // own first letter.
        let wide = u32::from_le_bytes(
            bytes[header - 4..header].try_into().expect("four bytes"),
        );
        assert_ne!(wide, 0, "fWide=0 makes Windows read these as single bytes");

        let units: Vec<u16> = bytes[header..]
            .chunks_exact(2)
            .map(|pair| u16::from_le_bytes([pair[0], pair[1]]))
            .collect();
        let text: String = units.iter().map(|unit| char::from(*unit as u8)).collect();

        assert_eq!(text, "C:\\a.mkv\0C:\\b.mkv\0\0", "NUL after each name, then one more");
        assert_eq!(units[units.len() - 2..], [0, 0], "the double NUL terminator");
    }

    /// Whether a cut from Explorer is understood as one.
    ///
    /// A read side that throws this bit away offers Copy here to a user who pressed Ctrl+X in
    /// Explorer, leaving their originals behind while they believe the files moved. Every
    /// uncertain answer is not a cut, which is the platform's convention for a file clipboard
    /// carrying no effect.
    #[cfg(windows)]
    #[test]
    fn a_cut_is_told_apart_from_a_copy_by_the_effect_the_source_published() {
        use windows::Win32::System::Ole::{DROPEFFECT_COPY, DROPEFFECT_LINK, DROPEFFECT_MOVE};

        assert!(
            platform::effect_says_move(DROPEFFECT_MOVE.0),
            "a cut that reads as a copy leaves the originals behind",
        );
        assert!(
            !platform::effect_says_move(DROPEFFECT_COPY.0),
            "a copy that reads as a cut offers to move files the user only copied",
        );
        assert!(!platform::effect_says_move(0), "no effect at all is a copy");

        // It is a mask rather than an equality. Sources publish more than one acceptable
        // effect, and an `== DROPEFFECT_MOVE` here reads every one of these as a copy.
        assert!(
            platform::effect_says_move(DROPEFFECT_COPY.0 | DROPEFFECT_MOVE.0),
            "COPY|MOVE still permits the move the user asked for",
        );
        assert!(
            platform::effect_says_move(DROPEFFECT_MOVE.0 | DROPEFFECT_LINK.0),
            "Explorer ORs LINK in and still means move",
        );
        assert!(
            !platform::effect_says_move(DROPEFFECT_COPY.0 | DROPEFFECT_LINK.0),
            "neither of these is a move",
        );
    }

    /// The two field names cross into JavaScript, where a rename raises nothing on this side
    /// and reads as `undefined` on the other. `undefined` is falsy, so a cut becomes a copy
    /// again with nothing failing anywhere.
    #[test]
    fn the_clipboard_answer_serializes_in_the_vocabulary_the_page_reads() {
        let empty = serde_json::to_string(&ClipboardFiles::default()).expect("serializes");
        assert_eq!(empty, r#"{"paths":[],"cut":false}"#);

        let cut = serde_json::to_string(&ClipboardFiles {
            paths: vec![r"C:\a.mkv".into()],
            cut: true,
        })
        .expect("serializes");
        assert_eq!(cut, r#"{"paths":["C:\\a.mkv"],"cut":true}"#);
    }

    /// A copy offers the URI list and the GNOME word, and a cut adds Dolphin's mark. A cut
    /// that reads as a copy in either file manager leaves the originals behind.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_linux_cut_carries_the_mark_each_file_manager_reads() {
        let uris = vec!["file:///srv/a%20b.mkv".to_string(), "file:///srv/c.mkv".to_string()];

        let copy = platform::Offer::new(&uris, ClipboardIntent::Copy);
        let names: Vec<&str> = copy.targets().into_iter().map(|(name, _)| name).collect();
        assert_eq!(names, ["text/uri-list", "x-special/gnome-copied-files"]);
        assert_eq!(copy.bytes(0), b"file:///srv/a%20b.mkv\r\nfile:///srv/c.mkv\r\n");
        assert_eq!(copy.bytes(1), b"copy\nfile:///srv/a%20b.mkv\nfile:///srv/c.mkv");
        assert_eq!(copy.bytes(2), b"", "a copy says nothing to Dolphin, which reads that as a copy");

        let cut = platform::Offer::new(&uris, ClipboardIntent::Cut);
        let names: Vec<&str> = cut.targets().into_iter().map(|(name, _)| name).collect();
        assert_eq!(names, ["text/uri-list", "x-special/gnome-copied-files", "application/x-kde-cutselection"]);
        assert!(cut.bytes(1).starts_with(b"cut\n"));
        assert_eq!(cut.bytes(2), b"1");
    }

    /// A paste reads what Nautilus and Dolphin write, and a cut from either reads as one.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_linux_paste_reads_both_file_managers() {
        assert_eq!(
            platform::gnome_parts(b"cut\nfile:///home/ana/a.mkv\nfile:///home/ana/b.mkv\n"),
            Some((true, vec!["file:///home/ana/a.mkv".to_string(), "file:///home/ana/b.mkv".to_string()])),
        );
        assert_eq!(platform::gnome_parts(b"copy\nfile:///a"), Some((false, vec!["file:///a".to_string()])));
        assert_eq!(platform::gnome_parts(b"file:///a\n"), None, "a list without the word is not this target");
        assert_eq!(platform::gnome_parts(b""), None);

        assert_eq!(
            platform::uris_in_list(b"# a comment\r\nfile:///a.mkv\r\n\r\nfile:///b%23c.mkv\r\n"),
            ["file:///a.mkv", "file:///b%23c.mkv"],
        );
        assert!(platform::kde_says_cut(b"1"));
        assert!(!platform::kde_says_cut(b"0"));
        assert!(!platform::kde_says_cut(b""), "no mark is a copy");
    }

    /// A remote location has no path here, and an encoded name comes back as the file's own.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_linux_paste_keeps_only_local_files() {
        let uris = [
            "file:///srv/Show%20%231/a%25b.mkv".to_string(),
            "file://localhost/srv/c.mkv".to_string(),
            "smb://nas/share/d.mkv".to_string(),
            "sftp://host/e.mkv".to_string(),
        ];

        assert_eq!(platform::local_paths(&uris), ["/srv/Show #1/a%b.mkv", "/srv/c.mkv"]);
    }

    /// A single file still gets the terminator. It is the easiest case to get wrong, because
    /// one name plus one NUL looks finished.
    #[cfg(windows)]
    #[test]
    fn even_one_file_carries_the_double_nul() {
        use std::path::PathBuf;

        let bytes = platform::hdrop_bytes_for_tests(&[PathBuf::from(r"C:\only.mkv")]);

        assert_eq!(&bytes[bytes.len() - 4..], &[0, 0, 0, 0], "two UTF-16 NULs");
    }
}
