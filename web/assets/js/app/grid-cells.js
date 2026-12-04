/**
 * The media grid's cell compiler: a cell's HTML, as the server writes it, turned into what a
 * canvas draws.
 *
 * It works in two steps. parseCell() reads the markup into runs: text, an icon glyph, an
 * image, a tinted mask image, and the opening and closing of an element, each element named
 * by its path, the chain of tags, classes, style attributes and data attributes from the cell
 * down to it. layoutCell() places the runs on one line with the metrics an environment gives
 * for each path, which in the page come from probe cells styled by the table's own CSS
 * (app/grid-probe). The steps are pure, so tests/js/grid-cells.test.js runs them against the
 * server's cell fixture with fixed metrics.
 *
 * The markup is the closed set the row presenter, the icon renderer, a style decoration, a
 * title tag chip and a folder row write. Anything else still draws, as the text it holds.
 * An element's `title` or `data-tooltip` becomes a tip op over its box, which the grid's
 * hover reports, so a canvas cell keeps the hover text its table cell had.
 */

import {isBoxedShape, isFilledShape, isLinedShape, isOwnWidthBar, shapeOf, shapeOp, withoutShapeValue} from "app/grid-shapes";

const VOID_TAGS = new Set(["img", "input", "br", "hr", "wbr"]);
const PATH_ATTRS = ["data-style-border", "data-style-fill", "data-style-icon-only", "data-style-shape", "data-style-number", "data-result-state"];
const ENTITIES = {amp: "&", lt: "<", gt: ">", quot: "\"", apos: "'", nbsp: " "};

/**
 * @typedef {object} CellRun
 * @property {"text" | "icon" | "img" | "mask" | "open" | "close"} k
 * @property {string} [s] the text of a text run
 * @property {string} [path] the element path a run's style comes from; "" is the cell itself
 * @property {string} [cls] an icon's classes
 * @property {string} [src] an image's or a mask's url
 * @property {number} [w] an image's width attribute
 * @property {number} [h] an image's height attribute
 * @property {{href?: string, path?: string, toggle?: boolean} | null} [act] what an opened element acts on
 * @property {CellTip} [tip] the hover text an opened element or an image carries
 * @property {import("app/grid-shapes").ShapeRun} [shape] the shape an opened element draws
 */

/**
 * The hover text an element of a cell carries: a `title`, which the browser shows at the
 * pointer, or a `data-tooltip`, which app/tooltip shows beside the element.
 *
 * @typedef {{title?: string, tooltip?: string}} CellTip
 */

/**
 * @param {string} text
 * @returns {string}
 */
export function decodeEntities(text) {
    if (!text.includes("&")) {
        return text;
    }
    return text.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (whole, name) => {
        if (name[0] === "#") {
            const code = name[1] === "x" || name[1] === "X" ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);
            // A number past the last code point, or a surrogate half, is no character.
            return Number.isInteger(code) && code <= 0x10ffff && (code < 0xd800 || code > 0xdfff)
                ? String.fromCodePoint(code)
                : "\uFFFD";
        }
        return ENTITIES[/** @type {keyof typeof ENTITIES} */ (name.toLowerCase())] ?? whole;
    });
}

/**
 * @param {string} source the attribute text of a tag
 * @returns {Record<string, string>}
 */
function parseAttributes(source) {
    /** @type {Record<string, string>} */
    const attrs = {};
    const pattern = /([^\s=/]+)(?:\s*=\s*"([^"]*)")?/g;
    let match;
    while ((match = pattern.exec(source)) !== null) {
        attrs[match[1].toLowerCase()] = decodeEntities(match[2] ?? "");
    }
    return attrs;
}

/**
 * One element's step in a path: its tag, classes, the data attributes the CSS reads, and its
 * style attribute, which carries the colors a style decoration sets.
 *
 * @param {string} tag
 * @param {Record<string, string>} attrs
 */
export function pathStep(tag, attrs) {
    const classes = (attrs.class || "").split(/\s+/).filter(Boolean);
    let step = tag + classes.map((name) => "." + name).join("");
    for (const name of PATH_ATTRS) {
        if (name in attrs) {
            step += `[${name}="${attrs[name]}"]`;
        }
    }
    if (attrs.style) {
        step += `{${attrs.style}}`;
    }
    return step;
}

