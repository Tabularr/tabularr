/**
 * The line under Run Task's options that says what will run: the task and its files, the changed
 * task options by name and value, what the run skips, and what follows it.
 */
import {countText} from "app/count-formatter";
import {unitFor} from "app/control-affix";
import {escapeHtml} from "app/core";
import {joinNames} from "app/join-names";
import {differsFromFieldDefault} from "app/task-field-defaults";
import {dependencyKey, fieldCatalog, holdsOneRowId, optionPart, valueIsSet} from "app/task-picker-fields";
import {ROW_ID_CATALOGS, rowIdName} from "app/value-catalogs";

/** How many changed options, and how many items of one list, the line spells out. */
const SPELLED_OUT = 3;

/** The longest text value the line shows whole. */
const TEXT_LIMIT = 40;

/**
 * What each selection option keeps out of the run.
 * @type {Record<string, string>}
 */
const SKIPPED = {skip_processed: "processed files", check_file_use: "files in use"};

/**
 * The name of the row an option's id is of, or null for any other option.
 * @param {Record<string, unknown>} field
 * @param {unknown} value
 * @returns {string | null}
 */
function rowName(field, value) {
    const catalog = fieldCatalog(field);
    return ROW_ID_CATALOGS.includes(catalog) ? rowIdName(catalog, String(value)) : null;
}

/**
 * An option's value as the line writes it.
 * @param {Record<string, unknown>} field
 * @param {unknown} value
 * @returns {string}
 */
export function optionValueText(field, value) {
    if (typeof value === "boolean") {
        return value ? "on" : "off";
    }
    if (Array.isArray(value)) {
        if (value.length === 0) {
            return "none";
        }
        const more = value.length - SPELLED_OUT;
        return value.slice(0, SPELLED_OUT).map((item) => rowName(field, item) ?? item).join(", ") + (more > 0 ? `, and ${more} more` : "");
    }
    if (value === null || value === undefined || String(value).trim() === "") {
        return "blank";
    }
    if (holdsOneRowId(field)) {
        return value === 0 ? "none" : String(rowName(field, value));
    }
    if (field.type === "number") {
        const zeroLabel = String(field.zero_label || "");
        if (zeroLabel !== "" && Number(value) === 0) {
            return zeroLabel;
        }
        const unit = unitFor(value, String(field.unit || ""));
        return String(value) + (unit === "" || unit.startsWith("%") ? unit : ` ${unit}`);
    }
    const option = /** @type {unknown[]} */ (Array.isArray(field.options) ? field.options : [])
        .find((item) => typeof item === "object" && item !== null && String(/** @type {Record<string, unknown>} */ (item).value) === String(value));
    const text = String(/** @type {Record<string, unknown>|undefined} */ (option)?.label ?? value);
    return text.length > TEXT_LIMIT ? text.slice(0, TEXT_LIMIT - 1) + "…" : text;
}

/**
 * The line's markup.
 * @param {Record<string, unknown>} def
 * @param {{target: string, values: Record<string, unknown>, dry: boolean}} run  the target as
 *     the line names it, such as "214 files in 2 folders", and the form's collected values
 * @returns {string}
 */
export function runSummaryHtml(def, {target, values, dry}) {
    const schema = /** @type {Record<string, unknown>[]} */ (Array.isArray(def.options_schema) ? def.options_schema : []);
    const keyOf = (/** @type {Record<string, unknown>} */ f) => String(f.key || "");
    const shown = schema.filter((f) => Object.hasOwn(values, keyOf(f)));
    const label = `<strong>${escapeHtml(String(def.label || def.key || "Task"))}</strong>`;
    const on = target === "" ? "" : ` on ${escapeHtml(target)}`;
    const sentences = [dry ? `A dry run of ${label}${on}, which changes no file.` : `${label}${on}.`];

    const taskFields = shown.filter((f) => optionPart(f) === "task");
    const defaults = /** @type {Record<string, unknown>} */ (def.default_options ?? {});
    const changed = taskFields.filter((f) => differsFromFieldDefault(f, defaults, values[keyOf(f)]));
    if (changed.length > 0) {
        const items = changed.slice(0, SPELLED_OUT).map((f) => `${escapeHtml(String(f.label || keyOf(f)))} `
            + `<strong>${escapeHtml(optionValueText(f, values[keyOf(f)]))}</strong>`);
        const more = changed.length - SPELLED_OUT;
        sentences.push(items.join(", ") + (more > 0 ? `, and ${more} more` : "") + ".");
    } else if (taskFields.length > 0) {
        sentences.push("Every task option is at its default.");
    }

    const filters = shown.filter((f) => f.section === "filters" && dependencyKey(f) === "" && valueIsSet(values[keyOf(f)])).length;
    if (filters > 0) {
        sentences.push(countText(filters, "filter narrows the files.", "filters narrow the files."));
    }
    const skipped = Object.keys(SKIPPED).filter((key) => values[key] === true).map((key) => SKIPPED[key]);
    if (skipped.length > 0) {
        sentences.push(`Skips ${joinNames(skipped, "and")}.`);
    }
    const after = dry ? [] : shown.filter((f) => f.section === "side_effects" && values[keyOf(f)] === true)
        .map((f) => escapeHtml(String(f.label || keyOf(f))));
    if (after.length > 0) {
        sentences.push(`After the run: ${joinNames(after, "and")}.`);
    }
    return sentences.join(" ");
}
