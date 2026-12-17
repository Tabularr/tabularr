/**
 * The Edit step of Edit Subtitles: a table of the focused subtitle's cues, where a person edits
 * a cue's text, start, and end, sets a start or an end to the video's time, splits a cue at the
 * cursor, merges a cue with the next, deletes and inserts cues, finds and replaces text, shifts
 * the checked cues by a time, and undoes and redoes each of these.
 *
 * The page keeps the person's list in `app/subtitle-step-table`, which the Apply sends as the
 * subtitle's `cues`, and Edit Subtitle Files writes it. A list that is the file's own again is
 * forgotten, so the Apply saves only the files a person changed. The table, its warnings, and
 * the video's subtitles are drawn here in the page, and step 2 is drawn again by the server only
 * when a file turns edited or unedited, so the list on the left and the Apply button count it.
 *
 * Each change goes on the subtitle's undo list, which lasts while step 2 is open. A change in a
 * text box is one change when the box loses the focus or Enter is pressed, so the box's own undo
 * works while a person types, and Ctrl+Z and Ctrl+Y outside a box undo and redo whole changes.
 */

import {registerActions} from "app/actions";
import {toast} from "app/toast";
import {calloutHtml} from "app/callout";
import {iconHtml} from "app/icons";
import {countNoun, countText, formatCount} from "app/count-formatter";
import {cuesOf, focusKey, requestStepRender, setCues} from "app/subtitle-step-table";
import {stepPlayer, useSubtitles} from "app/subtitle-step-player";

/**
 * A cue of the file as the server reads it, with the key Edit Subtitle Files finds it by.
 *
 * @typedef {{key: string, start: number, end: number, text: string}} FileCue
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {{original: EditedCue[], undo: EditedCue[][], redo: EditedCue[][], checked: Set<number>, current: number}} Model
 */

/** How long an inserted cue shows, in milliseconds, unless the next cue starts sooner. */
export const INSERTED_LENGTH = 2000;

export const WARN_OVERLAP = "This cue overlaps the next cue.";
export const WARN_BACKWARDS = "This cue ends before it starts.";
export const WARN_EMPTY = "This cue has no text, so saving leaves it out.";

/** @type {Map<string, Model>} each subtitle's list and its undo history, by the subtitle's key */
const models = new Map();

/** @type {{index: number, field: string} | null} the field to focus once the table is drawn again */
let focusAfterPaint = null;

/** How many changes were taken, so a redraw a later change overtook is left out. */
let commits = 0;

/** Forgets every subtitle's history, when step 2 opens. */
export function resetEdit() {
    models.clear();
    focusAfterPaint = null;
}

/**
 * Writes milliseconds as a time a person reads and types, such as `0:01:02.500`.
 *
 * @param {number} ms
 * @returns {string}
 */
export function formatTime(ms) {
    const total = Math.max(0, Math.round(ms));
    const hours = Math.floor(total / 3600000);
    const minutes = Math.floor(total / 60000) % 60;
    const seconds = Math.floor(total / 1000) % 60;
    const millis = total % 1000;
    return `${hours}:${String(minutes).padStart(2, "0")}:${String(seconds).padStart(2, "0")}.${String(millis).padStart(3, "0")}`;
}

/**
 * Reads a time a person typed: hours, minutes, and seconds with a point or a comma before the
 * milliseconds, where the hours and the minutes may be left off.
 *
 * @param {string} text
 * @returns {number | null} the time in milliseconds, or null for text that is not a time
 */
export function parseTime(text) {
    const match = /^\s*(?:(?:(\d+):)?(\d{1,2}):)?(\d{1,2}(?:[.,]\d{1,3})?)\s*$/.exec(text);
    if (match === null) {
        return null;
    }
    const seconds = Number(match[3].replace(",", "."));
    return Math.round(((Number(match[1] || 0) * 60 + Number(match[2] || 0)) * 60 + seconds) * 1000);
}

/**
 * Reads a shift a person typed in seconds, with a minus sign for earlier.
 *
 * @param {string} text
 * @returns {number | null} the shift in milliseconds, or null for text that is not a number
 */
export function parseShift(text) {
    const value = Number(text.trim().replace(",", "."));
    return text.trim() === "" || !Number.isFinite(value) ? null : Math.round(value * 1000);
}

