/**
 * The media grid: the media table's body drawn on one canvas.
 *
 * The shell stays the scroll container and the header stays the table's DOM `<thead>`, so
 * scrolling, sorting, resizing and the column menus behave as they do. Below the header a
 * body box gives the scrollbars their range, and one canvas inside it, sticky at the top
 * left, draws the rows the scroll position shows. No row is in the page, so the page's size
 * does not grow with the row count. docs/VIRTUAL_SCROLL.md covers the scroll space and the
 * blocks.
 *
 * The rows come from GET /ui/media/rows a block at a time (app/grid-blocks), their state
 * from the row store (app/grid-store), their cells from the cell compiler (app/grid-cells)
 * with metrics from probe cells (app/grid-probe). One requestAnimationFrame callback draws,
 * asked for by invalidate() whatever changed.
 *
 * A collapsed folder hides its files, so the grid shows fewer rows than the server pages.
 * Every index of the surface is a shown row's, and app/grid-rowmap maps it to the server's
 * index, which picks its page.
 */

import {escapeHtml, VIRTUAL_SCROLL_MAX_CONTENT_PX} from "app/core";
import {collectFilterParams} from "app/presets";
import {openDetailForFile} from "app/detail-panel";
import {navigateToFolderPath} from "app/tree-view";
import {applyTempFilterFromUrl} from "app/temp-filter";
import {requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {setFooterCountFailed, setFooterFileTotal, setFooterMatchTotal} from "app/table-footer-count";
import {focusRowKey, getFocusedKey, onFocusKeyChange} from "app/row-focus";
import {
    blocksAhead,
    blocksFor,
    columnAt,
    columnScreenX,
    naturalColumnLefts,
    gridHeights,
    physicalTop,
    rowAt,
    scrollTopToShow,
    theoreticalTop,
    visibleColumns,
    visibleRows,
} from "app/grid-geometry";
import {iconColorCss, layoutCell, parseCell, plainTextRuns, textState} from "app/grid-cells";
import {LINED_ROOM, drawShape, isOwnWidthBar} from "app/grid-shapes";
import {GridBlocks} from "app/grid-blocks";
import {GridStore} from "app/grid-store";
import {GridProbe} from "app/grid-probe";
import {GridRowMap} from "app/grid-rowmap";

/**
 * The key prefix of the hidden run a pending removal holds. No folder path starts with it, so
 * the runs of collapsed folders and of pending rows never share a key.
 */
const PENDING_KEY = "\u0000pending:";

/** How many rows the block cache keeps before it evicts the farthest blocks. */
const ROWS_KEPT = 4000;

/** How long the pointer rests after a scroll before the row under it shows its hover. */
const HOVER_REST_MS = 120;

/**
 * How long a scroll that jumps past every page the last frame needed must rest before the grid
 * fetches where it landed. A drag of the scrollbar jumps on every frame.
 */
const JUMP_REST_MS = 100;

/** How long a column that was just added keeps its tint, and how long the tint then fades. */
const COLUMN_FLASH_HOLD_MS = 400;
const COLUMN_FLASH_FADE_MS = 800;

/**
 * The probe contexts a folder row's cell draws in: expanded or collapsed, then each lifted by
 * a hover or a selection. app/grid-probe builds one probe row for each.
 */
const FOLDER_CONTEXTS = ["folder", "folder-collapsed", "folder-lift", "folder-collapsed-lift"];

/**
 * The classes a probe row takes on for a row's own look, which a context names after a "+": a
 * tree view placeholder's italics and a root folder's own icon and indent.
 */
const PROBE_ROW_CLASS = Object.freeze({
    placeholder: "row-placeholder",
    libraryRoot: "folder-row--library-root",
    pathJumpRoot: "folder-row--path-jump-root",
});

/**
 * A list grid's one page: every row of the list is on page 1, so the index math of the paged
 * grid holds for it unchanged.
 */
const LIST_PAGE_SIZE = 2 ** 30;

/** The contexts a folder row's shared values draw in: as they stand, and lifted as its name is. */
const FOLDER_VALUE_CONTEXTS = ["folder-value", "folder-value-lift"];

/** The least room a folder's name takes before the columns that show what its files share. */
export const FOLDER_NAME_MIN = 260;

/**
 * A folder's name in less room: without its first folders, and with the end of its own name cut
 * where that alone is too long.
 *
 * @param {string} html the folder cell's, whose name holds a crumb for each folder
 * @param {(html: string) => boolean} fits
 * @returns {string}
 */
export function fittedFolderName(html, fits) {
    const template = document.createElement("template");
    template.innerHTML = html;
    const name = template.content.querySelector(".folder-name");
    const crumbs = name ? [...name.children] : [];
    if (!name || crumbs.length === 0) {
        return html;
    }
    const separator = crumbs.find((crumb) => crumb.classList.contains("path-sep"));
    const cut = document.createElement("span");
    cut.className = "path-crumb path-sep";
    cut.textContent = "…" + (separator?.textContent || "/");
    for (let index = 0; index < crumbs.length - 1; index++) {
        crumbs[index].remove();
        if (crumbs[index + 1].classList.contains("path-sep")) {
            continue;
        }
        name.prepend(cut);
        if (fits(template.innerHTML)) {
            return template.innerHTML;
        }
    }
    const last = crumbs[crumbs.length - 1];
    const text = Array.from(last.textContent || "");
    let low = 1;
    let high = text.length;
    while (low < high) {
        const middle = Math.ceil((low + high) / 2);
        last.textContent = text.slice(0, middle).join("").trimEnd() + "…";
        if (fits(template.innerHTML)) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }
    last.textContent = text.slice(0, low).join("").trimEnd() + "…";
    return template.innerHTML;
}

/** The depth a probe context measures at: a folder row's own, and a file row's under it. */
const FOLDER_DEPTH = 1;
const FILE_DEPTH = 2;

/** How far a tree guide line's tick reaches toward the row it leads into, in CSS pixels. */
const GUIDE_TICK = 8;

/** The most blocks the grid asks for ahead of the visible rows, on a fling. */
const MAX_BLOCKS_AHEAD = 6;

/** How many compiled cells to keep. A cell repeats often, so most frames compile nothing. */
const LAYOUTS_KEPT = 20000;

/** How many frames' script times the grid keeps for the scroll benchmark. */
const FRAME_WORK_KEPT = 4096;

/** How long the grid stays undrawn before it tells its settle handlers. */
const SETTLE_MS = 150;

/**
 * The most blocks a reload asks for in search of the row that keeps its place, when rows above it
 * left the table and nothing else says where the row is now.
 */
const ANCHOR_PAGES_MAX = 10;

/** The most rows after the screen, and before it, that can take the place of a screen of rows that went. */
const ANCHOR_ROWS_AROUND = 400;

/** How long a block request may take before it is given up and asked for again later. */
const BLOCK_TIMEOUT_MS = 45000;

/** Where a row's checkbox starts in the select column, and its size, as the table draws it. */
const CHECKBOX_LEFT = 10;
const CHECKBOX_SIZE = 14;

const log = createLogger("media-grid", "The media table's canvas grid: block fetches and cell compiling");

/** @type {MediaGrid | null} */
let current = null;

/** @type {Set<(grid: MediaGrid) => void>} */
const creators = new Set();

/**
 * What builds the grid of a view that is not drawn as rows, by the view's name.
 *
 * @type {Map<string, (shell: HTMLElement) => MediaGrid>}
 */
const builders = new Map();

/**
 * Names what builds the grid of a view, for the Posters view, whose module builds on this one.
 *
 * @param {string} view
 * @param {(shell: HTMLElement) => MediaGrid} build
 */
export function setMediaGridBuilder(view, build) {
    builders.set(view, build);
}

/** The spare time a timer stands in for, where there is no `requestIdleCallback`. */
const IDLE_FALLBACK_MS = 8;

/**
 * Runs `work` when the browser is idle, with a deadline it can check.
 *
 * WebKitGTK, the Linux desktop window's engine, has no `requestIdleCallback`, as Safari has
 * none. A call to it there threw in the grid's constructor, so the table kept its loading
 * overlay and its rows took no right-click. A timer stands in, with a frame's spare time.
 *
 * @param {(deadline: IdleDeadline) => void} work
 */
function whenIdle(work) {
    if (typeof window.requestIdleCallback === "function") {
        window.requestIdleCallback(work, {timeout: 1000});
        return;
    }
    window.setTimeout(() => {
        const end = performance.now() + IDLE_FALLBACK_MS;
        work(/** @type {IdleDeadline} */ ({didTimeout: false, timeRemaining: () => Math.max(0, end - performance.now())}));
    }, 1);
}

/**
 * Hands every grid the page builds from now on to a feature, which binds itself to it. The
 * grid's `signal` aborts when the grid goes, and handlers added with on() and onRows() go
 * with it.
 *
 * @param {(grid: MediaGrid) => void} bind
 * @returns {() => void} a function that stops handing grids over
 */
export function onMediaGrid(bind) {
    creators.add(bind);
    return () => {
        creators.delete(bind);
    };
}

/**
 * The key app/row-focus names a grid row by: its file id, or `path:` and its folder path.
 *
 * @param {GridRow} row
 */
export function rowFocusKey(row) {
    return row.kind === "folder" ? "path:" + String(row.id) : String(row.id);
}

/**
 * A row as it draws under a pending new name, edited the way the table edits its row: a file
 * row's name cell takes the name in its first span, else as its whole text, and its path ends
 * with it; a folder row's name takes it as its whole text.
 *
 * @param {GridRow} row
 * @param {string} name
 * @param {number | undefined} nameCell the index of the file name column's cell, if shown
 * @returns {GridRow}
 */
export function renamedRow(row, name, nameCell) {
    const edit = (/** @type {string} */ html, /** @type {string} */ selector) => {
        const template = document.createElement("template");
        template.innerHTML = html;
        const target = template.content.querySelector(selector);
        if (target) {
            target.textContent = name;
        } else {
            template.content.replaceChildren(document.createTextNode(name));
        }
        return template.innerHTML;
    };
    const cells = [...row.cells];
    if (row.kind === "folder") {
        cells[0] = edit(cells[0] || "", ".folder-name");
        return {...row, cells, attrs: {...row.attrs, label: name}};
    }
    if (nameCell !== undefined && nameCell < cells.length) {
        cells[nameCell] = edit(cells[nameCell], "span");
    }
    const path = String(row.attrs.file_path || "");
    const cut = Math.max(path.lastIndexOf("/"), path.lastIndexOf("\\"));
    return {...row, cells, attrs: {...row.attrs, filename: name, file_path: cut >= 0 ? path.slice(0, cut + 1) + name : path}};
}

/**
 * The part of a probe context that names a tree row's depth, when it is not the depth the
 * context measures at already. app/grid-probe builds a probe row at that depth.
 *
 * @param {GridRow} row
 * @param {number} measuredAt
 */
function depthSuffix(row, measuredAt) {
    const depth = Number(row.attrs.depth) || 0;
    return depth > 0 && depth !== measuredAt ? "@" + depth : "";
}

/**
 * Builds the grid for the table the page shows, replacing the one before it. Returns null
 * when the table is not a canvas grid, which the tree view is not.
 *
 * @returns {MediaGrid | null}
 */
export function initMediaGrid() {
    current?.destroy();
    current = null;
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell[data-grid=\"canvas\"]");
    if (!(shell instanceof HTMLElement)) {
        return null;
    }
    const build = shell.dataset.view === "posters" ? builders.get("posters") : undefined;
    current = build ? build(shell) : new MediaGrid(shell);
    for (const bind of creators) {
        bind(current);
    }
    return current;
}

/** The grid the page shows, or null. */
export function getMediaGrid() {
    return current;
}

/**
 * CSS's default `ease` timing, close enough for a flash and a label: slow at both ends.
 *
 * @param {number} share from 0 to 1
 */
export function ease(share) {
    const t = Math.min(1, Math.max(0, share));
    return t * t * (3 - 2 * t);
}

/**
 * A color part way from one computed color to another, as a background animation passes
 * through. A color it cannot read gives the second color.
 *
 * @param {string} from such as "rgb(0, 128, 128)"
 * @param {string} to
 * @param {number} share from 0, all `from`, to 1, all `to`
 */
export function mixColors(from, to, share) {
    const a = channels(from);
    const b = channels(to);
    if (a === null || b === null) {
        return to;
    }
    const mix = a.map((value, index) => value + (b[index] - value) * share);
    return `rgba(${Math.round(mix[0])}, ${Math.round(mix[1])}, ${Math.round(mix[2])}, ${mix[3].toFixed(3)})`;
}

/**
 * @param {string} color a computed `rgb()` or `rgba()` color
 * @returns {number[] | null} red, green, blue and alpha
 */
function channels(color) {
    const match = /^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,/]\s*([\d.]+))?\s*\)$/.exec(color || "");
    if (!match) {
        return null;
    }
    return [Number(match[1]), Number(match[2]), Number(match[3]), match[4] === undefined ? 1 : Number(match[4])];
}

/**
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 * @typedef {import("app/grid-blocks").GridBlock} GridBlock
 * @typedef {import("app/grid-geometry").GridColumn} GridColumn
 * @typedef {import("app/grid-cells").CellOp} CellOp
 * @typedef {{ops: CellOp[], width: number, clip: boolean}} CellLayout
 * @typedef {ReturnType<import("app/grid-probe").GridProbe["lane"]>} GridLane
 */

/**
 * Whether a cell's content runs past the room its column gives it, so its drawing is cut, as
 * `text-overflow: ellipsis` cuts a table cell. Text is cut where drawText() cuts it, and any
 * other op that passes the right edge is clipped or left out.
 *
 * @param {CellOp[]} ops a compiled cell's ops
 * @param {number} room the cell's width less its padding
 */
export function layoutCut(ops, room) {
    return ops.some((op) => {
        if (op.t === "link" || op.t === "tip" || ownWidthBar(op)) {
            return false;
        }
        const width = op.w || 0;
        return op.t === "text" ? width > Math.floor(room - op.x) : op.x + width > room + 0.5;
    });
}

/**
 * Whether an op is Under Number or Above Number, which drawShape() draws shorter in a cell
 * narrower than the bar rather than cut.
 *
 * @param {CellOp} op
 */
const ownWidthBar = (op) => op.t === "shape" && isOwnWidthBar(/** @type {{kind: string}} */ (op));

/**
 * The ops a cell's ellipsis can fall on: a text, which it cuts, and a flag, an icon, or a mask,
 * whose place it takes, as an image's in a table cell. A box, a shape, a link, or a tip is not
 * cut by it.
 */
const ELLIPSIS_TAKES = new Set(["text", "img", "glyph", "mask"]);

/**
 * The least room a compiled cell needs for layoutCut() to cut nothing, so a column that gives
 * it this room plus the cell's padding shows it whole. Under Number and Above Number under a
 * number need only the number's width, because the bar is drawn as wide as the room left, and
 * they keep a little room after the bar, so a column fitted to them does not end at the bar. A
 * bar with no number needs its own width and that room.
 *
 * @param {CellOp[]} ops a compiled cell's ops
 */
export function layoutFitRoom(ops) {
    let room = 0;
    for (const op of ops) {
        if (op.t === "link" || op.t === "tip") {
            continue;
        }
        const width = op.w || 0;
        if (ownWidthBar(op)) {
            const fit = op.fit;
            room = Math.max(room, fit === undefined ? op.x + width - 0.5 + LINED_ROOM : op.x + Math.min(width, Math.ceil(fit)) + LINED_ROOM);
            continue;
        }
        room = Math.max(room, op.t === "text" ? op.x + Math.ceil(width) : op.x + width - 0.5);
    }
    return room;
}

/**
 * @typedef {object} GridEvent
 * @property {string} type click, dblclick or contextmenu
 * @property {number} index the row's index in the table
 * @property {GridRow} row
 * @property {string | null} columnKey
 * @property {{href?: string, path?: string, toggle?: boolean} | null} act what the part under the pointer acts on
 * @property {"checkbox" | "lane" | null} part in the select column, whether the pointer is on
 *     the checkbox or on the status lane right of it, which is the whole cell while no
 *     checkbox is drawn
 * @property {PointerEvent | MouseEvent} event
 * @property {boolean} defaultPrevented
 * @property {() => void} preventDefault
 */

/**
 * An element of a cell that carries hover text, where it draws on the canvas.
 *
 * @typedef {object} GridTip
 * @property {string} [title] text the browser shows at the pointer, as a `title` shows
 * @property {string} [tooltip] text app/tooltip shows beside the element, as a `data-tooltip` shows
 * @property {number} left the element's left on the canvas, in CSS pixels
 * @property {number} width
 * @property {number} height the element's height, centered on its row as a cell centers its line
 */

/**
 * What the resting pointer is over, which onHover() handlers get each time it changes.
 *
 * @typedef {object} GridHover
 * @property {number} index the row's index in the table
 * @property {GridRow} row
 * @property {string | null} columnKey
 * @property {{href?: string, path?: string, toggle?: boolean} | null} act
 * @property {"checkbox" | "lane" | null} part as a GridEvent's part
 * @property {GridTip | null} tip the innermost element under the pointer that carries hover text
 */

