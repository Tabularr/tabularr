//! Saving the files that the app's pages download, through the system's Save dialog.
//!
//! A page downloads a file in three ways: a link with the `download` attribute, a link to a
//! `blob:` address that a page builds from a response it fetched, and a response the Server
//! sends with `Content-Disposition: attachment`. The webview turns each one into a download,
//! and without a handler each engine does something a person cannot follow: WKWebView cancels
//! it, while WebView2 and WebKitGTK write it to the Downloads folder without asking. So every
//! window hands its downloads to `handle`, which is the one path for all of them on Windows,
//! Linux, and macOS.
//!
//! The file is written to a folder of its own under the system's temporary folder first, and
//! the Save dialog opens when the file is complete, with the name the page gave it, so the
//! person chooses where it goes and the file is moved there. The dialog comes after the
//! download rather than before, because the engines ask for a destination inside their own
//! event callback, where a modal dialog would run a nested message loop, and wry gives the
//! handler no way to answer later. A download from the Server on this machine's loopback takes
//! a moment, so the dialog follows the click closely.
//!
//! Nothing here can panic, because the two callbacks run inside the webview's event handlers,
//! across a C ABI frame, where a panic aborts the process. See the `panic` setting in
//! Cargo.toml.

use std::collections::{HashMap, HashSet, VecDeque};
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Mutex, OnceLock};
use std::time::{Duration, SystemTime};

use tauri::webview::DownloadEvent;
use tauri::{Manager, Runtime, Webview};
use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};

/// The folder under the system's temporary folder that holds downloads waiting for a place.
const STAGING_FOLDER: &str = "tabularr-downloads";

/// How old a staged folder is before a later download removes it. A folder this old belongs to a
/// window that closed or crashed before its Save dialog was answered.
const LEFT_BEHIND: Duration = Duration::from_secs(24 * 60 * 60);

/// The name a download gets when the page and the engine suggest none.
const FALLBACK_NAME: &str = "download";

/// One download in flight: the folder it is written to, and the name the page gave it.
#[derive(Debug, Clone, PartialEq)]
pub struct Staged {
    pub folder: PathBuf,
    pub name: String,
}

impl Staged {
    /// The file the engine writes.
    pub fn file(&self) -> PathBuf {
        self.folder.join(&self.name)
    }
}

/// The downloads in flight, by the address each came from, and the folder the person chose last.
///
/// Two downloads of one address are matched to their ends in the order they started, because the
/// finished event names only the address, and on macOS no path.
pub struct Downloads {
    root: PathBuf,
    pending: Mutex<HashMap<String, VecDeque<Staged>>>,
    next: AtomicU64,
    swept: AtomicU64,
    last_folder: Mutex<Option<PathBuf>>,
}

impl Downloads {
    /// Downloads staged under `root`, which `downloads()` sets to the system's temporary folder.
    pub fn new(root: PathBuf) -> Self {
        Self {
            root,
            pending: Mutex::new(HashMap::new()),
            next: AtomicU64::new(0),
            swept: AtomicU64::new(0),
            last_folder: Mutex::new(None),
        }
    }

    /// Stages a download the engine is about to write to `suggested`, and returns the file it
    /// writes instead. `None` leaves the engine's own destination, when no folder could be made,
    /// so the file still lands in the Downloads folder rather than nowhere.
    pub fn begin(&self, url: &str, suggested: &Path) -> Option<PathBuf> {
        if self.swept.swap(1, Ordering::Relaxed) == 0 {
            self.sweep(SystemTime::now());
        }
        let number = self.next.fetch_add(1, Ordering::Relaxed);
        let folder = self.root.join(format!("{}-{number}", std::process::id()));
        if let Err(error) = std::fs::create_dir_all(&folder) {
            eprintln!("[shell] a download could not be staged in {}: {error}", folder.display());
            return None;
        }
        let staged = Staged { folder, name: suggested_name(suggested) };
        let file = staged.file();
        if let Ok(mut pending) = self.pending.lock() {
            pending.entry(url.to_string()).or_default().push_back(staged);
        }

        Some(file)
    }

