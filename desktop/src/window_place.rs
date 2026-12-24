//! Writes where each window stands soon after it was moved or resized.
//!
//! `tauri-plugin-window-state` keeps the size and place of each window in memory and writes them only
//! as the process ends by itself. Setup ends the process on Windows, and so do a loss of power and a
//! system that shuts down in a hurry, and a window that was moved since it opened then came back where
//! it stood before. So the plugin is asked to write once a window has stood still for [`SETTLED`],
//! rather than at every step of a drag.
//!
//! The plugin writes into its file where it stands, and a file that is cut short reads as none, which
//! would cost every window its place. So a whole copy stands beside it, written to the disk under
//! another name first, and [`mend`] puts the copy back at the next start when the plugin's file does
//! not read.
//!
//! The scale of each size is written in the same step on Windows, see `window_scale.rs`.

use std::io::Write;
use std::path::Path;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::time::Duration;

use tauri::Manager;
use tauri_plugin_window_state::{AppHandleExt, StateFlags};

/// The plugin's file, and the copy of the last one that was written whole.
pub const FILE: &str = ".window-state.json";
const COPY: &str = ".window-state.kept.json";

/// How long no window moved before their places are written.
const SETTLED: Duration = Duration::from_millis(700);

/// Counts the moves, so the thread that waits knows whether one came meanwhile.
static MOVES: AtomicU64 = AtomicU64::new(0);

/// Whether a thread waits for the windows to stand still.
static WAITING: AtomicBool = AtomicBool::new(false);

/// Whether the event changes what is kept of a window: its place, its size, and whether it is maximized.
pub fn changes_a_place(event: &tauri::WindowEvent) -> bool {
    matches!(event, tauri::WindowEvent::Moved(_) | tauri::WindowEvent::Resized(_))
}

/// Write the place of every window once none has moved for a while.
pub fn settle(app: &tauri::AppHandle) {
    MOVES.fetch_add(1, Ordering::SeqCst);
    if WAITING.swap(true, Ordering::SeqCst) {
        return;
    }
    let app = app.clone();
    std::thread::spawn(move || {
        wait_until_still(&MOVES, &WAITING, || std::thread::sleep(SETTLED));
        // The plugin asks each window while it holds its own lock, which an event of a window takes on
        // the main thread, so any other thread would wait for the main one and it for that thread.
        let handle = app.clone();
        let _ = app.run_on_main_thread(move || write(&handle));
    });
}

/// Waits `pause` again and again until no move came during one, and says so before it looks a last time,
/// so a move between the two starts a new wait or is waited for here.
fn wait_until_still(moves: &AtomicU64, waiting: &AtomicBool, pause: impl Fn()) {
    let mut seen = moves.load(Ordering::SeqCst);
    loop {
        pause();
        let now = moves.load(Ordering::SeqCst);
        if now != seen {
            seen = now;
            continue;
        }
        waiting.store(false, Ordering::SeqCst);
        if moves.load(Ordering::SeqCst) == seen || waiting.swap(true, Ordering::SeqCst) {
            return;
        }
    }
}

/// Write the places now, on the main thread.
fn write(app: &tauri::AppHandle) {
    if let Err(error) = app.save_window_state(StateFlags::all()) {
        eprintln!("[shell] the windows' places were not kept: {error}");

        return;
    }
    written(app);
}

/// Follow the plugin's write, its own at the end of the process too, with the scale of each size and the
/// copy. A failure costs the next start a place at most.
pub fn written(app: &tauri::AppHandle) {
    let Ok(folder) = app.path().app_config_dir() else {
        return;
    };
    #[cfg(windows)]
    crate::window_scale::write(&folder);
    keep_a_copy(&folder);
}

fn keep_a_copy(folder: &Path) {
    let Ok(text) = std::fs::read(folder.join(FILE)) else {
        return;
    };
    if !reads(&text) || std::fs::read(folder.join(COPY)).is_ok_and(|kept| kept == text) {
        return;
    }
    replace(&folder.join(COPY), &text);
}

/// Put `text` in the place of the file at `path`, which is whole at every moment.
pub fn replace(path: &Path, text: &[u8]) {
    let partial = path.with_extension("new");
    let done = std::fs::File::create(&partial)
        .and_then(|mut file| file.write_all(text).and_then(|()| file.sync_all()))
        .and_then(|()| std::fs::rename(&partial, path));
    if let Err(error) = done {
        eprintln!("[shell] {} was not written: {error}", path.display());
    }
}

/// Put the copy back when the plugin's file was cut short. It runs before the plugin reads its file.
pub fn mend(folder: &Path) {
    let file = folder.join(FILE);
    if !std::fs::read(&file).is_ok_and(|text| !reads(&text)) {
        return;
    }
    if let Some(kept) = std::fs::read(folder.join(COPY)).ok().filter(|text| reads(text)) {
        replace(&file, &kept);
    }
}

fn reads(text: &[u8]) -> bool {
    serde_json::from_slice::<serde_json::Map<String, serde_json::Value>>(text).is_ok()
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::Cell;

    const TEXT: &[u8] = br#"{"main":{"width":1200,"height":800,"x":40,"y":40}}"#;

    fn folder(name: &str) -> std::path::PathBuf {
        let folder = std::env::temp_dir().join(format!("tabularr-window-place-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&folder);
        std::fs::create_dir_all(&folder).expect("a folder");

        folder
    }

    #[test]
    fn the_places_are_written_once_after_the_last_step_of_a_drag() {
        let (moves, waiting, pauses) = (AtomicU64::new(1), AtomicBool::new(true), Cell::new(0));
        wait_until_still(&moves, &waiting, || {
            pauses.set(pauses.get() + 1);
            if pauses.get() <= 3 {
                moves.fetch_add(5, Ordering::SeqCst);
            }
        });

        assert_eq!(pauses.get(), 4, "three pauses in which the window moved, and one in which it stood still");
        assert!(!waiting.load(Ordering::SeqCst), "the next move waits anew");
    }

    /// Setup or a loss of power can end the write of the plugin's file halfway.
    #[test]
    fn a_file_that_was_cut_short_is_put_back_from_the_copy() {
        let folder = folder("cut");
        std::fs::write(folder.join(FILE), TEXT).unwrap();
        keep_a_copy(&folder);
        for cut in [&TEXT[..20], b"".as_slice()] {
            std::fs::write(folder.join(FILE), cut).unwrap();
            // What does not read is never copied over the whole one.
            keep_a_copy(&folder);
            mend(&folder);
            assert_eq!(std::fs::read(folder.join(FILE)).unwrap(), TEXT);
        }
        let _ = std::fs::remove_dir_all(&folder);
    }

    #[test]
    fn a_whole_file_and_a_missing_one_are_left_as_they_are() {
        let folder = folder("whole");
        mend(&folder);
        assert!(!folder.join(FILE).exists());
        std::fs::write(folder.join(COPY), TEXT).unwrap();
        std::fs::write(folder.join(FILE), b"{}").unwrap();
        mend(&folder);
        assert_eq!(std::fs::read(folder.join(FILE)).unwrap(), b"{}");
        let _ = std::fs::remove_dir_all(&folder);
    }
}