/**
 * The warnings of each cue: one that overlaps the next, one that ends before it starts, and one
 * with no text.
 *
 * @param {EditedCue[]} cues in the order of their starts
 * @returns {string[][]}
 */
export function cueWarnings(cues) {
    return cues.map((cue, index) => {
        const warnings = [];
        const next = cues[index + 1];
        if (next && cue.end > next.start) {
            warnings.push(WARN_OVERLAP);
        }
        if (cue.end < cue.start) {
            warnings.push(WARN_BACKWARDS);
        }
        if (cue.text.trim() === "") {
            warnings.push(WARN_EMPTY);
        }
        return warnings;
    });
}

/**
 * Sorts the cues by their starts, keeping the order of cues that start together.
 *
 * @param {EditedCue[]} cues
 * @returns {{cues: EditedCue[], order: number[]}} the sorted cues, and the index each had before
 */
export function sortCues(cues) {
    const order = cues.map((_, index) => index).sort((a, b) => cues[a].start - cues[b].start || a - b);
    return {cues: order.map((index) => ({...cues[index]})), order};
}

/**
 * Splits a cue in two at a place in its text. The second cue starts at `atMs` when that lies
 * inside the cue, and otherwise where the cut falls in the cue's time by the share of the text
 * before it. Both cues keep the cue of the file they came from.
 *
 * @param {EditedCue} cue
 * @param {number} offset the place in the text
 * @param {number | null} atMs the video's time, or null
 * @returns {[EditedCue, EditedCue]}
 */
export function splitCue(cue, offset, atMs) {
    const length = Math.max(1, cue.text.length);
    const cut = Math.min(Math.max(0, offset), cue.text.length);
    const at = atMs !== null && atMs > cue.start && atMs < cue.end
        ? atMs
        : Math.round(cue.start + (Math.max(0, cue.end - cue.start) * cut) / length);
    return [
        {...cue, end: at, text: cue.text.slice(0, cut).trim()},
        {...cue, start: at, text: cue.text.slice(cut).trim()},
    ];
}

/**
 * Joins a cue with the next one: it starts with the first, ends with the later end, and holds
 * both texts, each on its own line.
 *
 * @param {EditedCue} first
 * @param {EditedCue} second
 * @returns {EditedCue}
 */
export function mergeCues(first, second) {
    return {
        ...first,
        end: Math.max(first.end, second.end),
        text: [first.text.trim(), second.text.trim()].filter((text) => text !== "").join("\n"),
    };
}

/**
 * Moves the cues at these indexes by a time, never to before the start of the video.
 *
 * @param {EditedCue[]} cues
 * @param {Iterable<number>} indexes
 * @param {number} ms
 * @returns {EditedCue[]}
 */
export function shiftCues(cues, indexes, ms) {
    const moved = new Set(indexes);
    return cues.map((cue, index) => {
        if (!moved.has(index)) {
            return {...cue};
        }
        const by = Math.max(ms, -cue.start, -cue.end);
        return {...cue, start: cue.start + by, end: cue.end + by};
    });
}

/**
 * Puts the replacement in place of every match of the text, as written, in every cue.
 *
 * @param {EditedCue[]} cues
 * @param {string} find
 * @param {string} replace
 * @returns {{cues: EditedCue[], count: number, changed: number}} the count of matches and of cues they were in
 */
export function replaceAll(cues, find, replace) {
    let count = 0;
    let changed = 0;
    const next = cues.map((cue) => {
        if (find === "" || !cue.text.includes(find)) {
            return {...cue};
        }
        count += cue.text.split(find).length - 1;
        changed++;
        return {...cue, text: cue.text.split(find).join(replace)};
    });
    return {cues: next, count, changed};
}

/**
 * The cues as SubRip text, which the video shows while a person edits.
 *
 * @param {EditedCue[]} cues
 * @returns {string}
 */
export function srtOf(cues) {
    const srtTime = (/** @type {number} */ ms) => formatTime(ms).replace(/^(\d+):/, (_, hours) => `${String(hours).padStart(2, "0")}:`).replace(".", ",");
    return cues.filter((cue) => cue.text.trim() !== "" && cue.end > cue.start)
        .map((cue, index) => `${index + 1}\n${srtTime(cue.start)} --> ${srtTime(cue.end)}\n${cue.text.trim()}\n`)
        .join("\n");
}

/**
 * Whether the list is the file's own, so nothing would be saved.
 *
 * @param {EditedCue[]} cues
 * @param {EditedCue[]} original
 * @returns {boolean}
 */
