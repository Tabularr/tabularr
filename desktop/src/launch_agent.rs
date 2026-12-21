//! The macOS Server's launchd agent, which this window registers and starts.
//!
//! The Server runs as a per-user agent, `com.tabularr.tabularr.server`, in the signed-in user's
//! own launchd domain, so starting it asks no password. Its plist in `~/Library/LaunchAgents/`
//! is the Desktop shape, as the scheduled task is on Windows.
//!
//! The Server never runs from inside `Tabularr.app`. The agent outlives every window, and a
//! Server running from the bundle keeps Finder from replacing it, which measured as error -36
//! and a half-copied app. So the window copies `Contents/Resources/server` to a folder named for
//! the bundle's version and seal beside its settings, and registers the agent from that copy with
//! `deploy/macos/tabularr-agent.sh`. A new build copies and registers again, and the older
//! copies go once the agent has moved. See docs/DESKTOP.md "macOS".
//!
//! The Homebrew formula's `brew services` registers the same label. An agent another install
//! registered is left as it is, and the window shows that Server, as the Linux window shows the
//! system service.
//!
//! The agent's `KeepAlive` restarts a crash and leaves a clean exit down, so the stop is the
//! power-intent file every shape's supervisor reads, written by `Endpoint::request_shutdown`.

use std::path::{Path, PathBuf};
use std::process::Command;

/// The agent's label, which names its plist and its service in `launchctl`.
pub const LABEL: &str = "com.tabularr.tabularr.server";

/// The script that registers the agent, relative to the Server's program folder.
pub const AGENT_SCRIPT: &str = "deploy/macos/tabularr-agent.sh";

/// `launchctl`'s exit status for a service it has not loaded.
const NOT_LOADED: i32 = 113;

/// What the splash says when the app runs from somewhere the agent cannot outlive: its mounted
/// disk image, or the copy macOS runs a downloaded app from until it is moved.
pub const NOT_MOVED: &str = "Tabularr has to be in the Applications folder before it can start. Quit Tabularr, \
     drag it from the disk image or the Downloads folder into the Applications folder in Finder, and then open \
     it from the Applications folder.";

/// What the splash says when the bundle's seal does not hold, so its Server is not copied.
pub const DAMAGED: &str =
    "This copy of Tabularr is damaged. Download the disk image again and drag Tabularr to Applications.";

/// What the splash says when the Server's copy does not fit on the disk.
pub const NO_ROOM: &str =
    "There is not enough free space on this Mac to start Tabularr. Free up some space, and then click Start Server.";

/// Whether a refusal from [`start`] stays the same however long the window waits, because the
/// person has to move or download the app or free up space first. The splash then says it at once.
pub fn is_final(reason: &str) -> bool {
    reason == NOT_MOVED || reason == DAMAGED || reason == NO_ROOM
}

/// The plist the agent is registered with, under the user's home folder.
pub fn plist_path() -> Option<PathBuf> {
    let home = std::env::var_os("HOME").filter(|home| !home.is_empty())?;

    Some(plist_under(Path::new(&home)))
}

pub fn plist_under(home: &Path) -> PathBuf {
    home.join("Library").join("LaunchAgents").join(format!("{LABEL}.plist"))
}

/// Whether the agent's plist is in place.
pub fn is_registered() -> bool {
    plist_path().is_some_and(|path| path.is_file())
}

/// The Server this app carries, `Tabularr.app/Contents/Resources/server`, when it carries one.
///
/// A window built in a checkout carries none, and then registers nothing.
pub fn bundled_program() -> Option<PathBuf> {
    let exe = std::env::current_exe().ok()?;
    let program = program_beside(&exe)?;

    program.join(AGENT_SCRIPT).is_file().then_some(program)
}

/// The `Tabularr.app` this process runs from, when it carries a Server.
pub fn this_app() -> Option<PathBuf> {
    bundled_program()?.ancestors().nth(3).map(Path::to_path_buf)
}

/// `Contents/Resources/server` for an executable in `Contents/MacOS`.
pub fn program_beside(exe: &Path) -> Option<PathBuf> {
    let contents = exe.parent()?.parent()?;

    Some(contents.join("Resources").join("server"))
}

