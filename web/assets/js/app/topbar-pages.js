/**
 * The top bar's Pages button, whose menu lists every page of Tabularr's own with its count, so a
 * person reaches each one in two clicks whatever waits there.
 *
 * The button and its menu work as the System Menu's do, through `app/menu-button`. The counts in
 * the button and in the menu's rows are written by the server: partials/topbar-alerts.php fetches
 * itself again when a count may have changed, and patches the menu's rows on the way.
 */

import {bindMenuButton} from "app/menu-button";

export function initTopbarPages() {
    const root = document.getElementById("topbar-pages");
    const panel = document.getElementById("topbar-pages-menu");
    if (!root || !panel) {
        return;
    }

    bindMenuButton({root, toggle: "#topbar-pages-toggle", panel, items: ".topbar-pages-item"});
}