export function sameAsFile(cues, original) {
    return cues.length === original.length && cues.every((cue, index) => {
        const own = original[index];
        return cue.from === own.from && cue.start === own.start && cue.end === own.end && cue.text === own.text;
    });
}

/**
 * Draws the Edit panel: the person's list where the page holds one, else the file's own.
 *
 * @param {HTMLElement} root the modal
 */
export function paintEdit(root) {
    const script = root.querySelector("[data-edit-cues]");
    if (!(script instanceof HTMLElement)) {
        return;
    }
    const key = String(script.dataset.key || "");
    /** @type {FileCue[]} */
    let fileCues;
    try {
        fileCues = JSON.parse(script.textContent || "[]");
    } catch {
        return;
    }
    const original = fileCues.map((cue) => ({start: cue.start, end: cue.end, text: cue.text, from: cue.key}));
    const known = models.get(key);
    if (!known || !sameAsFile(known.original, original)) {
        models.set(key, {original, undo: [], redo: [], checked: new Set(), current: 0});
    }
    paintTable(root, key);
}

/**
 * @param {string} key
 * @returns {EditedCue[]} the subtitle's list as the person left it
 */
function listOf(key) {
    return cuesOf(key) ?? models.get(key)?.original.map((cue) => ({...cue})) ?? [];
}

/**
 * @param {HTMLElement} root
 * @param {string} key
 */
function paintTable(root, key) {
    const model = models.get(key);
    const host = root.querySelector("[data-edit-table]");
    if (!model || !(host instanceof HTMLElement)) {
        return;
    }
    const cues = listOf(key);
    const warnings = cueWarnings(cues);
    const table = document.createElement("table");
    table.className = "data-table data-table--sm data-table--sticky data-table--top";
    const head = table.createTHead().insertRow();
    head.innerHTML = '<th scope="col" class="data-table__select"><input type="checkbox" data-action-change="subtitles.edit-check-all" aria-label="Check every cue"></th>'
        + '<th scope="col" class="data-table__num">Cue</th><th scope="col">Start</th><th scope="col">End</th><th scope="col">Text</th>';
    const all = /** @type {HTMLInputElement} */ (head.querySelector("input"));
    all.checked = cues.length > 0 && model.checked.size === cues.length;
    all.indeterminate = model.checked.size > 0 && model.checked.size < cues.length;
    const body = table.createTBody();
    cues.forEach((cue, index) => {
        const row = body.insertRow();
        row.dataset.editRow = String(index);
        row.classList.toggle("is-warned", warnings[index].length > 0);
        row.classList.toggle("is-selected", index === model.current);
        const number = index + 1;
        const check = row.insertCell();
        check.className = "data-table__select";
        check.append(checkbox(model.checked.has(index), number));
        const play = row.insertCell();
        play.className = "data-table__num";
        const playButton = button(String(number), `Play cue ${number}`, "sm-edit-play");
        playButton.dataset.action = "subtitles.edit-play";
        play.append(playButton);
        if (warnings[index].length > 0) {
            const mark = document.createElement("span");
            mark.className = "sm-edit-warn";
            mark.setAttribute("role", "img");
            mark.setAttribute("aria-label", warnings[index].join(" "));
            mark.dataset.tooltip = warnings[index].join(" ");
            mark.innerHTML = iconHtml("status-warning");
            play.append(mark);
        }
        row.insertCell().append(timeField(cue.start, "start", number));
        row.insertCell().append(timeField(cue.end, "end", number));
        const text = document.createElement("textarea");
        text.className = "control control--sm control--fit sm-edit-text";
        text.value = cue.text;
        text.defaultValue = cue.text;
        text.rows = Math.max(1, cue.text.split("\n").length);
        text.dataset.editField = "text";
        text.dataset.actionChange = "subtitles.edit-field";
        text.setAttribute("aria-label", `Text of cue ${number}`);
        row.insertCell().append(text);
    });
    host.replaceChildren(table);
    paintWarnings(root, warnings);
    paintHistory(root, model);
    useSubtitles(root, [{kind: "text", text: srtOf(cues)}]);
    if (focusAfterPaint !== null) {
        const {index, field} = focusAfterPaint;
        focusAfterPaint = null;
        const button = field.startsWith("action:") ? root.querySelector(`[data-action="${field.slice(7)}"]:not(:disabled)`) : null;
        const target = button
            ?? host.querySelector(`[data-edit-row="${index}"] [data-edit-field="${field}"]`)
            ?? host.querySelector(`[data-edit-row="${Math.max(0, model.current)}"] .sm-edit-play`);
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            target.scrollIntoView({block: "nearest"});
        }
    }
}

