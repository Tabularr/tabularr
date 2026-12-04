/**
 * Back, Forward and Reload in the desktop app, whose window has no browser controls.
 *
 * The buttons sit in the top bar, which the layout renders for both surfaces, and CSS shows
 * them only under `is-desktop-shell`. Alt+Left, Alt+Right, F5 and Ctrl+R run the same
 * commands by default. A browser tab keeps its own buttons and keys, so nothing here acts
 * without the shell.
 *
 * History holds every folder and filter the media table showed, because each table fetch
 * pushes an entry and `popstate` restores it. The address carries the folder for the same
 * reason, so a reload opens the table where it was.
 */

import {registerActions} from "app/actions";
import {registerShortcut} from "app/shortcuts";

/** @type {boolean} Whether the page is inside the shell. */
let active = false;

registerActions({
    "history.back": () => goBack(),
    "history.forward": () => goForward(),
    "page.reload": () => reload(),
});

/**
 * Registers the three commands and keeps the buttons' disabled state in step with history.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether a shell was there to wire to.
 */
export function installDesktopHistory(tauri, doc = document) {
    active = Boolean(tauri && tauri.core && typeof tauri.core.invoke === "function");
    if (!active) {
        return false;
    }

    registerShortcut("history.back", "desktop-history", {overSurfaces: true, run: () => goBack()});
    registerShortcut("history.forward", "desktop-history", {overSurfaces: true, run: () => goForward()});
    // WebKitGTK has no reload key of its own, so the Linux window reloads only through this.
    // WebView2 reloads on F5 and Ctrl+R itself, and taking the key keeps it to one reload.
    registerShortcut("page.reload", "desktop-history", {whileEditing: true, overSurfaces: true, run: () => reload()});

    const navigation = navigationOf(doc);
    if (navigation) {
        navigation.addEventListener("currententrychange", () => syncButtons(doc));
    }
    syncButtons(doc);

    return true;
}

/** Steps back one entry, and answers whether it did. @returns {boolean} */
function goBack() {
    if (!active) {
        return false;
    }
    history.back();

    return true;
}

/** Steps forward one entry, and answers whether it did. @returns {boolean} */
function goForward() {
    if (!active) {
        return false;
    }
    history.forward();

    return true;
}

/** Loads the page again at its address, and answers whether it did. @returns {boolean} */
function reload() {
    if (!active) {
        return false;
    }
    location.reload();

    return true;
}

/**
 * Disables a button with nowhere to go.
 *
 * The Navigation API answers this, and WebView2 has it. Without it both buttons stay enabled,
 * and a press with nowhere to go does nothing.
 *
 * @param {Document} doc
 */
function syncButtons(doc) {
    const navigation = navigationOf(doc);
    if (!navigation) {
        return;
    }
    doc.querySelectorAll('[data-action="history.back"]').forEach((button) => {
        /** @type {HTMLButtonElement} */ (button).disabled = !navigation.canGoBack;
    });
    doc.querySelectorAll('[data-action="history.forward"]').forEach((button) => {
        /** @type {HTMLButtonElement} */ (button).disabled = !navigation.canGoForward;
    });
}

/**
 * The document's Navigation API object, or null where the browser has none.
 *
 * WebKitGTK has no Navigation API, so there `window.navigation` names an element with
 * `id="navigation"`. No page renders one, and an object without a boolean `canGoBack` is
 * not the API.
 *
 * @param {Document} doc
 * @returns {any}
 */
function navigationOf(doc) {
    const navigation = /** @type {any} */ (doc.defaultView)?.navigation;

    return typeof navigation?.canGoBack === "boolean" ? navigation : null;
}

/** Resets the module between tests. The app does not call it. */
export function resetDesktopHistoryForTests() {
    active = false;
}
