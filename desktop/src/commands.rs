//! The desktop affordances: the handful of things a browser tab cannot do.
//!
//! `open` hands the file to the OS default handler, `open_with` shows the OS chooser and lets
//! the user pick, and `reveal` selects it in the file manager. Each asks the shell rather than
//! naming a program, so the machine's own browser, player and file manager are the ones that
//! answer. The page is authenticated app UI, and a shell that could be talked into executing
//! an arbitrary path would turn a future XSS into remote code execution on the desktop.
//!
//! [`launch_program`] is the one narrow exception, for Default Apps' named programs. It
//! still runs nothing the page named: the program is one `pick_user_app_program` put on this
//! machine's own settings file through an OS file-open dialog, addressed afterward by a name
//! alone, the way `main.rs`'s `launch_user_app` command reads it back. The page never carries
//! a program path, before or after, only the name and the file to open.
//!
//! Every one of these runs off the main thread. A path can live on a dead network mount, and
//! `ShellExecuteW` against one blocks for the SMB timeout, which is tens of seconds, and on
//! the UI thread that is an application that has hung.

use std::path::{Path, PathBuf};

/// What the page is told about its host, once, at startup.
#[derive(serde::Serialize, Clone)]
pub struct ShellInfo {
    /// It is always true when this reaches the page, because it exists only inside the
    /// shell.
    pub desktop: bool,
    pub platform: &'static str,
    pub version: &'static str,
}

#[tauri::command]
pub fn shell_info() -> ShellInfo {
    ShellInfo {
        desktop: true,
        platform: std::env::consts::OS,
        version: env!("CARGO_PKG_VERSION"),
    }
}

/// Open a file with whatever the user's OS opens it with.
///
/// This is the gesture the desktop shell exists for. A video opens in the user's own player,
/// with their own codecs, rather than in the web player. On Linux a file the desktop types as
/// unknown bytes gets the Open With picker, so the person names the program.
#[tauri::command]
pub async fn open_path(window: tauri::WebviewWindow, path: String) -> Result<(), String> {
    let target = validated(&path)?;

    tauri::async_runtime::spawn_blocking(move || {
        crate::program_files::refuse_unopenable(&target)?;
        #[cfg(target_os = "linux")]
        if crate::program_files::judge_type(platform::desktop_type(&target).as_deref(), platform::in_session())?
            == crate::program_files::ByType::Choose
        {
            return platform::open_with(&window, &target);
        }
        platform::open(&window, &target)
    })
    .await
    .map_err(|error| error.to_string())?
}

/// Show the OS "Open with" chooser for a file. The user picks the program, and this never
/// does.
#[tauri::command]
pub async fn open_with(window: tauri::WebviewWindow, path: String) -> Result<(), String> {
    let target = validated(&path)?;

    tauri::async_runtime::spawn_blocking(move || {
        crate::program_files::refuse_unopenable(&target)?;
        #[cfg(target_os = "linux")]
        crate::program_files::judge_type(platform::desktop_type(&target).as_deref(), platform::in_session())?;
        platform::open_with(&window, &target)
    })
    .await
    .map_err(|error| error.to_string())?
}

/// Reveal a file in the file manager, with the file itself selected.
#[tauri::command]
pub async fn reveal_in_file_manager(path: String) -> Result<(), String> {
    let target = validated(&path)?;

    tauri::async_runtime::spawn_blocking(move || platform::reveal(&target))
        .await
        .map_err(|error| error.to_string())?
}

/// Opens the OS's own picker for a program, for Default Apps' "Add app" dialog.
///
/// The person picks a program the normal way, through a file-open dialog, never by typing a
/// path or a command line. `None` means the dialog was closed with nothing chosen.
#[tauri::command]
pub async fn pick_user_app_program(app: tauri::AppHandle) -> Result<Option<String>, String> {
    use tauri_plugin_dialog::DialogExt;

    let picker = app.dialog().file().set_title("Choose a program");

    #[cfg(windows)]
    let picker = picker.add_filter("Programs", &["exe"]);
    // The same picker `open_with.rs`'s `pick_app` offers for the OS "Open With" menu: an
    // application bundle from /Applications, filtered by its extension, which is how Finder's
    // own Open With offers one.
    #[cfg(target_os = "macos")]
    let picker = picker.set_directory("/Applications").add_filter("Apps", &["app"]);
    // Linux has no file-extension convention for an executable, so every file is offered,
    // which is also what a file manager's own "Open with other application" dialog does.

    let Some(picked) = picker.blocking_pick_file() else {
        return Ok(None);
    };
    let path = picked
        .into_path()
        .map_err(|_| String::from("The selected program is not a local path."))?;
    tauri::Manager::state::<PickedPrograms>(&app).remember(&path);

    Ok(Some(path.to_string_lossy().into_owned()))
}