    /// The download of `url` that started first and has not finished, now finished. `None` is a
    /// download this module did not stage.
    pub fn finish(&self, url: &str) -> Option<Staged> {
        let mut pending = self.pending.lock().ok()?;
        let queue = pending.get_mut(url)?;
        let staged = queue.pop_front();
        if queue.is_empty() {
            pending.remove(url);
        }

        staged
    }

    /// Where the Save dialog opens: the folder chosen last in this run, else the Downloads folder.
    pub fn start_folder(&self, downloads_folder: Option<PathBuf>) -> Option<PathBuf> {
        self.last_folder
            .lock()
            .ok()
            .and_then(|last| last.clone())
            .filter(|folder| folder.is_dir())
            .or(downloads_folder)
    }

    /// Remembers the folder of the file just saved, for the next Save dialog.
    pub fn remember(&self, saved: &Path) {
        if let (Some(folder), Ok(mut last)) = (saved.parent(), self.last_folder.lock()) {
            *last = Some(folder.to_path_buf());
        }
    }

    /// Removes the staged folders that are a day old at `now` and that no download in flight
    /// holds. It runs once per process, at the first download.
    fn sweep(&self, now: SystemTime) {
        let held: HashSet<PathBuf> = self
            .pending
            .lock()
            .map(|pending| pending.values().flatten().map(|staged| staged.folder.clone()).collect())
            .unwrap_or_default();
        let Ok(entries) = std::fs::read_dir(&self.root) else {
            return;
        };
        for entry in entries.flatten() {
            let path = entry.path();
            let old = entry
                .metadata()
                .and_then(|meta| meta.modified())
                .ok()
                .and_then(|modified| now.duration_since(modified).ok())
                .is_some_and(|age| age >= LEFT_BEHIND);
            if old && path.is_dir() && !held.contains(&path) {
                let _ = std::fs::remove_dir_all(&path);
            }
        }
    }
}

/// The name of the file the engine suggested, as the page gave it.
///
/// Each engine numbers a name that is already taken in the Downloads folder, WebView2 as
/// `name (1).csv` and wry's WebKitGTK and WKWebView paths as `name (1).tar.gz`, cut at the first
/// dot. The number belongs to that folder rather than to the file, so it is taken off when the
/// name without it is the one already there.
pub fn suggested_name(suggested: &Path) -> String {
    let Some(name) = suggested.file_name().map(|name| name.to_string_lossy().into_owned()) else {
        return FALLBACK_NAME.to_string();
    };
    if name.trim().is_empty() {
        return FALLBACK_NAME.to_string();
    }
    let folder = suggested.parent().unwrap_or_else(|| Path::new(""));
    for (start, _) in name.match_indices(" (") {
        let rest = &name[start + 2..];
        let digits = rest.chars().take_while(char::is_ascii_digit).count();
        if digits == 0 || !rest[digits..].starts_with(')') {
            continue;
        }
        let after = &rest[digits + 1..];
        if !(after.is_empty() || after.starts_with('.')) {
            continue;
        }
        let plain = format!("{}{after}", &name[..start]);
        if folder.join(&plain).exists() {
            return plain;
        }
    }

    name
}

/// The file type the Save dialog offers for a file, with the label it shows under the name.
#[derive(Debug, Clone, PartialEq)]
pub struct FileType {
    pub label: String,
    pub extension: String,
}

/// The longest part after a dot that counts as a file type, so a sentence with a dot in it does
/// not become one.
const LONGEST_EXTENSION: usize = 8;

/// The file type a name ends in, which the Save dialog offers so that a name typed without one
/// still gets it. Windows hides a known type in the name field, so without this a person who
/// renames `episodes.csv` to `episodes` saves a file no program opens. A `.gz` file keeps the type
/// inside it, because Tabularr's compressed files are compressed CSV files. A name with no type
/// offers none, and the dialog then offers every file.
pub fn file_type(name: &str) -> Option<FileType> {
    let is_extension = |part: &str| {
        !part.is_empty() && part.len() <= LONGEST_EXTENSION && part.chars().all(|c| c.is_ascii_alphanumeric())
    };
    let (stem, last) = name.rsplit_once('.')?;
    if stem.is_empty() || !is_extension(last) {
        return None;
    }
    if last.eq_ignore_ascii_case("gz") {
        if let Some((inner_stem, inner)) = stem.rsplit_once('.') {
            if !inner_stem.is_empty() && is_extension(inner) {
                return Some(FileType {
                    label: format!("Compressed {} File", inner.to_ascii_uppercase()),
                    extension: format!("{inner}.{last}"),
                });
            }
        }
    }

    Some(FileType { label: format!("{} File", last.to_ascii_uppercase()), extension: last.to_string() })
}

