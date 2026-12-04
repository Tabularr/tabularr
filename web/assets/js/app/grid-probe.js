/**
 * The media grid's cell metrics, read from hidden probe cells that the table's own CSS styles.
 *
 * The grid draws a cell from its markup, and every size and color in that markup comes from
 * a stylesheet: the pill's border and radius, a chip's fill, an icon's glyph and color, the
 * cell's padding. Rather than copy those values, the grid builds the element path a run
 * names inside a hidden table cell, once per distinct path, and reads what the browser
 * computed. A theme change clears the readings.
 */

import {iconStateCss, textStateCss} from "app/grid-cells";
import {readShapeBox} from "app/grid-shapes";

const TRANSPARENT = /^(transparent|rgba\(\s*0,\s*0,\s*0,\s*0\s*\))$/;
const PIXEL_IMAGE = "data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==";

/**
 * @param {string} step one element of a path, as app/grid-cells writes it
 * @returns {{tag: string, classes: string[], attrs: Record<string, string>, style: string}}
 */
export function parseStep(step) {
    const brace = step.indexOf("{");
    const head = brace >= 0 ? step.slice(0, brace) : step;
    const style = brace >= 0 ? step.slice(brace + 1, step.length - 1) : "";
    /** @type {Record<string, string>} */
    const attrs = {};
    const bare = head.replace(/\[([^=\]]+)="([^"]*)"\]/g, (whole, name, value) => {
        attrs[name] = value;
        return "";
    });
    const [tag, ...classes] = bare.split(".");
    return {tag: tag || "span", classes: classes.filter(Boolean), attrs, style};
}

/**
 * Splits a path into its steps. A style attribute can hold " > " only inside its braces.
 *
 * @param {string} path
 * @returns {string[]}
 */
export function splitPath(path) {
    if (path === "") {
        return [];
    }
    const steps = [];
    let depth = 0;
    let start = 0;
    for (let i = 0; i < path.length; i++) {
        const ch = path[i];
        if (ch === "{") {
            depth += 1;
        } else if (ch === "}") {
            depth -= 1;
        } else if (depth === 0 && path.startsWith(" > ", i)) {
            steps.push(path.slice(start, i));
            start = i + 3;
            i += 2;
        }
    }
    steps.push(path.slice(start));
    return steps;
}

/** @param {string} value */
const px = (value) => {
    const n = parseFloat(value);
    return Number.isFinite(n) ? n : 0;
};

/**
 * The rotation a computed `transform` or `rotate` applies, in radians, as the expanded folder
 * chevron turns.
 *
 * @param {CSSStyleDeclaration} style
 */
