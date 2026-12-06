/**
 * The Move menu of the Edit Tracks action bar.
 *
 * It moves the kept selected tracks within their type in every file at once: First, Up
 * one, Down one and Last, each saying in how many files the tracks are there already. Swap
 * places trades the places of two selected tracks of one type in each file, and is offered
 * only while every file with a selected track holds exactly two of one type. A move ends
 * as a drag does, so the moved labels, the plan and Undo follow it with nothing of their own.
 */
import {countText, formatCount} from "app/count-formatter";
import {escapeHtml, isolate} from "app/core";
import {iconClasses} from "app/icons";
import {orderTracks} from "app/track-editor-model";
import {trackLabel} from "app/track-editor-ordering";
import {recordManualOrder} from "app/track-editor-state";
import {reorderDrawnRows} from "app/track-editor-view";

/** @typedef {import("app/track-editor-actions").ActionHost} ActionHost */
/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */
/** @typedef {import("app/track-editor-model").FileRecord} FileRecord */
/** @typedef {"first"|"up"|"down"|"last"} Move */
/** @typedef {{rows: TrackRecord[], selected: boolean[]}} TypeGroup */

/** @type {ReadonlyArray<{move: Move, label: string, icon: string, done: string, edge: string}>} */
const MOVES = Object.freeze([
    {move: "first", label: "First", icon: "move-first", done: "first", edge: "first"},
    {move: "up", label: "Up One", icon: "move-up", done: "up one", edge: "first"},
    {move: "down", label: "Down One", icon: "move-down", done: "down one", edge: "last"},
    {move: "last", label: "Last", icon: "move-last", done: "last", edge: "last"},
]);

/**
 * The order a move leaves one type's tracks in, as indexes into their current order. The
 * selected tracks keep their order among themselves, and a block already at the edge stays.
 *
 * @param {boolean[]} selected whether each track, in the current order, is selected
 * @param {Move} move
 * @returns {number[]}
 */
function movedOrder(selected, move) {
    const order = selected.map((_, index) => index);
    if (move === "first" || move === "last") {
        const chosen = order.filter((index) => selected[index]);
        const rest = order.filter((index) => !selected[index]);
        return move === "first" ? [...chosen, ...rest] : [...rest, ...chosen];
    }
    if (move === "up") {
        for (let i = 1; i < order.length; i++) {
            if (selected[order[i]] && !selected[order[i - 1]]) {
                [order[i - 1], order[i]] = [order[i], order[i - 1]];
            }
        }
    } else {
        for (let i = order.length - 2; i >= 0; i--) {
            if (selected[order[i]] && !selected[order[i + 1]]) {
                [order[i], order[i + 1]] = [order[i + 1], order[i]];
            }
        }
    }
    return order;
}

/** @param {number[]} order */
function isUnchanged(order) {
    return order.every((value, index) => value === index);
}

/**
 * The selected rows grouped by file, in display order.
 *
 * @param {TrackRecord[]} rows the kept selected tracks
 * @returns {Map<FileRecord, TrackRecord[]>}
 */
function byFile(rows) {
    /** @type {Map<FileRecord, TrackRecord[]>} */
    const files = new Map();
    rows.forEach((row) => {
        files.set(row.file, [...(files.get(row.file) || []), row]);
    });
    return files;
}

/**
 * The kept tracks of each type a file has a selected track of, in display order, with which
 * of them are selected. A removed track has no place, so it is no part of a group.
 *
 * @param {FileRecord} file @param {TrackRecord[]} chosen
 * @returns {TypeGroup[]}
 */
function typeGroups(file, chosen) {
    const types = [...new Set(chosen.map((row) => row.type))];
    const all = file.tracks.filter((row) => row.keep);
    return types.map((type) => {
        const rows = all.filter((row) => row.type === type);
        return {rows, selected: rows.map((row) => chosen.includes(row))};
    });
}

/**
 * What a move would do to the selection: how many files hold a selected track, how many of
 * them have the tracks there already, the groups it changes and how many selected tracks those
 * hold.
 *
 * @param {TrackRecord[]} rows the kept selected tracks @param {Move} move
 * @returns {{files: number, already: number, changes: Array<{rows: TrackRecord[], order: number[]}>, tracks: number}}
 */
function planMove(rows, move) {
    const files = byFile(rows);
    let already = 0;
    let tracks = 0;
    /** @type {Array<{rows: TrackRecord[], order: number[]}>} */
    const changes = [];
    files.forEach((chosen, file) => {
        let changed = false;
        typeGroups(file, chosen).forEach((group) => {
            const order = movedOrder(group.selected, move);
            if (!isUnchanged(order)) {
                changed = true;
                changes.push({rows: group.rows, order});
                tracks += group.selected.filter(Boolean).length;
            }
        });
        already += changed ? 0 : 1;
    });
    return {files: files.size, already, changes, tracks};
}

/**
 * The two selected tracks of each file, or null unless every file with a selected track holds
 * exactly two and both are of one type.
 *
 * @param {TrackRecord[]} rows the kept selected tracks
 * @returns {Array<[TrackRecord, TrackRecord]>|null}
 */
function swapPairs(rows) {
    const files = [...byFile(rows).values()];
    const fits = files.length > 0 && files.every((chosen) => chosen.length === 2 && chosen[0].type === chosen[1].type);
    return fits ? files.map((chosen) => /** @type {[TrackRecord, TrackRecord]} */ ([chosen[0], chosen[1]])) : null;
}

