/**
 * The Edit step of Edit Subtitles: a table of the focused subtitle's cues, where a person edits
 * a cue's text, start, and end, sets the start or the end of the selected cue to the video's
 * time, splits a cue at the cursor, merges a cue with the next, deletes and inserts cues, finds
 * and replaces text, shifts the checked cues by a time, and undoes and redoes each of these.
 *
 * Each row shows how long its cue shows, the gap to the next cue, and its reading speed, tinted
 * past the limits of Netflix's Timed Text Style Guide. A row is selected by a click, as every
 * table of Edit Subtitles selects rows, and a selected row is a checked row, so the selection is
 * what the toolbar's buttons for the checked cues act on. The boxes of a row select nothing, so
 * editing a cue never changes the selection. Every listener of the rows is one listener on the
 * document, so a file of thousands of cues draws no listener per row.
 *
 * A long list has only the rows near the screen in the page, which `app/subtitle-step-rows` sees to.
 * So everything that counts, finds, or changes cues goes by the list in `Model.shown` and never by the
 * rows, and whatever needs the row of a cue asks {@link reach} for it. A cue that did not change stays
 * the same object through every change, so each change costs only the cues it touched.
 *
 * The page keeps the person's list in `app/subtitle-step-table`, which the Apply sends as the
 * subtitle's `cues`, and the task for the subtitle's place writes it. A list that is the file's own again is
 * forgotten, so the Apply saves only the files a person changed. The table, its warnings, and
 * the video's subtitles are drawn here in the page, and step 2 is drawn again by the server only
 * when a file turns edited or unedited, so the list on the left and the Apply button count it.
 *
 * Each change goes on the subtitle's undo list, which lasts while step 2 is open. The text a person
 * types in a cue is in the list at once, so Save and its count are ready while the box keeps the focus,
 * but the letters typed in one visit to the box are one change, which ends when the box loses the focus
 * or the step saves. A time is taken as one change when its box loses the focus or Enter is pressed,
 * because a time half typed may already read as one and would move its cue. The box's own undo works
 * while a person types, and the step's Undo and
 * Redo, Ctrl+Z and Ctrl+Y outside a box, Cmd+Z and Cmd+Shift+Z on a Mac, undo and redo whole changes.
 *
 * An MP4, M4V, or MOV video shows one cue at a time, so the cues of a track inside one carry a
 * warning where a save ends a cue sooner or joins two into one, and the video shows them so.
 *
 * Show Waveform draws the video's sound above the table with a box for each cue, in
 * `app/subtitle-step-waveform`, whose clicks select rows as the rows do and whose drags are
 * changes taken here, one for each drag, as the row's own times are.
 *
 * While the video plays, the cues on screen carry a playing mark on their rows and their boxes,
 * which is never the selection, and with Auto Scroll on the waveform and the table follow the video,
 * at the times `app/subtitle-step-follow` tells. Auto Scroll also brings the box of a clicked row and
 * the row of a clicked box into view.
 */

import {registerActions} from "app/actions";
import {toast} from "app/toast";
import {calloutHtml} from "app/callout";
import {iconHtml} from "app/icons";
import {countNoun, countText, formatCount} from "app/count-formatter";
import {clickSelection, cuesOf, focusKey, renameKeysOf, requestStepRender, setCues, setHeld, whenRenamed} from "app/subtitle-step-table";
import {stepPlayer, useEditedAss, useSubtitles} from "app/subtitle-step-player";
import {autoScroll, VIDEO_SIZE_EVENT} from "app/subtitle-step-layout";
import {glideList, glideToRow, showRow} from "app/subtitle-step-cue-list";
import {followVideo, isFollowing, movedByPerson, onFollow, videoMs} from "app/subtitle-step-follow";
import {afterHold, drawCues, reachRow, settleRows, tableGap, WHOLE} from "app/subtitle-step-rows";
import {cueDirection} from "app/subtitle-diff";
import {withMovedTimes, writtenText} from "app/subtitle-cue-text";
import {editedEventFile, plainText, readEventFile, withoutAttachments} from "app/subtitle-ass-file";
import {parseVttCues} from "app/player-mount";
import {dragged, isDraggingBox, keepDraggedCue, moveWave, onStrip, paintWave, paintWavePlaying, paintWaveSelection, showCue} from "app/subtitle-step-waveform";
import {addsToSelection, opensTheMenu} from "app/key-caps";

/**
 * A cue of the file as the server reads it, with the key the task that writes it finds it by.
 *
 * `checked` is the selection, which the rows' checkboxes show, `anchor` the row a Shift-click
 * selects from, and `current` the cue a person is in, by a click on its row or the focus in one
 * of its boxes, which Split, Merge, and Insert act on. `shown` is the list the table draws. `format`
 * is the subtitle's format, as `vtt`, and `single` whether its video shows one cue at a time. `keys`
 * holds the file's cues in the file's own order, which an ASS or SSA file need not keep by start,
 * `file` the file's own text once the video read it, and `blank` the cues of the file that had no text.
 * `warnings` are those of each cue shown, `at` is where the list is scrolled, `drag` the times a held box
 * of the waveform shows in its cue's row, `onVideo` each cue as the video shows it, and `own` the text
 * each cue has in a WebVTT file. `moved` tells where each row in the page belongs while a change waits to be
 * drawn, by the number the row still has. `typing` is the box a person types in, whose letters the list
 * takes as they come and the undo list keeps as one change.
 *
 * @typedef {{key: string, start: number, end: number, text: string}} FileCue
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {import("app/subtitle-ass-file").EventFile} EventFile
 * @typedef {{original: EditedCue[], undo: EditedCue[][], redo: EditedCue[][], checked: Set<number>, anchor: number, current: number, shown: EditedCue[], format: string, single: boolean, keys: FileCue[], file: ReadFile | null, blank: Set<string>, warnings: string[][], at: import("app/subtitle-step-rows").Place | null, drag: {index: number, start: number, end: number} | null, onVideo: WeakMap<EditedCue, {start: number, end: number, text: string}[]>, own: Map<string, string> | null, moved: Map<number, number> | null, typing: Typing | null}} Model
 * @typedef {{box: HTMLElement, before: EditedCue[], redo: EditedCue[][]}} Typing the box a person types in, with the list and
 *   the redo list from before its first letter
 * @typedef {{source: string, whole: EventFile, lean: EventFile, order: Map<string, number>} | {source: string, whole: null}} ReadFile
 * @typedef {{duration: string, gap: string, cps: string}} Tints the reason each measure is tinted, or ""
 * @typedef {{duration: number, gap: number | null, cps: number | null, tints: Tints}} Measures
 */

/** How long an inserted cue shows, in milliseconds, unless the next cue starts sooner. */
export const INSERTED_LENGTH = 2000;

export const WARN_OVERLAP = "This cue overlaps the next cue.";
export const WARN_SHORTENED = "This cue overlaps the next cue, and the video shows one cue at a time, so saving ends this cue where the next one starts.";
export const WARN_JOINED = "This cue starts at the same time as another cue, and the video shows one cue at a time, so saving joins them into one cue.";
export const WARN_BACKWARDS = "This cue ends before it starts.";
export const WARN_ENDED = "This cue ends before it starts, so saving ends it where it starts.";
export const WARN_EMPTY = "This cue has no text, so saving leaves it out.";
export const WARN_BLANK = "This cue has no text, so it shows nothing.";

// The limits each measure is tinted past. All four are Netflix's Timed Text Style Guide: the
// shortest and the longest time a subtitle shows from its General Requirements, the shortest gap,
// two frames, at 24 frames a second from its Subtitle Timing Guidelines, and the reading speed
// of adult programs from its English (USA) guide. Subtitle Edit's defaults are looser, 1 and 8
// seconds, 24 milliseconds, and 25 characters a second, so a file within its rules can be tinted
// here.

/** The shortest time a cue shows, five sixths of a second, in milliseconds. */
export const MIN_DURATION = 833;
/** The longest time a cue shows, in milliseconds. */
export const MAX_DURATION = 7000;
/** The shortest gap to the next cue, two frames at 24 frames a second, in milliseconds. */
export const MIN_GAP = 83;
/** The fastest reading speed, in characters a second. */
export const MAX_CPS = 20;

const TINT_SHORT = "Shows for less than 0.833 seconds, the shortest time Netflix's subtitle guide allows.";
const TINT_LONG = "Shows for more than 7 seconds, the longest time Netflix's subtitle guide allows.";
const TINT_BACKWARDS = "The cue ends before it starts.";
const TINT_OVERLAP = "The next cue starts before this cue ends.";
const TINT_GAP = "The next cue follows in less than 0.083 seconds, two frames of a video at 24 frames a second, the shortest gap Netflix's subtitle guide allows.";
const TINT_FAST = "Asks the viewer to read more than 20 characters a second, the most Netflix's subtitle guide allows for adults.";

/** The units of a time box from the left, in milliseconds. */
const TIME_UNITS = [3600000, 60000, 1000, 1];

/** @type {Map<string, Model>} each subtitle's list and its undo history, by the subtitle's key */
const models = new Map();
whenRenamed((renamed) => renameKeysOf(models, renamed));

/** @type {{index: number, field: string, show: boolean} | null} the field to focus once the table is drawn again, and whether to bring its row into view */
let focusAfterPaint = null;

/** @type {{root: HTMLElement, key: string, turned: boolean, timer: ReturnType<typeof setTimeout>} | null} the change of a box that is drawn once the focus has moved */
let waiting = null;

