//! Dragging files out of the window, into Explorer and into the user's own programs.
//!
//! This module owns the drag because the crate that used to do it killed the window.
//!
//! `tauri-plugin-drag` reaches `drag` 2.1.1, which runs `dunce::canonicalize()` on every
//! dragged path. dunce strips the `\\?\` prefix off a VerbatimDisk path and never off
//! `\\?\UNC\`, so a UNC share or a mapped network drive arrives at the shell verbatim.
//! `ILCreateFromPathW` returns NULL for a verbatim path, `SHCreateShellItemArrayFromIDLists`
//! then failed, and the crate `.unwrap()`ed the `None`. Measured against a real library whose
//! every row is on a network mount, `F:` and `G:` dragged and `T:`,
//! `//RaiDrive-Administrator` and `//Debian` closed the window, with no message, no log and no
//! event-log entry. Feeding the crate a better path does not help, because it canonicalizes
//! whatever it is given.
//!
//! The panic could not be caught. `panic = "unwind"` was tried and a retest showed it does
//! nothing here. The plugin runs the drag inside `app.run_on_main_thread(...)`, which is
//! inside tao's event-loop callback, entered across a C ABI frame. A Rust panic cannot unwind
//! out of one, so the abort guard fires whatever the panic strategy is.
//!
//! Nothing here may panic. There is no `unwrap`, no `expect` and no `panic!` outside
//! `#[cfg(test)]`. Every fallible step returns a [`DragOutcome::Failed`] on the channel
//! instead, which the page turns into a toast.
//! `AppStartSurfaceDeploymentTest::testTheDragCanNeverPanicBecauseAMainThreadPanicIsFatal`
//! gates that law, because the cost of breaking it is a user losing their window rather than a
//! failing test.
//!
//! The Windows skeleton is kept from the crate. It was never the defect and it is
//! hand-verified: pidls, then `SHCreateShellItemArrayFromIDLists`, then
//! `BindToHandler(BHID_DataObject)`, then `IDragSourceHelper::InitializeFromBitmap`, then
//! `DoDragDrop` with an `IDropSource` of this module's own. The same drag was run by hand onto
//! Explorer through that path and it copied. This is that shape with the canonicalize removed,
//! the unwraps replaced, the missing NULL check added and the pidl leak fixed, rather than a
//! redesign. See docs/DESKTOP.md "Drag out".
//!
//! Each step runs on a particular thread.
//!
//! | step | thread | why |
//! |---|---|---|
//! | validate the strings | async runtime | it is pure, and a panic there fails one command |
//! | `ILCreateFromPathW` | blocking pool | it walks the shell namespace and can touch the network, and a dead mount blocks for the SMB timeout, which on the UI thread is a hung app |
//! | `DoDragDrop` | main | it captures the mouse and pumps its own message loop, so it has to be the thread that owns the window |
//!
//! Linux starts a GTK drag from Rust, because WebKitGTK's own drag fails on a multi-selection.
//! The page's `text/uri-list` goes through a URL parser that drops the line breaks, so three
//! files reach the drop target as one URI. Its arm below says what differs.
//!
//! macOS starts an AppKit dragging session from Rust, in appkit.rs, with one file URL per item,
//! which is what Finder drags. Its arm is at the end.

use tauri::ipc::Channel;

/// The picture under the cursor, as raw pixels rather than an encoded image.
///
/// It is RGBA straight from the page's canvas through `getImageData`, so nothing here decodes
/// anything: no image crate, no WIC, and no format sniffing on a string the page built. A
/// 64 by 64 badge is about 16 KB of JSON, which is cheaper than the PNG round-trip it
/// replaces.
///
/// It is optional, unlike the plugin's image, which had no default and failed the gesture when
/// it was missing. A badge is decoration, and a drag without one still moves files.
#[derive(serde::Deserialize)]
pub struct Badge {
    pub width: u32,
    pub height: u32,
    pub rgba: Vec<u8>,
}

/// Which mouse button is carrying the gesture, and therefore what the drop may do.
///
/// This decides whether the files can be moved, and nothing else does. A left drag offers the
/// drop target copy alone. A right drag offers copy, move and link, which is what makes
/// Explorer show its own Copy here, Move here, Create shortcuts here and Cancel menu when the
/// user lets go. Windows has no other way to ask the question, because the drop target acts the
/// moment the button comes up and no dialog can go in between. See `platform::allowed_effects`.
///
/// These two words cross into JavaScript alongside the outcomes below, and the same test gates
/// them. `Left` is not a default. A page that forgets to say which button it used would get one
/// of the two, and one of them can move the user's files.
#[derive(Debug, Clone, Copy, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum DragButton {
    /// The primary button. Copy only.
    Left,
    /// The secondary button. Offers the OS menu, and can move.
    Right,
}

/// How a drag ended, in the page's own vocabulary.
///
/// These four words cross into JavaScript, where a rename on either side raises no error and
/// the page stops recognizing outcomes it is meant to report.
/// `AppStartSurfaceDeploymentTest::testTheDragOutcomeVocabularyMatchesOnBothSides` gates them.
///
/// `Canceled` carries one "l", which is the American spelling `AmericanSpellingTest` enforces
/// across the repository.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "lowercase", tag = "outcome")]
pub enum DragOutcome {
    /// The user let go over something that copied the files or linked to them. The originals
    /// are where they were, so the library still describes the world correctly.
    Dropped,
    /// The drop target moved the files, so the library's rows point at paths that no longer
    /// exist. Only a right drag reaches this, and the page reports it, because otherwise the
    /// app goes on listing files that are not there.
    Moved,
    /// The user pressed Escape or let go over nothing, and the page says nothing.
    Canceled,
    /// The drag could not be started or could not finish. The page says so.
    Failed { detail: String },
}

/// Start a real OS drag carrying `paths`.
///
/// It returns `Err` only for what can be judged before anything is dispatched, such as an
/// empty set or a path that is not absolute. Everything discovered afterwards arrives on
/// `on_event`, because by then the command has returned. The page reports both the same way.
///
/// `on_event` is required, because it is the only way back: this command returns the moment the
/// drag is dispatched, long before the user has let go of the mouse.
///
/// `button` is required too, because it decides whether the drop may move the user's files and
/// a default would pick that for them. Omitting it fails in argument deserialization, which
/// looks like the drag doing nothing. `dragChannel()` in desktop-drag.js records how that
/// symptom presents.
#[tauri::command]
pub async fn start_native_drag(
    window: tauri::WebviewWindow,
    paths: Vec<String>,
    button: DragButton,
    badge: Option<Badge>,
    internal: Option<String>,
    on_event: Channel<DragOutcome>,
) -> Result<(), String> {
    if paths.is_empty() {
        return Err("Nothing was selected to drag.".into());
    }

    // The check every desktop command shares: absolute, and spelled the way this OS spells
    // paths. The page hands over the app's own forward-slash form, and `ILCreateFromPathW`
    // returns NULL for every one of those, for `F:/x` as surely as for `//host/share/x`. See
    // `commands::native_separators`.
    let mut targets = Vec::with_capacity(paths.len());
    for path in &paths {
        targets.push(crate::commands::validated(path)?);
    }

    platform::start(window, targets, button, badge, internal, on_event).await;

    Ok(())
}

