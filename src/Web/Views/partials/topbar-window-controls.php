<?php
declare(strict_types=1);

/**
 * Minimize, Maximize and Close for the desktop app when it draws its own title bar.
 *
 * They are hidden until `has-app-title-bar` is on <html>, which a browser never gets.
 * `data-window-controls` tells the shell that this page draws a title bar, so it hides the
 * system's (desktop/src/title_bar.rs). `app/desktop-window` wires the buttons, and CSS draws
 * the glyphs so they match the system's thin lines rather than an icon font's.
 */
?>
<div class="topbar-window-controls" data-window-controls role="group" aria-label="Window">
    <button type="button" class="topbar-window-btn" data-window-action="minimize" data-tooltip="Minimize" aria-label="Minimize">
        <span class="topbar-window-glyph topbar-window-glyph--minimize" aria-hidden="true"></span>
    </button>
    <button type="button" class="topbar-window-btn" data-window-action="maximize" data-tooltip="Maximize" aria-label="Maximize">
        <span class="topbar-window-glyph topbar-window-glyph--maximize" aria-hidden="true"></span>
        <span class="topbar-window-glyph topbar-window-glyph--restore" aria-hidden="true"></span>
    </button>
    <button type="button" class="topbar-window-btn topbar-window-btn--close" data-window-action="close" data-tooltip="Close" aria-label="Close">
        <span class="topbar-window-glyph topbar-window-glyph--close" aria-hidden="true"></span>
    </button>
</div>
