/**
 * The Posters view: the media grid with one card per title in place of rows.
 *
 * It is the grid of app/media-grid, so the blocks, the store, the selection, the focus, the keys,
 * and every feature bound to a grid are the same. A card is a folder row whose path is its
 * title's folder. What differs is the drawing: `perLine` cards stand side by side in a line, and
 * the cards on screen are elements, because a poster is an image the browser decodes and scales
 * better than a canvas does. The elements take no pointer events. The layer they sit in is the
 * grid's surface, so the pointer, the hover, and the drop land on it as they do on the canvas.
 * docs/VIRTUAL_SCROLL.md "The Posters view" covers it.
 *
 * Posters come through app/poster-queue, a few at a time, and only for cards that stay on screen.
 * A poster the page has shown before shows at once from the queue's memory.
 */

import {pathHtml, VIRTUAL_SCROLL_MAX_CONTENT_PX} from "app/core";
import {gridHeights, theoreticalTop, physicalTop, blocksAhead} from "app/grid-geometry";
import {MediaGrid, setMediaGridBuilder} from "app/media-grid";
import {PosterQueue} from "app/poster-queue";
import {laneOfTitle} from "app/title-lanes";
import {badgeClass} from "app/badge";
import {countText, formatCount} from "app/count-formatter";

/** @typedef {import("app/grid-blocks").GridRow} GridRow */

/** How wide a poster is at least, by the size the table options choose. */
export const POSTER_MIN_WIDTHS = Object.freeze({small: 104, medium: 144, large: 200});

/** The space between two cards, and between the cards and the table's edges. */
const GAP = 10;
const EDGE = 12;

/** The card's own padding and border, which the poster stands inside. */
const CARD_INSET = 7;

/** Where the checkbox stands in the poster, and its size with the room a click gets around it. */
const CHECK_AREA = 34;

/** The most blocks the grid asks for ahead of the visible cards, on a fling. */
const MAX_BLOCKS_AHEAD = 4;

/** How many lines past the visible ones keep their cards, so a small scroll builds nothing. */
const SPARE_LINES = 1;

/**
 * @typedef {object} CardParts
 * @property {HTMLElement} card
 * @property {HTMLElement} frame
 * @property {HTMLImageElement} image
 * @property {HTMLElement} initials
 * @property {HTMLElement} check
 * @property {HTMLElement} lane
 * @property {HTMLElement} badges
 * @property {HTMLElement} name
 * @property {HTMLElement} facts
 * @property {HTMLElement} files
 * @property {string} rowKey the row the card shows, "" for a placeholder
 * @property {GridRow | null} row
 * @property {string} look what the card's state was drawn from
 * @property {number} nameWidth the card width the name was broken for, 0 for a name not drawn
 */

export class PostersGrid extends MediaGrid {
    /** The cards are elements, so there is no drawing context. */
    surface() {
        return /** @type {CanvasRenderingContext2D} */ (/** @type {unknown} */ (null));
    }

    /** The strip the cards stand in, which a scroll moves. */
    strip() {
        if (!this.cardStrip) {
            /** @type {HTMLElement | undefined} */
            this.cardStrip = document.createElement("div");
            this.cardStrip.className = "posters-grid__strip";
            this.canvas.replaceChildren(this.cardStrip);
            /** @type {Map<number, CardParts> | undefined} */
            this.cards = new Map();
            /** @type {CardParts[] | undefined} */
            this.spare = [];
            /** @type {PosterQueue | undefined} */
            this.posters = new PosterQueue();
            /** The line the strip's first pixel stands for, moved only when a scroll went far. */
            this.baseLine = 0;
            this.signal.addEventListener("abort", () => this.posters?.stop(), {once: true});
        }
        return this.cardStrip;
    }