/// Straight RGBA (the canvas's form) to premultiplied BGRA (the shell's).
///
/// `CreateBitmap(…, 32, pixels)` is fed a `32bppPBGRA` buffer, which is what the drag helper
/// composites: bytes in B, G, R, A order, with the color channels already multiplied down by
/// the alpha. Getting either half wrong produces a badge with swapped red and blue and a dark
/// halo where it should be transparent rather than a crash, which is why it carries a unit
/// test.
///
/// It returns `None` when the buffer is not exactly width by height by 4, because a badge is
/// cosmetic and a wrong-sized one degrades to no badge rather than to a bad read.
#[cfg_attr(not(windows), allow(dead_code))]
fn premultiplied_bgra(badge: &Badge) -> Option<Vec<u8>> {
    let expected = (badge.width as usize)
        .checked_mul(badge.height as usize)
        .and_then(|pixels| pixels.checked_mul(4))?;

    if expected == 0 || badge.rgba.len() != expected {
        return None;
    }

    let mut out = Vec::with_capacity(expected);
    for pixel in badge.rgba.chunks_exact(4) {
        // chunks_exact yields exactly four, so these are reads rather than bounds risks.
        let (red, green, blue, alpha) = (pixel[0], pixel[1], pixel[2], pixel[3]);
        let down = |channel: u8| ((channel as u16 * alpha as u16) / 255) as u8;

        out.push(down(blue));
        out.push(down(green));
        out.push(down(red));
        out.push(alpha);
    }

    Some(out)
}

#[cfg(windows)]
mod platform {
    use super::{premultiplied_bgra, Badge, DragButton, DragOutcome};

    use std::cell::Cell;
    use std::os::windows::ffi::OsStrExt;
    use std::path::PathBuf;

    use tauri::ipc::Channel;
    use windows::core::{implement, PCWSTR};
    use windows::Win32::Foundation::{COLORREF, DRAGDROP_S_DROP, HGLOBAL, POINT, SIZE};
    use windows::Win32::Graphics::Gdi::{CreateBitmap, DeleteObject};
    use windows::Win32::System::Com::{
        CoCreateInstance, CoInitializeEx, CoUninitialize, IDataObject, CLSCTX_ALL,
        COINIT_APARTMENTTHREADED, DVASPECT_CONTENT, FORMATETC, TYMED_HGLOBAL,
    };
    use windows::Win32::System::DataExchange::RegisterClipboardFormatW;
    use windows::Win32::System::Memory::{GlobalLock, GlobalSize, GlobalUnlock};
    use windows::Win32::System::Ole::{
        DoDragDrop, IDropSource, IDropSource_Impl, OleInitialize, OleUninitialize, ReleaseStgMedium,
        DROPEFFECT, DROPEFFECT_COPY, DROPEFFECT_LINK, DROPEFFECT_MOVE,
    };
    use windows::Win32::System::SystemServices::{MK_LBUTTON, MK_RBUTTON, MODIFIERKEYS_FLAGS};
    use windows::Win32::UI::Input::KeyboardAndMouse::{
        GetAsyncKeyState, VK_LBUTTON, VK_RBUTTON,
    };
    use windows::Win32::UI::Shell::Common::ITEMIDLIST;
    use windows::Win32::UI::Shell::{
        ILCreateFromPathW, IDragSourceHelper, IShellItemArray, SHCreateShellItemArrayFromIDLists,
        BHID_DataObject, CLSID_DragDropHelper, ILFree, SHDRAGIMAGE,
    };

    /// Resolve the paths off the UI thread, then run the drag on it.
    pub async fn start(
        window: tauri::WebviewWindow,
        targets: Vec<PathBuf>,
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
        on_event: Channel<DragOutcome>,
    ) {
        let sources = targets.clone();
        let resolved = tauri::async_runtime::spawn_blocking(move || Pidls::of(&targets)).await;

        let pidls = match resolved {
            Ok(Ok(pidls)) => pidls,
            Ok(Err(detail)) => return report(&on_event, DragOutcome::Failed { detail }),
            Err(error) => {
                return report(
                    &on_event,
                    DragOutcome::Failed { detail: error.to_string() },
                )
            }
        };

        let channel = on_event.clone();
        let dispatched = window.run_on_main_thread(move || {
            // Everything inside this closure is on tao's event loop, across a C ABI frame,
            // where a panic aborts the process whatever the panic strategy says. `drag()` has
            // no panicking path, and the outcome leaves by channel.
            let outcome = drag(pidls, button, badge, internal);
            if !needs_source_check(&outcome, button) {
                return report(&channel, outcome);
            }

            // The check stats the sources, which on a dead mount blocks for the SMB timeout,
            // so it runs on a thread of its own. `Builder::spawn` returns its failure rather
            // than panicking, and then the drop is reported as the target described it.
            let fallback = (channel.clone(), outcome.clone());
            let spawned = std::thread::Builder::new()
                .name("drag-source-check".into())
                .spawn(move || {
                    let gone = sources.iter().any(|source| is_gone(source));
                    report(&channel, confirmed_by_sources(outcome, gone));
                });
            if spawned.is_err() {
                report(&fallback.0, fallback.1);
            }
        });

        if let Err(error) = dispatched {
            report(
                &on_event,
                DragOutcome::Failed { detail: error.to_string() },
            );
        }
    }

    /// A send that cannot report a failure. The page may already be gone, because the window
    /// closed mid-drag, and there is nothing better to do than let the drag end.
    fn report(channel: &Channel<DragOutcome>, outcome: DragOutcome) {
        let _ = channel.send(outcome);
    }

    /// The shell ids for the dragged files, freed on every path out.
    ///
    /// A pidl is `CoTaskMemAlloc`'d and is `ILFree`'d. The crate this replaces never freed
    /// one, so every drag leaked. Owning them in a type with a `Drop` is what makes the free
    /// impossible to forget across the six early returns below.
    struct Pidls(Vec<*mut ITEMIDLIST>);

    // The pointers are plain task-allocated memory rather than apartment-bound interface
    // pointers, so handing them from the blocking thread that made them to the main thread
    // that drags with them is sound, and that is why the pidls can be built off the UI thread.
    unsafe impl Send for Pidls {}

