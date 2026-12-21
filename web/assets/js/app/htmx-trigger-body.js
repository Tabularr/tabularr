/**
 * Adds the rows an answer carries in its body to the events its header fires.
 *
 * An answer that names every file of a selection in a header grows with the selection, and a
 * proxy in front of Tabularr refuses it once its headers pass the proxy's buffer, from about 50
 * files behind nginx with its default buffer, while a browser refuses one past 256 KB. So such an
 * answer fires its event from `HX-Trigger-After-Swap` with only the run, such as the job ID, and
 * carries the lists of files, names, and folders in a JSON body keyed by event. Its
 * `X-Trigger-Body` header names those events, and `JsonResponseHeader::withRowsInBody()` writes
 * both on the server.
 *
 * Before the swap this module reads the body, swaps nothing in its place, so a dialog closes as it
 * would on an empty answer, and adds each event's rows to the detail of that event when HTMX fires
 * it, before any listener reads it. HTMX fires the events of `HX-Trigger-After-Swap` in the same
 * task as the swap, so rows that no event took by the next task are dropped, and a later event of
 * the same name, such as one a live update fires, never gets them.
 */

/** The header that names the events whose rows the body carries. */
export const TRIGGER_BODY_HEADER = "X-Trigger-Body";

/** @type {Map<string, Record<string, unknown>>} */
const waiting = new Map();

/** @type {WeakMap<Document, Set<string>>} */
const heard = new WeakMap();

/**
 * The rows an answer carries for each event its `X-Trigger-Body` header names, or an empty map
 * when it carries none or its body is no JSON object.
 *
 * @param {string|null} names the header's value
 * @param {string} body the answer's text
 * @returns {Map<string, Record<string, unknown>>}
 */
export function rowsOfAnswer(names, body) {
    /** @type {Map<string, Record<string, unknown>>} */
    const rows = new Map();
    const events = String(names || "").split(",").map((name) => name.trim()).filter((name) => name !== "");
    if (events.length === 0) {
        return rows;
    }
    let parsed;
    try {
        parsed = JSON.parse(body);
    } catch {
        // Tabularr writes the body and it is well formed. A body that is not costs the rows on
        // screen their quick update, and the table reads them again over its live updates.
        return rows;
    }
    if (typeof parsed !== "object" || parsed === null) {
        return rows;
    }
    events.forEach((event) => {
        const value = parsed[event];
        if (typeof value === "object" && value !== null && !Array.isArray(value)) {
            rows.set(event, /** @type {Record<string, unknown>} */ (value));
        }
    });
    return rows;
}

/**
 * The detail of an event with the rows its answer carried, for a caller that posts with `fetch`
 * and reads `HX-Trigger-After-Swap` itself.
 *
 * @param {string} event
 * @param {Record<string, unknown>} run the event's detail from the header
 * @param {string|null} names the answer's `X-Trigger-Body` header
 * @param {string} body the answer's text
 * @returns {Record<string, unknown>}
 */
export function detailWithRows(event, run, names, body) {
    return {...run, ...(rowsOfAnswer(names, body).get(event) ?? {})};
}

/**
 * Adds the waiting rows of the event to its detail, once.
 *
 * @param {Event} event
 */
function addRows(event) {
    const rows = waiting.get(event.type);
    if (rows === undefined) {
        return;
    }
    waiting.delete(event.type);
    const detail = /** @type {CustomEvent} */ (event).detail;
    if (typeof detail === "object" && detail !== null) {
        Object.assign(detail, rows);
    }
}

/**
 * Reads the rows of each answer that carries them, before HTMX swaps it.
 *
 * The listener of each event is added to the document in the capture phase, so it runs before
 * every listener on the body or an element, which hear the event as it bubbles.
 *
 * @param {Document} [doc]
 */
export function installHtmxTriggerBody(doc = document) {
    if (!heard.has(doc)) {
        heard.set(doc, new Set());
    }
    const events = /** @type {Set<string>} */ (heard.get(doc));
    doc.addEventListener("htmx:beforeSwap", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        const xhr = detail?.xhr;
        const names = typeof xhr?.getResponseHeader === "function" ? xhr.getResponseHeader(TRIGGER_BODY_HEADER) : null;
        if (!names) {
            return;
        }
        const rows = rowsOfAnswer(names, String(xhr.responseText ?? ""));
        detail.serverResponse = "";
        rows.forEach((value, name) => {
            waiting.set(name, value);
            if (!events.has(name)) {
                events.add(name);
                doc.addEventListener(name, addRows, true);
            }
        });
        setTimeout(() => rows.forEach((value, name) => {
            if (waiting.get(name) === value) {
                waiting.delete(name);
            }
        }), 0);
    });
}
