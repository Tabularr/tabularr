/**
 * How a style shows a number, in the Style Preset Builder: what it stores, the columns it fits,
 * and its preview. `App\MediaTable\Presets\StyleDisplay` reads the same entry on the server.
 */

import {colorCssValue, fillCssValue, isCompleteColor, mixSpace, textCssValue} from "app/color-picker";
import {getFieldMeta} from "app/condition-catalog";
import {escapeHtml} from "app/core";
import {STYLE_SHAPE_CLASS} from "app/grid-shapes";

/**
 * @typedef {object} StyleDisplay
 * @property {"value"|"bar"|"stars"|"meter"} as
 * @property {"beside"|"behind"|"tint"|"under"|"under-wide"|"above"} [form] a bar's form, one of {@link BAR_FORMS}
 * @property {boolean} [number] whether the number shows with the shape
 * @property {string} from
 * @property {string} to
 * @property {string} [color] the one color of a shape
 * @property {string[]} [scale] two or three colors from From to To
 * @property {"text"|"pill"} [on] what a scale on the plain value colors
 */

/** @type {Array<{value: "value"|"bar"|"stars"|"meter", label: string}>} */
export const SHAPES = [
    {value: "value", label: "Value"},
    {value: "bar", label: "Bar"},
    {value: "stars", label: "Stars"},
    {value: "meter", label: "Meter"},
];

/**
 * Where a bar sits on its number, as `App\MediaTable\Presets\BarForm`: the value it stores, its
 * name in the Style Preset Builder, the shape a cell's element names, and what it draws.
 *
 * @type {Array<{value: "beside"|"behind"|"tint"|"under"|"under-wide"|"above", label: string, kind: string, description: string}>}
 */
export const BAR_FORMS = [
    {value: "beside", label: "Before Number", kind: "bar", description: "A bar in the style's color sits before the number, which keeps the row's line."},
    {value: "behind", label: "Behind Number", kind: "behind", description: "A soft fill of the style's color fills a box behind the number."},
    {value: "tint", label: "Tint Behind Number", kind: "tint", description: "A light tint fills a box behind the number, with a line of the style's full color along its foot."},
    {value: "under", label: "Under Number", kind: "under", description: "A thin bar in the style's full color runs under the number, which keeps the row's own text color."},
    {value: "under-wide", label: "Wide Under Number", kind: "under-wide", description: "A thin bar in the style's full color runs under the number across the whole cell, so a small value still shows a bar."},
    {value: "above", label: "Above Number", kind: "above", description: "A thin bar in the style's full color runs above the number, which keeps the row's own text color."},
];

/** The color each shape starts with, as `StyleShape::defaultColor()`. */
export const SHAPE_COLORS = {value: "style-teal", bar: "style-teal", stars: "accent2-icon", meter: "style-green"};

/** The colors a new scale starts with, from a low value to a high one. */
export const DEFAULT_SCALE = ["style-red", "warning-icon", "style-green"];

/** The most colors a scale holds, as `StyleDisplay::MAX_SCALE_COLORS`. */
export const MAX_SCALE_COLORS = 3;

/** How full a preview's shape is. */
const PREVIEW_LEVEL = 70;
const PREVIEW_METER_LEVEL = 80;

/** A stored color as it is, or "" for text that is none. @param {*} raw */
const storedColor = (raw) => isCompleteColor(String(raw ?? "")) ? String(raw).trim() : "";

/** What an end of each unit reads as, as `FilterValueParser` reads it. @type {Record<string, RegExp>} */
const END_PATTERNS = {
    bytes: /^\d+(?:\.\d+)?(?:[kmgtp]i?b?)$/i,
    bitrate: /^\d+(?:\.\d+)?[kmg]?(?:bps|b\/s|bits?\/s)?$/i,
    seconds: /^(?:\d+(?:\.\d+)?(?:days?|d|hours?|hrs?|h|minutes?|mins?|m|seconds?|secs?|s))+$/i,
    minutes: /^(?:\d+(?:\.\d+)?(?:days?|d|hours?|hrs?|h|minutes?|mins?|m|seconds?|secs?|s))+$/i,
};

/** Whether an end reads as a number of a unit. A blank one reads as the column's known end. */
function readsAsEnd(/** @type {string} */ text, /** @type {string} */ known, /** @type {string} */ unit) {
    const value = (text || known).replace(/[\s%]+$/, "").replace(/[\s,]/g, "");
    return value !== "" && (/^[-+]?(?:\d+\.?\d*|\.\d+)$/.test(value) || Boolean(END_PATTERNS[unit]?.test(value)));
}

/**
 * Which ends of a display's range cannot be drawn, and what to say about them.
 *
 * @param {StyleDisplay} display
 * @param {{unit: string, range: [string, string]|null}} number
 * @returns {{from: boolean, to: boolean, message: string}}
 */
export function rangeProblem(display, number) {
    const [knownFrom, knownTo] = number.range || ["", ""];
    const blank = {from: display.from === "" && knownFrom === "", to: display.to === "" && knownTo === ""};
    if (blank.from || blank.to) {
        return {...blank, message: number.unit === "" ? "Enter From and To." : "Enter From and To, or press Suggest."};
    }
    // Columns of different units read one text differently, so it is left to each of them.
    const bad = {
        from: number.unit !== "" && !readsAsEnd(display.from, knownFrom, number.unit),
        to: number.unit !== "" && !readsAsEnd(display.to, knownTo, number.unit),
    };
    if (bad.from || bad.to) {
        return {...bad, message: "This column can't read that value."};
    }
    const same = (display.from || knownFrom) === (display.to || knownTo);
    return {from: same, to: same, message: same ? "From and To are the same." : ""};
}