/// The programs `pick_user_app_program` returned in this process.
///
/// `add_user_app` accepts only one of these, so the page can name an app but never choose its
/// program. A program leaves the set once an app is added with it.
#[derive(Default)]
pub struct PickedPrograms(std::sync::Mutex<std::collections::HashSet<PathBuf>>);

impl PickedPrograms {
    /// Records a program the person picked in the dialog.
    pub fn remember(&self, program: &Path) {
        if let Ok(mut picked) = self.0.lock() {
            picked.insert(program.to_path_buf());
        }
    }

    /// Whether the person picked `program` in this process and no app took it yet.
    pub fn was_picked(&self, program: &Path) -> bool {
        self.0.lock().is_ok_and(|picked| picked.contains(program))
    }

    /// Drops a program an app now holds, so the page cannot add it again under another name.
    pub fn forget(&self, program: &Path) {
        if let Ok(mut picked) = self.0.lock() {
            picked.remove(program);
        }
    }
}

/// Launches a user-named program on one file, with no shell.
///
/// `std::process::Command` never goes through a shell on any of the three platforms this
/// builds for, which is what "no shell" means here: the OS starts `program` directly with one
/// argument, `file`'s absolute path, never a string a shell could reinterpret.
///
/// macOS carries one narrow exception. `pick_user_app_program` there offers an application
/// bundle, a folder rather than a single executable file, so a bundle is handed to
/// `/usr/bin/open -a`, the same call `open_with()` below already makes for the OS "Open With"
/// menu's app list. That is still one program, chosen by the person, run with no shell, on
/// exactly the one file the page named; the two arguments after `-a` are the bundle and the
/// file, never a command line anyone typed.
pub(crate) fn launch_program(program: &Path, file: &Path) -> Result<(), String> {
    #[cfg(target_os = "macos")]
    if program.extension().and_then(|ext| ext.to_str()) == Some("app") {
        let mut command = std::process::Command::new("/usr/bin/open");
        command.arg("-a").arg(program).arg(file);

        return spawn_and_reap(command).map(|_| ());
    }

    let mut command = std::process::Command::new(program);
    command.arg(file);

    spawn_and_reap(command).map(|_| ())
}

/// Starts a program the person keeps open for as long as they like, and waits for it on a
/// thread of its own. On Linux and macOS a child nobody waits for stays a zombie in the
/// process table until the shell exits, one per file opened; measured on Debian 13.
fn spawn_and_reap(mut command: std::process::Command) -> Result<std::thread::JoinHandle<()>, String> {
    let mut child = command.spawn().map_err(|error| error.to_string())?;

    Ok(std::thread::spawn(move || {
        let _ = child.wait();
    }))
}

/// Ask the user which files or folders to import, through the OS picker.
///
/// This is the same capability as the drop without the drag. Every path it returns goes to
/// `POST /ui/import`, the endpoint a drop's paths go to, because the server half does not
/// care how they were chosen. That buys three things. A keyboard user gets drag-in without a
/// mouse. The feature stays reachable if a WebView2 runtime does not release its own drop
/// target on some machine. A person can test it in one click, which a drag cannot be. See
/// docs/DESKTOP.md "Drop in".
///
/// Files and folders are separate dialogs, because Windows' own picker cannot offer both at
/// once and no single control returns either. The page offers the two as two menu entries and
/// says which is which.
///
/// An empty list means the user closed the dialog, which is not an error. A toast saying
/// nothing was picked after someone pressed Cancel is noise, so the page checks for empty and
/// says nothing.
#[tauri::command]
pub async fn pick_import_sources(app: tauri::AppHandle, folders: bool) -> Result<Vec<String>, String> {
    use tauri_plugin_dialog::DialogExt;

    // These calls block, which is safe because a `#[tauri::command] async fn` runs on the
    // async runtime rather than on the event loop. The plugin's documentation says not to call
    // them from the main thread, where they hang the window behind its own dialog.
    let picked = if folders {
        app.dialog().file().set_title("Import folders").blocking_pick_folders()
    } else {
        app.dialog().file().set_title("Import files").blocking_pick_files()
    };

    let Some(picked) = picked else {
        return Ok(Vec::new());
    };

    let mut paths = Vec::with_capacity(picked.len());
    for entry in picked {
        // A picker on the desktop yields a real path, and the URI arm exists for Android.
        // Skipping rather than failing keeps one odd entry from losing the whole selection.
        if let Ok(path) = entry.into_path() {
            paths.push(path.to_string_lossy().into_owned());
        }
    }

    Ok(paths)
}

