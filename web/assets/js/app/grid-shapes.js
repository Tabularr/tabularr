/**
 * The shapes a style draws a number as, on the media grid's canvas: a bar before the number, a
 * fill or a tint behind it, a thin bar under or above it, stars, a meter, and a number colored on
 * a scale.
 *
 * `App\Web\Presenters\StyleShapeHtml` writes a shape as one element, and style-shapes.css draws
 * it anywhere a cell's HTML is shown. The canvas draws the same thing from that stylesheet. A
 * cell's level and color are read off the element and left out of its path, so a page of
 * different values builds one probe a shape rather than one a value.
 */

/** A shape's class, as `StyleShapeHtml::CLASS_NAME`. */
export const STYLE_SHAPE_CLASS = "style-shape";

/** The shapes drawn in a box of their own before the number. */
const BOXED = new Set(["bar", "stars", "meter"]);

/** The thin bars drawn on a line of their own under or above the number, once it is placed. */
const LINED = new Set(["under", "under-wide", "above"]);

/**
 * The room kept after Under Number or Above Number when the cell is narrower than the bar, so a
 * column fitted to its numbers draws each bar as wide as its widest number and the bar does not
 * end at the column's edge.
 */
export const LINED_ROOM = 6;

/** Whether a shape is a thin bar of its own width, which a cell narrower than that draws shorter. @param {{kind: string}} shape */
export const isOwnWidthBar = (shape) => shape.kind === "under" || shape.kind === "above";

/** The thin bar as wide as its cell, which the cell's width sets when it is drawn. */
const CELL_WIDE = "under-wide";

const STAR_COUNT = 5;

/** The star of style-shapes.css, in a 16 by 16 box. */
export const STAR_PATH = "M8 1l2.1 4.6 5 .6-3.7 3.4 1 5L8 12.1 3.6 14.6l1-5L.9 6.2l5-.6z";
const STAR_BOX = 16;

const METER_SEGMENTS = 5;

/**
 * @typedef {object} ShapeRun what an element's attributes say to draw
 * @property {string} kind
 * @property {number} level from 0 to 100
 * @property {string} color a CSS color
 * @property {boolean} hidden whether the number is left undrawn
 */

/**
 * @typedef {object} ShapeBox the metrics the stylesheet gives a shape in one color
 * @property {number} w
 * @property {number} h
 * @property {number} gap the space between the shape and its number
 * @property {number} radius
 * @property {string} fill
 * @property {string} track
 * @property {string} border a meter's frame
 * @property {number} dy where a thin bar's top lies below the middle of the number's line
 * @property {string} line the line a tint closes with
 * @property {number} lineHeight
 */

/**
 * @typedef {object} ShapeOp
 * @property {"shape"} t
 * @property {string} kind
 * @property {number} x
 * @property {number} w
 * @property {number} h
 * @property {number} radius
 * @property {number} level
 * @property {string} fill
 * @property {string} track
 * @property {string} border
 * @property {number} [dy] a thin bar's top below the middle of the line
 * @property {string} [line] a tint's line
 * @property {number} [lineHeight]
 */

/**
 * The shape an element's attributes describe, or null for any other element.
 *
 * @param {Record<string, string>} attrs
 * @returns {ShapeRun | null}
 */
export function shapeOf(attrs) {
    const kind = attrs["data-style-shape"] || "";
    if (kind === "") {
        return null;
    }
    const style = attrs.style || "";
    return {
        kind,
        level: Number(/--style-shape-level:\s*([\d.]+)%/.exec(style)?.[1]) || 0,
        color: (/--style-shape-color:\s*([^;]+)/.exec(style)?.[1] || "").trim(),
        hidden: attrs["data-style-number"] === "hidden",
    };
}

/**
 * An element's attributes with the two declarations that differ by value left out.
 *
 * @param {Record<string, string>} attrs
 * @returns {Record<string, string>}
 */
export function withoutShapeValue(attrs) {
    const style = (attrs.style || "").split(";")
        .filter((part) => !/^\s*--style-shape-(?:level|color):/.test(part) && part.trim() !== "")
        .join(";");
    return {...attrs, style};
}