/// Moves the finished file to the place the person chose, replacing a file there, which the Save
/// dialog has already asked about. A rename cannot cross from one drive or file system to another,
/// so the file is copied then, and the staged copy removed. The copy is written beside the chosen
/// file under a name of its own and renamed over it once whole, because a copy that fails partway,
/// on a full disk or a drive taken away, would otherwise leave a cut-short file under the chosen
/// name, over the file the person said to replace.
pub fn place(staged: &Path, chosen: &Path) -> std::io::Result<()> {
    place_by(staged, chosen, &|from, to| std::fs::rename(from, to), &|from, to| std::fs::copy(from, to).map(|_| ()))
}

/// `place` with the rename and the copy it uses, so a test can fail either.
fn place_by(
    staged: &Path,
    chosen: &Path,
    rename: &dyn Fn(&Path, &Path) -> std::io::Result<()>,
    copy: &dyn Fn(&Path, &Path) -> std::io::Result<()>,
) -> std::io::Result<()> {
    if rename(staged, chosen).is_ok() {
        return Ok(());
    }
    let partial = partial_beside(chosen);
    if let Err(error) = copy(staged, &partial).and_then(|()| rename(&partial, chosen)) {
        let _ = std::fs::remove_file(&partial);
        return Err(error);
    }
    let _ = std::fs::remove_file(staged);

    Ok(())
}

/// The name a copy takes in the chosen folder until it is whole: hidden, and named for the file.
fn partial_beside(chosen: &Path) -> PathBuf {
    let name = chosen.file_name().map(|name| name.to_string_lossy().into_owned()).unwrap_or_else(|| FALLBACK_NAME.to_string());

    chosen.with_file_name(format!(".{name}.tabularr-partial"))
}

/// Whether a response whose `Content-Disposition` is `disposition` asks to be saved as a file.
///
/// WKWebView shows a response of a type it can show, a CSV or a JSON file among them, whatever its
/// Content-Disposition says, and wry turns a response into a download only when WebKit cannot show
/// it. The macOS window therefore asks this of every response, and downloads an attachment. The
/// disposition type is the first token, in any case (RFC 6266).
#[cfg(any(target_os = "macos", test))]
pub fn is_attachment(disposition: &str) -> bool {
    disposition.split(';').next().is_some_and(|kind| kind.trim().eq_ignore_ascii_case("attachment"))
}

/// The one set of downloads for this process, staged under the system's temporary folder.
fn downloads() -> &'static Downloads {
    static DOWNLOADS: OnceLock<Downloads> = OnceLock::new();
    DOWNLOADS.get_or_init(|| Downloads::new(std::env::temp_dir().join(STAGING_FOLDER)))
}

/// Every window's download handler: it stages each download as it starts, and asks where to save
/// it once it is complete. It always lets the download run, because a download this module could
/// not stage still lands in the Downloads folder.
pub fn handle<R: Runtime>(webview: &Webview<R>, event: DownloadEvent<'_>) -> bool {
    match event {
        DownloadEvent::Requested { url, destination } => {
            if let Some(staged) = downloads().begin(url.as_str(), destination) {
                *destination = staged;
            }
        }
        DownloadEvent::Finished { url, path, success } => {
            if let Some(staged) = downloads().finish(url.as_str()) {
                // WebView2 reports the path it wrote, which may be spelled differently from the
                // one it was given. macOS reports none.
                let written = path.filter(|path| path.is_file()).unwrap_or_else(|| staged.file());
                if success && written.is_file() {
                    ask_where(webview, staged, written);
                } else {
                    let _ = std::fs::remove_dir_all(&staged.folder);
                    say(
                        webview,
                        "Download Failed",
                        &format!("Tabularr could not download {}. Try the download again.", staged.name),
                    );
                }
            }
        }
        _ => {}
    }

    true
}