export class MediaGrid {
    /** @param {HTMLElement} shell */
    constructor(shell) {
        this.shell = shell;
        this.table = /** @type {HTMLTableElement} */ (shell.querySelector("table.media-table"));
        this.body = /** @type {HTMLElement} */ (shell.querySelector(".media-grid-body"));
        this.canvas = /** @type {HTMLCanvasElement} */ (shell.querySelector(".media-grid-canvas"));
        this.ctx = this.surface();
        this.controller = new AbortController();
        this.rowHeight = Math.max(1, Number(shell.dataset.rowHeight) || 36);
        /** How many rows stand side by side in one line, which only the Posters view's cards do. */
        this.perLine = 1;

        /** @type {GridBlock | null} */
        let first = null;
        try {
            first = JSON.parse(shell.querySelector(".media-grid-block")?.textContent || "null");
        } catch {
            first = null;
        }
        /** The rows the server pages, a collapsed folder's files among them. */
        this.totalRows = Math.max(0, Number(first?.total_rows) || 0);
        /** The collapsed folders' hidden files, and the map from shown rows to server rows. */
        this.rowMap = new GridRowMap();
        /** The rows the grid shows: the server's less the hidden ones. */
        this.rowCount = this.totalRows;
        /**
         * The pending change of each row that has one, by row key, mirroring the row store's
         * `pending`, so a frame and a block's arrival ask nothing of the store while none is.
         *
         * @type {Map<string, {remove?: boolean, name?: string}>}
         */
        this.pending = new Map();
        /**
         * The row each held row draws as under a pending new name, with that name.
         *
         * @type {WeakMap<GridRow, {name: string, row: GridRow}>}
         */
        this.pendingViews = new WeakMap();
        /**
         * Whether the rows come from a list the page holds, as the tree view's do, rather than
         * from the server's pages. A list grid fetches nothing; setRows() replaces its rows.
         */
        this.listMode = first?.source === "list";
        /**
         * What a list's first block names for whoever holds the list, such as the library and
         * column preset a tree view's children request names.
         *
         * @type {Record<string, any> | null}
         */
        this.listContext = this.listMode && first?.tree && typeof first.tree === "object" ? first.tree : null;
        this.blockSize = this.listMode
            ? LIST_PAGE_SIZE
            : Math.max(1, Number(first?.per_page) || first?.rows?.length || 100);
        /** @type {Map<string, number>} */
        this.cellIndex = new Map((first?.column_keys || []).map((key, index) => [key, index]));
        this.params = collectFilterParams();

        /** @type {Map<string, Set<(event: GridEvent) => void>>} */
        this.handlers = new Map();
        /** @type {Set<(rows: GridRow[]) => void>} */
        this.rowHandlers = new Set();
        /** @type {Set<(row: GridRow) => void>} */
        this.replaceHandlers = new Set();
        /** @type {Set<(rows: GridRow[]) => void>} */
        this.folderValueHandlers = new Set();
        /** @type {Set<() => void>} */
        this.settleHandlers = new Set();
        /** @type {Set<(hover: GridHover | null) => void>} */
        this.hoverHandlers = new Set();
        /** @type {Set<(ids: string[] | null, folders: string[]) => void>} */
        this.listRefreshHandlers = new Set();
        /**
         * The server index of each held row by id, built from the held blocks when a lookup
         * finds them changed, and the blocks' version it was built from.
         *
         * @type {Map<string, number> | null}
         */
        this.idIndex = null;
        this.idIndexVersion = -1;
        /** What the last hover handed to the handlers named, or "" for nothing. */
        this.hoverKey = "";
        this.settleTimer = 0;
        this.store = new GridStore(() => this.invalidate());
        this.blocks = new GridBlocks({
            blockSize: this.blockSize,
            maxRows: ROWS_KEPT,
            fetchBlock: (page, signal) => this.fetchBlock(page, signal),
            onArrive: (block, page) => this.onArrive(block, page),
            onFail: (page, error) => {
                log.warning("Grid rows page " + page + " failed, and is asked for again after a wait.", error);
                if (this.recountPending) {
                    setFooterCountFailed();
                }
            },
            onRetry: () => {
                if (!this.destroyed) {
                    this.invalidate();
                }
            },
        });
        if (first) {
            this.blocks.put(this.listMode ? 1 : Math.max(1, Number(first.page) || 1), first.rows || []);
        }
        /** Whether the first block is a Folder view page shown before its view was counted. */
        const uncounted = first?.counted === false && !this.listMode;
        if (uncounted) {
            // Its rows are asked for again with no total, which counts the view. They stay
            // drawn until they arrive, and the count sizes the scroll and fills in the footer.
            this.blocks.refresh();
        }
        if (this.listMode) {
            this.totalRows = (first?.rows || []).length;
            this.rowCount = this.totalRows;
        }
        this.probe = new GridProbe(shell, this.table.className);

        /** @type {Map<string, CellLayout>} */
        this.layouts = new Map();
        /**
         * Each held row's compiled cells by column, so a frame finds a cell's layout without
         * building a key from its HTML.
         *
         * @type {WeakMap<GridRow, Array<CellLayout | undefined> & {badge?: string}>}
         */
        this.rowLayouts = new WeakMap();
        /** @type {Map<string, number>} */
        this.widths = new Map();
        /** @type {Map<string, {ascent: number, descent: number}>} */
        this.fontMetrics = new Map();
        /** @type {Map<string, HTMLImageElement>} */
        this.images = new Map();
        /** @type {Map<string, HTMLCanvasElement | null>} */
        this.masks = new Map();
        /** @type {Record<string, any>} */
        this.colors = {};

        /** @type {GridColumn[]} */
        this.columns = [];
        this.heights = gridHeights(0, this.rowHeight, VIRTUAL_SCROLL_MAX_CONTENT_PX);
        this.dpr = 1;
        this.viewWidth = 0;
        this.canvasHeight = 0;
        this.bodyWidth = 0;
        /**
         * What the files of each folder share, by folder path and column key, which
         * app/folder-values fills. Null where folder rows show none.
         *
         * @type {Map<string, Record<string, string>> | null}
         */
        this.folderValues = null;
        /**
         * The word a column shows on every folder row in place of what its files share, as
         * File Type shows Folder, by column key, from the header's `data-folder-word`.
         *
         * @type {Map<string, string>}
         */
        this.folderWords = new Map();
        this.rafId = 0;
        /** Script time a frame, in milliseconds, which the scroll benchmark reads. */
        this.frameWork = /** @type {number[]} */ ([]);
        /** @type {any} */ (shell).gridFrameWork = this.frameWork;
        this.pendingWorkMs = 0;
        this.lastScrollTop = shell.scrollTop;
        this.direction = 0;
        this.lastScrollAt = 0;
        /** Rows a second the scroll moves through, smoothed, and how long a block takes. */
        this.rowsPerSecond = 0;
        this.latencyMs = 300;
        this.hoverTimer = 0;
        /** The pages the last frame needed, and the timer that draws again once a jump rests. */
        this.framePages = /** @type {number[]} */ ([]);
        this.jumpedLastFrame = false;
        this.jumpTimer = 0;
        /** @type {{x: number, y: number} | null} */
        this.pointer = null;
        /** @type {{top: number, first: number, count: number, offsetY: number, scrollLeft: number}} */
        this.frame = {top: 0, first: 0, count: 0, offsetY: 0, scrollLeft: 0};
        this.headHeight = 0;
        this.ctxFont = "";
        /** Whether this frame draws the row checkboxes, read once a frame. */
        this.checkboxesShown = true;
        /** Whether the next frame draws every row, rather than only the turning lane chips. */
        this.fullPending = true;
        /**
         * The lane chips and the spinning icons that turn, as the last full frame placed them,
         * which a frame that only turns them draws again.
         *
         * @type {Array<{id: string, lane: GridLane, left: number, mid: number, background: string, glyph?: undefined} | {glyph: CellOp, left: number, mid: number, background: string}>}
         */
        this.spinners = [];
        /** The background of the row a frame is drawing, which a spinning icon is cleared to. */
        this.rowFill = "#000";
        /** The timer that wakes the grid when a lane label or a flash moves to its next step. */
        this.wakeTimer = 0;
        /** When the last full frame's moving states next need a full frame, or Infinity. */
        this.nextMotionAt = Infinity;
        /**
         * The column that was just added and when it began to flash, or null.
         *
         * @type {{key: string, at: number} | null}
         */
        this.columnFlash = null;
        /** The time the frame being drawn reads its motion from. */
        this.frameNow = 0;
        /** Colors as `rgba()`, by the form they computed to. @type {Map<string, string>} */
        this.rgbaColors = new Map();
        /** @type {CanvasRenderingContext2D | null} */
        this.colorPixel = null;
        /** @type {string | null} */
        this.hoveredId = null;
        /**
         * The path crumb under the pointer and the row it is on, painted as the table's crumb
         * hover was. @type {{id: string, op: CellOp} | null}
         */
        this.hoveredLink = null;
        /** @type {string | null} */
        this.focusedId = null;
        /**
         * The row a reload keeps in place, its distance from the canvas top, and the pages the
         * first frame after the reload asked for. Once those pages are in without it, it is
         * given up. In Folder view every row in view is held, and the place most of them moved to
         * is kept, because a changed file moves its whole folder in the folders' order.
         *
         * After rows left the table the rows are `inOrder`, so the first of them that stayed
         * keeps its place.
         *
         * @type {{rows: {id: number | string, offset: number}[], pages: Set<number> | null, inOrder?: boolean} | null}
         */
        this.pendingAnchor = null;
        /** Counts the reloads after rows left the table, so a newer one takes over from an older. */
        this.removalSeq = 0;
        /** Whether the next blocks count the rows again rather than carrying the held total. */
        this.recountPending = uncounted;
        /**
         * The pages the first frame after a reload asked for. A reload that finds the row
         * count changed keeps a collapsed folder only where one of these pages finds it again.
         *
         * @type {Set<number> | null}
         */
        this.reloadPages = null;
        this.destroyed = false;
        /** @type {ResizeObserver | null} */
        this.resizeObserver = null;
        /** @type {MutationObserver | null} */
        this.themeObserver = null;
        /** @type {MutationObserver | null} */
        this.flagObserver = null;
        /** Whether Tree view draws a line from each open folder past its last row. */
        this.guideLines = false;
        /** Where each tree depth's guide line runs, from a folder cell's left edge. @type {Map<number, number>} */
        this.guideOffsets = new Map();

        this.bind();
        this.unfocus = onFocusKeyChange((key) => this.applyFocusKey(key));
        this.applyFocusKey(getFocusedKey());
        this.readColumns();
        this.resize();
        this.readColors();
        this.invalidate();
        if (first) {
            this.precompile(first.rows || []);
        }
        void document.fonts?.ready?.then(() => this.restyle());
    }

    // --- The surface the feature modules use -------------------------------------------

    /**
     * @param {string} type
     * @param {(event: GridEvent) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    on(type, handler) {
        let set = this.handlers.get(type);
        if (!set) {
            set = new Set();
            this.handlers.set(type, set);
        }
        set.add(handler);
        return () => set?.delete(handler);
    }

    /**
     * Calls a handler with the rows of each block that arrives from now on. The rows held
     * already are in heldRows().
     *
     * @param {(rows: GridRow[]) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onRows(handler) {
        this.rowHandlers.add(handler);
        return () => {
            this.rowHandlers.delete(handler);
        };
    }

    /**
     * Calls a handler with each row replaceRow() puts in place, before the grid holds or draws
     * it, so a module that marks rows or keeps its own copy of them stays in step.
     *
     * @param {(row: GridRow) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onReplace(handler) {
        this.replaceHandlers.add(handler);
        return () => {
            this.replaceHandlers.delete(handler);
        };
    }

    /**
     * Calls a handler with the folder rows of Folder view whose values have just arrived, so the
     * table can widen a fitted column to a folder's value, such as a size wider than its files'.
     *
     * @param {(rows: GridRow[]) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onFolderValues(handler) {
        this.folderValueHandlers.add(handler);
        return () => {
            this.folderValueHandlers.delete(handler);
        };
    }

    /**
     * Draws the folder rows whose values the folder values module has just stored in
     * folderValues, and hands them to the handlers of onFolderValues().
     *
     * @param {GridRow[]} rows
     */
    folderValuesChanged(rows) {
        if (this.destroyed) {
            return;
        }
        this.invalidate();
        for (const handler of this.folderValueHandlers) {
            handler(rows);
        }
    }

    /**
     * Calls a handler once the grid has drawn nothing for a moment, after a scroll, a block
     * or a state change, for work that must not run every frame.
     *
     * @param {() => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onSettle(handler) {
        this.settleHandlers.add(handler);
        return () => {
            this.settleHandlers.delete(handler);
        };
    }

    /**
     * Calls a handler each time what the resting pointer is over changes: its row, its
     * column, the part of the select column, or the element with hover text under it. The
     * handler gets null once the pointer leaves the rows, and while the table scrolls,
     * because hover waits for the pointer to rest.
     *
     * @param {(hover: GridHover | null) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onHover(handler) {
        this.hoverHandlers.add(handler);
        return () => {
            this.hoverHandlers.delete(handler);
        };
    }

    /**
     * Calls a handler when a list grid's rows changed on the server, which only the list's
     * holder can fetch again: with the ids of the rows refreshRows() names, or null for a
     * reload, and the folders files left or came to. A paged grid fetches its own blocks and
     * calls no handler.
     *
     * @param {(ids: string[] | null, folders: string[]) => void} handler
     * @returns {() => void} a function that removes the handler
     */
    onListRefresh(handler) {
        this.listRefreshHandlers.add(handler);
        return () => {
            this.listRefreshHandlers.delete(handler);
        };
    }

    /**
     * Tells the list's holder that rows changed on the server, and which folders files left or
     * came to, whose own rows may go or come with them.
     *
     * @param {string[] | null} ids
     * @param {string[]} [folders]
     */
    refreshList(ids, folders = []) {
        for (const handler of this.listRefreshHandlers) {
            handler(ids, folders);
        }
    }

    /** The data columns' keys, in the order they draw. */
    columnKeys() {
        return this.columns.filter((column) => column.key !== "__select").map((column) => column.key);
    }

    /** The data columns' header labels, in the order they draw. */
    columnHeaders() {
        const cells = this.table.tHead?.rows[0]?.cells;
        return (cells ? Array.from(cells) : [])
            .filter((cell) => (cell.dataset.columnKey || "") !== "")
            .map((cell) => (cell.querySelector(".media-table-header-label")?.textContent || cell.textContent || "").replace(/\s+/g, " ").trim());
    }

    /**
     * A row's cell HTML for a column. A folder row's one cell stands for every column.
     *
     * @param {GridRow} row
     * @param {string} columnKey
     */
    cellHtml(row, columnKey) {
        if (row.kind === "folder") {
            const span = this.folderSpan();
            return span === null || span.keys.has(columnKey) ? row.cells.join("") : this.folderValue(row, columnKey);
        }
        const index = this.cellIndex.get(columnKey);
        return index === undefined ? "" : row.cells[index] ?? "";
    }

    /** How many whole rows the body shows. */
    pageRows() {
        return Math.max(1, Math.floor(this.canvasHeight / this.rowHeight)) * this.perLine;
    }

    /**
     * What the grid draws on.
     *
     * @returns {CanvasRenderingContext2D}
     */
    surface() {
        return /** @type {CanvasRenderingContext2D} */ (this.canvas.getContext("2d", {alpha: false}));
    }

    /**
     * Where the line a row stands in starts, from the top of the rows.
     *
     * @param {number} index
     */
    topOf(index) {
        return Math.floor(index / this.perLine) * this.rowHeight;
    }

    /**
     * The rows a theoretical top shows: the first, how many, and how far the first line starts
     * above the visible body.
     *
     * @param {number} top
     * @param {number} rowCount
     */
    rowsInView(top, rowCount) {
        const lines = visibleRows(top, this.canvasHeight, this.rowHeight, Math.ceil(rowCount / this.perLine));
        const first = lines.first * this.perLine;
        return {first, count: Math.max(0, Math.min(rowCount - first, lines.count * this.perLine)), offsetY: lines.offsetY};
    }

    /**
     * Where a row is on the page across the visible body, or null when it is not on screen.
     *
     * @param {number} index
     * @returns {DOMRect | null}
     */
    rowRect(index) {
        const y = this.topOf(index) - this.frame.top;
        if (y + this.rowHeight <= 0 || y >= this.canvasHeight) {
            return null;
        }
        const origin = this.canvas.getBoundingClientRect();
        return new DOMRect(origin.left, origin.top + y, this.viewWidth, this.rowHeight);
    }

    /** Aborts when the grid goes, for a feature's own listeners. */
    get signal() {
        return this.controller.signal;
    }

    /**
     * Every row the grid holds, in no set order.
     *
     * @returns {Generator<GridRow>}
     */
    *heldRows() {
        for (const [, rows] of this.blocks.held()) {
            yield* rows;
        }
    }

    /**
     * Puts a fresh copy of a held row in place of the old one, for a live update of one row.
     * The handlers of onReplace() see the copy first. Returns whether a held block had the row.
     *
     * @param {GridRow} row
     */
    replaceRow(row) {
        for (const handler of this.replaceHandlers) {
            handler(row);
        }
        const replaced = this.blocks.replace(row);
        if (replaced) {
            this.invalidate();
        }
        return replaced;
    }

    /**
     * Fetches the blocks that hold these rows again once they are on screen, and draws their
     * held rows until then, for rows that changed while they were off screen.
     *
     * @param {Iterable<number | string>} ids
     */
    refreshRows(ids) {
        if (this.listMode) {
            // A list grid's page is the list itself, which the rows route does not serve.
            const named = [...ids].map(String);
            if (named.length > 0) {
                this.refreshList(named);
            }
            return;
        }
        this.blocks.refreshRows(ids);
        this.invalidate();
    }

    /**
     * Every row of the table in order, or null while any block of it is not held. The files
     * of a collapsed folder are among them, as they are among the server's pages.
     *
     * @returns {GridRow[] | null}
     */
    allRows() {
        /** @type {GridRow[]} */
        const rows = [];
        for (let index = 0; index < this.totalRows; index++) {
            const row = this.blocks.row(index);
            if (row === null) {
                return null;
            }
            rows.push(row);
        }
        return rows;
    }

