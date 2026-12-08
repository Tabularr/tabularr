/**
 * Library access, read from what the server put on the page.
 *
 * The server decides this. `WritePolicy` answers it for the whole install and for one
 * path, the layout publishes the install's answer on `<body data-library-read-only>`, and
 * a media or folder row whose own library refuses a write carries `data-read-only="1"`,
 * plus `data-not-writable="1"` when the refusal is a failed write probe rather than the
 * user's choice. This module is the one reader of all three, so a control that has to
 * disable itself asks here rather than sniffing attributes of its own.
 *
 * Nothing here decides anything. A refusal the user can act on still comes from the
 * server, because a disabled control is a courtesy and the three enforcement layers are
 * what actually stop a write. See docs/LIBRARY_ACCESS.md.
 */

import {escapeHtml, settingsLinkHtml} from "app/core";
import {iconHtml} from "app/icons";

/** The sentence for the general setting, matching `WritePolicy::GLOBAL_READ_ONLY_MESSAGE`. */
export const GLOBAL_READ_ONLY_REASON = "Library Access is read only";

/** The Library Access switch, matching `LibraryAccessLink::url()`. */
export const LIBRARY_ACCESS_URL = "/settings/general?setting=library_read_only#safety";

/** The name of the button, the link and the menu item that open the switch. */
export const LIBRARY_ACCESS_ACTION_LABEL = "Open Library Access";

/** The sentence for one library path, matching the `LibraryReadOnly` verdict. */
export const LIBRARY_READ_ONLY_REASON = "This library is read only";

/** The sentence for a library the app measured and could not write, matching `LibraryNotWritable`. */
export const LIBRARY_NOT_WRITABLE_REASON = "Tabularr cannot write to this library";

/** Whether the whole install is read only, which makes every library read only. */
export function isLibraryReadOnly() {
    return document.body?.dataset.libraryReadOnly === "1";
}

/**
 * Whether this element's own library is read only while the install is not.
 * @param {Element|null|undefined} el A media row, a folder row, or anything inside one.
 */
export function isRowReadOnly(el) {
    if (!el) {
        return false;
    }
    const row = el.closest("[data-read-only]");
    return row !== null && /** @type {HTMLElement} */ (row).dataset.readOnly === "1";
}

/**
 * Whether this element's own library refused the write because a probe failed rather than
 * because someone chose read only.
 *
 * @param {Element|null|undefined} el A media row, a folder row, or anything inside one.
 */
export function isRowNotWritable(el) {
    if (!el) {
        return false;
    }
    const row = el.closest("[data-not-writable]");
    return row !== null && /** @type {HTMLElement} */ (row).dataset.notWritable === "1";
}

/**
 * Why a file change on these rows is refused, or "" while it is allowed.
 *
 * The general setting is asked first, because it wins over every path and a reader told
 * "this library is read only" would go and change the wrong setting. One read-only row in
 * a selection refuses the whole selection, since the action is one action.
 *
 * A measured refusal outranks a chosen one for the same reason the general setting outranks
 * both: it is the one with something to fix, and a reader told the library is read only
 * would go looking for a setting nobody changed.
 *
 * @param {Array<Element|null|undefined>|Element|null|undefined} rows
 * @returns {string}
 */
export function readOnlyReason(rows) {
    if (isLibraryReadOnly()) {
        return GLOBAL_READ_ONLY_REASON;
    }
    const list = Array.isArray(rows) ? rows : [rows];
    if (list.some((row) => isRowNotWritable(row))) {
        return LIBRARY_NOT_WRITABLE_REASON;
    }
    return list.some((row) => isRowReadOnly(row)) ? LIBRARY_READ_ONLY_REASON : "";
}

/**
 * Whether a message is the general setting's refusal, which the server and this module word alike.
 *
 * @param {string} message
 * @returns {boolean}
 */
export function isGlobalReadOnlyRefusal(message) {
    return String(message).toLowerCase().includes(GLOBAL_READ_ONLY_REASON.toLowerCase());
}

/**
 * The refusal as markup: what Read Only turned off and a link to the switch, matching
 * `LibraryAccessLink::noticeHtml()`.
 *
 * @param {string} consequence What is off, as a sentence-case clause such as "tasks that change files are off".
 * @returns {string}
 */
export function readOnlyNoticeHtml(consequence) {
    return GLOBAL_READ_ONLY_REASON + ", so " + escapeHtml(consequence) + ". Change it in "
        + settingsLinkHtml("General", LIBRARY_ACCESS_URL) + ".";
}

/**
 * The toast button that opens the switch, for a toast that reports the refusal.
 *
 * @returns {{label: string, onClick: () => void}}
 */
export function libraryAccessToastAction() {
    return {
        label: LIBRARY_ACCESS_ACTION_LABEL,
        onClick: () => window.location.assign(LIBRARY_ACCESS_URL),
    };
}

/**
 * The last row of a menu while the install is read only: a link to the switch, under the
 * items Read Only turned off, or "" while it is not. It is a link rather than a
 * `data-action` item, so a menu's click handler leaves it to the browser.
 *
 * @returns {string}
 */
export function libraryAccessMenuRowHtml() {
    return isLibraryReadOnly()
        ? '<div class="menu-sep"></div>'
            + `<a class="menu-item" href="${escapeHtml(LIBRARY_ACCESS_URL)}" data-tooltip="${escapeHtml(GLOBAL_READ_ONLY_REASON)}">`
            + `${iconHtml("locked")} ${escapeHtml(LIBRARY_ACCESS_ACTION_LABEL)}</a>`
        : "";
}

/**
 * Keeps the body attribute in step with the topbar indicator while the page stays open.
 *
 * The General page's save sends `#topbar-lock` back out of band, so the corner follows the
 * setting without a reload, and the attribute beside it has to follow the same swap. It
 * cannot ride in a script tag: the Content Security Policy refuses an inline script in a
 * swapped response, and the nonce that would permit one belongs to the document rather than
 * to the response that arrives later (docs/SECURITY.md). The swapped element is therefore
 * the whole message, and this reads it.
 *
 * @returns {void}
 */
export function initLibraryAccessIndicator() {
    document.body.addEventListener("htmx:oobAfterSwap", function () {
        const lock = document.getElementById("topbar-lock");
        if (lock) {
            document.body.dataset.libraryReadOnly = lock.hidden ? "0" : "1";
        }
    });
}