    /** Reads the cards' size from the setting and the room, in place of the header's columns. */
    readColumns() {
        this.strip();
        const size = /** @type {keyof typeof POSTER_MIN_WIDTHS} */ (this.shell.dataset.cardSize || "medium");
        const least = (POSTER_MIN_WIDTHS[size] ?? POSTER_MIN_WIDTHS.medium) + 2 * CARD_INSET;
        const room = Math.max(least, this.shell.clientWidth - 2 * EDGE);
        this.perLine = Math.max(1, Math.floor((room + GAP) / (least + GAP)));
        this.cardWidth = Math.floor((room - (this.perLine - 1) * GAP) / this.perLine);
        const poster = this.cardWidth - 2 * CARD_INSET;
        this.posterHeight = this.shell.dataset.albumsOnly === "1" ? poster : Math.round(poster * 1.5);
        const text = parseFloat(getComputedStyle(this.canvas).getPropertyValue("--title-tile-text-height")) || 80;
        const height = this.posterHeight + 2 * CARD_INSET + text + GAP;
        if (height !== this.rowHeight) {
            this.rowHeight = height;
            this.canvas.style.setProperty("--title-tile-width", this.cardWidth + "px");
            this.canvas.style.setProperty("--title-tile-poster-height", this.posterHeight + "px");
        }
        this.canvas.style.setProperty("--title-tile-width", this.cardWidth + "px");
        this.headHeight = this.table.offsetHeight;
        this.columns = [];
        this.relaid = true;
    }

    /** Sizes the body box and the layer to the visible body, and keeps the first card in place. */
    resize() {
        const keep = this.frame && this.frame.count > 0 && this.lastPerLine !== undefined && this.lastPerLine !== this.perLine
            ? this.frame.first
            : -1;
        this.lastPerLine = this.perLine;
        this.rowCount = this.rowMap.viewTotal(this.totalRows);
        this.heights = gridHeights(Math.ceil(this.rowCount / this.perLine), this.rowHeight, VIRTUAL_SCROLL_MAX_CONTENT_PX - EDGE);
        const headHeight = this.table.offsetHeight;
        this.shell.style.setProperty("--media-grid-head-height", headHeight + "px");
        this.bodyWidth = this.shell.clientWidth;
        // The layer sticks in a box as wide as the strip, so it stays where the strip scrolls.
        this.body.style.width = Math.max(this.bodyWidth, this.table.offsetWidth) + "px";
        this.body.style.height = this.heights.physicalPx + EDGE + "px";
        this.viewWidth = this.shell.clientWidth;
        this.canvasHeight = Math.max(0, Math.min(this.shell.clientHeight - headHeight, this.heights.physicalPx + EDGE));
        this.canvas.style.width = this.viewWidth + "px";
        this.canvas.style.height = this.canvasHeight + "px";
        if (keep >= 0) {
            this.frame = {...this.frame, ...this.rowsInView(this.topOf(keep), this.rowCount), top: this.topOf(keep)};
            this.shell.scrollTop = physicalTop(this.topOf(keep), this.canvasHeight, this.heights);
        }
    }

    /** The stylesheet colors the cards, so nothing is read. */
    readColors() {
        this.colors = {};
    }

    restyle() {
        // The size of a name's letters changes with the card's.
        this.nameContext = undefined;
        for (const parts of this.cards?.values() ?? []) {
            parts.nameWidth = 0;
        }
        this.readColumns();
        this.resize();
        this.invalidate();
    }

    precompile() {
    }

    drawSpinners() {
    }

    columnKeys() {
        return ["title"];
    }

    columnHeaders() {
        return ["Title"];
    }

    cellCut() {
        return false;
    }

    fitWidth() {
        return 0;
    }

    /**
     * Where a card is on the page.
     *
     * @param {number} index
     */
    rowRect(index) {
        const y = this.topOf(index) + EDGE - this.frame.top;
        if (y + this.rowHeight <= 0 || y >= this.canvasHeight) {
            return null;
        }
        const origin = this.canvas.getBoundingClientRect();
        const x = EDGE + (index % this.perLine) * (this.cardWidth + GAP);
        return new DOMRect(origin.left + x, origin.top + y, this.cardWidth, this.rowHeight - GAP);
    }