/**
 * @param {boolean} checked
 * @param {number} number
 * @returns {HTMLInputElement}
 */
function checkbox(checked, number) {
    const input = document.createElement("input");
    input.type = "checkbox";
    input.checked = checked;
    input.dataset.actionChange = "subtitles.edit-check";
    input.dataset.editField = "check";
    input.setAttribute("aria-label", `Check cue ${number}`);
    return input;
}

/**
 * @param {string} label
 * @param {string} name
 * @param {string} className
 * @returns {HTMLButtonElement}
 */
function button(label, name, className) {
    const element = document.createElement("button");
    element.type = "button";
    element.className = className;
    element.setAttribute("aria-label", name);
    element.textContent = label;
    return element;
}

/**
 * A time box with the button that sets it to the video's time.
 *
 * @param {number} ms
 * @param {"start" | "end"} edge
 * @param {number} number
 * @returns {HTMLElement}
 */
function timeField(ms, edge, number) {
    const field = document.createElement("span");
    field.className = "sm-edit-time";
    const input = document.createElement("input");
    input.type = "text";
    input.className = "control control--sm control--mono sm-edit-time-input";
    input.value = formatTime(ms);
    input.defaultValue = input.value;
    input.dataset.editField = edge;
    input.dataset.actionChange = "subtitles.edit-field";
    input.setAttribute("aria-label", `${edge === "start" ? "Start" : "End"} of cue ${number}`);
    input.setAttribute("spellcheck", "false");
    const set = button("", `Set the ${edge} of cue ${number} to the video's time`, "btn btn--xs btn--icon btn--ghost");
    set.dataset.action = "subtitles.edit-set-time";
    set.dataset.edge = edge;
    set.dataset.tooltip = `Sets the ${edge} to the video's time`;
    set.innerHTML = '<i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i>';
    field.append(input, set);
    return field;
}

/**
 * Says how many cues carry each warning, above the table.
 *
 * @param {HTMLElement} root
 * @param {string[][]} warnings
 */
function paintWarnings(root, warnings) {
    const host = root.querySelector("[data-edit-warnings]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    const count = (/** @type {string} */ warning) => warnings.filter((list) => list.includes(warning)).length;
    const lines = [
        [count(WARN_OVERLAP), "cue overlaps the cue after it", "cues overlap the cue after each"],
        [count(WARN_BACKWARDS), "cue ends before it starts", "cues end before they start"],
        [count(WARN_EMPTY), "cue has no text, so saving leaves it out", "cues have no text, so saving leaves them out"],
    ].filter(([n]) => Number(n) > 0).map(([n, one, many]) => `${formatCount(Number(n))} ${countNoun(Number(n), String(one), String(many))}.`);
    host.replaceChildren();
    if (lines.length > 0) {
        host.innerHTML = calloutHtml(lines.join(" "), {tone: "warning", small: true, extra: "sm-note", tag: "p"});
    }
}

/**
 * @param {HTMLElement} root
 * @param {Model} model
 */
function paintHistory(root, model) {
    const undo = root.querySelector('[data-action="subtitles.edit-undo"]');
    const redo = root.querySelector('[data-action="subtitles.edit-redo"]');
    if (undo instanceof HTMLButtonElement) {
        undo.disabled = model.undo.length === 0;
    }
    if (redo instanceof HTMLButtonElement) {
        redo.disabled = model.redo.length === 0;
    }
}

/**
 * Takes the new list as one change: on the undo list, sorted by start, and kept for the Apply.
 *
 * @param {HTMLElement} root
 * @param {EditedCue[]} next
 * @param {{index: number, field: string} | null} focus the cue and the field to focus, by index in `next`
 * @param {boolean} [history] false for an undo or a redo, which keep their own lists
 */
function commit(root, next, focus, history = true) {
    const key = focusKey() || currentKey(root);
    const model = models.get(key);
    if (!model) {
        return;
    }
    const before = listOf(key);
    if (history) {
        model.undo.push(before);
        model.redo = [];
    }
    const {cues, order} = sortCues(next);
    const moved = new Map(order.map((old, index) => [old, index]));
    model.checked = new Set(Array.from(model.checked).map((old) => moved.get(old)).filter((index) => index !== undefined));
    const wasOwn = sameAsFile(before, model.original);
    const isOwn = sameAsFile(cues, model.original);
    setCues(key, isOwn ? null : cues);
    const generation = ++commits;
    const draw = () => {
        // A later change draws the table itself.
        if (generation !== commits) {
            return;
        }
        const target = focus ?? focusedField(root);
        if (target !== null) {
            const index = target.index < 0 ? model.current : moved.get(target.index) ?? Math.min(target.index, cues.length - 1);
            model.current = Math.max(0, Math.min(index, cues.length - 1));
            focusAfterPaint = {index: model.current, field: target.field};
        }
        // The list on the left and the Apply button count the files a person changed, which the
        // server draws, so step 2 is drawn again when this file turns edited or unedited.
        if (wasOwn !== isOwn) {
            requestStepRender();
            return;
        }
        paintTable(root, key);
    };
    // A box changes as it loses the focus, so the table is drawn again once the focus has moved,
    // and the redraw gives it back to where the person moved it.
    if (focus === null) {
        setTimeout(draw, 0);
    } else {
        draw();
    }
}

/**
 * The cue and the field that hold the focus in the table, so a redraw gives it back.
 *
 * @param {HTMLElement} root
 * @returns {{index: number, field: string} | null}
 */
function focusedField(root) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !root.contains(active)) {
        return null;
    }
    const row = active.closest("[data-edit-row]");
    if (row instanceof HTMLElement) {
        return {index: Number(row.dataset.editRow), field: active.dataset.editField || "play"};
    }
    // A toolbar button takes the focus back after step 2 is drawn again.
    const action = String(active.dataset.action || "");
    return action.startsWith("subtitles.edit-") ? {index: -1, field: `action:${action}`} : null;
}