/// Whether a plist's text names this program folder. The script writes the folder into the
/// plist's arguments and environment, so a plist that does not name it belongs to another copy.
/// It matches the folder with a slash after it, so `0.1.0-1023` never matches `0.1.0-10237`.
pub fn names_program(plist: &str, program: &Path) -> bool {
    plist.contains(&format!("{}/", program.to_string_lossy()))
}

/// The user's own launchd domain.
fn domain() -> String {
    // SAFETY: getuid cannot fail and touches no memory.
    format!("gui/{}", unsafe { libc::getuid() })
}

/// Whether the app runs from a place that is gone once the window quits. A mounted disk image
/// is ejected, and macOS runs a downloaded app that was never moved from a random read-only
/// copy, which it calls translocation. The first open is refused there, so the Server is always
/// copied from the app the user keeps.
pub fn is_temporary(program: &Path) -> bool {
    let text = program.to_string_lossy();

    text.starts_with("/Volumes/") || text.contains("/AppTranslocation/")
}

/// Who registered the agent, read from its plist.
#[derive(Debug, PartialEq, Eq)]
pub enum Registrant {
    /// A copy of this app's, under its servers folder.
    ThisApp,
    /// Another install whose program is still in place, such as Homebrew's.
    Another,
    /// A program that is gone, or a plist that names none, which this app registers over.
    Nobody,
}

/// Read the plist's program folder, its `WorkingDirectory`, which the template and the Homebrew
/// formula both set. `has_server` says whether a folder still holds a Server.
pub fn registrant(plist: &str, servers: &Path, has_server: impl Fn(&Path) -> bool) -> Registrant {
    let Some(program) = registered_program(plist) else {
        return Registrant::Nobody;
    };
    if program.starts_with(servers) {
        return Registrant::ThisApp;
    }
    if has_server(&program) {
        return Registrant::Another;
    }

    Registrant::Nobody
}

/// The program folder a plist registers, its `WorkingDirectory`.
pub fn registered_program(plist: &str) -> Option<PathBuf> {
    plist_value(plist, "WorkingDirectory").map(|value| PathBuf::from(xml_text(&value)))
}

/// The text of an XML string, with the five entities a plist writer escapes.
fn xml_text(value: &str) -> String {
    value
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&apos;", "'")
        .replace("&amp;", "&")
}

/// Copy this app's Server out of the bundle and register the agent from the copy, unless the
/// agent already runs this build's copy or another install's Server.
///
/// An agent that `brew services` or another copy of the scripts registered is left alone, so
/// opening the app never swaps a Homebrew Server for its own, whose version may be older than
/// the data root. Stopping that agent with `brew services stop` hands the label back.
///
/// The copy keeps every file's quarantine flag, so Gatekeeper judges it as it judged the app.
/// It lands under a temporary name and is renamed into place, so a copy cut short is never
/// registered. Registering restarts the Server. It returns what to tell the user on a failure.
pub fn ensure_registered() -> Result<(), String> {
    let Some(bundled) = bundled_program() else {
        return Ok(());
    };
    if is_temporary(&bundled) {
        return Err(NOT_MOVED.into());
    }
    let Some(servers) = servers_folder() else {
        return Err("Tabularr Server could not be set up, because HOME is not set.".into());
    };
    let current = plist_path().and_then(|path| std::fs::read_to_string(path).ok());
    let has_server = |program: &Path| program.join("deploy").join("run-app.sh").is_file();
    if current.as_deref().is_some_and(|plist| registrant(plist, &servers, has_server) == Registrant::Another) {
        return Ok(());
    }
    let program = servers.join(copy_folder(&bundled));
    let copied = program.join(AGENT_SCRIPT).is_file();
    if copied && current.is_some_and(|plist| names_program(&plist, &program)) {
        record_app(&bundled, &program);
        crate::settings::point_sign_in_at_this_app();
        return Ok(());
    }

    if !copied {
        copy_server(&bundled, &program)?;
    }

    let output = Command::new("/bin/sh")
        .arg(program.join(AGENT_SCRIPT))
        .arg("install")
        .output()
        .map_err(|error| format!("Tabularr Server could not be set up ({error})."))?;
    if !output.status.success() {
        return Err(said(&output, "Tabularr Server could not be set up."));
    }

    remove_other_copies(&servers, &program);
    crate::settings::point_sign_in_at_this_app();

    Ok(())
}

