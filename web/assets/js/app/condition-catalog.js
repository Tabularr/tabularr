/**
 * The filter condition catalog: the operator labels, the rule shape and the option lists a
 * condition row is built from.
 *
 * It exports the operator label maps, the catalog lookups, the option builders for source,
 * track, field and operator, the rule normalizers and mutators, and `createMediaSuggest`,
 * the suggestion provider every media vocabulary host uses.
 */

import {requestJson} from "app/json-request";
import {decorateFieldOption, ensureGroupFieldPopulation, refreshMarkersWhenIdle} from "app/field-population";
import {hintValues} from "app/condition-values";
import {escapeHtml} from "app/core";
import {conditionValueLabel, TASK_RESULT_SOURCE} from "app/task-result-conditions";

export const FILTER_OPERATOR_LABELS = {
    eq: "=", neq: "≠", contains: "contains", not_contains: "does not contain", starts_with: "starts with", ends_with: "ends with", gt: ">", gte: "≥", lt: "<", lte: "≤", is_null: "is empty", is_not_null: "is not empty",
    has_any: "has any of", has_all: "has all of", has_none: "has none of", has_exactly: "has exactly", is_untagged: "is untagged", is_tagged: "is tagged",
};

export const FILTER_OPERATOR_LABELS_DATE = {
    eq: "on", neq: "not on", gt: "newer than", gte: "newer than or on", lt: "older than", lte: "older than or on", is_null: "is empty", is_not_null: "is not empty",
};

export const COMPARISON_OPERATOR_LABELS = {
    eq: "=", neq: "≠", gt: ">", gte: "≥", lt: "<", lte: "≤",
    percent_above_gte: "At least % above", percent_below_gte: "At least % below",
    percent_difference_gt: "Differs by %",
};

export const DATE_FIELD_TYPES = new Set(["unix_timestamp"]);
export const PERCENT_COMPARISON_OPERATORS = new Set([
    "percent_above_gte", "percent_below_gte", "percent_difference_gt",
]);
const DISTINCT_SUGGESTION_LIMIT = 256;

/** The highest track position a rule accepts, matching TrackPosition::MAX on the server. */
export const MAX_TRACK_POSITION = 99;

/** The numbered positions the Track list offers. A higher one can be typed. */
const LISTED_TRACK_POSITIONS = 10;

/** @param {Array<*>} catalog @param {string} source @returns {*|null} */
export function getGroup(catalog, source) {
    return catalog.find((group) => group.group === source) || null;
}

/** @param {Array<*>} catalog @param {string} source @param {string} field @returns {*|null} */
export function getFieldMeta(catalog, source, field) {
    const group = getGroup(catalog, source);
    if (!group) {
        return null;
    }
    return group.fields.find((candidate) => candidate.field === field) || null;
}

/**
 * Builds the visible field options for one catalog group.
 *
 * @param {Array<*>} catalog
 * @param {string} source
 * @param {string} [currentField]
 * @param {() => void} [onPopulationChange]
 * @param {boolean} [loadPopulation]
 * @returns {import('app/combobox').ComboboxOption[]}
 */
export function buildFieldOptions(catalog, source, currentField, onPopulationChange = () => {}, loadPopulation = true) {
    const group = getGroup(catalog, source);
    if (!group) {
        return [];
    }
    if (loadPopulation) {
        ensureGroupFieldPopulation(source, () => refreshMarkersWhenIdle(onPopulationChange));
    }
    const visible = group.fields.filter((field) => !field.hidden || field.field === currentField);
    const options = visible.map((field) => decorateFieldOption({
        value: field.field,
        label: field.label,
    }, String(field.key || (source + "." + field.field))));
    return [{value: "", label: ""}, ...options];
}