/** @param {HTMLElement} root @returns {string} */
function currentKey(root) {
    const script = root.querySelector("[data-edit-cues]");
    return script instanceof HTMLElement ? String(script.dataset.key || "") : "";
}

/**
 * @param {HTMLElement} element
 * @returns {{root: HTMLElement, key: string, model: Model, cues: EditedCue[]} | null}
 */
function context(element) {
    const root = element.closest("#subtitle-manager");
    if (!(root instanceof HTMLElement)) {
        return null;
    }
    const key = currentKey(root);
    const model = models.get(key);
    return model ? {root, key, model, cues: listOf(key)} : null;
}

/**
 * The index of the cue an element stands in, or of the cue the person was last in.
 *
 * @param {HTMLElement} element
 * @param {Model} model
 * @returns {number}
 */
function rowOf(element, model) {
    const row = element.closest("[data-edit-row]");
    return row instanceof HTMLElement ? Number(row.dataset.editRow) : model.current;
}

/**
 * The video's time in milliseconds, or null with a note when the video is not shown.
 *
 * @param {HTMLElement} root
 * @returns {number | null}
 */
function videoTime(root) {
    const player = stepPlayer(root);
    if (!player) {
        toast.info("Show the video first, with the Video switch at the top right of the step.");
        return null;
    }
    return Math.round(player.video.currentTime * 1000);
}

/**
 * Undoes or redoes the last whole change of the focused subtitle.
 *
 * @param {HTMLElement} element
 * @param {boolean} redo
 */
function step(element, redo) {
    const at = context(element);
    if (!at) {
        return;
    }
    const from = redo ? at.model.redo : at.model.undo;
    const to = redo ? at.model.undo : at.model.redo;
    const list = from.pop();
    if (!list) {
        return;
    }
    to.push(at.cues);
    at.model.checked.clear();
    commit(at.root, list, null, false);
}

