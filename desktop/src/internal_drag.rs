//! The private clipboard format that says "these files are already ours".
//!
//! A drop that lands on one of this app's own folder rows means one of two things, and the
//! page cannot tell them apart from the paths alone:
//!
//!   - Rows dragged from a Tabularr window. The user is reorganizing the library, and the
//!     answer is a `move-files` or `copy-files` task that keeps the database lineage intact.
//!   - Anything else, such as files from Explorer, from a download folder, or from a different
//!     installation's window. That is an import of media arriving for the first time.
//!
//! Path matching guesses at the difference and is wrong in the cases that matter: a library
//! path spelled differently, such as a mapped drive against its UNC form, a second install
//! pointed at the same library, or a file parked inside a library folder without the app
//! knowing. Guessing wrong in the internal direction moves files the library has no record of
//! and reports that the library was updated.
//!
//! The drag therefore states which it is. Windows lets a drag carry as many formats as it
//! likes, so this adds one nobody else registers, alongside the `CF_HDROP` every other program
//! reads. Explorer ignores it, this app's drop target reads it, and nothing is inferred.
//!
//! The shell carries the payload and does not know its schema. The payload is an opaque UTF-8
//! string the page builds and the page parses. Which rows, their database ids and the origin
//! they came from are the page's business, and a struct here would be a second place to keep
//! in step every time the page's needs change. The shell owns the format name and the promise
//! that the bytes survive the trip.
//!
//! Linux has no clipboard format table, so the mark there is a private MIME type on the GTK
//! drag, beside `text/uri-list`. Dolphin and Nautilus ignore a type they do not know.
//!
//! Nothing here may panic. Both callers run inside the drag loop, on the main thread, across
//! a C ABI frame, where a panic aborts the process whatever the panic strategy says.
//! `drag_out.rs` and `drop_in.rs` state the same rule.

/// The format name. Windows registers it per process and hands back the same id to every
/// caller that asks for the same string, which is how two windows of this app, and two
/// separate installs of it, recognize each other's drags.
///
/// The name is frozen. It is the one string both halves spell identically, and a typo makes a
/// drag read as foreign, turning every internal move into an import.
// Linux names its mark with `MIME_TYPE`.
#[cfg_attr(not(windows), allow(dead_code))]
pub const FORMAT_NAME: &str = "Tabularr.InternalDrag";

/// The mark's name on a Linux drag. It is frozen for the reason `FORMAT_NAME` is.
#[cfg(target_os = "linux")]
pub const MIME_TYPE: &str = "application/x-tabularr-internal-drag";

/// The mark's pasteboard type on a macOS drag, a reverse-DNS name nobody else publishes. It is
/// frozen for the reason `FORMAT_NAME` is. appkit.rs writes it on the first dragged item.
#[cfg(target_os = "macos")]
pub const PASTEBOARD_TYPE: &str = "com.tabularr.internal-drag";

/// A cap on what is read back out of a drag.
///
/// The payload is a list of row ids and folder paths, so a realistic one is kilobytes. This
/// cap is larger by three orders of magnitude, and it exists so that a hostile or corrupt data
/// object cannot make this allocate without limit inside the drag loop.
pub const MAX_PAYLOAD_BYTES: usize = 4 * 1024 * 1024;

#[cfg(any(windows, target_os = "linux"))]
pub use platform::{attach, read};

#[cfg(windows)]
mod platform {
    use std::os::windows::ffi::OsStrExt;
    use std::ptr;

    use windows::core::PCWSTR;
    use windows::Win32::Foundation::HGLOBAL;
    use windows::Win32::System::Com::{
        IDataObject, DVASPECT_CONTENT, FORMATETC, STGMEDIUM, TYMED_HGLOBAL,
    };
    use windows::Win32::System::DataExchange::RegisterClipboardFormatW;
    use windows::Win32::System::Memory::{
        GlobalAlloc, GlobalLock, GlobalSize, GlobalUnlock, GMEM_MOVEABLE,
    };
    use windows::Win32::System::Ole::ReleaseStgMedium;

    /// The registered id for [`super::FORMAT_NAME`], or 0 when Windows would not register it.
    ///
    /// It is asked every time rather than memoized, because the call is a hash lookup in a
    /// process-wide table and a `static mut` here would need synchronizing for no measurable
    /// gain.
    fn format_id() -> u16 {
        let wide: Vec<u16> = std::ffi::OsStr::new(super::FORMAT_NAME)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect();

        // It returns 0 on failure, and 0 is not a valid clipboard format, so the callers
        // below read it as an unmarked drag. That degrades to the import path rather than to
        // a broken gesture.
        unsafe { RegisterClipboardFormatW(PCWSTR::from_raw(wide.as_ptr())) as u16 }
    }

