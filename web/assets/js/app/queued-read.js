/**
 * What a save says it queued, such as the first read of a new connection.
 *
 * The server names it in the `connection-saved` event. HTMX reads the header of its own
 * requests alone, so a save sent with fetch reads it here.
 */

import {toast} from "app/toast";

/** The event a save carries its message in. */
export const QUEUED_READ_EVENT = "connection-saved";

/**
 * The message of a save sent with fetch, or "" when it queued nothing.
 *
 * @param {Response} response
 * @returns {string}
 */
export function queuedReadMessage(response) {
    try {
        const message = JSON.parse(response.headers.get("HX-Trigger") || "null")?.[QUEUED_READ_EVENT]?.message;
        return typeof message === "string" ? message : "";
    } catch {
        return "";
    }
}

/**
 * Shows the message in the page's stack, because the save closes the dialog it came from.
 *
 * @param {unknown} message
 * @param {boolean} [warns] whether it says that something was refused
 */
export function showQueuedRead(message, warns = false) {
    if (typeof message !== "string" || message === "") {
        return;
    }
    if (warns) {
        toast.warning(message, {placement: "stack"});
    } else {
        toast.success(message, {placement: "stack"});
    }
}

/**
 * Shows the message of each save HTMX sends from a form.
 *
 * @param {Element|null} form
 */
export function showQueuedReadsOf(form) {
    form?.addEventListener(QUEUED_READ_EVENT, (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        showQueuedRead(detail?.message, detail?.warns === true);
    });
}