/**
 * The hover text an element's attributes give it, or null when it has none.
 *
 * @param {Record<string, string>} attrs
 * @returns {CellTip | null}
 */
function tipOf(attrs) {
    const tooltip = (attrs["data-tooltip"] || "").trim();
    if (tooltip !== "") {
        return {tooltip};
    }
    const title = (attrs.title || "").trim();
    return title === "" ? null : {title};
}

/**
 * Reads a cell's HTML into runs.
 *
 * @param {string} html
 * @returns {CellRun[]}
 */
export function parseCell(html) {
    /** @type {CellRun[]} */
    const runs = [];
    if (!html.includes("<")) {
        const text = decodeEntities(html);
        return text === "" ? runs : [{k: "text", s: text, path: ""}];
    }
    /** @type {string[]} */
    const stack = [];
    const pattern = /<(\/?)([a-zA-Z][\w-]*)((?:[^>"]|"[^"]*")*)>|([^<]+)/g;
    let match;
    while ((match = pattern.exec(html)) !== null) {
        const path = stack.join(" > ");
        if (match[4] !== undefined) {
            const text = decodeEntities(match[4]).replace(/\s+/g, " ");
            if (text !== "") {
                runs.push({k: "text", s: text, path});
            }
            continue;
        }
        const tag = match[2].toLowerCase();
        if (match[1] === "/") {
            if (VOID_TAGS.has(tag) || stack.length === 0) {
                continue;
            }
            stack.pop();
            runs.push({k: "close"});
            continue;
        }
        const attrs = parseAttributes(match[3]);
        const shape = shapeOf(attrs);
        const step = pathStep(tag, shape === null ? attrs : withoutShapeValue(attrs));
        const elementPath = path === "" ? step : path + " > " + step;
        // Only an element with hover text carries a tip, so the runs of the rest stay as
        // they were.
        const tip = tipOf(attrs);
        const tipped = tip === null ? {} : {tip};
        if (tag === "img") {
            runs.push({
                k: "img", src: attrs.src || "", path: elementPath,
                w: Number(attrs.width) || 0, h: Number(attrs.height) || 0, ...tipped,
            });
            continue;
        }
        if (VOID_TAGS.has(tag)) {
            continue;
        }
        const classes = (attrs.class || "").split(/\s+/);
        if (tag === "i") {
            runs.push({k: "icon", cls: attrs.class || "", path: elementPath});
            stack.push(step);
            runs.push({k: "open", path: elementPath, act: null, ...tipped});
            continue;
        }
        if (classes.includes("style-deco-icon-mask")) {
            const src = /mask-image:\s*url\(([^)]*)\)/.exec(attrs.style || "")?.[1] || "";
            runs.push({k: "mask", src: src.replace(/^["']|["']$/g, ""), path: elementPath});
            stack.push(step);
            runs.push({k: "open", path: elementPath, act: null, ...tipped});
            continue;
        }
        /** @type {{href?: string, path?: string, toggle?: boolean} | null} */
        let act = null;
        if (tag === "a" && attrs.href) {
            act = {href: attrs.href};
        } else if ("data-path" in attrs && classes.includes("path-crumb--clickable")) {
            act = {path: attrs["data-path"]};
        } else if (classes.includes("folder-expand-btn")) {
            act = {toggle: true};
        }
        stack.push(step);
        runs.push({k: "open", path: elementPath, act, ...tipped, ...(shape === null ? {} : {shape})});
    }
    while (stack.length > 0) {
        stack.pop();
        runs.push({k: "close"});
    }
    return runs;
}

/**
 * A cell's HTML as one text run of the cell itself, with every tag left out, for a cell the
 * compiler cannot place.
 *
 * @param {string} html
 * @returns {CellRun[]}
 */
export function plainTextRuns(html) {
    const text = decodeEntities(html.replace(/<[^>]*>/g, "")).replace(/\s+/g, " ").trim();
    return text === "" ? [] : [{k: "text", s: text, path: ""}];
}

/**
 * @typedef {object} BoxStyle
 * @property {string} font the canvas font shorthand
 * @property {string} color
 * @property {string | null} background a color when the element paints one
 * @property {number} borderWidth
 * @property {string | null} borderColor
 * @property {number} radius
 * @property {number} paddingLeft
 * @property {number} paddingRight
 * @property {number} marginLeft
 * @property {number} marginRight
 * @property {boolean} flex whether its children lay out as flex items, which ignore whitespace
 * @property {number} gap the flex gap between its children
 * @property {number} emptyWidth its width with nothing in it, which is a dot's or an icon box's size
 * @property {number} height its height around one line of its text
 * @property {boolean} hidden whether it draws nothing
 * @property {boolean} [absolute] whether it is placed outside the line, as the folder chevron is
 * @property {number} [offsetX] where an absolutely placed element sits from its parent's left
 * @property {number} [rotate] the turn its transform gives it, in radians
 * @property {number} [spinMs] how long one turn of its spin animation takes, 0 when it is still
 */

/**
 * @typedef {object} CellEnv
 * @property {(path: string) => BoxStyle} style the metrics of an element path; "" is the cell
 * @property {(font: string, text: string) => number} measure
 * @property {(cls: string, path: string) => {ch: string, font: string, width: number}} glyph
 * @property {(path: string, run: CellRun) => {w: number, h: number}} imageSize
 * @property {(path: string, shape: import("app/grid-shapes").ShapeRun) => import("app/grid-shapes").ShapeBox} shape
 * @property {number} leadSlot the width the filename column gives its leading icon, 0 elsewhere
 * @property {number} leadGap the gap after that slot
 */

/**
 * @typedef {object} CellOp
 * @property {"rect" | "text" | "glyph" | "img" | "mask" | "link" | "tip" | "shape"} t
 * @property {number} x from the start of the cell's content
 * @property {number} [w]
 * @property {number} [h]
 * @property {string} [s]
 * @property {string} [font]
 * @property {string | null} [color]
 * @property {string | null} [fill]
 * @property {string | null} [stroke]
 * @property {string} [kind] a shape op's shape, which app/grid-shapes draws
 * @property {number} [level] how full a shape is, from 0 to 100
 * @property {string} [track] the color of a shape's unfilled part
 * @property {string} [border] the color of a meter's frame
 * @property {number} [fit] the width of the number under or above which Under Number or Above Number lies
 * @property {number} [lineWidth]
 * @property {number} [radius]
 * @property {string} [src]
 * @property {StyleInk} [ink] where a text, glyph, or mask op's color came from, when it changes with the row's state
 * @property {boolean} [boxed] whether a text op sits inside a box or a shape, such as a badge
 * @property {number} [rotate] a glyph's turn about its center, in radians
 * @property {number} [spinMs] how long a turning glyph takes for one turn
 * @property {string | null} [under] the fill a turning glyph sits on, such as its badge's
 * @property {{href?: string, path?: string, toggle?: boolean}} [act]
 * @property {CellTip} [tip] a tip op's hover text, over the box of the element that carries it
 */

/**
 * A text op's style color, whose token the row's state changes: the path that wears it, or the
 * color of a number on a scale.
 *
 * An icon's ink names its element's path too, and `fill` when the element paints its color as its
 * background, as a mask does.
 *
 * @typedef {{path: string, color?: undefined, fill?: boolean} | {color: string, path?: undefined, fill?: undefined}} StyleInk
 */

/** What a style text token's name ends with in each state of a row, and in each in a highlighted column. */
export const TEXT_STATES = ["", "-hover", "-selected", "-selected-hover", "-highlight", "-highlight-hover", "-highlight-selected", "-highlight-selected-hover"];
const TEXT_TOKEN = /(--style-[a-z]+-text)\)/g;
/** The place of the first highlighted state, after the four of a plain column. */
const HIGHLIGHTED = 4;

/**
 * The state whose text shade a cell draws. Under the pointer is one step and selected is two, and
 * the tint of a task's result column is a step more. A highlighted column has the same steps in
 * shades of its own, whose last also serves a result column past the last plain one.
 *
 * @param {boolean} selected
 * @param {boolean} hovered
 * @param {{highlight?: boolean, results?: boolean}} [tints] what lies over the cell
 * @returns {number}
 */
export function textState(selected, hovered, {highlight = false, results = false} = {}) {
    const step = (selected ? 2 : 0) + (hovered ? 1 : 0) + (results ? 1 : 0);
    return highlight || step >= HIGHLIGHTED ? HIGHLIGHTED + Math.min(HIGHLIGHTED - 1, step) : step;
}

/**
 * CSS that names style text tokens, with the tokens of a state in their place.
 *
 * @param {string} css a path or a color
 * @param {number} state from textState()
 * @returns {string}
 */
export const textStateCss = (css, state) => css.replace(TEXT_TOKEN, `$1${TEXT_STATES[state]})`);

/** A style icon's color as the decoration names it, a token without a fallback. */
const ICON_TOKEN = /(--style-deco-icon-color:\s*)var\(--([a-z0-9-]+)\)/g;

/**
 * The token of a stored color's shade for an icon on a selected row: `--style-red-icon-selected`
 * for the palette's red, and `--warning-icon-selected` for both `warning` and `warning-icon`. A
 * theme defines the shade where the color itself stands out too little on the selected wash, and
 * tools/css-tone-contrast.mjs measures every one.
 *
 * @param {string} name a stored color, such as `style-red` or `warning-icon`
 * @returns {string}
 */
export function iconSelectedToken(name) {
    return `--${name.endsWith("-icon") ? name : `${name}-icon`}-selected`;
}

/**
 * CSS that names a style icon's color, with the color's selected shade in its place in every
 * selected state, and the color itself after it for a theme that defines no shade. In every other
 * state an icon keeps its color, because the row behind it is as light as at rest or nearly so.
 *
 * @param {string} css a path
 * @param {number} state from textState()
 * @returns {string}
 */
export const iconStateCss = (css, state) => (TEXT_STATES[state].includes("selected")
    ? css.replace(ICON_TOKEN, (whole, head, name) => `${head}var(${iconSelectedToken(name)}, var(--${name}))`)
    : css);

/** A color token without a fallback, in a shape's color. */
const COLOR_TOKEN = /var\(--([a-z0-9-]+)\)/g;

/**
 * A mark's color, such as the stars' or a meter's mix of two scale colors, with each color's
 * selected shade in its place in every selected state, and the color itself after it.
 *
 * @param {string} css a color
 * @param {number} state from textState()
 * @returns {string}
 */
export const iconColorCss = (css, state) => (TEXT_STATES[state].includes("selected")
    ? css.replace(COLOR_TOKEN, (whole, name) => `var(${iconSelectedToken(name)}, var(--${name}))`)
    : css);

/** The shapes that are marks, which take their color's selected shade as an icon does. */
const MARK_SHAPES = new Set(["stars", "meter"]);

/**
 * Whether an icon at this path takes its color's selected shade on a selected row: it is colored
 * by a token and lies on the row, rather than on a pill's fill, which it is read against.
 *
 * @param {string} path
 * @returns {boolean}
 */
const hasIconShade = (path) => iconStateCss(path, 2) !== path && !path.includes("[data-style-fill=\"true\"]");

/**
 * The fill of the nearest open element that paints a box, such as the badge a spinner sits
 * in, or null when none does.
 *
 * @param {{style: BoxStyle, rectIndex: number}[]} stack
 * @returns {string | null}
 */
function fillUnder(stack) {
    for (let index = stack.length - 1; index >= 0; index--) {
        if (stack[index].rectIndex >= 0 && stack[index].style.background) {
            return stack[index].style.background;
        }
    }
    return null;
}

/**
 * What the nearest open element that acts on something acts on, or null.
 *
 * @param {{act: object | null}[]} stack
 * @returns {{href?: string, path?: string, toggle?: boolean} | null}
 */
function actOf(stack) {
    for (let index = stack.length - 1; index >= 0; index--) {
        if (stack[index].act) {
            return /** @type {{href?: string, path?: string, toggle?: boolean}} */ (stack[index].act);
        }
    }
    return null;
}

/**
 * Places a cell's runs on one line.
 *
 * @param {CellRun[]} runs
 * @param {CellEnv} env
 * @returns {{ops: CellOp[], width: number}}
 */
export function layoutCell(runs, env) {
    /** @type {CellOp[]} */
    const ops = [];
    const root = env.style("");
    /** @type {{style: BoxStyle, startX: number, rectIndex: number, children: number, empty: boolean, act: object | null, tip: CellTip | null, hidden: boolean, resumeX: number | null, shape?: {run: import("app/grid-shapes").ShapeRun, box: import("app/grid-shapes").ShapeBox} | null}[]} */
    const stack = [{style: root, startX: 0, rectIndex: -1, children: 0, empty: false, act: null, tip: null, hidden: false, resumeX: null}];
    let x = 0;
    let leadPending = env.leadSlot > 0;

    const top = () => stack[stack.length - 1];
    const hidden = () => stack.some((frame) => frame.hidden);
    /** Adds the flex gap before an item of a flex parent, and marks the parent as not empty. */
    const beginItem = () => {
        const parent = top();
        if (parent.style.flex && parent.children > 0) {
            x += parent.style.gap;
        }
        parent.children += 1;
        parent.empty = false;
    };
    /**
     * The filename column's leading icon takes a fixed slot, as its grid column does.
     *
     * @param {number} startX
     */
    const endLead = (startX) => {
        if (leadPending && stack.length === 1) {
            leadPending = false;
            x = Math.max(x, startX + env.leadSlot) + env.leadGap;
        }
    };

    for (let index = 0; index < runs.length; index++) {
        const run = runs[index];
        if (run.k === "text") {
            const text = /** @type {string} */ (run.s);
            // A flex or grid container lays out no whitespace between its items, and the
            // filename column's cell is a grid.
            if (hidden() || top().shape?.run.hidden || text.trim() === "" && (top().style.flex || stack.length === 1 && env.leadSlot > 0)) {
                continue;
            }
            beginItem();
            const style = env.style(run.path || "");
            const width = env.measure(style.font, text);
            const shape = top().shape;
            const scaled = shape?.run.kind === "text" ? shape : null;
            /** @type {CellOp} */
            const op = {t: "text", x, w: width, s: text, font: style.font, color: scaled?.box.fill ?? style.color};
            if (shape || stack.some((frame) => frame.rectIndex >= 0)) {
                op.boxed = true;
            }
            const source = scaled?.run.color ?? run.path ?? "";
            // A number in a pill is read against the pill, whatever the row's state. A text icon,
            // such as a dot, takes its icon color's shade.
            const textIcon = !scaled && source.includes("style-deco-icon-wrap") && hasIconShade(source);
            if (shape?.run.kind !== "pill" && (textStateCss(source, 1) !== source || textIcon)) {
                op.ink = scaled ? {color: source} : {path: source};
            }
            ops.push(op);
            x += width;
            continue;
        }
        if (run.k === "icon") {
            continue;
        }
        if (run.k === "img") {
            if (hidden()) {
                continue;
            }
            beginItem();
            const style = env.style(run.path || "");
            const size = env.imageSize(run.path || "", run);
            const startX = x;
            x += style.marginLeft;
            if (run.src) {
                ops.push({t: "img", x, w: size.w, h: size.h, src: run.src});
            }
            if (run.tip) {
                ops.push({t: "tip", x, w: size.w, h: size.h, tip: run.tip});
            }
            x += size.w + style.marginRight;
            endLead(startX);
            continue;
        }
        if (run.k === "mask") {
            continue;
        }
        if (run.k === "open") {
            const style = env.style(run.path || "");
            const previous = index > 0 ? runs[index - 1] : null;
            // An icon's or a mask's own element draws the glyph or the tinted image, never a
            // box: a mask's background color is its tint.
            const content = previous && (previous.k === "icon" || previous.k === "mask") ? previous : null;
            // A hidden element, or one inside a hidden element, takes no room. An absolutely
            // placed one draws at its offset and takes no room either, so the line resumes
            // where it was once the element closes.
            const invisible = hidden() || style.hidden;
            const outOfFlow = invisible || Boolean(style.absolute);
            if (!outOfFlow) {
                beginItem();
            }
            const resumeX = outOfFlow ? x : null;
            const startX = style.absolute ? top().startX + (style.offsetX || 0) : x + style.marginLeft;
            x = startX;
            let rectIndex = -1;
            if (content === null && !invisible && (style.background !== null || style.borderWidth > 0)) {
                rectIndex = ops.length;
                ops.push({t: "rect", x: startX, w: 0});
            }
            const shape = run.shape && !invisible ? {run: run.shape, box: env.shape(run.path || "", run.shape)} : null;
            if (shape !== null && isFilledShape(shape.run)) {
                rectIndex = ops.length;
                ops.push({t: "rect", x: startX, w: 0});
            }
            x += style.borderWidth + style.paddingLeft;
            if (shape !== null && isBoxedShape(shape.run)) {
                /** @type {CellOp} */
                const op = shapeOp(shape.run, shape.box, x, shape.box.w, shape.box.h);
                if (MARK_SHAPES.has(shape.run.kind) && iconColorCss(shape.run.color, 2) !== shape.run.color) {
                    op.ink = {color: shape.run.color};
                }
                ops.push(op);
                x += shape.box.w + shape.box.gap;
            }
            stack.push({style, startX, rectIndex, children: 0, empty: content === null && shape === null, act: run.act || null, tip: invisible ? null : run.tip || null, hidden: style.hidden, resumeX, shape});
            if (content !== null && content.k === "icon") {
                const glyph = env.glyph(content.cls || "", content.path || "");
                if (glyph.ch !== "" && !invisible) {
                    /** @type {CellOp} */
                    const op = {t: "glyph", x, s: glyph.ch, font: glyph.font, color: style.color, w: glyph.width};
                    if (hasIconShade(run.path || "")) {
                        op.ink = {path: run.path || ""};
                    }
                    if (style.spinMs) {
                        op.spinMs = style.spinMs;
                        op.under = fillUnder(stack);
                    } else if (style.rotate) {
                        op.rotate = style.rotate;
                    }
                    ops.push(op);
                }
                x += glyph.width;
            } else if (content !== null) {
                if (!invisible) {
                    /** @type {CellOp} */
                    const op = {t: "mask", x, w: style.emptyWidth, h: style.height, src: content.src || "", color: style.background};
                    if (hasIconShade(run.path || "")) {
                        op.ink = {path: run.path || "", fill: true};
                    }
                    ops.push(op);
                }
                x += style.emptyWidth;
            }
            continue;
        }
        if (run.k === "close") {
            if (stack.length === 1) {
                continue;
            }
            const frame = /** @type {typeof stack[number]} */ (stack.pop());
            const style = frame.style;
            x += style.paddingRight + style.borderWidth;
            if (frame.empty) {
                x = Math.max(x, frame.startX + style.emptyWidth);
            }
            if (frame.shape && isFilledShape(frame.shape.run)) {
                // A fill behind a number keeps its box's width, and a pill fits its number.
                x = frame.shape.run.kind === "pill" ? x : Math.max(x, frame.startX + frame.shape.box.w);
                ops[frame.rectIndex] = shapeOp(frame.shape.run, frame.shape.box, frame.startX, x - frame.startX, style.height);
            } else if (frame.shape && isLinedShape(frame.shape.run)) {
                // A thin bar lies on the number's own box, under or above it, once the number is placed.
                // Under Number and Above Number under a number take only the number's room, and carry
                // the number's width as `fit`, so a column fitted to its cells is as wide as its widest
                // number and draws each bar that wide. A bar with no number takes its own width.
                const shape = shapeOp(frame.shape.run, frame.shape.box, frame.startX, frame.shape.box.w, frame.shape.box.h);
                if (isOwnWidthBar(frame.shape.run) && !frame.shape.run.hidden) {
                    ops.push({...shape, fit: x - frame.startX});
                } else {
                    x = Math.max(x, frame.startX + frame.shape.box.w);
                    ops.push(shape);
                }
            } else if (frame.rectIndex >= 0) {
                ops[frame.rectIndex] = {
                    t: "rect", x: frame.startX, w: x - frame.startX, h: style.height,
                    fill: style.background, stroke: style.borderWidth > 0 ? style.borderColor : null,
                    lineWidth: style.borderWidth, radius: style.radius,
                };
            }
            if (frame.act && frame.resumeX === null) {
                // The box and its corners are the element's, which a hovered crumb is painted in.
                ops.push({t: "link", x: frame.startX, w: x - frame.startX, h: style.height, radius: style.radius, act: frame.act});
            } else if (frame.resumeX !== null && style.absolute && !frame.hidden && !hidden()) {
                // An absolutely placed element acts as the element it sits in, as the folder
                // chevron opens its folder from outside the button's box.
                const outer = actOf(stack);
                if (outer) {
                    ops.push({t: "link", x: frame.startX, w: x - frame.startX, act: outer});
                }
            }
            if (frame.tip) {
                ops.push({t: "tip", x: frame.startX, w: x - frame.startX, h: style.height, tip: frame.tip});
            }
            x += style.marginRight;
            if (frame.resumeX !== null) {
                x = frame.resumeX;
                continue;
            }
            endLead(frame.startX);
        }
    }
    return {ops: ops.filter((op) => !(op.t === "rect" && !op.h && !op.w)), width: x};
}
