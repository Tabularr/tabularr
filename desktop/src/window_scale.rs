//! A restored window's size after the display's scale changed.
//!
//! `tauri-plugin-window-state` saves a window in pixels and restores those pixels. A window saved
//! at 100% and opened at 150% then came back at two thirds of its size, below its own minimum,
//! because the restore does not ask the window for its limits. So the scale is kept beside the
//! plugin's file, and a window that opens at another scale is sized for it.
//!
//! The scale belongs to the size the plugin holds, so it is kept on the events the plugin keeps a
//! size on, and on no other. A scale kept apart from its size would size a window twice.
//!
//! Only Windows has it. A Mac window's pixels and points are the system's own business, and on
//! Linux the scale of a Wayland window is not known yet when it is built.

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};

use tauri::{Manager, PhysicalPosition, PhysicalSize};

use crate::{MINIMUM_SIZE, SCREEN_MARGIN};

/// The scale of each window's saved size, by its label, beside `.window-state.json`.
const FILE: &str = ".window-scale.json";

/// A window's place in pixels.
#[derive(Debug, Clone, Copy, PartialEq)]
struct Placed {
    x: i32,
    y: i32,
    width: u32,
    height: u32,
}

/// Where a restored window belongs at `scale`, whose size was saved at `saved`.
///
/// The size is the same to the eye, at least the window's minimum, and at most the room the screen
/// leaves beside its taskbar, less the margin a new window keeps. The top left corner stays unless
/// the window would leave that room.
/// With no scale on record the size is taken as saved at this one.
fn placed_for(restored: Placed, saved: Option<f64>, scale: f64, room: Placed) -> Placed {
    let ratio = saved.filter(|saved| *saved > 0.0).map_or(1.0, |saved| scale / saved);
    let pixels = |logical: f64| (logical * scale).round() as u32;
    let side = |length: u32, minimum: f64, room: u32| {
        let least = pixels(minimum).min(room);
        // A size the user gave the window at this scale is theirs, however large.
        if ratio == 1.0 {
            return length.max(least);
        }
        let most = room.saturating_sub(pixels(SCREEN_MARGIN)).max(least);

        ((f64::from(length) * ratio).round() as u32).clamp(least, most)
    };
    let width = side(restored.width, MINIMUM_SIZE.0, room.width);
    let height = side(restored.height, MINIMUM_SIZE.1, room.height);
    if (width, height) == (restored.width, restored.height) {
        return restored;
    }
    // Half the margin stays free past the far edge, so the frame's own border is on the screen too.
    let corner = |at: i32, length: u32, start: i32, room: u32| {
        let free = room.saturating_sub(length);

        at.clamp(start, start + (free - (pixels(SCREEN_MARGIN) / 2).min(free / 2)) as i32)
    };

    Placed {
        x: corner(restored.x, width, room.x, room.width),
        y: corner(restored.y, height, room.y, room.height),
        width,
        height,
    }
}

/// Size a window the plugin has just restored for the scale it opened at.
pub fn fit(window: &tauri::WebviewWindow) {
    let Some(file) = file(window.app_handle()) else {
        return;
    };
    let Ok(scale) = window.scale_factor() else {
        return;
    };
    let saved = read(&file).get(window.label()).copied();
    let maximized = window.is_maximized().unwrap_or(false);
    // A maximized window's size is the screen's, and the one it restores to is wrong only after a
    // change of scale.
    if maximized && saved.is_none_or(|saved| saved == scale) {
        return;
    }
    if maximized {
        let _ = window.unmaximize();
    }
    let (Ok(size), Ok(at), Ok(Some(monitor))) = (window.inner_size(), window.outer_position(), window.current_monitor())
    else {
        return;
    };

    let area = monitor.work_area();
    let restored = Placed { x: at.x, y: at.y, width: size.width, height: size.height };
    let room = Placed {
        x: area.position.x,
        y: area.position.y,
        width: area.size.width,
        height: area.size.height,
    };
    let placed = placed_for(restored, saved, scale, room);
    if placed != restored {
        let _ = window.set_size(PhysicalSize::new(placed.width, placed.height));
        let _ = window.set_position(PhysicalPosition::new(placed.x, placed.y));
    }
    if maximized {
        let _ = window.maximize();
    }
}

/// Whether the plugin keeps the window's size on this event, when the window is neither maximized
/// nor minimized.
pub fn keeps_a_size(event: &tauri::WindowEvent) -> bool {
    matches!(event, tauri::WindowEvent::Resized(_) | tauri::WindowEvent::CloseRequested { .. })
}

/// What was kept last, so a resize by hand does not read the file at every step.
static KEPT: std::sync::Mutex<BTreeMap<String, f64>> = std::sync::Mutex::new(BTreeMap::new());

