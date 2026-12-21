/**
 * Lets an HTMX request send its values as a JSON body, for the requests that carry a selection
 * of many files, and lets an answer carry the rows of its events in a JSON body, for the answers
 * that name many files.
 *
 * A selection names each file by its id. In an address it passes what a server or a proxy in
 * front of Tabularr accepts from about 1,500 rows, and as a form PHP keeps only the first 1,000
 * fields and drops the rest without a word, so a dialog would act on fewer files than the
 * person chose. A JSON body has neither limit, and the server reads its fields as it reads a
 * form's. An element opts in with `hx-ext="json-body"`, which its descendants inherit, and
 * {@link openCtxDialogRequest} in app/context-menus sends a selection that way too.
 */

/** The name an element gives in `hx-ext` to send its values as a JSON body. */
export const JSON_BODY_EXTENSION = "json-body";

/**
 * The names of the lists that hold a selection's ids, which go as JSON numbers when every value
 * of the list is a whole number. A number takes about 7 bytes in the body where its string took
 * about 9, so a select all of a library of 1,000,000 files fits the 8 MB the server reads, where
 * as strings a select all passed it at about 930,000 files.
 */
const ID_LISTS = ["file_ids", "files", "titles"];

/** A value an id list may send as a number: a whole number that JavaScript holds exactly. */
const WHOLE_NUMBER = /^[1-9][0-9]{0,14}$/;

/**
 * The fields as PHP reads them from a form. A name's brackets nest its value, as `a[b]` puts
 * it under `b` in `a`, an empty pair `[]` adds it to a list, and a name given twice keeps its
 * last value. Every value stays a string, as a form's does, but a list of {@link ID_LISTS}
 * whose every value is a whole number, which goes as numbers.
 *
 * @param {Iterable<[string, FormDataEntryValue]>} entries
 * @returns {Record<string, unknown>}
 */
export function formFieldsAsJson(entries) {
    /** @type {Record<string, any>} */
    const fields = {};
    // The index each container's next empty `[]` takes, kept so a list of 700,000 ids is built
    // in one pass rather than by counting its keys for every id.
    /** @type {Map<object, number>} */
    const next = new Map();
    for (const [name, value] of entries) {
        const text = typeof value === "string" ? value : value.name;
        // A plain list's name, the shape of every id of a selection, takes the short way while
        // its list holds nothing but what that name added.
        const listKey = /^[^[\]]+\[\]$/.test(name) ? name.slice(0, -2) : "";
        if (listKey !== "" && (fields[listKey] === undefined || Array.isArray(fields[listKey]))) {
            (fields[listKey] ??= []).push(text);
            continue;
        }
        const match = /^([^[\]]+)((?:\[[^[\]]*\])*)$/.exec(name);
        if (match === null || match[2] === "") {
            fields[name] = text;
            continue;
        }
        const keys = [match[1], ...Array.from(match[2].matchAll(/\[([^[\]]*)\]/g), (part) => part[1])];
        /** @type {Record<string, any>} */
        let node = fields;
        keys.forEach((key, index) => {
            // A list the short way built becomes a map of its indexes, which a name with keys can add to.
            if (Array.isArray(node[key])) {
                const list = node[key];
                node[key] = Object.fromEntries(list.map((item, at) => [String(at), item]));
                next.set(node[key], list.length);
            }
            const last = index === keys.length - 1;
            const slot = key === "" ? String(next.get(node) ?? 0) : key;
            if (/^(0|[1-9][0-9]*)$/.test(slot)) {
                next.set(node, Math.max(next.get(node) ?? 0, Number(slot) + 1));
            }
            if (last) {
                node[slot] = text;
                return;
            }
            if (typeof node[slot] !== "object" || node[slot] === null) {
                node[slot] = {};
            }
            node = node[slot];
        });
    }
    const json = listsOf(fields);
    for (const name of ID_LISTS) {
        const list = json[name];
        if (Array.isArray(list) && list.every((id) => typeof id === "string" && WHOLE_NUMBER.test(id))) {
            json[name] = list.map(Number);
        }
    }
    return json;
}

/**
 * The same fields with each map whose keys run 0, 1, 2 and on written as a list, as PHP's
 * own list encodes in JSON.
 *
 * @param {unknown} value
 * @returns {any}
 */
function listsOf(value) {
    if (typeof value !== "object" || value === null) {
        return value;
    }
    const entries = Object.entries(value).map(([key, inner]) => [key, listsOf(inner)]);
    const sequential = entries.length > 0 && entries.every(([key], index) => key === String(index));
    return sequential ? entries.map(([, inner]) => inner) : Object.fromEntries(entries);
}

/**
 * Registers the extension with HTMX. Only app/main touches `window`, so it passes HTMX in.
 *
 * @param {{defineExtension: (name: string, extension: object) => void}} htmx
 */
export function installHtmxJsonBody(htmx) {
    htmx.defineExtension(JSON_BODY_EXTENSION, {
        /**
         * @param {string} name
         * @param {CustomEvent} event
         */
        onEvent(name, event) {
            if (name === "htmx:configRequest") {
                /** @type {{headers: Record<string, string>}} */ (event.detail).headers["Content-Type"] = "application/json";
            }
            return true;
        },
        /**
         * @param {XMLHttpRequest} _xhr
         * @param {FormData} parameters
         * @returns {string}
         */
        encodeParameters(_xhr, parameters) {
            return JSON.stringify(formFieldsAsJson(parameters.entries()));
        },
    });
}

/**
 * A hidden element of its own to send one HTMX post from with its values as a JSON body, which
 * the caller removes once the request settles.
 *
 * It sits outside any form, because HTMX adds the values of the form around the element that
 * sends a post, and its identity tells this request's events from every other's.
 *
 * @returns {HTMLElement}
 */
export function jsonBodySource() {
    const source = document.createElement("div");
    source.hidden = true;
    source.setAttribute("hx-ext", JSON_BODY_EXTENSION);
    document.body.append(source);
    return source;
}

/**
 * The values of a query as HTMX's `values` takes them, with a repeated name's values in one
 * list, which HTMX sends as the name given once for each.
 *
 * @param {URLSearchParams} params
 * @returns {Record<string, string[]>}
 */
export function htmxValuesOf(params) {
    /** @type {Record<string, string[]>} */
    const values = {};
    for (const name of new Set(params.keys())) {
        values[name] = params.getAll(name);
    }
    return values;
}

/*
 * The answer's side: the rows an answer carries in its body go to the events its header fires.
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