    fn descriptor(id: u16) -> FORMATETC {
        FORMATETC {
            cfFormat: id,
            ptd: ptr::null_mut(),
            dwAspect: DVASPECT_CONTENT.0,
            lindex: -1,
            tymed: TYMED_HGLOBAL.0 as u32,
        }
    }

    /// Mark a data object as carrying our own rows.
    ///
    /// It is best effort, like the drag badge beside it. A drag that could not be marked is
    /// still a working drag onto Explorer, and the worst case is that dropping it back into
    /// this app's window reads as an import rather than failing the gesture.
    pub fn attach(data: &IDataObject, payload: &str) {
        let id = format_id();
        if id == 0 {
            return;
        }

        let bytes = payload.as_bytes();
        if bytes.is_empty() || bytes.len() > super::MAX_PAYLOAD_BYTES {
            return;
        }

        unsafe {
            // One extra byte for a NUL. Nothing here reads it back that way, because `read`
            // uses the block's own size, and a private format handed to a data object that
            // something later inspects as a C string is cheap to make safe.
            let Ok(memory) = GlobalAlloc(GMEM_MOVEABLE, bytes.len() + 1) else {
                return;
            };

            let locked = GlobalLock(memory);
            if locked.is_null() {
                // The allocation is not freed here. GlobalFree on a moveable block that was
                // never handed over would be correct, and this branch cannot happen for a
                // block this function just allocated, so an unreachable free is one more
                // unsafe call on a path that must never fault. A failed lock leaves the drag
                // unmarked.
                return;
            }

            ptr::copy_nonoverlapping(bytes.as_ptr(), locked as *mut u8, bytes.len());
            *(locked as *mut u8).add(bytes.len()) = 0;
            let _ = GlobalUnlock(memory);

            let medium = STGMEDIUM {
                tymed: TYMED_HGLOBAL.0 as u32,
                u: windows::Win32::System::Com::STGMEDIUM_0 { hGlobal: memory },
                pUnkForRelease: std::mem::ManuallyDrop::new(None),
            };

            // fRelease is TRUE, so the data object takes ownership of the block and frees it
            // when it is released. FALSE would owe a GlobalFree at a moment this code cannot
            // detect, because the drag ends inside DoDragDrop and the object outlives this
            // call. Transferring ownership is the only version that cannot leak.
            let _ = data.SetData(&descriptor(id), &medium, true);
        }
    }

    /// Read the mark back, or `None` when the drag does not carry one.
    ///
    /// `None` is the common answer, covering every drag from Explorer, every download and
    /// every other program, so it reports nothing and is not a failure.
    pub fn read(data: &IDataObject) -> Option<String> {
        let id = format_id();
        if id == 0 {
            return None;
        }

        unsafe {
            // `DV_E_FORMATETC` is the ordinary answer for a drag that is not ours.
            let mut medium = data.GetData(&descriptor(id)).ok()?;

            // Which arm of the union this is, asked before it is read. `STGMEDIUM` is a
            // tagged union and `tymed` is the tag, so reading `hGlobal` out of a medium that
            // came back as a file, a stream or an IStorage reinterprets an unrelated pointer
            // as a memory handle. `GetData` asks for `TYMED_HGLOBAL` and a well-behaved source
            // answers in kind, and this format name lives in the same process-wide table every
            // other program registers into, so anything can publish it and answer as it likes.
            // This runs inside the drag loop, where nothing may panic and a fault costs the
            // user their window mid-gesture.
            if medium.tymed != TYMED_HGLOBAL.0 as u32 {
                ReleaseStgMedium(&mut medium);

                return None;
            }

            let handle = HGLOBAL(medium.u.hGlobal.0);

            let size = GlobalSize(handle);
            if size == 0 || size > super::MAX_PAYLOAD_BYTES {
                ReleaseStgMedium(&mut medium);

                return None;
            }

            let locked = GlobalLock(handle);
            if locked.is_null() {
                ReleaseStgMedium(&mut medium);

                return None;
            }

            let bytes = std::slice::from_raw_parts(locked as *const u8, size);
            // Trimmed at the first NUL, and not assumed to have one. The block is sized by
            // the allocator and may be larger than what was written, so reading all of it
            // appends whatever padding the heap left, which fails to parse as JSON and turns
            // an internal drag into an import.
            let end = bytes.iter().position(|byte| *byte == 0).unwrap_or(size);
            let payload = String::from_utf8_lossy(&bytes[..end]).into_owned();

            let _ = GlobalUnlock(handle);
            ReleaseStgMedium(&mut medium);

            if payload.is_empty() {
                None
            } else {
                Some(payload)
            }
        }
    }
}

#[cfg(target_os = "linux")]
pub use platform::{offer, MARK_INFO};

