/**
 * Direct edits for the bulk rename preview, which mirrors App\Library\Rename\RenameEditEngine
 * and the validation in RenameEdit and RenameEditList.
 *
 * An edit is a splice of the editable part, which is the name without its final extension
 * and, when subtitle tags are kept, without the recognized tags before it. Positions count
 * Unicode code points from the edit's anchor. Edits replay in order, and an edit whose splice
 * does not fit is skipped rather than clamped. A case edit replaces its range with the same
 * text in upper, lower or title case. tests/Fixtures/rename-edit-vectors.json holds the
 * vectors PHPUnit and Vitest both run.
 *
 * @typedef {Object} RenameEdit
 * @property {"start"|"end"} anchor
 * @property {number} offset  Characters before the splice for start, after it for end.
 * @property {number} remove  Characters the splice deletes.
 * @property {string} insert  Text the splice puts in their place, empty for a case edit.
 * @property {"upper"|"lower"|"title"} [case]  The case a case edit changes its range to.
 *
 * @typedef {Object} RenameEditList
 * @property {RenameEdit[]} items
 * @property {boolean} includeExtension
 *
 * @typedef {{extensions: string[], words: string[], flags: string[]}} SubtitleVocabulary
 */

import {serverRunsOnWindows} from "app/client-paths";
import {EMPTY_CASE_VOCABULARY, splitExtension, splitSubtitleTags, titleCase} from "app/rename-rules";

/** The most edits one list carries. */
const MAX_EDITS = 200;

/** The longest insert, in code points. */
const MAX_INSERT_LENGTH = 255;

/** A lone UTF-16 surrogate, which PHP refuses as text. */
const LONE_SURROGATE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/;

/**
 * Whether a typed name holds a character that separates folders where the files are, or NUL: a
 * slash on every system, and a backslash on Windows, because a Linux or macOS name may hold one.
 * PathNormalizer::holdsASeparator() is the server's half.
 * @param {string} name
 * @returns {boolean}
 */
function holdsASeparator(name) {
    return /[/\u0000]/.test(name) || (serverRunsOnWindows() && name.includes("\\"));
}

/** @returns {RenameEditList} */
function emptyEditList() {
    return {items: [], includeExtension: false};
}

/**
 * @param {unknown} value
 * @returns {value is number}
 */
function isCount(value) {
    return Number.isSafeInteger(value) && /** @type {number} */ (value) >= 0;
}

/**
 * Validates one posted edit, numbered from 1 for the error message.
 * @param {unknown} raw
 * @param {number} number
 * @returns {{edit: RenameEdit|null, error: string}}
 */
function parseEdit(raw, number) {
    if (raw === null || typeof raw !== "object") {
        return {edit: null, error: "Edit " + number + " must be an object."};
    }
    const record = /** @type {Record<string, unknown>} */ (raw);
    const anchor = record.anchor;
    if (anchor !== "start" && anchor !== "end") {
        return {edit: null, error: "Edit " + number + " must count from the start or the end of the name."};
    }
    const {offset, remove} = record;
    if (!isCount(offset) || !isCount(remove)) {
        return {edit: null, error: "Edit " + number + " must have a position and a length of 0 or more."};
    }
    const insert = record.insert ?? "";
    if (typeof insert !== "string" || LONE_SURROGATE.test(insert)) {
        return {edit: null, error: "Edit " + number + " must insert text."};
    }
    if (Array.from(insert).length > MAX_INSERT_LENGTH) {
        return {edit: null, error: "Edit " + number + " inserts more than " + MAX_INSERT_LENGTH + " characters."};
    }
    if (holdsASeparator(insert)) {
        return {edit: null, error: "Edit " + number + " must contain a filename without a path."};
    }
    if (!Object.hasOwn(record, "case")) {
        return {edit: {anchor, offset, remove, insert}, error: ""};
    }
    const editCase = record.case;
    if (editCase !== "upper" && editCase !== "lower" && editCase !== "title") {
        return {edit: null, error: "Edit " + number + " must change the case to upper, lower, or title."};
    }
    if (insert !== "") {
        return {edit: null, error: "Edit " + number + " must change the case without inserting text."};
    }
    if (remove === 0) {
        return {edit: null, error: "Edit " + number + " must change the case of at least one character."};
    }
    return {edit: {anchor, offset, remove, insert: "", case: editCase}, error: ""};
}

/**
 * Validates the posted `{items, include_extension}` shape.
 * @param {unknown} raw
 * @returns {{list: RenameEditList|null, error: string}}
 */
function parseEditList(raw) {
    const record = raw !== null && typeof raw === "object" ? /** @type {Record<string, unknown>} */ (raw) : {};
    const items = record.items ?? [];
    if (!Array.isArray(items)) {
        return {list: null, error: "The edits must be a list."};
    }
    if (items.length > MAX_EDITS) {
        return {list: null, error: "A rename holds at most " + MAX_EDITS + " edits."};
    }
    const includeExtension = record.include_extension ?? false;
    if (typeof includeExtension !== "boolean") {
        return {list: null, error: "The edits must say whether they include the extension."};
    }
    /** @type {RenameEdit[]} */
    const edits = [];
    for (let index = 0; index < items.length; index++) {
        const {edit, error} = parseEdit(items[index], index + 1);
        if (edit === null) {
            return {list: null, error};
        }
        edits.push(edit);
    }
    return {list: {items: edits, includeExtension}, error: ""};
}