/** Forgets every subtitle's history, when step 2 opens. */
export function resetEdit() {
    models.clear();
    focusAfterPaint = null;
    if (waiting !== null) {
        clearTimeout(waiting.timer);
        waiting = null;
    }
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
 * with no text. In a video that shows one cue at a time, the first says what a save does, and a cue
 * that starts with another says that the two are joined. A track inside a video holds no cue that
 * ends before it starts, so its warning says what a save makes of the cue. A cue with no text is left
 * out of a save, so in a video that shows one cue at a time it neither shortens nor joins another. One
 * that had no text in the file already stays in the file, unless its video shows one cue at a time.
 *
 * @param {EditedCue[]} cues in the order of their starts
 * @param {boolean} [single] whether the video shows one cue at a time
 * @param {Set<string>} [blank] the cues of the file that had no text, as `from` names them
 * @param {boolean} [track] whether the subtitle is a track inside a video
 * @returns {string[][]}
 */
export function cueWarnings(cues, single = false, blank = new Set(), track = false) {
    const saved = single ? cues.filter((cue) => cue.text.trim() !== "") : [];
    const starts = [...new Set(saved.map((cue) => cue.start))];
    const following = new Map(starts.map((start, index) => [start, starts[index + 1] ?? Infinity]));
    const together = new Map();
    saved.forEach((cue) => together.set(cue.start, (together.get(cue.start) ?? 0) + 1));
    return cues.map((cue, index) => {
        const next = cues[index + 1];
        const isBlank = cue.text.trim() === "";
        if (!single && !isBlank && cue.end >= cue.start && !(next && cue.end > next.start)) {
            return NO_WARNINGS;
        }
        const warnings = [];
        if (single && !isBlank) {
            if (together.get(cue.start) > 1) {
                warnings.push(WARN_JOINED);
            }
            if (cue.end > Number(following.get(cue.start))) {
                warnings.push(WARN_SHORTENED);
            }
        } else if (!single && next && cue.end > next.start) {
            warnings.push(WARN_OVERLAP);
        }
        if (cue.end < cue.start) {
            warnings.push(track ? WARN_ENDED : WARN_BACKWARDS);
        }
        if (isBlank) {
            warnings.push(!single && cue.from !== "" && blank.has(cue.from) ? WARN_BLANK : WARN_EMPTY);
        }
        return warnings;
    });
}

/** @type {string[]} what every cue with no warning has, shared because a long file has thousands of them */
const NO_WARNINGS = [];

const AT_TOP = "{\\an8}";

/**
 * The cues as a save writes them into a video that shows one cue at a time: cues that start together
 * become one cue with the text of each, and a cue still on screen when the next one starts ends
 * there. `OneCueAtATime` on the server saves them by the same rules, and puts the text of a cue at
 * the top of the picture first, because the joined cue shows at the bottom.
 *
 * @param {EditedCue[]} cues in the order of their starts
 * @returns {EditedCue[]}
 */
export function oneCueAtATime(cues) {
    /** @type {EditedCue[]} */
    const saved = [];
    for (const cue of cues.filter(({text}) => text.trim() !== "")) {
        const last = saved.at(-1);
        if (!last || last.start !== cue.start) {
            if (last && last.end > cue.start) {
                last.end = cue.start;
            }
            saved.push({...cue});
            continue;
        }
        const [lastTop, top] = [last.text.startsWith(AT_TOP), cue.text.startsWith(AT_TOP)];
        const texts = (top && !lastTop ? [cue.text, last.text] : [last.text, cue.text]).map((text) => text.replaceAll(AT_TOP, "").trim());
        last.text = (lastTop && top ? AT_TOP : "") + texts.join("\n");
        last.end = Math.max(last.end, cue.end);
    }
    return saved;
}

/**
 * How many characters a viewer reads in a cue's text: spaces and punctuation count, and the
 * line breaks and the tags of SubRip, WebVTT, and ASS, which a viewer never sees, do not. A
 * character reference counts as the one character it shows, and a direction mark as none.
 *
 * @param {string} text
 * @returns {number}
 */
export function readingLength(text) {
    const shown = text.replace(/\{[^}]*\}/g, "").replace(/<[^>]*>/g, "").replace(/\\[Nn]/g, "").replace(/\\h/g, " ").replace(/\r?\n/g, "")
        .replace(/&(?:lrm|rlm);/g, "").replace(/&(?:amp|lt|gt|nbsp|#\w+);/g, " ");
    return [...shown].length;
}

/**
 * The measures of one cue: how long it shows, the gap to the next cue, which a last cue has
 * not, and its reading speed, which a cue that shows for no time has not, each with the reason
 * it is tinted, or "".
 *
 * @param {EditedCue} cue
 * @param {EditedCue | undefined} next
 * @returns {Measures}
 */
export function cueMeasure(cue, next) {
    const duration = cue.end - cue.start;
    const gap = next ? next.start - cue.end : null;
    const cps = duration > 0 ? readingLength(cue.text) / (duration / 1000) : null;
    return {
        duration,
        gap,
        cps,
        tints: {
            duration: duration < 0 ? TINT_BACKWARDS : duration < MIN_DURATION ? TINT_SHORT : duration > MAX_DURATION ? TINT_LONG : "",
            gap: gap === null ? "" : gap < 0 ? TINT_OVERLAP : gap < MIN_GAP ? TINT_GAP : "",
            cps: cps !== null && cps > MAX_CPS ? TINT_FAST : "",
        },
    };
}

/**
 * The measures of every cue, in the order of their starts.
 *
 * @param {EditedCue[]} cues
 * @returns {Measures[]}
 */
export function cueMeasures(cues) {
    return cues.map((cue, index) => cueMeasure(cue, cues[index + 1]));
}

/**
 * The places of a time's units in its text, from the left, by its separators: the last part is
 * the milliseconds when a point or a comma comes before it, and the seconds otherwise.
 *
 * @param {string} text
 * @returns {{start: number, end: number, unit: number}[]} each part, with the index of its unit in {@link TIME_UNITS}
 */
function timeParts(text) {
    /** @type {{start: number, end: number, unit: number}[]} */
    const parts = [];
    let start = 0;
    for (let index = 0; index <= text.length; index++) {
        if (index === text.length || /[:.,]/.test(text[index])) {
            parts.push({start, end: index, unit: 0});
            start = index + 1;
        }
    }
    const last = /[.,]/.test(text) ? 3 : 2;
    parts.forEach((part, index) => {
        part.unit = Math.max(0, last - (parts.length - 1 - index));
    });
    return parts;
}

/**
 * The part of a time's text the caret stands in: the one after the last separator before it.
 *
 * @param {ReturnType<typeof timeParts>} parts
 * @param {number} caret
 */
function partAt(parts, caret) {
    let found = parts[0];
    for (const part of parts) {
        if (part.start <= caret) {
            found = part;
        }
    }
    return found;
}

/**
 * Steps the unit of a time the caret is on, the hours, the minutes, the seconds, or the
 * milliseconds, carrying into the next unit as a clock does and never below zero. The time is
 * written out whole, and the caret stays in its unit.
 *
 * @param {string} text the time in the box
 * @param {number} caret
 * @param {number} by how many of the unit, below zero for an earlier time
 * @returns {{text: string, caret: number} | null} null for text that is not a time
 */
export function stepTime(text, caret, by) {
    const ms = parseTime(text);
    if (ms === null) {
        return null;
    }
    const at = Math.min(Math.max(0, caret), text.length);
    const part = partAt(timeParts(text), at);
    const written = formatTime(Math.max(0, ms + by * TIME_UNITS[part.unit]));
    const target = timeParts(written)[part.unit];
    return {text: written, caret: Math.min(target.start + (at - part.start), target.end)};
}

/**
 * Where the caret goes in a time when Left or Right moves it to the previous or the next unit:
 * the start of that unit, or the start of its own at either end.
 *
 * @param {string} text
 * @param {number} caret
 * @param {1 | -1} direction
 * @returns {number | null} null for text that is not a time
 */
export function moveTimeCaret(text, caret, direction) {
    if (parseTime(text) === null) {
        return null;
    }
    const parts = timeParts(text);
    const index = parts.indexOf(partAt(parts, caret));
    return parts[Math.min(Math.max(0, index + direction), parts.length - 1)].start;
}

/**
 * The cues on screen at a time of the video, which is never the case at the moment a cue ends.
 *
 * @param {{start: number, end: number}[]} cues in the order of their starts
 * @param {number} ms
 * @returns {number[]} their indexes
 */
export function playingAt(cues, ms) {
    const found = [];
    for (let index = 0; index < cues.length && cues[index].start <= ms; index++) {
        if (ms < cues[index].end) {
            found.push(index);
        }
    }
    return found;
}

/**
 * Sorts the cues by their starts, keeping the order of cues that start together.
 *
 * @param {EditedCue[]} cues
 * @returns {{cues: EditedCue[], order: number[]}} the sorted cues, and the index each had before
 */
export function sortCues(cues) {
    const order = cues.map((_, index) => index).sort((a, b) => cues[a].start - cues[b].start || a - b);
    return {cues: order.map((index) => cues[index]), order};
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
 * Gives a cue new times. A time inside the text of a WebVTT cue moves with the cue when the whole cue
 * moves, so its words still show one after the other when they are spoken.
 *
 * @param {EditedCue} cue
 * @param {{start: number, end: number}} times
 * @param {boolean} vtt whether the subtitle is a WebVTT one
 * @returns {EditedCue}
 */
function cueAt(cue, {start, end}, vtt) {
    const by = start - cue.start;
    return {...cue, start, end, text: vtt && by !== 0 && end - cue.end === by ? withMovedTimes(cue.text, by) : cue.text};
}

/**
 * Moves the cues at these indexes by a time, never to before the start of the video.
 *
 * @param {EditedCue[]} cues
 * @param {Iterable<number>} indexes
 * @param {number} ms
 * @param {boolean} [vtt] whether the subtitle is a WebVTT one
 * @returns {EditedCue[]}
 */
export function shiftCues(cues, indexes, ms, vtt = false) {
    const moved = new Set(indexes);
    return cues.map((cue, index) => {
        if (!moved.has(index)) {
            return cue;
        }
        const by = Math.max(ms, -cue.start, -cue.end);
        return cueAt(cue, {start: cue.start + by, end: cue.end + by}, vtt);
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
            return cue;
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
 * The cues as the video shows them while a person edits, which is what a save writes: a WebVTT cue's
 * text as the file holds it, and one cue at a time in a video that shows no more. An ASS or SSA file
 * comes this way only where its own text could not be written, so its cues show without their tags.
 *
 * The video gets the cues themselves and not a text to read them from, and a cue that did not change is
 * the one it had, so a change of one cue among thousands costs that cue.
 *
 * @param {EditedCue[]} cues
 * @param {Model} model
 * @returns {{start: number, end: number, text: string}[]} in seconds
 */
function shownOnVideo(cues, model) {
    const isVtt = model.format === "vtt";
    if (model.single && !isVtt && !isEventFormat(model)) {
        return oneCueAtATime(cues).flatMap(shownCue);
    }
    if (isVtt) {
        model.own ??= new Map(model.original.map((cue) => [cue.from, cue.text]));
    }
    return cues.flatMap((cue) => {
        const known = model.onVideo.get(cue);
        if (known) {
            return known;
        }
        const text = isVtt ? writtenText(cue.text, model.own?.get(cue.from) ?? "") : isEventFormat(model) ? plainText(cue.text) : cue.text;
        const shown = shownCue({...cue, text});
        model.onVideo.set(cue, shown);
        return shown;
    });
}

/**
 * A cue as the player reads it from a SubRip file, or none for a cue that shows nothing. Only a text a
 * file cannot hold as it is, such as one with an empty line, is written and read for it.
 *
 * @param {EditedCue} cue
 * @returns {{start: number, end: number, text: string}[]}
 */
function shownCue(cue) {
    const text = cue.text.trim();
    if (text === "" || cue.end <= cue.start) {
        return [];
    }
    if (/\r|-->|\n{2}/.test(text)) {
        return parseVttCues(srtOf([cue]));
    }
    return [{start: cue.start / 1000, end: cue.end / 1000, text}];
}

/** @param {Model} model @returns {boolean} whether the subtitle is an ASS or SSA one, which the video draws with its styles */
function isEventFormat(model) {
    return model.format === "ass" || model.format === "ssa";
}

/**
 * The text of an ASS or SSA file with the person's cues, as a save writes it, or null where the file's
 * text does not hold the cues the table was drawn from, as one that changed on the disk since.
 *
 * @param {Model} model
 * @param {EditedCue[]} cues
 * @param {string} source the file's own text
 * @returns {{text: string, drawn: string} | null} the whole text, and the text without the fonts inside the file
 */
function editedAss(model, cues, source) {
    if (model.file?.source !== source) {
        const whole = readEventFile(source);
        const isSame = whole.places.length === model.keys.length && whole.places.every((place, index) => {
            const event = whole.pieces[place].event;
            const cue = model.keys[index];
            return event !== null && event.start === cue.start && event.end === cue.end && event.text === cue.text;
        });
        const pieces = whole.pieces.map((piece) => piece.event === null ? {...piece, text: withoutAttachments(piece.text)} : piece);
        model.file = isSame ? {
            source,
            whole,
            lean: pieces.some((piece, index) => piece.text !== whole.pieces[index].text) ? {...whole, pieces} : whole,
            order: new Map(model.keys.map((cue, index) => [cue.key, index])),
        } : {source, whole: null};
    }
    const {file} = model;
    if (file.whole === null) {
        return null;
    }
    const text = editedEventFile(file.whole, cues, file.order);
    return {text, drawn: file.lean === file.whole ? text : editedEventFile(file.lean, cues, file.order)};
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
        return cue === own || (cue.from === own.from && cue.start === own.start && cue.end === own.end && cue.text === own.text);
    });
}

/**
 * What a person changed in a subtitle's list, as text to copy: each cue they wrote or moved, with its
 * times, and each one they deleted.
 *
 * @param {string} key
 * @returns {string} empty when the page never read the subtitle's own cues
 */
export function changesAsText(key) {
    const model = models.get(key);
    const cues = cuesOf(key);
    if (!model || !cues) {
        return "";
    }
    const own = new Map(model.original.map((cue) => [cue.from, cue]));
    const kept = new Set();
    const changed = cues.filter((cue) => {
        const was = kept.has(cue.from) ? undefined : own.get(cue.from);
        kept.add(cue.from);
        return !was || was.start !== cue.start || was.end !== cue.end || was.text !== cue.text;
    }).map((cue) => ({start: cue.start, end: cue.end, text: cue.text}));
    const deleted = model.original.filter((cue) => !kept.has(cue.from)).map((cue) => ({start: cue.start, end: cue.end, text: `(Deleted) ${cue.text}`}));
    return [...changed, ...deleted].sort((left, right) => left.start - right.start)
        .map((cue) => `${formatTime(cue.start)} --> ${formatTime(cue.end)}\n${cue.text}`).join("\n\n");
}

/**
 * Draws the Edit panel: the person's list where the page holds one, else the file's own.
 *
 * @param {HTMLElement} root the modal
 * @param {number} [scrolled] where the list was scrolled before the step was drawn again, which an
 *   empty list cannot be told before its rows are in it
 */
export function paintEdit(root, scrolled = 0) {
    const script = root.querySelector("[data-edit-cues]");
    if (!(script instanceof HTMLElement)) {
        return;
    }
    const key = String(script.dataset.key || "");
    if (script.dataset.editHeld !== undefined && models.has(key)) {
        // The file is still the one the page read, so the server left its cues out.
        paintTable(root, key, scrolled);
        return;
    }
    /** @type {FileCue[]} */
    let fileCues;
    try {
        fileCues = JSON.parse(script.textContent || "[]");
    } catch {
        return;
    }
    // The table keeps its cues in the order they start, which an ASS or SSA file need not do.
    const {cues: original} = sortCues(fileCues.map((cue) => ({start: cue.start, end: cue.end, text: cue.text, from: cue.key})));
    const known = models.get(key);
    if (!known || !sameAsFile(known.original, original)) {
        models.set(key, {original, undo: [], redo: [], checked: new Set(), anchor: -1, current: 0, shown: [], format: String(script.dataset.format || ""), single: script.dataset.oneCueAtATime !== undefined, keys: fileCues, file: null, blank: new Set(fileCues.filter((cue) => cue.text.trim() === "").map((cue) => cue.key)), warnings: [], at: null, drag: null, onVideo: new WeakMap(), own: null, moved: null, typing: null});
    }
    setHeld(key);
    paintTable(root, key, scrolled);
}

/**
 * @param {string} key
 * @returns {EditedCue[]} the subtitle's list as the person left it
 */
function listOf(key) {
    return cuesOf(key) ?? [...models.get(key)?.original ?? []];
}

/** The heads of the table, after the checkbox's, with what each column holds. */
const HEADS = [
    ["Cue", "data-table__num", ""],
    ["Start", "", ""],
    ["End", "", ""],
    ["Duration", "data-table__num", "How long the cue shows, in seconds. A tinted time is shorter or longer than a viewer can read comfortably."],
    ["Gap", "data-table__num", "The seconds from the end of this cue to the start of the next. A tinted gap is too short for a viewer to see that the subtitle changed."],
    ["Chars/sec", "data-table__num", "The cue's reading speed: its characters, spaces included, divided by its seconds on screen. A tinted speed is faster than a viewer can read."],
    ["Text", "", ""],
];

/**
 * What each row was drawn with, its start, end, text, and warnings, and what its measures show,
 * so a change draws again only the rows it touched.
 *
 * @type {WeakMap<HTMLTableRowElement, string>}
 */
const drawnRows = new WeakMap();
/** @type {WeakMap<HTMLTableRowElement, string>} */
const drawnMeasures = new WeakMap();
/** @type {WeakMap<HTMLTableRowElement, EditedCue>} the cue each row shows */
const drawnCues = new WeakMap();

/**
 * @param {EditedCue} cue
 * @param {string[]} warnings
 * @returns {string} what a row of this cue shows, but for its number and its measures
 */
function rowContent(cue, warnings) {
    return `${cue.start}\u0000${cue.end}\u0000${cue.text}\u0000${warnings.join("\n")}`;
}

/**
 * Draws the table of the list as the person left it. A change keeps the row of every cue it did not
 * change, with what a person typed in it that no change took yet, moves or numbers it again where the
 * change put it, and writes its warnings and its measures again only where they changed, which those of
 * the row before a changed cue do, because its gap ends at that cue. Every other row is drawn again, so a
 * change to one cue of thousands costs that cue's row.
 *
 * @param {HTMLElement} root
 * @param {string} key
 * @param {number} [scrolled] where a list drawn from nothing is scrolled to, unless the page knows its cue
 */
function paintTable(root, key, scrolled = 0) {
    const model = models.get(key);
    const host = root.querySelector("[data-edit-table]");
    if (!model || !(host instanceof HTMLElement)) {
        return;
    }
    const cues = listOf(key);
    model.shown = cues;
    model.moved = null;
    model.warnings = cueWarnings(cues, model.single, model.blank, !key.startsWith("external:"));
    const drawn = host.querySelector(":scope > table.sm-edit-table");
    const isDrawn = drawn instanceof HTMLTableElement && drawn.dataset.editKey === key;
    const table = isDrawn ? drawn : tableOf(key);
    if (!isDrawn) {
        host.replaceChildren(table);
    }
    sizeColumns(table, cues);
    model.at = drawCues(host, table.tBodies[0], cues, makerOf(root, model), model.at ?? {index: 0, within: scrolled});
    if (!isDrawn && cues.length <= WHOLE && scrolled > 0) {
        host.scrollTop = scrolled;
    }
    paintSelection(root, model);
    paintWarnings(root, model.warnings);
    paintHistory(root, model);
    paintDownload(root, key);
    const words = () => [{kind: /** @type {"text"} */ ("text"), cues: shownOnVideo(cues, model)}];
    if (isEventFormat(model)) {
        useEditedAss(root, (source) => editedAss(model, cues, source), words);
    } else {
        useSubtitles(root, words());
    }
    paintWave(root, key, cues, model.checked);
    if (!isDrawn) {
        followNewList(root);
    }
    paintPlaying(root, playingAt(cues, videoMs(root) ?? -1), true);
    if (focusAfterPaint !== null) {
        const {index, field, show} = focusAfterPaint;
        focusAfterPaint = null;
        const button = field.startsWith("action:") ? root.querySelector(`[data-action="${field.slice(7)}"]:not(:disabled)`) : null;
        const target = button
            ?? reach(root, index)?.querySelector(`[data-edit-field="${field}"]`)
            ?? reach(root, Math.max(0, model.current))?.querySelector(".sm-edit-play");
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            const row = target.closest("[data-edit-row]");
            if (!(row instanceof HTMLElement)) {
                target.scrollIntoView({block: "nearest"});
            } else if (show) {
                // The cue a button made or changed takes the cursor, so its row comes into view, as the
                // cue of a click does, and so does a row a typed time moved off the screen. The focus a
                // change only gives back to a row never pulls the list away from the video, or from
                // where a person scrolled it.
                revealRow(root, host, row);
            }
        }
    }
}

/**
 * Has the list of a subtitle just opened go to the cue being spoken, when it is another subtitle of a
 * video that plays. Beside a paused video it opens where it was left.
 *
 * @param {HTMLElement} root
 */
function followNewList(root) {
    const mark = spoken.get(root);
    if (mark) {
        Object.assign(mark, {cues: [], rows: [], follows: false});
    }
    if (stepPlayer(root)?.video.paused === false) {
        followVideo(root);
    }
}

/**
 * How the list of cues makes, finds, keeps, and marks its rows.
 *
 * @param {HTMLElement} root
 * @param {Model} model
 * @returns {import("app/subtitle-step-rows").Maker}
 */
function makerOf(root, model) {
    const cues = model.shown;
    const make = (/** @type {number} */ index) => cueRow(cues[index], index, model.warnings[index], cueMeasure(cues[index], cues[index + 1]));
    const text = (/** @type {HTMLElement} */ row) => row.querySelector("textarea");
    return {
        whole: WHOLE,
        make,
        gap: () => tableGap(8),
        text,
        lines: (cue, room) => cue.text.split("\n").reduce((/** @type {number} */ sum, /** @type {string} */ line) => sum + (room?.wrap(line) ?? 1), 0),
        asIs: (cue, row) => text(row)?.style.height === "" && text(row)?.value === cue.text,
        match: (indexes, rows) => matchRows(/** @type {HTMLTableRowElement[]} */ (rows), indexes, model, make),
        // The row a person is in stays with its cursor and its own undo, with the rows beside it, which
        // the Tab key goes to, and so does every row whose boxes hold what no change took yet.
        keep: (rows) => {
            const kept = [model.current];
            rows.forEach((row, index) => {
                if (row.contains(document.activeElement) || typedIn(row) !== null) {
                    kept.push(index);
                }
            });
            return kept.flatMap((index) => [index - 1, index, index + 1]);
        },
        drawn: (rows) => markRows(root, model, rows),
    };
}

/**
 * Shows on rows just drawn what the page knows of their cues: the selection, the mark of the cue being
 * spoken, and the times of a box of the waveform a person holds.
 *
 * @param {HTMLElement} root
 * @param {Model} model
 * @param {Map<number, HTMLTableRowElement>} rows
 */
function markRows(root, model, rows) {
    const mark = spoken.get(root);
    rows.forEach((row, index) => {
        selectRow(row, model.checked.has(index));
        const isPlaying = mark?.cues.includes(index) ?? false;
        showPlaying(row, isPlaying);
        if (isPlaying && mark && !mark.rows.includes(row)) {
            mark.rows.push(row);
        }
        if (model.drag?.index === index) {
            showTimes(row, model.drag.start, model.drag.end);
        }
    });
}

/**
 * Gives the columns of the numbers the width their longest value in the whole list needs, so no column
 * moves when a row with a longer one comes into the page, and tells a screen reader how many rows the
 * table has.
 *
 * @param {HTMLTableElement} table
 * @param {EditedCue[]} cues
 */
function sizeColumns(table, cues) {
    let [longest, shortest] = [0, 0];
    cues.forEach((cue, index) => {
        const gap = index + 1 < cues.length ? cues[index + 1].start - cue.end : 0;
        longest = Math.max(longest, cue.end - cue.start, gap);
        shortest = Math.min(shortest, cue.end - cue.start, gap);
    });
    const letters = Math.max((longest / 1000).toFixed(3).length, (shortest / 1000).toFixed(3).length);
    table.style.setProperty("--sm-edit-digits", String(String(cues.length).length));
    table.style.setProperty("--sm-edit-letters", String(letters));
    table.setAttribute("aria-rowcount", String(cues.length + 1));
}

/**
 * Brings a row a person went to into view, which stops the list from following the video when it moves.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} list
 * @param {HTMLElement} row
 * @param {"center" | "nearest"} [where]
 */
function revealRow(root, list, row, where = "nearest") {
    if (showRow(list, row, where)) {
        // The rows around it are drawn now, and it is shown again where one of them moved it.
        settleRows(list);
        showRow(list, row, where);
        movedByPerson(root);
    }
}

/**
 * The cues marked as being spoken, the rows that carry the mark, and whether the list follows them.
 *
 * @type {WeakMap<HTMLElement, {cues: number[], rows: Element[], follows: boolean}>}
 */
const spoken = new WeakMap();

/**
 * Marks the rows and the boxes of the cues being spoken. The mark is the video's alone, so it
 * changes neither the selection nor the cue a person is in.
 *
 * @param {HTMLElement} root
 * @param {number[]} cues their indexes
 * @param {boolean} [drawn] whether the table was drawn again, so its rows may have moved
 * @returns {number[]} the cues whose speech began since the last mark
 */
function paintPlaying(root, cues, drawn = false) {
    const last = spoken.get(root) ?? {cues: [], rows: [], follows: false};
    const began = cues.filter((index) => !last.cues.includes(index));
    if (!drawn && began.length === 0 && cues.length === last.cues.length) {
        return [];
    }
    last.rows.forEach((row) => showPlaying(row, false));
    if (drawn && cues.join() !== last.cues.join()) {
        // The change moved the cue being spoken, so a list that follows goes to its row again.
        last.follows = false;
    }
    last.cues = cues;
    last.rows = cues.map((index) => rowAt(root, index)).filter((row) => row !== null);
    last.rows.forEach((row) => showPlaying(row, true));
    spoken.set(root, last);
    paintWavePlaying(root, cues);
    return began;
}

/**
 * @param {Element} row
 * @param {boolean} on whether its cue is being spoken
 */
function showPlaying(row, on) {
    if (row.classList.contains("is-playing") === on) {
        return;
    }
    row.classList.toggle("is-playing", on);
    if (on) {
        row.setAttribute("aria-current", "true");
    } else {
        row.removeAttribute("aria-current");
    }
}

/**
 * @param {HTMLElement} root
 * @param {number} index
 * @returns {HTMLTableRowElement | null} the row of a cue, or null when it is not in the page
 */
function rowAt(root, index) {
    return root.querySelector(`[data-edit-table] tr[data-edit-row="${index}"]`);
}

/**
 * The row of a cue, which is drawn at its place when it is not in the page.
 *
 * @param {HTMLElement} root
 * @param {number} index
 * @returns {HTMLTableRowElement | null}
 */
function reach(root, index) {
    const list = root.querySelector("[data-edit-table]");
    return list instanceof HTMLElement ? reachRow(list, index) : null;
}

/**
 * The table with its head and no row.
 *
 * @param {string} key
 * @returns {HTMLTableElement}
 */
function tableOf(key) {
    const table = document.createElement("table");
    table.className = "data-table data-table--sm data-table--sticky data-table--top data-table--select sm-edit-table";
    table.dataset.editKey = key;
    table.createTHead().dataset.listHead = "";
    const head = /** @type {HTMLTableSectionElement} */ (table.tHead).insertRow();
    head.innerHTML = '<th scope="col" class="data-table__select"><input type="checkbox" data-action-change="subtitles.edit-check-all" aria-label="Check every cue"></th>';
    for (const [label, className, tip] of HEADS) {
        const th = document.createElement("th");
        th.scope = "col";
        th.className = className;
        th.textContent = label;
        if (tip !== "") {
            th.dataset.tooltip = tip;
        }
        head.append(th);
    }
    head.setAttribute("aria-rowindex", "1");
    table.createTBody();
    return table;
}

/**
 * @param {EditedCue} cue
 * @param {number} index
 * @param {string[]} warnings
 * @param {Measures} measures
 * @returns {HTMLTableRowElement}
 */
function cueRow(cue, index, warnings, measures) {
    const row = document.createElement("tr");
    row.dataset.editRow = String(index);
    row.setAttribute("aria-rowindex", String(index + 2));
    const number = index + 1;
    const check = row.insertCell();
    check.className = "data-table__select";
    check.append(checkbox(number));
    const play = row.insertCell();
    play.className = "data-table__num";
    // The sign of a warning has a place of its own before the number, which a row with no warning
    // keeps as well, so no number and no column moves when the first warning comes or the last goes.
    const sign = document.createElement("span");
    sign.className = "sm-edit-warn";
    const playButton = button(String(number), `Play cue ${number}`, "sm-edit-play");
    playButton.dataset.action = "subtitles.edit-play";
    play.append(sign, playButton);
    paintSign(row, warnings);
    row.insertCell().append(timeField(cue.start, "start", number));
    row.insertCell().append(timeField(cue.end, "end", number));
    for (const measure of ["duration", "gap", "cps"]) {
        const cell = row.insertCell();
        cell.className = "data-table__num sm-edit-measure";
        cell.dataset.editMeasure = measure;
    }
    paintMeasures(row, measures);
    const text = document.createElement("textarea");
    text.className = "control control--sm control--fit sm-edit-text";
    text.value = cue.text;
    text.defaultValue = cue.text;
    text.rows = Math.max(1, cue.text.split("\n").length);
    text.dir = cueDirection(cue.text);
    text.dataset.editField = "text";
    text.dataset.actionChange = "subtitles.edit-field";
    text.setAttribute("aria-label", `Text of cue ${number}`);
    row.insertCell().append(text);
    drawnRows.set(row, rowContent(cue, warnings));
    drawnCues.set(row, cue);
    return row;
}

/**
 * Shows a row's warnings as a sign before its number, which its tooltip and a screen reader say in words.
 *
 * @param {HTMLTableRowElement} row
 * @param {string[]} warnings
 */
function paintSign(row, warnings) {
    const sign = row.querySelector(".sm-edit-warn");
    row.classList.toggle("is-warned", warnings.length > 0);
    if (!(sign instanceof HTMLElement)) {
        return;
    }
    if (warnings.length === 0) {
        ["role", "aria-label", "data-tooltip"].forEach((name) => sign.removeAttribute(name));
        sign.replaceChildren();
        return;
    }
    sign.setAttribute("role", "img");
    sign.setAttribute("aria-label", warnings.join(" "));
    sign.dataset.tooltip = warnings.join(" ");
    sign.innerHTML = iconHtml("status-warning");
}

/**
 * The start, the end, and the text a row's boxes hold now, or null where a person typed nothing since
 * the row was drawn.
 *
 * @param {HTMLTableRowElement} row
 * @returns {string | null}
 */
function typedIn(row) {
    const boxes = [...row.querySelectorAll('[data-edit-field]:not([data-edit-field="check"])')].filter((box) => box instanceof HTMLInputElement || box instanceof HTMLTextAreaElement);
    return boxes.every((box) => box.value === box.defaultValue) ? null : boxes.map((box) => box.value).join("\u0000");
}

/**
 * Finds the row of each of these cues after a change: the row of a cue that did not change stays, with its
 * new number and with what a person typed in it that no change took yet, so a redraw never takes a letter
 * from them, and the rows of changed cues are drawn again. A row whose boxes hold what a person just typed
 * for its cue stays as well, so the box keeps the cursor and its own undo.
 *
 * @param {HTMLTableRowElement[]} drawn the rows in the page
 * @param {number[]} indexes
 * @param {Model} model
 * @param {(index: number) => HTMLTableRowElement} make
 * @returns {HTMLTableRowElement[]}
 */
function matchRows(drawn, indexes, model, make) {
    const {shown: cues, warnings} = model;
    const own = new Map(drawn.map((row) => [drawnCues.get(row), row]));
    const same = indexes.map((index) => {
        const row = own.get(cues[index]) ?? null;
        own.delete(cues[index]);
        return row;
    });
    /** @type {Map<string, HTMLTableRowElement[]>} */
    const kept = new Map();
    // Only a row whose cue is gone can hold what a person just typed for a changed cue.
    /** @type {Map<string, HTMLTableRowElement>} */
    const typed = new Map();
    own.forEach((row) => {
        const content = drawnRows.get(row) ?? "";
        kept.set(content, [...(kept.get(content) ?? []), row]);
        const now = typedIn(row);
        if (now !== null) {
            typed.set(now, row);
        }
    });
    return indexes.map((index, place) => {
        const cue = cues[index];
        const row = same[place] ?? takeTyped(typed, kept, cue) ?? takeAlike(kept, cue, warnings[index]);
        if (!row) {
            return make(index);
        }
        const content = rowContent(cue, warnings[index]);
        if (drawnRows.get(row) !== content) {
            paintSign(row, warnings[index]);
            drawnRows.set(row, content);
        }
        drawnCues.set(row, cue);
        if (Number(row.dataset.editRow) !== index) {
            numberRow(row, index);
        }
        if (typedIn(row) === null) {
            paintMeasures(row, cueMeasure(cue, cues[index + 1]));
        }
        return row;
    });
}

/**
 * Takes a row that shows a cue equal to this one, as after the file was read again.
 *
 * @param {Map<string, HTMLTableRowElement[]>} kept the rows no cue has taken, by what they were drawn with
 * @param {EditedCue} cue
 * @param {string[]} warnings
 * @returns {HTMLTableRowElement | null}
 */
function takeAlike(kept, cue, warnings) {
    const rows = kept.get(rowContent(cue, warnings));
    const found = rows?.findIndex((row) => holdsAsDrawn(row, cue)) ?? -1;
    return rows && found >= 0 ? rows.splice(found, 1)[0] : null;
}

/**
 * Takes the row in whose boxes a person typed this cue, and counts what they typed as drawn.
 *
 * @param {Map<string, HTMLTableRowElement>} typed the rows a person typed in, by what their boxes hold
 * @param {Map<string, HTMLTableRowElement[]>} kept the rows no cue has taken, by what they were drawn with
 * @param {EditedCue} cue
 * @returns {HTMLTableRowElement | null}
 */
function takeTyped(typed, kept, cue) {
    const key = [formatTime(cue.start), formatTime(cue.end), cue.text].join("\u0000");
    const row = typed.get(key);
    if (!row) {
        return null;
    }
    typed.delete(key);
    const rows = kept.get(drawnRows.get(row) ?? "");
    rows?.splice(rows.indexOf(row), 1);
    for (const box of row.querySelectorAll('[data-edit-field]:not([data-edit-field="check"])')) {
        if (box instanceof HTMLTextAreaElement || box instanceof HTMLInputElement) {
            box.defaultValue = box.value;
        }
        if (box instanceof HTMLTextAreaElement) {
            box.rows = Math.max(1, cue.text.split("\n").length);
        }
    }
    return row;
}

/**
 * Whether a row's boxes hold what they were drawn with, which typing that was never taken changes.
 *
 * @param {HTMLTableRowElement} row
 * @param {EditedCue} cue
 * @returns {boolean}
 */
function holdsAsDrawn(row, cue) {
    const box = (/** @type {string} */ field) => /** @type {HTMLInputElement | HTMLTextAreaElement | null} */ (row.querySelector(`[data-edit-field="${field}"]`));
    const start = box("start");
    const end = box("end");
    const text = box("text");
    return start?.value === formatTime(cue.start) && start.defaultValue === start.value
        && end?.value === formatTime(cue.end) && end.defaultValue === end.value
        && text?.value === cue.text && text.defaultValue === text.value;
}

/**
 * Gives a kept row the number of the place a change moved it to.
 *
 * @param {HTMLTableRowElement} row
 * @param {number} index
 */
function numberRow(row, index) {
    const number = index + 1;
    row.dataset.editRow = String(index);
    row.setAttribute("aria-rowindex", String(index + 2));
    row.querySelector('[data-edit-field="check"]')?.setAttribute("aria-label", `Check cue ${number}`);
    const play = row.querySelector(".sm-edit-play");
    if (play) {
        play.textContent = String(number);
        play.setAttribute("aria-label", `Play cue ${number}`);
    }
    row.querySelector('[data-edit-field="start"]')?.setAttribute("aria-label", `Start of cue ${number}`);
    row.querySelector('[data-edit-field="end"]')?.setAttribute("aria-label", `End of cue ${number}`);
    row.querySelector('[data-edit-field="text"]')?.setAttribute("aria-label", `Text of cue ${number}`);
}

/**
 * Writes a row's measures in its cells, tinting each past its limit with the reason as its
 * tooltip.
 *
 * @param {HTMLTableRowElement} row
 * @param {Measures} measures
 */
function paintMeasures(row, measures) {
    const values = {
        duration: (measures.duration / 1000).toFixed(3),
        gap: measures.gap === null ? "" : (measures.gap / 1000).toFixed(3),
        cps: measures.cps === null ? "" : measures.cps.toFixed(1),
    };
    const shown = `${values.duration}\u0000${values.gap}\u0000${values.cps}\u0000${measures.tints.duration}\u0000${measures.tints.gap}\u0000${measures.tints.cps}`;
    if (drawnMeasures.get(row) === shown) {
        return;
    }
    drawnMeasures.set(row, shown);
    for (const cell of row.querySelectorAll("[data-edit-measure]")) {
        const measure = /** @type {"duration" | "gap" | "cps"} */ (/** @type {HTMLElement} */ (cell).dataset.editMeasure);
        const tint = measures.tints[measure];
        cell.textContent = values[measure];
        cell.classList.toggle("sm-edit-over", tint !== "");
        if (tint === "") {
            delete (/** @type {HTMLElement} */ (cell)).dataset.tooltip;
        } else {
            /** @type {HTMLElement} */ (cell).dataset.tooltip = tint;
        }
    }
}

/**
 * Measures a row again from what its boxes hold now, and the row above it, whose gap ends at
 * this row's start, so the measures follow a person's typing before the change is taken. A
 * time that is not a time yet counts as the cue's own.
 *
 * @param {HTMLTableRowElement} row
 * @param {EditedCue[]} cues
 */
function measureLive(row, cues) {
    const root = row.closest("#subtitle-manager");
    const index = Number(row.dataset.editRow);
    if (!(root instanceof HTMLElement) || !cues[index]) {
        return;
    }
    // A cue whose row is not in the page has its own times.
    const typed = (/** @type {number} */ at) => {
        const cue = cues[at];
        const tr = cue ? rowAt(root, at) : null;
        if (!tr || !cue) {
            return cue;
        }
        const box = (/** @type {string} */ field) => tr.querySelector(`[data-edit-field="${field}"]`);
        const start = box("start");
        const end = box("end");
        const text = box("text");
        return {
            ...cue,
            start: start instanceof HTMLInputElement ? parseTime(start.value) ?? cue.start : cue.start,
            end: end instanceof HTMLInputElement ? parseTime(end.value) ?? cue.end : cue.end,
            text: text instanceof HTMLTextAreaElement ? text.value : cue.text,
        };
    };
    const own = typed(index);
    paintMeasures(row, cueMeasure(own, typed(index + 1)));
    const above = rowAt(root, index - 1);
    if (above) {
        paintMeasures(above, cueMeasure(typed(index - 1), own));
    }
}

/**
 * @param {Element} row
 * @param {boolean} on whether its cue is selected, which its checkbox shows as well
 */
function selectRow(row, on) {
    row.classList.toggle("is-selected", on);
    const box = row.querySelector('[data-edit-field="check"]');
    if (box instanceof HTMLInputElement) {
        box.checked = on;
    }
}

/**
 * Shows the selection on the rows and their checkboxes, and turns Set In and Set Out on for
 * one selected cue while the video shows.
 *
 * @param {HTMLElement} root
 * @param {Model} model
 */
function paintSelection(root, model) {
    const host = root.querySelector("[data-edit-table]");
    host?.querySelectorAll("[data-edit-row]").forEach((row) => selectRow(row, model.checked.has(Number(/** @type {HTMLElement} */ (row).dataset.editRow))));
    paintWaveSelection(root, model.checked);
    const all = host?.querySelector('[data-action-change="subtitles.edit-check-all"]');
    if (all instanceof HTMLInputElement) {
        all.checked = model.shown.length > 0 && model.checked.size === model.shown.length;
        all.indeterminate = model.checked.size > 0 && !all.checked;
    }
    const shown = videoShown(root);
    const usable = model.checked.size === 1 && shown;
    root.querySelectorAll('[data-action="subtitles.edit-set-in"], [data-action="subtitles.edit-set-out"]').forEach((setter) => {
        const edge = /** @type {HTMLElement} */ (setter).dataset.action === "subtitles.edit-set-in" ? "start" : "end";
        /** @type {HTMLButtonElement} */ (setter).disabled = !usable;
        /** @type {HTMLElement} */ (setter).dataset.tooltip = usable
            ? `Sets the ${edge} of the selected cue to the video's time (Alt+${edge === "start" ? "I" : "O"})`
            : shown ? `Select one cue to set its ${edge} to the video's time.` : `Show the video to set a cue's ${edge} to its time.`;
    });
}

/**
 * Whether the step's video shows, which Set In and Set Out need. A video that is still loading
 * shows, and a press before it plays says so as Insert Cue does.
 *
 * @param {HTMLElement} root
 * @returns {boolean}
 */
function videoShown(root) {
    const host = root.querySelector("[data-step-player]");
    return host instanceof HTMLElement && !host.hidden;
}

/**
 * @param {number} number
 * @returns {HTMLInputElement}
 */
function checkbox(number) {
    const input = document.createElement("input");
    input.type = "checkbox";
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
 * A time box, which Up and Down step and Left and Right move through by its units.
 *
 * @param {number} ms
 * @param {"start" | "end"} edge
 * @param {number} number
 * @returns {HTMLInputElement}
 */
function timeField(ms, edge, number) {
    const input = document.createElement("input");
    input.type = "text";
    input.className = "control control--sm control--mono sm-edit-time-input";
    input.value = formatTime(ms);
    input.defaultValue = input.value;
    input.dataset.editField = edge;
    input.dataset.actionChange = "subtitles.edit-field";
    input.setAttribute("aria-label", `${edge === "start" ? "Start" : "End"} of cue ${number}`);
    input.setAttribute("spellcheck", "false");
    return input;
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
    /** @type {Map<string, number>} */
    const counts = new Map();
    warnings.forEach((list) => list.forEach((warning) => counts.set(warning, (counts.get(warning) ?? 0) + 1)));
    const count = (/** @type {string} */ warning) => counts.get(warning) ?? 0;
    const lines = [
        [count(WARN_OVERLAP), "cue overlaps the next cue", "cues overlap the next cue"],
        [count(WARN_SHORTENED), "cue overlaps the next cue, and the video shows one cue at a time, so saving ends it where the next one starts", "cues overlap the next cue, and the video shows one cue at a time, so saving ends each where the next one starts"],
        [count(WARN_JOINED), "cue starts at the same time as another cue, so saving joins them into one", "cues start at the same time as another cue, so saving joins them into one"],
        [count(WARN_BACKWARDS), "cue ends before it starts", "cues end before they start"],
        [count(WARN_ENDED), "cue ends before it starts, so saving ends it where it starts", "cues end before they start, so saving ends each where it starts"],
        [count(WARN_EMPTY), "cue has no text, so saving leaves it out", "cues have no text, so saving leaves them out"],
        [count(WARN_BLANK), "cue has no text, so it shows nothing", "cues have no text, so they show nothing"],
    ].filter(([n]) => Number(n) > 0).map(([n, one, many]) => `${formatCount(Number(n))} ${countNoun(Number(n), String(one), String(many))}.`);
    host.replaceChildren();
    if (lines.length > 0) {
        host.innerHTML = calloutHtml(lines.join(" "), {tone: "warning", small: true, extra: "sm-note", tag: "p"});
    }
}

/**
 * Download downloads the file as it was last saved, so while the list holds edits that are not
 * saved, its tooltip says they are not in it.
 *
 * @param {HTMLElement} root
 * @param {string} key
 */
function paintDownload(root, key) {
    const link = root.querySelector("[data-edit-download]");
    if (!(link instanceof HTMLElement)) {
        return;
    }
    link.dataset.savedTip ??= String(link.dataset.tooltip || "");
    link.dataset.tooltip = cuesOf(key) === null ? link.dataset.savedTip : `${link.dataset.savedTip}, without the edits you have not saved`;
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
 * A box gives its change as it loses the focus, so the table is drawn again a moment later, once the
 * focus has moved, and the redraw gives it back to where the person moved it. Whatever a person does
 * before that has the table drawn first, through {@link context}, because the rows still have the
 * numbers of the list before the change. While a button is held on the list, the table waits for its
 * release, as {@link afterHold} says. Every other change is drawn at once.
 *
 * @param {HTMLElement} root
 * @param {EditedCue[]} next
 * @param {{index: number, field: string} | null} focus the cue and the field to focus, by index in `next`
 * @param {{history?: boolean, later?: boolean}} [how] `history` is false for an undo or a redo, which keep
 *   their own lists, and `later` is true for the change of a box that loses the focus
 */
function commit(root, next, focus, {history = true, later = false} = {}) {
    const key = focusKey() || currentKey(root);
    const model = models.get(key);
    if (!model) {
        return;
    }
    const before = listOf(key);
    if (model.drag !== null) {
        // The row of a box that was held when another change came shows its cue's own times again.
        const row = rowAt(root, model.drag.index);
        const held = before[model.drag.index];
        if (row && held) {
            showTimes(row, held.start, held.end);
        }
        model.drag = null;
    }
    const sameCues = history && next.length === before.length;
    if (history) {
        model.undo.push(before);
        model.redo = [];
    }
    const {cues, order} = sortCues(next);
    const moved = new Map(order.map((old, index) => [old, index]));
    model.checked = new Set(Array.from(model.checked).map((old) => moved.get(old)).filter((index) => index !== undefined));
    model.anchor = moved.get(model.anchor) ?? -1;
    // The cue a person is in stays that cue in its new place, because Split, Merge, and Insert act on it
    // whether or not the focus is in its row.
    const current = sameCues ? moved.get(model.current) : sameCue(before[model.current], cues);
    model.current = Math.max(0, Math.min(current ?? model.current, cues.length - 1));
    keepDraggedCue(root, cues, sameCues ? moved : null);
    const wasOwn = sameAsFile(before, model.original);
    const isOwn = sameAsFile(cues, model.original);
    setCues(key, isOwn ? null : cues);
    if (later) {
        const until = model.moved;
        model.moved = until === null ? moved : new Map(Array.from(until, ([row, index]) => [row, moved.get(index) ?? index]));
    }
    // The list on the left and the Apply button count the files a person changed, which the server
    // draws, so step 2 is drawn again when this file turns edited or unedited.
    const turned = wasOwn !== isOwn;
    if (turned) {
        readySave(root, isOwn);
    }
    if (!later) {
        drawChange(root, key, turned, focus === null ? null : {index: moved.get(focus.index) ?? focus.index, field: focus.field});
        return;
    }
    clearTimeout(waiting?.timer);
    waiting = {root, key, turned: turned || waiting?.turned === true, timer: setTimeout(() => afterHold(() => drawNow(root)), 0)};
}

/**
 * Draws a change that was taken, with the focus where it was, or at the cue and the field the change names.
 * The table and the buttons stay in the page, so nothing a person does until the server has drawn the
 * step is lost.
 *
 * @param {HTMLElement} root
 * @param {string} key
 * @param {boolean} turned whether the file turned edited or unedited
 * @param {{index: number, field: string} | null} focus
 */
function drawChange(root, key, turned, focus) {
    const model = models.get(key);
    if (model && currentKey(root) === key) {
        const target = focus ?? focusedField(root, model);
        if (target !== null) {
            model.current = Math.max(0, Math.min(target.index < 0 ? model.current : target.index, listOf(key).length - 1));
            focusAfterPaint = {index: model.current, field: target.field, show: focus !== null || (!isFollowing(root) && isOnScreen(root, document.activeElement))};
        }
        paintTable(root, key);
    }
    if (turned) {
        requestStepRender();
    }
}

/**
 * Whether the row an element stands in is in the part of the list a person sees.
 *
 * @param {HTMLElement} root
 * @param {Element | null} element
 * @returns {boolean}
 */
function isOnScreen(root, element) {
    const row = element?.closest("[data-edit-row]");
    const list = row?.closest("[data-edit-table]");
    if (!row || !list || !root.contains(list)) {
        return false;
    }
    const [view, own] = [list.getBoundingClientRect(), row.getBoundingClientRect()];
    return own.bottom > view.top && own.top < view.bottom;
}

/**
 * Takes the text a person typed in a cue's box into the list at once, so Save, its count, and the
 * questions before the step is left or the dialog closes know of it while the box keeps the focus. The
 * first letter of a visit to the box puts the list as it was on the undo list, and the rest join that
 * change, which {@link finishTyping} ends. A text never moves its cue, so the table is not drawn again
 * until then and the row stays under the cursor, while the server draws Save with its count as soon as
 * the file turns edited. A time waits for its box to be left, as the "subtitles.edit-field" action says,
 * and only readies Save while it reads as another time.
 *
 * @param {HTMLElement} box
 */
function takeLetters(box) {
    const at = context(box, false);
    const field = box.dataset.editField;
    if (!at || !(box instanceof HTMLInputElement || box instanceof HTMLTextAreaElement)) {
        return;
    }
    const {model, key, cues, index} = at;
    const cue = cues[index];
    if (!cue) {
        return;
    }
    if (field === "start" || field === "end") {
        // A time that reads as another one readies Save of a file with no other edit, and Save or
        // Ctrl+S takes it, through takeTypedBeforeSave.
        const save = at.root.querySelector('[data-action="subtitles.apply"]');
        const ms = parseTime(box.value);
        if (cuesOf(key) === null && save instanceof HTMLButtonElement) {
            save.disabled = ms === null || ms === cue[field];
        }
        return;
    }
    if (field !== "text" || box.value === cue.text) {
        return;
    }
    if (model.typing?.box !== box) {
        finishTyping(at.root);
        const before = listOf(key);
        model.typing = {box, before, redo: model.redo};
        model.undo.push(before);
        model.redo = [];
    }
    const wasOwn = cuesOf(key) === null;
    cues[index] = {...cue, text: box.value};
    const isOwn = sameAsFile(cues, model.original);
    setCues(key, isOwn ? null : cues);
    paintHistory(at.root, model);
    if (wasOwn !== isOwn) {
        readySave(at.root, isOwn);
        requestStepRender();
    }
}

/**
 * Makes Save ready for the click that follows at once, when a file turns edited, because the server
 * draws its count a moment later. A press on Save takes the time in the box it leaves, so this readies
 * Save before the press ends in a click.
 *
 * @param {HTMLElement} root
 * @param {boolean} isOwn whether the list is the file's own again
 */
function readySave(root, isOwn) {
    const save = root.querySelector('[data-action="subtitles.apply"]');
    if (!isOwn && save instanceof HTMLButtonElement) {
        save.disabled = false;
    }
}

/**
 * Takes everything typed in the step before it saves: the text of a cue as one change, and a time in the
 * box that has the focus, which Ctrl+S saves without leaving the box.
 *
 * @param {HTMLElement} root
 */
export function takeTypedBeforeSave(root) {
    finishTyping(root);
    const box = document.activeElement;
    if (box instanceof HTMLInputElement && root.contains(box) && box.matches('[data-edit-row] [data-edit-field="start"], [data-edit-row] [data-edit-field="end"]')
        && box.value !== box.defaultValue) {
        box.dispatchEvent(new Event("change", {bubbles: true}));
    }
}

/**
 * Ends what a person typed in one box as one change: the list is sorted and the table drawn again as
 * for any change, and a visit that left the list as it was leaves nothing on the undo list.
 *
 * @param {HTMLElement} root
 */
function finishTyping(root) {
    const key = currentKey(root);
    const model = models.get(key);
    const run = model?.typing;
    if (!model || !run) {
        return;
    }
    model.typing = null;
    const now = listOf(key);
    if (now.length === run.before.length && sameAsFile(now, run.before)) {
        model.undo.pop();
        model.redo = run.redo;
        paintHistory(root, model);
        return;
    }
    commit(root, now, null, {history: false, later: true});
}

/**
 * Draws the change of a box that still waits to be drawn, so the rows have the numbers of the list as it
 * is.
 *
 * @param {HTMLElement} root
 */
function drawNow(root) {
    if (waiting === null || waiting.root !== root) {
        return;
    }
    const {key, turned, timer} = waiting;
    waiting = null;
    clearTimeout(timer);
    drawChange(root, key, turned, null);
}

/**
 * Where a cue stands in a list that other cues joined or left, or an undo gave back: at the cue of the
 * file it came from, with its own text where a split made two of it.
 *
 * @param {EditedCue | undefined} cue
 * @param {EditedCue[]} cues
 * @returns {number | undefined}
 */
function sameCue(cue, cues) {
    if (!cue || cue.from === "") {
        return undefined;
    }
    const found = cues.findIndex((other) => other.from === cue.from && other.text === cue.text);
    const index = found >= 0 ? found : cues.findIndex((other) => other.from === cue.from);
    return index < 0 ? undefined : index;
}

/**
 * The cue and the field that hold the focus in the table, so a redraw gives it back.
 *
 * @param {HTMLElement} root
 * @param {Model} model
 * @returns {{index: number, field: string} | null}
 */
function focusedField(root, model) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !root.contains(active)) {
        return null;
    }
    const row = active.closest("[data-edit-row]");
    if (row instanceof HTMLElement) {
        return {index: indexOfRow(row, model), field: active.dataset.editField || "play"};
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
 * What an action or an event acts on: the subtitle the step shows, its list, and the cue of the row the
 * element stands in, or else the cue the person was last in. A change that waits to be drawn is drawn
 * first, so whatever happens next finds each cue in its own row.
 *
 * @param {HTMLElement} element
 * @param {boolean} [draws] false while the focus moves, which a redraw would take to another box
 * @returns {{root: HTMLElement, key: string, model: Model, cues: EditedCue[], index: number} | null}
 */
function context(element, draws = true) {
    const root = element.closest("#subtitle-manager");
    if (!(root instanceof HTMLElement)) {
        return null;
    }
    const key = currentKey(root);
    const model = models.get(key);
    if (!model) {
        return null;
    }
    const row = element.closest("[data-edit-row]");
    const own = row instanceof HTMLElement ? indexOfRow(row, model) : null;
    if (draws) {
        drawNow(root);
    }
    return {root, key, model, cues: listOf(key), index: own ?? model.current};
}

/**
 * The index of the cue a row in the page shows, also while a change that moved it waits to be drawn.
 *
 * @param {HTMLElement} row
 * @param {Model} model
 * @returns {number}
 */
function indexOfRow(row, model) {
    const index = Number(row.dataset.editRow);
    return model.moved?.get(index) ?? index;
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
    const root = element.closest("#subtitle-manager");
    if (root instanceof HTMLElement) {
        finishTyping(root);
    }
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
    at.model.anchor = -1;
    commit(at.root, list, null, {history: false});
}

/**
 * Sets the start or the end of the one selected cue to the video's time, which Set In and Set
 * Out do, and their buttons are off unless one cue is selected and the video shows.
 *
 * @param {HTMLElement} element
 * @param {"start" | "end"} edge
 */
function setEdge(element, edge) {
    const at = context(element);
    if (!at || at.model.checked.size !== 1 || !videoShown(at.root)) {
        return;
    }
    const ms = videoTime(at.root);
    const index = Array.from(at.model.checked)[0];
    if (ms === null || !at.cues[index]) {
        return;
    }
    at.cues[index] = {...at.cues[index], [edge]: ms};
    commit(at.root, at.cues, null);
}

registerActions({
    "subtitles.edit-field": (element) => {
        const at = context(element, false);
        if (!at || !(element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement)) {
            return;
        }
        if (at.model.typing?.box === element) {
            // Enter or the box's own change ends what was typed in it, which the list already holds.
            finishTyping(at.root);
            at.cues = listOf(at.key);
        }
        const {index} = at;
        const cue = at.cues[index];
        const field = String(element.dataset.editField || "");
        if (!cue) {
            return;
        }
        if (field === "text") {
            if (element.value !== cue.text) {
                at.cues[index] = {...cue, text: element.value};
                commit(at.root, at.cues, null, {later: true});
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
            commit(at.root, at.cues, null, {later: true});
        } else {
            element.value = formatTime(ms);
        }
    },
    "subtitles.edit-set-in": (element) => setEdge(element, "start"),
    "subtitles.edit-set-out": (element) => setEdge(element, "end"),
    "subtitles.edit-play": (element) => {
        const at = context(element);
        const player = at ? stepPlayer(at.root) : null;
        const cue = at?.cues[at.index];
        if (!at || !cue) {
            return;
        }
        at.model.current = at.index;
        if (!player) {
            videoTime(at.root);
            return;
        }
        player.seek(cue.start / 1000);
        player.play();
        followVideo(at.root);
    },
    "subtitles.edit-check-all": (element) => {
        const at = context(element);
        if (!at || !(element instanceof HTMLInputElement)) {
            return;
        }
        at.model.checked = element.checked ? new Set(at.cues.map((_, index) => index)) : new Set();
        at.model.anchor = -1;
        paintSelection(at.root, at.model);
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
        const text = reach(at.root, index)?.querySelector('[data-edit-field="text"]');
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
        at.model.anchor = -1;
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
        commit(at.root, shiftCues(at.cues, at.model.checked, ms, at.model.format === "vtt"), null);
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
                const list = at.root.querySelector("[data-edit-table]");
                const row = reach(at.root, index);
                const text = row?.querySelector('[data-edit-field="text"]');
                if (text instanceof HTMLTextAreaElement && list instanceof HTMLElement && row) {
                    text.focus({preventScroll: true});
                    revealRow(at.root, list, row);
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
    const at = row instanceof HTMLElement ? context(row, false) : null;
    if (at && row instanceof HTMLElement) {
        at.model.current = at.index;
        const list = row.closest("[data-edit-table]");
        if (list instanceof HTMLElement) {
            // The Tab key goes on to the row beside this one, so that one is in the page by now.
            const shown = Number(row.dataset.editRow);
            settleRows(list, !rowAt(at.root, shown - 1) || !rowAt(at.root, shown + 1));
        }
    }
});

/**
 * The row of the Edit step's table an event happened in, with the step's state.
 *
 * @param {EventTarget | null} target
 * @returns {{row: HTMLTableRowElement, index: number, at: NonNullable<ReturnType<typeof context>>} | null}
 */
function rowEvent(target) {
    if (!(target instanceof Element)) {
        return null;
    }
    const row = target.closest("#subtitle-manager [data-edit-table] [data-edit-row]");
    const at = row instanceof HTMLTableRowElement ? context(row) : null;
    return row instanceof HTMLTableRowElement && at ? {row: rowAt(at.root, at.index) ?? row, index: at.index, at} : null;
}

/**
 * Shows the times of a dragged box in its cue's row.
 *
 * @param {HTMLTableRowElement} row
 * @param {number} start
 * @param {number} end
 */
function showTimes(row, start, end) {
    for (const [field, ms] of [["start", start], ["end", end]]) {
        const box = row.querySelector(`[data-edit-field="${field}"]`);
        if (box instanceof HTMLInputElement) {
            box.value = formatTime(Number(ms));
        }
    }
}

// The waveform's boxes select rows as the rows do, show a drag in the cue's row as it goes, and
// take the drag as one change when the box is let go. A click on the sound moves the video.
onStrip({
    select(root, index, mods) {
        const at = context(root);
        if (!at || !at.cues[index]) {
            return;
        }
        at.model.anchor = clickSelection(at.model.checked, at.model.anchor, index, mods, at.cues.map((_, position) => position));
        at.model.current = index;
        paintSelection(root, at.model);
        const list = root.querySelector("[data-edit-table]");
        const row = reach(root, index);
        if (list instanceof HTMLElement && row) {
            revealRow(root, list, row, autoScroll(root) ? "center" : "nearest");
        }
    },
    preview(root, index, start, end) {
        const at = context(root);
        const cue = at?.cues[index];
        if (!at || !cue) {
            return;
        }
        // A row that comes into the page during the drag shows the times as well.
        at.model.drag = cue.start === start && cue.end === end ? null : {index, start, end};
        const row = rowAt(root, index);
        if (row) {
            showTimes(row, start, end);
            measureLive(row, at.cues);
        }
    },
    commit(root, index, start, end) {
        const at = context(root);
        const cue = at?.cues[index];
        if (!at || !cue || (cue.start === start && cue.end === end)) {
            return;
        }
        at.cues[index] = cueAt(cue, {start, end}, at.model.format === "vtt");
        commit(root, at.cues, null);
    },
    nudge(root, edge, by, total) {
        const at = context(root);
        if (!at || at.model.checked.size !== 1) {
            return;
        }
        const index = Array.from(at.model.checked)[0];
        const cue = at.cues[index];
        if (!cue) {
            return;
        }
        const times = dragged(cue, edge, by, total);
        if (cue.start === times.start && cue.end === times.end) {
            return;
        }
        at.cues[index] = cueAt(cue, times, at.model.format === "vtt");
        commit(root, at.cues, null);
    },
    seek(root, ms) {
        const player = stepPlayer(root);
        if (player) {
            player.seek(ms / 1000);
            followVideo(root);
        }
    },
});

// The waveform and the list follow the video. The list moves when a cue begins and keeps its place
// between two cues and when a shorter cue over a longer one ends, so it never goes back and forth.
onFollow({
    held(root) {
        const active = document.activeElement;
        const typing = active instanceof Element && root.contains(active) && active.matches('[data-edit-row] [data-edit-field="text"], [data-edit-row] [data-edit-field="start"], [data-edit-row] [data-edit-field="end"]');
        return typing || isDraggingBox(root);
    },
    tell(root, ms, how, dt) {
        const cues = models.get(currentKey(root))?.shown;
        const list = root.querySelector("[data-edit-table]");
        if (!cues || !(list instanceof HTMLElement)) {
            return;
        }
        moveWave(root, ms, how, dt);
        const now = playingAt(cues, ms);
        const began = paintPlaying(root, now);
        const mark = spoken.get(root) ?? {cues: now, rows: [], follows: false};
        // A list that begins to follow, or follows again, goes to the cue being spoken then.
        const next = (how === "follow" && !mark.follows) || how === "show" ? now.at(-1) : began.at(-1);
        const row = next === undefined || how === "still" ? null : reach(root, next);
        mark.follows = how === "follow";
        spoken.set(root, mark);
        if (how === "follow") {
            if (row) {
                glideToRow(list, row);
            }
            glideList(list, dt);
        } else if (how === "show" && row) {
            showRow(list, row, "center");
        }
    },
});

// A click on a row selects it as a click on the main page's rows does, and its checkbox is a
// Ctrl-click, while a click in one of its boxes or on its play button is the box's or the
// button's. The second click of a double-click leaves the selection to the first.
document.addEventListener("click", (event) => {
    const found = rowEvent(event.target);
    const target = /** @type {Element} */ (event.target);
    if (!found || event.detail > 1) {
        return;
    }
    const box = target.closest('[data-edit-field="check"]') !== null;
    if (!box && target.closest("input, textarea, button, select, a, label") !== null) {
        return;
    }
    // A Ctrl+click on a Mac is a right-click, which checks nothing, the row's checkbox included.
    if (opensTheMenu(event)) {
        if (box) {
            event.preventDefault();
        }
        return;
    }
    const {at, index} = found;
    const order = at.cues.map((_, position) => position);
    const modifiers = box ? {ctrl: !event.shiftKey, shift: event.shiftKey} : {ctrl: addsToSelection(event), shift: event.shiftKey};
    at.model.anchor = clickSelection(at.model.checked, at.model.anchor, index, modifiers, order);
    at.model.current = index;
    paintSelection(at.root, at.model);
    if (autoScroll(at.root)) {
        showCue(at.root, index);
    }
});

// A double-click on a row, outside its boxes, plays the video from the cue's start, as the row's
// number does.
document.addEventListener("dblclick", (event) => {
    const found = rowEvent(event.target);
    if (!found || /** @type {Element} */ (event.target).closest("input, textarea, button, select, a, label") !== null) {
        return;
    }
    const cue = found.at.cues[found.index];
    const player = stepPlayer(found.at.root);
    if (!cue) {
        return;
    }
    if (!player) {
        videoTime(found.at.root);
        return;
    }
    player.seek(cue.start / 1000);
    player.play();
    followVideo(found.at.root);
});

// The list takes what a person types in a row as it comes, and the measures follow it.
document.addEventListener("input", (event) => {
    const found = rowEvent(event.target);
    if (found && /** @type {Element} */ (event.target).matches("[data-edit-field]")) {
        takeLetters(/** @type {HTMLElement} */ (event.target));
        measureLive(found.row, found.at.cues);
    }
    if (found && event.target instanceof HTMLTextAreaElement) {
        event.target.dir = cueDirection(event.target.value);
    }
});

// A time the arrow keys stepped is taken as one change when its box is left, as a typed one is, and
// what was typed in a box ends as one change when the box is left.
document.addEventListener("focusout", (event) => {
    const box = event.target;
    if (box instanceof HTMLInputElement && box.dataset.editStepped !== undefined) {
        delete box.dataset.editStepped;
        box.dispatchEvent(new Event("change", {bubbles: true}));
    }
    const root = box instanceof HTMLElement ? box.closest("#subtitle-manager") : null;
    if (root instanceof HTMLElement && models.get(currentKey(root))?.typing?.box === box) {
        finishTyping(root);
    }
});

// Set In and Set Out need the video, so they turn off while it is hidden.
document.addEventListener(VIDEO_SIZE_EVENT, (event) => {
    const root = event.target;
    const model = root instanceof HTMLElement ? models.get(currentKey(root)) : undefined;
    if (root instanceof HTMLElement && model) {
        paintSelection(root, model);
    }
}, true);

/**
 * Up and Down step the unit of a time the caret is on by one, or by ten with Shift, and Left and
 * Right move the caret to the previous or the next unit. A box that holds no time keeps the keys' own
 * meaning, and so do Left and Right with Shift, which select text.
 *
 * @param {KeyboardEvent} event
 * @param {HTMLInputElement} box
 * @returns {boolean} whether the key was taken
 */
function timeKey(event, box) {
    const caret = box.selectionStart ?? box.value.length;
    if (event.key === "ArrowUp" || event.key === "ArrowDown") {
        const stepped = stepTime(box.value, caret, (event.key === "ArrowUp" ? 1 : -1) * (event.shiftKey ? 10 : 1));
        if (stepped === null) {
            return false;
        }
        box.value = stepped.text;
        box.setSelectionRange(stepped.caret, stepped.caret);
        box.dataset.editStepped = "";
        const found = rowEvent(box);
        if (found) {
            measureLive(found.row, found.at.cues);
        }
        return true;
    }
    const moved = moveTimeCaret(box.value, caret, event.key === "ArrowRight" ? 1 : -1);
    if (moved === null) {
        return false;
    }
    box.setSelectionRange(moved, moved);
    return true;
}

document.addEventListener("keydown", (event) => {
    const target = event.target;
    if (!(target instanceof HTMLElement)) {
        return;
    }
    // The shortcuts work wherever the focus is in the dialog while it shows the Edit step, because a
    // click on a row leaves the focus on the dialog itself.
    const edit = /** @type {HTMLElement | null} */ (document.querySelector("#subtitle-manager [data-step-action=\"edit\"]"));
    const here = edit !== null && (target === document.body || target.closest("#subtitle-manager") !== null);
    // Set In and Set Out, which a person presses while the video plays, work in a box as well, because
    // Alt with a letter types nothing there on Windows and Linux.
    if (here && event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey
        && (event.code === "KeyI" || event.code === "KeyO")) {
        event.preventDefault();
        const setter = edit.querySelector(`[data-action="subtitles.edit-set-${event.code === "KeyI" ? "in" : "out"}"]`);
        if (setter instanceof HTMLButtonElement && !setter.disabled) {
            setter.click();
        }
        return;
    }
    if (!here) {
        return;
    }
    if (event.key === "Enter" && !event.shiftKey && (target.matches("[data-edit-find]") || target.matches("[data-edit-shift]"))) {
        event.preventDefault();
        const action = target.matches("[data-edit-find]") ? "subtitles.edit-find" : "subtitles.edit-shift";
        target.closest("#subtitle-manager")?.querySelector(`[data-action="${action}"]`)?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        return;
    }
    const plain = !event.altKey && !event.ctrlKey && !event.metaKey;
    if (plain && target instanceof HTMLInputElement && target.matches('[data-edit-field="start"], [data-edit-field="end"]')
        && (event.shiftKey ? ["ArrowUp", "ArrowDown"] : ["ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight"]).includes(event.key) && timeKey(event, target)) {
        event.preventDefault();
        return;
    }
    if (event.key === "Enter" && target instanceof HTMLInputElement && target.dataset.editStepped !== undefined) {
        delete target.dataset.editStepped;
        target.dispatchEvent(new Event("change", {bubbles: true}));
        return;
    }
    const typing = target.matches("input[type=text], input[type=search], textarea");
    if (!(event.ctrlKey || event.metaKey) || event.altKey || typing) {
        return;
    }
    const key = event.key.toLowerCase();
    if (key === "z" || key === "y") {
        event.preventDefault();
        step(edit, key === "y" || event.shiftKey);
    }
});