/// Opens the Save dialog over the window, named as the page named the file, and moves the file
/// to the place chosen. Cancel removes the staged file. A move that fails says why and asks
/// again, so the file is not lost to a folder the person cannot write to.
fn ask_where<R: Runtime>(webview: &Webview<R>, staged: Staged, written: PathBuf) {
    let window = webview.window();
    let mut dialog = webview.dialog().file().set_parent(&window).set_file_name(&staged.name);
    if let Some(folder) = downloads().start_folder(webview.path().download_dir().ok()) {
        dialog = dialog.set_directory(folder);
    }
    if let Some(kind) = file_type(&staged.name) {
        dialog = dialog.add_filter(kind.label, &[kind.extension.as_str()]);
    }
    let webview = webview.clone();
    dialog.save_file(move |choice| {
        let Some(chosen) = choice.and_then(|choice| choice.into_path().ok()) else {
            let _ = std::fs::remove_dir_all(&staged.folder);
            return;
        };
        match place(&written, &chosen) {
            Ok(()) => {
                downloads().remember(&chosen);
                let _ = std::fs::remove_dir_all(&staged.folder);
            }
            Err(error) => {
                let folder = chosen.parent().map(|folder| folder.display().to_string()).unwrap_or_default();
                let again = webview.clone();
                webview
                    .dialog()
                    .message(format!(
                        "Tabularr could not save {} in {folder}: {error}. Choose another folder.",
                        staged.name
                    ))
                    .title("Could Not Save the File")
                    .kind(MessageDialogKind::Error)
                    .buttons(MessageDialogButtons::Ok)
                    .parent(&again.window())
                    .show(move |_| ask_where(&again, staged, written));
            }
        }
    });
}