/// Note the folder this app runs from in its Server's copy, as `tabularr-agent.sh` does when it
/// registers the agent.
///
/// The same build opened after it was moved, renamed, or copied to another folder registers
/// nothing, and Install Update replaces the app the copy names. A note that cannot be written
/// leaves the old one, which the Server follows by its inode.
fn record_app(bundled: &Path, program: &Path) {
    use std::os::unix::fs::MetadataExt;

    let Some(app) = bundled.ancestors().nth(3) else {
        return;
    };
    let Ok(folder) = std::fs::metadata(app) else {
        return;
    };
    let note = program.join("app-location");
    let text = format!("{}\n{} {}\n", app.display(), folder.dev(), folder.ino());
    if std::fs::read_to_string(&note).is_ok_and(|written| written == text) {
        return;
    }
    let partial = program.join("app-location.window");
    if std::fs::write(&partial, text).is_ok() {
        let _ = std::fs::rename(&partial, &note);
    }
}

/// The folder the Server's copies live in, beside the window's settings.
fn servers_folder() -> Option<PathBuf> {
    let home = std::env::var_os("HOME").filter(|home| !home.is_empty())?;

    Some(servers_under(Path::new(&home)))
}

pub fn servers_under(home: &Path) -> PathBuf {
    home.join("Library")
        .join("Application Support")
        .join(crate::settings::MAC_SHELL_ID)
        .join("server")
}

/// The copy's folder name, from the bundle's version, build and seal.
///
/// Two builds of one commit share a version and a build number, so the seal tells them apart.
/// `_CodeSignature/CodeResources` lists the hash of every file the signature covers, the Server's
/// included, so a rebuilt app with another Server never reuses the last one's copy.
fn copy_folder(bundled: &Path) -> String {
    let contents = bundled.parent().and_then(Path::parent);
    let read = |name: &str| contents.and_then(|contents| std::fs::read(contents.join(name)).ok()).unwrap_or_default();
    let info = String::from_utf8_lossy(&read("Info.plist")).into_owned();

    format!(
        "{}-{:016x}",
        folder_for(
            &plist_value(&info, "CFBundleShortVersionString").unwrap_or_default(),
            &plist_value(&info, "CFBundleVersion").unwrap_or_default(),
        ),
        seal_hash(&read("_CodeSignature/CodeResources")),
    )
}

/// FNV-1a over the seal's bytes, which names a copy and guards nothing.
pub fn seal_hash(bytes: &[u8]) -> u64 {
    bytes.iter().fold(0xcbf2_9ce4_8422_2325, |hash, byte| (hash ^ u64::from(*byte)).wrapping_mul(0x0100_0000_01b3))
}

/// A folder name such as `0.1.0-10237`. Anything but a digit or a dot becomes `_`, so a value
/// in the plist can never name a path outside the servers folder.
pub fn folder_for(version: &str, build: &str) -> String {
    let clean = |value: &str| -> String {
        let kept: String = value
            .chars()
            .map(|c| if c.is_ascii_digit() || c == '.' { c } else { '_' })
            .collect();
        if kept.chars().all(|c| c == '.') {
            "0".to_string()
        } else {
            kept
        }
    };

    format!("{}-{}", clean(version), clean(build))
}

