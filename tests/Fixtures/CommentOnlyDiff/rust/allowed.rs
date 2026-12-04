// Builds the tray menu, one item per action.

/*
 * The menu is rebuilt on every state change, because a tray menu cannot be
 * edited in place on Windows.
 */
#[derive(Debug, Clone)]
pub struct Tray {
    pub visible: bool, // hidden while the window has focus
}