    /** @param {number} index */
    cellRect(index) {
        return this.rowRect(index);
    }

    /**
     * The card under a point of the layer. Its checkbox is the poster's corner while checkboxes
     * show, and the rest of it is the title.
     *
     * @param {number} x
     * @param {number} y
     * @returns {ReturnType<MediaGrid["hit"]>}
     */
    hit(x, y) {
        const line = Math.floor((y + this.frame.top - EDGE) / this.rowHeight);
        const column = Math.floor((x - EDGE) / (this.cardWidth + GAP));
        const left = x - EDGE - column * (this.cardWidth + GAP);
        const top = y + this.frame.top - EDGE - line * this.rowHeight;
        if (line < 0 || column < 0 || column >= this.perLine || left > this.cardWidth || top > this.rowHeight - GAP) {
            return null;
        }
        const index = line * this.perLine + column;
        if (index >= this.rowCount) {
            return null;
        }
        const row = this.rowAt(index);
        const box = row === null ? CARD_INSET : this.posterTop(row);
        // The room above an album's square among movies is empty.
        if (top < box - CARD_INSET) {
            return null;
        }
        const onBox = this.checkboxesShown && left <= CHECK_AREA && top >= box && top <= box + CHECK_AREA;
        // A card carries no hover text, because its poster and its lines already show the title,
        // and the grid's mirror gives a screen reader the card's name.
        return {index, row, columnKey: onBox ? "__select" : "title", act: null, linkOp: null, part: onBox ? "checkbox" : null, tip: null};
    }

    /**
     * Where a card's poster starts, because an album's square stands on the text line.
     *
     * @param {GridRow} row
     */
    posterTop(row) {
        const height = isAlbum(row) ? this.cardWidth - 2 * CARD_INSET : this.posterHeight;
        return CARD_INSET + this.posterHeight - height;
    }

    draw() {
        const strip = this.strip();
        const cards = /** @type {Map<number, CardParts>} */ (this.cards);
        const height = this.canvasHeight;
        const physical = Math.min(Math.max(0, this.shell.scrollTop), Math.max(0, this.heights.physicalPx + EDGE - height));
        const top = theoreticalTop(physical, height, this.heights);
        const {first, count, offsetY} = this.rowsInView(top, this.rowCount);
        this.frame = {top, first, count, offsetY, scrollLeft: 0};
        const ahead = blocksAhead(this.rowsPerSecond, this.latencyMs, this.blockSize, MAX_BLOCKS_AHEAD);
        const pages = this.pagesFor(first, count, this.direction, ahead);
        // A jump is judged by the cards in view, because the blocks ahead of two jumps overlap.
        this.blocks.request(this.jumping(this.pagesFor(first, count, 0, 0)) ? [] : pages);
        if (this.pendingAnchor && this.pendingAnchor.pages === null) {
            this.pendingAnchor.pages = new Set(this.pagesFor(first, count, 0, 0));
        }
        if (this.recountPending && this.reloadPages === null) {
            this.reloadPages = new Set(this.pagesFor(first, count, 0, 0));
        }
        this.checkboxesShown = this.shell.closest("[data-row-checkboxes=\"0\"]:not([data-select-mode=\"1\"])") === null;
        this.canvas.toggleAttribute("data-checkboxes", this.checkboxesShown);
        this.frameNow = performance.now();
        this.nextMotionAt = Infinity;
        this.spinners = [];

        const from = Math.max(0, first - SPARE_LINES * this.perLine);
        const upto = Math.min(this.rowCount, first + count + SPARE_LINES * this.perLine);
        for (const [index, parts] of cards) {
            if (index < from || index >= upto) {
                cards.delete(index);
                this.retire(parts);
            }
        }
        // A strip that moved a long way starts again near the cards, so no offset grows past what
        // a transform holds exactly.
        const firstLine = Math.floor(from / this.perLine);
        const rebased = Math.abs(firstLine - Number(this.baseLine)) > 400;
        if (rebased) {
            this.baseLine = firstLine;
        }
        const relaid = this.relaid || rebased;
        this.relaid = false;
        let unfilled = 0;
        for (let index = from; index < upto; index++) {
            let parts = cards.get(index);
            const fresh = parts === undefined;
            if (parts === undefined) {
                parts = this.takeCard();
                cards.set(index, parts);
            }
            if (fresh || relaid) {
                const x = EDGE + (index % this.perLine) * (this.cardWidth + GAP);
                const y = (Math.floor(index / this.perLine) - Number(this.baseLine)) * this.rowHeight;
                parts.card.style.transform = `translate(${x}px, ${y}px)`;
            }
            const row = this.rowAt(index);
            unfilled += row === null ? 1 : 0;
            this.fillCard(parts, row, index >= first && index < first + count);
        }
        strip.style.transform = `translateY(${Number(this.baseLine) * this.rowHeight + EDGE - top}px)`;
        this.posters?.lookAhead(postersAhead((index) => this.rowAt(index), first, count, this.direction, this.rowCount));
        this.posters?.run();
        /** @type {any} */ (this.shell).gridUnfilled = count > 0 ? unfilled / Math.max(1, upto - from) : 0;
    }