/// Check the bundle's seal, then copy its Server to `program` through a temporary folder.
fn copy_server(bundled: &Path, program: &Path) -> Result<(), String> {
    let failed = |error: std::io::Error| format!("Tabularr Server could not be set up ({error}).");
    let Some(app) = bundled.parent().and_then(Path::parent).and_then(Path::parent) else {
        return Err(DAMAGED.into());
    };
    let verified = Command::new("/usr/bin/codesign")
        .args(["--verify", "--strict"])
        .arg(app)
        .output()
        .map_err(failed)?;
    if !verified.status.success() {
        return Err(DAMAGED.into());
    }

    let partial = program.with_extension("partial");
    let _ = std::fs::remove_dir_all(&partial);
    if let Some(parent) = program.parent() {
        std::fs::create_dir_all(parent).map_err(failed)?;
    }
    let copied = Command::new("/usr/bin/ditto").arg(bundled).arg(&partial).output().map_err(failed)?;
    if !copied.status.success() || !is_whole_copy(bundled, &partial) {
        let _ = std::fs::remove_dir_all(&partial);
        return Err(why_not_copied(&said(&copied, "Tabularr Server could not be copied out of Tabularr.app.")));
    }
    let _ = std::fs::remove_dir_all(program);

    std::fs::rename(&partial, program).map_err(failed)
}

/// What to tell the user when ditto, which said `complaint`, made no whole copy.
///
/// ditto writes a line for each file it could not copy, hundreds on a full disk, so one line
/// stands for all of them.
fn why_not_copied(complaint: &str) -> String {
    if complaint.contains("No space left on device") {
        return NO_ROOM.into();
    }

    complaint.lines().next().unwrap_or_default().into()
}

/// Whether `copy` holds every file and folder of `original`, each file at its full size.
///
/// On a nearly full disk ditto can leave out the files that do not fit and still succeed, measured
/// on macOS 27 with the Server's runtime. Such a copy would be registered and never made again.
fn is_whole_copy(original: &Path, copy: &Path) -> bool {
    let Ok(entries) = std::fs::read_dir(original) else {
        return false;
    };

    entries.into_iter().all(|entry| {
        let Ok(entry) = entry else {
            return false;
        };
        let there = copy.join(entry.file_name());
        let (Ok(wanted), Ok(found)) = (entry.metadata(), std::fs::symlink_metadata(&there)) else {
            return false;
        };
        if wanted.is_dir() {
            return found.is_dir() && is_whole_copy(&entry.path(), &there);
        }

        wanted.file_type() == found.file_type() && wanted.len() == found.len()
    })
}

/// Remove every other copy once the agent runs `keep`. A failure leaves a folder behind, which
/// the next upgrade tries again.
fn remove_other_copies(servers: &Path, keep: &Path) {
    let Ok(entries) = std::fs::read_dir(servers) else {
        return;
    };
    for entry in entries.flatten() {
        let path = entry.path();
        if path != keep && path.is_dir() {
            let _ = std::fs::remove_dir_all(&path);
        }
    }
}

/// The string after `<key>KEY</key>` in an XML property list.
pub fn plist_value(plist: &str, key: &str) -> Option<String> {
    let after = plist.split_once(&format!("<key>{key}</key>"))?.1;
    let value = after.split_once("<string>")?.1.split_once("</string>")?.0;

    Some(value.trim().to_string())
}

/// Start the agent, registering it first when it needs it.
///
/// It returns `Ok(None)` once launchd has the request, and `Ok(Some(...))` with what was said
/// when it refused, for the splash, which keeps polling the port either way.
pub fn start() -> std::io::Result<Option<String>> {
    if let Err(reason) = ensure_registered() {
        return Ok(Some(reason));
    }

    let service = format!("{}/{LABEL}", domain());
    let kicked = Command::new("/bin/launchctl").args(["kickstart", &service]).output()?;
    if kicked.status.success() {
        return Ok(None);
    }
    if kicked.status.code() != Some(NOT_LOADED) {
        return Ok(Some(said(&kicked, "macOS could not start Tabularr Server.")));
    }

    let Some(plist) = plist_path().filter(|path| path.is_file()) else {
        return Ok(Some(
            "Tabularr Server is not set up for this account. Open Tabularr from Applications to set it up.".into(),
        ));
    };
    let loaded = Command::new("/bin/launchctl")
        .arg("bootstrap")
        .arg(domain())
        .arg(&plist)
        .output()?;
    if loaded.status.success() {
        return Ok(None);
    }

    Ok(Some(said(&loaded, "macOS could not load Tabularr Server.")))
}

