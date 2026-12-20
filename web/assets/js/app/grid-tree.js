/**
 * The tree view on the canvas grid: a list of the rows the page holds, with a set of open
 * folders.
 *
 * The root page lists the library roots, or a path-jump root with its children, and a folder
 * the server pre-expanded arrives open with its children after it. Opening a folder whose
 * children are not loaded asks GET /ui/media/tree/rows for them; opening one already loaded
 * shows them again. Closing a folder hides every row below it and closes the folders inside
 * it, so opening it again shows its direct children only. A sort draws the tree again from
 * its root, and the folders open before it open again.
 *
 * Expand All asks GET /ui/media/tree/expand for a folder and everything under it, as far as
 * the Expand All Row Limit, in parts of at most 5,000 rows, one request after another, and
 * says so when it stops at the limit. While the parts load, Escape stops it, and so do the
 * Stop button of the toast that shows how far it got and Collapse All, which closes every
 * folder.
 */

import {escapeHtml} from "app/core";
import {collectFilterParams} from "app/presets";
import {requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {iconClasses} from "app/icons";
import {formatCount} from "app/count-formatter";
import {onMediaGrid} from "app/media-grid";
import {dismissToast, toast} from "app/toast";
import {pushLayer} from "app/escape-layers";
import {toForwardSlashes} from "app/client-paths";
import {foldersAndAbove, holdFocus} from "app/grid-removal";

const log = createLogger("grid-tree", "The tree view on the canvas grid: opening folders and their children");

/**
 * The most rows one part of an Expand All holds, TreeExpansionPlan::PART_ROWS on the server,
 * which the toast names when a folder holds more files of its own than that.
 */
export const EXPAND_PART_ROWS = 5000;

/**
 * What an Expand All did: the rows it added, whether it stopped at the row limit or at a folder
 * too large to open, the limit and whether it is the highest one offered, the reason it failed,
 * and whether stopExpansion() ended it.
 *
 * @typedef {{added: number, stopped: boolean, largeFolder: boolean, limit: number, highest: boolean, error: string, canceled: boolean}} ExpandOutcome
 */

/** The message type of the row that says why a folder's children could not be listed. */
const LISTING_FAILED = "error";

/** The most changed folders listed again one by one from the inside out, see `refreshFolders()`. */
const FOLDERS_LISTED_SINGLY = 8;

/**
 * The row an opened folder shows when its children could not be listed: the server's reason,
 * drawn as the tree's other message rows are.
 *
 * @param {string} path
 * @param {number} depth
 * @param {string} reason
 * @returns {GridRow}
 */
export function listingFailedRow(path, depth, reason) {
    return {
        id: `message:${LISTING_FAILED}:${path}`,
        kind: "message",
        attrs: {parent_path: path, depth, message_type: LISTING_FAILED},
        cells: [`<span class="filter-empty-icon" aria-hidden="true"><i class="${iconClasses("error-alert")}"></i></span>${escapeHtml(reason)}`],
    };
}

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 */

/**
 * The rows of a tree and which folders are open, with no page in it. Rows arrive in the
 * order the server lists them, each naming its parent folder, and a folder's children are
 * kept in that order.
 */
export class TreeModel {
    /** @param {GridRow[]} rows */
    constructor(rows) {
        /** @type {GridRow[]} */
        this.roots = [];
        /** Each loaded folder's direct children, by the folder's path. @type {Map<string, GridRow[]>} */
        this.children = new Map();
        /** @type {Map<string, GridRow>} */
        this.folders = new Map();
        /** @type {Set<string>} */
        this.open = new Set();
        this.add(rows, null);
    }

    /**
     * Adds rows below a folder, or as roots when `parent` is null. A row whose parent folder
     * is among the rows goes below it, which is how a pre-expanded folder's descendants
     * arrive. A folder the server sent open opens.
     *
     * @param {GridRow[]} rows
     * @param {string | null} parent
     * @param {boolean} [more] whether the rows follow those the folder already holds, as the
     *   next part of an Expand All does, rather than taking their place
     */
    add(rows, parent, more = false) {
        if (parent !== null && !(more && this.children.has(parent))) {
            this.children.set(parent, []);
        }
        for (const row of rows) {
            if (row.kind === "folder") {
                const path = String(row.id);
                this.folders.set(path, row);
                if (row.attrs.expanded) {
                    this.open.add(path);
                    this.children.set(path, this.children.get(path) || []);
                }
            }
            const parentPath = String(row.attrs.parent_path ?? "");
            const below = this.children.get(parentPath);
            if (below && (parentPath === parent || this.folders.has(parentPath))) {
                below.push(row);
            } else {
                this.roots.push(row);
            }
        }
    }

    /**
     * Puts a fresh copy of a row in place of the one with its id, wherever the tree holds it,
     * so the next opening or closing shows the copy. Returns whether the tree held the row.
     *
     * @param {GridRow} row
     */
    replace(row) {
        const wanted = String(row.id);
        let replaced = false;
        for (const rows of [this.roots, ...this.children.values()]) {
            const index = rows.findIndex((held) => String(held.id) === wanted);
            if (index >= 0) {
                rows[index] = row;
                replaced = true;
            }
        }
        if (row.kind === "folder" && this.folders.has(wanted)) {
            this.folders.set(wanted, row);
        }
        return replaced;
    }

    /**
     * Whether a folder's children are loaded. A listing that came back empty, or failed and
     * holds only the row saying why, counts as not loaded, so opening the folder again asks again.
     *
     * @param {string} path
     */
    loaded(path) {
        return (this.children.get(path) || []).some((row) => row.attrs.message_type !== LISTING_FAILED);
    }

    /** @param {string} path */
    isOpen(path) {
        return this.open.has(path);
    }

    /**
     * Closes a folder and every folder inside it that is loaded.
     *
     * @param {string} path
     * @returns {string[]} the folders that closed
     */
    close(path) {
        /** @type {string[]} */
        const closed = [];
        const walk = (/** @type {string} */ folder) => {
            if (this.open.delete(folder)) {
                closed.push(folder);
            }
            for (const child of this.children.get(folder) || []) {
                if (child.kind === "folder") {
                    walk(String(child.id));
                }
            }
        };
        walk(path);
        return closed;
    }

    /**
     * Forgets what is loaded below a folder, so a fresh listing of everything under it takes
     * its place whole.
     *
     * @param {string} path
     */
    forget(path) {
        const walk = (/** @type {string} */ folder) => {
            for (const child of this.children.get(folder) || []) {
                if (child.kind === "folder") {
                    const childPath = String(child.id);
                    walk(childPath);
                    this.children.delete(childPath);
                    this.open.delete(childPath);
                    this.folders.delete(childPath);
                }
            }
        };
        walk(path);
    }

    /**
     * Lets go of a folder that left the tree, with all that was loaded below it, so a folder that
     * comes back at its path later is listed afresh.
     *
     * @param {string} path
     */
    drop(path) {
        this.forget(path);
        this.children.delete(path);
        this.open.delete(path);
        this.folders.delete(path);
    }

    /**
     * The rows the grid shows: each root, and below each open folder its children, in order.
     *
     * @returns {GridRow[]}
     */
    shown() {
        /** @type {GridRow[]} */
        const out = [];
        const walk = (/** @type {GridRow[]} */ rows) => {
            for (const row of rows) {
                out.push(row);
                if (row.kind === "folder" && this.open.has(String(row.id))) {
                    walk(this.children.get(String(row.id)) || []);
                }
            }
        };
        walk(this.roots);
        return out;
    }
}

/**
 * The open state of the last tree a sort drew again, by folder path, which the next tree
 * restores once: a folder recorded open opens, fetching its children in the new sort, and one
 * recorded closed closes where the server sent it open. A folder recorded with a number was
 * opened whole by Expand All, and expands again in one request, as far as that many rows.
 *
 * @type {Map<string, boolean | number> | null}
 */
let kept = null;

/** @type {WeakMap<MediaGrid, GridTree>} */
const trees = new WeakMap();

/**
 * One grid's tree: its model, the folders it is fetching, and what the grid's first block
 * names for a children request.
 */
export class GridTree {
    /**
     * @param {MediaGrid} grid
     * @param {{library_id?: number, column_preset_id?: string}} context
     * @param {Map<string, boolean | number> | null} restore
     */
    constructor(grid, context, restore) {
        this.grid = grid;
        this.context = context;
        this.model = new TreeModel(grid.allRows() || []);
        /** @type {Set<string>} */
        this.fetching = new Set();
        /** The open folders being listed again, and those a change asked for again meanwhile. */
        this.relisting = new Set();
        /** @type {Set<string>} */
        this.relistAgain = new Set();
        /**
         * The folders Expand All opened whole, with the rows it added, until a folder in one of
         * them closes. A sort expands each again in one request.
         *
         * @type {Map<string, number>}
         */
        this.expandedWhole = new Map();
        /**
         * The Expand Alls loading their parts, each with what stops it.
         *
         * @type {Set<{path: string, controller: AbortController}>}
         */
        this.expansions = new Set();
        /** How many times stopExpansion() ran, which tells Expand All of the whole tree to stop. */
        this.stops = 0;
        this.restore = restore;
        this.markClosed([...this.model.folders.keys()].filter((path) => !this.model.isOpen(path)));
        this.applyRestore([...this.model.folders.keys()]);
        grid.onListRefresh((ids, folders = []) => {
            if (folders.length > 0) {
                void this.refreshFolders(folders, ids ?? []);
            } else {
                this.refresh(ids);
            }
        });
        // A row the grid replaces, such as a folder Check Files on Disk marks missing, stays
        // replaced when a folder opens or closes and the grid takes the tree's rows again.
        grid.onReplace((row) => this.model.replace(row));
        document.body?.addEventListener("ctx:pathRenamed", (event) => {
            const detail = /** @type {CustomEvent} */ (event).detail || {};
            if (detail.kind === "folder") {
                this.renamed(String(detail.folderPath || ""), String(detail.newName || ""));
            }
        }, {signal: grid.signal});
    }

    /**
     * Keeps an open folder open through a rename, with the folders open in it. The rename's
     * run settling lists the parent again, which names the folder by its new path, and the
     * folders recorded here open as that listing and their own arrive.
     *
     * @param {string} path the folder's path before the rename
     * @param {string} newName
     */
    renamed(path, newName) {
        const cut = toForwardSlashes(path).lastIndexOf("/");
        if (cut < 0 || newName === "" || !this.model.isOpen(path)) {
            return;
        }
        const renamedPath = path.slice(0, cut + 1) + newName;
        const restore = this.restore || new Map();
        for (const open of this.model.open) {
            if (open === path) {
                restore.set(renamedPath, true);
            } else if (open.startsWith(path) && toForwardSlashes(open).charAt(path.length) === "/") {
                restore.set(renamedPath + open.slice(path.length), true);
            }
        }
        this.restore = restore;
    }

    /**
     * Lists again the folders that hold rows which changed on the server: the folders of the
     * rows named, or of the rows on screen for a reload. An open folder is fetched again, in
     * place, with the folders open in it kept open. A closed one forgets its listing, so
     * opening it asks again. A root row has no folder in the tree and is left as it is.
     *
     * @param {string[] | null} ids
     */
    refresh(ids) {
        /** @type {Set<string>} */
        const folders = new Set();
        for (const row of ids === null ? this.rowsOnScreen() : this.rowsById(ids)) {
            const parent = String(row.attrs.parent_path ?? "");
            if (this.model.children.has(parent)) {
                folders.add(parent);
            }
        }
        for (const path of folders) {
            if (this.model.isOpen(path)) {
                void this.relist(path);
            } else {
                this.model.children.delete(path);
            }
        }
    }

    /**
     * Lists the folders again that files left or came to, and the folders above a folder that may
     * have gone or come, because only the listing of the folder above says whether its row stays.
     * A few folders are listed from the inside out, as far as the first that still holds
     * something. Many are listed from the outside in, so one listing of a library takes out every
     * folder a run emptied in it.
     *
     * @param {string[]} folders
     * @param {string[]} ids the files that went, whose folders are among them
     * @returns {Promise<void>}
     */
    async refreshFolders(folders, ids) {
        const changed = new Set([...folders, ...this.rowsById(ids).map((row) => String(row.attrs.parent_path ?? "")).filter((path) => path !== "")]);
        const going = new Set([...ids, ...foldersAndAbove(changed)]);
        const handOn = holdFocus(this.grid, going);
        if (changed.size <= FOLDERS_LISTED_SINGLY) {
            for (const folder of changed) {
                let path = toForwardSlashes(folder).replace(/\/+$/, "");
                let done = false;
                while (!done && path !== "" && !this.grid.signal.aborted) {
                    done = this.model.isOpen(path) && await this.relist(path) > 0;
                    path = path.slice(0, Math.max(0, path.lastIndexOf("/")));
                }
            }
        } else {
            const byDepth = [...going].filter((path) => this.model.isOpen(path)).sort((left, right) => left.length - right.length);
            for (const path of byDepth) {
                // A listing above may have taken the folder out, or the reader closed it meanwhile.
                if (this.model.isOpen(path) && !this.grid.signal.aborted) {
                    await this.relist(path);
                }
            }
        }
        for (const path of going) {
            if (!this.model.isOpen(path)) {
                // A closed folder lists its children afresh when it is opened.
                this.model.forget(path);
                this.model.children.delete(path);
            }
        }
        handOn((id) => this.grid.indexOfId(id) >= 0);
    }

    /** @returns {GridRow[]} */
    rowsOnScreen() {
        const {first, count} = this.grid.visibleRange();
        /** @type {GridRow[]} */
        const rows = [];
        for (let index = first; index < first + count; index++) {
            const row = this.grid.rowAt(index);
            if (row !== null) {
                rows.push(row);
            }
        }
        return rows;
    }

    /**
     * The rows of the tree with these ids, shown or not.
     *
     * @param {string[]} ids
     * @returns {GridRow[]}
     */
    rowsById(ids) {
        const wanted = new Set(ids);
        /** @type {GridRow[]} */
        const rows = [];
        for (const list of [this.model.roots, ...this.model.children.values()]) {
            for (const row of list) {
                if (wanted.has(String(row.id))) {
                    rows.push(row);
                }
            }
        }
        return rows;
    }

    /**
     * Fetches an open folder's children again and puts them in place of the ones it had. One
     * listing of a folder runs at a time, and a change that comes during it lists it once more.
     * The first row on screen that stays keeps its place, and with none the next row takes the top.
     *
     * @param {string} path
     * @returns {Promise<number>} how many rows the folder holds now, or 1 when no listing says
     */
    async relist(path) {
        if (this.fetching.has(path)) {
            return 1;
        }
        if (this.relisting.has(path)) {
            this.relistAgain.add(path);
            return 1;
        }
        const folder = this.model.folders.get(path);
        this.relisting.add(path);
        let rows = null;
        try {
            rows = (await this.fetchChildren(path, (Number(folder?.attrs.depth) || 1) + 1)).rows;
        } finally {
            this.relisting.delete(path);
        }
        if (rows !== null && !this.grid.signal.aborted && this.model.isOpen(path)) {
            // A folder the reader closed stays closed, though the server sends it open.
            const closed = rows
                .filter((row) => row.kind === "folder" && this.model.folders.has(String(row.id)) && !this.model.isOpen(String(row.id)))
                .map((row) => String(row.id));
            const listed = new Set(rows.map((row) => String(row.id)));
            for (const row of this.model.children.get(path) || []) {
                if (row.kind === "folder" && !listed.has(String(row.id))) {
                    this.model.drop(String(row.id));
                }
            }
            this.model.add(rows, path);
            closed.forEach((child) => this.model.open.delete(child));
            const children = rows.filter((row) => row.kind === "folder").map((row) => String(row.id));
            this.markClosed(children.filter((child) => !this.model.isOpen(child)));
            const shown = this.model.shown();
            const staying = new Set(shown.map((row) => String(row.id)));
            const best = this.grid.anchorCandidates().find(({row}) => staying.has(String(row.id)));
            this.grid.setRows(shown, {keep: best?.row.id, offset: best?.offset, added: rows});
            this.applyRestore(children);
        }
        if (this.relistAgain.delete(path)) {
            return this.relist(path);
        }

        return rows === null ? 1 : rows.length;
    }

    /**
     * Opens a closed folder or closes an open one.
     *
     * @param {number | string} id the folder's path
     * @returns {boolean} whether the folder is a folder of this tree
     */
    toggle(id) {
        const path = String(id);
        if (!this.model.folders.has(path)) {
            return false;
        }
        if (this.model.isOpen(path)) {
            this.close(path);
        } else {
            void this.open(path);
        }
        return true;
    }

    /** @param {string} path */
    close(path) {
        if (this.isExpanding()) {
            this.stopExpansion(path);
        }
        for (const whole of [...this.expandedWhole.keys()]) {
            if (whole === path || whole.startsWith(path + "/") || path.startsWith(whole + "/")) {
                this.expandedWhole.delete(whole);
            }
        }
        this.markClosed(this.model.close(path));
        this.grid.setRows(this.model.shown(), {keep: path});
    }

    /**
     * Opens a folder, fetching its children when they are not loaded. A folder whose children
     * could not be listed opens to one row saying why, and opening it again asks again.
     *
     * @param {string} path
     * @returns {Promise<void>}
     */
    async open(path) {
        if (this.model.loaded(path)) {
            this.model.open.add(path);
            this.grid.store.set(path, {collapsed: false});
            this.grid.setRows(this.model.shown(), {keep: path});
            return;
        }
        if (this.fetching.has(path)) {
            return;
        }
        const folder = this.model.folders.get(path);
        const depth = (Number(folder?.attrs.depth) || 1) + 1;
        this.fetching.add(path);
        let listing;
        try {
            listing = await this.fetchChildren(path, depth);
        } finally {
            this.fetching.delete(path);
        }
        if (this.grid.signal.aborted) {
            return;
        }
        const rows = listing.rows ?? [listingFailedRow(path, depth, listing.error)];
        this.model.add(rows, path);
        this.model.open.add(path);
        this.grid.store.set(path, {collapsed: false});
        const folders = rows.filter((row) => row.kind === "folder").map((row) => String(row.id));
        this.markClosed(folders.filter((child) => !this.model.isOpen(child)));
        this.grid.setRows(this.model.shown(), {keep: path, added: rows});
        this.applyRestore(folders);
    }

    /**
     * @param {string} path
     * @param {number} depth the depth of the folder's children
     * @returns {Promise<{rows: GridRow[] | null, error: string}>} the children, or null with
     *   the reason the server gave when the request failed
     */
    async fetchChildren(path, depth) {
        const params = this.listingParams(path, depth);
        const result = await requestJson("/ui/media/tree/rows?" + params.toString(), {
            headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
            signal: this.grid.signal,
        });
        if (!result.ok || !Array.isArray(result.data?.data?.rows)) {
            log.warning("A folder's children could not be listed: " + path, result.message || result.status);
            // A request that never reached the server has no reason of its own to give.
            const reason = result.data === null ? "" : result.message;
            return {rows: null, error: reason || "The folder could not be listed."};
        }
        return {rows: /** @type {GridRow[]} */ (result.data.data.rows), error: ""};
    }

    /**
     * Expand All for one folder: the folder and every folder under it open, part after part, as
     * far as the server's row limit, or `room` rows when fewer. The first part takes the place
     * of what the folder held, and each next part follows it, so the rows stay in the tree's
     * order. stopExpansion() ends it at once and drops the part in flight, and the parts that
     * arrived before stay open.
     *
     * @param {string} path
     * @param {number} [room] the most rows to add, when fewer than the server's own limit
     * @param {(progress: {added: number, planned: number, more: boolean}) => void} [onPart] called
     *   after each part arrives, with the rows added so far, the rows the whole expansion adds,
     *   and whether another part follows
     * @returns {Promise<ExpandOutcome | null>} what it added, or null when the folder is not this
     *   tree's, is being listed already, or the grid went away
     */
    async expandAll(path, room, onPart) {
        if (!this.model.folders.has(path) || this.fetching.has(path)) {
            return null;
        }
        const folder = this.model.folders.get(path);
        const depth = (Number(folder?.attrs.depth) || 1) + 1;
        const expansion = {path, controller: new AbortController()};
        const signal = expansion.controller.signal;
        const unlink = () => expansion.controller.abort();
        this.grid.signal.addEventListener("abort", unlink, {once: true});
        this.expansions.add(expansion);
        this.fetching.add(path);
        /** @type {ExpandOutcome} */
        const outcome = {added: 0, stopped: false, largeFolder: false, limit: 0, highest: false, error: "", canceled: false};
        /** @type {Set<string>} */
        const seen = new Set();
        try {
            for (let part = 0, parts = 1; part < parts; part++) {
                const answer = await this.fetchExpansion(path, depth, room, part, signal);
                if (this.grid.signal.aborted) {
                    return null;
                }
                if (signal.aborted) {
                    outcome.canceled = true;
                    break;
                }
                if (answer.rows === null) {
                    outcome.error = answer.error;
                    break;
                }
                // A row a part repeats, because a scan moved the folders between two parts,
                // shows once.
                const rows = answer.rows.filter((row) => !seen.has(String(row.id)));
                rows.forEach((row) => seen.add(String(row.id)));
                if (part === 0) {
                    this.model.forget(path);
                }
                this.model.add(rows, path, part > 0);
                this.model.open.add(path);
                const folders = rows.filter((row) => row.kind === "folder").map((row) => String(row.id));
                this.grid.store.setMany([path, ...folders.filter((child) => this.model.isOpen(child))], {collapsed: false});
                this.markClosed(folders.filter((child) => !this.model.isOpen(child)));
                // The first part keeps the folder in place, and a later one the row at the top,
                // so a reader who scrolls while the parts load stays where they are.
                const top = part === 0 ? null : this.grid.rowAt(this.grid.visibleRange().first);
                this.grid.setRows(this.model.shown(), {keep: top === null ? path : top.id, added: rows});
                outcome.added += rows.length;
                outcome.stopped = answer.stopped;
                outcome.largeFolder = answer.largeFolder;
                outcome.limit = answer.limit;
                outcome.highest = answer.highest;
                parts = answer.parts;
                onPart?.({added: outcome.added, planned: answer.planned, more: part + 1 < parts});
            }
        } finally {
            this.fetching.delete(path);
            this.grid.signal.removeEventListener("abort", unlink);
            this.expansions.delete(expansion);
        }
        if (outcome.added > 0) {
            this.expandedWhole.set(path, outcome.added);
        }
        return outcome;
    }

    /**
     * Expand All for the whole tree: each root in turn, within the row limit between them all.
     * It stops at the first root that does not fit, and at stopExpansion().
     *
     * @param {(progress: {added: number, planned: number, more: boolean}) => void} [onPart] called
     *   after each part arrives, with the rows added so far over every root, the rows the whole
     *   tree adds once the last root is expanding or 0 before, and whether more may follow
     * @returns {Promise<ExpandOutcome>}
     */
    async expandEverything(onPart) {
        /** @type {ExpandOutcome} */
        const outcome = {added: 0, stopped: false, largeFolder: false, limit: 0, highest: false, error: "", canceled: false};
        const stops = this.stops;
        const roots = this.model.roots.filter((root) => root.kind === "folder");
        for (const [index, root] of roots.entries()) {
            const room = outcome.limit > 0 ? outcome.limit - outcome.added : undefined;
            if (room !== undefined && room <= 0) {
                outcome.stopped = true;
                break;
            }
            const before = outcome.added;
            const last = index === roots.length - 1;
            // The rows the whole tree adds are known once the last root's first part arrives.
            const answer = await this.expandAll(String(root.id), room, (progress) => onPart?.({
                added: before + progress.added,
                planned: last ? before + progress.planned : 0,
                more: progress.more || !last,
            }));
            if (answer !== null) {
                outcome.added += answer.added;
            }
            if (this.stops !== stops) {
                outcome.canceled = true;
                break;
            }
            if (answer === null) {
                continue;
            }
            if (answer.error !== "") {
                return {...outcome, error: answer.error};
            }
            outcome.limit = answer.limit;
            outcome.highest = answer.highest;
            if (answer.stopped) {
                outcome.stopped = true;
                outcome.largeFolder = answer.largeFolder;
                break;
            }
        }
        return outcome;
    }

    /** Whether an Expand All is loading its parts. */
    isExpanding() {
        return this.expansions.size > 0;
    }

    /**
     * Stops every Expand All that is loading, or only those of a folder, of a folder inside it,
     * or of a folder around it. The part in flight is dropped, and the parts that arrived stay.
     *
     * @param {string} [path]
     */
    stopExpansion(path) {
        this.stops += 1;
        for (const expansion of this.expansions) {
            const running = expansion.path;
            if (path === undefined || running === path || running.startsWith(path + "/") || path.startsWith(running + "/")) {
                expansion.controller.abort();
            }
        }
    }

    /**
     * Collapse All: every Expand All that is loading stops, every folder closes, the roots too,
     * and the root that held the top row stays where it was on screen.
     */
    collapseAll() {
        this.stopExpansion();
        const top = this.grid.rowAt(this.grid.visibleRange().first);
        const topPath = top === null ? "" : top.kind === "folder" ? String(top.id) : String(top.attrs.parent_path ?? "");
        const holder = this.model.roots.find((root) => topPath === String(root.id) || topPath.startsWith(String(root.id) + "/"));
        /** @type {string[]} */
        const closed = [];
        for (const root of this.model.roots) {
            if (root.kind === "folder") {
                closed.push(...this.model.close(String(root.id)));
            }
        }
        this.markClosed(closed);
        this.expandedWhole.clear();
        this.grid.setRows(this.model.shown(), holder ? {keep: holder.id} : {});
    }

    /**
     * @param {string} path
     * @param {number} depth the depth of the folder's children
     * @param {number | undefined} room
     * @param {number} part which part of the expansion, from 0
     * @param {AbortSignal} signal
     * @returns {Promise<{rows: GridRow[] | null, stopped: boolean, largeFolder: boolean, limit: number, highest: boolean, planned: number, parts: number, error: string}>}
     */
    async fetchExpansion(path, depth, room, part, signal) {
        const params = this.listingParams(path, depth);
        if (room !== undefined) {
            params.set("room", String(Math.max(1, Math.floor(room))));
        }
        if (part > 0) {
            params.set("part", String(part));
        }
        const result = await requestJson("/ui/media/tree/expand?" + params.toString(), {
            headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
            signal,
        });
        const data = result.data?.data;
        if (!result.ok || !Array.isArray(data?.rows)) {
            if (!signal.aborted) {
                log.warning("A folder could not be expanded: " + path, result.message || result.status);
            }
            const reason = result.data === null ? "" : result.message;
            return {rows: null, stopped: false, largeFolder: false, limit: 0, highest: false, planned: 0, parts: 0, error: reason || "The folder could not be expanded."};
        }
        return {
            rows: /** @type {GridRow[]} */ (data.rows),
            stopped: data.stopped === true,
            largeFolder: data.stopped_at_large_folder === true,
            limit: Number(data.limit) || 0,
            highest: data.limit_highest === true,
            planned: Number(data.rows_planned) || 0,
            parts: Math.max(1, Number(data.parts) || 1),
            error: "",
        };
    }

    /**
     * The query a listing of a folder's children sends: the table's filters and the folder.
     *
     * @param {string} path
     * @param {number} depth
     */
    listingParams(path, depth) {
        const params = collectFilterParams();
        params.set("path", path);
        params.set("depth", String(depth));
        if (this.context.library_id) {
            params.set("library_id", String(this.context.library_id));
        }
        if (this.context.column_preset_id) {
            params.set("column_preset_id", this.context.column_preset_id);
        }
        return params;
    }

    /** @param {string[]} paths */
    markClosed(paths) {
        if (paths.length > 0) {
            this.grid.store.setMany(paths, {collapsed: true});
        }
    }

    /**
     * Opens or closes the folders a sort or a rename recorded, among those just listed. A
     * folder it opens comes back here with its children, which reaches the folders nested in it.
     *
     * @param {string[]} paths
     */
    applyRestore(paths) {
        const restore = this.restore;
        if (restore === null) {
            return;
        }
        for (const path of paths) {
            const wasOpen = restore.get(path);
            if (wasOpen === undefined) {
                continue;
            }
            restore.delete(path);
            if (typeof wasOpen === "number") {
                // One request stands for the folders it held, which open with it.
                for (const inside of [...restore.keys()]) {
                    if (inside.startsWith(path + "/")) {
                        restore.delete(inside);
                    }
                }
                void this.expandAll(path, wasOpen);
            } else if (wasOpen && !this.model.isOpen(path)) {
                void this.open(path);
            } else if (!wasOpen && this.model.isOpen(path)) {
                this.close(path);
            }
        }
    }
}

/**
 * The tree of a grid, or null when the grid is not the tree view's list.
 *
 * @param {MediaGrid} grid
 * @returns {GridTree | null}
 */
export function treeFor(grid) {
    return trees.get(grid) || null;
}

/**
 * Records the open state of the tree the page shows, so the tree a sort draws next keeps it.
 * A grid that is no tree records nothing.
 *
 * @param {MediaGrid | null} grid
 */
export function keepTreeAcrossReload(grid) {
    const tree = grid ? treeFor(grid) : null;
    if (!tree) {
        kept = null;
        return;
    }
    /** @type {Map<string, boolean | number>} */
    const state = new Map([...tree.model.folders.keys()].map((path) => [path, tree.model.isOpen(path)]));
    for (const [path, rows] of tree.expandedWhole) {
        state.set(path, rows);
    }
    kept = state;
}

/** How long an Expand All runs before its toast shows how far it got, so a quick one shows none. */
export const EXPAND_PROGRESS_DELAY_MS = 600;

/**
 * Runs Expand All on a folder of the page's tree, or on the whole tree, and says when it
 * stopped at its limit or failed. While it loads, Escape stops it, and once it has run for a
 * moment with more parts to come, a toast shows how far it got with a Stop button. A grid that
 * is no tree does nothing.
 *
 * @param {MediaGrid | null} grid
 * @param {string | null} path the folder, or null for every root
 * @returns {Promise<void>}
 */
export async function expandAllInTree(grid, path) {
    const tree = grid ? treeFor(grid) : null;
    if (!tree) {
        return;
    }
    let stoppedByReader = false;
    const stop = () => {
        stoppedByReader = true;
        tree.stopExpansion();
    };
    const layer = pushLayer({dismiss: stop});
    const started = performance.now();
    /** @type {HTMLElement | null} */
    let progress = null;
    /** @param {{added: number, planned: number, more: boolean}} state */
    const onPart = (state) => {
        if (!state.more || performance.now() - started < EXPAND_PROGRESS_DELAY_MS) {
            return;
        }
        const message = state.planned > 0
            ? `Expand All has opened ${formatCount(state.added)} of ${formatCount(state.planned)} rows. Press Escape to stop it.`
            : `Expand All has opened ${formatCount(state.added)} rows so far. Press Escape to stop it.`;
        if (progress === null) {
            progress = toast.info(message, {timeoutMs: 0, placement: "stack", action: {label: "Stop", onClick: stop}});
        } else {
            const text = progress.querySelector(".toast__msg");
            if (text) {
                text.textContent = message;
            }
        }
    };
    let outcome;
    try {
        outcome = path === null ? await tree.expandEverything(onPart) : await tree.expandAll(path, undefined, onPart);
    } finally {
        layer.release();
        if (progress !== null) {
            dismissToast(progress);
        }
    }
    if (outcome === null) {
        return;
    }
    if (outcome.error !== "") {
        toast.error(`Could not expand the folder. ${outcome.error}`);
    } else if (outcome.canceled) {
        // Collapse All stops it too, and closes what it opened, which needs no word.
        if (stoppedByReader) {
            toast.info(outcome.added > 0 ? `Expand All stopped after ${formatCount(outcome.added)} rows.` : "Expand All stopped before it opened any folders.");
        }
    } else if (outcome.largeFolder) {
        toast.info(`Expand All stopped at a folder that holds more than ${formatCount(EXPAND_PART_ROWS)} files of its own, which it does not open whatever the row limit. Folder View lists every file.`);
    } else if (outcome.stopped && outcome.highest) {
        toast.info(`Expand All stopped at ${formatCount(outcome.limit)} rows, the highest row limit it offers. Folder View lists every file.`);
    } else if (outcome.stopped) {
        toast.info(`Expand All stopped at ${formatCount(outcome.limit)} rows, its row limit. To open more, raise the Expand All Row Limit in the Tree View section of the table options.`);
    }
}

/** Whether the tree rows take every grid the page builds yet. */
let bound = false;

/** Makes every tree view grid the page builds from now on a tree. */
export function initGridTree() {
    if (!bound) {
        bound = true;
        onMediaGrid(wireTree);
    }
}

/**
 * Makes a grid a tree when it is the tree view's list. The open state a sort recorded is
 * used once, by the first tree after it.
 *
 * @param {MediaGrid} grid
 */
export function wireTree(grid) {
    if (!grid.listMode || grid.shell.dataset.view !== "tree") {
        return;
    }
    const restore = kept;
    kept = null;
    trees.set(grid, new GridTree(grid, grid.listContext || {}, restore));
}
