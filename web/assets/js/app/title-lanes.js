/**
 * The task state a card of the Posters view shows, which is the highest of its files' states.
 *
 * Events name files, and a card stands for a title whose files the page holds none of. app/row-status
 * keeps each file's state in the grid's store whether or not the grid holds its row, so this module
 * asks the server which title each of those files belongs to, a batch at a time, and keeps the
 * answers. A state the server has no title for shows on no card.
 */

import {requestJson} from "app/json-request";
import {onMediaGrid} from "app/media-grid";
import {laneStateOfStatus, LANE_STATES} from "app/row-status";

/** @typedef {import("app/media-grid").MediaGrid} MediaGrid */
/** @typedef {{state: string, files: number, icon: string}} TitleLane a state, how many files have one, and the icon of the run's task once it has a result */

/** The most files one request names, the server's `TITLE_FILES_MAX`. */
const FILES_PER_REQUEST = 500;

/** How long after an event the files' titles are asked for, so a burst is one request. */
const ASK_DELAY_MS = 250;

/** Files whose titles the page keeps, as app/row-status keeps the files it reached last. */
const KEPT_MAX = 20000;

/** How long a request that failed waits before it is asked again, doubled at each failure in a row. */
const RETRY_MS = 2000;
const RETRY_MAX_MS = 60000;

/** Each file's title folder, or "" for a file of no title. @type {Map<string, string>} */
const folders = new Map();

/** The state each title shows, by its folder, and the store it was read from. */
let shown = /** @type {Map<string, TitleLane>} */ (new Map());

/**
 * The state a title's card shows, or null.
 *
 * @param {MediaGrid} grid
 * @param {string} folder
 * @returns {TitleLane | null}
 */
export function laneOfTitle(grid, folder) {
    return grid.signal.aborted ? null : shown.get(folder) ?? null;
}

/**
 * Reads the store's file states into one state a title.
 *
 * @param {MediaGrid} grid
 * @returns {string[]} the files whose title is not known yet
 */
export function readTitleLanes(grid) {
    /** @type {Map<string, TitleLane>} */
    const next = new Map();
    /** @type {string[]} */
    const unknown = [];
    for (const [id, state] of grid.store.entries()) {
        const lane = state.lane === undefined ? null : laneStateOfStatus(state.lane);
        if (lane === null || !/^\d+$/.test(id)) {
            continue;
        }
        const folder = folders.get(id);
        if (folder === undefined) {
            unknown.push(id);
            continue;
        }
        if (folder === "") {
            continue;
        }
        const held = next.get(folder);
        const higher = held === undefined || LANE_STATES.indexOf(lane) < LANE_STATES.indexOf(held.state);
        next.set(folder, {state: higher ? lane : held.state, files: (held?.files ?? 0) + 1, icon: higher ? state.laneIcon ?? "" : held.icon});
    }
    shown = next;
    return unknown;
}

/** @param {MediaGrid} grid */
function bindTitleLanes(grid) {
    if (grid.shell.dataset.view !== "posters") {
        return;
    }
    let timer = 0;
    let asking = false;
    let failures = 0;
    const change = grid.store.onChange;
    let reading = false;
    const update = async () => {
        timer = 0;
        if (grid.signal.aborted || asking) {
            return;
        }
        const unknown = readTitleLanes(grid);
        if (unknown.length > 0) {
            asking = true;
            const part = unknown.slice(0, FILES_PER_REQUEST).map(Number);
            const result = await requestJson("/ui/media/title-folders", {json: {files: part}});
            asking = false;
            if (!result.ok) {
                // An answer that did not come says nothing of the files, so they are asked for again later.
                failures++;
                if (!grid.signal.aborted && timer === 0) {
                    timer = window.setTimeout(() => void update(), Math.min(RETRY_MAX_MS, RETRY_MS * 2 ** (failures - 1)));
                }
                return;
            }
            failures = 0;
            const answered = result.data?.data?.folders ?? {};
            for (const id of part) {
                // A file the server could not place is asked for once, so a purged one costs one request.
                folders.set(String(id), String(answered[id] ?? ""));
            }
            while (folders.size > KEPT_MAX) {
                folders.delete(/** @type {string} */ (folders.keys().next().value));
            }
            if (!grid.signal.aborted) {
                schedule();
            }
        }
        reading = true;
        grid.invalidate();
        reading = false;
    };
    const schedule = () => {
        if (timer === 0) {
            timer = window.setTimeout(() => void update(), ASK_DELAY_MS);
        }
    };
    grid.store.onChange = () => {
        change();
        if (!reading) {
            schedule();
        }
    };
    grid.signal.addEventListener("abort", () => window.clearTimeout(timer), {once: true});
    schedule();
}

/** Forgets what the page knows, for the tests. */
export function resetTitleLanesForTests() {
    folders.clear();
    shown = new Map();
}

/** Binds the cards' states to every Posters view the page builds. */
export function installTitleLanes() {
    onMediaGrid(bindTitleLanes);
}