/// Opens the operating system's single-directory picker for a settings field.
#[tauri::command]
pub async fn pick_directory(
    app: tauri::AppHandle,
    initial_directory: Option<String>,
) -> Result<Option<String>, String> {
    use tauri_plugin_dialog::DialogExt;

    let mut picker = app.dialog().file().set_title("Choose a folder");
    if let Some(initial) = initial_directory.filter(|path| !path.trim().is_empty()) {
        let native = PathBuf::from(native_separators(initial.trim()));
        if native.is_dir() {
            picker = picker.set_directory(native);
        }
    }

    let Some(selected) = picker.blocking_pick_folder() else {
        return Ok(None);
    };
    let path = selected
        .into_path()
        .map_err(|_| String::from("The folder you picked is not on this computer."))?;

    Ok(Some(path.to_string_lossy().into_owned()))
}

/// Hand a URL to the user's real browser, or to their mail program.
///
/// This is not a `#[tauri::command]`. Its only callers are the two link guards in main.rs,
/// which have already decided the URL is somewhere other than this machine's app. Any other
/// scheme is dropped, because the OS opener would hand it to whatever program registered it,
/// such as `ms-settings:`, `search-ms:` or `ms-msdt:`, at a script's request.
pub fn open_external(url: &tauri::Url) {
    if !is_handed_on(url) {
        eprintln!("[shell] a link with the scheme {}: was not opened", url.scheme());

        return;
    }

    let url = url.to_string();

    // A link that will not open is not a reason to take the window down.
    std::thread::spawn(move || {
        let _ = platform::open_url(&url);
    });
}

/// The schemes the window hands on: web pages and mail.
pub(crate) fn is_handed_on(url: &tauri::Url) -> bool {
    matches!(url.scheme(), "http" | "https" | "mailto")
}

/// The one check every command shares, and the one place a string becomes an OS path.
///
/// It is shared with `drag_out.rs`. A dragged path and an opened path arrive from the same
/// `data-file-path` attribute through the same `forClientOs()` on the page, so they become an
/// OS path by the same rule. Two rules would mean Play working on a file the drag could not
/// carry.
///
/// It does not stat the path. A dead UNC mount or an unplugged drive letter takes tens of
/// seconds to answer, and the report that the file is gone comes from the program that tried
/// to open it, immediately and in the user's own words. This rejects only the shape that
/// cannot be a file. The Linux arms open the file themselves, off the main thread.
pub(crate) fn validated(path: &str) -> Result<PathBuf, String> {
    let trimmed = path.trim();
    if trimmed.is_empty() {
        return Err("No path was given.".into());
    }

    let native = native_separators(trimmed);
    let candidate = Path::new(&native);
    if !candidate.is_absolute() {
        // Every path the page holds came out of the database as an absolute one, so a
        // relative path here is a defect upstream. Resolving it against this process's
        // working directory would open something unrelated rather than report it.
        return Err(format!("Not an absolute path: {trimmed}"));
    }

    Ok(candidate.to_path_buf())
}

/// On Windows every `/` becomes `\`, because some consumers accept forward slashes and the
/// ones that do not fail without an error.
///
/// The app stores and builds paths with `/` throughout, so what reaches this process is the
/// app's spelling rather than the OS's. `ShellExecuteW` tolerates it, which is why Play and
/// Open With worked. `explorer.exe /select,` parses its own command line and does not: handed
/// `//server/share/x.mkv` it ignores the argument and opens the user's default folder.
/// Measured against a real library whose 1,948 rows are all
/// `//RaiDrive-Administrator/media/...`, Show in File Manager opened Documents every time,
/// with no error anywhere.
///
/// It cannot be fixed on the page's side. The JS `forDisplay()` rewrites a drive-rooted or
/// `\\`-spelled path and leaves `//host/share` alone, which is correct for display, because
/// `//host/share` is a legal POSIX path and the page cannot know which one it is looking at.
/// This process can, because it is compiled for Windows, where `/` is not a legal filename
/// character, so every `/` here is a separator. The page keeps the mount translation, which
/// needs configuration this process does not have, and the separator belongs to whichever
/// half knows the OS.
///
/// It is idempotent, and a no-op off Windows, where `\` is legal in a filename and rewriting
/// would corrupt real names.
fn native_separators(path: &str) -> String {
    if cfg!(windows) {
        return path.replace('/', "\\");
    }

    path.to_string()
}

#[cfg(windows)]
mod platform {
    use super::*;
    use std::os::windows::ffi::OsStrExt;
    use windows_sys::Win32::Foundation::HWND;
    use windows_sys::Win32::System::Com::{CoInitializeEx, CoUninitialize, COINIT_APARTMENTTHREADED};
    use windows_sys::Win32::UI::Shell::{
        ILFree, SHOpenFolderAndSelectItems, SHParseDisplayName, ShellExecuteW, SHOpenWithDialog,
        OAIF_ALLOW_REGISTRATION, OAIF_EXEC, OPENASINFO,
    };
    use windows_sys::Win32::UI::WindowsAndMessaging::SW_SHOWNORMAL;

    fn wide(value: &Path) -> Vec<u16> {
        value.as_os_str().encode_wide().chain(Some(0)).collect()
    }

