/**
 * Value editing for one condition row: a token field per value cell, the date and time
 * shortcuts, and the suggestions that fill the field's menu.
 *
 * It exports `createConditionValues`, which binds to one host's rule buffer, plus the hint
 * helpers a row renderer calls directly. A suggestion list is cached per field and query, so
 * a reopened row reuses what the last one fetched.
 */

import {toast} from "app/toast";
import {escapeHtml} from "app/core";
import {dateFieldHtml, dateFieldValue, setDateFieldValue, settleDateInput} from "app/date-field";
import {createTokenField, unmatchedNameMessage} from "app/token-field";
import {prefetchValueCatalogs, valueNamed} from "app/value-catalogs";
import {EPISODE_ORDINAL_FIELD} from "app/episode-ordinal";
import {conditionValueCode, conditionValueLabel} from "app/task-result-conditions";
import {bindDateValuePopover, dateButtonHtml} from "app/date-value-popover";

/** @type {Map<string, Array<{value:string,label:string,isTemplate?:boolean,group?:string}>>} */
const suggestionCache = new Map();

/** @type {Map<string, Promise<Array<{value:string,label:string,isTemplate?:boolean,group?:string}>>>} */
const suggestionInflight = new Map();

/**
 * The years a rule on a year field can count back from this one, in the words a filter stores and
 * the server reads, so a filter of recent years moves with the date.
 */
export const RELATIVE_YEARS = ["this year", "last year", "5 years ago", "10 years ago", "20 years ago"];

/**
 * The year a year counted back from this one names on `today`, read as the server's
 * `FilterValueParser::relativeYear()` reads it, or null for any other text.
 * @param {string} value @param {Date} [today] @returns {number|null}
 */
export function relativeYearOf(value, today = new Date()) {
    const words = String(value).trim().replace(/\s+/g, " ").toLowerCase();
    const counted = /^([1-9][0-9]{0,3}) years ago$/.exec(words);
    const back = words === "this year" ? 0
        : words === "last year" || words === "1 year ago" ? 1
            : counted && counted[1] !== "1" ? Number(counted[1]) : null;
    return back === null ? null : today.getFullYear() - back;
}

/** @param {*} meta @returns {string} */
export function valueHint(meta) {
    if (!meta) {
        return "";
    }
    const key = String(meta.key || "").toLowerCase();
    const type = String(meta.type || "");
    if (meta.field === EPISODE_ORDINAL_FIELD) {
        return "Season and episode, or disc and track. Examples: S01E05, S01E1001";
    }
    if (type === "seconds") {
        return "A length in seconds, or with a unit. Examples: 5400, 90m, 1h 30m";
    }
    if (type === "minutes") {
        return "A length in minutes. Examples: 45, 90";
    }
    if (type === "bytes") {
        return "A size in bytes, or with a unit. Examples: 1073741824, 1GB, 700MB, 1.5 GiB";
    }
    if (type === "bitrate") {
        return "A bit rate in bits per second, or with a unit. Examples: 2500000, 2.5Mbps, 256 kbps";
    }
    if (type === "unix_timestamp") {
        return "A time, a whole day, month, or year, or a time before now: 2025-01-10 14:30, 2025-01-10, 2025-01, 2025, 7 days ago";
    }
    if (meta.year === true) {
        return "A year, or a year counted back from this one in words. Examples: 2020, this year, last year, 5 years ago";
    }
    if (key.endsWith(".release_date")) {
        return "The date is compared as text. Examples: = 2025-01-10, starts with 2025-01";
    }
    if (key.endsWith(".stream_kind_order")) {
        return "Starts at 0 for each track type: video, audio, text.";
    }
    if (key.endsWith(".stream_order")) {
        return "Starts at 0. Examples: Track 1 = 0, Track 2 = 1";
    }
    return "";
}