/**
 * Reads the dialog's `edits` field, where an empty field is no edits.
 * @param {string} json
 * @returns {{list: RenameEditList|null, error: string}}
 */
function parseEditListJson(json) {
    if (json.trim() === "") {
        return {list: emptyEditList(), error: ""};
    }
    /** @type {unknown} */
    let raw;
    try {
        raw = JSON.parse(json);
    } catch {
        return {list: null, error: "The edits could not be read."};
    }
    if (raw === null || typeof raw !== "object") {
        return {list: null, error: "The edits could not be read."};
    }
    return parseEditList(raw);
}

/**
 * The value of the dialog's `edits` field, empty when the list holds no edits.
 * @param {RenameEditList} list
 * @returns {string}
 */
function serializeEditList(list) {
    if (list.items.length === 0) {
        return "";
    }
    return JSON.stringify({
        items: list.items.map(({anchor, offset, remove, insert, case: editCase}) => (
            editCase === undefined ? {anchor, offset, remove, insert} : {anchor, offset, remove, insert, case: editCase}
        )),
        include_extension: list.includeExtension,
    });
}

/**
 * The range of a case edit in its new case, where title case reads the range as a whole name.
 * @param {string} range
 * @param {"upper"|"lower"|"title"} editCase
 * @param {import("app/rename-rules").CaseVocabulary} caseVocabulary
 * @returns {string}
 */
function recaseRange(range, editCase, caseVocabulary) {
    switch (editCase) {
        case "upper":
            return range.toUpperCase();
        case "lower":
            return range.toLowerCase();
        default:
            return titleCase(range, caseVocabulary);
    }
}

/**
 * The text with one edit applied, or null when its splice does not fit the text.
 * @param {string} text
 * @param {RenameEdit} edit
 * @param {import("app/rename-rules").CaseVocabulary} [caseVocabulary] The words title case reads.
 * @returns {string|null}
 */
function spliceEdit(text, edit, caseVocabulary = EMPTY_CASE_VOCABULARY) {
    const chars = Array.from(text);
    const start = edit.anchor === "start" ? edit.offset : chars.length - edit.offset - edit.remove;
    const end = start + edit.remove;
    if (start < 0 || end > chars.length) {
        return null;
    }
    const insert = edit.case === undefined
        ? edit.insert
        : recaseRange(chars.slice(start, end).join(""), edit.case, caseVocabulary);
    return chars.slice(0, start).join("") + insert + chars.slice(end).join("");
}

/**
 * The editable part of a name and the tail the edits leave alone.
 * @param {string} name
 * @param {boolean} includeExtension
 * @param {SubtitleVocabulary} vocabulary
 * @param {boolean} preserve
 * @returns {[string, string]}
 */
function splitEditable(name, includeExtension, vocabulary, preserve) {
    const [stem, extension] = splitExtension(name, false);
    if (includeExtension || extension === "") {
        return [name, ""];
    }
    const tags = preserve ? splitSubtitleTags(name, vocabulary)[1] : "";
    const editable = stem.slice(0, stem.length - tags.length);
    return [editable, name.slice(editable.length)];
}

/**
 * Replays the list on a final name.
 * @param {string} name
 * @param {RenameEditList} list
 * @param {SubtitleVocabulary} vocabulary
 * @param {boolean} preserve Whether subtitle tags stay outside the editable part.
 * @param {import("app/rename-rules").CaseVocabulary} [caseVocabulary] The words title case reads.
 * @returns {{name: string, skipped: number[], empty: boolean}} The edited name, the 1-based
 *   numbers of the edits that did not fit, and whether the editable part ended up empty.
 */
function applyEdits(name, list, vocabulary, preserve, caseVocabulary = EMPTY_CASE_VOCABULARY) {
    if (list.items.length === 0) {
        return {name, skipped: [], empty: false};
    }
    const [start, tail] = splitEditable(name, list.includeExtension, vocabulary, preserve);
    let editable = start;
    /** @type {number[]} */
    const skipped = [];
    list.items.forEach((edit, index) => {
        const next = spliceEdit(editable, edit, caseVocabulary);
        if (next === null) {
            skipped.push(index + 1);
            return;
        }
        editable = next;
    });
    return {name: editable + tail, skipped, empty: editable === ""};
}

/**
 * Converts a caret index in UTF-16 units, as an input reports it, to a code point offset.
 * @param {string} value
 * @param {number} index
 * @returns {number}
 */
function codePointOffset(value, index) {
    return Array.from(value.slice(0, index)).length;
}

export {
    MAX_EDITS,
    MAX_INSERT_LENGTH,
    applyEdits,
    codePointOffset,
    emptyEditList,
    holdsASeparator,
    parseEditList,
    parseEditListJson,
    serializeEditList,
    spliceEdit,
    splitEditable,
};
