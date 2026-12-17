//! What the window opens: a folder, or a file whose type is on the server's list.
//!
//! It mirrors `App\Library\Extensions\OpenableFiles` and the folder names of
//! `App\Core\Files\ProgramFiles` on the server, and `OpenableFilesTest` and `ProgramFilesTest`
//! fail when the lists differ. The page may name a library file for the shell to open, and a
//! file of any other type, a program among them, is refused.
//! See docs/DESKTOP.md "Open, Open With and reveal".
//!
//! On Linux the desktop's own type lookup must also name a type the window opens, because
//! `xdg-open` picks the program by that type, and a file whose extension has no glob is typed
//! by its content. A file the desktop types as unknown bytes goes to the Open With picker. The four
//! type lists mirror `App\Core\Process\DesktopFileTypes`, and `DesktopFileTypesTest` fails when
//! they differ. The session lists mirror `App\Core\Process\XdgMimeTypeLookup`, and
//! `XdgMimeTypeLookupTest` fails when they differ.

use std::ffi::OsStr;
use std::path::Path;

/// Video, audio, subtitle, image and text extensions, in the server's order.
pub const OPENABLE_EXTENSIONS: &[&str] = &[
    "mkv", "mp4", "m4v", "mov", "avi", "webm", "wmv", "wmx", "asf", "flv", "f4v", "ts", "mts", "m2ts",
    "vob", "mpg", "mpeg", "m2v", "divx", "xvid", "rm", "rmvb", "3gp", "3g2", "ogv", "dv",
    "mp3", "flac", "aac", "ogg", "opus", "wav", "aiff", "aif", "alac", "m4a", "wma", "mka", "oga",
    "ra", "dts", "ac3", "eac3", "truehd", "wv", "ape", "mp2", "mpc", "spx", "tak", "ofr", "m4b",
    "aifc", "dsf",
    "srt", "ass", "ssa", "vtt", "sub", "idx", "sup", "pgs", "smi", "sbv", "dfxp", "ttml", "lrc",
    "jpg", "jpeg", "png", "webp", "gif", "tiff", "tif", "bmp", "avif", "heic", "heif", "jxl",
    "nfo", "txt", "log", "sfv", "md5", "sha1", "sha256",
];

/// The folder name extensions macOS runs or installs as a program bundle when someone opens
/// the folder.
pub const BUNDLE_EXTENSIONS: &[&str] = &[
    "action", "app", "appex", "bundle", "component", "framework", "kext", "mdimporter", "mpkg",
    "osax", "pkg", "plugin", "prefpane", "qlgenerator", "saver", "scptd", "service", "wdgt",
    "workflow", "xpc",
];

/// The type families whose members open on Linux.
pub const OPENABLE_TYPE_FAMILIES: &[&str] = &["video/", "audio/", "image/"];

/// The image types refused anyway, because SVG runs script and EPS is a PostScript program.
pub const SCRIPTABLE_TYPES: &[&str] = &[
    "image/svg+xml", "image/svg+xml-compressed", "image/x-eps", "image/x-bzeps", "image/x-gzeps",
];

/// The types outside the families that open on Linux.
pub const OPENABLE_TYPES: &[&str] = &[
    "inode/directory", "text/plain", "text/x-nfo", "text/x-log",
    "application/x-subrip", "text/x-ssa", "text/vtt", "text/x-microdvd", "text/x-mpsub", "text/x-subviewer",
    "text/x-mpl2", "text/x-lrc",
    "application/ogg", "application/x-ogg", "application/vnd.ms-asf", "application/vnd.rn-realmedia",
    "application/vnd.rn-realmedia-vbr", "application/x-matroska",
];

/// The types a desktop gives a file it does not recognize, as it gives a PGS `.sup`.
pub const UNRECOGNIZED_TYPES: &[&str] = &["application/octet-stream"];

/// The desktops xdg-utils hands to their own type reader, matched case-insensitively against the
/// start of each `:`-separated name in `XDG_CURRENT_DESKTOP` and `DESKTOP_SESSION`.
pub const DESKTOP_NAMES: &[&str] = &[
    "cinnamon", "x-cinnamon", "deepin", "enlightenment", "gnome", "kde", "lubuntu", "lxde", "lxqt",
    "mate", "xfce",
];