registerActions({
    "subtitles.edit-field": (element) => {
        const at = context(element);
        if (!at || !(element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement)) {
            return;
        }
        const index = rowOf(element, at.model);
        const cue = at.cues[index];
        const field = String(element.dataset.editField || "");
        if (!cue) {
            return;
        }
        if (field === "text") {
            if (element.value !== cue.text) {
                at.cues[index] = {...cue, text: element.value};
                commit(at.root, at.cues, null);
            }
            return;
        }
        const ms = parseTime(element.value);
        if (ms === null) {
            element.setAttribute("aria-invalid", "true");
            element.classList.add("is-invalid");
            element.dataset.tooltip = "Write the time as hours, minutes, and seconds, such as 0:01:02.500.";
            return;
        }
        element.removeAttribute("aria-invalid");
        element.classList.remove("is-invalid");
        delete element.dataset.tooltip;
        if (ms !== cue[field === "start" ? "start" : "end"]) {
            at.cues[index] = {...cue, [field === "start" ? "start" : "end"]: ms};
            commit(at.root, at.cues, null);
        } else {
            element.value = formatTime(ms);
        }
    },
    "subtitles.edit-set-time": (element) => {
        const at = context(element);
        const ms = at ? videoTime(at.root) : null;
        if (!at || ms === null) {
            return;
        }
        const index = rowOf(element, at.model);
        const edge = element.dataset.edge === "end" ? "end" : "start";
        if (at.cues[index]) {
            at.cues[index] = {...at.cues[index], [edge]: ms};
            commit(at.root, at.cues, {index, field: edge});
        }
    },
    "subtitles.edit-play": (element) => {
        const at = context(element);
        const player = at ? stepPlayer(at.root) : null;
        const cue = at?.cues[rowOf(element, at.model)];
        if (!at || !cue) {
            return;
        }
        at.model.current = rowOf(element, at.model);
        if (!player) {
            videoTime(at.root);
            return;
        }
        player.seek(cue.start / 1000);
        player.play();
    },
    "subtitles.edit-check": (element) => {
        const at = context(element);
        if (!at || !(element instanceof HTMLInputElement)) {
            return;
        }
        const index = rowOf(element, at.model);
        if (element.checked) {
            at.model.checked.add(index);
        } else {
            at.model.checked.delete(index);
        }
        const all = at.root.querySelector('[data-action-change="subtitles.edit-check-all"]');
        if (all instanceof HTMLInputElement) {
            all.checked = at.model.checked.size === at.cues.length;
            all.indeterminate = at.model.checked.size > 0 && !all.checked;
        }
    },
    "subtitles.edit-check-all": (element) => {
        const at = context(element);
        if (!at || !(element instanceof HTMLInputElement)) {
            return;
        }
        at.model.checked = element.checked ? new Set(at.cues.map((_, index) => index)) : new Set();
        at.root.querySelectorAll('[data-action-change="subtitles.edit-check"]').forEach((box) => {
            /** @type {HTMLInputElement} */ (box).checked = element.checked;
        });
    },
    "subtitles.edit-undo": (element) => step(element, false),
    "subtitles.edit-redo": (element) => step(element, true),
    "subtitles.edit-insert": (element) => {
        const at = context(element);
        if (!at) {
            return;
        }
        const player = stepPlayer(at.root);
        const last = at.cues[at.model.current];
        const start = player ? Math.round(player.video.currentTime * 1000) : last ? Math.max(0, last.end) : 0;
        const next = at.cues.find((cue) => cue.start > start);
        const end = next && next.start - start < INSERTED_LENGTH && next.start > start ? next.start : start + INSERTED_LENGTH;
        const index = at.cues.length;
        commit(at.root, [...at.cues, {start, end, text: "", from: ""}], {index, field: "text"});
    },
    "subtitles.edit-split": (element) => {
        const at = context(element);
        if (!at) {
            return;
        }
        const index = at.model.current;
        const cue = at.cues[index];
        const text = at.root.querySelector(`[data-edit-row="${index}"] [data-edit-field="text"]`);
        if (!cue || !(text instanceof HTMLTextAreaElement)) {
            return;
        }
        const player = stepPlayer(at.root);
        const [first, second] = splitCue({...cue, text: text.value}, text.selectionStart ?? text.value.length, player ? Math.round(player.video.currentTime * 1000) : null);
        commit(at.root, [...at.cues.slice(0, index), first, second, ...at.cues.slice(index + 1)], {index: index + 1, field: "text"});
    },
    "subtitles.edit-merge": (element) => {
        const at = context(element);
        const index = at?.model.current ?? 0;
        if (!at || !at.cues[index] || !at.cues[index + 1]) {
            toast.info("The last cue has no cue after it to merge with.");
            return;
        }
        commit(at.root, [...at.cues.slice(0, index), mergeCues(at.cues[index], at.cues[index + 1]), ...at.cues.slice(index + 2)], {index, field: "text"});
    },
    "subtitles.edit-delete": (element) => {
        const at = context(element);
        if (!at || at.cues.length === 0) {
            return;
        }
        const gone = at.model.checked.size > 0 ? new Set(at.model.checked) : new Set([at.model.current]);
        at.model.checked = new Set();
        const index = Math.min(...gone);
        commit(at.root, at.cues.filter((_, position) => !gone.has(position)), {index: Math.max(0, Math.min(index, at.cues.length - gone.size - 1)), field: "text"});
    },
    "subtitles.edit-shift": (element) => {
        const at = context(element);
        const box = at?.root.querySelector("[data-edit-shift]");
        if (!at || !(box instanceof HTMLInputElement)) {
            return;
        }
        const ms = parseShift(box.value);
        if (ms === null) {
            toast.info("Write the shift in seconds, such as 1.5, or -1.5 to move the cues earlier.");
            box.focus();
            return;
        }
        if (at.model.checked.size === 0) {
            toast.info("Check the cues to shift first.");
            return;
        }
        commit(at.root, shiftCues(at.cues, at.model.checked, ms), null);
    },
    "subtitles.edit-find": (element) => {
        const at = context(element);
        const box = at?.root.querySelector("[data-edit-find]");
        if (!at || !(box instanceof HTMLInputElement) || box.value === "") {
            return;
        }
        const count = at.cues.length;
        for (let offset = 1; offset <= count; offset++) {
            const index = (at.model.current + offset) % count;
            if (at.cues[index].text.includes(box.value)) {
                at.model.current = index;
                const text = at.root.querySelector(`[data-edit-row="${index}"] [data-edit-field="text"]`);
                if (text instanceof HTMLTextAreaElement) {
                    text.focus({preventScroll: true});
                    text.scrollIntoView({block: "nearest"});
                    const found = text.value.indexOf(box.value);
                    text.setSelectionRange(found, found + box.value.length);
                }
                return;
            }
        }
        toast.info(`No cue holds “${box.value}”.`);
    },
    "subtitles.edit-replace": (element) => {
        const at = context(element);
        const find = at?.root.querySelector("[data-edit-find]");
        const replace = at?.root.querySelector("[data-edit-replace]");
        if (!at || !(find instanceof HTMLInputElement) || !(replace instanceof HTMLInputElement) || find.value === "") {
            return;
        }
        const replaced = replaceAll(at.cues, find.value, replace.value);
        if (replaced.count === 0) {
            toast.info(`No cue holds “${find.value}”.`);
            return;
        }
        commit(at.root, replaced.cues, null);
        toast.success(`Replaced ${countText(replaced.count, "match", "matches")} in ${countText(replaced.changed, "cue", "cues")}.`);
    },
});