    fn wide_str(value: &str) -> Vec<u16> {
        value.encode_utf16().chain(Some(0)).collect()
    }

    pub fn open_url(url: &str) -> Result<(), String> {
        shell_execute(&wide_str(url))
    }

    /// A file with no associated program gets Windows' own "How do you want to open this
    /// file?" dialog from `ShellExecuteW`, so the window is not needed here.
    pub fn open(_window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        shell_execute(&wide(path))
    }

    /// `ShellExecuteW` with the `open` verb does what double-clicking does, which is what
    /// makes a URL reach the registered browser and a file reach its default program.
    fn shell_execute(target: &[u16]) -> Result<(), String> {
        let verb = wide_str("open");

        // ShellExecuteW returns a fake HINSTANCE, and anything at or below 32 is an error
        // code.
        let result = unsafe {
            ShellExecuteW(
                std::ptr::null_mut(),
                verb.as_ptr(),
                target.as_ptr(),
                std::ptr::null(),
                std::ptr::null(),
                SW_SHOWNORMAL,
            )
        };

        if (result as isize) <= 32 {
            return Err(format!(
                "Windows could not open this file (error {}).",
                result as isize
            ));
        }

        Ok(())
    }

    /// The "Open with" dialog Explorer shows.
    ///
    /// COM is initialized on this thread and uninitialized after. The dialog is modal and runs
    /// its own message loop, so it sits on a blocking pool thread rather than the UI thread,
    /// and that thread has no COM apartment of its own.
    pub fn open_with(_window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        let file = wide(path);

        unsafe {
            let com = CoInitializeEx(std::ptr::null(), COINIT_APARTMENTTHREADED as u32);
            // S_OK and S_FALSE, which means already initialized, are both fine. Anything
            // else is not.
            if com < 0 {
                return Err("Could not initialize COM for the Open with dialog.".into());
            }

            let info = OPENASINFO {
                pcszFile: file.as_ptr(),
                pcszClass: std::ptr::null(),
                oaifInFlags: OAIF_EXEC | OAIF_ALLOW_REGISTRATION,
            };

            let hresult = SHOpenWithDialog(std::ptr::null_mut() as HWND, &info);
            CoUninitialize();

            // The user canceling is an answer rather than a failure to report.
            const HRESULT_CANCELED: i32 = -2147023673; // 0x800704C7
            if hresult < 0 && hresult != HRESULT_CANCELED {
                return Err(format!("The Open with dialog failed (0x{hresult:08X})."));
            }
        }

        Ok(())
    }

    /// Open the containing folder with the item selected, in whatever file manager this
    /// machine uses.
    ///
    /// It must not go back to `explorer.exe /select,`. Naming a program decides which file
    /// manager answers, because an Explorer replacement takes over the shell's own reveal:
    /// with Directory Opus 13 holding the default `Folder` verb on a Windows 10 host, the
    /// API below opened Opus at the folder with the file selected and
    /// `explorer.exe /select,` opened Windows Explorer. `Command::arg` also quotes an
    /// argument containing a space, so `/select,C:\Media\Some Show\e01.mkv` reached Explorer
    /// as one quoted token, which it reads as neither a switch nor a path, and it opened the
    /// user's Documents folder with nothing selected.
    ///
    /// Passing zero items alongside the file's own id list selects that one item in its
    /// parent, so nothing here computes a parent directory.
    ///
    /// COM is initialized on this thread, as in `open_with` above, because this runs on a
    /// blocking pool thread that has no apartment of its own.
    pub fn reveal(path: &Path) -> Result<(), String> {
        let file = wide(path);

        unsafe {
            let com = CoInitializeEx(std::ptr::null(), COINIT_APARTMENTTHREADED as u32);
            // S_OK and S_FALSE, meaning already initialized, are both fine.
            if com < 0 {
                return Err("Could not initialize COM to show the file.".into());
            }

            // SHParseDisplayName rather than ILCreateFromPathW. ILCreateFromPathW returns
            // NULL for a `\\?\UNC\` path, and a network-mounted library is most of this one.
            // It is the NULL that killed the window when tauri-plugin-drag unwrapped it; see
            // Cargo.toml.
            let mut pidl = std::ptr::null_mut();
            let parsed =
                SHParseDisplayName(file.as_ptr(), std::ptr::null_mut(), &mut pidl, 0, std::ptr::null_mut());
            if parsed < 0 {
                CoUninitialize();

                return Err(format!("Windows could not read that path (0x{parsed:08X})."));
            }

            let shown = SHOpenFolderAndSelectItems(pidl, 0, std::ptr::null(), 0);
            ILFree(pidl);
            CoUninitialize();

            if shown < 0 {
                return Err(format!("The file manager could not show the file (0x{shown:08X})."));
            }
        }

        Ok(())
    }
}