/** @param {*} meta @returns {string[]} */
export function hintValues(meta) {
    if (!meta) {
        return [];
    }
    const key = String(meta.key || "").toLowerCase();
    const type = String(meta.type || "");
    if (meta.field === EPISODE_ORDINAL_FIELD) {
        return [];
    }
    if (meta.year === true) {
        return RELATIVE_YEARS;
    }
    const byType = {
        resolution: ["480p", "576p", "720p", "1080p", "1440p", "4K", "8K"],
        seconds: ["30m", "90m", "2h", "3h"],
        minutes: ["15", "30", "45", "60", "90", "120", "150"],
        bytes: ["100MB", "700MB", "1GB", "2GB", "4GB", "8GB", "10GB"],
        bitrate: ["128kbps", "256kbps", "320kbps", "1.5Mbps", "2.5Mbps", "5Mbps", "10Mbps"],
        fps: ["23.976", "24", "25", "29.97", "30", "50", "59.94", "60"],
        ratio: ["1.0", "1.33", "1.78", "1.85", "2.35", "2.39", "2.40"],
        decimal: ["0", "90", "180", "270"],
        unix_timestamp: ["now", "today", "yesterday", "1 hour ago", "24 hours ago", "7 days ago", "30 days ago", "6 months ago", "1 year ago", "2025-01-10", "2025-01-10 14:30", "2025-01", "2025"],
        boolean: ["1", "0"],
    };
    if (Object.prototype.hasOwnProperty.call(byType, type)) {
        return /** @type {Record<string, string[]>} */ (byType)[type];
    }
    if (key.endsWith(".release_date")) {
        return ["2025-01-10"];
    }
    return [];
}

/** @param {*} lookupData @param {string} lookupType @param {string|number} id @returns {string|null} */
export function lookupLabel(lookupData, lookupType, id) {
    const pool = lookupData?.[lookupType] || [];
    if (lookupType === "title_tags") {
        // An archived tag is offered nowhere, and a rule may still hold it.
        return [...pool, ...(lookupData?.archived_title_tags || [])].find((item) => String(item.id) === String(id))?.name || null;
    }
    const text = String(id).trim();
    return pool.find((item) => String(item.id) === text)?.name || null;
}

/**
 * The name a value of a field of ids reads by. A value whose row is gone reads by the field's
 * `gone_label`, such as Removed Library. A value that is no library id, a value of any other
 * field, and one whose rows are not loaded read as they are.
 * @param {*} lookupData @param {*} meta @param {string} value @returns {string}
 */
export function idValueLabel(lookupData, meta, value) {
    const lookupType = String(meta?.lookup_type || "");
    if (lookupType === "" || !Array.isArray(lookupData?.[lookupType])) {
        return value;
    }
    const isId = !ROW_ID_LOOKUPS.includes(lookupType) || /^\d+$/.test(value.trim());
    return lookupLabel(lookupData, lookupType, value) ?? (isId && meta.gone_label ? String(meta.gone_label) : value);
}

/** The lookups whose values are row ids a person picks by name: a library by its name, and a library folder by its path. */
const ROW_ID_LOOKUPS = ["libraries", "library_folders"];

/**
 * The id a typed name stands for in a field of row ids, or undefined for any other field. A
 * library is picked by its name and a library folder by its path, so a name of digits alone is
 * never read as an id.
 * @param {*} lookupData @param {*} meta @returns {((name: string) => string | null) | undefined}
 */
function rowIdReader(lookupData, meta) {
    const lookupType = String(meta?.lookup_type || "");
    return meta?.value_type === "id_map" && ROW_ID_LOOKUPS.includes(lookupType)
        ? (name) => valueNamed((lookupData?.[lookupType] || []).map((item) => ({value: String(item.id), label: String(item.name || "")})), name)
        : undefined;
}

/** Whether a field holds a date, whose rules take the date helper. @param {*} meta @returns {boolean} */
export function isDateField(meta) {
    return Boolean(meta) && String(meta.type || "") === "unix_timestamp";
}

/** @param {*} rule @param {*} meta @returns {string} */
export function dateTimePickerHtml(rule, meta) {
    if (!isDateField(meta)) {
        return "";
    }
    const id = escapeHtml(rule.id);
    return `<div class="condition-datetime-tools" data-rule-id="${id}">
        ${dateFieldHtml({kind: "datetime", small: true, className: "condition-datetime-field", ariaLabel: "Date and Time", attributes: {"data-role": "datetime-input", "data-rule-id": String(rule.id)}})}
        <button class="condition-datetime-btn" type="button" data-action="apply-datetime-now" data-rule-id="${id}">Now</button>
        <button class="condition-datetime-btn" type="button" data-action="apply-datetime-today" data-rule-id="${id}">Today</button>
        <button class="condition-datetime-btn" type="button" data-action="apply-datetime-picked" data-rule-id="${id}">Add</button>
    </div>`;
}

