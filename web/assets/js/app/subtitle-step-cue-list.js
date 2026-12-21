/**
 * How the list of cues of the Edit step of Edit Subtitles scrolls: to a row a person asked for, and
 * along with the video, a row at a time. Only the list itself scrolls, never the dialog or the page
 * around it, which `scrollIntoView()` would scroll as well.
 *
 * The list tells `app/subtitle-step-follow` when a person scrolls it, by the wheel, a finger, the
 * scroll bar, or a key, so it stops following the video. A scroll this module made, and one the
 * browser made because a row above changed its height, is nobody's and stops nothing.
 */

import {glide, movedByPerson} from "app/subtitle-step-follow";
import {tellGlides} from "app/subtitle-step-rows";

/**
 * @typedef {{row: HTMLElement | null, top: number, at: number}} Goal the row the list glides to, where the
 *   list has been since it was put somewhere last, and the exact place it was put at, because a browser
 *   keeps whole pixels
 */

/** @type {WeakMap<HTMLElement, Goal>} */
const goals = new WeakMap();

/** The keys that scroll a list, or move the focus to a row of it. */
const SCROLL_KEYS = ["ArrowUp", "ArrowDown", "PageUp", "PageDown", "Home", "End", " ", "Tab"];

/** How long after a key or a finger a scroll still counts as the person's, in milliseconds. */
const HAND = 500;

/** When a person last did what scrolls a list, and whether a pointer is held on one. */
let hand = -Infinity;
let holding = false;

/**
 * @param {HTMLElement} list
 * @returns {Goal}
 */
function goalOf(list) {
    const known = goals.get(list);
    if (known) {
        return known;
    }
    const goal = {row: null, top: list.scrollTop, at: list.scrollTop};
    goals.set(list, goal);
    return goal;
}

/**
 * Where the list must be scrolled to for a row: its center under the head of the table, or the
 * nearest place that shows the whole row.
 *
 * @param {HTMLElement} list
 * @param {HTMLElement} row
 * @param {"center" | "nearest"} where
 * @returns {{top: number, whole: boolean}} the place, and whether the whole row shows already
 */
function placeOf(list, row, where) {
    const head = list.querySelector("thead");
    const covered = head instanceof HTMLElement ? head.offsetHeight : 0;
    const box = row.getBoundingClientRect();
    const above = box.top - list.getBoundingClientRect().top - list.clientTop - covered;
    const room = list.clientHeight - covered;
    const below = above + box.height - room;
    const by = where === "center" && box.height < room ? above - (room - box.height) / 2 : above < 0 || box.height >= room ? above : Math.max(0, below);
    return {top: Math.max(0, Math.min(list.scrollTop + by, list.scrollHeight - list.clientHeight)), whole: above >= -0.5 && below <= 0.5};
}

/**
 * Scrolls the list to a row that is out of view or partly out of view, and leaves it where it is
 * when the whole row shows.
 *
 * @param {HTMLElement} list
 * @param {HTMLElement} row
 * @param {"center" | "nearest"} where
 * @returns {boolean} whether the list moved
 */
export function showRow(list, row, where) {
    const place = placeOf(list, row, where);
    const before = list.scrollTop;
    if (place.whole || Math.abs(place.top - before) < 1) {
        return false;
    }
    const goal = goalOf(list);
    list.scrollTop = place.top;
    goal.at = place.top;
    goal.top = list.scrollTop;
    goal.row = null;
    return true;
}

/**
 * Has the list glide until this row is at its center, or stops where it is with null.
 *
 * @param {HTMLElement} list
 * @param {HTMLElement | null} row
 */
export function glideToRow(list, row) {
    goalOf(list).row = row;
}

/**
 * The row the list glides to, which stays in the page until the list is there.
 *
 * @param {HTMLElement} list
 * @returns {HTMLElement | null}
 */
export function glidingTo(list) {
    return goals.get(list)?.row ?? null;
}