#[cfg(target_os = "linux")]
mod platform {
    use super::*;
    use std::ffi::OsStr;
    use std::fs::File;
    use std::io::{Error, ErrorKind};
    use std::os::unix::ffi::OsStrExt;
    use std::process::{Command, Stdio};

    /// A file whose type no app handles gets the picker Open With shows, as a double-click in
    /// Dolphin or Files does. `xdg-open` reports exit status 4 both for that and for an app
    /// that failed, so the desktop's default for the type tells them apart.
    pub fn open(window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        readable(path)?;

        let opened = xdg_open(path.as_os_str());
        if opened.is_err() && !has_default_app(path) {
            return open_with(window, path);
        }

        opened
    }

    /// Whether the desktop names an app for the file's type. A machine without `xdg-mime`
    /// answers yes, so the failure is reported as it was.
    fn has_default_app(path: &Path) -> bool {
        let Some(kind) = xdg_mime(&["query", "filetype"], path.as_os_str()) else {
            return true;
        };

        xdg_mime(&["query", "default"], kind.as_ref()).is_some()
    }

    /// The type the desktop gives the file, which is the one `xdg-open` picks a program by.
    ///
    /// An Xfce desktop without the `gio` command makes `xdg-mime` answer nothing while
    /// `exo-open` still types the file through the GIO library, so `mimetype`, which reads the
    /// same rules, follows. `file` reads rules of its own and counts only outside a desktop
    /// session, as in `App\Core\Process\XdgMimeTypeLookup`.
    pub fn desktop_type(path: &Path) -> Option<String> {
        xdg_mime(&["query", "filetype"], path.as_os_str())
            .or_else(|| first_answer("mimetype", &["--brief", "--dereference"], path))
            .or_else(|| {
                if in_session() {
                    return None;
                }
                first_answer("file", &["--brief", "--dereference", "--mime-type"], path)
            })
    }

    /// Whether the window's environment names a desktop or a display, which a window always has.
    pub fn in_session() -> bool {
        crate::program_files::is_desktop_session(|name| std::env::var(name).ok())
    }

    fn first_answer(program: &str, args: &[&str], path: &Path) -> Option<String> {
        let output = Command::new(program)
            .args(args)
            .arg(path)
            .stderr(Stdio::null())
            .output()
            .ok()?;

        output.status.success().then(|| first_line(&output.stdout)).flatten()
    }

    fn xdg_mime(args: &[&str], subject: &OsStr) -> Option<String> {
        let output = Command::new("xdg-mime")
            .args(args)
            .arg(subject)
            .stderr(Stdio::null())
            .output()
            .ok()?;

        output.status.success().then(|| first_line(&output.stdout)).flatten()
    }

    pub fn open_url(url: &str) -> Result<(), String> {
        xdg_open(url.as_ref())
    }

    /// It waits for `xdg-open`, so the child is reaped and its failure reaches the page.
    fn xdg_open(target: &OsStr) -> Result<(), String> {
        let status = Command::new("xdg-open")
            .arg(target)
            .status()
            .map_err(|error| format!("Could not run xdg-open: {error}"))?;

        if status.success() {
            return Ok(());
        }

        Err(format!(
            "Could not open {}: xdg-open reported {status}.",
            target.to_string_lossy()
        ))
    }

    /// The desktop portal's picker, else GTK's. The portal shows the desktop's own, and GTK's
    /// serves a machine with no portal.
    pub fn open_with(window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        let file = readable(path)?;

        let asked = crate::open_with::ask_portal(&crate::open_with::parent_handle(window), &file);
        if let Err(reason) = asked {
            eprintln!("[shell] the desktop portal did not answer: {reason}");

            return crate::open_with::ask_gtk(window, path);
        }

        Ok(())
    }

    /// org.freedesktop.FileManager1 is honored by Nautilus, Dolphin, Nemo and Thunar. The
    /// fallback opens the containing directory without selecting the item.
    ///
    /// `--print-reply` makes `dbus-send` wait for the answer. Without it the exit code is 0
    /// whether or not anything owns the name, so the fallback never runs.
    pub fn reveal(path: &Path) -> Result<(), String> {
        readable(path)?;

        let shown = Command::new("dbus-send")
            .args([
                "--session",
                "--print-reply",
                "--dest=org.freedesktop.FileManager1",
                "--type=method_call",
                "/org/freedesktop/FileManager1",
                "org.freedesktop.FileManager1.ShowItems",
            ])
            .arg(format!("array:string:{}", file_uri(path)))
            .arg("string:")
            .stdout(Stdio::null())
            .status();

        if matches!(shown, Ok(status) if status.success()) {
            return Ok(());
        }

        xdg_open(path.parent().unwrap_or(path).as_os_str())
    }

