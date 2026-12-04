/**
 * The toast that tells a person with a Tabularr page open that a request to the subtitle manager,
 * Delete and Blacklist or Ask Bazarr to Sync, did not end as asked, with why.
 *
 * The request runs in a task, so it can end a minute after the button was pressed, when the
 * person has left the row or the page. The row keeps one short alert, and the sentence comes
 * here. Each failure carries an id, so an event a reconnecting Mercure subscriber hears again
 * raises no second toast.
 *
 * app/mercure turns the server's event into the `subtitle-request-failed` DOM event this module
 * hears.
 */

import {toast} from "app/toast";

/** Above this many remembered ids the set is cleared, so a window left open for weeks stays small. */
const SEEN_CAP = 500;

/** @type {Set<string>} */
const seen = new Set();

/**
 * Raises the toast of one failed request.
 *
 * @param {unknown} detail The event's data.
 * @returns {boolean} Whether a toast was raised, which a repeat or a malformed event does not do.
 */
export function noteSubtitleRequestFailure(detail) {
    if (!detail || typeof detail !== "object") {
        return false;
    }
    const d = /** @type {Record<string, unknown>} */ (detail);
    const id = typeof d.id === "string" ? d.id.trim() : "";
    const message = typeof d.message === "string" ? d.message.trim() : "";
    if (id === "" || message === "" || seen.has(id)) {
        return false;
    }
    if (seen.size >= SEEN_CAP) {
        seen.clear();
    }
    seen.add(id);
    toast.error(message, {placement: "stack"});

    return true;
}

/**
 * Listens for failed requests on the document.
 *
 * @param {{doc?: Document}} [options]
 * @returns {() => void} The function that stops listening.
 */
export function installSubtitleRequestToast({doc = document} = {}) {
    /** @param {Event} event */
    const onFailure = (event) => {
        noteSubtitleRequestFailure(/** @type {CustomEvent} */ (event).detail);
    };
    doc.body.addEventListener("subtitle-request-failed", onFailure);

    return () => {
        doc.body.removeEventListener("subtitle-request-failed", onFailure);
        seen.clear();
    };
}
