/**
 * The top bar's three-dot More Pages button, whose menu lists the alert pages that fold into it
 * when the bar is short of room, so a person reaches each one in two clicks whatever waits there.
 *
 * The button and its menu work as the System Menu's do, through `app/menu-button`. The counts in
 * the button and in the menu's rows are written by the server: partials/topbar-alerts.php fetches
 * itself again when a count may have changed, and patches the menu's rows on the way. Which rows
 * the menu draws, and when the button shows, layout.css decides from the bar's fit steps.
 */

import {bindMenuButton} from "app/menu-button";

export function initTopbarPages() {
    const root = document.getElementById("topbar-pages");
    const panel = document.getElementById("topbar-pages-menu");
    if (!root || !panel) {
        return;
    }

    bindMenuButton({root, toggle: "#topbar-more-toggle", panel, items: ".topbar-pages-item"});
}