/**
 * The display a stored decoration holds, or null for the plain value.
 *
 * @param {*} raw
 * @returns {StyleDisplay|null}
 */
export function normalizeDisplay(raw) {
    const shape = SHAPES.find((entry) => entry.value === raw?.as)?.value || "value";
    const colors = (Array.isArray(raw?.scale) ? raw.scale : []).map(storedColor).filter(Boolean);
    const scale = colors.length < 2 ? [] : colors.slice(0, MAX_SCALE_COLORS);
    if (shape === "value" && scale.length === 0) {
        return null;
    }
    return {
        as: shape,
        ...(shape === "bar" ? {form: BAR_FORMS.find((form) => form.value === raw.form)?.value || "beside"} : {}),
        ...(shape === "value" ? {} : {number: typeof raw.number === "boolean" ? raw.number : shape === "bar"}),
        from: String(raw.from ?? "").trim(),
        to: String(raw.to ?? "").trim(),
        ...(scale.length > 0 ? {scale} : {color: storedColor(raw.color) || SHAPE_COLORS[shape]}),
        ...(shape === "value" ? {on: raw.on === "pill" ? "pill" : "text"} : {}),
    };
}

/**
 * A style's display as a decoration entry, with none for the plain value.
 *
 * @param {*} decoration
 * @returns {{display?: StyleDisplay}}
 */
export function displayEntry(decoration) {
    const display = normalizeDisplay(decoration?.display);
    return display === null ? {} : {display};
}

/**
 * What the columns of a style measure: their unit, "" when they measure different things, and
 * their known range when they share one. Null when a column holds no number.
 *
 * @param {Array<*>} catalog
 * @param {Array<{source: string, field: string}>} columns
 * @returns {{unit: string, range: [string, string]|null}|null}
 */
export function numberOf(catalog, columns) {
    const numbers = columns.map((column) => getFieldMeta(catalog, column.source, column.field)?.number || null);
    if (numbers.length === 0 || numbers.some((number) => number === null)) {
        return null;
    }
    const [first] = numbers;
    const same = (/** @type {(number: *) => *} */ read) => numbers.every((number) => JSON.stringify(read(number)) === JSON.stringify(read(first)));
    return {
        unit: same((number) => number.unit) ? first.unit : "",
        range: same((number) => number.range) ? first.range : null,
    };
}

/**
 * Keeps a style's display in step with its columns. Columns that hold no number drop it. Ends
 * that were filled in from the old columns' known range, and ends of another unit, are filled
 * in from the new ones'.
 *
 * @param {*} style
 * @param {Array<*>} catalog
 * @param {Array<{source: string, field: string}>} before the columns the style had
 */
export function followColumns(style, catalog, before) {
    const display = style.decoration.display;
    if (!display) {
        return;
    }
    const number = numberOf(catalog, style.columns);
    if (number === null) {
        delete style.decoration.display;
        return;
    }
    const old = numberOf(catalog, before);
    const [oldFrom, oldTo] = old?.range || ["", ""];
    if (old?.unit !== number.unit || (display.from === oldFrom && display.to === oldTo)) {
        [display.from, display.to] = number.range || ["", ""];
    }
}

/**
 * How a scale's colors are drawn, as `renderColorSwatches()` names it: softly on a pill, and as the
 * colors of a row's text on a number.
 *
 * @param {StyleDisplay|null} display
 * @returns {""|"text"|"soft"}
 */
export const paintShade = (display) => display?.on === "pill" ? "soft" : display?.as === "value" ? "text" : "";

/**
 * A scale's color as its shape paints it.
 *
 * @param {StyleDisplay|null} display
 * @param {string} color
 * @returns {string}
 */
export function paintCssValue(display, color) {
    const shade = paintShade(display);

    return shade === "soft" ? fillCssValue(color, true) : shade === "text" ? textCssValue(color) : colorCssValue(color);
}

/**
 * The CSS color a scale takes at a percent, as `StyleScale` mixes it on the server.
 *
 * @param {StyleDisplay} display
 * @param {number} percent
 * @returns {string}
 */
export function scaleColor(display, percent) {
    const colors = display.scale || [];
    const position = percent / 100 * (colors.length - 1);
    const span = Math.min(Math.floor(position), colors.length - 2);
    const share = Math.round((position - span) * 100);
    const lower = paintCssValue(display, colors[span]);
    const upper = paintCssValue(display, colors[span + 1]);
    return share === 0 ? lower : share === 100 ? upper : `color-mix(in ${mixSpace(colors[span], colors[span + 1])}, ${upper} ${share}%, ${lower})`;
}

/**
 * A sample of the display around a text, in the server's markup.
 *
 * @param {StyleDisplay} display
 * @param {string} text escaped text
 * @returns {string}
 */
export function displaySampleHtml(display, text) {
    const kind = display.as === "value" ? display.on || "text"
        : display.as === "bar" ? BAR_FORMS.find((form) => form.value === display.form)?.kind || "bar" : display.as;
    const color = display.scale ? scaleColor(display, PREVIEW_LEVEL) : colorCssValue(display.color || SHAPE_COLORS[display.as]);
    const level = display.as === "meter" ? PREVIEW_METER_LEVEL : PREVIEW_LEVEL;
    const hidden = display.as !== "value" && display.number !== true ? ' data-style-number="hidden"' : "";
    return `<span class="${STYLE_SHAPE_CLASS}" data-style-shape="${kind}"${hidden}`
        + ` style="--style-shape-level:${level}%;--style-shape-color:${escapeHtml(color)}">${text}</span>`;
}