    /**
     * How wide a part of a name draws, in the cards' own font.
     *
     * @param {string} text
     */
    nameWidthOf(text) {
        if (!this.nameContext) {
            /** @type {CanvasRenderingContext2D | null | undefined} */
            this.nameContext = document.createElement("canvas").getContext("2d");
            const parts = this.cards?.values().next().value;
            if (this.nameContext && parts) {
                const style = getComputedStyle(parts.name);
                this.nameContext.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
            }
        }
        return this.nameContext?.measureText(text).width ?? 0;
    }

    /** @returns {CardParts} a card no index has */
    takeCard() {
        const spare = /** @type {CardParts[]} */ (this.spare).pop();
        if (spare) {
            spare.card.hidden = false;
            return spare;
        }
        const parts = buildCard();
        this.strip().append(parts.card);
        return parts;
    }

    /**
     * Keeps a card for the next index that needs one. Its poster's request goes with it, and a
     * poster it showed stays in the page's memory for the card that shows its title next.
     *
     * @param {CardParts} parts
     */
    retire(parts) {
        this.posters?.forget(parts.image);
        parts.card.hidden = true;
        parts.rowKey = "";
        parts.row = null;
        parts.look = "";
        /** @type {CardParts[]} */ (this.spare).push(parts);
    }