/** @param {Array<*>} catalog @param {string} source @param {string} field @returns {import('app/combobox').ComboboxOption[]} */
export function buildOperatorOptions(catalog, source, field) {
    const meta = getFieldMeta(catalog, source, field);
    if (!source || !field || !meta) {
        return [{value: "eq", label: FILTER_OPERATOR_LABELS.eq}];
    }
    const labelMap = DATE_FIELD_TYPES.has(String(meta.type || ""))
        ? FILTER_OPERATOR_LABELS_DATE
        : FILTER_OPERATOR_LABELS;
    const operators = meta.operators || ["eq", "neq", "contains", "not_contains", "is_null", "is_not_null"];
    return operators.map((operator) => ({
        value: operator,
        label: /** @type {Record<string,string>} */ (labelMap)[operator]
            || /** @type {Record<string,string>} */ (FILTER_OPERATOR_LABELS)[operator]
            || operator,
    }));
}

/** @param {Array<*>} catalog @param {string} source @param {string} field @returns {import('app/combobox').ComboboxOption[]} */
export function buildComparisonOperatorOptions(catalog, source, field) {
    const comparison = getFieldMeta(catalog, source, field)?.comparison;
    if (!comparison) {
        return [{value: "eq", label: "="}];
    }
    const operators = comparison.kind === "number" ? ["eq", "neq", "gt", "gte", "lt", "lte"] : ["eq", "neq"];
    if (comparison.percent) {
        operators.push("percent_above_gte", "percent_below_gte", "percent_difference_gt");
    }
    return operators.map((value) => ({value, label: COMPARISON_OPERATOR_LABELS[value]}));
}

/**
 * The catalog with the columns a column can be compared with. The selected one is kept, whatever
 * it is, so an old rule shows what it compares.
 *
 * @param {Array<*>} catalog @param {string} source @param {string} field
 * @param {{source?: string, field?: string}|null} [selected]
 * @returns {Array<*>}
 */
export function comparisonCatalog(catalog, source, field, selected = null) {
    const domain = getFieldMeta(catalog, source, field)?.comparison?.domain;
    const isSelected = (group, candidate) => group.group === selected?.source && candidate.field === selected?.field;
    return catalog.map((group) => ({...group, fields: group.fields.filter((candidate) => isSelected(group, candidate)
        || (Boolean(domain) && candidate.comparison?.domain === domain && (group.group !== source || candidate.field !== field)))}))
        .filter((group) => group.fields.length > 0);
}

/** @param {Array<*>} catalog @param {*} rule @returns {string|null} */
export function comparisonRuleError(catalog, rule) {
    if (!Object.prototype.hasOwnProperty.call(rule || {}, "compare_to")) {
        return null;
    }
    const left = getFieldMeta(catalog, rule.source, rule.field)?.comparison;
    const right = getFieldMeta(catalog, rule.compare_to?.source, rule.compare_to?.field)?.comparison;
    if (!left || !right || left.domain !== right.domain) {
        return "Select a compatible comparison field.";
    }
    if (!buildComparisonOperatorOptions(catalog, rule.source, rule.field).some((option) => option.value === rule.operator)) {
        return "Select a comparison operator.";
    }
    if (PERCENT_COMPARISON_OPERATORS.has(rule.operator)) {
        const percent = String(rule.percent || "");
        if (percent.length > 32 || !/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/.test(percent)
            || Number(percent) <= 0 || !Number.isFinite(Number(percent))
            || (rule.operator === "percent_below_gte" && Number(percent) > 100)) {
            return "Enter a valid positive percentage.";
        }
    }
    return null;
}

/** @param {{values?: *, value?: *}} rule @returns {string[]} */
export function normalizeRuleValues(rule) {
    const rawValues = rule?.values;
    if (Array.isArray(rawValues)) {
        return rawValues.map(String).filter((value) => value !== "");
    }
    if (rawValues !== undefined && rawValues !== null && rawValues !== "") {
        return [String(rawValues)];
    }

    const legacyValue = rule?.value;
    if (Array.isArray(legacyValue)) {
        return legacyValue.map(String).filter((value) => value !== "");
    }
    if (legacyValue !== undefined && legacyValue !== null && legacyValue !== "") {
        return [String(legacyValue)];
    }
    return [];
}

/**
 * The track position a raw `track` value names: a number from 1 to MAX_TRACK_POSITION,
 * "last", "same" or "none". Anything else means any track, which a rule stores by leaving
 * the key out. "same" ties a filter rule to the other Same rules on its source, so they all
 * have to match one track, and "none" ties it to the other No Track rules on its source, so
 * the file must have no track that matches all of them.
 *
 * @param {*} raw
 * @returns {number|"last"|"same"|"none"|undefined}
 */