    /**
     * Fetches one page of rows without holding it, for a feature that needs rows the scroll
     * has not reached, such as a range across them.
     *
     * @param {number} page
     * @returns {Promise<GridBlock>}
     */
    fetchPage(page) {
        return this.fetchBlock(page);
    }

    /** How many rows a page holds. */
    get pageSize() {
        return this.blockSize;
    }

    /**
     * Replaces a list grid's rows, as the tree view does when a folder opens or closes. The
     * row named by `keep` stays where it is on screen, and the handlers of onRows() get the
     * rows named by `added`. With an `offset` the row `keep` names comes to stand that far from the
     * top of the screen instead. A paged grid refuses.
     *
     * @param {GridRow[]} rows every row the grid shows, in order
     * @param {{keep?: number | string, offset?: number, added?: GridRow[]}} [options]
     * @returns {boolean} whether the rows were replaced
     */
    setRows(rows, options = {}) {
        if (!this.listMode) {
            return false;
        }
        const keep = options.keep === undefined ? null : String(options.keep);
        const before = keep === null ? -1 : this.indexOfId(keep);
        const offset = options.offset ?? this.topOf(before) - this.frame.top;
        this.blocks.put(1, rows);
        this.totalRows = rows.length;
        this.syncPending();
        this.resize();
        const after = keep === null ? -1 : this.indexOfId(keep);
        if (before >= 0 && after >= 0) {
            this.shell.scrollTop = physicalTop(this.topOf(after) - offset, this.canvasHeight, this.heights);
        }
        if (options.added && options.added.length > 0) {
            this.precompile(options.added);
            for (const handler of this.rowHandlers) {
                handler(options.added);
            }
        }
        this.invalidate();
        return true;
    }

    /**
     * The row shown at an index, or null while its block has not arrived.
     *
     * @param {number} index
     * @returns {GridRow | null}
     */
    rowAt(index) {
        return this.pendingView(this.blocks.row(this.rowMap.toServer(index)));
    }

    /**
     * Marks rows with a change the server has not confirmed yet, or settles them with null. A
     * row marked `remove` leaves the rows the grid shows, and one marked with a `name` draws
     * under it, so a rename, a move or a trash shows at once as the table shows it. The row
     * at the top of the screen stays where it is.
     *
     * @param {Iterable<[number | string, {remove?: boolean, name?: string} | null]>} changes
     */
    setPending(changes) {
        const list = [...changes];
        if (list.length === 0) {
            return;
        }
        const leaving = new Set(list.filter(([, change]) => change?.remove).map(([id]) => String(id)));
        // The rows on screen are read from the scroll position now, as a frame would read
        // them, because two changes can come before the next frame.
        this.readFrame();
        let anchor = null;
        for (let index = this.frame.first; index < this.frame.first + this.frame.count; index++) {
            const row = this.rowAt(index);
            if (row && !leaving.has(String(row.id))) {
                anchor = String(row.id);
                break;
            }
        }
        const apply = () => {
            for (const [id, change] of list) {
                const key = String(id);
                if (change) {
                    this.pending.set(key, change);
                } else {
                    this.pending.delete(key);
                }
                this.store.set(key, {pending: change ?? undefined});
            }
            this.syncPending();
            return true;
        };
        if (anchor === null) {
            apply();
            this.resize();
            this.invalidate();
            return;
        }
        this.keepInPlace(anchor, apply);
        this.readFrame();
    }

    /** Reads the rows on screen from the scroll position, as the next frame will. */
    readFrame() {
        const physical = Math.min(Math.max(0, this.shell.scrollTop), Math.max(0, this.heights.physicalPx - this.canvasHeight));
        const top = theoreticalTop(physical, this.canvasHeight, this.heights);
        this.frame = {...this.frame, ...this.rowsInView(top, this.rowCount), top};
    }

    /**
     * The row a held row draws as: itself, or under its pending new name.
     *
     * @param {GridRow | null} row
     * @returns {GridRow | null}
     */
    pendingView(row) {
        if (row === null || this.pending.size === 0) {
            return row;
        }
        const name = this.pending.get(String(row.id))?.name;
        if (!name) {
            return row;
        }
        let view = this.pendingViews.get(row);
        if (!view || view.name !== name) {
            view = {name, row: renamedRow(row, name, this.cellIndex.get("file.filename"))};
            this.pendingViews.set(row, view);
        }
        return view.row;
    }

    /**
     * Hides each held row a pending removal names, and shows again each one no longer named,
     * as one-row runs beside the collapsed folders' runs. A row a collapsed folder hides is
     * left to it.
     *
     * @returns {boolean} whether the hidden rows changed
     */
    syncPending() {
        /** @type {Array<[string, number]>} */
        const rows = [];
        if (this.pending.size > 0) {
            for (const [page, held] of this.blocks.held()) {
                held.forEach((row, offset) => {
                    if (this.pending.get(String(row.id))?.remove) {
                        rows.push([PENDING_KEY + String(row.id), (page - 1) * this.blockSize + offset]);
                    }
                });
            }
        }
        return (rows.length > 0 || this.rowMap.size > 0) && this.rowMap.replaceRows(PENDING_KEY, rows);
    }

    /**
     * Runs a change to the collapsed folders with the pending rows' runs out of the way, then
     * puts those runs back where the rows now are.
     *
     * @param {() => boolean} change
     * @returns {boolean} what the change returned
     */
    withoutPending(change) {
        const had = this.pending.size > 0 && this.rowMap.replaceRows(PENDING_KEY, []);
        const result = change();
        if (had || this.pending.size > 0) {
            this.syncPending();
        }
        return result;
    }

    /**
     * The index of a held row, or -1 when no held block has it or a collapsed folder hides it.
     *
     * @param {number | string} id
     */
    indexOfId(id) {
        const server = this.serverIndexOfId(id);
        return server < 0 ? -1 : this.rowMap.toView(server);
    }

    /**
     * Collapses a held folder row: its files leave the rows the grid shows, and the folder row
     * stays where it is on screen. A folder row carries its file count, which is how many rows
     * follow it in the server's sequence.
     *
     * @param {number | string} id the folder's path
     * @returns {boolean} whether it collapsed
     */
    collapse(id) {
        const key = String(id);
        const server = this.serverIndexOfId(key);
        const row = server < 0 ? null : this.blocks.row(server);
        const count = Math.max(0, Number(row?.attrs.file_count) || 0);
        if (row?.kind !== "folder" || count === 0) {
            return false;
        }
        if (!this.keepInPlace(key, () => this.withoutPending(() => this.rowMap.hide(key, server + 1, count)))) {
            return false;
        }
        this.store.set(key, {collapsed: true});
        return true;
    }

    /**
     * Shows a collapsed folder's files again, keeping the folder row where it is on screen.
     *
     * @param {number | string} id
     * @returns {boolean} whether it was collapsed
     */
    expand(id) {
        const key = String(id);
        if (!this.keepInPlace(key, () => this.withoutPending(() => this.rowMap.show(key)))) {
            return false;
        }
        this.store.set(key, {collapsed: false});
        return true;
    }

    /** @param {number | string} id */
    isCollapsed(id) {
        return this.rowMap.has(String(id));
    }

    /**
     * Collapses every folder these runs name and shows every other folder's files, in one
     * change, keeping the folder of the top row where it is on screen. Each run is a folder's
     * path, the server index of its first file, and its file count, which Folder view's outline
     * gives for every folder. The held blocks then check each run against the rows they hold,
     * so a run the rows no longer match shows its folder's files again.
     *
     * @param {Array<[string, number, number]>} runs
     * @returns {number} how many folders are collapsed
     */
    collapseFolders(runs) {
        const anchor = this.folderOfTopRow();
        const before = new Set(this.rowMap.keys.filter((key) => !key.startsWith(PENDING_KEY)));
        const change = () => this.withoutPending(() => {
            this.rowMap.replaceAll(runs);
            for (const [page, rows] of this.blocks.held()) {
                this.checkCollapsed(rows, page, false);
            }
            return true;
        });
        if (anchor === "" || !this.keepInPlace(anchor, change)) {
            change();
            this.resize();
            this.invalidate();
        }
        const now = new Set(this.rowMap.keys.filter((key) => !key.startsWith(PENDING_KEY)));
        this.store.setMany([...before].filter((key) => !now.has(key)), {collapsed: false});
        this.store.setMany([...now], {collapsed: true});
        return now.size;
    }

    /**
     * Shows every collapsed folder's files again, in one change, keeping the folder of the top
     * row where it is on screen.
     *
     * @returns {number} how many folders it expanded
     */
    expandFolders() {
        const keys = this.rowMap.keys.filter((key) => !key.startsWith(PENDING_KEY));
        if (keys.length === 0) {
            return 0;
        }
        const anchor = this.folderOfTopRow();
        const change = () => this.withoutPending(() => {
            this.rowMap.replaceAll([]);
            return true;
        });
        if (anchor === "" || !this.keepInPlace(anchor, change)) {
            change();
            this.resize();
            this.invalidate();
        }
        this.store.setMany(keys, {collapsed: false});
        return keys.length;
    }

    /** The path of the folder the top row on screen is or sits in, or "" when no row shows. */
    folderOfTopRow() {
        const top = this.rowAt(this.frame.first);
        if (top === null) {
            return "";
        }
        return top.kind === "folder" ? String(top.id) : String(top.attrs.parent_path ?? "");
    }

    /**
     * Runs a change to the hidden rows, counts the rows again and scrolls so a row stays where
     * it was on screen. Under the height cap a scroll position maps to rows in proportion to
     * the count, so without this every row would move.
     *
     * @param {string} key the row to keep in place
     * @param {() => boolean} change
     * @returns {boolean} what the change returned
     */
    keepInPlace(key, change) {
        const before = this.indexOfId(key);
        const offset = this.topOf(before) - this.frame.top;
        if (!change()) {
            return false;
        }
        this.resize();
        const after = this.indexOfId(key);
        if (before >= 0 && after >= 0) {
            this.shell.scrollTop = physicalTop(this.topOf(after) - offset, this.canvasHeight, this.heights);
        }
        this.invalidate();
        return true;
    }

    /**
     * The server index of a held row, or -1 when no held block has it.
     *
     * @param {number | string} id
     */
    serverIndexOfId(id) {
        if (this.idIndex === null || this.idIndexVersion !== this.blocks.version) {
            // Built once for the blocks as they are, so a caller that looks up every row of a
            // run or a selection reads the held rows once rather than once a row.
            /** @type {Map<string, number>} */
            const index = new Map();
            for (const [page, rows] of this.blocks.held()) {
                const base = (page - 1) * this.blockSize;
                rows.forEach((row, offset) => {
                    const key = String(row.id);
                    if (!index.has(key)) {
                        index.set(key, base + offset);
                    }
                });
            }
            this.idIndex = index;
            this.idIndexVersion = this.blocks.version;
        }
        return this.idIndex.get(String(id)) ?? -1;
    }

    /** The rows the canvas shows now. */
    visibleRange() {
        return {first: this.frame.first, count: this.frame.count};
    }

    /**
     * Scrolls so the row at an index is in view, moving as little as it can.
     *
     * @param {number} index
     */
    scrollToIndex(index) {
        const physical = scrollTopToShow(Math.floor(Math.max(0, index) / this.perLine), this.rowHeight, this.frame.top, this.canvasHeight, this.heights);
        if (physical !== null) {
            const rowTop = this.topOf(Math.max(0, index));
            const up = rowTop < this.frame.top;
            const shownTop = () => theoreticalTop(
                Math.min(Math.max(0, this.shell.scrollTop), Math.max(0, this.heights.physicalPx - this.canvasHeight)),
                this.canvasHeight,
                this.heights,
            );
            this.shell.scrollTop = physical;
            // The browser can keep a large offset a fraction off the pixel it was given, so a
            // row still cut by it takes one pixel more.
            if (up ? shownTop() > rowTop : shownTop() + this.canvasHeight < rowTop + this.rowHeight) {
                this.shell.scrollTop = physical + (up ? -1 : 1);
            }
            // The frame's top is read again now, so a second move before the next frame
            // starts from where this one went.
            const top = shownTop();
            this.frame = {...this.frame, ...this.rowsInView(top, this.totalRows), top};
            this.invalidate();
        }
    }

    /**
     * Fetches the visible blocks again and counts the rows again, for rows that changed. The
     * rows on screen stay drawn until their blocks arrive. The anchor stays where it is on
     * screen: the row the caller names, else the hovered row, else the focused row, else the
     * top visible row. A reader's scroll before the blocks arrive gives the anchor up.
     *
     * @param {{anchor?: number | string}} [options]
     */
    reload(options = {}) {
        let anchorId = null;
        let anchorIndex = -1;
        for (const candidate of [options.anchor, this.hoveredId, this.focusedId]) {
            if (candidate !== undefined && candidate !== null) {
                anchorIndex = this.indexOfId(candidate);
                if (anchorIndex >= 0) {
                    anchorId = candidate;
                    break;
                }
            }
        }
        if (anchorId === null) {
            const top = this.frame.count > 0 ? this.rowAt(this.frame.first) : null;
            if (top) {
                anchorId = top.id;
                anchorIndex = this.frame.first;
            }
        }
        const held = anchorId === null ? [] : [{id: anchorId, offset: this.topOf(anchorIndex) - this.frame.top}];
        if (this.folderValues !== null && anchorIndex === this.frame.first) {
            for (let index = anchorIndex + 1; index < this.frame.first + this.frame.count; index++) {
                const row = this.rowAt(index);
                if (row) {
                    held.push({id: row.id, offset: this.topOf(index) - this.frame.top});
                }
            }
        }
        this.pendingAnchor = held.length === 0 ? null : {rows: held, pages: null};
        if (this.listMode) {
            // A list grid's rows are the page's own; whoever holds the list sets them again.
            this.pendingAnchor = null;
            this.layouts.clear();
            this.rowLayouts = new WeakMap();
            this.invalidate();
            this.refreshList(null);
            return;
        }
        this.recountPending = true;
        this.reloadPages = null;
        this.blocks.refresh();
        this.layouts.clear();
        this.rowLayouts = new WeakMap();
        this.invalidate();
    }

    /**
     * Fetches the visible blocks again after rows left the table or came to it, and keeps the
     * reader's place however many rows went or came above it. The block that holds the anchor is
     * found first, while the rows on screen stay drawn, and then the rows, their count and the
     * scroll change together. A run that empties two thousand folders above the screen moves the
     * anchor by thousands of rows, and its undo moves it back, so when its old block no longer
     * holds it, the caller's `locate` says where it is. Without an answer the blocks before are
     * asked for, as far back as the rows that went reach, and after rows came, the block the
     * anchor is in when all of them came above it, and then the blocks after its old one. An
     * anchor that went too gives its place to the next row that stayed.
     *
     * @param {{anchor?: number | string, locate?: (rows: {row: GridRow, server: number}[]) => Promise<number | null>}} [options]
     *   `locate` gives the server index one of these rows has now, or null when it cannot say
     * @returns {Promise<GridBlock | null>} the block that took the place of the rows on screen, or
     *   null when a plain reload or a newer change took the place of this one
     */
    async reloadAfterRemoval(options = {}) {
        if (this.listMode) {
            return null;
        }
        const seq = ++this.removalSeq;
        const generation = this.blocks.generation;
        const current = () => !this.destroyed && seq === this.removalSeq && generation === this.blocks.generation;
        const rows = this.anchorCandidates(options.anchor);
        const plainly = () => {
            if (current()) {
                this.reload(options.anchor === undefined ? {} : {anchor: options.anchor});
            }
            return null;
        };
        if (rows.length === 0) {
            return plainly();
        }
        const pageOf = (/** @type {number} */ server) => Math.floor(Math.max(0, server) / this.blockSize) + 1;
        const totalBefore = this.totalRows;
        /** How good each row is for keeping the place, 0 the best. @type {Map<string, number>} */
        const ranks = new Map();
        rows.forEach(({row}, rank) => ranks.set(String(row.id), Math.min(rank, ranks.get(String(row.id)) ?? rank)));
        const onScreen = rows.filter(({index}) => index >= this.frame.first && index < this.frame.first + this.frame.count).length;
        const own = pageOf(rows[0].server);
        let page = own;
        /** @type {GridBlock | null} */
        let found = null;
        let foundRank = Infinity;
        /** Asks for a block and keeps it when it holds the best row so far. @param {number} wanted */
        const ask = async (wanted) => {
            this.recountPending = true;
            const block = await this.fetchBlock(wanted);
            const rank = Math.min(...(block.rows || []).map((row) => ranks.get(String(row.id)) ?? Infinity));
            if (rank < foundRank) {
                found = block;
                foundRank = rank;
                page = wanted;
            }
            return Number(block.total_rows) || 0;
        };
        try {
            const total = await ask(own);
            const last = Math.max(1, Math.ceil(total / this.blockSize));
            // A row off screen in the old place says only that the rows on screen went or moved up.
            if (current() && foundRank >= onScreen && total > 0) {
                const named = options.locate ? await options.locate(rows) : null;
                const farthest = pageOf(rows[0].server + total - totalBefore);
                const steps = Array.from({length: ANCHOR_PAGES_MAX}, (_, at) => at + 1);
                const pages = named !== null
                    ? [pageOf(named), pageOf(named) + 1, pageOf(named) - 1]
                    : total > totalBefore
                        ? new Set([farthest, ...steps.map((step) => own + step).filter((candidate) => candidate < farthest)])
                        : steps.map((step) => Math.min(own, last + 1) - step).filter((candidate) => candidate >= farthest);
                for (const candidate of pages) {
                    if (!current()) {
                        return null;
                    }
                    if (candidate < 1 || candidate > last || candidate === own) {
                        continue;
                    }
                    await ask(candidate);
                    if (foundRank < onScreen || (named !== null && foundRank < Infinity && page === candidate)) {
                        break;
                    }
                }
            }
        } catch {
            return plainly();
        }
        // The reader may have scrolled while the block was on its way, so the rows now on screen
        // are the ones that keep their place.
        this.readFrame();
        const held = this.anchorCandidates(options.anchor).map(({row, offset}) => ({id: row.id, offset}));
        const block = /** @type {GridBlock | null} */ (found);
        const arrived = new Set((block?.rows || []).map((row) => String(row.id)));
        if (!current() || block === null || !held.some(({id}) => arrived.has(String(id)))) {
            return plainly();
        }
        this.recountPending = true;
        this.blocks.refresh();
        this.blocks.put(page, block.rows || []);
        this.layouts.clear();
        this.rowLayouts = new WeakMap();
        this.reloadPages = new Set([page]);
        this.pendingAnchor = {rows: held, pages: new Set([page]), inOrder: true};
        this.onArrive({...block, recounted: true}, page);
        this.readFrame();
        return block;
    }