    /**
     * Draws a card's title when it shows another, and its state when that changed.
     *
     * @param {CardParts} parts
     * @param {GridRow | null} row
     * @param {boolean} inView whether the card is on screen rather than beside it
     */
    fillCard(parts, row, inView) {
        if (row !== parts.row) {
            const sameTitle = row !== null && parts.rowKey === String(row.id);
            parts.row = row;
            parts.rowKey = row === null ? "" : String(row.id);
            parts.look = "";
            parts.card.toggleAttribute("data-placeholder", row === null);
            if (row === null) {
                this.posters?.forget(parts.image);
                parts.image.hidden = true;
                parts.initials.hidden = true;
                parts.name.textContent = "";
                parts.facts.textContent = "";
                parts.files.textContent = "";
                parts.badges.replaceChildren();
                parts.lane.hidden = true;
                return;
            }
            parts.card.toggleAttribute("data-square", isAlbum(row));
            parts.card.toggleAttribute("data-removed", row.attrs.removed === true);
            parts.frame.classList.toggle("media-panel-poster--square", isAlbum(row));
            parts.frame.classList.toggle("media-panel-poster--fill", !isAlbum(row));
            parts.nameWidth = 0;
            drawFacts(parts.facts, row);
            drawFiles(parts.files, row);
            if (!sameTitle || parts.image.dataset.poster !== String(row.attrs.poster || "")) {
                this.showPoster(parts, row);
            }
        }
        if (row === null) {
            return;
        }
        // Where a name breaks depends on how wide the card is.
        if (parts.nameWidth !== this.cardWidth) {
            parts.nameWidth = this.cardWidth;
            parts.name.textContent = breakName(String(row.attrs.label || ""), this.cardWidth - 2 * CARD_INSET, (text) => this.nameWidthOf(text));
        }
        if (inView) {
            this.posters?.want(parts.image);
        }
        const state = this.store.get(row.id);
        const check = this.store.checkState(row);
        const lane = laneOfTitle(this, String(row.id));
        const badge = state.badge || "";
        const look = [check, state.focused ? 1 : 0, state.hovered ? 1 : 0, state.dropTarget ? 1 : 0, lane?.state ?? "", lane?.icon ?? "", badge, row.attrs.disk_missing ? 1 : 0].join("\u0000");
        if (look === parts.look) {
            return;
        }
        parts.look = look;
        parts.card.toggleAttribute("data-selected", check === "checked");
        parts.card.toggleAttribute("data-partly", check === "indeterminate");
        parts.card.toggleAttribute("data-focused", state.focused === true);
        parts.card.toggleAttribute("data-hovered", state.hovered === true);
        parts.card.toggleAttribute("data-drop-target", state.dropTarget === true);
        parts.lane.hidden = lane === null;
        parts.lane.dataset.laneState = lane?.state ?? "";
        drawLaneIcon(parts.lane, lane?.icon ?? "");
        drawBadges(parts.badges, row, badge);
    }

    /**
     * Shows a title's poster at once when the page has shown it before, and otherwise its initials,
     * with the poster over them once the queue has loaded it. The row goes with the request, so a
     * poster whose address names no version is asked for again by a row the server sent later.
     *
     * @param {CardParts} parts
     * @param {GridRow} row
     */
    showPoster(parts, row) {
        this.posters?.forget(parts.image);
        const poster = String(row.attrs.poster || "");
        parts.image.dataset.poster = poster;
        parts.initials.textContent = String(row.attrs.initials || "");
        parts.initials.style.setProperty("--poster-hue", String(Number(row.attrs.hue) || 0));
        const remembered = poster !== "" && this.posters?.showRemembered(parts.image, poster, row) === true;
        parts.image.hidden = !remembered;
        parts.initials.hidden = remembered;
        if (poster !== "" && !remembered) {
            this.posters?.add(parts.image, poster, row.attrs.poster_held === true, () => {
                parts.image.hidden = false;
                parts.initials.hidden = true;
            }, row);
        }
    }
}

/**
 * The posters of the next screen in the direction the view scrolls, below it while it rests,
 * nearest first, that the server holds, so asking for them ahead never makes it ask a source. A
 * card whose row has not arrived yet is skipped.
 *
 * @param {(index: number) => GridRow | null} rowAt
 * @param {number} first the first card on screen
 * @param {number} count how many cards the screen holds
 * @param {number} direction below 0 while the view scrolls up
 * @param {number} total how many cards the list holds
 * @returns {string[]}
 */
export function postersAhead(rowAt, first, count, direction, total) {
    const indexes = [];
    if (direction < 0) {
        for (let index = first - 1; index >= Math.max(0, first - count); index--) {
            indexes.push(index);
        }
    } else {
        for (let index = first + count; index < Math.min(total, first + 2 * count); index++) {
            indexes.push(index);
        }
    }
    const urls = [];
    for (const index of indexes) {
        const row = rowAt(index);
        const url = row === null || row.attrs.poster_held !== true ? "" : String(row.attrs.poster || "");
        if (url !== "") {
            urls.push(url);
        }
    }
    return urls;
}