/// The variables whose presence means a desktop session, a display among them.
pub const SESSION_VARIABLES: &[&str] = &[
    "KDE_FULL_SESSION", "GNOME_DESKTOP_SESSION_ID", "MATE_DESKTOP_SESSION_ID", "LXQT_SESSION_CONFIG",
    "DISPLAY", "WAYLAND_DISPLAY",
];

/// What the page is told when it names a file or folder the window does not open.
pub const REFUSAL: &str = "Tabularr can't open this kind of file. Show it in the file manager instead.";

/// The path, or the refusal when the window does not open it.
///
/// Windows opens `run.cmd\.` as `run.cmd`, a link opens its target, and a short name such as
/// `RUN~1.MKV` hides a long extension, so the name as given and the real name must both pass.
/// It reads the disk, so a caller runs it off the async runtime.
pub fn refuse_unopenable(path: &Path) -> Result<(), String> {
    let folder = path.is_dir();
    let real = std::fs::canonicalize(path).ok();
    let opens = [Some(path), real.as_deref()]
        .into_iter()
        .flatten()
        .all(|judged| name_opens(judged.file_name(), folder));

    if opens { Ok(()) } else { Err(REFUSAL.into()) }
}

/// What the window does with a file of the type the desktop gives it.
#[derive(Debug, PartialEq, Eq)]
#[cfg_attr(not(target_os = "linux"), allow(dead_code))]
pub enum ByType {
    /// A listed type, which opens in the desktop's program for it.
    Open,
    /// A file the desktop says it does not recognize, which goes to the Open With picker.
    Choose,
}

/// The step for a file the desktop types as `kind`, or the refusal for a type the window does
/// not open. No type at all is refused, because no lookup could be asked. A file the desktop
/// does not recognize goes to the picker only `in_session`, because no picker shows without
/// one. Linux asks it before every Open and Open With.
#[cfg_attr(not(target_os = "linux"), allow(dead_code))]
pub fn judge_type(kind: Option<&str>, in_session: bool) -> Result<ByType, String> {
    match kind {
        None => Err(REFUSAL.into()),
        Some(kind) if UNRECOGNIZED_TYPES.contains(&normalized(kind).as_str()) => {
            if in_session { Ok(ByType::Choose) } else { Err(REFUSAL.into()) }
        }
        Some(kind) if type_opens(kind) => Ok(ByType::Open),
        Some(_) => Err(REFUSAL.into()),
    }
}

/// Whether the environment `var` reads names a desktop or a display.
///
/// A desktop xdg-utils does not name, such as sway, still counts. There `xdg-mime` already
/// answers through `mimetype` or `file`, so leaving `file` out changes nothing.
#[cfg_attr(not(target_os = "linux"), allow(dead_code))]
pub fn is_desktop_session(var: impl Fn(&str) -> Option<String>) -> bool {
    if SESSION_VARIABLES.iter().any(|name| var(name).is_some_and(|value| !value.is_empty())) {
        return true;
    }
    let named = format!(
        "{}:{}",
        var("XDG_CURRENT_DESKTOP").unwrap_or_default(),
        var("DESKTOP_SESSION").unwrap_or_default()
    )
    .to_lowercase();

    named
        .split(':')
        .any(|name| DESKTOP_NAMES.iter().any(|desktop| name.trim().starts_with(desktop)))
}

/// A type without parameters such as `charset`, in lower case.
fn normalized(kind: &str) -> String {
    kind.split(';').next().unwrap_or_default().trim().to_ascii_lowercase()
}

/// Whether a file the desktop types as `kind` opens. Parameters such as `charset` are ignored.
pub fn type_opens(kind: &str) -> bool {
    let kind = normalized(kind);
    if OPENABLE_TYPES.contains(&kind.as_str()) {
        return true;
    }
    if SCRIPTABLE_TYPES.contains(&kind.as_str()) {
        return false;
    }

    OPENABLE_TYPE_FAMILIES
        .iter()
        .any(|family| kind.len() > family.len() && kind.starts_with(family))
}

/// A folder with no name of its own is a root, and a file with none names nothing to open.
fn name_opens(name: Option<&OsStr>, folder: bool) -> bool {
    match name.map(OsStr::to_string_lossy) {
        None => folder,
        Some(name) if folder => !is_program_folder(&name),
        Some(name) => is_openable_file(&name),
    }
}

/// Whether a file named `name` opens: every reading of it ends in a listed extension.
pub fn is_openable_file(name: &str) -> bool {
    readings(name)
        .iter()
        .all(|reading| OPENABLE_EXTENSIONS.contains(&extension_of(reading).as_str()))
}