    impl Pidls {
        /// This is the NULL check the crate did not have. The input that ended the process
        /// is a path the shell cannot resolve: a verbatim `\\?\UNC\…` spelling, a file
        /// deleted since the page rendered it, or a mount that has gone away. It costs a
        /// sentence in a toast.
        ///
        /// COM is initialized on this thread and torn down again, the way `open_with` does it.
        /// `ILCreateFromPathW` parses through the shell namespace, which may create COM objects
        /// of its own, and a blocking-pool thread has no apartment. The pidls outlive that
        /// apartment safely, because they are memory from the process-wide task allocator
        /// rather than interfaces.
        fn of(targets: &[PathBuf]) -> Result<Self, String> {
            let mut pidls = Self(Vec::with_capacity(targets.len()));

            unsafe {
                let com = CoInitializeEx(None, COINIT_APARTMENTTHREADED);
                if com.is_err() {
                    return Err("Windows could not start COM for the drag.".into());
                }

                for target in targets {
                    let wide: Vec<u16> = target
                        .as_os_str()
                        .encode_wide()
                        .chain(std::iter::once(0))
                        .collect();
                    let pidl = ILCreateFromPathW(PCWSTR::from_raw(wide.as_ptr()));

                    if pidl.is_null() {
                        CoUninitialize();

                        return Err(format!(
                            "Windows could not find {} to drag it.",
                            target.display()
                        ));
                    }

                    pidls.0.push(pidl);
                }

                CoUninitialize();
            }

            Ok(pidls)
        }

        fn as_list(&self) -> Vec<*const ITEMIDLIST> {
            self.0.iter().map(|pidl| *pidl as *const ITEMIDLIST).collect()
        }
    }

    impl Drop for Pidls {
        fn drop(&mut self) {
            for pidl in &self.0 {
                unsafe { ILFree(Some(*pidl as *const ITEMIDLIST)) };
            }
        }
    }

    /// What the drop target is allowed to do with the files.
    ///
    /// The drop target decides what a drop means, and a source says only what is permitted.
    /// There is no moment between the user letting go and Explorer acting in which the app
    /// could ask them anything, which is why the outbound drag has no Move or Copy popover
    /// while the inbound drop does. Inbound, this app owns the destination and nothing is
    /// written until the import task runs.
    ///
    /// The question is only which effects to offer, and the two answers differ in kind.
    ///
    /// - Left offers copy alone. Offering move as well makes Explorer take it as the default
    ///   for a drop within the same volume, so an ordinary drag of a library file into a
    ///   scratch folder relocates it, with no menu and no confirmation, leaving a `media_files`
    ///   row pointing at nothing.
    /// - Right offers copy, move and link. Windows answers a secondary-button drop with its own
    ///   Copy here, Move here, Create shortcuts here and Cancel menu, and that menu lists the
    ///   effects named here. Offering copy alone degrades the gesture to an ordinary copy with
    ///   no menu. Nothing happens until the user picks, so the choice is explicit rather than a
    ///   default.
    ///
    /// It is `pub(super)` so that the file's single test module can reach it. That module is
    /// the file's only `#[cfg(test)]`, because `AppStartSurfaceDeploymentTest::codeOnly()` cuts
    /// a Rust file at the first one to keep gates off the file's own test assertions. A second
    /// test module nested here would hide everything below it from every gate that reads this
    /// file, including the no-panic one.
    pub(super) fn allowed_effects(button: DragButton) -> DROPEFFECT {
        match button {
            DragButton::Left => DROPEFFECT_COPY,
            DragButton::Right => DROPEFFECT_COPY | DROPEFFECT_MOVE | DROPEFFECT_LINK,
        }
    }

    /// Holds this thread's OLE apartment for the length of one drag, and gives it back.
    ///
    /// Every successful `OleInitialize` owes an `OleUninitialize`, including the `S_FALSE`
    /// one. It is reference-counted per thread, so the call tao already made on the event loop
    /// means this one returns S_FALSE, which is a success and a count that has to come back
    /// down. Without the guard the counter climbed by one on every drag for the life of the
    /// process. Nothing breaks at a particular number, which is why an unbalanced initialize
    /// survives review, so the guard makes the release impossible to forget across the six
    /// early returns below.
    ///
    /// It is constructed only on success, so a failed initialize never uninitializes another
    /// caller's apartment.
    struct Ole;

    impl Ole {
        fn hold() -> Result<Self, String> {
            unsafe { OleInitialize(None) }
                .map_err(|error| format!("Windows could not start OLE for the drag ({error})."))?;

            Ok(Self)
        }
    }

    impl Drop for Ole {
        fn drop(&mut self) {
            unsafe { OleUninitialize() };
        }
    }

    /// The drag itself. It runs on the main thread and returns rather than panicking.
    fn drag(
        pidls: Pidls,
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
    ) -> DragOutcome {
        // OleInitialize rather than CoInitialize, because OLE drag and drop requires it. It
        // is held for the whole function and released however the function leaves, in `Ole`.
        let _ole = match Ole::hold() {
            Ok(ole) => ole,
            Err(detail) => return DragOutcome::Failed { detail },
        };

        unsafe {
            // This asks whether the gesture is still happening. Resolving the paths takes a
            // moment, and on a slow mount it takes many. `DoDragDrop` started after the user
            // has let go asks the drop source to continue, sees no button held and reports a
            // drop, so the files land wherever the cursor is sitting. A drag nobody is
            // performing is a canceled drag, and it says so.
            //
            // It asks about either button rather than the one the page named. Windows lets the
            // user swap the primary and secondary buttons, and the DOM reports the logical
            // button while these VK constants name physical ones, so `DragButton::Right` does
            // not reliably mean VK_RBUTTON on such a machine. Whether any mouse button is still
            // down is the question this guard asks, and the swap cannot affect it.
            // `DropSource` settles which button owns the drag the same way, in its latch.
            let held = GetAsyncKeyState(VK_LBUTTON.0 as i32) as u16 & 0x8000 != 0
                || GetAsyncKeyState(VK_RBUTTON.0 as i32) as u16 & 0x8000 != 0;
            if !held {
                return DragOutcome::Canceled;
            }

            let list = pidls.as_list();
            let array: IShellItemArray = match SHCreateShellItemArrayFromIDLists(&list) {
                Ok(array) => array,
                Err(error) => {
                    return DragOutcome::Failed {
                        detail: format!("Windows would not accept these files ({error})."),
                    }
                }
            };

            let data: IDataObject = match array.BindToHandler(None, &BHID_DataObject) {
                Ok(data) => data,
                Err(error) => {
                    return DragOutcome::Failed {
                        detail: format!("Windows would not prepare these files ({error})."),
                    }
                }
            };

            // It is best effort, because a drag with no picture still moves files and nothing
            // below may turn into a failed gesture.
            if let Some(badge) = badge {
                attach_badge(&data, &badge);
            }

            // The mark says these are this app's own rows. Explorer and every other program
            // ignore an unknown format, and this app's drop target reads it and offers move or
            // copy rather than an import. It is best effort for the reason the badge is: an
            // unmarked drag still drops onto Explorer, and the worst case is that dropping it
            // back into this app's window reads as importing foreign files.
            if let Some(payload) = internal.as_deref() {
                crate::internal_drag::attach(&data, payload);
            }

            let source: IDropSource = DropSource { holding: Cell::new(0) }.into();
            let mut effect = DROPEFFECT::default();

            let result = DoDragDrop(&data, &source, allowed_effects(button), &mut effect);

            outcome_of(
                result,
                effect,
                performed_effect(&data, PERFORMED_DROP_EFFECT),
                performed_effect(&data, LOGICAL_PERFORMED_DROP_EFFECT),
            )
        }
    }