    /// The `file://` URI of a path, with every byte but the unreserved ones and `/` encoded.
    ///
    /// Encoding `,` matters as much as space and `#`, because `dbus-send` splits an `array:`
    /// argument at each comma. A path is bytes rather than text, so this works on the bytes.
    pub(super) fn file_uri(path: &Path) -> String {
        let mut uri = String::from("file://");
        for &byte in path.as_os_str().as_bytes() {
            match byte {
                b'/' | b'-' | b'.' | b'_' | b'~' => uri.push(char::from(byte)),
                _ if byte.is_ascii_alphanumeric() => uri.push(char::from(byte)),
                _ => uri.push_str(&format!("%{byte:02X}")),
            }
        }

        uri
    }

    /// The first line of a tool's answer, or `None` when it answered nothing. `xdg-mime query
    /// default` prints an empty line, not an error, for a type with no app.
    pub(super) fn first_line(output: &[u8]) -> Option<String> {
        let line = String::from_utf8_lossy(output).lines().next()?.trim().to_string();

        (!line.is_empty()).then_some(line)
    }

    /// Opens the file, which is the check that this account can read it, ACLs included.
    ///
    /// The window runs as the signed-in user and the Server as `tabularr`, so a row the Server
    /// lists can be one this account cannot read. Each caller runs on a blocking pool thread,
    /// so a dead mount holds that thread rather than the window.
    fn readable(path: &Path) -> Result<File, String> {
        File::open(path).map_err(|error| refusal(path, &error))
    }

    /// The sentence the page shows, which names the path and the permission that is missing.
    fn refusal(path: &Path, error: &Error) -> String {
        let file = path.display();

        match error.kind() {
            ErrorKind::PermissionDenied => match closed_folder(path, is_denied) {
                Some(folder) => format!(
                    "Your account has no execute permission on the folder {}, so it cannot read {file}.",
                    folder.display()
                ),
                None => format!("Your account has no read permission on {file}."),
            },
            ErrorKind::NotFound => format!("This file is not there: {file}"),
            _ => format!("Could not read {file}: {error}"),
        }
    }

    fn is_denied(step: &Path) -> bool {
        matches!(std::fs::metadata(step), Err(error) if error.kind() == ErrorKind::PermissionDenied)
    }

    /// The folder this account cannot enter on the way to `path`, walking down from the root.
    ///
    /// A stat that is denied means the folder above it has no execute permission for this
    /// account.
    pub(super) fn closed_folder(path: &Path, denied: impl Fn(&Path) -> bool) -> Option<PathBuf> {
        let steps: Vec<&Path> = path.ancestors().collect();
        let first = steps.into_iter().rev().find(|step| denied(step))?;

        first.parent().map(Path::to_path_buf)
    }
}

/// The macOS arms: `open` for a file, a link and a reveal, and Open With's app menu, which lists
/// the apps Finder's Open With lists. Each waits for `open`, so its failure reaches the page.
#[cfg(target_os = "macos")]
mod platform {
    use super::*;
    use std::process::Command;

    use crate::appkit::OpenWithChoice;

    /// A file whose type no app opens gets Open With's menu, as Finder offers to choose an app.
    pub fn open(window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        present(path)?;

        if run_open(&[path.as_os_str()]).is_ok() {
            return Ok(());
        }

        open_with(window, path)
    }

    pub fn open_url(url: &str) -> Result<(), String> {
        run_open(&[url.as_ref()])
    }

    /// The menu runs on the main thread, and this pool thread waits for the choice.
    pub fn open_with(window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
        present(path)?;

        let (answer, answered) = std::sync::mpsc::channel();
        let target = path.to_path_buf();
        window
            .run_on_main_thread(move || {
                let _ = answer.send(crate::appkit::ask_open_with(&target));
            })
            .map_err(|error| error.to_string())?;
        let choice = answered
            .recv()
            .map_err(|_| String::from("The Open With menu closed without an answer."))??;

        let app = match choice {
            OpenWithChoice::Nothing => return Ok(()),
            OpenWithChoice::App(app) => app,
            OpenWithChoice::Other => match pick_app(window) {
                Some(app) => app,
                None => return Ok(()),
            },
        };

        run_open(&["-a".as_ref(), app.as_os_str(), path.as_os_str()])
    }

    /// Other...: an app from the Applications folder, through the open panel, as Finder's
    /// Choose Application does. `None` is Cancel.
    fn pick_app(window: &tauri::WebviewWindow) -> Option<PathBuf> {
        use tauri_plugin_dialog::DialogExt;

        window
            .dialog()
            .file()
            .set_title("Choose an app")
            .set_directory("/Applications")
            .add_filter("Apps", &["app"])
            .blocking_pick_file()
            .and_then(|picked| picked.into_path().ok())
    }

    /// Finder with the file selected.
    pub fn reveal(path: &Path) -> Result<(), String> {
        present(path)?;

        run_open(&["-R".as_ref(), path.as_os_str()])
    }

