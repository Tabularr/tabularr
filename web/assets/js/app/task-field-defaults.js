/**
 * A task option's default, in the shape its control is read in.
 */
import {holdsOneRowId} from "app/task-picker-fields";

/**
 * A field's default in the shape readFieldValue() reads a control.
 * @param {Record<string, unknown>} field @param {Record<string, unknown>} defaults
 * @returns {unknown}
 */
export function normalizedFieldDefault(field, defaults) {
    const key = String(field.key || "");
    const type = String(field.type || "text");
    const dv = defaults[key];
    if (type === "checkbox") {
        return dv === true || dv === 1 || dv === "1" || dv === "true";
    }
    if (holdsOneRowId(field)) {
        return Number(dv) || 0;
    }
    if (type === "number") {
        return dv !== undefined && dv !== null && dv !== "" ? Number(dv) : null;
    }
    if (type === "tag-input" || type === "ordered-list") {
        if (Array.isArray(dv)) {
            return dv.map(String);
        }
        return typeof dv === "string" && dv !== ""
            ? dv.split(",").map((s) => s.trim()).filter((s) => s !== "")
            : [];
    }
    if (type === "select" && (dv === undefined || dv === null || dv === "")) {
        // A select without a declared default uses its first option.
        const opts = Array.isArray(field.options) ? field.options : [];
        const first = opts[0];
        if (first !== undefined) {
            return typeof first === "object" && first !== null
                ? String(/** @type {Record<string, unknown>} */ (first).value ?? /** @type {Record<string, unknown>} */ (first).label ?? first)
                : String(first);
        }
        return "";
    }
    return dv !== undefined && dv !== null ? String(dv) : "";
}

/**
 * Whether a collected value differs from the field's default.
 * @param {Record<string, unknown>} field @param {Record<string, unknown>} defaults @param {unknown} value
 * @returns {boolean}
 */
export function differsFromFieldDefault(field, defaults, value) {
    return JSON.stringify(value) !== JSON.stringify(normalizedFieldDefault(field, defaults));
}