// The cue a person is in is the one the toolbar's buttons act on, and Enter in the find and
// shift boxes presses their buttons.
document.addEventListener("focusin", (event) => {
    const target = event.target;
    if (!(target instanceof HTMLElement)) {
        return;
    }
    const row = target.closest("[data-edit-row]");
    const at = row instanceof HTMLElement ? context(row) : null;
    if (at && row instanceof HTMLElement) {
        at.model.current = Number(row.dataset.editRow);
        row.closest("tbody")?.querySelectorAll(".is-selected").forEach((other) => other.classList.remove("is-selected"));
        row.classList.add("is-selected");
    }
});

document.addEventListener("keydown", (event) => {
    const target = event.target;
    if (!(target instanceof HTMLElement) || target.closest("#subtitle-manager [data-step-action=\"edit\"]") === null) {
        return;
    }
    if (event.key === "Enter" && !event.shiftKey && (target.matches("[data-edit-find]") || target.matches("[data-edit-shift]"))) {
        event.preventDefault();
        const action = target.matches("[data-edit-find]") ? "subtitles.edit-find" : "subtitles.edit-shift";
        target.closest("#subtitle-manager")?.querySelector(`[data-action="${action}"]`)?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        return;
    }
    const typing = target.matches("input[type=text], input[type=search], textarea");
    if (!(event.ctrlKey || event.metaKey) || event.altKey || typing) {
        return;
    }
    const key = event.key.toLowerCase();
    if (key === "z" || key === "y") {
        event.preventDefault();
        step(target, key === "y" || event.shiftKey);
    }
});