    /**
     * The rows that can keep the reader's place, the best first: the row the caller names, the
     * hovered row and the focused row when they are on screen, every row on screen from the top,
     * and then the held rows after the screen and before it, nearest first. Each comes with how
     * far from the top of the screen it belongs: where it is, or at the top for a row off screen,
     * which takes the place of a whole screen of rows that went.
     *
     * @param {number | string} [named]
     * @returns {{row: GridRow, index: number, server: number, offset: number}[]}
     */
    anchorCandidates(named) {
        const {first, count} = this.frame;
        /** @type {{row: GridRow, index: number, server: number, offset: number}[]} */
        const rows = [];
        const add = (/** @type {GridRow} */ row, /** @type {number} */ index, /** @type {number} */ offset) => {
            rows.push({row, index, server: this.rowMap.toServer(index), offset});
        };
        for (const id of [named, this.hoveredId, this.focusedId]) {
            const index = id === undefined || id === null ? -1 : this.indexOfId(id);
            const row = index >= first && index < first + count ? this.rowAt(index) : null;
            if (row) {
                add(row, index, this.topOf(index) - this.frame.top);
            }
        }
        for (let index = first; index < first + count; index++) {
            const row = this.rowAt(index);
            if (row) {
                add(row, index, this.topOf(index) - this.frame.top);
            }
        }
        for (const [start, step] of [[first + count, 1], [first - 1, -1]]) {
            for (let index = start; index >= 0 && Math.abs(index - start) < ANCHOR_ROWS_AROUND; index += step) {
                const row = this.rowAt(index);
                if (!row) {
                    break;
                }
                add(row, index, 0);
            }
        }
        return rows;
    }

    /**
     * Where a cell is on the page, for anchoring a tooltip or a menu to it. Null when the
     * cell is not on screen.
     *
     * @param {number} index
     * @param {string} columnKey
     * @returns {DOMRect | null}
     */
    cellRect(index, columnKey) {
        const column = this.columns.find((candidate) => candidate.key === columnKey);
        const y = this.topOf(index) - this.frame.top;
        if (!column || y + this.rowHeight <= 0 || y >= this.canvasHeight) {
            return null;
        }
        const origin = this.canvas.getBoundingClientRect();
        const x = columnScreenX(column, this.frame.scrollLeft);
        return new DOMRect(origin.left + x, origin.top + y, column.width, this.rowHeight);
    }

    /**
     * Whether a cell's content is cut at its right edge, as an ellipsis cuts a table cell's
     * text. A folder row's one cell runs to the canvas's right edge. False for a cell the
     * grid does not hold or has no content in.
     *
     * @param {number} index
     * @param {string} columnKey
     */
    cellCut(index, columnKey) {
        const row = this.rowAt(index);
        const column = this.columns.find((candidate) => candidate.key === columnKey);
        if (!row || !column || column.key === "__select" || row.kind === "message") {
            return false;
        }
        let layout;
        let context;
        let width;
        if (row.kind === "folder") {
            const firstData = this.columns.find((candidate) => candidate.key !== "__select");
            if (!firstData) {
                return false;
            }
            const span = this.folderSpan();
            if (span !== null && !span.keys.has(columnKey)) {
                context = this.folderValueContext(row);
                layout = this.layoutFor(this.folderValue(row, columnKey), context);
                width = column.width;
            } else if (span !== null) {
                return this.fittedFolderHtml(row, "") !== row.cells.join("");
            } else {
                context = this.folderContext(row);
                layout = this.folderLayout(row, context);
                width = this.viewWidth - this.folderCellX(firstData);
            }
        } else {
            layout = this.rowLayout(row, column);
            context = this.contextFor(column, row);
            width = column.width;
        }
        if (layout === null) {
            return false;
        }
        const root = this.probe.style(context, "");
        return layoutCut(layout.ops, width - root.paddingLeft - root.paddingRight);
    }

    /**
     * Reads the columns from the header cells again and draws them in the next frame, for a
     * feature that has just written a column's width. The grid's resize observer would read
     * them too, but only after the next frame had drawn the old ones.
     */
    columnsChanged() {
        if (this.destroyed) {
            return;
        }
        this.readColumns();
        this.resize();
        this.invalidate();
    }

    /**
     * The width a column needs so that none of its cells in the rows the grid holds, or in
     * the rows given, is cut, in whole pixels, or 0 when there is no such cell. A message row's
     * one cell spans the row and is left out. A folder row counts only where Folder view shows
     * the folder's own value in the column, such as a folder's size, which can be wider than
     * every file's, and its name, which runs over the first columns, is left out as the table's
     * fit left it out. A cell in an Auto File Size column needs at least the column's whole width
     * level, so Under Number or Above Number under its number is as long as the column less the
     * room after it, rather than as wide as the widest number, and so is the bar of a row loaded
     * later where none of the rows fitted had one, such as files no title is matched to.
     *
     * @param {string} columnKey
     * @param {Iterable<GridRow>} [rows] the rows to fit, else every row the grid holds
     */
    fitWidth(columnKey, rows) {
        const column = this.columns.find((candidate) => candidate.key === columnKey);
        if (this.destroyed || !column || column.key === "__select") {
            return 0;
        }
        let width = 0;
        const span = this.folderSpan();
        const folderValues = span !== null && !span.keys.has(columnKey);
        for (const row of rows ?? this.heldRows()) {
            if (row.kind !== "file" && !(row.kind === "folder" && folderValues)) {
                continue;
            }
            const value = row.kind === "folder" ? this.folderValue(row, columnKey) : null;
            if (value === "") {
                continue;
            }
            const context = value !== null ? this.folderValueContext(row) : this.contextFor(column, row);
            const layout = value !== null ? this.layoutFor(value, context) : this.rowLayout(row, column);
            if (layout === null || layout.ops.length === 0) {
                continue;
            }
            const root = this.probe.style(context, "");
            width = Math.max(width, column.barWidth ?? 0, Math.ceil(layoutFitRoom(layout.ops) + root.paddingLeft + root.paddingRight));
        }
        return width;
    }

    /**
     * What is under a point of the page: the row, its index and the column, as the pointer
     * events carry them. Null off the canvas, and with no row where its block has not
     * arrived or on a message row.
     *
     * @param {number} clientX
     * @param {number} clientY
     * @returns {{index: number, row: GridRow, columnKey: string | null, part: "checkbox" | "lane" | null} | null}
     */
    hitAt(clientX, clientY) {
        const origin = this.canvas.getBoundingClientRect();
        const x = clientX - origin.left;
        const y = clientY - origin.top;
        if (x < 0 || y < 0 || x >= origin.width || y >= origin.height) {
            return null;
        }
        const hit = this.hit(x, y);
        return hit && hit.row ? {index: hit.index, row: hit.row, columnKey: hit.columnKey, part: hit.part} : null;
    }

    /** Asks for one draw on the next frame, however many causes ask before it. */
    invalidate() {
        this.fullPending = true;
        this.requestFrame();
    }

    /**
     * Asks for a frame. It draws every row when something asked through invalidate(), and
     * otherwise only turns the lane chips of running rows, which is most frames while a task
     * runs and nothing else moves.
     */
    requestFrame() {
        if (this.rafId === 0 && !this.destroyed) {
            this.rafId = window.requestAnimationFrame(() => {
                this.rafId = 0;
                this.runFrame();
            });
        }
    }

    /**
     * Draws every row in this frame rather than the next one. A resized canvas is wiped, and
     * an opaque one to black, so a resize draws before the browser paints, or every frame of
     * a resize, such as the media panel's height easing, shows the table black.
     */
    drawNow() {
        if (this.destroyed) {
            return;
        }
        if (this.rafId !== 0) {
            window.cancelAnimationFrame(this.rafId);
            this.rafId = 0;
        }
        this.fullPending = true;
        this.runFrame();
    }

    /** One frame's work: every row after invalidate(), and otherwise the lane chips alone. */
    runFrame() {
        const started = performance.now();
        const full = this.fullPending;
        if (full) {
            this.fullPending = false;
            this.draw();
        } else {
            this.drawSpinners(started);
        }
        this.recordWork(this.pendingWorkMs + performance.now() - started);
        this.pendingWorkMs = 0;
        this.scheduleMotion(started);
        // A frame that only turns lane chips changes nothing a settle handler reads,
        // so a running task does not hold the settle back.
        if (full && this.settleHandlers.size > 0) {
            window.clearTimeout(this.settleTimer);
            this.settleTimer = window.setTimeout(() => this.settle(), SETTLE_MS);
        }
    }

    /**
     * Asks for the next frame a moving state needs: every frame while a chip turns, a full
     * frame while a label grows or a row flashes, and a timer while a label holds open.
     *
     * @param {number} now
     */
    scheduleMotion(now) {
        window.clearTimeout(this.wakeTimer);
        this.wakeTimer = 0;
        const due = this.nextMotionAt;
        if (due <= now + 1) {
            this.invalidate();
        } else if (Number.isFinite(due)) {
            this.wakeTimer = window.setTimeout(() => this.invalidate(), due - now);
        }
        if (this.spinners.length > 0) {
            this.requestFrame();
        }
    }

    /**
     * Keeps one frame's script time, the scroll handling since the last frame plus the draw,
     * in `shell.gridFrameWork`. The scroll benchmark reads it with `--work-probe`, which is how
     * a feature's cost a frame is measured while the frame rate stays capped by the display.
     *
     * @param {number} ms
     */
    recordWork(ms) {
        const work = this.frameWork;
        work.push(ms);
        if (work.length > FRAME_WORK_KEPT) {
            work.splice(0, work.length - FRAME_WORK_KEPT);
        }
    }

    /** Tells the settle handlers that the grid has stopped drawing. */
    settle() {
        if (this.destroyed) {
            return;
        }
        for (const handler of this.settleHandlers) {
            handler();
        }
    }

    destroy() {
        this.destroyed = true;
        window.clearTimeout(this.settleTimer);
        window.clearTimeout(this.jumpTimer);
        this.blocks.cancelAll();
        this.settleHandlers.clear();
        this.hoverHandlers.clear();
        this.listRefreshHandlers.clear();
        if (this.rafId !== 0) {
            window.cancelAnimationFrame(this.rafId);
            this.rafId = 0;
        }
        window.clearTimeout(this.hoverTimer);
        window.clearTimeout(this.wakeTimer);
        this.unfocus();
        this.rowHandlers.clear();
        this.replaceHandlers.clear();
        this.folderValueHandlers.clear();
        this.handlers.clear();
        this.controller.abort();
        this.resizeObserver?.disconnect();
        this.themeObserver?.disconnect();
        this.flagObserver?.disconnect();
        this.blocks.reset();
        this.probe.remove();
        // A page that keeps a reference to a grid that went, such as a drag armed on its
        // canvas, keeps neither its pixels nor its caches.
        this.canvas.width = 0;
        this.canvas.height = 0;
        this.idIndex = null;
        this.layouts.clear();
        this.rowLayouts = new WeakMap();
        this.widths.clear();
        this.fontMetrics.clear();
        this.images.clear();
        this.masks.clear();
        this.rgbaColors.clear();
    }

    // --- Setup -----------------------------------------------------------------------------

    bind() {
        const signal = this.controller.signal;
        this.shell.addEventListener("scroll", () => this.onScroll(), {passive: true, signal});
        this.resizeObserver = new ResizeObserver(() => {
            this.readColumns();
            if (this.resize()) {
                this.drawNow();
            } else {
                this.invalidate();
            }
        });
        this.resizeObserver.observe(this.shell);
        this.resizeObserver.observe(this.table);
        // A column's width can change while the table's does not, when an auto column takes
        // the container's slack, so each header cell is watched too.
        for (const cell of this.table.tHead?.rows[0]?.cells ?? []) {
            this.resizeObserver.observe(cell);
        }

        // A window moved to a screen with another pixel ratio reports it here.
        const watchRatio = () => {
            const query = window.matchMedia(`(resolution: ${window.devicePixelRatio}dppx)`);
            query.addEventListener("change", () => {
                // A tinted mask is drawn at the pixel ratio it was made for.
                this.masks.clear();
                this.resize();
                this.invalidate();
                watchRatio();
            }, {once: true, signal});
        };
        watchRatio();

        this.themeObserver = new MutationObserver(() => this.restyle());
        this.themeObserver.observe(document.documentElement, {attributes: true, attributeFilter: ["data-theme", "class"]});
        // Grid Lines changes the edge the probe's rows paint, and Folder Row Style a folder row's
        // colors, so the colors are read again. Tree Guide Lines only draws again.
        const wrapper = this.shell.closest("#media-table-wrapper");
        if (wrapper instanceof HTMLElement) {
            this.guideLines = wrapper.dataset.treeGuideLines === "1";
            this.flagObserver = new MutationObserver(() => {
                this.guideLines = wrapper.dataset.treeGuideLines === "1";
                this.restyle();
            });
            this.flagObserver.observe(wrapper, {attributes: true, attributeFilter: ["data-grid-lines", "data-folder-row-style", "data-tree-guide-lines"]});
        }
        window.matchMedia("(prefers-color-scheme: dark)").addEventListener("change", () => this.restyle(), {signal});
        document.fonts?.addEventListener?.("loadingdone", () => this.restyle(), {signal});

        const canvas = this.canvas;
        canvas.addEventListener("pointermove", (event) => this.onPointerMove(event), {signal});
        canvas.addEventListener("pointerleave", () => {
            this.pointer = null;
            this.shell.removeAttribute("data-grid-pointer");
            this.clearHover();
        }, {signal});
        // A reader who scrolls while a reload is on its way has moved on from the anchor.
        // The grid's own scroll writes fire scroll events too, so input marks the reader.
        const dropAnchor = () => {
            this.pendingAnchor = null;
        };
        for (const type of ["wheel", "pointerdown", "keydown", "touchstart"]) {
            this.shell.addEventListener(type, dropAnchor, {passive: true, signal});
        }
        canvas.addEventListener("click", (event) => this.dispatch("click", event), {signal});
        canvas.addEventListener("dblclick", (event) => this.dispatch("dblclick", event), {signal});
        canvas.addEventListener("contextmenu", (event) => this.dispatch("contextmenu", event), {signal});
    }

    /**
     * Reads the header cells' places, which are where the columns draw. Every header cell is
     * sticky to the top, so a pinned one is told by its attribute, and it stops at the left
     * offset app/table-layout gave it.
     */
    readColumns() {
        const cells = this.table.tHead?.rows[0]?.cells;
        const origin = this.table.getBoundingClientRect().left;
        // A pinned header cell reports where it is stuck, not where it sits in the table, so
        // its place comes from its neighbors.
        const read = (cells ? Array.from(cells) : []).map((cell) => {
            const select = cell.classList.contains("col-select");
            const rect = cell.getBoundingClientRect();
            return {
                cell,
                key: cell.dataset.columnKey || (select ? "__select" : ""),
                left: rect.left - origin,
                width: rect.width,
                pinned: select || cell.dataset.pinned === "1",
            };
        });
        const lefts = naturalColumnLefts(read);
        // An Auto File Size column's col names the width its size bar takes, see fitWidth().
        /** @type {Map<string, number>} */
        const barWidths = new Map();
        for (const col of /** @type {HTMLElement[]} */ (Array.from(this.table.querySelectorAll("col[data-auto-bar-width]")))) {
            barWidths.set(col.dataset.columnKey || "", parseFloat(col.dataset.autoBarWidth || "0") || 0);
        }
        /** @type {GridColumn[]} */
        const columns = [];
        this.folderWords = new Map();
        read.forEach((entry, index) => {
            if (entry.key === "") {
                return;
            }
            // A task result view marks its result columns and its block of task columns on
            // the header cells, as the row's cells carry the same marks.
            const data = entry.cell.dataset;
            if (data.folderWord) {
                this.folderWords.set(entry.key, escapeHtml(data.folderWord));
            }
            const block = data.taskBlock === "1";
            const task = data.taskResult === "1" || block ? {
                wash: data.taskResult === "1",
                start: block && read[index - 1]?.cell.dataset.taskBlock !== "1",
                end: data.taskBlockEnd === "1",
            } : null;
            columns.push({
                key: entry.key,
                x: lefts[index],
                width: entry.width,
                stickyLeft: entry.pinned ? parseFloat(getComputedStyle(entry.cell).left) || 0 : null,
                highlight: data.highlight === "1",
                task,
                barWidth: barWidths.get(entry.key) ?? 0,
            });
        });
        this.columns = columns;
        this.headHeight = this.table.offsetHeight;
    }