    /// What the drop turned out to be, from what the drop target reported.
    ///
    /// Explorer reports a move in the data object rather than through `DoDragDrop`. Measured on
    /// Windows 11 2026-11-08, Move here returned `DROPEFFECT_NONE` from `DoDragDrop` and wrote
    /// `DROPEFFECT_MOVE` into both performed formats, on the same volume and across volumes,
    /// with the originals already gone when it returned. A copy reported `DROPEFFECT_COPY` in
    /// all three. So any of the three saying move is a move, and none of them is a copy or a
    /// link that left the originals in place.
    ///
    /// It is a separate function because the alternative cannot be tested. Inline, the decision
    /// sits downstream of `DoDragDrop`, which captures the mouse and pumps its own message
    /// loop, and nothing in a test reaches past it, so a mutation putting `Moved` on the wrong
    /// branch or deleting it would be caught by nothing. It is `pub(super)` for the reason
    /// `allowed_effects` is.
    pub(super) fn outcome_of(
        result: windows::core::HRESULT,
        effect: DROPEFFECT,
        performed: Option<DROPEFFECT>,
        logical: Option<DROPEFFECT>,
    ) -> DragOutcome {
        if result != DRAGDROP_S_DROP {
            return DragOutcome::Canceled;
        }

        let reported = effect | performed.unwrap_or_default() | logical.unwrap_or_default();
        if reported & DROPEFFECT_MOVE != DROPEFFECT::default() {
            DragOutcome::Moved
        } else {
            DragOutcome::Dropped
        }
    }

    /// Whether a drop that reported no move still has to be checked against the disk.
    ///
    /// Only a right drag offers move, so only a right drag can have moved anything. A drop
    /// target that moved the files and wrote neither performed format still left the sources
    /// gone, and the disk is the only witness left.
    pub(super) fn needs_source_check(outcome: &DragOutcome, button: DragButton) -> bool {
        button == DragButton::Right && *outcome == DragOutcome::Dropped
    }

    /// The outcome once the disk has been asked whether a source is gone.
    pub(super) fn confirmed_by_sources(outcome: DragOutcome, any_source_gone: bool) -> DragOutcome {
        if outcome == DragOutcome::Dropped && any_source_gone {
            DragOutcome::Moved
        } else {
            outcome
        }
    }

    /// True only when the file system says the path does not exist.
    ///
    /// Any other error, such as a share that stopped answering or a denied stat, proves nothing
    /// about a move, and reading it as gone would tell the user their files moved when they did
    /// not.
    fn is_gone(path: &std::path::Path) -> bool {
        matches!(
            std::fs::symlink_metadata(path),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound
        )
    }

    /// The registered name of the format a drop target writes the effect it carried out into.
    const PERFORMED_DROP_EFFECT: &str = "Performed DropEffect";

    /// The registered name of the format holding what the drop meant to the user.
    const LOGICAL_PERFORMED_DROP_EFFECT: &str = "Logical Performed DropEffect";

    /// Reads a drop effect a drop target wrote into the data object, or `None` when it wrote none.
    ///
    /// The medium's tag is checked before its union is read, as in `internal_drag::read`,
    /// because a format name in the process-wide table can be answered by anything.
    fn performed_effect(data: &IDataObject, name: &str) -> Option<DROPEFFECT> {
        let wide: Vec<u16> = std::ffi::OsStr::new(name)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect();
        let id = unsafe { RegisterClipboardFormatW(PCWSTR::from_raw(wide.as_ptr())) } as u16;
        if id == 0 {
            return None;
        }

        let wanted = FORMATETC {
            cfFormat: id,
            ptd: std::ptr::null_mut(),
            dwAspect: DVASPECT_CONTENT.0,
            lindex: -1,
            tymed: TYMED_HGLOBAL.0 as u32,
        };

        unsafe {
            let mut medium = data.GetData(&wanted).ok()?;
            if medium.tymed != TYMED_HGLOBAL.0 as u32 {
                ReleaseStgMedium(&mut medium);

                return None;
            }

            let handle = HGLOBAL(medium.u.hGlobal.0);
            let mut value = None;
            if GlobalSize(handle) >= std::mem::size_of::<u32>() {
                let locked = GlobalLock(handle);
                if !locked.is_null() {
                    value = Some(DROPEFFECT(std::ptr::read_unaligned(locked as *const u32)));
                    let _ = GlobalUnlock(handle);
                }
            }
            ReleaseStgMedium(&mut medium);

            value
        }
    }


    /// Put the page's badge under the cursor.
    ///
    /// On success the shell takes ownership of the bitmap. On failure it does not, and the
    /// handle goes back, or the GDI object leaks for the life of the process.
    fn attach_badge(data: &IDataObject, badge: &Badge) {
        let Some(pixels) = premultiplied_bgra(badge) else {
            return;
        };

        unsafe {
            let bitmap = CreateBitmap(
                badge.width as i32,
                badge.height as i32,
                1,
                32,
                Some(pixels.as_ptr() as *const core::ffi::c_void),
            );
            if bitmap.is_invalid() {
                return;
            }

            let image = SHDRAGIMAGE {
                sizeDragImage: SIZE {
                    cx: badge.width as i32,
                    cy: badge.height as i32,
                },
                ptOffset: POINT { x: 0, y: 0 },
                hbmpDragImage: bitmap,
                crColorKey: COLORREF(0),
            };

            let helper: Result<IDragSourceHelper, _> =
                CoCreateInstance(&CLSID_DragDropHelper, None, CLSCTX_ALL);

            let taken = match helper {
                Ok(helper) => helper.InitializeFromBitmap(&image, data).is_ok(),
                Err(_) => false,
            };

            if !taken {
                let _ = DeleteObject(bitmap.into());
            }
        }
    }