/** @param {GridRow} row */
function isAlbum(row) {
    return row.attrs.title_kind === "album";
}

/**
 * The line under a card's name: an album's artist, and the year.
 *
 * @param {GridRow} row
 */
export function factsOf(row) {
    const year = Number(row.attrs.year) || 0;
    return [String(row.attrs.artist || ""), year > 0 ? String(year) : ""].filter((part) => part !== "").join(", ");
}

/**
 * Draws the line under a card's name, whose year never shortens.
 *
 * @param {HTMLElement} element
 * @param {GridRow} row
 */
function drawFacts(element, row) {
    const artist = document.createElement("span");
    artist.className = "title-tile__artist";
    artist.textContent = String(row.attrs.artist || "");
    const year = document.createElement("span");
    year.className = "title-tile__year";
    const value = Number(row.attrs.year) || 0;
    year.textContent = value > 0 ? (artist.textContent === "" ? "" : ", ") + String(value) : "";
    element.replaceChildren(artist, year);
    // With neither, the count of files stands right below the name.
    element.hidden = element.textContent === "";
}

/** The least letters a name's broken word keeps on a line. */
const BREAK_LEAST = 4;

/** A place a line may break at, which draws nothing. */
const BREAK = "\u200b";

/**
 * A name with a place to break in each word wider than a line, so no line holds a letter or two
 * of one. A word breaks where its case or its kind of letter changes, as in "AldubIsForever", and
 * one with no such place breaks so that each part has a few letters.
 *
 * @param {string} name
 * @param {number} width the room of a line
 * @param {(text: string) => number} measure
 */
export function breakName(name, width, measure) {
    return name.split(/(\s+)/).map((word) => {
        if (word.length <= BREAK_LEAST || measure(word) <= width) {
            return word;
        }
        const pieces = word.split(/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{L})(?=\d)|(?<=[-_.,:;/&+|])(?=[^-_.,:;/&+|])/u);
        /** @type {string[]} */
        const parts = [];
        for (const piece of pieces) {
            const last = parts.length - 1;
            // A piece too short to stand alone goes with the one before it.
            if (last >= 0 && ([...piece].length < BREAK_LEAST || [...parts[last]].length < BREAK_LEAST) && measure(parts[last] + piece) <= width) {
                parts[last] += piece;
            } else {
                parts.push(piece);
            }
        }
        return parts.map((part) => breakPart(part, width, measure)).join(BREAK);
    }).join("");
}

/**
 * @param {string} part
 * @param {number} width
 * @param {(text: string) => number} measure
 */
function breakPart(part, width, measure) {
    const letters = [...part];
    let out = "";
    while (letters.length > BREAK_LEAST && measure(letters.join("")) > width) {
        let fit = 1;
        while (fit < letters.length && measure(letters.slice(0, fit + 1).join("")) <= width) {
            fit++;
        }
        const take = Math.max(1, Math.min(fit, letters.length - BREAK_LEAST));
        out += letters.splice(0, take).join("") + BREAK;
    }
    return out + letters.join("");
}

/**
 * How many of a title's files match, and how many it has, with how many of them a run found
 * removed.
 *
 * @param {GridRow} row
 */
export function filesOf(row) {
    const files = Number(row.attrs.file_count) || 0;
    const matches = Number(row.attrs.match_count) || 0;
    const all = countText(files, "file", "files");
    return (matches < files ? `${formatCount(matches)} of ${all}` : all) + removedOf(row);
}

/**
 * The words a card adds for the files a run found removed, or nothing.
 *
 * @param {GridRow} row
 */
function removedOf(row) {
    const removed = Number(row.attrs.removed_count) || 0;
    return removed > 0 ? `, ${formatCount(removed)} removed` : "";
}