/// A message over the window, which waits for nothing.
fn say<R: Runtime>(webview: &Webview<R>, title: &str, said: &str) {
    webview
        .dialog()
        .message(said)
        .title(title)
        .kind(MessageDialogKind::Error)
        .buttons(MessageDialogButtons::Ok)
        .parent(&webview.window())
        .show(|_| {});
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A folder of its own under the system's temporary folder, removed when the test ends.
    struct Scratch(PathBuf);

    impl Scratch {
        fn new(name: &str) -> Self {
            let path = std::env::temp_dir().join(format!("tabularr-download-test-{}-{name}", std::process::id()));
            let _ = std::fs::remove_dir_all(&path);
            std::fs::create_dir_all(&path).expect("the scratch folder");
            Self(path)
        }
    }

    impl Drop for Scratch {
        fn drop(&mut self) {
            let _ = std::fs::remove_dir_all(&self.0);
        }
    }

    /// Each download gets a folder of its own, so two downloads of one name never meet, and the
    /// file keeps the name the page gave it.
    #[test]
    fn each_download_is_staged_in_a_folder_of_its_own_under_its_own_name() {
        let scratch = Scratch::new("staged");
        let downloads = Downloads::new(scratch.0.join("staging"));
        let suggested = Path::new("C:/Users/lab/Downloads/episodes-12.csv");

        let first = downloads.begin("http://127.0.0.1:7676/a.csv", suggested).expect("a staged file");
        let second = downloads.begin("http://127.0.0.1:7676/a.csv", suggested).expect("a staged file");

        assert_ne!(first.parent(), second.parent());
        assert_eq!(first.file_name().and_then(|name| name.to_str()), Some("episodes-12.csv"));
        assert!(first.parent().is_some_and(Path::is_dir));
        assert!(first.starts_with(scratch.0.join("staging")));
    }

    /// The finished event names only the address, so the downloads of one address end in the
    /// order they began, and an address this module never staged is left alone.
    #[test]
    fn a_finished_download_is_matched_to_the_first_one_of_its_address() {
        let scratch = Scratch::new("finish");
        let downloads = Downloads::new(scratch.0.clone());
        let first = downloads.begin("blob:http://127.0.0.1:7676/1", Path::new("/d/one.json")).expect("staged");
        let second = downloads.begin("blob:http://127.0.0.1:7676/1", Path::new("/d/two.json")).expect("staged");
        let other = downloads.begin("http://127.0.0.1:7676/x", Path::new("/d/x.csv")).expect("staged");

        assert_eq!(downloads.finish("blob:http://127.0.0.1:7676/1").map(|s| s.file()), Some(first));
        assert_eq!(downloads.finish("http://127.0.0.1:7676/x").map(|s| s.file()), Some(other));
        assert_eq!(downloads.finish("blob:http://127.0.0.1:7676/1").map(|s| s.file()), Some(second));
        assert_eq!(downloads.finish("blob:http://127.0.0.1:7676/1"), None);
        assert_eq!(downloads.finish("http://127.0.0.1:7676/never"), None);
    }

    /// The number an engine adds for a name already in the Downloads folder comes off, wherever
    /// that engine puts it, and a name that only looks numbered keeps its number.
    #[test]
    fn the_name_drops_the_number_the_downloads_folder_gave_it() {
        let scratch = Scratch::new("names");
        let folder = &scratch.0;
        std::fs::write(folder.join("episodes-12.csv"), b"").expect("a file");
        std::fs::write(folder.join("library.tar.gz"), b"").expect("a file");

        assert_eq!(suggested_name(&folder.join("episodes-12 (1).csv")), "episodes-12.csv");
        assert_eq!(suggested_name(&folder.join("episodes-12 (14).csv")), "episodes-12.csv");
        assert_eq!(suggested_name(&folder.join("library (2).tar.gz")), "library.tar.gz");
        // Nothing of that name is there, so the number is the page's own.
        assert_eq!(suggested_name(&folder.join("season (2).csv")), "season (2).csv");
        assert_eq!(suggested_name(&folder.join("report (draft).csv")), "report (draft).csv");
        assert_eq!(suggested_name(&folder.join("tabularr-settings.json")), "tabularr-settings.json");
        assert_eq!(suggested_name(Path::new("")), FALLBACK_NAME);
        assert_eq!(suggested_name(Path::new("/d/ ")), FALLBACK_NAME);
    }

    /// The Save dialog offers the type the name ends in, a compressed file keeps the type inside
    /// it, and a name with no type, or a dot that only looks like one, offers none.
    #[test]
    fn the_save_dialog_offers_the_type_the_name_ends_in() {
        let offered = |name: &str| file_type(name).map(|kind| (kind.label, kind.extension));

        assert_eq!(offered("episodes-28856.csv"), Some(("CSV File".to_string(), "csv".to_string())));
        assert_eq!(
            offered("tabularr-settings-20261202-161557.json"),
            Some(("JSON File".to_string(), "json".to_string()))
        );
        assert_eq!(
            offered("tabularr-files-2026-12-02.csv.gz"),
            Some(("Compressed CSV File".to_string(), "csv.gz".to_string()))
        );
        assert_eq!(offered("Mr. Robot.csv"), Some(("CSV File".to_string(), "csv".to_string())));
        assert_eq!(offered("archive.gz"), Some(("GZ File".to_string(), "gz".to_string())));
        assert_eq!(offered("download"), None);
        assert_eq!(offered(".csv"), None);
        assert_eq!(offered("notes."), None);
        assert_eq!(offered("Season 1. Pilot Episode"), None);
    }

    /// The file reaches the chosen place whole, over a file of that name, and leaves the staged copy
    /// behind it.
    #[test]
    fn the_staged_file_moves_to_the_chosen_place() {
        let scratch = Scratch::new("place");
        let staged = scratch.0.join("staged.csv");
        let chosen = scratch.0.join("chosen.csv");
        std::fs::write(&staged, b"Title,Year\nAlien,1979\n").expect("a staged file");
        std::fs::write(&chosen, b"older").expect("a file in the way");

        place(&staged, &chosen).expect("the file moved");

        assert_eq!(std::fs::read(&chosen).expect("the saved file"), b"Title,Year\nAlien,1979\n");
        assert!(!staged.exists());
        assert!(place(&staged, &scratch.0.join("missing").join("x.csv")).is_err(), "a staged file that is gone says so");
    }

    /// A copy to another file system that fails partway, as on a full disk or a drive taken away,
    /// leaves the file already at the chosen place as it was and no partial file beside it, and
    /// keeps the staged file for the next try.
    #[test]
    fn a_copy_that_fails_partway_leaves_the_chosen_place_as_it_was() {
        let scratch = Scratch::new("partial");
        let staged = scratch.0.join("staged.csv");
        let chosen = scratch.0.join("chosen.csv");
        std::fs::write(&staged, b"Title,Year
Alien,1979
").expect("a staged file");
        std::fs::write(&chosen, b"older").expect("a file in the way");
        let across = |from: &Path, to: &Path| -> std::io::Result<()> {
            if from == staged.as_path() {
                return Err(std::io::Error::other("another file system"));
            }
            std::fs::rename(from, to)
        };
        let full = |_: &Path, to: &Path| -> std::io::Result<()> {
            std::fs::write(to, b"Title,Ye")?;
            Err(std::io::Error::other("no space left on the device"))
        };

        assert!(place_by(&staged, &chosen, &across, &full).is_err());

        assert_eq!(std::fs::read(&chosen).expect("the file there"), b"older");
        let left: Vec<_> = std::fs::read_dir(&scratch.0).expect("the folder").flatten().map(|entry| entry.file_name()).collect();
        assert_eq!(left.len(), 2, "only the staged and the chosen file are there: {left:?}");
        assert!(staged.is_file(), "the staged file stays for the next try");

        let copy = |from: &Path, to: &Path| -> std::io::Result<()> { std::fs::copy(from, to).map(|_| ()) };
        place_by(&staged, &chosen, &across, &copy).expect("the copy went through");
        assert_eq!(std::fs::read(&chosen).expect("the saved file"), b"Title,Year
Alien,1979
");
        assert!(!staged.exists());
        let left: Vec<_> = std::fs::read_dir(&scratch.0).expect("the folder").flatten().map(|entry| entry.file_name()).collect();
        assert_eq!(left.len(), 1, "no partial file is left: {left:?}");
    }

    /// A response is a download when its Content-Disposition says attachment, in any case and
    /// with or without a file name, and not when it says inline or names nothing.
    #[test]
    fn an_attachment_is_told_by_its_disposition_type() {
        assert!(is_attachment("attachment; filename=\"media-table-663.csv\""));
        assert!(is_attachment("Attachment"));
        assert!(is_attachment("  ATTACHMENT ;filename*=UTF-8''tabularr-settings.json"));
        assert!(!is_attachment("inline; filename=\"poster.jpg\""));
        assert!(!is_attachment("attachments"));
        assert!(!is_attachment("filename=\"attachment.csv\""));
        assert!(!is_attachment(""));
    }

    /// The Save dialog opens where the last file went in this run, and in the Downloads folder
    /// before that or once that folder is gone.
    #[test]
    fn the_save_dialog_opens_where_the_last_file_went() {
        let scratch = Scratch::new("folder");
        let downloads = Downloads::new(scratch.0.join("staging"));
        let fallback = Some(PathBuf::from("/home/lab/Downloads"));
        assert_eq!(downloads.start_folder(fallback.clone()), fallback);

        let chosen = scratch.0.join("exports");
        std::fs::create_dir_all(&chosen).expect("a folder");
        downloads.remember(&chosen.join("episodes.csv"));
        assert_eq!(downloads.start_folder(fallback.clone()), Some(chosen.clone()));

        std::fs::remove_dir_all(&chosen).expect("removed");
        assert_eq!(downloads.start_folder(fallback.clone()), fallback);
    }

    /// The first download removes the folders an earlier run left a day ago, and keeps a recent
    /// folder and the folder of a download still in flight.
    #[test]
    fn the_first_download_clears_what_an_earlier_run_left() {
        let scratch = Scratch::new("sweep");
        let root = scratch.0.join("staging");
        let left = root.join("1-0");
        std::fs::create_dir_all(&left).expect("a folder");
        let downloads = Downloads::new(root);

        let in_flight = downloads.begin("http://127.0.0.1:7676/a.csv", Path::new("/d/a.csv")).expect("staged");
        assert!(left.exists(), "a folder made a moment ago is kept");

        downloads.sweep(SystemTime::now() + LEFT_BEHIND + Duration::from_secs(60));
        assert!(!left.exists(), "a day-old folder is removed");
        assert!(in_flight.parent().is_some_and(Path::is_dir), "the folder of a download in flight is kept");
    }
}