    /// What the OS asks, moment by moment, while the user is dragging.
    ///
    /// Escape cancels, letting go drops, and the cursor stays the system's.
    ///
    /// Which button letting go means is latched rather than assumed. Watching `MK_LBUTTON` is
    /// right while every drag is a left drag and becomes a trap once a right drag exists.
    /// Hard-coding `MK_RBUTTON` for one and `MK_LBUTTON` for the other looks equivalent and is
    /// not, because Windows lets the user swap the primary and secondary buttons. The DOM
    /// reports the logical button, so `event.button === 2` is whichever button is secondary for
    /// that user, and on a swapped machine the page's right is the physical left one. The
    /// constant then names a button that is not held, which reads as released, returns
    /// DRAGDROP_S_DROP on the first ask, and drops the files as the drag begins.
    ///
    /// Latching the buttons that are down on the first call asks whether the user is still
    /// holding whatever they started with, and never has to know which physical button it was.
    #[implement(IDropSource)]
    struct DropSource {
        /// The buttons held when the drag began. It is a `Cell`, because ole32 owns this
        /// object and calls it through the vtable with `&self`. It is single-threaded, on the
        /// one thread that owns the window.
        holding: Cell<u32>,
    }

    #[allow(non_snake_case)]
    impl IDropSource_Impl for DropSource_Impl {
        fn QueryContinueDrag(
            &self,
            escape_pressed: windows::core::BOOL,
            keys: MODIFIERKEYS_FLAGS,
        ) -> windows::core::HRESULT {
            if escape_pressed.as_bool() {
                return windows::Win32::Foundation::DRAGDROP_S_CANCEL;
            }

            let buttons = keys.0 & (MK_LBUTTON.0 | MK_RBUTTON.0);

            if self.holding.get() == 0 {
                // Nothing held on the first ask means the user let go while the paths were
                // still being resolved, which is the race the GetAsyncKeyState pre-flight
                // covers. It is caught here as well, because a slow mount can lose that race
                // by more than one call. Latching zero and falling through would drop the
                // files under whatever the cursor is sitting on.
                if buttons == 0 {
                    return windows::Win32::Foundation::DRAGDROP_S_CANCEL;
                }

                self.holding.set(buttons);
            }

            if buttons & self.holding.get() == 0 {
                return DRAGDROP_S_DROP;
            }

            windows::core::HRESULT(0)
        }

        fn GiveFeedback(&self, _effect: DROPEFFECT) -> windows::core::HRESULT {
            windows::Win32::Foundation::DRAGDROP_S_USEDEFAULTCURSORS
        }
    }

}

#[cfg(target_os = "linux")]
mod platform {
    use super::{Badge, DragButton, DragOutcome};

    use std::cell::Cell;
    use std::path::PathBuf;
    use std::rc::Rc;

    use gtk::prelude::*;
    use gtk::{gdk, gdk_pixbuf, glib};
    use tauri::ipc::Channel;

    /// The info number GTK hands `drag-data-get` for `text/uri-list`.
    const URI_INFO: u32 = 1;

    /// Check the files off the UI thread, then run the drag on it.
    pub async fn start(
        window: tauri::WebviewWindow,
        targets: Vec<PathBuf>,
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
        on_event: Channel<DragOutcome>,
    ) {
        let resolved = tauri::async_runtime::spawn_blocking(move || file_uris(&targets)).await;

        let uris = match resolved {
            Ok(Ok(uris)) => uris,
            Ok(Err(detail)) => return report(&on_event, DragOutcome::Failed { detail }),
            Err(error) => {
                return report(&on_event, DragOutcome::Failed { detail: error.to_string() })
            }
        };

        let channel = on_event.clone();
        let owner = window.clone();
        let dispatched = window.run_on_main_thread(move || {
            // This closure is on tao's event loop, where a panic aborts the process. `drag()`
            // has no panicking path.
            if let Err(detail) = drag(&owner, uris, button, badge, internal, channel.clone()) {
                report(&channel, DragOutcome::Failed { detail });
            }
        });

        if let Err(error) = dispatched {
            report(&on_event, DragOutcome::Failed { detail: error.to_string() });
        }
    }

    /// A send that cannot report a failure, for the reason the Windows arm gives.
    fn report(channel: &Channel<DragOutcome>, outcome: DragOutcome) {
        let _ = channel.send(outcome);
    }

    /// Each path as a `file://` URI, or a sentence naming the first one this account cannot
    /// read.
    ///
    /// A file manager that cannot read a file says so only after the drop, so the window names
    /// the path and the permission first. Opening it is the only honest test. Mode bits say
    /// nothing about an ACL or a mount option. It runs off the UI thread, because a dead mount
    /// blocks here for its timeout.
    ///
    /// GLib encodes the URI, so a space, a `#` or a non-UTF-8 name reaches the target as the
    /// same file.
    fn file_uris(targets: &[PathBuf]) -> Result<Vec<String>, String> {
        let mut uris = Vec::with_capacity(targets.len());

        for target in targets {
            if let Err(error) = std::fs::File::open(target) {
                return Err(unreadable(target, &error));
            }

            match glib::filename_to_uri(target, None) {
                Ok(uri) => uris.push(uri.to_string()),
                Err(error) => {
                    return Err(format!("{} could not be dragged ({error}).", target.display()))
                }
            }
        }

        Ok(uris)
    }

    /// The sentence for a path this account could not open.
    fn unreadable(target: &std::path::Path, error: &std::io::Error) -> String {
        if error.kind() == std::io::ErrorKind::PermissionDenied {
            return format!("Your account needs read permission on {} to drag it.", target.display());
        }

        format!("{} could not be dragged ({error}).", target.display())
    }

    /// What the drop target is allowed to do with the files.
    ///
    /// It is the Windows rule. A left drag offers copy alone, so a drop can never relocate a
    /// library file without being asked. Only a right drag can offer move, and the page does
    /// not start one here, because WebKitGTK raises the context menu on the press.
    pub(super) fn allowed_actions(button: DragButton) -> gdk::DragAction {
        match button {
            DragButton::Left => gdk::DragAction::COPY,
            DragButton::Right => gdk::DragAction::COPY | gdk::DragAction::MOVE | gdk::DragAction::LINK,
        }
    }

    /// The button number GTK waits to see released.
    ///
    /// There is no latch here, unlike the Windows `DropSource`. A swapped mouse is swapped
    /// before GTK sees it, so button 1 is the primary button for GTK and for the DOM alike.
    fn button_number(button: DragButton) -> i32 {
        match button {
            DragButton::Left => 1,
            DragButton::Right => 3,
        }
    }

    /// Whether the gesture is still happening.
    ///
    /// Checking the files takes a moment, and on a slow mount it takes many. GTK started after
    /// the user has let go waits for a release that has already happened, holding the pointer
    /// grab until Escape, so a drag nobody is performing is a canceled drag. Not being able to
    /// tell reads the same way.
    fn a_button_is_held(source: &gtk::ApplicationWindow) -> bool {
        let Some(surface) = WidgetExt::window(source) else {
            return false;
        };
        let Some(pointer) = WidgetExt::display(source).default_seat().and_then(|seat| seat.pointer()) else {
            return false;
        };

        let (_, _, _, held) = surface.device_position(&pointer);

        held.intersects(
            gdk::ModifierType::BUTTON1_MASK
                | gdk::ModifierType::BUTTON2_MASK
                | gdk::ModifierType::BUTTON3_MASK,
        )
    }