/** A track's label by its place, as A2. @param {TrackRecord} row */
function rowLabel(row) {
    const place = row.view.place ?? 0;
    return place > 0 ? trackLabel(row.type, place) : "";
}

/** The two labels every pair shares, as "A1 and A2", or "" where the files differ. @param {Array<[TrackRecord, TrackRecord]>} pairs */
function sharedPairLabel(pairs) {
    const names = new Set(pairs.map(([a, b]) => `${rowLabel(a)} and ${rowLabel(b)}`));
    const name = names.size === 1 ? [...names][0] : "";
    return name.startsWith(" ") || name.endsWith(" ") ? "" : name;
}

/**
 * Puts tracks of one file into the places they hold now, in a new order. The tracks of other
 * types and the removed tracks between them keep their places.
 *
 * @param {TrackRecord[]} rows @param {number[]} order
 */
function placeInSlots(rows, order) {
    if (rows.length === 0) {
        return;
    }
    const file = rows[0].file;
    const slots = rows.map((row) => file.tracks.indexOf(row));
    const tracks = [...file.tracks];
    slots.forEach((slot, index) => {
        tracks[slot] = rows[order[index]];
    });
    orderTracks(file, tracks.map((track) => track.identity));
}

/**
 * Ends a move as a drag ends, so the labels, the plan and the marks follow.
 *
 * @param {TrackRecord[]} moved the tracks that were moved
 */
function finishMove(moved) {
    const files = new Set(moved.map((row) => row.file));
    files.forEach((file) => reorderDrawnRows(file));
    recordManualOrder(files);
    document.dispatchEvent(new CustomEvent("edit-tracks:order-changed", {detail: {moved: true}}));
}

/** @param {string} text */
function noteHtml(text) {
    return text === "" ? "" : `<span class="menu-item-description">${escapeHtml(text)}</span>`;
}

/** @param {number} already @param {number} files @param {string} edge */
function alreadyText(already, files, edge) {
    if (already === 0) {
        return "";
    }
    if (already === files) {
        return files === 1 ? `Already ${edge}` : `Already ${edge} in every file`;
    }
    return `Already ${edge} in ${formatCount(already)} of ${countText(files, "file", "files")}`;
}

/** @param {Array<[TrackRecord, TrackRecord]>|null} pairs */
function swapText(pairs) {
    if (pairs === null) {
        return "Select two tracks of one type in each file";
    }
    const name = sharedPairLabel(pairs) || "The two tracks";
    return pairs.length === 1 ? `${name} trade places` : `${name} trade places in each of ${countText(pairs.length, "file", "files")}`;
}

/** @param {string} attribute @param {string} icon @param {string} label @param {string} note @param {boolean} disabled */
function itemHtml(attribute, icon, label, note, disabled) {
    return `<button type="button" class="menu-item${note !== "" ? " menu-item--described" : ""}" role="menuitem" ${attribute}${disabled ? " disabled" : ""}>`
        + `<i class="${escapeHtml(iconClasses(icon))} menu-item-icon" aria-hidden="true"></i>`
        + `<span class="menu-item-label">${escapeHtml(label)}${noteHtml(note)}</span></button>`;
}

/** Draws the menu into its element. @param {ActionHost} host */
function renderMoveMenu(host) {
    const rows = host.rows();
    const pairs = swapPairs(rows);
    const moves = MOVES.map((entry) => {
        const plan = planMove(rows, entry.move);
        return itemHtml(`data-et-move="${entry.move}"`, entry.icon, entry.label,
            alreadyText(plan.already, plan.files, entry.edge), plan.changes.length === 0);
    }).join("");
    host.panel.innerHTML = '<div class="menu-heading">Move Within Each Type</div>'
        + moves
        + '<div class="menu-sep" role="presentation"></div>'
        + itemHtml("data-et-swap", "swap-places", "Swap Places", swapText(pairs), pairs === null);
}

/** Moves the selection, or swaps it, as one Undo step. @param {Element} target @param {ActionHost} host */
function onMoveClick(target, host) {
    const item = target.closest("[data-et-move], [data-et-swap]");
    if (!(item instanceof HTMLButtonElement) || item.disabled) {
        return;
    }
    const rows = host.rows();
    host.close(true);
    if (item.hasAttribute("data-et-swap")) {
        const pairs = swapPairs(rows);
        if (pairs !== null) {
            const name = sharedPairLabel(pairs);
            host.run(() => {
                pairs.forEach((pair) => placeInSlots(pair, [1, 0]));
                finishMove(pairs.flat());
            }, name !== "" ? `Swapped ${isolate(name)} in ${countText(pairs.length, "file", "files")}` : `Swapped two tracks in ${countText(pairs.length, "file", "files")}`);
        }
        return;
    }
    const entry = MOVES.find((candidate) => candidate.move === item.getAttribute("data-et-move"));
    const plan = entry ? planMove(rows, entry.move) : null;
    if (!entry || !plan || plan.changes.length === 0) {
        return;
    }
    host.run(() => {
        plan.changes.forEach((change) => placeInSlots(change.rows, change.order));
        finishMove(plan.changes.flatMap((change) => change.rows));
    }, `Moved ${countText(plan.tracks, "track", "tracks")} ${entry.done}`);
}

export {movedOrder, onMoveClick, planMove, renderMoveMenu, swapPairs};