    /**
     * Sizes the body box and the canvas to the table and the visible body.
     *
     * @returns {boolean} whether the canvas changed size, which wipes what it showed
     */
    resize() {
        this.rowCount = this.rowMap.viewTotal(this.totalRows);
        this.heights = gridHeights(Math.ceil(this.rowCount / this.perLine), this.rowHeight, VIRTUAL_SCROLL_MAX_CONTENT_PX);
        const headHeight = this.table.offsetHeight;
        this.shell.style.setProperty("--media-grid-head-height", headHeight + "px");
        // The empty strip after the last column, which media-grid.css sizes.
        const endGap = parseFloat(getComputedStyle(this.shell).getPropertyValue("--media-grid-end-gap")) || 0;
        this.bodyWidth = this.table.offsetWidth + endGap;
        this.body.style.width = this.bodyWidth + "px";
        this.body.style.height = this.heights.physicalPx + "px";
        this.viewWidth = Math.max(0, Math.min(this.shell.clientWidth, this.bodyWidth));
        this.canvasHeight = Math.max(0, Math.min(this.shell.clientHeight - headHeight, this.heights.physicalPx));
        this.dpr = window.devicePixelRatio || 1;
        const width = Math.round(this.viewWidth * this.dpr);
        const height = Math.round(this.canvasHeight * this.dpr);
        const wiped = this.canvas.width !== width || this.canvas.height !== height;
        if (wiped) {
            this.canvas.width = width;
            this.canvas.height = height;
        }
        this.canvas.style.width = this.viewWidth + "px";
        this.canvas.style.height = this.canvasHeight + "px";
        // A resized canvas forgets its context state, and the cell layouts keep.
        this.ctxFont = "";
        return wiped;
    }

    /**
     * Draws the focus on the row app/row-focus names, and takes it off the row before.
     *
     * @param {string} key
     */
    applyFocusKey(key) {
        const id = key === "" ? null : key.startsWith("path:") ? key.slice(5) : key;
        if (id === this.focusedId) {
            return;
        }
        if (this.focusedId !== null) {
            this.store.set(this.focusedId, {focused: false});
        }
        this.focusedId = id;
        if (id !== null) {
            this.store.set(id, {focused: true});
        }
    }

    /** Reads the colors the row states paint, again after a theme change. */
    readColors() {
        const probe = this.probe;
        const color = (/** @type {string} */ value) => probe.color(value);
        this.colors = {
            row: probe.rowColors("media-row"),
            selected: probe.rowColors("media-row is-selected"),
            folder: probe.rowColors("folder-row is-expanded"),
            folderSelected: probe.rowColors("folder-row is-expanded is-selected"),
            folderHover: probe.rowColors("folder-row is-expanded is-hovered"),
            guide: color("var(--table-divider)"),
            hover: color("var(--table-bg-hover)"),
            selectedHover: color("var(--table-bg-selected-hover)"),
            bar: probe.selectedBar(),
            check: color("var(--ctl-check-accent)"),
            checkBorder: color("var(--ctl-border, var(--border-strong, var(--border)))"),
            placeholder: color("var(--bg-hover, var(--border))"),
            rootEdge: color("var(--border-muted)"),
            // A crumb under the pointer, from table.css: a file cell's on its own, and a
            // folder row's over the row's own hover.
            crumb: {background: color("var(--bg-hover)"), color: color("var(--accent-text)")},
            folderCrumb: {background: color("var(--table-bg)"), color: color("var(--accent-text-emphasis)")},
            dimmed: probe.dimmed(),
            dropTarget: probe.dropTarget(),
            flash: probe.flash(),
            task: probe.taskCell(),
            columnTints: probe.columnTints(),
        };
    }

    /** Clears every reading that depends on the theme or the fonts, then draws again. */
    restyle() {
        this.probe.clear();
        this.layouts.clear();
        this.rowLayouts = new WeakMap();
        this.widths.clear();
        this.fontMetrics.clear();
        this.masks.clear();
        this.guideOffsets.clear();
        this.readColors();
        this.invalidate();
    }

    // --- Data ------------------------------------------------------------------------------

    /**
     * @param {number} page
     * @param {AbortSignal} [signal] cancels the request, for a page the scroll has left
     * @returns {Promise<GridBlock>}
     */
    fetchBlock(page, signal) {
        const started = performance.now();
        const params = new URLSearchParams(this.params);
        params.set("page", String(page));
        params.delete("known_total_rows");
        // A reload counts again, because the server echoes a total it is handed and a total
        // that shrank would never arrive.
        const recount = this.recountPending;
        if (this.totalRows > 0 && !recount) {
            params.set("known_total_rows", String(this.totalRows));
        }
        // A request that never answers would hold its page as in flight for the life of the
        // grid, so it has a deadline, and the grid's end cancels it.
        const abort = new AbortController();
        const deadline = window.setTimeout(() => abort.abort(), BLOCK_TIMEOUT_MS);
        const cancel = () => abort.abort();
        this.controller.signal.addEventListener("abort", cancel, {once: true});
        signal?.addEventListener("abort", cancel, {once: true});
        return requestJson("/ui/media/rows?" + params.toString(), {
            headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
            signal: abort.signal,
        }).then((result) => {
            if (!result.ok || !result.data?.data) {
                throw new Error(result.message || "The grid rows request failed with status " + result.status);
            }
            this.latencyMs = this.latencyMs * 0.7 + (performance.now() - started) * 0.3;
            return /** @type {GridBlock} */ ({...result.data.data, recounted: recount});
        }).finally(() => {
            window.clearTimeout(deadline);
            this.controller.signal.removeEventListener("abort", cancel);
            signal?.removeEventListener("abort", cancel);
        });
    }

    /**
     * @param {GridBlock & {recounted?: boolean}} block
     * @param {number} page
     */
    onArrive(block, page) {
        // A count never shrinks on a scroll page: the grid keeps the larger of the two
        // totals. A filter change renders the table again. A reload's count is the server's
        // fresh one, which a removed row shrinks.
        const total = Math.max(0, Number(block.total_rows) || 0);
        if (block.recounted) {
            this.recountPending = false;
        }
        const changed = block.recounted ? total !== this.totalRows : total > this.totalRows;
        const moved = Boolean(block.recounted) && total !== this.totalRows;
        if (changed) {
            this.totalRows = total;
        }
        const recollapsed = this.rowMap.size > 0 && this.withoutPending(() => this.checkCollapsed(block.rows || [], page, moved));
        // A pending row the block carries hides wherever the block puts it.
        const repended = this.pending.size > 0 && this.syncPending();
        if (changed || recollapsed || repended) {
            this.resize();
        }
        if (block.recounted) {
            // The footer counts files and, while files around the matches show, matches, which
            // the recount reports beside the rows.
            setFooterFileTotal(Number(block.total_files ?? -1));
            setFooterMatchTotal(Number(block.total_matches ?? -1));
        }
        this.precompile(block.rows || []);
        for (const handler of this.rowHandlers) {
            handler(block.rows || []);
        }
        const anchor = this.pendingAnchor;
        if (anchor) {
            const places = new Map((block.rows || []).map((row, index) => [String(row.id), index]));
            const found = anchor.rows.filter((row) => places.has(String(row.id)));
            /** @type {Map<number, number>} */
            const tops = new Map();
            for (const row of found) {
                const shown = this.rowMap.toView((page - 1) * this.blockSize + (places.get(String(row.id)) ?? 0));
                if (shown >= 0) {
                    const top = this.topOf(shown) - row.offset;
                    tops.set(top, (tops.get(top) ?? 0) + 1);
                    if (anchor.inOrder) {
                        break;
                    }
                }
            }
            if (found.length > 0) {
                // A collapsed folder that hides the anchor now leaves it no place to keep.
                const [top] = [...tops].reduce((best, next) => next[1] > best[1] ? next : best, [NaN, 0]);
                if (!Number.isNaN(top)) {
                    this.shell.scrollTop = physicalTop(top, this.canvasHeight, this.heights);
                }
                this.pendingAnchor = null;
            } else if (anchor.pages !== null) {
                anchor.pages.delete(page);
                if (anchor.pages.size === 0) {
                    this.pendingAnchor = null;
                }
            }
        }
        this.invalidate();
    }

    /**
     * Holds each collapsed folder to the block that arrived. A folder row the block carries
     * hides its file count after it wherever it now is. A collapsed folder the block should
     * carry and does not is expanded, because the rows it hid are no longer the ones after it.
     * When a reload finds the row count changed, rows moved somewhere, so a collapsed folder
     * on no page the reload fetches first is expanded too.
     *
     * @param {GridRow[]} rows
     * @param {number} page
     * @param {boolean} moved whether a reload just found the row count changed
     * @returns {boolean} whether any hidden rows changed
     */
    checkCollapsed(rows, page, moved) {
        const map = this.rowMap;
        const first = (page - 1) * this.blockSize;
        let changed = false;
        /** @type {Set<string>} */
        const seen = new Set();
        rows.forEach((row, offset) => {
            const key = String(row.id);
            const run = row.kind === "folder" ? map.get(key) : null;
            if (run === null) {
                return;
            }
            seen.add(key);
            const count = Math.max(0, Number(row.attrs.file_count) || 0);
            if (run.from !== first + offset + 1 || run.count !== count) {
                if (!map.hide(key, first + offset + 1, count)) {
                    map.show(key);
                    this.store.set(key, {collapsed: false});
                }
                changed = true;
            }
        });
        for (const key of map.keysStartingIn(first + 1, first + rows.length + 1)) {
            if (!seen.has(key)) {
                map.show(key);
                this.store.set(key, {collapsed: false});
                changed = true;
            }
        }
        if (moved) {
            const kept = this.reloadPages || new Set([page]);
            for (const key of [...map.keys]) {
                const run = /** @type {{from: number, count: number}} */ (map.get(key));
                if (!kept.has(Math.floor((run.from - 1) / this.blockSize) + 1)) {
                    map.show(key);
                    this.store.set(key, {collapsed: false});
                    changed = true;
                }
            }
        }
        return changed;
    }

    /**
     * Compiles a block's cells in idle time, a few milliseconds at a time, so the frames that
     * first show the block compile nothing.
     *
     * @param {GridRow[]} rows
     */
    precompile(rows) {
        let next = 0;
        /** @param {IdleDeadline} deadline */
        const work = (deadline) => {
            if (this.destroyed) {
                return;
            }
            while (next < rows.length && deadline.timeRemaining() > 2) {
                const row = rows[next++];
                for (const column of this.columns) {
                    if (column.key !== "__select") {
                        this.rowLayout(row, column);
                    }
                    if (row.kind === "folder") {
                        break;
                    }
                }
            }
            if (next < rows.length && !this.controller.signal.aborted) {
                whenIdle(work);
            }
        };
        whenIdle(work);
    }

    // --- Input -----------------------------------------------------------------------------

    onScroll() {
        const scrollTop = this.shell.scrollTop;
        const now = performance.now();
        const elapsed = Math.max(1, now - this.lastScrollAt);
        const rows = (scrollTop - this.lastScrollTop) / this.rowHeight * this.perLine * (this.heights.compressed
            ? this.heights.theoreticalPx / Math.max(1, this.heights.physicalPx) : 1);
        // A pause longer than a few frames starts the speed again rather than averaging it in.
        const instant = elapsed > 200 ? 0 : rows * 1000 / elapsed;
        this.rowsPerSecond = this.rowsPerSecond * 0.7 + instant * 0.3;
        this.direction = Math.sign(scrollTop - this.lastScrollTop) || this.direction;
        this.lastScrollTop = scrollTop;
        this.lastScrollAt = now;
        // Hover waits until the pointer rests, so rows sliding under a still pointer do not
        // repaint a highlight every frame.
        this.clearHover();
        window.clearTimeout(this.hoverTimer);
        if (this.pointer) {
            this.hoverTimer = window.setTimeout(() => this.applyHover(), HOVER_REST_MS);
        }
        this.invalidate();
        this.pendingWorkMs += performance.now() - now;
    }

    /** @param {PointerEvent} event */
    onPointerMove(event) {
        this.pointer = {x: event.offsetX, y: event.offsetY};
        if (performance.now() - this.lastScrollAt < HOVER_REST_MS) {
            return;
        }
        this.applyHover();
    }

    /** Takes the hover off the row that has it. */
    clearHover() {
        if (this.hoveredId !== null) {
            this.store.set(this.hoveredId, {hovered: false});
            this.hoveredId = null;
        }
        this.hoverLink(null);
        this.tellHover(null);
    }

    /**
     * Moves the crumb highlight to the crumb under the pointer, or takes it away, and draws
     * again when it moved. Another link of a cell, such as a tag chip, keeps its own look.
     *
     * @param {{id: string, op: CellOp} | null} link
     */
    hoverLink(link) {
        const crumb = link && link.op.act?.path ? link : null;
        if (crumb?.op === this.hoveredLink?.op && crumb?.id === this.hoveredLink?.id) {
            return;
        }
        this.hoveredLink = crumb;
        this.invalidate();
    }

    /**
     * Hands the hover handlers what the pointer is over, when it differs from what they got
     * last.
     *
     * @param {ReturnType<MediaGrid["hit"]>} hit
     */
    tellHover(hit) {
        const row = hit?.row ?? null;
        const key = hit && row
            ? hit.index + "\u0000" + String(row.id) + "\u0000" + hit.columnKey + "\u0000" + hit.part + "\u0000" + (hit.tip ? hit.tip.left : "")
            : "";
        if (key === this.hoverKey) {
            return;
        }
        this.hoverKey = key;
        /** @type {GridHover | null} */
        const hover = hit && row ? {index: hit.index, row, columnKey: hit.columnKey, act: hit.act, part: hit.part, tip: hit.tip} : null;
        for (const handler of this.hoverHandlers) {
            handler(hover);
        }
    }

    applyHover() {
        if (!this.pointer) {
            return;
        }
        const hit = this.hit(this.pointer.x, this.pointer.y);
        const id = hit?.row ? String(hit.row.id) : null;
        if (id !== this.hoveredId) {
            if (this.hoveredId !== null) {
                this.store.set(this.hoveredId, {hovered: false});
            }
            if (id !== null) {
                this.store.set(id, {hovered: true});
            }
            this.hoveredId = id;
        }
        if (hit?.act) {
            this.shell.setAttribute("data-grid-pointer", "link");
        } else {
            this.shell.removeAttribute("data-grid-pointer");
        }
        this.hoverLink(id !== null && hit?.linkOp ? {id, op: hit.linkOp} : null);
        this.tellHover(hit);
    }

    /**
     * What is under a point on the canvas: the row, its index, the column, the part of the
     * cell that acts, if any, and the innermost element with hover text, if any.
     *
     * @param {number} x
     * @param {number} y
     * @returns {{index: number, row: GridRow | null, columnKey: string | null, act: {href?: string, path?: string, toggle?: boolean} | null, linkOp: CellOp | null, part: "checkbox" | "lane" | null, tip: GridTip | null} | null}
     */
    hit(x, y) {
        const index = rowAt(y, this.frame.top, this.rowHeight, this.rowCount);
        if (index === null) {
            return null;
        }
        const shown = this.rowAt(index);
        // A message row is no control, as its table row took no pointer events.
        const row = shown?.kind === "message" ? null : shown;
        const columnIndex = columnAt(this.columns, x, this.frame.scrollLeft);
        const column = columnIndex === null ? null : this.columns[columnIndex];
        let act = null;
        /** @type {CellOp | null} */
        let linkOp = null;
        /** @type {"checkbox" | "lane" | null} */
        let part = null;
        if (column?.key === "__select") {
            const onBox = x < columnScreenX(column, this.frame.scrollLeft) + CHECKBOX_LEFT + CHECKBOX_SIZE;
            part = this.checkboxesShown && onBox ? "checkbox" : "lane";
        }
        /** @type {GridTip | null} */
        let tip = null;
        if (row && column) {
            const placed = this.cellPlacement(row, column);
            if (placed) {
                const local = x - placed.left;
                /** @type {CellOp | null} */
                let tipOp = null;
                for (const op of placed.layout.ops) {
                    const inside = local >= op.x && local < op.x + (op.w || 0);
                    if (inside && op.t === "link" && act === null) {
                        act = op.act || null;
                        linkOp = op;
                    } else if (inside && op.t === "tip" && (tipOp === null || (op.w || 0) < (tipOp.w || 0))) {
                        // An element inside another is narrower, and its text is the one shown.
                        tipOp = op;
                    }
                }
                if (tipOp?.tip) {
                    tip = {...tipOp.tip, left: placed.left + tipOp.x, width: tipOp.w || 0, height: tipOp.h || this.rowHeight};
                }
            }
        }
        return {index, row, columnKey: column ? column.key : null, act, linkOp, part, tip};
    }

    /**
     * @param {string} type
     * @param {MouseEvent} event
     */
    dispatch(type, event) {
        const hit = this.hit(event.offsetX, event.offsetY);
        if (!hit || !hit.row) {
            return;
        }
        let prevented = false;
        /** @type {GridEvent} */
        const detail = {
            type, index: hit.index, row: hit.row, columnKey: hit.columnKey, act: hit.act, part: hit.part, event,
            get defaultPrevented() {
                return prevented;
            },
            preventDefault() {
                prevented = true;
            },
        };
        for (const handler of this.handlers.get(type) || []) {
            handler(detail);
        }
        if (!prevented && type === "click") {
            this.defaultClick(detail);
        }
    }

