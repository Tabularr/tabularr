// Builds the tray **menu** — one item per action, and NEVER more.

/*
 * Why this exists: the menu used to be built once at startup, which was
 * reported on 2026-01-19 and took two days to find.
 */
#[derive(Debug, Clone)]
pub struct Tray {
    pub visible: bool, // hidden while the window has focus
}