/**
 * Notes that the page scrolled the list by this much to keep its rows where they were, so it counts as
 * nobody's scroll and a glide goes on from there.
 *
 * @param {HTMLElement} list
 * @param {number} by in pixels
 */
export function scrolledByPage(list, by) {
    const goal = goalOf(list);
    goal.top += by;
    goal.at += by;
}

/**
 * Whether a person scrolled the list since it was put somewhere last.
 *
 * @param {HTMLElement} list
 * @returns {boolean}
 */
function scrolledByHand(list) {
    return (holding || performance.now() - hand < HAND) && Math.abs(list.scrollTop - goalOf(list).top) > 1;
}

/**
 * Moves the list by one frame towards the row it glides to. The browser tells of a scroll only after
 * the frame, when the glide has moved the list again, so a person's own scroll is looked for here. The
 * glide goes on from the exact place it reached, because the steps of a screen that draws many frames a
 * second are less than a pixel near the end, and a browser that keeps whole pixels would take none of them.
 *
 * @param {HTMLElement} list
 * @param {number} dt the time since the last frame, in milliseconds
 */
export function glideList(list, dt) {
    const goal = goalOf(list);
    if (goal.row === null || !goal.row.isConnected) {
        goal.row = null;
        return;
    }
    if (scrolledByHand(list)) {
        stop(list);
        return;
    }
    const top = placeOf(list, goal.row, "center").top;
    const left = glide((list.scrollTop === goal.top ? goal.at : list.scrollTop) - top, dt);
    goal.at = top + left;
    list.scrollTop = goal.at;
    goal.top = list.scrollTop;
    if (left === 0) {
        goal.row = null;
    }
}

/**
 * The Edit step's list an event happened in, or null.
 *
 * @param {EventTarget | null} target
 * @returns {HTMLElement | null}
 */
function listAt(target) {
    const list = target instanceof Element ? target.closest("#subtitle-manager [data-edit-table]") : null;
    return list instanceof HTMLElement ? list : null;
}

/**
 * Leaves the list where a person scrolled it, until the next row it is told to glide to.
 *
 * @param {HTMLElement} list
 */
function stop(list) {
    Object.assign(goalOf(list), {row: null, top: list.scrollTop, at: list.scrollTop});
    const root = list.closest("#subtitle-manager");
    if (root instanceof HTMLElement) {
        movedByPerson(root);
    }
}

document.addEventListener("wheel", (event) => {
    const list = event.ctrlKey ? null : listAt(event.target);
    const down = event.deltaY > 0;
    if (list && event.deltaY !== 0 && (down ? list.scrollTop < list.scrollHeight - list.clientHeight - 1 : list.scrollTop > 0)) {
        stop(list);
    }
}, {capture: true, passive: true});

document.addEventListener("pointerdown", (event) => {
    holding = listAt(event.target) !== null;
}, true);

for (const name of ["pointerup", "pointercancel"]) {
    document.addEventListener(name, () => {
        if (holding) {
            holding = false;
            hand = performance.now();
        }
    }, true);
}

document.addEventListener("keydown", (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (SCROLL_KEYS.includes(event.key) && !target?.closest("[data-step-player], [data-edit-wave]")) {
        hand = performance.now();
    }
}, true);

// A scroll does not bubble, so the document hears it on its way down.
document.addEventListener("scroll", (event) => {
    const list = event.target instanceof Element && event.target.matches("[data-edit-table]") ? listAt(event.target) : null;
    if (!list) {
        return;
    }
    if (scrolledByHand(list)) {
        stop(list);
        return;
    }
    // A scroll that is nobody's is noted, or the person's next click would look like their scroll.
    const goal = goalOf(list);
    if (Math.abs(list.scrollTop - goal.top) > 1) {
        goal.top = list.scrollTop;
        goal.at = list.scrollTop;
    }
}, true);

tellGlides({glidingTo, scrolledByPage});