    /**
     * What a click does when no feature took it: a tag chip applies its filter, a path crumb
     * opens its folder, and any other click focuses its row. A file row also opens its
     * details.
     *
     * @param {GridEvent} detail
     */
    defaultClick(detail) {
        const {act, row, event} = detail;
        if (act?.href) {
            const href = new URL(act.href, window.location.href).href;
            if (!(event.metaKey || event.ctrlKey || event.shiftKey) && applyTempFilterFromUrl(href)) {
                return;
            }
            window.location.assign(href);
            return;
        }
        if (act?.path) {
            navigateToFolderPath(act.path);
            return;
        }
        focusRowKey(rowFocusKey(row));
        if (row.kind === "file") {
            // Opening the details of a file with no row element clears the focus, so the
            // focus is set after.
            openDetailForFile(Number(row.id));
            focusRowKey(rowFocusKey(row));
        }
    }

    // --- Drawing ---------------------------------------------------------------------------

    draw() {
        const ctx = this.ctx;
        const width = this.viewWidth;
        const height = this.canvasHeight;
        const rowHeight = this.rowHeight;
        const physical = Math.min(Math.max(0, this.shell.scrollTop), Math.max(0, this.heights.physicalPx - height));
        const top = theoreticalTop(physical, height, this.heights);
        const {first, count, offsetY} = visibleRows(top, height, rowHeight, this.rowCount);
        const scrollLeft = Math.min(Math.max(0, this.shell.scrollLeft), Math.max(0, this.bodyWidth - width));
        this.frame = {top, first, count, offsetY, scrollLeft};
        const ahead = blocksAhead(this.rowsPerSecond, this.latencyMs, this.blockSize, MAX_BLOCKS_AHEAD);
        const pages = this.pagesFor(first, count, this.direction, ahead);
        this.blocks.request(this.jumping(pages) ? [] : pages);
        if (this.pendingAnchor && this.pendingAnchor.pages === null) {
            this.pendingAnchor.pages = new Set(this.pagesFor(first, count, 0, 0));
        }
        if (this.recountPending && this.reloadPages === null) {
            this.reloadPages = new Set(this.pagesFor(first, count, 0, 0));
        }

        ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
        ctx.fillStyle = this.colors.row.background || "#000";
        ctx.fillRect(0, 0, width, height);
        const columns = visibleColumns(this.columns, scrollLeft, width);
        this.checkboxesShown = this.shell.closest("[data-row-checkboxes=\"0\"]:not([data-select-mode=\"1\"])") === null;
        this.frameNow = performance.now();
        this.nextMotionAt = Infinity;
        this.spinners = [];
        let unfilled = 0;
        const map = this.rowMap.size > 0 ? this.rowMap : null;
        for (let r = 0; r < count; r++) {
            const index = first + r;
            const y = r * rowHeight - offsetY;
            const row = this.pendingView(this.blocks.row(map ? map.toServer(index) : index));
            if (!row) {
                unfilled += 1;
                this.drawPlaceholder(y, width);
                continue;
            }
            if (row.kind === "folder") {
                this.drawFolderRow(row, y, width, columns);
            } else if (row.kind === "message") {
                this.drawMessageRow(row, y, width);
            } else {
                this.drawFileRow(row, y, width, columns);
            }
        }
        if (this.guideLines && this.listMode && this.shell.dataset.view === "tree") {
            this.drawGuides(first, count, offsetY, map);
        }
        /** @type {any} */ (this.shell).gridUnfilled = count > 0 ? unfilled / count : 0;
    }

    /**
     * Tree Guide Lines: a line from each open folder down past its last row, under its chevron,
     * with a tick into each row the folder holds directly.
     *
     * The rows are the tree in order, so a row of depth k lies inside one open folder at each
     * depth below k, and the folder at depth j ends where a row of depth j or less follows. Each
     * row on screen draws its own part of the lines from its depth and the next row's, so a
     * frame costs the same whatever the tree holds.
     *
     * @param {number} first
     * @param {number} count
     * @param {number} offsetY
     * @param {GridRowMap | null} map
     */
    drawGuides(first, count, offsetY, map) {
        const firstData = this.columns.find((column) => column.key !== "__select");
        if (!firstData) {
            return;
        }
        const ctx = this.ctx;
        const rowHeight = this.rowHeight;
        const cellX = this.folderCellX(firstData);
        const rowAt = (/** @type {number} */ index) => index < this.rowCount ? this.blocks.row(map ? map.toServer(index) : index) : null;
        const depthOf = (/** @type {GridRow | null | undefined} */ row) => Number(row?.attrs.depth) || 1;
        ctx.fillStyle = this.colors.guide;
        let next = rowAt(first);
        for (let r = 0; r < count; r++) {
            const row = next;
            next = rowAt(first + r + 1);
            if (!row) {
                continue;
            }
            const depth = depthOf(row);
            const nextDepth = next ? depthOf(next) : 0;
            const y = r * rowHeight - offsetY;
            const middle = y + Math.round(rowHeight / 2);
            for (let level = 1; level < depth; level++) {
                const x = Math.round(cellX + this.guideOffset(level));
                ctx.fillRect(x, y, 1, (nextDepth > level ? y + rowHeight : middle + 1) - y);
                if (level === depth - 1) {
                    ctx.fillRect(x + 1, middle, GUIDE_TICK, 1);
                }
            }
        }
    }

    /**
     * Where the guide line of a folder at a tree depth runs, from the folder cell's left edge:
     * the middle of that folder's chevron, read from the probe once per depth and theme.
     *
     * @param {number} depth
     */
    guideOffset(depth) {
        let offset = this.guideOffsets.get(depth);
        if (offset === undefined) {
            const context = "folder" + (depth === FOLDER_DEPTH ? "" : "@" + depth);
            const root = this.probe.style(context, "");
            const chevron = this.probe.style(context, "button.folder-expand-btn > i.folder-chevron");
            offset = root.paddingLeft + (chevron.offsetX ?? 0) + chevron.emptyWidth / 2;
            this.guideOffsets.set(depth, offset);
        }
        return offset;
    }

    /**
     * Whether the scroll keeps jumping: this frame and the one before each needed none of the
     * pages the frame before them needed, and the scroll moved a moment ago. Such a grid
     * fetches nothing and draws again once the scroll rests, so a drag of the scrollbar fetches
     * only where it stops, while a single jump fetches at once.
     *
     * @param {number[]} pages
     */
    jumping(pages) {
        const last = this.framePages;
        this.framePages = pages;
        const jumped = last.length > 0 && !pages.some((page) => last.includes(page))
            && performance.now() - this.lastScrollAt < JUMP_REST_MS;
        const streak = jumped && this.jumpedLastFrame;
        this.jumpedLastFrame = jumped;
        if (!streak) {
            return false;
        }
        window.clearTimeout(this.jumpTimer);
        this.jumpTimer = window.setTimeout(() => {
            if (!this.destroyed) {
                this.invalidate();
            }
        }, JUMP_REST_MS);
        return true;
    }

    /**
     * The pages the shown rows from `first` need, nearest first, then `ahead` blocks' worth in
     * the scroll direction.
     *
     * @param {number} first
     * @param {number} count
     * @param {number} direction
     * @param {number} ahead
     */
    pagesFor(first, count, direction, ahead) {
        return this.rowMap.size === 0
            ? blocksFor(first, count, this.blockSize, this.totalRows, direction, ahead)
            : this.rowMap.blocksFor(first, count, this.blockSize, this.totalRows, direction, ahead);
    }

    /**
     * @param {GridRow} row
     * @param {number} y
     * @param {number} width
     * @param {{index: number, column: GridColumn, screenX: number}[]} columns
     */
    drawFileRow(row, y, width, columns) {
        const ctx = this.ctx;
        const state = this.store.get(row.id);
        const check = this.store.checkState(row);
        const selected = check === "checked" || Boolean(state.focused);
        const background = this.flashed(state, this.rowBackground(selected, Boolean(state.hovered), false));
        this.rowFill = background;
        ctx.fillStyle = background;
        ctx.fillRect(0, y, width, this.rowHeight);
        // A file that left the library recedes as a non-match does, and its library columns
        // are struck through. The run's own columns say when and why it went, so they stay plain.
        const removed = row.attrs.removed === true;
        const dimmed = row.attrs.filter_match === false || removed;
        let selectX = -1;
        let selectWidth = 0;
        for (const {column, screenX} of columns) {
            if (column.stickyLeft !== null) {
                ctx.fillStyle = background;
                ctx.fillRect(screenX, y, column.width, this.rowHeight);
            }
            if (column.key === "__select") {
                // The select cell draws last, because the task label grows out of its lane
                // over the cells right of it.
                selectX = screenX;
                selectWidth = column.width;
                continue;
            }
            if (column.task) {
                this.drawTaskMarks(column.task, screenX, y, column.width);
            }
            this.drawColumnTint(column, screenX, y);
            const layout = this.rowLayout(row, column);
            if (layout !== null) {
                const struck = removed && !column.key.startsWith("task_result.");
                const inkState = textState(selected, Boolean(state.hovered), {highlight: column.highlight, results: Boolean(column.task?.wash)});
                this.drawLayout(layout, this.contextFor(column, row), screenX, y, column.width, dimmed, screenX, this.crumbOn(row, this.colors.crumb), struck, inkState);
            }
        }
        if (selectWidth > 0) {
            this.drawSelectCell(row, state, check, selectX, y, selectWidth, background);
        }
        this.drawRowEdge(y, width, selected);
    }

    /**
     * Points out a column that was just added: its header and its cells hold the added tint and
     * then fade to their own color.
     *
     * @param {string} key
     */
    flashColumn(key) {
        const header = Array.from(this.table.tHead?.rows[0]?.cells ?? []).find((cell) => cell.dataset.columnKey === key);
        const column = this.columns.find((candidate) => candidate.key === key);
        if (!header || !column || this.colors.flash.ms <= 0) {
            return;
        }
        if (column.stickyLeft === null) {
            const stuck = this.columns.reduce((sum, other) => other.stickyLeft === null ? sum : sum + other.width, 0);
            const left = column.x - stuck;
            const right = column.x + column.width - this.shell.clientWidth;
            if (left < this.shell.scrollLeft || right > this.shell.scrollLeft) {
                this.shell.scrollLeft = left < this.shell.scrollLeft ? left : right;
            }
        }
        header.classList.add("is-column-added");
        header.addEventListener("animationend", () => header.classList.remove("is-column-added"), {once: true});
        this.columnFlash = {key, at: performance.now()};
        this.invalidate();
    }

    /**
     * The tint over one cell of a highlighted column, or of one that was just added.
     *
     * @param {GridColumn} column
     * @param {number} x
     * @param {number} y
     */
    drawColumnTint(column, x, y) {
        const ctx = this.ctx;
        const height = this.rowHeight - 1;
        if (column.highlight) {
            ctx.fillStyle = this.colors.columnTints.highlight;
            ctx.fillRect(x, y, column.width, height);
        }
        const flash = this.columnFlash;
        if (flash === null || flash.key !== column.key) {
            return;
        }
        const share = (this.frameNow - flash.at - COLUMN_FLASH_HOLD_MS) / COLUMN_FLASH_FADE_MS;
        if (share >= 1) {
            return;
        }
        this.nextMotionAt = this.frameNow;
        const alpha = ctx.globalAlpha;
        ctx.globalAlpha = alpha * (1 - ease(share));
        ctx.fillStyle = this.colors.columnTints.added;
        ctx.fillRect(x, y, column.width, height);
        ctx.globalAlpha = alpha;
    }

    /**
     * A task result view's marks on one cell: the wash of a result column and the borders that
     * open and close the block of task columns.
     *
     * @param {{wash: boolean, start: boolean, end: boolean}} task
     * @param {number} x
     * @param {number} y
     * @param {number} width
     */
    drawTaskMarks(task, x, y, width) {
        const ctx = this.ctx;
        const marks = this.colors.task;
        const height = this.rowHeight - 1;
        if (task.wash && marks.wash !== null) {
            ctx.fillStyle = marks.wash;
            ctx.fillRect(x, y, width, height);
        }
        if (task.start && marks.startWidth > 0) {
            ctx.fillStyle = marks.startColor;
            ctx.fillRect(x, y, marks.startWidth, this.rowHeight);
        }
        if (task.end && marks.endWidth > 0) {
            ctx.fillStyle = marks.endColor;
            ctx.fillRect(x + width - marks.endWidth, y, marks.endWidth, this.rowHeight);
        }
    }

    /**
     * A row's background while it flashes after a live update, fading from the flash color
     * to its own, and the frame's next motion while it does.
     *
     * @param {import("app/grid-store").RowState} state
     * @param {string} background
     */
    flashed(state, background) {
        const flash = this.colors.flash;
        if (state.flashAt === undefined || flash.ms <= 0) {
            return background;
        }
        const share = (this.frameNow - state.flashAt) / flash.ms;
        if (share >= 1 || share < 0) {
            return background;
        }
        this.nextMotionAt = this.frameNow;
        return mixColors(this.rgba(flash.from), this.rgba(background), ease(share));
    }

    /**
     * A color as `rgba()`, which mixColors() reads. A theme's tokens compute to any CSS color
     * form, such as `oklch()`, so a one pixel canvas paints it and reads the pixel back.
     *
     * @param {string} color
     */
    rgba(color) {
        let known = this.rgbaColors.get(color);
        if (known === undefined) {
            this.colorPixel ??= document.createElement("canvas").getContext("2d", {willReadFrequently: true});
            const pixel = this.colorPixel;
            if (!pixel) {
                return color;
            }
            pixel.clearRect(0, 0, 1, 1);
            pixel.fillStyle = color;
            pixel.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = pixel.getImageData(0, 0, 1, 1).data;
            known = `rgba(${r}, ${g}, ${b}, ${(a / 255).toFixed(3)})`;
            this.rgbaColors.set(color, known);
        }
        return known;
    }

    /**
     * A folder row: its cell spans every column after the select column, from the first one,
     * as the folder row's partial spans them.
     *
     * @param {GridRow} row
     * @param {number} y
     * @param {number} width
     * @param {{index: number, column: GridColumn, screenX: number}[]} columns
     */
    drawFolderRow(row, y, width, columns) {
        const ctx = this.ctx;
        const state = this.store.get(row.id);
        const check = this.store.checkState(row);
        const selected = check === "checked" || Boolean(state.focused);
        const drop = state.dropTarget ? this.colors.dropTarget : null;
        const background = drop?.background || this.rowBackground(selected, Boolean(state.hovered), true);
        this.rowFill = background;
        ctx.fillStyle = background;
        ctx.fillRect(0, y, width, this.rowHeight);
        const select = columns.find(({column}) => column.key === "__select");
        if (select) {
            this.drawCheckbox(select.screenX, y, check);
        }
        const firstData = this.columns.find((column) => column.key !== "__select");
        if (firstData) {
            const from = this.folderCellX(firstData);
            const span = this.folderSpan();
            const nameWidth = span === null ? Math.max(0, width - from) : span.width;
            // The chevron sits left of the cell, under the Table options button, so the clip
            // starts at the row's edge.
            const context = this.folderContext(row);
            const layout = this.folderLayout(row, context);
            // A folder whose files a run found all removed recedes, and its name is struck
            // through as their rows are. Its badges, which say how many went, stay plain.
            const removed = row.attrs.removed === true;
            this.drawLayout(layout, context, from, y, nameWidth, removed, 0, this.crumbOn(row, this.colors.folderCrumb), removed ? "plain" : false);
            if (span !== null) {
                this.drawFolderValues(row, y, columns, span, from + nameWidth);
            }
            // A library root and a path-jump root rule a line above their folder cell.
            if (row.attrs.library_root || row.attrs.path_jump_root) {
                ctx.fillStyle = this.colors.rootEdge;
                ctx.fillRect(from, y, Math.max(0, width - from), 1);
            }
        }
        this.drawRowEdge(y, width, selected);
        if (drop && drop.ruleWidth > 0) {
            // The ring a drop target's cells draw, which no other row state draws: a rule top
            // and bottom, closed at both ends of the row.
            const rule = drop.ruleWidth;
            ctx.fillStyle = drop.rule;
            ctx.fillRect(0, y, width, rule);
            ctx.fillRect(0, y + this.rowHeight - rule, width, rule);
            ctx.fillRect(0, y, rule, this.rowHeight);
            ctx.fillRect(width - rule, y, rule, this.rowHeight);
        }
    }

    /**
     * What a folder's files share, in the columns right of its name. A pinned column draws last
     * and covers its cell in the row's color first, as a file row's does, so a value scrolled
     * under it never shows through. A style's text takes the shade a file row's takes in the
     * row's hover and selection.
     *
     * @param {GridRow} row
     * @param {number} y
     * @param {{index: number, column: GridColumn, screenX: number}[]} columns
     * @param {{keys: Set<string>}} span the columns the name stands in
     * @param {number} left where the name ends, under which no value draws
     */
    drawFolderValues(row, y, columns, span, left) {
        const context = this.folderValueContext(row);
        const state = this.store.get(row.id);
        const inkState = textState(this.store.checkState(row) === "checked" || Boolean(state.focused), Boolean(state.hovered));
        for (const {column, screenX} of columns) {
            if (column.key === "__select" || span.keys.has(column.key) || screenX + column.width <= left) {
                continue;
            }
            if (column.stickyLeft !== null) {
                const from = Math.max(screenX, left);
                this.ctx.fillStyle = this.rowFill;
                this.ctx.fillRect(from, y, screenX + column.width - from, this.rowHeight);
            }
            const html = this.folderValue(row, column.key);
            if (html !== "") {
                this.drawLayout(this.layoutFor(html, context), context, screenX, y, column.width, false, Math.max(screenX, left), null, false, inkState);
            }
        }
    }

    /**
     * The context a folder row's values draw in, lifted as its name is.
     *
     * @param {GridRow} row
     */
    folderValueContext(row) {
        const state = this.store.get(row.id);
        return FOLDER_VALUE_CONTEXTS[state.hovered || state.focused || this.store.checkState(row) === "checked" ? 1 : 0];
    }

