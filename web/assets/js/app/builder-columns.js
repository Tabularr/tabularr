/**
 * The columns the three preset builders name: their keys, their sources, and their labels.
 */

import {getFieldMeta} from "app/condition-catalog";
import {escapeHtml} from "app/core";
import {buildSourceOptions, sourceLabel} from "app/source-options";

/** @typedef {{source: string, field: string}} BuilderColumn */

/** @param {BuilderColumn} column @returns {string} */
export const columnKey = (column) => column.source + "." + column.field;

/** @param {string} key @returns {BuilderColumn} */
export const columnOfKey = (key) => ({source: key.slice(0, key.indexOf(".")), field: key.slice(key.indexOf(".") + 1)});

/** @param {BuilderColumn} column @returns {boolean} whether a column names both a source and a field */
export const isWholeColumn = (column) => column.source !== "" && column.field !== "";

/**
 * The sources of the catalog in menu order, each with the name of the family it sits under and
 * the icon the source menu draws beside it.
 *
 * @param {Array<*>} groups
 * @returns {Array<{source: string, label: string, family: string, title: string, disabled: boolean, icon: *, iconTitle: string}>}
 */
export function sourceEntries(groups) {
    return buildSourceOptions(groups).flatMap((option) => (option.children || [option]).map((leaf) => ({
        source: leaf.value,
        label: leaf.label,
        family: option.children ? option.label : "",
        title: leaf.title || "",
        disabled: leaf.disabled === true,
        icon: leaf.icon || null,
        iconTitle: leaf.iconTitle || "",
    })));
}

/**
 * The heading over one category of a list of columns, such as a family of sources or a source.
 * The builders' picker and the table's Add Column draw every such heading with it.
 *
 * @param {string} name
 * @returns {string}
 */
export function columnCategoryHeadingHtml(name) {
    return `<div class="menu-heading menu-heading--category" role="presentation">${escapeHtml(name)}</div>`;
}

/** @param {Array<*>} catalog @param {string} source @returns {Array<*>} */
export function fieldsOf(catalog, source) {
    return catalog.find((group) => group.group === source)?.fields || [];
}

/** What stands between the two parts of a column's name. */
export const COLUMN_SEPARATOR = " › ";

/** @param {Array<*>} catalog @param {BuilderColumn} column @returns {{source: string, field: string}} the names of both parts */
export function columnNames(catalog, column) {
    const group = catalog.find((candidate) => candidate.group === column.source);
    const field = getFieldMeta(catalog, column.source, column.field);
    return {source: group ? sourceLabel(group) : column.source, field: field?.label || column.field};
}

/** @param {Array<*>} catalog @param {BuilderColumn} column @returns {string} such as "Audio › Language" */
export function columnLabel(catalog, column) {
    const {source, field} = columnNames(catalog, column);
    return source + COLUMN_SEPARATOR + field;
}
