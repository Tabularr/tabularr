/**
 * The columns a style decorates: their order and the conditions they share.
 */

import {columnKey, fieldsOf, sourceEntries} from "app/builder-columns";
import {buildOperatorOptions, isMultiTrackSource} from "app/condition-catalog";

/** @typedef {import("app/builder-columns").BuilderColumn} StyleColumn */

/** @param {*} raw @returns {StyleColumn[]} the distinct complete columns of a stored style */
export function normalizeStyleColumns(raw) {
    /** @type {Map<string, StyleColumn>} */
    const columns = new Map();
    (Array.isArray(raw) ? raw : []).forEach((entry) => {
        const column = {source: String(entry?.source ?? ""), field: String(entry?.field ?? "")};
        if (column.source !== "" && column.field !== "") {
            columns.set(columnKey(column), column);
        }
    });
    return [...columns.values()];
}

/**
 * The columns in the order the source menu and the catalog list them, so the first one does
 * not depend on the order they were picked in. A column the catalog lacks keeps its place at
 * the end.
 *
 * @param {Array<*>} catalog @param {StyleColumn[]} columns @returns {StyleColumn[]}
 */
export function sortStyleColumns(catalog, columns) {
    /** @type {Map<string, number>} */
    const rank = new Map();
    sourceEntries(catalog).forEach(({source}) => {
        fieldsOf(catalog, source).forEach((field) => rank.set(source + "." + field.field, rank.size));
    });
    const place = (column) => rank.get(columnKey(column)) ?? Number.MAX_SAFE_INTEGER;
    return [...columns].sort((a, b) => place(a) - place(b));
}

/**
 * The operators every column takes, in the first column's order.
 *
 * @param {Array<*>} catalog @param {StyleColumn[]} columns
 * @returns {import("app/combobox").ComboboxOption[]}
 */
export function sharedOperatorOptions(catalog, columns) {
    const [first, ...rest] = columns;
    const options = buildOperatorOptions(catalog, first?.source || "", first?.field || "");
    const others = rest.map((column) => new Set(buildOperatorOptions(catalog, column.source, column.field).map((option) => option.value)));
    return options.filter((option) => others.every((values) => values.has(option.value)));
}

/** @param {Array<*>} catalog @param {StyleColumn[]} columns @returns {boolean} */
export function hasTrackColumn(catalog, columns) {
    return columns.some((column) => isMultiTrackSource(catalog, column.source));
}