    /// The drag itself. It runs on the main thread and returns rather than panicking.
    ///
    /// The window is the source rather than the web view. WebKit's own `drag-data-get` and
    /// `drag-end` handlers expect a drag WebKit started. GTK owns the gesture from here, so the
    /// outcome leaves by channel from `drag-end`.
    fn drag(
        window: &tauri::WebviewWindow,
        uris: Vec<String>,
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
        channel: Channel<DragOutcome>,
    ) -> Result<(), String> {
        let source = window
            .gtk_window()
            .map_err(|error| format!("The window could not start the drag ({error})."))?;

        if !a_button_is_held(&source) {
            report(&channel, DragOutcome::Canceled);

            return Ok(());
        }

        // Named rather than `add_uri_targets()`, which also offers GTK's two file-transfer portal
        // types. Dolphin prefers those, and the portal answers "Invalid transfer" for a folder.
        let targets = gtk::TargetList::new(&[]);
        targets.add(&gdk::Atom::intern("text/uri-list"), 0, URI_INFO);
        // Best effort, for the reason the Windows arm attaches it that way. An unmarked drag
        // still drops onto a file manager.
        if internal.is_some() {
            crate::internal_drag::offer(&targets);
        }

        let supplied = source.connect_drag_data_get(move |_, _, data, info, _| {
            if info == URI_INFO {
                let list: Vec<&str> = uris.iter().map(String::as_str).collect();
                data.set_uris(&list);
            } else if let Some(payload) = internal.as_deref() {
                crate::internal_drag::attach(data, payload);
            }
        });

        // Set by `drag-failed`, which GTK emits before `drag-end`, and read there.
        let failure: Rc<Cell<Option<gtk::DragResult>>> = Rc::new(Cell::new(None));

        let noted = failure.clone();
        let failed = source.connect_drag_failed(move |_, _, result| {
            noted.set(Some(result));

            // Stop skips the animation that slides the icon back to where the drag began.
            glib::Propagation::Stop
        });

        // Each drag connects its own three handlers, so each has to go when it ends. They are
        // in a `Cell` because `drag-end` removes them from inside its own handler, and a `Cell`
        // has no borrow that could panic.
        let handlers: Rc<Cell<Vec<glib::SignalHandlerId>>> = Rc::new(Cell::new(vec![supplied, failed]));

        let finished = handlers.clone();
        let ended = source.connect_drag_end(move |widget, context| {
            report(&channel, outcome_of(failure.take(), context.selected_action()));

            for handler in finished.take() {
                widget.disconnect(handler);
            }
        });

        let mut connected = handlers.take();
        connected.push(ended);
        handlers.set(connected);

        let started = source.drag_begin_with_coordinates(
            &targets,
            allowed_actions(button),
            button_number(button),
            None,
            -1,
            -1,
        );

        let Some(context) = started else {
            for handler in handlers.take() {
                source.disconnect(handler);
            }

            return Err("GTK could not start the drag.".into());
        };

        // Decoration, so a badge that cannot be built leaves the default icon.
        if let Some(icon) = badge.as_ref().and_then(badge_pixbuf) {
            context.drag_set_icon_pixbuf(&icon, 0, 0);
        }

        Ok(())
    }

    /// What the drop turned out to be, from what GTK reported.
    ///
    /// A failed drag says why, and all but one of the reasons are a gesture that went nowhere.
    /// A completed drag reads the action the target settled on. It is a separate function
    /// because nothing in a test reaches past a real pointer drag.
    pub(super) fn outcome_of(failure: Option<gtk::DragResult>, action: gdk::DragAction) -> DragOutcome {
        match failure {
            Some(gtk::DragResult::Error) => DragOutcome::Failed {
                detail: "The drag ended with an error.".into(),
            },
            Some(_) => DragOutcome::Canceled,
            None if action.contains(gdk::DragAction::MOVE) => DragOutcome::Moved,
            None => DragOutcome::Dropped,
        }
    }

    /// The page's badge as a pixbuf. Straight RGBA is the pixbuf's own form.
    fn badge_pixbuf(badge: &Badge) -> Option<gdk_pixbuf::Pixbuf> {
        let expected = (badge.width as usize)
            .checked_mul(badge.height as usize)?
            .checked_mul(4)?;
        if expected == 0 || badge.rgba.len() != expected {
            return None;
        }

        let width = i32::try_from(badge.width).ok()?;
        let height = i32::try_from(badge.height).ok()?;

        Some(gdk_pixbuf::Pixbuf::from_bytes(
            &glib::Bytes::from(&badge.rgba),
            gdk_pixbuf::Colorspace::Rgb,
            true,
            8,
            width,
            height,
            width.checked_mul(4)?,
        ))
    }
}

#[cfg(target_os = "macos")]
mod platform {
    use super::{Badge, DragButton, DragOutcome};

    use std::path::PathBuf;

    use objc2_app_kit::NSDragOperation;
    use tauri::ipc::Channel;

    use crate::appkit::DragEnd;

    /// Check the files off the UI thread, then run the drag on it.
    pub async fn start(
        window: tauri::WebviewWindow,
        targets: Vec<PathBuf>,
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
        on_event: Channel<DragOutcome>,
    ) {
        let checked = tauri::async_runtime::spawn_blocking(move || readable(&targets).map(|()| targets)).await;
        let targets = match checked {
            Ok(Ok(targets)) => targets,
            Ok(Err(detail)) => return report(&on_event, DragOutcome::Failed { detail }),
            Err(error) => return report(&on_event, DragOutcome::Failed { detail: error.to_string() }),
        };

        let channel = on_event.clone();
        let owner = window.clone();
        let dispatched = window.run_on_main_thread(move || {
            // This closure is on the event loop, where a panic aborts the process. Nothing
            // here panics.
            if let Err(detail) = drag(&owner, &targets, button, badge, internal, channel.clone()) {
                report(&channel, DragOutcome::Failed { detail });
            }
        });

        if let Err(error) = dispatched {
            report(&on_event, DragOutcome::Failed { detail: error.to_string() });
        }
    }

    fn report(channel: &Channel<DragOutcome>, outcome: DragOutcome) {
        let _ = channel.send(outcome);
    }

