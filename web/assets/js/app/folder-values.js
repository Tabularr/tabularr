/**
 * What the files of each folder share, on the folder rows of Folder view.
 *
 * A block of rows arrives without the values, so opening a view and scrolling wait for none. Once
 * scrolling has rested for REST_MS, one request asks for the folders in view that have none yet. A
 * folder whose rows came again, or one of whose files a live update replaced, is asked again and
 * keeps what it shows until the answer comes. A tab has at most one request out. While Show Folder
 * Values is off, which the table wrapper's data-folder-values says, nothing is bound, so no request
 * goes out and the grid's folderValues stays null, which shows each folder row with its name alone.
 * The switch refreshes the table, which builds the grid again.
 */

import {createLogger} from "app/debug";
import {requestJson} from "app/json-request";
import {onMediaGrid} from "app/media-grid";

const log = createLogger("folder-values", "What the files of a folder share, on its row");

/** How long scrolling rests before the folders in view are asked about. */
export const REST_MS = 120;

/** The most folders one request asks about, SettingsRegistry::FOLDER_VALUES_MAX on the server. */
export const FOLDERS_MAX = 100;

/** @typedef {import("app/media-grid").MediaGrid} MediaGrid */
/** @typedef {import("app/grid-blocks").GridRow} GridRow */

let installed = false;

/** Binds the folder values to every grid the page builds. */
export function installFolderValues() {
    if (!installed) {
        installed = true;
        onMediaGrid(bindFolderValues);
    }
}

/** @param {MediaGrid} grid */
export function bindFolderValues(grid) {
    const wrapper = grid.shell.closest("#media-table-wrapper");
    if (grid.shell.dataset.view !== "folder" || (wrapper instanceof HTMLElement && wrapper.dataset.folderValues === "0")) {
        return;
    }
    grid.folderValues = new Map();
    /** The folders whose values are to be read again. @type {Set<string>} */
    const stale = new Set();
    let timer = 0;
    /** The folders the request that is out asked about. @type {Set<string>} */
    let asked = new Set();
    let out = false;

    const schedule = () => {
        window.clearTimeout(timer);
        if (!grid.signal.aborted) {
            timer = window.setTimeout(ask, REST_MS);
        }
    };
    /** The folder rows in view whose values are to be read. @returns {GridRow[]} */
    const wanted = () => {
        const {first, count} = grid.visibleRange();
        /** @type {GridRow[]} */
        const rows = [];
        for (let index = first; index < first + count && rows.length < FOLDERS_MAX; index++) {
            const row = grid.rowAt(index);
            const path = row?.kind === "folder" ? String(row.attrs.path ?? "") : "";
            if (row && path !== "" && (stale.has(path) || !grid.folderValues?.has(path))) {
                rows.push(row);
            }
        }
        return rows;
    };
    const ask = async () => {
        const rows = out || grid.signal.aborted ? [] : wanted();
        const folders = rows.map((row) => String(row.attrs.path ?? ""));
        if (folders.length === 0) {
            return;
        }
        out = true;
        asked = new Set(folders);
        folders.forEach((path) => stale.delete(path));
        const result = await requestJson("/ui/media/folder-values?" + grid.params.toString(), {
            form: {folders: JSON.stringify(folders)},
            signal: grid.signal,
        });
        out = false;
        asked = new Set();
        if (grid.signal.aborted) {
            return;
        }
        if (!result.ok) {
            log.warning("The folders' values could not be read", {message: result.message});
            // The next scroll or change asks again.
            folders.forEach((path) => stale.add(path));
            return;
        }
        // A folder the answer leaves out has none.
        folders.forEach((path) => grid.folderValues?.set(path, {}));
        for (const {path, cells} of result.data?.data?.folders ?? []) {
            grid.folderValues?.set(String(path), cells);
        }
        grid.folderValuesChanged(rows);
        // More came into view, or a file changed, while the request was out.
        schedule();
    };

    grid.onRows((rows) => {
        for (const row of rows) {
            const path = String((row.kind === "folder" ? row.attrs.path : row.attrs.parent_path) ?? "");
            if (path !== "" && (asked.has(path) || grid.folderValues?.has(path))) {
                stale.add(path);
            }
        }
        schedule();
    });
    grid.onReplace((row) => {
        const path = String(row.attrs.parent_path ?? "");
        if (path !== "") {
            stale.add(path);
            schedule();
        }
    });
    grid.onSettle(schedule);
    grid.shell.addEventListener("scroll", schedule, {passive: true, signal: grid.signal});
    grid.signal.addEventListener("abort", () => window.clearTimeout(timer), {once: true});
    schedule();
}