/**
 * @param {HTMLElement} element
 * @param {GridRow} row
 */
function drawFiles(element, row) {
    const files = Number(row.attrs.file_count) || 0;
    const matches = Number(row.attrs.match_count) || 0;
    if (matches >= files) {
        element.textContent = filesOf(row);
        return;
    }
    const count = document.createElement("b");
    count.textContent = formatCount(matches);
    element.replaceChildren(count, ` of ${countText(files, "file", "files")}${removedOf(row)}`);
}

/**
 * The chip of a run with a result shows its task's icon, as a row's does.
 *
 * @param {HTMLElement} element
 * @param {string} icon
 */
function drawLaneIcon(element, icon) {
    element.toggleAttribute("data-task-icon", icon !== "");
    element.replaceChildren();
    if (icon !== "") {
        const glyph = document.createElement("i");
        glyph.className = "fa-solid " + icon;
        element.append(glyph);
    }
}

/**
 * The badges at the poster's foot: the part of its folder that tells a title from another one with
 * its ids, a folder missing from disk, and a run's total.
 *
 * @param {HTMLElement} element
 * @param {GridRow} row
 * @param {string} badge the run's total, as app/folder-task-totals writes it
 */
function drawBadges(element, row, badge) {
    element.innerHTML = badge;
    // A card is too narrow for a task's name and its count, so the name shortens and the count does not.
    const total = element.querySelector("[data-folder-task-total]");
    if (total instanceof HTMLElement && total.dataset.count) {
        const label = document.createElement("span");
        label.className = "title-tile__task";
        label.textContent = total.dataset.label || "";
        const count = document.createElement("span");
        count.className = "title-tile__count";
        count.textContent = total.dataset.count;
        const icon = total.querySelector("i");
        total.replaceChildren(...(icon ? [icon] : []), label, count);
        total.classList.add("title-tile__total");
    }
    if (row.attrs.disk_missing === true) {
        const missing = document.createElement("span");
        missing.className = badgeClass({tone: "danger", small: true});
        missing.textContent = "Missing";
        element.prepend(missing);
    }
    const differs = String(row.attrs.folder_part || "");
    if (differs === "") {
        return;
    }
    const folder = document.createElement("span");
    folder.className = badgeClass({tone: "overlay", small: true}) + " title-tile__folder";
    // The part is a piece of a path, so each of its folder names is isolated between separators
    // that read from left to right, and a right-to-left name keeps a number after it on its side.
    folder.innerHTML = pathHtml(differs);
    element.prepend(folder);
}

/** @returns {CardParts} */
function buildCard() {
    const part = (/** @type {string} */ tag, /** @type {string} */ className) => {
        const element = document.createElement(tag);
        element.className = className;
        return element;
    };
    const card = part("div", "title-tile");
    const frame = part("div", "media-panel-poster media-panel-poster--fill");
    const initials = part("span", "media-panel-poster__initials media-panel-poster__initials--large");
    const image = /** @type {HTMLImageElement} */ (document.createElement("img"));
    image.alt = "";
    image.decoding = "async";
    const check = part("span", "title-tile__check");
    const lane = part("span", "title-tile__lane");
    lane.hidden = true;
    const badges = part("span", "title-tile__badges");
    frame.append(initials, image);
    const holder = part("div", "title-tile__frame");
    holder.append(frame, check, lane, badges);
    const name = part("div", "title-tile__name");
    const facts = part("div", "title-tile__line title-tile__line--facts");
    const files = part("div", "title-tile__line");
    card.append(holder, name, facts, files);
    return {card, frame, image, initials, check, lane, badges, name, facts, files, rowKey: "", row: null, look: "", nameWidth: 0};
}

/** Lets app/media-grid build the Posters view's grid. */
export function installPostersGrid() {
    setMediaGridBuilder("posters", (shell) => new PostersGrid(shell));
}