/// Whether a folder named `name` opens as a program: a macOS bundle or a Windows class id
/// folder, `name.{CLSID}`.
pub fn is_program_folder(name: &str) -> bool {
    readings(name).iter().any(|reading| {
        is_class_id_folder(reading) || BUNDLE_EXTENSIONS.contains(&extension_of(reading).as_str())
    })
}

/// The name as Linux and macOS open it, then as Windows opens it, read as the server reads
/// it: as given, without trailing dots and spaces, and again without what follows a colon.
/// Linux and macOS keep `Film.mkv.` as given, with no extension.
fn readings(name: &str) -> [String; 3] {
    let before_colon = name.split(':').next().unwrap_or(name);

    [
        name.to_string(),
        name.trim_end_matches(['.', ' ']).to_string(),
        before_colon.trim_end_matches(['.', ' ']).to_string(),
    ]
}

fn extension_of(reading: &str) -> String {
    reading
        .rsplit_once('.')
        .map(|(_, extension)| extension.to_ascii_lowercase())
        .unwrap_or_default()
}

fn is_class_id_folder(reading: &str) -> bool {
    let Some(class_id) = reading
        .rsplit_once('.')
        .and_then(|(_, extension)| extension.strip_prefix('{'))
        .and_then(|rest| rest.strip_suffix('}'))
    else {
        return false;
    };
    let groups: Vec<&str> = class_id.split('-').collect();

    groups.len() == 5
        && groups
            .iter()
            .zip([8, 4, 4, 4, 12])
            .all(|(group, length)| group.len() == length && group.chars().all(|c| c.is_ascii_hexdigit()))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_media_subtitle_image_or_text_file_opens() {
        for name in [
            "Film.mkv", "FILM.MKV", "Song.flac", "Film.en.srt", "poster.jpg", "movie.nfo", "notes.txt",
            "The.exe.Files.2020.mkv", "Film.mkv:x.mkv",
        ] {
            assert!(is_openable_file(name), "{name} opens");
        }
    }

    #[test]
    fn any_other_file_does_not() {
        for name in [
            "setup.exe", "RUN.CMD", "x.chm", "x.diagcab", "README", "run", ".bashrc", "Film.mkv.exe",
            "Film.mkv.", "Film.mkv  ", "note.txt.",
            "run.cmd::$DATA", "Film.mkv:x.cmd", "Film.mkv:Zone.Identifier", "page.html", "x.svg", "",
            "x.{ED7BA470-8E54-465E-825C-99712043E01C}",
        ] {
            assert!(!is_openable_file(name), "{name} does not open");
        }
    }

    #[test]
    fn a_bundle_or_class_id_folder_is_a_program() {
        for name in [
            "Player.app", "PLAYER.APP", "x.pkg", "x.mpkg", "x.workflow", "x.prefPane", "Player.app.",
            "x.{ED7BA470-8E54-465E-825C-99712043E01C}", "x.{ed7ba470-8e54-465e-825c-99712043e01c}",
        ] {
            assert!(is_program_folder(name), "{name} is a program");
        }
    }

    #[test]
    fn an_ordinary_folder_is_not() {
        for name in ["Season 1", "Dune (2021)", "Mr. Robot", "x.{2019}", "x.{ED7BA470-8E54-465E}", "Movies.mkv", ""] {
            assert!(!is_program_folder(name), "{name} is not a program");
        }
    }

    #[test]
    fn a_folder_above_does_not_decide() {
        assert!(name_opens(Path::new("/media/run.sh/Film.mkv").file_name(), false));
        assert!(!name_opens(Path::new("/media/Films/run.sh").file_name(), false));
    }

    #[test]
    fn a_root_opens_as_a_folder_and_names_no_file() {
        assert!(name_opens(None, true));
        assert!(!name_opens(None, false));
    }

    #[test]
    fn the_refusal_names_no_path() {
        assert_eq!(refuse_unopenable(Path::new("/media/run.sh")), Err(REFUSAL.to_string()));
        assert_eq!(refuse_unopenable(Path::new("/media/Film.mkv")), Ok(()));
    }

    #[test]
    fn a_media_subtitle_image_text_or_folder_type_opens() {
        for kind in [
            "video/x-matroska", "video/mp2t", "audio/flac", "audio/x-ms-asx", "image/jpeg", "image/png",
            "text/plain", "text/plain; charset=utf-8", "TEXT/X-NFO", "text/x-log", "application/x-subrip",
            "text/x-ssa", "text/vtt", "text/x-lrc", "application/vnd.rn-realmedia", "inode/directory",
        ] {
            assert!(type_opens(kind), "{kind} opens");
            assert_eq!(judge_type(Some(kind), true), Ok(ByType::Open), "{kind} opens");
            assert_eq!(judge_type(Some(kind), false), Ok(ByType::Open), "{kind} opens without a session");
        }
    }

    #[test]
    fn a_web_page_a_program_or_a_scriptable_image_does_not() {
        for kind in [
            "text/html", "application/xhtml+xml", "application/xml", "text/xml", "image/svg+xml", "image/x-eps",
            "application/smil+xml", "text/vnd.trolltech.linguist", "application/x-executable",
            "application/x-shellscript", "application/x-desktop", "application/x-ms-dos-executable",
            "application/x-sami", "application/x-zerosize", "inode/symlink",
            "application/pdf", "video/", "image", "", "text/plain-ish",
        ] {
            assert!(!type_opens(kind), "{kind} does not open");
            assert_eq!(judge_type(Some(kind), true), Err(REFUSAL.to_string()), "{kind} does not open");
            assert_eq!(judge_type(Some(kind), false), Err(REFUSAL.to_string()), "{kind} does not open without a session");
        }
    }

    #[test]
    fn a_file_the_desktop_does_not_recognize_goes_to_the_picker() {
        assert_eq!(judge_type(Some("application/octet-stream"), true), Ok(ByType::Choose));
        assert_eq!(judge_type(Some("Application/Octet-Stream; x=y"), true), Ok(ByType::Choose));
        assert!(!type_opens("application/octet-stream"));
    }

    #[test]
    fn without_a_session_a_file_the_desktop_does_not_recognize_is_refused() {
        assert_eq!(judge_type(Some("application/octet-stream"), false), Err(REFUSAL.to_string()));
        assert_eq!(judge_type(Some("Application/Octet-Stream; x=y"), false), Err(REFUSAL.to_string()));
    }

    #[test]
    fn no_type_at_all_is_refused() {
        assert_eq!(judge_type(None, true), Err(REFUSAL.to_string()));
        assert_eq!(judge_type(None, false), Err(REFUSAL.to_string()));
    }

    fn environment(pairs: &'static [(&'static str, &'static str)]) -> impl Fn(&str) -> Option<String> {
        move |name| pairs.iter().find(|(key, _)| *key == name).map(|(_, value)| value.to_string())
    }

    #[test]
    fn a_named_desktop_or_a_display_is_a_session() {
        for pairs in [
            &[("XDG_CURRENT_DESKTOP", "XFCE")][..],
            &[("XDG_CURRENT_DESKTOP", "ubuntu:GNOME")],
            &[("XDG_CURRENT_DESKTOP", "KDE")],
            &[("DESKTOP_SESSION", "xfce")],
            &[("DESKTOP_SESSION", "Lubuntu")],
            &[("MATE_DESKTOP_SESSION_ID", "this-is-deprecated")],
            &[("DISPLAY", ":0")],
            &[("WAYLAND_DISPLAY", "wayland-1"), ("XDG_CURRENT_DESKTOP", "sway")],
        ] {
            assert!(is_desktop_session(environment(pairs)), "{pairs:?} is a session");
        }
    }

    #[test]
    fn no_desktop_and_no_display_is_no_session() {
        for pairs in [
            &[][..],
            &[("XDG_CURRENT_DESKTOP", "sway")],
            &[("DISPLAY", ""), ("XDG_CURRENT_DESKTOP", "")],
            &[("HOME", "/var/lib/tabularr"), ("PATH", "/usr/bin")],
        ] {
            assert!(!is_desktop_session(environment(pairs)), "{pairs:?} is no session");
        }
    }

    #[test]
    fn a_real_folder_opens_and_a_real_bundle_does_not() {
        let base = std::env::temp_dir().join(format!("tabularr-openable-{}", std::process::id()));
        let plain = base.join("Season 1");
        let bundle = base.join("Player.app");
        std::fs::create_dir_all(&plain).unwrap();
        std::fs::create_dir_all(&bundle).unwrap();

        let opened = (refuse_unopenable(&plain), refuse_unopenable(&bundle));
        let _ = std::fs::remove_dir_all(&base);

        assert_eq!(opened, (Ok(()), Err(REFUSAL.to_string())));
    }
}