    fn run_open(args: &[&std::ffi::OsStr]) -> Result<(), String> {
        let output = Command::new("/usr/bin/open")
            .args(args)
            .output()
            .map_err(|error| format!("Could not run open: {error}"))?;
        if output.status.success() {
            return Ok(());
        }

        let said = String::from_utf8_lossy(&output.stderr).trim().to_string();
        Err(if said.is_empty() { format!("macOS could not open it ({}).", output.status) } else { said })
    }

    /// The sentence for a path this account cannot reach, before `open` says less.
    fn present(path: &Path) -> Result<(), String> {
        match std::fs::metadata(path) {
            Ok(_) => Ok(()),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => {
                Err(format!("This file is not there: {}", path.display()))
            }
            Err(error) if error.kind() == std::io::ErrorKind::PermissionDenied => Err(format!(
                "Your account cannot reach {}. If it is on another disk, allow Tabularr in {}.",
                path.display(),
                crate::text::navigation_path(&["System Settings", "Privacy & Security", "Files and Folders"])
            )),
            Err(error) => Err(format!("Could not read {}: {error}", path.display())),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The OS opener runs whatever program registered a scheme, so only the web and mail reach it.
    #[test]
    fn only_web_and_mail_links_are_handed_on() {
        for url in ["https://www.imdb.com/title/tt0111161/", "http://192.0.2.10:8989/", "mailto:someone@example.com"] {
            assert!(is_handed_on(&url.parse().expect("a valid URL")), "{url} is handed on");
        }
        for url in [
            "ms-settings:about",
            "search-ms:query=x",
            "ms-msdt:/id",
            "s66mark:nav-test",
            "file:///C:/Windows/System32/calc.exe",
            "javascript:alert(1)",
            "tabularr-shell:still-running-notice-off",
            "ftp://example.com/",
        ] {
            assert!(!is_handed_on(&url.parse().expect("a valid URL")), "{url} is dropped");
        }
    }

    #[test]
    fn empty_and_relative_paths_are_refused() {
        assert!(validated("").is_err());
        assert!(validated("   ").is_err());
        assert!(validated("relative/file.mkv").is_err());
    }

    #[test]
    fn absolute_paths_are_accepted_without_touching_the_disk() {
        // The path does not exist, because validated() must not stat. A dead network mount
        // blocks the caller for the SMB timeout.
        #[cfg(windows)]
        let path = "Z:\\definitely\\not\\here.mkv";
        #[cfg(any(target_os = "linux", target_os = "macos"))]
        let path = "/definitely/not/here.mkv";

        assert!(validated(path).is_ok());
    }

    #[test]
    fn surrounding_whitespace_is_trimmed() {
        #[cfg(windows)]
        let path = "  C:\\media\\film.mkv  ";
        #[cfg(any(target_os = "linux", target_os = "macos"))]
        let path = "  /media/film.mkv  ";

        let resolved = validated(path).unwrap();
        assert!(!resolved.to_string_lossy().starts_with(' '));
    }

    /// The forward-slash UNC path is the one that broke. It reaches this process untouched,
    /// because the page cannot tell it from a POSIX path, `ShellExecuteW` opens it, and
    /// `explorer.exe /select,` opens Documents instead.
    #[cfg(windows)]
    #[test]
    fn windows_paths_reach_the_os_with_native_separators() {
        let unc = validated("//RaiDrive-Administrator/media/Videos/film.mkv").unwrap();
        assert_eq!(
            unc.to_string_lossy(),
            "\\\\RaiDrive-Administrator\\media\\Videos\\film.mkv",
            "A forward-slash UNC path must reach explorer.exe backslash-spelled.",
        );

        // The app builds drive-rooted paths with "/" as well.
        let drive = validated("F:/Youtube/clip.mkv").unwrap();
        assert_eq!(drive.to_string_lossy(), "F:\\Youtube\\clip.mkv");

        // An already-native path is unchanged.
        let native = validated("\\\\nas\\media\\film.mkv").unwrap();
        assert_eq!(native.to_string_lossy(), "\\\\nas\\media\\film.mkv");
    }

    /// The rewrite does not run off Windows, where "\" is a legal filename character and it
    /// would corrupt real names rather than fix them.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn posix_backslashes_are_left_alone_because_they_are_filename_characters() {
        let odd = validated("/media/a\\b.mkv").unwrap();
        assert_eq!(odd.to_string_lossy(), "/media/a\\b.mkv");
    }

    /// A space, a `#` and a comma each reach the file manager as a different path unencoded.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_file_uri_encodes_every_byte_a_uri_or_dbus_send_would_read() {
        let uri = platform::file_uri(Path::new("/media/Show #1, The/100% a b.mkv"));
        assert_eq!(uri, "file:///media/Show%20%231%2C%20The/100%25%20a%20b.mkv");

        let accented = platform::file_uri(Path::new("/media/Am\u{e9}lie.mkv"));
        assert_eq!(accented, "file:///media/Am%C3%A9lie.mkv");
    }

