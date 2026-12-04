/**
 * The builder buffer the templates view stashes and puts back, and the row renderer and normalizer
 * of each builder.
 */
import {appState} from "app/state";
import {normalizeBuilderColumn, renderColumnBuilderRows} from "app/column-builder";
import {fbNormalizeRule, renderFilterBuilderRows} from "app/filter-builder";
import {renderStyleBuilderRows, sbNormalizeStyle} from "app/style-builder";

/** @typedef {"column"|"filter"|"style"} TemplateType */

/**
 * The current builder buffer, which holds the rules, the columns or the styles.
 * @param {TemplateType} type
 * @returns {*[]}
 */
export function templateBuffer(type) {
    switch (type) {
        case "column":
            return appState.columnBuilderColumns;
        case "filter":
            return appState.filterBuilderRules;
        case "style":
            return appState.styleBuilderRules;
    }
}

/**
 * Writes the builder buffer, which holds the rules, the columns or the styles.
 * @param {TemplateType} type
 * @param {*[]} value
 */
export function setTemplateBuffer(type, value) {
    switch (type) {
        case "column":
            appState.columnBuilderColumns = value;
            break;
        case "filter":
            appState.filterBuilderRules = value;
            break;
        case "style":
            appState.styleBuilderRules = value;
            break;
    }
}

/** @param {TemplateType} type */
export function templateRowRenderer(type) {
    switch (type) {
        case "column":
            return renderColumnBuilderRows;
        case "filter":
            return renderFilterBuilderRows;
        case "style":
            return renderStyleBuilderRows;
    }
}

/** What turns a stored row into one the builder holds. @param {TemplateType} type */
export function templateRowNormalizer(type) {
    return type === "column" ? normalizeBuilderColumn : type === "filter" ? fbNormalizeRule : sbNormalizeStyle;
}