function rotationOf(style) {
    const matrix = /^matrix\(([^,]+),\s*([^,]+)/.exec(style.transform || "");
    const fromMatrix = matrix ? Math.atan2(parseFloat(matrix[2]), parseFloat(matrix[1])) : 0;
    const degrees = /^(-?[\d.]+)deg$/.exec(style.rotate || "");
    return fromMatrix + (degrees ? parseFloat(degrees[1]) * Math.PI / 180 : 0);
}

/** @param {CSSStyleDeclaration} style */
const fontOf = (style) => `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;

/**
 * The first duration of a computed `transition-duration` or `animation-duration`, in
 * milliseconds.
 *
 * @param {string} value such as "0.4s, 0.4s" or "150ms"
 */
export function secondsOf(value) {
    const match = /^\s*([\d.]+)(ms|s)/.exec(value || "");
    if (!match) {
        return 0;
    }
    const amount = parseFloat(match[1]);
    return match[2] === "ms" ? amount : amount * 1000;
}

/**
 * The first shadow of a computed `box-shadow`: its color and its two offsets in pixels. A
 * computed shadow names its color first, such as "oklch(0.84 0.15 84) 4px 0px 0px 0px inset",
 * as a function or a hex value. The color is null and the offsets 0 when there is no shadow.
 *
 * @param {string} shadow
 * @returns {{color: string | null, x: number, y: number}}
 */
export function insetShadow(shadow) {
    const color = /(?:[a-z-]+\([^)]*\)|#[0-9a-f]{3,8})/i.exec(shadow || "");
    const lengths = /(-?[\d.]+)px\s+(-?[\d.]+)px/.exec(shadow || "");
    return {
        color: color ? color[0] : null,
        x: lengths ? Number(lengths[1]) : 0,
        y: lengths ? Number(lengths[2]) : 0,
    };
}

/**
 * Finishes or cancels the transitions running on an element and its pseudo elements, so a
 * probe reads the values a state ends at.
 *
 * @param {HTMLElement} element
 * @param {"finish" | "cancel"} how
 */
function settleTransitions(element, how) {
    for (const animation of element.getAnimations?.({subtree: true}) ?? []) {
        if (animation instanceof CSSTransition) {
            animation[how]();
        }
    }
}

/**
 * How long one turn of a pseudo element's spin takes, in milliseconds, or 0 when it does not
 * spin. A duration too short to see, as a reduced motion rule sets, counts as none.
 *
 * @param {CSSStyleDeclaration} style
 */
function spinOf(style) {
    if (!style.animationName || style.animationName === "none") {
        return 0;
    }
    const ms = secondsOf(style.animationDuration);
    return ms >= 50 ? ms : 0;
}

/**
 * The probe for one table, whose cells it measures in the shell's own context.
 */
export class GridProbe {
    /**
     * @param {HTMLElement} shell
     * @param {string} tableClass the real table's classes, which some cell rules key on
     */
    constructor(shell, tableClass) {
        this.host = document.createElement("div");
        this.host.className = "media-grid-probe";
        this.host.setAttribute("aria-hidden", "true");
        // A cell is measured in a row shaped like the real one. A folder view indents its
        // first data column, which is the row's second cell, so the "lead" contexts sit after
        // a select cell in a folder file row.
        const select = "<td class=\"col-select\"></td>";
        // A folder row draws expanded or collapsed, and lifted from its muted text by a hover
        // or a selection, which a selected probe row shows the way a hovered one does.
        const folderRow = (/** @type {string} */ state, /** @type {string} */ context) => "<tr class=\"folder-row " + state
            + "\" style=\"--tree-depth: 1\">" + select
            + "<td class=\"folder-cell\"><div class=\"folder-cell-inner\" data-context=\"" + context + "\"></div></td></tr>";
        // What a folder's files share, in a column after its name.
        const folderValue = (/** @type {string} */ state, /** @type {string} */ context) => "<tr class=\"media-row folder-row " + state + "\">" + select
            + "<td data-column-key=\"general.cell\"><div class=\"vc folder-value\" data-context=\"" + context + "\"></div></td></tr>";
        const folderFile = "<tr class=\"media-row folder-file-row\" style=\"--tree-depth: 2\">" + select;
        // The cells sit in a shell in virtual mode, which is the mode whose cell rules the
        // table's rows follow, and the lane in a table of its own, so no other probe cell
        // widens its column.
        const table = "<table class=\"" + tableClass + "\"><tbody>";
        this.host.innerHTML = "<div class=\"virtual-table-shell\" data-virtual-scroll=\"true\">" + table
            + "<tr class=\"media-row\"><td data-column-key=\"general.cell\"><div class=\"vc\" data-context=\"cell\"></div></td></tr>"
            + "<tr class=\"media-row\"><td data-column-key=\"file.filename\"><div class=\"vc vc-filename\" data-context=\"filename\"></div></td></tr>"
            + folderFile + "<td data-column-key=\"general.cell\"><div class=\"vc\" data-context=\"lead-cell\"></div></td></tr>"
            + folderFile + "<td data-column-key=\"file.filename\"><div class=\"vc vc-filename\" data-context=\"lead-filename\"></div></td></tr>"
            + folderRow("is-expanded", "folder") + folderRow("is-collapsed", "folder-collapsed")
            + folderRow("is-expanded is-selected", "folder-lift") + folderRow("is-collapsed is-selected", "folder-collapsed-lift")
            + folderValue("is-expanded", "folder-value") + folderValue("is-expanded is-selected", "folder-value-lift")
            + "<tr class=\"media-row folder-file-row filter-empty-row\" style=\"--tree-depth: 2\">" + select
            + "<td class=\"filter-empty-msg\"><div data-context=\"message\"></div></td></tr>"
            + "</tbody></table>" + table
            + "<tr class=\"media-row\" data-lane-probe><td class=\"col-select row-lane\"></td><td data-column-key=\"general.cell\"><div class=\"vc\"><i class=\"fa-solid fa-file\"></i></div></td></tr>"
            + "</tbody></table></div>";
        shell.appendChild(this.host);
        /** @type {Record<string, HTMLElement>} */
        this.contexts = {};
        for (const element of this.host.querySelectorAll("[data-context]")) {
            const context = /** @type {HTMLElement} */ (element);
            this.contexts[context.dataset.context || ""] = context;
        }
        this.laneRow = /** @type {HTMLElement} */ (this.host.querySelector("[data-lane-probe]"));
        /** @type {Map<string, import("app/grid-cells").BoxStyle>} */
        this.styles = new Map();
        /** @type {Map<string, {ch: string, font: string, width: number}>} */
        this.glyphs = new Map();
        /** @type {Map<string, string>} */
        this.solidGlyphs = new Map();
        /** @type {Map<string, {w: number, h: number}>} */
        this.images = new Map();
    }

    /** Forgets every reading, for a theme or font change. */
    clear() {
        this.styles.clear();
        this.glyphs.clear();
        this.solidGlyphs.clear();
        this.images.clear();
    }

    remove() {
        this.host.remove();
    }

    /**
     * The cell a context measures in. A context such as `lead-cell@3+row-placeholder` is a
     * named context's probe row again at tree depth 3 with the class `row-placeholder` added,
     * built the first time it is asked for.
     *
     * @param {string} context
     * @returns {HTMLElement}
     */
    rootFor(context) {
        const known = this.contexts[context];
        if (known) {
            return known;
        }
        const match = /^([a-z-]+)(?:@(\d+))?((?:\+[\w-]+)*)$/.exec(context);
        const base = match ? this.contexts[match[1]] : null;
        const row = base?.closest("tr");
        if (!match || !base || !row) {
            return this.contexts.cell;
        }
        const copy = /** @type {HTMLElement} */ (row.cloneNode(true));
        if (match[2]) {
            copy.style.setProperty("--tree-depth", match[2]);
        }
        for (const extra of match[3].split("+").filter(Boolean)) {
            copy.classList.add(extra);
        }
        row.after(copy);
        const root = /** @type {HTMLElement} */ (copy.querySelector("[data-context]"));
        root.dataset.context = context;
        this.contexts[context] = root;
        return root;
    }

    /**
     * Builds a path inside a context cell and returns its innermost element.
     *
     * @param {string} context
     * @param {string} path
     * @returns {HTMLElement}
     */
    build(context, path) {
        const root = this.rootFor(context);
        root.replaceChildren();
        let parent = root;
        for (const step of splitPath(path)) {
            const {tag, classes, attrs, style} = parseStep(step);
            const element = document.createElement(tag);
            if (classes.length > 0) {
                element.className = classes.join(" ");
            }
            for (const [name, value] of Object.entries(attrs)) {
                element.setAttribute(name, value);
            }
            if (style) {
                element.setAttribute("style", style);
            }
            if (tag === "img") {
                element.setAttribute("src", PIXEL_IMAGE);
            }
            parent.appendChild(element);
            parent = element;
        }
        return parent;
    }

    /**
     * @param {string} context
     * @param {string} path
     * @returns {import("app/grid-cells").BoxStyle}
     */
    style(context, path) {
        const key = context + "\u0000" + path;
        const known = this.styles.get(key);
        if (known) {
            return known;
        }
        const element = this.build(context, path);
        element.textContent = "Xg";
        const height = element.getBoundingClientRect().height;
        element.textContent = "";
        const rect = element.getBoundingClientRect();
        const emptyWidth = rect.width;
        const computed = getComputedStyle(element);
        const background = computed.backgroundColor;
        const display = computed.display;
        const absolute = computed.position === "absolute";
        const spin = spinOf(computed);
        const parentRect = element.parentElement?.getBoundingClientRect();
        // The cell itself pads from its table cell's edge, which holds the indent of a folder
        // view's first column, plus its own padding.
        const cell = path === "" ? element.parentElement : null;
        const cellStyle = cell ? getComputedStyle(cell) : null;
        /** @type {import("app/grid-cells").BoxStyle} */
        const style = {
            font: fontOf(computed),
            color: computed.color,
            background: TRANSPARENT.test(background) ? null : background,
            borderWidth: computed.borderLeftStyle === "none" ? 0 : px(computed.borderLeftWidth),
            borderColor: computed.borderLeftColor,
            radius: px(computed.borderTopLeftRadius),
            paddingLeft: px(computed.paddingLeft) + (cellStyle ? px(cellStyle.paddingLeft) : 0),
            paddingRight: px(computed.paddingRight) + (cellStyle ? px(cellStyle.paddingRight) : 0),
            marginLeft: px(computed.marginLeft),
            marginRight: px(computed.marginRight),
            flex: /flex|grid/.test(display),
            gap: px(computed.columnGap),
            emptyWidth,
            height,
            hidden: display === "none",
            // An absolutely placed element, such as the folder chevron, sits outside the line,
            // at its offset from its parent.
            absolute,
            offsetX: absolute && parentRect ? rect.left - parentRect.left : 0,
            // A spinning icon's transform is wherever its animation stands now, so it has no
            // turn of its own; the grid turns it by the clock.
            rotate: spin > 0 ? 0 : rotationOf(computed),
            spinMs: spin,
        };
        this.styles.set(key, style);
        return style;
    }

    /**
     * An icon's glyph, read from its `::before` content as Font Awesome draws it.
     *
     * @param {string} context
     * @param {string} path
     */
    glyph(context, path) {
        const key = context + "\u0000" + path;
        const known = this.glyphs.get(key);
        if (known) {
            return known;
        }
        const element = this.build(context, path);
        const before = getComputedStyle(element, "::before");
        const content = before.content;
        const ch = content && content !== "none" && content !== "normal"
            ? content.replace(/^["']|["']$/g, "")
            : "";
        const glyph = {ch, font: fontOf(before), width: element.getBoundingClientRect().width};
        this.glyphs.set(key, glyph);
        return glyph;
    }

    /**
     * @param {string} context
     * @param {string} path
     * @param {{w?: number, h?: number}} run
     */
    imageSize(context, path, run) {
        const key = context + "\u0000" + path + "\u0000" + (run.w || 0) + "x" + (run.h || 0);
        const known = this.images.get(key);
        if (known) {
            return known;
        }
        const element = this.build(context, path);
        if (run.w) {
            element.setAttribute("width", String(run.w));
        }
        if (run.h) {
            element.setAttribute("height", String(run.h));
        }
        const rect = element.getBoundingClientRect();
        const size = {w: rect.width || run.w || 16, h: rect.height || run.h || 16};
        this.images.set(key, size);
        return size;
    }

    /**
     * The metrics of a style shape's element in one color. The path names no color, so a page
     * of values on a scale reads one box a color and measures no line for it.
     *
     * @param {string} context
     * @param {string} path
     * @param {import("app/grid-shapes").ShapeRun} shape
     * @returns {import("app/grid-shapes").ShapeBox}
     */
    shape(context, path, shape) {
        const key = "shape\u0000" + context + "\u0000" + path + "\u0000" + shape.color;
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const element = this.build(context, path);
        element.style.setProperty("--style-shape-color", shape.color);
        const box = readShapeBox(element, shape.kind, (value) => this.color(value));
        this.styles.set(key, /** @type {any} */ (box));
        return box;
    }

    /**
     * The color of a style's text or icon in a state of its row. A mask paints its color as its
     * background, so its ink reads that.
     *
     * @param {string} context
     * @param {import("app/grid-cells").StyleInk} ink
     * @param {number} state from textState()
     * @returns {string}
     */
    ink(context, ink, state) {
        if (ink.path === undefined) {
            return this.color(textStateCss(ink.color, state));
        }
        const style = this.style(context, textStateCss(iconStateCss(ink.path, state), state));
        return ink.fill ? /** @type {string} */ (style.background) : style.color;
    }

    /**
     * A CSS color value as the browser resolves it, such as a token or a color-mix(), in a form
     * a canvas reads.
     *
     * @param {string} value
     * @returns {string}
     */
    color(value) {
        const key = "color\u0000" + value;
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const swatch = document.createElement("span");
        swatch.style.backgroundColor = value;
        this.host.appendChild(swatch);
        const resolved = getComputedStyle(swatch).backgroundColor;
        swatch.remove();
        this.styles.set(key, /** @type {any} */ (resolved));
        return resolved;
    }

    /**
     * The status lane a file row's attributes draw, read from the lane cell's `::after`.
     *
     * @param {Record<string, string>} attributes such as `{"data-deleted": "1"}`
     * @param {number} laneWidth the select column's width, which places the lane
     * @returns {{ch: string, font: string, color: string, background: string | null, size: number, left: number | null, right: number | null, spinMs: number}}
     */
    lane(attributes, laneWidth) {
        const key = "lane\u0000" + laneWidth + "\u0000" + JSON.stringify(attributes);
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = this.laneRow;
        for (const [name, value] of Object.entries(attributes)) {
            row.setAttribute(name, value);
        }
        const laneCell = /** @type {HTMLElement} */ (row.firstElementChild);
        laneCell.style.width = laneWidth + "px";
        laneCell.style.minWidth = laneWidth + "px";
        laneCell.style.maxWidth = laneWidth + "px";
        const after = getComputedStyle(laneCell, "::after");
        const content = after.content;
        const lane = {
            ch: content && content !== "none" && content !== "normal" ? content.replace(/^["']|["']$/g, "") : "",
            font: fontOf(after),
            color: after.color,
            background: TRANSPARENT.test(after.backgroundColor) ? null : after.backgroundColor,
            size: px(after.width) || 18,
            left: after.left === "auto" ? null : px(after.left),
            right: after.right === "auto" ? null : px(after.right),
            spinMs: spinOf(after),
        };
        for (const name of Object.keys(attributes)) {
            row.removeAttribute(name);
        }
        this.styles.set(key, /** @type {any} */ (lane));
        return lane;
    }

    /**
     * The glyph a solid Font Awesome icon draws, or "" for a class that draws none.
     *
     * @param {string} icon the icon's class, without the style
     */
    solidGlyph(icon) {
        const known = this.solidGlyphs.get(icon);
        if (known !== undefined) {
            return known;
        }
        const element = document.createElement("i");
        element.className = "fa-solid " + icon;
        /** @type {HTMLElement} */ (this.laneRow.lastElementChild).append(element);
        const content = getComputedStyle(element, "::before").content;
        element.remove();
        const ch = content && content !== "none" && content !== "normal" ? content.replace(/^["']|["']$/g, "") : "";
        this.solidGlyphs.set(icon, ch);
        return ch;
    }

    /**
     * The task label a lane opens, read from the lane cell's `::before` while it holds a name
     * and is open, with its closed left padding and how long it takes to open or close.
     *
     * @param {Record<string, string>} attributes the row's lane attributes
     * @param {number} laneWidth
     * @returns {{font: string, letterSpacing: string, color: string, background: string | null, left: number, height: number, radius: number, paddingLeft: number, paddingLeftClosed: number, paddingRight: number, maxWidth: number, transitionMs: number}}
     */
    laneLabel(attributes, laneWidth) {
        const key = "label\u0000" + laneWidth + "\u0000" + JSON.stringify(attributes);
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = this.laneRow;
        for (const [name, value] of Object.entries(attributes)) {
            row.setAttribute(name, value);
        }
        const laneCell = /** @type {HTMLElement} */ (row.firstElementChild);
        laneCell.style.width = laneWidth + "px";
        laneCell.setAttribute("data-lane-label", "X");
        const closed = px(getComputedStyle(laneCell, "::before").paddingLeft);
        laneCell.setAttribute("data-lane-label-open", "");
        // Opening starts the label's transitions, and a style read mid-transition gives the
        // closed values, so they are finished before the open ones are read.
        const before = getComputedStyle(laneCell, "::before");
        void before.paddingLeft;
        settleTransitions(laneCell, "finish");
        const label = {
            font: fontOf(before),
            letterSpacing: before.letterSpacing === "normal" ? "0px" : before.letterSpacing,
            color: before.color,
            background: TRANSPARENT.test(before.backgroundColor) ? null : before.backgroundColor,
            left: px(before.left),
            height: px(before.height) || 18,
            radius: px(before.borderTopLeftRadius),
            paddingLeft: px(before.paddingLeft),
            paddingLeftClosed: closed,
            paddingRight: px(before.paddingRight),
            // The widest the open label grows, its padding included where max-width leaves it out.
            maxWidth: (px(before.maxWidth) || 160) + (before.boxSizing === "content-box" ? px(before.paddingLeft) + px(before.paddingRight) : 0),
            transitionMs: secondsOf(before.transitionDuration),
        };
        laneCell.removeAttribute("data-lane-label");
        laneCell.removeAttribute("data-lane-label-open");
        void getComputedStyle(laneCell, "::before").paddingLeft;
        settleTransitions(laneCell, "cancel");
        laneCell.style.width = "";
        for (const name of Object.keys(attributes)) {
            row.removeAttribute(name);
        }
        this.styles.set(key, /** @type {any} */ (label));
        return label;
    }

    /**
     * The flash a row shows after a live update: how long it fades, from what color, read
     * from a row carrying `row-just-updated`. A table whose transitions are off has none.
     *
     * @returns {{ms: number, from: string}}
     */
    flash() {
        const key = "flash";
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = /** @type {HTMLElement} */ (this.host.querySelector("tr"));
        const before = row.className;
        row.className = "media-row row-just-updated";
        const style = getComputedStyle(row);
        const ms = style.animationName && style.animationName !== "none" ? secondsOf(style.animationDuration) : 0;
        row.className = before;
        const flash = {ms, from: this.color("var(--accent)")};
        this.styles.set(key, /** @type {any} */ (flash));
        return flash;
    }

    /**
     * The gold bar a selected row draws on its leading edge: its color and width, read from
     * the inset shadow on the first cell of a row carrying `is-selected`.
     *
     * @returns {{color: string, width: number}}
     */
    selectedBar() {
        const key = "selected-bar";
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = /** @type {HTMLElement} */ (this.host.querySelector("tr"));
        const before = row.className;
        row.className = "media-row is-selected";
        const shadow = getComputedStyle(/** @type {HTMLElement} */ (row.querySelector("td"))).boxShadow || "";
        row.className = before;
        // The bar's offset across is its width.
        const inset = insetShadow(shadow);
        const bar = {
            color: inset.color ?? this.color("var(--accent2)"),
            width: Math.abs(inset.x),
        };
        this.styles.set(key, /** @type {any} */ (bar));
        return bar;
    }

    /**
     * A folder row a drag of files is over, which a drop would land in: its background and
     * the rule its cells draw top and bottom, read from a row carrying `is-drop-target`.
     *
     * @returns {{background: string | null, rule: string, ruleWidth: number}}
     */
    dropTarget() {
        const key = "drop-target";
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = /** @type {HTMLElement} */ (this.host.querySelector("tr"));
        const before = row.className;
        row.className = "folder-row is-expanded is-drop-target";
        const background = getComputedStyle(row).backgroundColor;
        const shadow = getComputedStyle(/** @type {HTMLElement} */ (row.querySelector("td"))).boxShadow || "";
        row.className = before;
        // The first rule is the top one, whose offset down is its width.
        const inset = insetShadow(shadow);
        const target = {
            background: TRANSPARENT.test(background) ? null : background,
            rule: inset.color ?? this.color("var(--accent-highlight)"),
            ruleWidth: Math.abs(inset.y),
        };
        this.styles.set(key, /** @type {any} */ (target));
        return target;
    }

    /**
     * A task result view's cell marks: a result cell's wash, and the borders that open and
     * close the block of task columns.
     *
     * @returns {{wash: string | null, startWidth: number, startColor: string, endWidth: number, endColor: string}}
     */
    taskCell() {
        const key = "task";
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = document.createElement("tr");
        row.className = "media-row";
        row.innerHTML = "<td></td><td data-task-result=\"1\" data-task-block=\"1\" data-task-block-end=\"1\"></td>";
        /** @type {HTMLElement} */ (this.laneRow.parentElement).appendChild(row);
        const cell = getComputedStyle(/** @type {HTMLElement} */ (row.lastElementChild));
        const marks = {
            wash: TRANSPARENT.test(cell.backgroundColor) ? null : cell.backgroundColor,
            startWidth: cell.borderLeftStyle === "none" ? 0 : px(cell.borderLeftWidth),
            startColor: cell.borderLeftColor,
            endWidth: cell.borderRightStyle === "none" ? 0 : px(cell.borderRightWidth),
            endColor: cell.borderRightColor,
        };
        row.remove();
        this.styles.set(key, /** @type {any} */ (marks));
        return marks;
    }

    /**
     * The tints that lie over a column's cells: one the preset highlights, and one Add Column
     * just brought.
     *
     * @returns {{highlight: string, added: string}}
     */
    columnTints() {
        return {
            highlight: this.color("var(--table-bg-column-highlight)"),
            added: this.color("var(--table-bg-column-added)"),
        };
    }

    /**
     * How a row the filter does not match recedes: its cells' text color and its icons' opacity.
     *
     * @returns {{color: string, iconOpacity: number}}
     */
    dimmed() {
        const key = "dimmed";
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = this.laneRow;
        row.setAttribute("data-filter-match", "0");
        const cell = /** @type {HTMLElement} */ (row.children[1]);
        const icon = /** @type {HTMLElement} */ (cell.querySelector("i"));
        const dimmed = {color: getComputedStyle(cell).color, iconOpacity: px(getComputedStyle(icon).opacity) || 1};
        row.removeAttribute("data-filter-match");
        this.styles.set(key, /** @type {any} */ (dimmed));
        return dimmed;
    }

    /**
     * The colors a row state paints, read from probe rows carrying the state's classes.
     *
     * @param {string} rowClasses such as "media-row is-selected"
     * @returns {{background: string | null, color: string, borderBottom: string}}
     */
    rowColors(rowClasses) {
        const key = "row\u0000" + rowClasses;
        const known = /** @type {any} */ (this.styles.get(key));
        if (known) {
            return known;
        }
        const row = /** @type {HTMLElement} */ (this.host.querySelector("tr"));
        const before = row.className;
        row.className = rowClasses;
        const computed = getComputedStyle(row);
        const cell = getComputedStyle(/** @type {HTMLElement} */ (row.querySelector("td")));
        const colors = {
            background: TRANSPARENT.test(computed.backgroundColor) ? null : computed.backgroundColor,
            color: computed.color,
            borderBottom: cell.borderBottomColor,
        };
        row.className = before;
        this.styles.set(key, /** @type {any} */ (colors));
        return colors;
    }
}