export function normalizeTrack(raw) {
    const text = String(raw ?? "").trim().toLowerCase();
    if (text === "last" || text === "same" || text === "none") {
        return text;
    }
    if (!/^[1-9][0-9]*$/.test(text)) {
        return undefined;
    }
    const position = Number(text);
    return position <= MAX_TRACK_POSITION ? position : undefined;
}

/** @param {Array<*>} catalog @param {string} source @returns {boolean} */
export function isMultiTrackSource(catalog, source) {
    return Boolean(getGroup(catalog || [], source)?.multi_track);
}

/**
 * The Track list: any track, Same and No Track when `same` is set, the first positions, and
 * the last track. Same sits beside Any because both leave the position open and differ only
 * in whether rules share a track, and No Track follows it, because it joins the rules on
 * one track as Same does and then asks for no such track. A style has nothing to share a
 * track with, so the style builder leaves `same` off. A stored position past the listed
 * ones is added, so the list always shows the rule's value.
 *
 * @param {number|"last"|"same"|"none"|undefined} track
 * @param {{same?: boolean, sameTitle?: string}} [options]
 * @returns {import('app/combobox').ComboboxOption[]}
 */
export function buildTrackOptions(track, {same = false, sameTitle = "Every Same rule on this source must match one track"} = {}) {
    const options = [{value: "", label: "Any", title: "Each rule checks every track on its own"}];
    if (same) {
        options.push({value: "same", label: "Same", title: sameTitle});
        options.push({value: "none", label: "No Track", title: "Matches a file with no track that meets every No Track rule on this source"});
    }
    for (let position = 1; position <= LISTED_TRACK_POSITIONS; position++) {
        options.push({value: String(position), label: String(position)});
    }
    if (typeof track === "number" && track > LISTED_TRACK_POSITIONS) {
        options.push({value: String(track), label: String(track)});
    }
    options.push({value: "last", label: "Last"});
    return options;
}

/**
 * The words a chip uses for a track position, such as "Track 2", "Last track", "Same
 * track" or "No track", or "" for any track.
 *
 * @param {*} track
 * @returns {string}
 */
export function trackLabel(track) {
    const position = normalizeTrack(track);
    if (position === undefined) {
        return "";
    }
    if (position === "last") {
        return "Last track";
    }
    if (position === "none") {
        return "No track";
    }
    return position === "same" ? "Same track" : `Track ${position}`;
}

/**
 * Sets the track a rule names from the Track list or typed text. A blank value or "any"
 * clears it. Typed text that names no position, such as "0" or a number past
 * MAX_TRACK_POSITION, leaves the rule as it was, and so do "same" and "none" unless `same`
 * is set.
 *
 * @param {*} rule
 * @param {string} value
 * @param {{same?: boolean}} [options]
 */
export function applyTrackChange(rule, value, {same = false} = {}) {
    const text = String(value ?? "").trim().toLowerCase();
    if (text === "" || text === "any") {
        delete rule.track;
        return;
    }
    const track = normalizeTrack(text);
    if (track !== undefined && (same || (track !== "same" && track !== "none"))) {
        rule.track = track;
    }
}

/** @param {*} rule @returns {*} */
export function normalizeRule(rule) {
    const normalized = {
        id: String(rule?.id || "rule_" + Math.random().toString(36).slice(2, 10)),
        source: String(rule?.source ?? ""),
        field: String(rule?.field ?? ""),
        operator: String(rule?.operator ?? "eq"),
        values: Object.prototype.hasOwnProperty.call(rule || {}, "compare_to") ? [] : normalizeRuleValues(rule),
        enabled: rule?.enabled !== false,
        connector: rule?.connector === "or" ? "or" : "and",
    };
    if (Object.prototype.hasOwnProperty.call(rule || {}, "compare_to")) {
        normalized.compare_to = rule.compare_to && typeof rule.compare_to === "object"
            ? {source: String(rule.compare_to.source || ""), field: String(rule.compare_to.field || "")}
            : {source: "", field: ""};
        if (PERCENT_COMPARISON_OPERATORS.has(normalized.operator)
            && Object.prototype.hasOwnProperty.call(rule, "percent")) {
            normalized.percent = String(rule.percent ?? "");
        }
    }
    const track = normalizeTrack(rule?.track);
    if (track !== undefined) {
        normalized.track = track;
    }
    return normalized;
}

