/**
 * The shortcuts dialog, which Show Shortcuts opens on every page, `?` unless rebound.
 *
 * The layout holds the empty frame, `#shortcut-help-modal`. Opening it loads the list from
 * `GET /partials/shortcut-help`, which the server draws from the same catalog and saved keys
 * as Settings → Keyboard, so a key rebound in another tab shows here at once. Escape, the close
 * button and a click on the backdrop close it, and the focus goes back to where it was.
 */

import {registerActions} from "app/actions";
import {emptyStateHtml, loadingStateHtml} from "app/empty-state";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {registerShortcut} from "app/shortcuts";

/** Where the list is drawn. */
const LIST_URL = "/partials/shortcut-help";

/**
 * The open dialog's place on the Escape stack.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let escapeLayer = null;

/** @type {HTMLElement|null} The control that had the focus when the dialog opened. */
let opener = null;

/**
 * Registers Show Shortcuts and closes the dialog on a click on its backdrop.
 *
 * @param {Document} [doc]
 */
export function installShortcutHelp(doc = document) {
    registerShortcut("help.shortcuts", "shortcut-help", {run: () => openShortcutHelp(doc)});

    const modal = doc.getElementById("shortcut-help-modal");
    modal?.addEventListener("click", (event) => {
        if (event.target === modal) {
            closeShortcutHelp(doc);
        }
    });
}

/**
 * Opens the dialog and loads the list, and answers whether it opened.
 *
 * @param {Document} [doc]
 * @returns {boolean} false on a page without the frame, which leaves the key to the browser
 */
export function openShortcutHelp(doc = document) {
    const modal = doc.getElementById("shortcut-help-modal");
    const body = doc.getElementById("shortcut-help-body");
    if (!modal || !body) {
        return false;
    }
    if (!modal.hidden) {
        return true;
    }

    opener = focusedOpener();
    body.innerHTML = loadingStateHtml();
    escapeLayer = pushLayer({element: modal, dismiss: () => closeShortcutHelp(doc), returnFocus: opener});
    modal.hidden = false;
    modal.setAttribute("aria-hidden", "false");
    modal.querySelector(".modal-content")?.focus({preventScroll: true});

    const htmx = /** @type {any} */ (doc.defaultView)?.htmx;
    if (htmx && typeof htmx.ajax === "function") {
        Promise.resolve(htmx.ajax("GET", LIST_URL, {target: "#shortcut-help-body", swap: "innerHTML"})).catch(() => {
            body.innerHTML = emptyStateHtml("The shortcuts could not be loaded.", {icon: "error-alert", error: true});
        });
    } else {
        body.innerHTML = emptyStateHtml("HTMX is unavailable.", {icon: "error-alert", error: true});
    }

    return true;
}

/**
 * Closes the dialog and gives the focus back to the control that had it.
 *
 * @param {Document} [doc]
 */
export function closeShortcutHelp(doc = document) {
    const modal = doc.getElementById("shortcut-help-modal");
    if (!modal || modal.hidden) {
        return;
    }
    escapeLayer?.release();
    escapeLayer = null;
    modal.hidden = true;
    modal.setAttribute("aria-hidden", "true");
    const body = doc.getElementById("shortcut-help-body");
    if (body) {
        body.innerHTML = "";
    }
    if (opener?.isConnected) {
        opener.focus({preventScroll: true});
    }
    opener = null;
}

registerActions({
    "shortcut-help.close": () => closeShortcutHelp(),
});