/// The mark's bytes back as text, or `None` for a block that holds no mark.
///
/// It is the Linux half of what `read` does on Windows. The block is cut at the first NUL,
/// because another program can publish this type with anything in it. macOS reads its mark
/// through the same check.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub fn decoded(bytes: &[u8]) -> Option<String> {
    if bytes.is_empty() || bytes.len() > MAX_PAYLOAD_BYTES {
        return None;
    }

    let end = bytes.iter().position(|byte| *byte == 0).unwrap_or(bytes.len());
    let payload = String::from_utf8_lossy(bytes.get(..end)?).into_owned();

    if payload.is_empty() {
        None
    } else {
        Some(payload)
    }
}

#[cfg(target_os = "linux")]
mod platform {
    use gtk::{gdk, SelectionData, TargetList};

    /// The info number GTK hands back for the mark.
    ///
    /// A drop target's list carries WebKit's own targets too, numbered from 0 up, and wry reads
    /// info 2 as a list of files. This number is far from all of them.
    pub const MARK_INFO: u32 = 0x5442;

    fn atom() -> gdk::Atom {
        gdk::Atom::intern(super::MIME_TYPE)
    }

    /// Add the mark to a target list, once.
    ///
    /// A drop target's list is the one WebKit shares between its web views, so every window
    /// after the first finds the mark already there.
    pub fn offer(list: &TargetList) {
        let mark = atom();

        if list.find(&mark).is_none() {
            list.add(&mark, 0, MARK_INFO);
        }
    }

    /// Answer a drop target's request for the mark.
    ///
    /// It is best effort, as on Windows. An unmarked drag still drops onto a file manager.
    pub fn attach(data: &SelectionData, payload: &str) {
        let bytes = payload.as_bytes();

        if !bytes.is_empty() && bytes.len() <= super::MAX_PAYLOAD_BYTES {
            data.set(&atom(), 8, bytes);
        }
    }

    /// Read the mark off a received selection, or `None` when this selection is something else.
    pub fn read(data: &SelectionData) -> Option<String> {
        if data.target() != atom() {
            return None;
        }

        super::decoded(&data.data())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The format name is the one string both halves spell identically, and a mismatch
    /// reports nothing in either direction. The writer marks a drag nobody recognizes, and the
    /// reader finds no mark on a drag that has one. Either way every internal move becomes an
    /// import.
    ///
    /// It is a single constant, so this asserts the value rather than the agreement. What
    /// would break it is somebody spelling it by hand elsewhere, which
    /// `AppStartSurfaceDeploymentTest::testTheDropVocabularyMatchesOnBothSides` counts.
    #[test]
    fn the_format_name_is_ours_and_specific() {
        assert_eq!(FORMAT_NAME, "Tabularr.InternalDrag");

        // Windows registers clipboard formats by name in a process-wide table shared with
        // every other program, so a generic name such as "InternalDrag" or "files" can collide
        // with an unrelated application's and be read as this app's.
        assert!(
            FORMAT_NAME.starts_with("Tabularr."),
            "the format has to be namespaced to Tabularr",
        );
    }

    /// The Linux name is one nobody else publishes, and a file manager ignores it.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_linux_name_is_a_private_mime_type() {
        assert_eq!(MIME_TYPE, "application/x-tabularr-internal-drag");
    }

    /// Another program can publish this type, so its bytes are not trusted to be a mark. Too
    /// large and empty both read as no mark, and a block is cut at its first NUL so heap
    /// padding does not fail the page's JSON parse.
    /// The macOS type is namespaced to this app, as a pasteboard type has to be.
    #[cfg(target_os = "macos")]
    #[test]
    fn the_mac_type_is_a_private_reverse_dns_name() {
        assert_eq!(PASTEBOARD_TYPE, "com.tabularr.internal-drag");
    }

    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn a_received_block_decodes_to_the_mark_or_to_nothing() {
        assert_eq!(decoded(br#"{"fileIds":[7]}"#).as_deref(), Some(r#"{"fileIds":[7]}"#));
        assert_eq!(decoded(b"abc\0padding").as_deref(), Some("abc"));
        assert_eq!(decoded(b""), None);
        assert_eq!(decoded(b"\0abc"), None);
        assert_eq!(decoded(&vec![b'a'; MAX_PAYLOAD_BYTES + 1]), None);
    }

    /// The cap exists so a hostile or corrupt data object cannot make `read()` allocate
    /// without limit inside the drag loop. A realistic payload is a few kilobytes of row ids.
    #[test]
    fn the_payload_cap_is_generous_but_finite() {
        assert!(MAX_PAYLOAD_BYTES >= 64 * 1024, "a large selection must still fit");
        assert!(MAX_PAYLOAD_BYTES <= 16 * 1024 * 1024, "an unbounded read is the thing to avoid");
    }
}