    /// A file this account cannot open is named before the drop, as on Linux. A file on another
    /// disk that macOS has not let Tabularr read fails here too.
    fn readable(targets: &[PathBuf]) -> Result<(), String> {
        for target in targets {
            if let Err(error) = std::fs::File::open(target) {
                if error.kind() == std::io::ErrorKind::PermissionDenied {
                    return Err(format!("Your account needs read permission on {} to drag it.", target.display()));
                }

                return Err(format!("{} could not be dragged ({error}).", target.display()));
            }
        }

        Ok(())
    }

    fn drag(
        window: &tauri::WebviewWindow,
        targets: &[PathBuf],
        button: DragButton,
        badge: Option<Badge>,
        internal: Option<String>,
        channel: Channel<DragOutcome>,
    ) -> Result<(), String> {
        // A drag started after the button came up would follow the pointer with nothing held.
        if !crate::appkit::primary_button_is_held() {
            report(&channel, DragOutcome::Canceled);

            return Ok(());
        }

        let ns_window = crate::appkit::ns_window(window)?;
        let ended = Box::new(move |end: DragEnd| report(&channel, outcome_of(end)));

        crate::appkit::start_drag(
            &ns_window,
            targets,
            allowed_operations(button),
            badge.as_ref().map(|badge| (badge.width, badge.height, badge.rgba.as_slice())),
            internal.as_deref(),
            ended,
        )
    }

    /// The Windows rule. A left drag offers copy alone, so Finder never moves a library file
    /// it was not asked to. The page starts no secondary-button drag on macOS, where the press
    /// raises the context menu, and the right arm keeps the Windows offer for completeness.
    pub(super) fn allowed_operations(button: DragButton) -> NSDragOperation {
        match button {
            DragButton::Left => NSDragOperation::Copy,
            DragButton::Right => NSDragOperation::Copy | NSDragOperation::Move | NSDragOperation::Link,
        }
    }

