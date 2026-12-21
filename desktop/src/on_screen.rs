//! The note of whether the Mac app has a window open or its menu bar icon alone.
//!
//! Install Update replaces the app from outside, and `deploy/macos/update-app.sh` brings the new one
//! back the way the old one was. A script can see that the app runs and not what it shows, because
//! macOS gives a script no list of another program's windows that tells a closed window from a
//! hidden one. So the app writes `<its process number> window` or `<its process number> menu-bar`
//! beside its settings whenever that changes. The script believes the note only when it names a
//! process of the app that still runs, so a note a crash left behind says nothing.

use std::path::{Path, PathBuf};

/// The note's file name, in the folder of the window's own settings.
const FILE_NAME: &str = "on-screen";

/// Notes that this process has a window open, or its menu bar icon alone.
///
/// A note that cannot be written leaves the one before it, and the script opens a window when it
/// finds none it can believe.
pub fn note(has_a_window: bool) {
    let Some(path) = note_path() else {
        return;
    };
    let partial = path.with_extension("new");
    let written = path.parent().map_or(Ok(()), std::fs::create_dir_all).and_then(|()| std::fs::write(&partial, text(std::process::id(), has_a_window)));
    if written.is_ok() {
        let _ = std::fs::rename(&partial, &path);
    }
}

fn text(process: u32, has_a_window: bool) -> String {
    format!("{process} {}\n", if has_a_window { "window" } else { "menu-bar" })
}

fn note_path() -> Option<PathBuf> {
    let home = std::env::var_os("HOME").filter(|home| !home.is_empty())?;

    Some(note_under(Path::new(&home)))
}

fn note_under(home: &Path) -> PathBuf {
    home.join("Library").join("Application Support").join(crate::settings::MAC_SHELL_ID).join(FILE_NAME)
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The update script reads the note from this path and looks for this word.
    #[test]
    fn the_update_script_reads_the_note_this_writes() {
        let script = include_str!("../../deploy/macos/update-app.sh");
        let path = note_under(Path::new("$HOME"));

        assert!(script.contains(&path.display().to_string()), "the script reads another file than {}", path.display());
        assert_eq!(text(812, true), "812 window\n");
        assert_eq!(text(812, false), "812 menu-bar\n");
        assert!(script.contains("= menu-bar ]"));
    }
}