/** Whether a shape draws in a box of its own before its number. @param {ShapeRun} shape */
export const isBoxedShape = (shape) => BOXED.has(shape.kind);

/** Whether a shape's element draws its own box, under its text. @param {ShapeRun} shape */
export const isFilledShape = (shape) => shape.kind === "behind" || shape.kind === "tint" || shape.kind === "pill";

/** Whether a shape draws a thin bar on a line of its own, after its number. @param {ShapeRun} shape */
export const isLinedShape = (shape) => LINED.has(shape.kind);

/**
 * The op of a shape at a place on the line.
 *
 * @param {ShapeRun} shape
 * @param {ShapeBox} box
 * @param {number} x
 * @param {number} width
 * @param {number} height
 * @returns {ShapeOp}
 */
export function shapeOp(shape, box, x, width, height) {
    return {
        t: "shape", kind: shape.kind, x, w: width, h: height, radius: box.radius,
        level: shape.kind === "pill" ? 100 : shape.level, fill: box.fill, track: box.track, border: box.border,
        ...(LINED.has(shape.kind) ? {dy: box.dy} : {}),
        ...(shape.kind === "tint" ? {line: box.line, lineHeight: box.lineHeight} : {}),
    };
}

/**
 * The metrics of a shape's element, which carries its color.
 *
 * @param {HTMLElement} element
 * @param {string} kind
 * @param {(value: string) => string} resolve a CSS color as one the canvas reads
 * @returns {ShapeBox}
 */
export function readShapeBox(element, kind, resolve) {
    // A thin bar's place follows the number's own box, so it is measured around a number, which
    // a probe's empty element does not hold.
    const text = element.textContent;
    if (LINED.has(kind) && text === "") {
        element.textContent = "0";
    }
    const own = getComputedStyle(element);
    const style = BOXED.has(kind) || LINED.has(kind) ? getComputedStyle(element, "::before") : own;
    const px = (/** @type {string} */ value) => parseFloat(value) || 0;
    const line = own.getPropertyValue("--style-shape-line").trim();
    const box = {
        w: kind === CELL_WIDE ? 0 : px(style.width),
        h: px(style.height),
        gap: BOXED.has(kind) ? px(style.marginRight) : 0,
        radius: px(style.borderTopLeftRadius),
        fill: resolve(own.getPropertyValue("--style-shape-fill").trim()),
        track: resolve(own.getPropertyValue("--style-shape-track").trim()),
        border: style.borderTopColor,
        // The number's line is the element's own box, which the canvas centers on the row.
        dy: LINED.has(kind) ? px(style.top) - px(own.height) / 2 : 0,
        line: line === "" ? "" : resolve(line),
        lineHeight: px(own.getPropertyValue("--style-shape-line-height")),
    };
    element.textContent = text;
    return box;
}

/** @type {Path2D | null} */
let starsPath = null;

/** Five stars in a row, each in its own box. */
function starsOutline() {
    if (starsPath === null) {
        starsPath = new Path2D();
        const star = new Path2D(STAR_PATH);
        for (let index = 0; index < STAR_COUNT; index++) {
            starsPath.addPath(star, new DOMMatrix([1, 0, 0, 1, index * STAR_BOX, 0]));
        }
    }
    return starsPath;
}

/**
 * Draws a shape with its left edge at x and the middle of its number's line at mid. A thin bar
 * lies its own distance under or above that middle. Under Number and Above Number are as wide as
 * their style says, or as the cell has room for less `LINED_ROOM` when it is narrower, so a narrow
 * column shows a shorter bar rather than a cut one. The wide one runs on to the cell's right edge.
 *
 * @param {CanvasRenderingContext2D} ctx
 * @param {ShapeOp} op
 * @param {number} x
 * @param {number} mid
 * @param {number} [right] where the cell's content ends
 */
