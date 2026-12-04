/**
 * The recorded values of the run a results view shows, as a condition group the filter and
 * style builders offer beside the catalog's.
 *
 * The server writes the group on the results strip as `data-task-result-fields`. The strip
 * swaps with the table, so the group always belongs to the run in view, and outside a results
 * view there is none. A finder's Result field names each state by its value and carries the
 * run's word for it in `value_labels`.
 */

import {EPISODE_ORDINAL_FIELD, episodeOrdinalLabel, episodeOrdinalValue} from "app/episode-ordinal";

/** The rule source of a recorded value, matching TaskResultFields::SOURCE on the server. */
export const TASK_RESULT_SOURCE = "task_result";

/**
 * The run's condition group, or null outside a results view and for an unreadable header.
 *
 * @param {ParentNode} [root]
 * @returns {{group: string, label: string, multi_track: boolean, calculated: boolean, fields: Array<*>} | null}
 */
export function taskResultConditionGroup(root = document) {
    const host = root.querySelector("[data-task-result-fields]");
    const raw = String(host?.getAttribute("data-task-result-fields") || "");
    if (raw === "") {
        return null;
    }
    let parsed;
    try {
        parsed = JSON.parse(raw);
    } catch {
        return null;
    }
    if (!parsed || parsed.group !== TASK_RESULT_SOURCE || !Array.isArray(parsed.fields) || parsed.fields.length === 0) {
        return null;
    }
    return {
        group: TASK_RESULT_SOURCE,
        label: String(parsed.label || ""),
        multi_track: false,
        calculated: false,
        fields: parsed.fields.map((/** @type {*} */ field) => ({...field, key: `${TASK_RESULT_SOURCE}.${field.field}`})),
    };
}

/**
 * The catalog with the run's group last, in place of any group an earlier run left.
 *
 * @param {Array<*>} catalog
 * @param {ParentNode} [root]
 * @returns {Array<*>}
 */
export function withTaskResultGroup(catalog, root = document) {
    const base = (Array.isArray(catalog) ? catalog : []).filter((group) => group?.group !== TASK_RESULT_SOURCE);
    const group = taskResultConditionGroup(root);
    return group ? [...base, group] : base;
}

/**
 * The label a value reads by: the field's name for a stored code, the run's word for a Result
 * state, else the value itself. A value of several codes, such as `CM HI`, is named code by
 * code, as `FieldValueNames::name()` names it.
 *
 * @param {*} meta the field's catalog entry
 * @param {string} value
 * @returns {string}
 */
export function conditionValueLabel(meta, value) {
    if (meta?.field === EPISODE_ORDINAL_FIELD) {
        return episodeOrdinalLabel(value);
    }
    const labels = meta?.value_labels;
    if (!labels || typeof labels !== "object") {
        return value;
    }
    const named = (/** @type {string} */ code) => Object.prototype.hasOwnProperty.call(labels, code);
    if (named(value)) {
        return String(labels[value]);
    }
    const codes = value.split(" ");
    return codes.length > 1 && codes.every(named) ? codes.map((code) => String(labels[code])).join(", ") : value;
}

/**
 * The code a typed name stands for, so a rule keeps what the column stores. A value that is a
 * code already, and one the field gives no single code for, is kept as it is.
 *
 * @param {*} meta the field's catalog entry
 * @param {string} value
 * @returns {string}
 */
export function conditionValueCode(meta, value) {
    if (meta?.field === EPISODE_ORDINAL_FIELD) {
        return episodeOrdinalValue(value);
    }
    const labels = meta?.value_labels;
    if (!labels || typeof labels !== "object" || Object.prototype.hasOwnProperty.call(labels, value)) {
        return value;
    }
    const name = value.trim().toLowerCase();
    const codes = Object.keys(labels).filter((code) => String(labels[code]).toLowerCase() === name);
    return codes.length === 1 ? codes[0] : value;
}
