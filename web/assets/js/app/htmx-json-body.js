/**
 * Lets an HTMX request send its values as a JSON body, for the requests that carry a selection
 * of many files.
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