    /**
     * What a folder's row shows in a column, as a cell: the column's folder word where it has one,
     * else what the folder's files share, or "" where folder rows show no values.
     *
     * @param {GridRow} row
     * @param {string} columnKey
     * @returns {string}
     */
    folderValue(row, columnKey) {
        if (this.folderValues === null) {
            return "";
        }
        return this.folderWords.get(columnKey) ?? this.folderValues.get(String(row.attrs.path ?? ""))?.[columnKey] ?? "";
    }

    /**
     * The columns a folder's name stands in and their width, or null where its name runs over every
     * column because no folder shows a value.
     *
     * @returns {{keys: Set<string>, width: number} | null}
     */
    folderSpan() {
        if (this.folderValues === null) {
            return null;
        }
        const data = this.columns.filter((column) => column.key !== "__select");
        const keys = new Set();
        let width = 0;
        for (const column of data) {
            if (keys.size > 0 && width >= FOLDER_NAME_MIN) {
                break;
            }
            keys.add(column.key);
            width += column.width;
        }
        // A first column wider than the view ends the name at the view's edge, so its badges stay in sight.
        const room = this.viewWidth - this.folderCellX(data[0]);
        return {keys, width: keys.size === data.length ? room : Math.min(width, room)};
    }

    /**
     * A folder row's cell in the room its name has. A path gives up its first folders, then the end
     * of its own name, and the badges after it stay.
     *
     * @param {GridRow} row
     * @param {string} badge
     * @returns {string}
     */
    fittedFolderHtml(row, badge) {
        const name = row.cells[0] || "";
        const badges = (row.cells[1] || "") + badge;
        const span = this.folderSpan();
        if (span === null) {
            return name + badges;
        }
        const context = "folder" + depthSuffix(row, FOLDER_DEPTH);
        const root = this.probe.style(context, "");
        const room = span.width - root.paddingLeft - root.paddingRight;
        const fits = (/** @type {string} */ html) => !layoutCut(this.layoutFor(html + badges, context).ops, room);
        return fits(name) ? name + badges : fittedFolderName(name, fits) + badges;
    }

    /**
     * A message row of the tree view, such as a folder whose files the filter leaves out: one
     * cell from the first data column, which nothing acts on.
     *
     * @param {GridRow} row
     * @param {number} y
     * @param {number} width
     */
    drawMessageRow(row, y, width) {
        const ctx = this.ctx;
        ctx.fillStyle = this.colors.row.background || "#000";
        ctx.fillRect(0, y, width, this.rowHeight);
        const firstData = this.columns.find((column) => column.key !== "__select");
        if (firstData) {
            const from = this.folderCellX(firstData);
            const context = "message" + depthSuffix(row, FILE_DEPTH);
            this.drawLayout(this.folderLayout(row, context), context, from, y, Math.max(0, width - from), false, from);
        }
        this.drawRowEdge(y, width, false);
    }

    /**
     * The probe context a folder row's cell draws in. A collapsed folder's chevron points
     * right and its icon is closed. A hovered, selected or focused folder row lifts its name,
     * crumbs and badges from the color Folder Row Style gives them to the row's color, as the
     * table's CSS does.
     *
     * @param {GridRow} row
     * @returns {string}
     */
    folderContext(row) {
        const state = this.store.get(row.id);
        const lift = state.hovered || state.focused || this.store.checkState(row) === "checked";
        let extra = "";
        if (row.attrs.library_root) {
            extra = "+" + PROBE_ROW_CLASS.libraryRoot;
        } else if (row.attrs.path_jump_root) {
            extra = "+" + PROBE_ROW_CLASS.pathJumpRoot;
        }
        return FOLDER_CONTEXTS[(state.collapsed ? 1 : 0) + (lift ? 2 : 0)] + depthSuffix(row, FOLDER_DEPTH) + extra;
    }

    /**
     * A folder row's compiled cell in one of its contexts, kept on the row after the columns'
     * cells. The cell ends with the badge the store gives the row, such as a run's total there,
     * and lays out again when the badge changes.
     *
     * @param {GridRow} row
     * @param {string} context
     * @returns {CellLayout}
     */
    folderLayout(row, context) {
        let layouts = this.rowLayouts.get(row);
        if (!layouts) {
            layouts = [];
            this.rowLayouts.set(row, layouts);
        }
        const badge = this.store.get(row.id).badge || "";
        const room = this.folderSpan()?.width ?? 0;
        if (layouts.badge !== badge || layouts.room !== room) {
            layouts.length = 0;
            layouts.badge = badge;
            layouts.room = room;
            layouts.folderHtml = undefined;
        }
        // A folder row's one cell is kept after the columns' cells, once for each context it
        // has drawn in.
        let byContext = /** @type {Map<string, CellLayout> | undefined} */ (/** @type {any} */ (layouts)[this.columns.length]);
        if (!(byContext instanceof Map)) {
            byContext = new Map();
            /** @type {any} */ (layouts)[this.columns.length] = byContext;
        }
        let layout = byContext.get(context);
        if (layout === undefined) {
            layouts.folderHtml ??= this.fittedFolderHtml(row, badge);
            layout = this.layoutFor(layouts.folderHtml, context);
            byContext.set(context, layout);
        }
        return layout;
    }

    /**
     * Where a folder row's cell starts on the canvas: at its first data column, but never
     * under the select column, so the folder's name stays in view while the table scrolls
     * sideways. Drawing and hit testing both read it.
     *
     * @param {GridColumn} firstData
     */
    folderCellX(firstData) {
        const left = columnScreenX(firstData, this.frame.scrollLeft);
        const select = this.columns.find((column) => column.key === "__select");
        return select ? Math.max(left, columnScreenX(select, this.frame.scrollLeft) + select.width) : left;
    }

    /**
     * @param {number} y
     * @param {number} width
     */
    drawPlaceholder(y, width) {
        const ctx = this.ctx;
        ctx.fillStyle = this.colors.row.background || "#000";
        ctx.fillRect(0, y, width, this.rowHeight);
        ctx.fillStyle = this.colors.placeholder;
        const bar = Math.max(6, Math.round(this.rowHeight / 4));
        for (const {column, screenX} of visibleColumns(this.columns, this.frame.scrollLeft, width)) {
            if (column.key !== "__select") {
                ctx.fillRect(screenX + 12, y + (this.rowHeight - bar) / 2, Math.max(0, Math.min(column.width - 24, 120)), bar);
            }
        }
        this.drawRowEdge(y, width, false);
    }

    /**
     * @param {number} y
     * @param {number} width
     * @param {boolean} selected
     */
    drawRowEdge(y, width, selected) {
        const ctx = this.ctx;
        ctx.fillStyle = this.colors.row.borderBottom;
        ctx.fillRect(0, y + this.rowHeight - 1, width, 1);
        if (selected && this.colors.bar.width > 0) {
            ctx.fillStyle = this.colors.bar.color;
            ctx.fillRect(0, y, this.colors.bar.width, this.rowHeight - 1);
        }
    }

    /**
     * @param {boolean} selected
     * @param {boolean} hovered
     * @param {boolean} folder
     */
    rowBackground(selected, hovered, folder) {
        if (selected) {
            return hovered ? this.colors.selectedHover : (folder ? this.colors.folderSelected : this.colors.selected).background || "#000";
        }
        if (hovered) {
            return (folder ? this.colors.folderHover.background : null) || this.colors.hover;
        }
        return (folder ? this.colors.folder : this.colors.row).background || this.colors.row.background || "#000";
    }

    /**
     * The select column of a file row: the checkbox, the status lane's chip, and the task
     * label that grows out of the chip over the cells right of it.
     *
     * @param {GridRow} row
     * @param {import("app/grid-store").RowState} state
     * @param {import("app/grid-store").CheckState} check
     * @param {number} x
     * @param {number} y
     * @param {number} width
     * @param {string} background the row's background, which a turning chip is drawn on
     */
    drawSelectCell(row, state, check, x, y, width, background) {
        this.drawCheckbox(x, y, check);
        /** @type {Record<string, string>} */
        const attributes = {};
        if (row.attrs.placeholder) {
            attributes["data-placeholder"] = "1";
        } else if (row.attrs.missing) {
            attributes["data-deleted"] = "1";
        } else if (row.attrs.stale) {
            attributes["data-stale"] = "1";
        }
        if (row.attrs.filter_match === true) {
            attributes["data-filter-match"] = "1";
        }
        if (state.lane) {
            attributes["data-row-status"] = state.lane;
        }
        if (Object.keys(attributes).length === 0) {
            return;
        }
        const drawn = this.probe.lane(attributes, width);
        // A row with a run's result shows that run's own task, in the state's colors.
        const taskGlyph = state.laneIcon && drawn.background !== null ? this.probe.solidGlyph(state.laneIcon) : "";
        const lane = taskGlyph === "" ? drawn : {...drawn, ch: taskGlyph};
        if (lane.ch === "" && lane.background === null) {
            return;
        }
        const left = lane.left !== null ? x + lane.left : x + width - (lane.right ?? 7) - lane.size;
        const mid = y + (this.rowHeight - 1) / 2;
        const labelShown = state.laneLabel ? this.drawLaneLabel(state, attributes, width, x, mid) : false;
        const turns = lane.spinMs > 0;
        if (turns) {
            // A frame that only turns chips draws the chip on the row's background, which
            // would cut into a label behind it, so an open label keeps every frame full.
            if (labelShown) {
                this.nextMotionAt = this.frameNow;
            } else {
                this.spinners.push({id: String(row.id), lane, left, mid, background});
            }
        }
        this.drawChip(lane, left, mid, turns ? this.frameNow : 0);
    }

    /**
     * A lane chip: its disk and its glyph, turned for a running row.
     *
     * @param {GridLane} lane
     * @param {number} left
     * @param {number} mid
     * @param {number} now the time a turning chip's angle reads, or 0 for a still one
     */
    drawChip(lane, left, mid, now) {
        const ctx = this.ctx;
        const size = lane.size;
        if (lane.background !== null) {
            ctx.fillStyle = lane.background;
            ctx.beginPath();
            ctx.roundRect(left, mid - size / 2, size, size, size / 2);
            ctx.fill();
        }
        if (lane.ch === "") {
            return;
        }
        this.setFont(lane.font);
        ctx.fillStyle = lane.color;
        ctx.textAlign = "center";
        if (now > 0 && lane.spinMs > 0) {
            ctx.save();
            ctx.translate(left + size / 2, mid);
            ctx.rotate((now % lane.spinMs) / lane.spinMs * Math.PI * 2);
            ctx.fillText(lane.ch, 0, this.baseline(lane.font, 0));
            ctx.restore();
            this.ctxFont = "";
        } else {
            ctx.fillText(lane.ch, left + size / 2, this.baseline(lane.font, mid));
        }
        ctx.textAlign = "left";
    }

    /**
     * The task label that grows out of a lane chip when its run reaches the file, holds, and
     * collapses again, as the lane cell's `::before` does. Returns whether any of it shows.
     *
     * @param {import("app/grid-store").RowState} state
     * @param {Record<string, string>} attributes the row's lane attributes
     * @param {number} laneWidth
     * @param {number} x the select column's left on the canvas
     * @param {number} mid
     */
    drawLaneLabel(state, attributes, laneWidth, x, mid) {
        const openedAt = state.laneLabelAt;
        if (openedAt === undefined) {
            return false;
        }
        const label = this.probe.laneLabel(attributes, laneWidth);
        const hold = state.laneLabelMs ?? 0;
        const step = label.transitionMs;
        const elapsed = this.frameNow - openedAt;
        let share;
        if (elapsed < 0 || elapsed >= hold + step) {
            return false;
        } else if (elapsed < step) {
            share = ease(elapsed / step);
            this.nextMotionAt = this.frameNow;
        } else if (elapsed < hold) {
            share = 1;
            this.nextMotionAt = Math.min(this.nextMotionAt, openedAt + hold);
        } else {
            share = 1 - ease((elapsed - hold) / Math.max(1, step));
            this.nextMotionAt = this.frameNow;
        }
        if (share <= 0) {
            return false;
        }
        const ctx = this.ctx;
        const full = String(state.laneLabel);
        // A text wider than the label opens to is cut with an ellipsis.
        const room = Math.floor(label.maxWidth - label.paddingLeft - label.paddingRight);
        const text = this.measure(label.font, full) > room ? this.fit(label.font, full, room) : full;
        ctx.save();
        this.ctxFont = "";
        this.setFont(label.font);
        ctx.letterSpacing = label.letterSpacing;
        const padLeft = label.paddingLeftClosed + (label.paddingLeft - label.paddingLeftClosed) * share;
        const padRight = label.paddingRight * share;
        const natural = padLeft + ctx.measureText(text).width + padRight;
        const boxWidth = Math.min(natural, label.maxWidth * share);
        const left = x + label.left;
        const top = mid - label.height / 2;
        ctx.globalAlpha = share;
        ctx.beginPath();
        ctx.roundRect(left, top, boxWidth, label.height, Math.min(label.radius, label.height / 2));
        if (label.background !== null) {
            ctx.fillStyle = label.background;
            ctx.fill();
        }
        ctx.clip();
        ctx.fillStyle = label.color;
        ctx.textBaseline = "alphabetic";
        ctx.fillText(text, left + padLeft, this.baseline(label.font, mid));
        ctx.restore();
        this.ctxFont = "";
        return true;
    }

    /**
     * Turns the lane chips of the running rows the last full frame drew, and draws nothing
     * else.
     *
     * @param {number} now
     */
    drawSpinners(now) {
        const ctx = this.ctx;
        ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
        for (const spinner of this.spinners) {
            if (spinner.glyph) {
                const size = spinner.glyph.w || 0;
                ctx.save();
                ctx.beginPath();
                ctx.rect(spinner.left, spinner.mid - size / 2, size, size);
                ctx.clip();
                ctx.fillStyle = spinner.background;
                ctx.fillRect(spinner.left, spinner.mid - size / 2, size, size);
                this.drawGlyphTurned(spinner.glyph, spinner.left, spinner.mid, now);
                ctx.restore();
                this.ctxFont = "";
                continue;
            }
            const size = spinner.lane.size;
            ctx.save();
            ctx.beginPath();
            ctx.rect(spinner.left - 1, spinner.mid - size / 2 - 1, size + 2, size + 2);
            ctx.clip();
            ctx.fillStyle = spinner.background;
            ctx.fillRect(spinner.left - 1, spinner.mid - size / 2 - 1, size + 2, size + 2);
            this.drawChip(spinner.lane, spinner.left, spinner.mid, now);
            ctx.restore();
            this.ctxFont = "";
        }
    }

    /**
     * A spinning glyph turned to where its spin stands at `now`, about its center.
     *
     * @param {CellOp} op
     * @param {number} left
     * @param {number} mid
     * @param {number} now
     */
    drawGlyphTurned(op, left, mid, now) {
        const ctx = this.ctx;
        const spin = op.spinMs || 1;
        this.setFont(/** @type {string} */ (op.font));
        ctx.save();
        ctx.fillStyle = op.color || ctx.fillStyle;
        ctx.translate(left + (op.w || 0) / 2, mid);
        ctx.rotate((now % spin) / spin * Math.PI * 2);
        ctx.textAlign = "center";
        ctx.fillText(/** @type {string} */ (op.s), 0, this.baseline(/** @type {string} */ (op.font), 0));
        ctx.restore();
        this.ctxFont = "";
    }

    /**
     * A row's checkbox. An indeterminate one draws a bar, as the browser draws a box whose
     * `indeterminate` is set.
     *
     * @param {number} x
     * @param {number} y
     * @param {import("app/grid-store").CheckState} check
     */
    drawCheckbox(x, y, check) {
        if (!this.checkboxesShown) {
            return;
        }
        const ctx = this.ctx;
        const size = 14;
        const left = x + 10;
        const topY = y + Math.round((this.rowHeight - 1 - size) / 2);
        ctx.beginPath();
        ctx.roundRect(left + 0.5, topY + 0.5, size - 1, size - 1, 2.5);
        if (check !== "unchecked") {
            ctx.fillStyle = this.colors.check;
            ctx.fill();
            ctx.strokeStyle = "#fff";
            ctx.lineWidth = 2;
            ctx.beginPath();
            if (check === "checked") {
                ctx.moveTo(left + 3.5, topY + 7);
                ctx.lineTo(left + 6, topY + 9.5);
                ctx.lineTo(left + 10.5, topY + 4.5);
            } else {
                ctx.moveTo(left + 3.5, topY + 7);
                ctx.lineTo(left + 10.5, topY + 7);
            }
            ctx.stroke();
        } else {
            ctx.strokeStyle = this.colors.checkBorder;
            ctx.lineWidth = 1;
            ctx.stroke();
        }
    }

    /**
     * Where a row's cell draws now, with its compiled layout, for hit testing.
     *
     * @param {GridRow} row
     * @param {GridColumn} column
     */
    cellPlacement(row, column) {
        if (row.kind === "folder") {
            // A folder row's one cell spans the row, and its chevron reaches into the select
            // column, so any column hits it.
            const firstData = this.columns.find((candidate) => candidate.key !== "__select");
            if (!firstData) {
                return null;
            }
            const context = this.folderContext(row);
            const root = this.probe.style(context, "");
            return {layout: this.folderLayout(row, context), left: this.folderCellX(firstData) + root.paddingLeft};
        }
        const layout = this.rowLayout(row, column);
        if (layout === null) {
            return null;
        }
        const root = this.probe.style(this.contextFor(column, row), "");
        return {layout, left: columnScreenX(column, this.frame.scrollLeft) + root.paddingLeft};
    }