/// What a command printed, else `fallback`.
fn said(output: &std::process::Output, fallback: &str) -> String {
    let stderr = String::from_utf8_lossy(&output.stderr).trim().to_string();
    if !stderr.is_empty() {
        return stderr;
    }
    let stdout = String::from_utf8_lossy(&output.stdout).trim().to_string();
    if !stdout.is_empty() {
        return stdout;
    }

    format!("{fallback} ({})", output.status)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_refusal_that_waiting_cannot_change_is_final() {
        assert!(is_final(NOT_MOVED));
        assert!(is_final(DAMAGED));
        assert!(is_final(NO_ROOM));
        assert!(!is_final("macOS could not start Tabularr Server. (exit status: 5)"));
    }

    #[test]
    fn a_bundle_value_is_read_from_its_key() {
        let info = "<dict>\n<key>CFBundleShortVersionString</key>\n<string>0.1.0</string>\n\
                    <key>CFBundleVersion</key>\n<string>10229</string>\n</dict>";

        assert_eq!(plist_value(info, "CFBundleVersion").as_deref(), Some("10229"));
        assert_eq!(plist_value(info, "CFBundleShortVersionString").as_deref(), Some("0.1.0"));
        assert_eq!(plist_value(info, "CFBundleName"), None);
    }

    #[test]
    fn the_plist_is_named_for_the_label_in_launch_agents() {
        assert_eq!(
            plist_under(Path::new("/Users/someone")),
            PathBuf::from("/Users/someone/Library/LaunchAgents/com.tabularr.tabularr.server.plist"),
        );
    }

    /// The splash once showed a line for each file, which pushed Start Server out of the window.
    #[test]
    fn a_copy_that_does_not_fit_is_told_in_one_sentence() {
        let full = "ditto: /a/frankenphp: No space left on device\nditto: /a/index.php: No space left on device";

        assert_eq!(why_not_copied(full), NO_ROOM);
        assert_eq!(why_not_copied("ditto: /a: Permission denied\nditto: /b: Permission denied"), "ditto: /a: Permission denied");
    }

    /// On a nearly full disk ditto left the Server's runtime out of the copy and succeeded.
    #[test]
    fn a_copy_that_lacks_a_file_is_not_whole() {
        let root = std::env::temp_dir().join(format!("tabularr-whole-copy-{}", std::process::id()));
        let (original, copy) = (root.join("original"), root.join("copy"));
        for folder in [&original, &copy] {
            std::fs::create_dir_all(folder.join("runtime")).unwrap();
            std::fs::write(folder.join("runtime").join("frankenphp"), "the runtime").unwrap();
            std::os::unix::fs::symlink("runtime", folder.join("link")).unwrap();
        }
        let whole = is_whole_copy(&original, &copy);
        std::fs::write(copy.join("runtime").join("frankenphp"), "the run").unwrap();
        let short = is_whole_copy(&original, &copy);
        std::fs::remove_file(copy.join("runtime").join("frankenphp")).unwrap();
        let missing = is_whole_copy(&original, &copy);
        std::fs::remove_dir_all(&root).ok();

        assert!(whole);
        assert!(!short);
        assert!(!missing);
    }

    /// Install Update replaces the app the copy names, so the same build opened from another folder
    /// than the one that registered the agent is noted too.
    #[test]
    fn the_servers_copy_names_the_app_that_was_opened_last() {
        use std::os::unix::fs::MetadataExt;

        let root = std::env::temp_dir().join(format!("tabularr-app-location-{}", std::process::id()));
        let app = root.join("Applications").join("My Tabularr.app");
        let bundled = app.join("Contents").join("Resources").join("server");
        let program = root.join("copy");
        std::fs::create_dir_all(&bundled).unwrap();
        std::fs::create_dir_all(&program).unwrap();
        std::fs::write(program.join("app-location"), "/Applications/Tabularr.app\n1 2\n").unwrap();

        record_app(&bundled, &program);

        let folder = std::fs::metadata(&app).unwrap();
        let noted = std::fs::read_to_string(program.join("app-location")).unwrap();
        std::fs::remove_dir_all(&root).ok();
        assert_eq!(noted, format!("{}\n{} {}\n", app.display(), folder.dev(), folder.ino()));
    }

    #[test]
    fn the_server_sits_in_the_bundles_resources() {
        assert_eq!(
            program_beside(Path::new("/Applications/Tabularr.app/Contents/MacOS/Tabularr")),
            Some(PathBuf::from("/Applications/Tabularr.app/Contents/Resources/server")),
        );
    }

    #[test]
    fn the_servers_copies_sit_beside_the_windows_settings() {
        assert_eq!(
            servers_under(Path::new("/Users/someone")),
            PathBuf::from("/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server"),
        );
    }

    /// A rebuilt app with the same version and build number gets a copy of its own.
    #[test]
    fn a_copy_is_told_apart_by_its_seal() {
        assert_ne!(seal_hash(b"<plist>one</plist>"), seal_hash(b"<plist>two</plist>"));
        assert_eq!(seal_hash(b""), 0xcbf2_9ce4_8422_2325);
        assert_eq!(seal_hash(b"a"), 0xaf63_dc4c_8601_ec8c);
    }

    /// The app registers over its own copies and a vanished program, and leaves Homebrew's agent.
    #[test]
    fn an_agent_another_install_registered_is_left_alone() {
        let servers = Path::new("/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server");
        let plist = |folder: &str| {
            format!("<key>WorkingDirectory</key>\n\t<string>{folder}</string>\n<key>RunAtLoad</key>\n<true/>")
        };
        let everything_exists = |_: &Path| true;
        let nothing_exists = |_: &Path| false;

        assert_eq!(
            registrant(&plist(&format!("{}/0.1.0-10237", servers.display())), servers, everything_exists),
            Registrant::ThisApp,
        );
        assert_eq!(
            registrant(&plist("/opt/homebrew/opt/tabularr/libexec"), servers, everything_exists),
            Registrant::Another,
        );
        assert_eq!(registrant(&plist("/opt/homebrew/opt/tabularr/libexec"), servers, nothing_exists), Registrant::Nobody);
        assert_eq!(registrant("<key>Label</key><string>x</string>", servers, everything_exists), Registrant::Nobody);
    }

    /// A folder name with an ampersand reaches the plist escaped.
    #[test]
    fn the_program_folder_is_read_as_text() {
        let servers = Path::new("/Users/a&b/Library/Application Support/com.tabularr.tabularr.shell/server");
        let plist = "<key>WorkingDirectory</key><string>/Users/a&amp;b/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-1</string>";

        assert_eq!(registrant(plist, servers, |_: &Path| false), Registrant::ThisApp);
    }

    /// The folder name comes from the bundle's plist, so nothing in it may climb out.
    #[test]
    fn a_copy_is_named_for_its_version_and_nothing_else() {
        assert_eq!(folder_for("0.1.0", "10237"), "0.1.0-10237");
        assert_eq!(folder_for("../..", "1/2"), ".._..-1_2");
        assert_eq!(folder_for("", ".."), "0-0");
        assert!(!folder_for("..", "..").contains('/'));
    }

    #[test]
    fn an_app_on_its_disk_image_or_translocated_registers_nothing() {
        assert!(is_temporary(Path::new("/Volumes/Tabularr/Tabularr.app/Contents/Resources/server")));
        assert!(is_temporary(Path::new(
            "/private/var/folders/xy/abc/T/AppTranslocation/1234/d/Tabularr.app/Contents/Resources/server"
        )));
        assert!(!is_temporary(Path::new("/Applications/Tabularr.app/Contents/Resources/server")));
        assert!(!is_temporary(Path::new("/Users/someone/Applications/Tabularr.app/Contents/Resources/server")));
    }

    /// An agent registered from another version's copy registers again, and the same copy does
    /// not.
    #[test]
    fn a_plist_belongs_to_the_program_it_names() {
        let program = Path::new("/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-10237");
        let plist = "<string>/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-10237/deploy/run-app.sh</string>";

        assert!(names_program(plist, program));
        assert!(!names_program(
            plist,
            Path::new("/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-10240")
        ));
        assert!(!names_program(
            plist,
            Path::new("/Users/someone/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-1023")
        ));
    }
}