/** @param {Date} date @returns {string} */
export function formatDateTimeLocal(date) {
    const pad = (number) => String(number).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** @param {Date} date @returns {string} */
export function formatDateTimeDisplay(date) {
    const pad = (number) => String(number).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** @param {HTMLInputElement} input @returns {string|null} */
export function dateTimeInputToDisplay(input) {
    const raw = input ? dateFieldValue(input).trim() : "";
    if (!raw) {
        return null;
    }
    const date = new Date(raw);
    return Number.isNaN(date.getTime()) ? null : formatDateTimeDisplay(date);
}

/**
 * The value a `language_normalized` column stores for a supplied language: its ISO 639-1 code
 * in capitals. Every other entry, a regional tag or `und`, never appears in that column.
 * @param {string} value
 * @returns {string|null}
 */
export function iso2UpperValue(value) {
    return /^[a-z]{2}$/.test(value) ? value.toUpperCase() : null;
}

/** The value a supplied entry takes in a field, keyed by the field's `suggest_form`. */
const CATALOG_VALUE_FORMS = {"iso2-upper": iso2UpperValue};

/**
 * Creates state-bound value editing and suggestion behavior for one host.
 *
 * No DOM is read until one of the returned methods is called.
 *
 * @param {{getRules:() => Array<*>, setRules:(rules:Array<*>) => void, onChange:() => void, render:(ruleId:string) => void, getFieldMeta:(source:string,field:string) => *, getLookupData:() => *, suggest:(rule:*,meta:*,query:string) => Promise<Array<{value:string,label:string,isTemplate?:boolean,group?:string}>>, boolClassName?:string}} host
 */
export function createConditionValues(host) {
    /** @type {Map<Element, import("app/token-field").TokenField[]>} the token fields mounted in each container */
    const mounted = new Map();

    const findRule = (ruleId) => host.getRules().find((rule) => rule.id === ruleId);
    /** @param {string} ruleId */
    const changed = (ruleId) => {
        host.onChange();
        host.render(ruleId);
    };

    /** @param {*} rule @returns {string} */
    const renderValueCell = (rule) => {
        const meta = host.getFieldMeta(rule.source, rule.field);
        const valueType = meta?.value_type || "free";
        const id = escapeHtml(rule.id);
        const hint = valueHint(meta);
        const hintId = `${escapeHtml(host.boolClassName || "condition")}-${id}-value-hint`;
        if (!rule.source || !rule.field) {
            return disabledValueCell(id, "Add value...");
        }
        if (["is_null", "is_not_null", "is_untagged", "is_tagged"].includes(rule.operator)) {
            return disabledValueCell(id, "(no value needed)");
        }
        if (valueType === "bool_select") {
            const value = rule.values[0] || "1";
            // A displayed boolean default belongs to the saved condition.
            if (rule.values.length === 0) {
                rule.values = [value];
                host.onChange();
            }
            return `<div class="shared-builder-value-cell"><div class="${escapeHtml(host.boolClassName || "condition-bool-combobox")}" data-rule-id="${id}" data-role="bool-combo" data-value="${escapeHtml(value)}"></div></div>`;
        }
        // A date rule's helper and its examples open in a popover over the dialog, which
        // app/date-value-popover draws, so the row keeps the one height every rule has.
        if (isDateField(meta)) {
            return `<div class="shared-builder-value-cell shared-builder-value-cell--token shared-builder-value-cell--date" data-date-rule-id="${id}">
            <div data-role="value-tokens" data-rule-id="${id}"></div>
            ${dateButtonHtml(String(rule.id))}
        </div>`;
        }
        // A value's help line, such as the examples of a size, a length, or a bit rate, opens in
        // the same popover when the value takes focus, so the row keeps one height too. The line
        // stays in the row out of sight, so a screen reader still reads it with the value.
        if (hint !== "") {
            return `<div class="shared-builder-value-cell shared-builder-value-cell--token" data-hint-rule-id="${id}">
            <div data-role="value-tokens" data-rule-id="${id}" data-hint-id="${hintId}"></div>
            <span class="condition-value-hint" id="${hintId}">${escapeHtml(hint)}</span>
        </div>`;
        }
        return `<div class="shared-builder-value-cell shared-builder-value-cell--token">
            <div data-role="value-tokens" data-rule-id="${id}"></div>
        </div>`;
    };

    /**
     * The library half of a value field's menu. A field naming a catalog reads every value
     * once and filters as the user types, because a name such as "Eng" never matches the
     * stored `en`, and so does a field that names its codes. Any other field asks again for each query.
     * @param {*} rule @param {*} meta
     * @returns {(query: string) => Promise<import("app/value-catalogs").LibraryResult>}
     */
    const librarySource = (rule, meta) => async (query) => {
        const q = meta?.suggest || meta?.value_labels ? "" : query.toLowerCase();
        const key = (rule.source ? rule.source + "." : "") + rule.field;
        const items = await cachedSuggestions(key, q, () => host.suggest(rule, meta, q));
        /** @type {import("app/value-catalogs").LibraryResult} */
        // An entry that names a group, such as a library folder's library, shows it beside its name.
        return {
            items: items.map((item) => ({value: item.value, label: item.label, ...(item.group ? {detail: String(item.group)} : {})})),
            heading: items[0]?.isTemplate ? "Templates" : "",
        };
    };

    /**
     * Builds a token field into every value cell `renderValueCell()` drew in this container,
     * after destroying the fields it built there last time. The catalogs of the fields that
     * hold values are fetched first in one request, so their tokens show names.
     * @param {Element} container
     */
    const mountValueFields = (container) => {
        destroyValueFields(container);
        /** @type {import("app/token-field").TokenField[]} */
        const fields = [];
        const cells = [...container.querySelectorAll('[data-role="value-tokens"]')].map((node) => {
            const rule = findRule(String(/** @type {HTMLElement} */ (node).dataset.ruleId || ""));
            return {node, rule, meta: rule ? host.getFieldMeta(rule.source, rule.field) : null};
        });
        const named = cells.filter((cell) => cell.rule?.values.length > 0 && cell.meta?.suggest).map((cell) => String(cell.meta.suggest));
        if (named.length > 0) {
            void prefetchValueCatalogs(named);
        }
        cells.forEach(({node, rule, meta}) => {
            if (!rule) {
                return;
            }
            const ruleId = String(rule.id);
            const holdsIds = meta?.value_type === "id_map" && Boolean(meta.lookup_type);
            const field = createTokenField(/** @type {HTMLElement} */ (node), {
                values: rule.values,
                surface: "builders",
                catalog: meta?.suggest || null,
                catalogValue: CATALOG_VALUE_FORMS[String(meta?.suggest_form || "")],
                library: librarySource(rule, meta),
                labelFor: holdsIds
                    ? (value) => idValueLabel(host.getLookupData(), meta, value)
                    : (meta?.value_labels || meta?.field === EPISODE_ORDINAL_FIELD ? (value) => conditionValueLabel(meta, value) : undefined),
                valueFor: rowIdReader(host.getLookupData(), meta),
                editable: true,
                label: "Value",
                placeholder: "Add value…",
                // A value with a popover, a date's or a help line's, opens it on focus, and its
                // templates as the person types, so the two never cover each other.
                menuOnFocus: !isDateField(meta) && valueHint(meta) === "",
                onChange: (values) => {
                    const current = findRule(ruleId);
                    if (current) {
                        current.values = [...new Set(values.map((value) => conditionValueCode(meta, value)))];
                        host.onChange();
                    }
                },
            });
            const hintId = /** @type {HTMLElement} */ (node).dataset.hintId;
            if (hintId) {
                node.querySelector(".token-field-text")?.setAttribute("aria-describedby", hintId);
            }
            fields.push(field);
        });
        mounted.set(container, fields);
        if (container instanceof HTMLElement) {
            bindDateValuePopover(container, {
                apply: (ruleId, source) => applyDateTimeValue(ruleId, source),
                hintFor: (ruleId) => {
                    const rule = findRule(ruleId);
                    return valueHint(rule ? host.getFieldMeta(rule.source, rule.field) : null);
                },
            });
        }
    };

    /** @param {Element} container */
    const destroyValueFields = (container) => {
        mounted.get(container)?.forEach((field) => field.destroy());
        mounted.delete(container);
    };

    /**
     * Adds a value to a rule and draws the rows again. The date and time shortcuts and a
     * save that commits half-typed text call it.
     * @param {string} ruleId @param {string} value
     */
    const addToken = (ruleId, value) => {
        const rule = findRule(ruleId);
        const normalized = conditionValueCode(rule ? host.getFieldMeta(rule.source, rule.field) : null, String(value).trim());
        if (!rule || normalized === "" || rule.values.includes(normalized)) {
            return;
        }
        rule.values = [...rule.values, normalized];
        changed(ruleId);
    };

    /**
     * Adds the text still typed in each value field of the container, so a save right after
     * typing keeps it. Text that names no library stays, with the cursor in it, and the save
     * waits, because the rule without it covers other files.
     * @param {Element} container
     * @returns {boolean} whether every text was added
     */
    const flushPendingText = (container) => {
        let isRead = true;
        container.querySelectorAll('[data-role="value-tokens"] .token-field-text').forEach((input) => {
            const text = /** @type {HTMLInputElement} */ (input);
            const ruleId = String(/** @type {HTMLElement|null} */ (text.closest('[data-role="value-tokens"]'))?.dataset.ruleId || "");
            const typed = text.value.trim();
            if (ruleId === "" || typed === "") {
                return;
            }
            const rule = findRule(ruleId);
            const read = rowIdReader(host.getLookupData(), rule ? host.getFieldMeta(rule.source, rule.field) : null);
            const value = read ? read(typed) : typed;
            if (value === null) {
                isRead = false;
                text.focus();
                toast.warning(unmatchedNameMessage(typed), {anchor: text});
                return;
            }
            text.value = "";
            addToken(ruleId, value);
        });
        return isRead;
    };

    /** @param {string} ruleId @param {string} value */
    const setBooleanValue = (ruleId, value) => {
        const rule = findRule(ruleId);
        if (!rule) {
            return;
        }
        rule.values = [value];
        host.onChange();
    };

    /** @param {string} ruleId @param {string} source */
    const applyDateTimeValue = (ruleId, source) => {
        const escaped = typeof CSS !== "undefined" && typeof CSS.escape === "function"
            ? CSS.escape(ruleId)
            : ruleId.replace(/"/g, '\\"');
        const input = document.querySelector(`.condition-datetime-tools[data-rule-id="${escaped}"] [data-role="datetime-input"]`);
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        settleDateInput(input);
        if (source === "now") {
            setDateFieldValue(input, formatDateTimeLocal(new Date()));
        } else if (source === "today") {
            const date = new Date();
            date.setHours(0, 0, 0, 0);
            setDateFieldValue(input, formatDateTimeLocal(date));
        }
        const display = dateTimeInputToDisplay(input);
        if (!display) {
            toast.warning("Pick a valid date and time first.");
            return;
        }
        addToken(ruleId, display);
    };

    return {
        addToken,
        applyDateTimeValue,
        destroyValueFields,
        flushPendingText,
        mountValueFields,
        renderValueCell,
        setBooleanValue,
    };
}

/** @param {string} ruleId @param {string} placeholder @returns {string} */
function disabledValueCell(ruleId, placeholder) {
    return `<div class="shared-builder-value-cell shared-builder-value-cell--token">
        <div class="token-field token-field--disabled" data-rule-id="${ruleId}">
            <input class="token-field-text" type="text" placeholder="${placeholder}" autocomplete="off" spellcheck="false" disabled data-rule-id="${ruleId}">
        </div>
    </div>`;
}

/**
 * @param {string} key @param {string} query @param {() => Promise<Array<{value:string,label:string,isTemplate?:boolean,group?:string}>>} loader
 * @returns {Promise<Array<{value:string,label:string,isTemplate?:boolean,group?:string}>>}
 */
async function cachedSuggestions(key, query, loader) {
    if (query === "" && suggestionCache.has(key)) {
        return suggestionCache.get(key) || [];
    }
    const inflightKey = query === "" ? key : key + "\x00" + query;
    if (suggestionInflight.has(inflightKey)) {
        return suggestionInflight.get(inflightKey) || [];
    }
    const request = loader().then((items) => {
        if (query === "") {
            suggestionCache.set(key, items);
        }
        return items;
    }).finally(() => suggestionInflight.delete(inflightKey));
    suggestionInflight.set(inflightKey, request);
    return request;
}