/** @returns {{id:string,source:string,field:string,operator:string,values:string[],enabled:boolean,connector:string}} */
export function createEmptyRule() {
    return normalizeRule({source: "", field: "", operator: "eq", values: []});
}

/** @returns {string} */
export function defaultFieldForSource() {
    return "";
}

/** @param {Array<*>} catalog @param {string} source @param {string} field @returns {string} */
export function defaultOperatorForField(catalog, source, field) {
    if (!source || !field) {
        return "eq";
    }
    return getFieldMeta(catalog, source, field)?.operators?.[0] || "eq";
}

/** @param {string} operator @returns {boolean} */
export function isNoValueOperator(operator) {
    return ["is_null", "is_not_null", "is_untagged", "is_tagged"].includes(operator);
}

/**
 * Whether a rule has no value where its operator takes one, as a row somebody is still building
 * does. A comparison of two fields holds no values.
 *
 * @param {*} rule
 * @returns {boolean}
 */
export function isUnfinishedRule(rule) {
    return !isNoValueOperator(String(rule?.operator || ""))
        && !Object.prototype.hasOwnProperty.call(rule || {}, "compare_to")
        && normalizeRuleValues(rule).length === 0;
}

/** @param {*} rule @returns {boolean} whether a row names neither a source nor a field */
export function isBlankRule(rule) {
    return !rule?.source && !rule?.field;
}

/**
 * The rules that stay. An OR on a rule left out still ends the group before it.
 *
 * @param {Array<*>} rules
 * @param {(rule: *) => boolean} isLeftOut
 * @returns {Array<*>}
 */
export function rulesWithout(rules, isLeftOut) {
    const kept = [];
    for (const rule of rules) {
        if (!isLeftOut(rule)) {
            kept.push(rule);
        } else if (rule?.connector === "or" && kept.length > 0) {
            kept[kept.length - 1] = {...kept[kept.length - 1], connector: "or"};
        }
    }
    return kept;
}

/** @param {*} rule @param {Array<*>} catalog @param {string} source */
export function applySourceChange(rule, catalog, source) {
    if (!isMultiTrackSource(catalog, source)) {
        delete rule.track;
    }
    rule.source = source;
    rule.field = defaultFieldForSource();
    rule.operator = defaultOperatorForField(catalog, source, rule.field);
    rule.values = [];
}

/** @param {*} rule @param {Array<*>} catalog @param {string} field */
export function applyFieldChange(rule, catalog, field) {
    rule.field = field;
    rule.operator = defaultOperatorForField(catalog, rule.source, field);
    rule.values = [];
}

/** @param {*} rule @param {string} operator */
export function applyOperatorChange(rule, operator) {
    rule.operator = operator;
}

/** @param {*} rule @param {string} connector */
export function applyConnectorChange(rule, connector) {
    rule.connector = connector === "or" ? "or" : "and";
}

/** @param {Array<*>} catalog @param {string} selectedSource @returns {string} */
export function renderSourceOptions(catalog, selectedSource) {
    const empty = `<option value="" ${selectedSource ? "" : "selected"}></option>`;
    return empty + catalog.map((group) =>
        `<option value="${escapeHtml(group.group)}" ${group.group === selectedSource ? "selected" : ""}>${escapeHtml(group.label)}</option>`,
    ).join("");
}

/** @param {Array<*>} catalog @param {string} source @param {string} selectedField @returns {string} */
export function renderFieldOptions(catalog, source, selectedField) {
    const group = getGroup(catalog, source);
    if (!group) {
        return "<option value=\"\" selected></option>";
    }
    const empty = `<option value="" ${selectedField ? "" : "selected"}></option>`;
    return empty + group.fields.map((field) =>
        `<option value="${escapeHtml(field.field)}" ${field.field === selectedField ? "selected" : ""}>${escapeHtml(field.label)}</option>`,
    ).join("");
}