    pub(super) fn outcome_of(end: DragEnd) -> DragOutcome {
        match end {
            DragEnd::Canceled => DragOutcome::Canceled,
            DragEnd::Copied => DragOutcome::Dropped,
            DragEnd::Moved => DragOutcome::Moved,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn badge(width: u32, height: u32, rgba: Vec<u8>) -> Badge {
        Badge { width, height, rgba }
    }

    /// Red and blue swap places, and the color channels come down by the alpha. Getting either
    /// half wrong shows as a blue badge with a dark halo rather than as an error.
    #[test]
    fn the_badge_becomes_premultiplied_bgra() {
        // One opaque red pixel and one half-transparent white one.
        let pixels = premultiplied_bgra(&badge(2, 1, vec![255, 0, 0, 255, 255, 255, 255, 128]))
            .expect("a correctly sized badge converts");

        assert_eq!(&pixels[0..4], &[0, 0, 255, 255], "opaque red, B G R A");
        // 255 * 128 / 255 is 128 on every color channel, and alpha is carried through.
        assert_eq!(&pixels[4..8], &[128, 128, 128, 128], "half-transparent white");
    }

    /// A badge is decoration. A buffer that does not match its own dimensions degrades to no
    /// badge rather than to a bad read, because this is data the page computed, in a file whose
    /// one law is that it cannot panic.
    #[test]
    fn a_badge_that_does_not_match_its_dimensions_is_simply_dropped() {
        assert!(premultiplied_bgra(&badge(2, 2, vec![0; 4])).is_none(), "too small");
        assert!(premultiplied_bgra(&badge(1, 1, vec![0; 64])).is_none(), "too large");
        assert!(premultiplied_bgra(&badge(0, 0, Vec::new())).is_none(), "empty");
        assert!(
            premultiplied_bgra(&badge(u32::MAX, u32::MAX, vec![0; 4])).is_none(),
            "dimensions that overflow must not wrap into a plausible size",
        );
    }

    /// These four words are the contract with desktop-drag.js. serde spells them from the
    /// enum, so a rename here raises no error on either side.
    #[test]
    fn the_outcomes_serialize_in_the_vocabulary_the_page_reads() {
        let dropped = serde_json::to_string(&DragOutcome::Dropped).expect("serializes");
        assert_eq!(dropped, r#"{"outcome":"dropped"}"#);

        let moved = serde_json::to_string(&DragOutcome::Moved).expect("serializes");
        assert_eq!(moved, r#"{"outcome":"moved"}"#);

        let canceled = serde_json::to_string(&DragOutcome::Canceled).expect("serializes");
        assert_eq!(canceled, r#"{"outcome":"canceled"}"#);

        let failed = serde_json::to_string(&DragOutcome::Failed {
            detail: "no such file".into(),
        })
        .expect("serializes");
        assert_eq!(failed, r#"{"outcome":"failed","detail":"no such file"}"#);
    }

    /// The other half of the same contract. The page sends these, and a spelling Tauri cannot
    /// deserialize fails the command before any drag code runs, leaving a gesture that does
    /// nothing, with nothing on screen and nothing logged.
    #[test]
    fn the_button_is_read_in_the_vocabulary_the_page_writes() {
        let left: DragButton = serde_json::from_str(r#""left""#).expect("deserializes");
        assert_eq!(left, DragButton::Left);

        let right: DragButton = serde_json::from_str(r#""right""#).expect("deserializes");
        assert_eq!(right, DragButton::Right);
    }

    /// There is no default. A `#[serde(default)]` here answers the page's silence with a
    /// guess, whichever variant it names, and one of the two guesses lets a drop move the
    /// user's files. Failing to deserialize is the correct outcome.
    #[test]
    fn a_missing_or_unknown_button_is_refused_rather_than_guessed() {
        assert!(serde_json::from_str::<DragButton>("null").is_err(), "absent");
        assert!(serde_json::from_str::<DragButton>(r#""""#).is_err(), "empty");
        assert!(serde_json::from_str::<DragButton>(r#""Right""#).is_err(), "case matters");
        assert!(serde_json::from_str::<DragButton>(r#""middle""#).is_err(), "unknown");
    }

    /// The safety property of the whole file, in one assertion. An ordinary drag never offers
    /// move. Explorer takes it as the default within a volume, so a library file dragged to a
    /// scratch folder is relocated with no menu and no confirmation, leaving a `media_files`
    /// row pointing at nothing. If this test has to be changed, the fix is somewhere else.
    #[cfg(windows)]
    #[test]
    fn an_ordinary_drag_cannot_move_the_users_files() {
        use windows::Win32::System::Ole::{DROPEFFECT, DROPEFFECT_COPY, DROPEFFECT_MOVE};

        let left = platform::allowed_effects(DragButton::Left);

        assert_eq!(left, DROPEFFECT_COPY, "a left drag offers copy and nothing else");
        assert_eq!(
            left & DROPEFFECT_MOVE,
            DROPEFFECT::default(),
            "a left drop that reported MOVE would delete the original",
        );
    }

    /// The macOS arm of the same safety property.
    #[cfg(target_os = "macos")]
    #[test]
    fn an_ordinary_mac_drag_cannot_move_the_users_files() {
        use objc2_app_kit::NSDragOperation;

        assert_eq!(platform::allowed_operations(DragButton::Left), NSDragOperation::Copy);
        assert_eq!(
            platform::outcome_of(crate::appkit::DragEnd::Moved),
            DragOutcome::Moved,
            "a move that Finder reports is told to the page",
        );
    }

    /// The Linux arm of the same safety property.
    #[cfg(target_os = "linux")]
    #[test]
    fn an_ordinary_linux_drag_cannot_move_the_users_files() {
        use gtk::gdk::DragAction;

        assert_eq!(platform::allowed_actions(DragButton::Left), DragAction::COPY);
        assert!(platform::allowed_actions(DragButton::Right).contains(DragAction::MOVE));
    }

    /// A drop that settled on move is the one outcome that leaves the library stale. Every
    /// failure but an error is a gesture that went nowhere.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_linux_drag_ends_in_the_outcome_gtk_reported() {
        use gtk::gdk::DragAction;
        use gtk::DragResult;
        use platform::outcome_of;

        assert_eq!(outcome_of(None, DragAction::MOVE), DragOutcome::Moved);
        assert_eq!(outcome_of(None, DragAction::COPY), DragOutcome::Dropped);
        assert_eq!(outcome_of(None, DragAction::empty()), DragOutcome::Dropped);
        assert_eq!(outcome_of(Some(DragResult::NoTarget), DragAction::MOVE), DragOutcome::Canceled);
        assert_eq!(outcome_of(Some(DragResult::UserCancelled), DragAction::COPY), DragOutcome::Canceled);
        assert!(matches!(
            outcome_of(Some(DragResult::Error), DragAction::COPY),
            DragOutcome::Failed { .. },
        ));
    }

    /// Whether the user is told their library went stale comes down to this one read. The drop
    /// has already happened, and a move that is not noticed here leaves the app listing files
    /// at paths they are no longer at.
    #[cfg(windows)]
    #[test]
    fn a_move_is_told_apart_from_a_copy_by_what_the_target_reported() {
        use windows::Win32::Foundation::{DRAGDROP_S_CANCEL, DRAGDROP_S_DROP};
        use windows::Win32::System::Ole::{
            DROPEFFECT, DROPEFFECT_COPY, DROPEFFECT_LINK, DROPEFFECT_MOVE,
        };
        use platform::outcome_of;

        let none = DROPEFFECT::default();

        assert_eq!(
            outcome_of(DRAGDROP_S_DROP, DROPEFFECT_MOVE, None, None),
            DragOutcome::Moved,
            "the originals are gone and the page has to say so",
        );

        for quiet in [DROPEFFECT_COPY, DROPEFFECT_LINK, none] {
            assert_eq!(
                outcome_of(DRAGDROP_S_DROP, quiet, Some(quiet), Some(quiet)),
                DragOutcome::Dropped,
                "nothing was relocated, so a notice here would be noise on the common gesture",
            );
            assert_eq!(outcome_of(DRAGDROP_S_DROP, quiet, None, None), DragOutcome::Dropped);
        }

        // A drag nobody completed reports neither, whatever is left in the out-parameter,
        // because an effect from a target the cursor passed over is not a move.
        assert_eq!(
            outcome_of(DRAGDROP_S_CANCEL, DROPEFFECT_MOVE, Some(DROPEFFECT_MOVE), None),
            DragOutcome::Canceled,
        );
    }

    /// Explorer's Move here, as measured on the hand-test clone: `DoDragDrop` hands back no
    /// effect at all and the move is written into the data object. Reading the out-parameter
    /// alone called this a copy, and the user was never told to run Scan & Update.
    #[cfg(windows)]
    #[test]
    fn explorers_move_here_is_a_move_though_dodragdrop_reports_no_effect() {
        use windows::Win32::Foundation::DRAGDROP_S_DROP;
        use windows::Win32::System::Ole::{DROPEFFECT, DROPEFFECT_LINK, DROPEFFECT_MOVE};
        use platform::outcome_of;

        let none = DROPEFFECT::default();

        assert_eq!(
            outcome_of(DRAGDROP_S_DROP, none, Some(DROPEFFECT_MOVE), Some(DROPEFFECT_MOVE)),
            DragOutcome::Moved,
        );
        assert_eq!(outcome_of(DRAGDROP_S_DROP, none, None, Some(DROPEFFECT_MOVE)), DragOutcome::Moved);
        assert_eq!(outcome_of(DRAGDROP_S_DROP, none, Some(DROPEFFECT_MOVE), None), DragOutcome::Moved);
        assert_eq!(
            outcome_of(DRAGDROP_S_DROP, none, None, Some(DROPEFFECT_MOVE | DROPEFFECT_LINK)),
            DragOutcome::Moved,
            "a target may OR other effects in beside the move",
        );
    }

    /// The disk decides a right drop the target described as no move. A left drag offers copy
    /// alone, so its sources are never checked, and a cancel or a failure is never upgraded.
    #[cfg(windows)]
    #[test]
    fn a_right_drop_that_reported_no_move_is_checked_against_the_disk() {
        use platform::{confirmed_by_sources, needs_source_check};

        assert!(needs_source_check(&DragOutcome::Dropped, DragButton::Right));
        assert!(!needs_source_check(&DragOutcome::Dropped, DragButton::Left));
        assert!(!needs_source_check(&DragOutcome::Moved, DragButton::Right), "already known");
        assert!(!needs_source_check(&DragOutcome::Canceled, DragButton::Right));

        assert_eq!(confirmed_by_sources(DragOutcome::Dropped, true), DragOutcome::Moved);
        assert_eq!(confirmed_by_sources(DragOutcome::Dropped, false), DragOutcome::Dropped);
        assert_eq!(confirmed_by_sources(DragOutcome::Canceled, true), DragOutcome::Canceled);
    }

    /// The secondary button offers the three rows the OS menu is built from. Dropping one
    /// removes that entry from the menu, and dropping move degrades the gesture to an ordinary
    /// copy with no menu, which looks as though the feature was never built.
    #[cfg(windows)]
    #[test]
    fn a_right_drag_offers_every_row_of_the_shell_menu() {
        use windows::Win32::System::Ole::{
            DROPEFFECT, DROPEFFECT_COPY, DROPEFFECT_LINK, DROPEFFECT_MOVE,
        };

        let right = platform::allowed_effects(DragButton::Right);

        for (effect, row) in [
            (DROPEFFECT_COPY, "Copy here"),
            (DROPEFFECT_MOVE, "Move here"),
            (DROPEFFECT_LINK, "Create shortcuts here"),
        ] {
            assert_ne!(
                right & effect,
                DROPEFFECT::default(),
                "the shell menu would have no \"{row}\"",
            );
        }
    }
}