/// Keep the scale of the size the plugin keeps on this event. A failure costs the next open its
/// correction alone.
pub fn remember(window: &tauri::Window) {
    if window.is_maximized().unwrap_or(false) || window.is_minimized().unwrap_or(false) {
        return;
    }
    let (Some(file), Ok(scale), Ok(mut kept)) = (file(window.app_handle()), window.scale_factor(), KEPT.lock()) else {
        return;
    };
    if kept.insert(window.label().to_string(), scale) == Some(scale) {
        return;
    }
    let mut scales = read(&file);
    if scales.insert(window.label().to_string(), scale) == Some(scale) {
        return;
    }
    let written = file
        .parent()
        .map_or(Ok(()), std::fs::create_dir_all)
        .and_then(|()| std::fs::write(&file, serde_json::to_string(&scales).unwrap_or_default()));
    if let Err(error) = written {
        eprintln!("[shell] the window's scale was not kept: {error}");
    }
}

fn file(app: &tauri::AppHandle) -> Option<PathBuf> {
    app.path().app_config_dir().ok().map(|folder| folder.join(FILE))
}

fn read(file: &Path) -> BTreeMap<String, f64> {
    std::fs::read_to_string(file)
        .ok()
        .and_then(|text| serde_json::from_str(&text).ok())
        .unwrap_or_default()
}

#[cfg(test)]
mod tests {
    use super::*;

    const ROOM: Placed = Placed { x: 0, y: 0, width: 1920, height: 1128 };

    fn at(x: i32, y: i32, width: u32, height: u32) -> Placed {
        Placed { x, y, width, height }
    }

    /// Saved at 100% and opened at 150%, and the other way around.
    #[test]
    fn a_window_saved_at_another_scale_keeps_its_size_to_the_eye() {
        assert_eq!(placed_for(at(47, 16, 1100, 660), Some(1.0), 1.5, ROOM), at(47, 16, 1650, 990));
        assert_eq!(placed_for(at(60, 24, 1800, 1080), Some(1.5), 1.0, ROOM), at(60, 24, 1200, 720));
    }

    #[test]
    fn a_window_saved_at_this_scale_is_left_alone() {
        assert_eq!(placed_for(at(47, 16, 1200, 800), Some(1.5), 1.5, ROOM), at(47, 16, 1200, 800));
        assert_eq!(placed_for(at(0, 0, 1920, 1200), Some(1.5), 1.5, ROOM), at(0, 0, 1920, 1200));
        // One dragged half off the screen was put there by its user.
        assert_eq!(placed_for(at(1500, 900, 1200, 800), Some(1.5), 1.5, ROOM), at(1500, 900, 1200, 800));
    }

    /// An older version kept no scale. Its window still opens at no less than its minimum.
    #[test]
    fn a_window_with_no_scale_on_record_is_at_least_its_minimum() {
        assert_eq!(placed_for(at(47, 16, 1200, 720), None, 1.5, ROOM), at(47, 16, 1200, 780));
        assert_eq!(placed_for(at(47, 16, 1300, 900), None, 1.5, ROOM), at(47, 16, 1300, 900));
    }

    /// A screen smaller than the size, or than the minimum itself, holds all of the window.
    #[test]
    fn a_window_stays_inside_the_screens_room() {
        assert_eq!(placed_for(at(500, 300, 1420, 900), Some(1.0), 1.5, ROOM), at(60, 60, 1800, 1008));
        let small = at(0, 0, 1280, 728);
        assert_eq!(placed_for(at(47, 16, 1200, 600), None, 1.5, small), at(40, 0, 1200, 728));
        let second = at(-1920, 0, 1920, 1080);
        assert_eq!(placed_for(at(-300, 100, 600, 500), Some(1.0), 1.5, second), at(-1140, 100, 1080, 780));
    }

    /// A maximized window keeps the size it had and that size's scale. Only the plugin's own events
    /// keep either.
    #[test]
    fn the_scale_is_kept_on_the_plugins_events() {
        let resized = tauri::WindowEvent::Resized(PhysicalSize::new(1, 1));
        assert!(keeps_a_size(&resized));
        assert!(!keeps_a_size(&tauri::WindowEvent::Moved(PhysicalPosition::new(1, 1))));
        assert!(!keeps_a_size(&tauri::WindowEvent::Focused(true)));
    }

    #[test]
    fn a_file_that_is_not_a_list_of_scales_is_an_empty_one() {
        let file = std::env::temp_dir().join(format!("tabularr-scale-{}.json", std::process::id()));
        assert!(read(&file).is_empty());
        std::fs::write(&file, "{not json").unwrap();
        assert!(read(&file).is_empty());
        std::fs::write(&file, r#"{"main":1.5}"#).unwrap();
        assert_eq!(read(&file).get("main"), Some(&1.5));
        std::fs::remove_file(&file).ok();
    }
}