/** @param {Array<*>} catalog @param {string} source @param {string} field @param {string} selectedOperator @returns {string} */
export function renderOperatorOptions(catalog, source, field, selectedOperator) {
    return buildOperatorOptions(catalog, source, field).map((option) =>
        `<option value="${escapeHtml(option.value)}" ${option.value === selectedOperator ? "selected" : ""}>${escapeHtml(option.label)}</option>`,
    ).join("");
}

/**
 * Builds the media-filter suggestion provider every media vocabulary host uses.
 *
 * @param {{getCatalog: () => Array<*>, getLookupData: () => *}} host
 * @returns {(rule: *, meta: *, query: string) => Promise<Array<{value:string,label:string,isTemplate?:boolean}>>}
 */
export function createMediaSuggest(host) {
    return async (rule, meta, query) => {
        const valueType = meta?.value_type || "free";
        if ((valueType === "id_map" || valueType === "name_map") && meta?.lookup_type) {
            const pool = host.getLookupData()?.[meta.lookup_type] || [];
            const useName = valueType === "name_map";
            // A library folder's entry names its library, which the menu shows beside its path
            // and which a query finds as well.
            return pool
                .filter((item) => `${item.name || ""}
${item.group || ""}`.toLowerCase().includes(query))
                .map((item) => ({
                    ...(useName
                        ? {value: String(item.name), label: String(item.name)}
                        : {value: String(item.id), label: String(item.name)}),
                    ...(item.group ? {group: String(item.group)} : {}),
                }));
        }

        if (valueType === "static_enum" && Array.isArray(meta?.static_values)) {
            return namedValues(meta, meta.static_values)
                .filter((item) => item.label.toLowerCase().includes(query));
        }

        // A field of named codes that asks the library for nothing offers every code it names.
        if (meta?.value_labels && valueType !== "enum") {
            return namedValues(meta, Object.keys(meta.value_labels))
                .filter((item) => item.label.toLowerCase().includes(query));
        }

        // A recorded value belongs to one run, and the catalog's distinct values know no run.
        if (rule.source === TASK_RESULT_SOURCE) {
            return [];
        }

        if (getGroup(host.getCatalog(), rule.source)?.calculated) {
            return templateSuggestions(meta, query);
        }

        let url;
        try {
            const queryArg = query === "" ? "" : `&q=${encodeURIComponent(query)}`;
            url = `/ui/media/filter/distinct-values?source=${encodeURIComponent(rule.source)}&field=${encodeURIComponent(rule.field)}&limit=${DISTINCT_SUGGESTION_LIMIT}${queryArg}`;
        } catch {
            return [];
        }
        const response = await requestJson(url);
        const payload = response.data;
        if (!response.ok || !payload?.ok) {
            return [];
        }
        const data = payload.data;
        const values = Array.isArray(data) ? data : (Array.isArray(data?.values) ? data.values : []);
        const overLimit = Array.isArray(data) ? false : Boolean(data?.over_limit);
        try {
            if (overLimit) {
                return templateSuggestions(meta, query);
            }
            return namedValues(meta, values);
        } catch {
            return [];
        }
    };
}

/**
 * Values as menu items by their names. Two codes that share a name each show their code too.
 *
 * @param {*} meta the field's catalog entry
 * @param {Array<*>} values
 * @returns {Array<{value:string,label:string}>}
 */
function namedValues(meta, values) {
    const items = values.map((value) => ({value: String(value), label: conditionValueLabel(meta, String(value))}));
    return items.map((item) => items.some((other) => other !== item && other.label === item.label)
        ? {value: item.value, label: `${item.label} (${item.value})`}
        : item);
}

/** @param {*} meta @param {string} query @returns {Array<{value:string,label:string,isTemplate:true}>} */
function templateSuggestions(meta, query) {
    return hintValues(meta)
        .filter((value) => String(value).toLowerCase().includes(query))
        .map((value) => ({value: String(value), label: String(value), isTemplate: true}));
}