export function drawShape(ctx, op, x, mid, right) {
    const top = LINED.has(op.kind) ? Math.round(mid + (op.dy || 0)) : Math.round(mid - op.h / 2);
    if (op.kind === "stars") {
        drawStars(ctx, op, x, top);
    } else if (op.kind === "meter") {
        drawMeter(ctx, op, x, top);
    } else if (op.kind === CELL_WIDE && right !== undefined) {
        drawBar(ctx, {...op, w: Math.max(op.w, right - x)}, x, top);
    } else if (isOwnWidthBar(op) && right !== undefined && right - x - LINED_ROOM < op.w) {
        drawBar(ctx, {...op, w: Math.max(0, right - x - LINED_ROOM)}, x, top);
    } else {
        drawBar(ctx, op, x, top);
        if (op.line) {
            drawLine(ctx, op, x, top);
        }
    }
}

/**
 * A tint's line of the full color along its foot, as long as the tint, inside the tint's corners.
 *
 * @param {CanvasRenderingContext2D} ctx @param {ShapeOp} op @param {number} x @param {number} top
 */
function drawLine(ctx, op, x, top) {
    const height = op.lineHeight || 0;
    if (height <= 0 || op.level <= 0) {
        return;
    }
    ctx.save();
    ctx.beginPath();
    ctx.roundRect(x, top, op.w, op.h, Math.min(op.radius, op.h / 2, op.w / 2));
    ctx.clip();
    ctx.fillStyle = /** @type {string} */ (op.line);
    ctx.fillRect(x, top + op.h - height, op.w * Math.min(op.level, 100) / 100, height);
    ctx.restore();
}

/**
 * A bar's two halves share one rounded outline, so the fill keeps the bar's corners.
 *
 * @param {CanvasRenderingContext2D} ctx @param {ShapeOp} op @param {number} x @param {number} top
 */
function drawBar(ctx, op, x, top) {
    const filled = op.w * op.level / 100;
    const radius = Math.min(op.radius, op.h / 2, op.w / 2);
    ctx.beginPath();
    ctx.roundRect(x, top, op.w, op.h, radius);
    if (op.level >= 100) {
        ctx.fillStyle = op.fill;
        ctx.fill();
        return;
    }
    if (op.level <= 0) {
        ctx.fillStyle = op.track;
        ctx.fill();
        return;
    }
    ctx.save();
    ctx.clip();
    ctx.fillStyle = op.fill;
    ctx.fillRect(x, top, filled, op.h);
    ctx.fillStyle = op.track;
    ctx.fillRect(x + filled, top, op.w - filled, op.h);
    ctx.restore();
}

/** @param {CanvasRenderingContext2D} ctx @param {ShapeOp} op @param {number} x @param {number} top */
function drawStars(ctx, op, x, top) {
    const full = STAR_COUNT * STAR_BOX;
    const filled = full * op.level / 100;
    ctx.save();
    ctx.translate(x, top);
    ctx.scale(op.w / full, op.h / STAR_BOX);
    ctx.clip(starsOutline());
    ctx.fillStyle = op.fill;
    ctx.fillRect(0, 0, filled, STAR_BOX);
    ctx.fillStyle = op.track;
    ctx.fillRect(filled, 0, full - filled, STAR_BOX);
    ctx.restore();
}

/** @param {CanvasRenderingContext2D} ctx @param {ShapeOp} op @param {number} x @param {number} top */
function drawMeter(ctx, op, x, top) {
    ctx.strokeStyle = op.border;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.roundRect(x + 0.5, top + 0.5, op.w - 1, op.h - 1, Math.max(0, op.radius - 0.5));
    ctx.stroke();
    // The frame's border and padding take 3px a side, and 2px sits between two segments.
    const inset = 3;
    const gap = 2;
    const width = (op.w - inset * 2 - gap * (METER_SEGMENTS - 1)) / METER_SEGMENTS;
    const lit = Math.round(op.level * METER_SEGMENTS / 100);
    for (let index = 0; index < METER_SEGMENTS; index++) {
        ctx.fillStyle = index < lit ? op.fill : op.track;
        ctx.fillRect(x + inset + index * (width + gap), top + inset, width, op.h - inset * 2);
    }
}