    /**
     * The probe context a file row's cell is measured in: the filename column lays out as a
     * grid, and the folder and tree views indent the first data column under its folder, one
     * step a level. A placeholder row of the tree view draws its cells in italics.
     *
     * @param {GridColumn} column
     * @param {GridRow} [row]
     */
    contextFor(column, row) {
        const kind = column.key === "file.filename" ? "filename" : "cell";
        const view = this.shell.dataset.view;
        const lead = (view === "folder" || view === "tree")
            && this.columns.find((candidate) => candidate.key !== "__select") === column;
        const extra = row?.attrs.placeholder ? "+" + PROBE_ROW_CLASS.placeholder : "";
        // A tree view search lists files with no depth, which its table indented one level.
        const depth = Number(row?.attrs.depth) || (view === "tree" ? 1 : FILE_DEPTH);
        return lead ? "lead-" + kind + (depth !== FILE_DEPTH ? "@" + depth : "") + extra : kind + extra;
    }

    /**
     * A row's compiled cell for a column, or null when the row has no cell there. A folder
     * row's one cell belongs to its first data column.
     *
     * @param {GridRow} row
     * @param {GridColumn} column
     */
    rowLayout(row, column) {
        let layouts = this.rowLayouts.get(row);
        if (!layouts) {
            layouts = [];
            this.rowLayouts.set(row, layouts);
        }
        const position = this.columns.indexOf(column);
        const known = layouts[position];
        if (known !== undefined) {
            return known;
        }
        if (row.kind === "folder") {
            return this.folderLayout(row, this.folderContext(row));
        }
        const cellIndex = this.cellIndex.get(column.key);
        if (cellIndex === undefined) {
            return null;
        }
        const layout = this.layoutFor(row.cells[cellIndex] ?? "", this.contextFor(column, row));
        layouts[position] = layout;
        return layout;
    }

    /**
     * A cell's compiled layout, from the cache when the same HTML drew before.
     *
     * @param {string} html
     * @param {string} context
     */
    layoutFor(html, context) {
        const key = context + "\u0000" + html;
        const known = this.layouts.get(key);
        if (known) {
            return known;
        }
        const probe = this.probe;
        const filename = context.endsWith("filename");
        const root = probe.style(context, "");
        const env = {
            style: (/** @type {string} */ path) => probe.style(context, path),
            measure: (/** @type {string} */ font, /** @type {string} */ text) => this.measure(font, text),
            glyph: (/** @type {string} */ cls, /** @type {string} */ path) => probe.glyph(context, path),
            imageSize: (/** @type {string} */ path, /** @type {import("app/grid-cells").CellRun} */ run) => probe.imageSize(context, path, run),
            shape: (/** @type {string} */ path, /** @type {import("app/grid-shapes").ShapeRun} */ shape) => probe.shape(context, path, shape),
            leadSlot: filename ? 22 : 0,
            leadGap: filename ? root.gap : 0,
        };
        let layout;
        try {
            layout = layoutCell(parseCell(html), env);
        } catch (error) {
            // A cell the compiler cannot place draws as its text, and the frame goes on to
            // the rows after it.
            log.warning("A grid cell could not be compiled, and draws as its text.", error);
            layout = layoutCell(plainTextRuns(html), env);
        }
        /** @type {CellLayout} */
        const compiled = {...layout, clip: layout.ops.some((op) => op.t === "rect" || op.t === "shape" || op.t === "glyph" && op.x < 0)};
        if (this.layouts.size >= LAYOUTS_KEPT) {
            this.layouts.clear();
        }
        this.layouts.set(key, compiled);
        return compiled;
    }

    /**
     * @param {CellLayout} layout
     * @param {string} context
     * @param {number} x
     * @param {number} y
     * @param {number} width
     * @param {boolean} dimmed
     * @param {number} clipLeft where the clip starts
     * @param {{op: CellOp, background: string, color: string} | null} [crumb] the hovered crumb
     *     and its colors, when it is on this row
     * @param {boolean | "plain"} [struck] whether a line runs through the cell's text, or "plain"
     *     for its text outside a box alone, which leaves a badge unstruck
     * @param {number} [inkState] the state whose shade a style's text and icons draw in, from textState()
     */
    drawLayout(layout, context, x, y, width, dimmed, clipLeft, crumb = null, struck = false, inkState = 0) {
        if (layout.ops.length === 0 || width <= 0) {
            return;
        }
        const ctx = this.ctx;
        const root = this.probe.style(context, "");
        const left = x + root.paddingLeft;
        const right = x + width - root.paddingRight;
        const mid = y + (this.rowHeight - 1) / 2;
        // Text alone is cut by its ellipsis, so only boxes, placed glyphs and a cell drawn
        // past its own left need the clip.
        const clip = clipLeft !== x || layout.clip;
        if (clip) {
            ctx.save();
            ctx.beginPath();
            ctx.rect(clipLeft, y, x + width - clipLeft, this.rowHeight - 1);
            ctx.clip();
        }
        // A cell whose text runs past its right edge ends with an ellipsis, as a table cell's
        // `text-overflow: ellipsis` ends it. The text op the ellipsis falls in is cut, so the
        // ellipsis stands right after the last text that fits, even where the edge falls on a
        // space or a divider between two values. A flag, an icon, or a mask the ellipsis falls on
        // gives its place to the ellipsis, as an image in a table cell does, and no op after the
        // ellipsis is drawn.
        const room = right - left;
        const ellipsis = layoutCut(layout.ops.filter((op) => op.t === "text"), room) ? this.measure(root.font, "\u2026") : 0;
        // The crumb's box is painted under its text, and the text inside it takes the hover color.
        const lit = crumb && layout.ops.includes(crumb.op) ? crumb : null;
        if (lit) {
            this.drawBox({t: "rect", x: 0, w: lit.op.w, h: lit.op.h, radius: lit.op.radius, fill: lit.background}, left + lit.op.x, mid);
        }
        const ellipsisColor = dimmed ? this.colors.dimmed.color : root.color;
        for (const op of layout.ops) {
            const opX = left + op.x;
            const cut = ellipsis > 0 && ELLIPSIS_TAKES.has(op.t) && opX + (op.w ?? 0) > right - ellipsis;
            if (opX >= right && !cut) {
                break;
            }
            if (op.t === "text") {
                const inCrumb = lit !== null && op.x >= lit.op.x && op.x < lit.op.x + (lit.op.w || 0);
                const ink = op.ink && inkState > 0 ? this.probe.ink(context, op.ink, inkState) : op.color || root.color;
                const color = inCrumb ? lit.color : dimmed && op.color === root.color ? this.colors.dimmed.color : ink;
                const shown = this.drawText(op, color, Math.min(opX, right), mid, right, struck === true || (struck === "plain" && !op.boxed), cut);
                if (cut && shown === "") {
                    this.drawEllipsis(root.font, ellipsisColor, opX, mid, right);
                }
            } else if (cut) {
                this.drawEllipsis(root.font, ellipsisColor, opX, mid, right);
            }
            if (cut) {
                break;
            }
            if (op.t === "text") {
                continue;
            } else if (op.t === "rect") {
                this.drawBox(op, opX, mid);
            } else if (op.t === "shape") {
                ctx.globalAlpha = dimmed ? this.colors.dimmed.iconOpacity : 1;
                // Stars and a meter are marks, so on a selected row they take their color's shade.
                const shade = op.ink?.color !== undefined ? iconColorCss(op.ink.color, inkState) : null;
                const shape = /** @type {import("app/grid-shapes").ShapeOp} */ (op);
                drawShape(ctx, shade !== null && shade !== op.ink?.color ? {...shape, fill: this.probe.color(shade)} : shape, opX, mid, right);
                ctx.globalAlpha = 1;
            } else if (op.t === "glyph") {
                this.setFont(/** @type {string} */ (op.font));
                ctx.fillStyle = op.ink && inkState > 0 ? this.probe.ink(context, op.ink, inkState) : op.color || root.color;
                if (dimmed) {
                    ctx.globalAlpha = this.colors.dimmed.iconOpacity;
                }
                if (op.spinMs) {
                    // A spinning icon, such as the spinner of a folder's running total, turns
                    // in the frames that turn lane chips too.
                    this.spinners.push({glyph: op, left: opX, mid, background: op.under || this.rowFill});
                    this.drawGlyphTurned(op, opX, mid, this.frameNow);
                } else if (op.rotate) {
                    const half = (op.w || 0) / 2;
                    ctx.save();
                    ctx.translate(opX + half, mid);
                    ctx.rotate(op.rotate);
                    ctx.textAlign = "center";
                    ctx.fillText(/** @type {string} */ (op.s), 0, this.baseline(/** @type {string} */ (op.font), 0));
                    ctx.restore();
                    this.ctxFont = "";
                } else {
                    ctx.fillText(/** @type {string} */ (op.s), opX, this.baseline(/** @type {string} */ (op.font), mid));
                }
                ctx.globalAlpha = 1;
            } else if (op.t === "img") {
                this.drawImage(/** @type {string} */ (op.src), opX, mid, op.w || 16, op.h || 16, dimmed);
            } else if (op.t === "mask") {
                const tint = op.ink && inkState > 0 ? this.probe.ink(context, op.ink, inkState) : op.color || root.color;
                this.drawMask(/** @type {string} */ (op.src), tint, opX, mid, op.w || 14, op.h || 14, dimmed);
            }
        }
        if (clip) {
            ctx.restore();
            this.ctxFont = "";
        }
    }

    /**
     * The hovered crumb with the colors it is painted in, when it is on this row.
     *
     * @param {GridRow} row
     * @param {{background: string, color: string}} colors
     */
    crumbOn(row, colors) {
        const id = String(row.id);
        const link = this.hoveredLink;
        return link && link.id === id ? {op: link.op, ...colors} : null;
    }

    /**
     * @param {CellOp} op
     * @param {number} x
     * @param {number} mid
     */
    drawBox(op, x, mid) {
        const ctx = this.ctx;
        const height = op.h || 0;
        const width = op.w || 0;
        const radius = Math.min(op.radius || 0, height / 2, width / 2);
        const topY = mid - height / 2;
        if (op.fill) {
            ctx.fillStyle = op.fill;
            ctx.beginPath();
            ctx.roundRect(x, topY, width, height, radius);
            ctx.fill();
        }
        if (op.stroke && op.lineWidth) {
            const inset = op.lineWidth / 2;
            ctx.strokeStyle = op.stroke;
            ctx.lineWidth = op.lineWidth;
            ctx.beginPath();
            ctx.roundRect(x + inset, topY + inset, width - op.lineWidth, height - op.lineWidth, Math.max(0, radius - inset));
            ctx.stroke();
        }
    }

    /**
     * Draws a text op from x, cut with an ellipsis where it would pass the right edge, as
     * `text-overflow: ellipsis` cuts the cell. The op keeps its width and its last cut, so a
     * frame measures nothing a frame before it measured.
     *
     * @param {CellOp & {fitWidth?: number, fitText?: string, dy?: number}} op
     * @param {string} color
     * @param {number} x
     * @param {number} mid
     * @param {number} right
     * @param {boolean} [struck] whether a line runs through the text
     * @param {boolean} [cut] whether the cell's ellipsis falls in this op, which is then cut to
     *     leave room for the ellipsis even where its text fits
     * @returns {string} what was drawn, "" when not one letter fits
     */
    drawText(op, color, x, mid, right, struck = false, cut = false) {
        const ctx = this.ctx;
        const font = /** @type {string} */ (op.font);
        const text = /** @type {string} */ (op.s);
        this.setFont(font);
        ctx.fillStyle = color;
        const available = Math.floor(right - x);
        let shown = text;
        if (cut || (op.w ?? 0) > available) {
            if (op.fitWidth !== available) {
                op.fitWidth = available;
                op.fitText = this.fit(font, text, available);
            }
            shown = /** @type {string} */ (op.fitText);
        }
        if (shown !== "") {
            if (op.dy === undefined) {
                op.dy = this.baseline(font, 0);
            }
            ctx.textBaseline = "alphabetic";
            ctx.fillText(shown, x, mid + op.dy);
            if (struck) {
                const lineY = Math.round(mid) + 0.5;
                ctx.strokeStyle = color;
                ctx.lineWidth = 1;
                ctx.beginPath();
                ctx.moveTo(x, lineY);
                ctx.lineTo(x + Math.min(this.measure(font, shown), available), lineY);
                ctx.stroke();
            }
        }
        return shown;
    }

    /**
     * Draws a cell's ellipsis alone, where the edge falls on a part of the cell that not one
     * letter of fits beside it, as a divider between two values or a flag. It stands where that
     * part starts, right after what was drawn before it, or as far right as it fits.
     *
     * @param {string} font the cell's own font, which a table cell's ellipsis takes
     * @param {string} color the cell's own text color
     * @param {number} x where the part starts
     * @param {number} mid
     * @param {number} right
     */
    drawEllipsis(font, color, x, mid, right) {
        const ctx = this.ctx;
        const width = this.measure(font, "…");
        this.setFont(font);
        ctx.fillStyle = color;
        ctx.textBaseline = "alphabetic";
        ctx.fillText("…", Math.min(x, right - width), mid + this.baseline(font, 0));
    }

    /**
     * The longest start of a text that fits with an ellipsis after it.
     *
     * @param {string} font
     * @param {string} text
     * @param {number} available
     */
    fit(font, text, available) {
        let low = 0;
        let high = text.length;
        while (low < high) {
            const middle = Math.ceil((low + high) / 2);
            if (this.measure(font, text.slice(0, middle) + "…") <= available) {
                low = middle;
            } else {
                high = middle - 1;
            }
        }
        return low > 0 ? text.slice(0, low) + "…" : "";
    }

    /**
     * @param {string} font
     * @param {string} text
     */
    measure(font, text) {
        const key = font + "\u0000" + text;
        let width = this.widths.get(key);
        if (width === undefined) {
            this.setFont(font);
            width = this.ctx.measureText(text).width;
            if (this.widths.size > LAYOUTS_KEPT * 4) {
                this.widths.clear();
            }
            this.widths.set(key, width);
        }
        return width;
    }

    /** @param {string} font */
    setFont(font) {
        if (this.ctxFont !== font) {
            this.ctx.font = font;
            this.ctxFont = font;
        }
    }

    /**
     * The alphabetic baseline that centers a font's line box on a middle, as a cell centers
     * its line.
     *
     * @param {string} font
     * @param {number} mid
     */
    baseline(font, mid) {
        let metrics = this.fontMetrics.get(font);
        if (!metrics) {
            this.setFont(font);
            const measured = this.ctx.measureText("Xg");
            metrics = {ascent: measured.fontBoundingBoxAscent || 0, descent: measured.fontBoundingBoxDescent || 0};
            this.fontMetrics.set(font, metrics);
        }
        this.ctx.textBaseline = "alphabetic";
        return mid + (metrics.ascent - metrics.descent) / 2;
    }

    /** @param {string} src */
    image(src) {
        let image = this.images.get(src);
        if (!image) {
            image = new Image();
            image.decoding = "async";
            image.addEventListener("load", () => {
                this.masks.clear();
                this.invalidate();
            }, {once: true});
            image.src = src;
            this.images.set(src, image);
        }
        return image;
    }

    /**
     * Draws an image fitted inside its box, as `object-fit: contain` draws a flag.
     *
     * @param {string} src
     * @param {number} x
     * @param {number} mid
     * @param {number} width
     * @param {number} height
     * @param {boolean} dimmed
     */
    drawImage(src, x, mid, width, height, dimmed) {
        const image = this.image(src);
        if (!image.complete || image.naturalWidth === 0) {
            return;
        }
        const scale = Math.min(width / image.naturalWidth, height / image.naturalHeight);
        const drawWidth = image.naturalWidth * scale;
        const drawHeight = image.naturalHeight * scale;
        if (dimmed) {
            this.ctx.globalAlpha = this.colors.dimmed.iconOpacity;
        }
        this.ctx.drawImage(image, x + (width - drawWidth) / 2, mid - drawHeight / 2, drawWidth, drawHeight);
        this.ctx.globalAlpha = 1;
    }

    /**
     * Draws an icon image tinted one color, as the CSS mask an Iconify icon is tints it.
     *
     * @param {string} src
     * @param {string} color
     * @param {number} x
     * @param {number} mid
     * @param {number} width
     * @param {number} height
     * @param {boolean} dimmed
     */
    drawMask(src, color, x, mid, width, height, dimmed) {
        const key = src + "\u0000" + color + "\u0000" + width + "x" + height;
        let tinted = this.masks.get(key);
        if (tinted === undefined) {
            const image = this.image(src);
            if (!image.complete || image.naturalWidth === 0) {
                return;
            }
            tinted = document.createElement("canvas");
            tinted.width = Math.round(width * this.dpr);
            tinted.height = Math.round(height * this.dpr);
            const context = /** @type {CanvasRenderingContext2D} */ (tinted.getContext("2d"));
            const scale = Math.min(tinted.width / image.naturalWidth, tinted.height / image.naturalHeight);
            const drawWidth = image.naturalWidth * scale;
            const drawHeight = image.naturalHeight * scale;
            context.drawImage(image, (tinted.width - drawWidth) / 2, (tinted.height - drawHeight) / 2, drawWidth, drawHeight);
            context.globalCompositeOperation = "source-in";
            context.fillStyle = color;
            context.fillRect(0, 0, tinted.width, tinted.height);
            this.masks.set(key, tinted);
        }
        if (tinted) {
            if (dimmed) {
                this.ctx.globalAlpha = this.colors.dimmed.iconOpacity;
            }
            this.ctx.drawImage(tinted, x, mid - height / 2, width, height);
            this.ctx.globalAlpha = 1;
        }
    }
}