    /// A Linux filename is bytes, and one that is not UTF-8 still names a file.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_file_uri_keeps_a_name_that_is_not_utf8() {
        use std::os::unix::ffi::OsStrExt;

        let name = std::ffi::OsStr::from_bytes(b"/media/caf\xe9.mkv");
        assert_eq!(platform::file_uri(Path::new(name)), "file:///media/caf%E9.mkv");
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn the_closed_folder_is_the_one_above_the_first_denied_step() {
        let path = Path::new("/srv/private/season/film.mkv");
        let below_private = |step: &Path| step.starts_with("/srv/private/season");

        assert_eq!(
            platform::closed_folder(path, below_private),
            Some(PathBuf::from("/srv/private"))
        );
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn an_empty_answer_from_xdg_mime_names_no_app() {
        assert_eq!(platform::first_line(b"\n"), None);
        assert_eq!(platform::first_line(b""), None);
        assert_eq!(
            platform::first_line(b"org.gnome.Totem.desktop\n"),
            Some("org.gnome.Totem.desktop".into())
        );
        assert_eq!(
            platform::first_line(b"video/x-matroska\nignored\n"),
            Some("video/x-matroska".into())
        );
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn no_folder_is_closed_when_every_step_answers() {
        assert_eq!(platform::closed_folder(Path::new("/srv/film.mkv"), |_| false), None);
    }

    /// A panic on the async runtime is survivable, so a command that fails is not a window
    /// that closes.
    ///
    /// It buys nothing on the main thread, where the drag crash lived. A panic inside
    /// `run_on_main_thread` is inside tao's event-loop callback, across a C ABI frame, and
    /// aborts whatever the profile says. That is why `drag_out.rs` is written not to panic
    /// rather than protected by this. See the `panic` setting in Cargo.toml.
    ///
    /// If the profile returns to abort, this test aborts the runner rather than failing.
    #[test]
    fn a_panic_does_not_take_the_process_down() {
        let caught = std::panic::catch_unwind(|| {
            std::panic::set_hook(Box::new(|_| {}));
            panic!("a dependency's unwrap");
        });
        let _ = std::panic::take_hook();

        assert!(caught.is_err(), "The panic should have been caught, not swallowed.");
    }

    /// `launch_program` refuses a program that is not there, rather than letting
    /// `std::process::Command` try and fail inside `spawn_blocking` with a less specific error.
    #[test]
    fn launch_program_fails_when_the_program_does_not_exist() {
        let dir = std::env::temp_dir().join(format!("tabularr-launch-program-missing-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let file = dir.join("film.mkv");
        std::fs::write(&file, b"").unwrap();

        let result = launch_program(&dir.join("does-not-exist.exe"), &file);

        assert!(result.is_err());
        std::fs::remove_dir_all(&dir).ok();
    }

    /// `Command::new(program).arg(file)` is a stdlib guarantee against shell reinterpretation,
    /// not something this test re-proves; what this proves is that `launch_program` reaches a
    /// real OS process at all, with a file path a shell would have split or redirected on
    /// (spaces, parentheses, an `&`) handed through as one argument rather than rejected.
    #[cfg(windows)]
    #[test]
    fn launch_program_spawns_a_real_program_with_an_unshelled_path() {
        let dir = std::env::temp_dir().join(format!("tabularr-launch-program-real-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let file = dir.join("la (demo) & more.mkv");
        std::fs::write(&file, b"").unwrap();

        // attrib.exe with no flags reports the file's attributes and changes nothing; it is
        // present on every Windows install and returns quickly without a window. The
        // directory is left behind rather than removed here: launch_program only spawns, so
        // attrib is still reading the file after this call returns, and deleting out from
        // under it is a race this test does not need to run.
        let result = launch_program(Path::new(r"C:\Windows\System32\attrib.exe"), &file);

        assert!(result.is_ok(), "{result:?}");
    }

    /// A launched program is waited for once it exits, so closing it leaves no zombie in the
    /// shell's process table. Before, Debian 13 showed one `<defunct>` per file opened.
    #[cfg(unix)]
    #[test]
    fn a_launched_program_is_reaped_when_it_exits() {
        // macOS keeps `true` in /usr/bin alone, and Linux in both.
        let mut command = std::process::Command::new("/usr/bin/true");
        command.arg("/dev/null");

        let reaper = spawn_and_reap(command).expect("/usr/bin/true starts");

        reaper.join().expect("the reaper waits for the child and returns");
    }

    #[test]
    fn only_a_picked_program_is_accepted_and_only_until_an_app_takes_it() {
        let picked = PickedPrograms::default();
        let program = Path::new("/usr/bin/vlc");
        assert!(!picked.was_picked(program));

        picked.remember(program);
        assert!(picked.was_picked(program));
        assert!(!picked.was_picked(Path::new("/bin/sh")));

        picked.forget(program);
        assert!(!picked.was_picked(program));
    }
}
