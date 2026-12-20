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
 * The page keeps the person's list in `app/subtitle-step-table`, which the Apply sends as the
 * subtitle's `cues`, and the task for the subtitle's place writes it. A list that is the file's own again is
 * forgotten, so the Apply saves only the files a person changed. The table, its warnings, and
 * the video's subtitles are drawn here in the page, and step 2 is drawn again by the server only
 * when a file turns edited or unedited, so the list on the left and the Apply button count it.
 *
 * Each change goes on the subtitle's undo list, which lasts while step 2 is open. A change in a
 * text box is one change when the box loses the focus or Enter is pressed, so the box's own undo
 * works while a person types, and Ctrl+Z and Ctrl+Y outside a box undo and redo whole changes.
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
import {clickSelection, cuesOf, focusKey, requestStepRender, setCues} from "app/subtitle-step-table";
import {stepPlayer, useEditedAss, useSubtitles} from "app/subtitle-step-player";
import {autoScroll, VIDEO_SIZE_EVENT} from "app/subtitle-step-layout";
import {glideList, glideToRow, showRow} from "app/subtitle-step-cue-list";
import {followVideo, isFollowing, movedByPerson, onFollow, videoMs} from "app/subtitle-step-follow";
import {cueDirection} from "app/subtitle-diff";
import {withMovedTimes, writtenText} from "app/subtitle-cue-text";
import {editedEventFile, plainText, readEventFile, withoutAttachments} from "app/subtitle-ass-file";
import {dragged, isDraggingBox, keepDraggedCue, moveWave, onStrip, paintWave, paintWavePlaying, paintWaveSelection, showCue} from "app/subtitle-step-waveform";

/**
 * A cue of the file as the server reads it, with the key the task that writes it finds it by.
 *
 * `checked` is the selection, which the rows' checkboxes show, `anchor` the row a Shift-click
 * selects from, and `current` the cue a person is in, by a click on its row or the focus in one
 * of its boxes, which Split, Merge, and Insert act on. `shown` is the list the table draws. `format`
 * is the subtitle's format, as `vtt`, and `single` whether its video shows one cue at a time. `keys`
 * holds the file's cues in the file's own order, which an ASS or SSA file need not keep by start,
 * `file` the file's own text once the video read it, and `blank` the cues of the file that had no text.
 *
 * @typedef {{key: string, start: number, end: number, text: string}} FileCue
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {import("app/subtitle-ass-file").EventFile} EventFile
 * @typedef {{original: EditedCue[], undo: EditedCue[][], redo: EditedCue[][], checked: Set<number>, anchor: number, current: number, shown: EditedCue[], format: string, single: boolean, keys: FileCue[], file: ReadFile | null, blank: Set<string>}} Model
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

/** @type {{index: number, field: string, show: boolean} | null} the field to focus once the table is drawn again, and whether to bring its row into view */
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
        const warnings = [];
        const next = cues[index + 1];
        if (single && cue.text.trim() !== "") {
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
        if (cue.text.trim() === "") {
            warnings.push(!single && cue.from !== "" && blank.has(cue.from) ? WARN_BLANK : WARN_EMPTY);
        }
        return warnings;
    });
}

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
            return {...cue};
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
 * The cues as the video shows them while a person edits, which is what a save writes: a WebVTT cue's
 * text as the file holds it, and one cue at a time in a video that shows no more. An ASS or SSA file
 * comes this way only where its own text could not be written, so its cues show without their tags.
 *
 * @param {EditedCue[]} cues
 * @param {Model} model
 * @returns {string}
 */
function shownOnVideo(cues, model) {
    if (model.format === "vtt") {
        const own = new Map(model.original.map((cue) => [cue.from, cue.text]));
        return srtOf(cues.map((cue) => ({...cue, text: writtenText(cue.text, own.get(cue.from) ?? "")})));
    }
    if (isEventFormat(model)) {
        return srtOf(cues.map((cue) => ({...cue, text: plainText(cue.text)})));
    }
    return srtOf(model.single ? oneCueAtATime(cues) : cues);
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
        model.file = isSame ? {
            source,
            whole,
            lean: {...whole, pieces: whole.pieces.map((piece) => piece.event === null ? {...piece, text: withoutAttachments(piece.text)} : piece)},
            order: new Map(model.keys.map((cue, index) => [cue.key, index])),
        } : {source, whole: null};
    }
    const {file} = model;
    if (file.whole === null) {
        return null;
    }
    return {text: editedEventFile(file.whole, cues, file.order), drawn: editedEventFile(file.lean, cues, file.order)};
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
 * @param {number} [scrolled] where the list was scrolled before the step was drawn again, which an
 *   empty list cannot be told before its rows are in it
 */
export function paintEdit(root, scrolled = 0) {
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
    // The table keeps its cues in the order they start, which an ASS or SSA file need not do.
    const {cues: original} = sortCues(fileCues.map((cue) => ({start: cue.start, end: cue.end, text: cue.text, from: cue.key})));
    const known = models.get(key);
    if (!known || !sameAsFile(known.original, original)) {
        const own = new Set(fileCues.map((cue) => cue.key));
        if (cuesOf(key)?.some((cue) => cue.from !== "" && !own.has(cue.from))) {
            setCues(key, null);
            toast.warning("This subtitle changed after you edited it, so the edits you had not saved no longer fit it.");
            requestStepRender();
        }
        models.set(key, {original, undo: [], redo: [], checked: new Set(), anchor: -1, current: 0, shown: [], format: String(script.dataset.format || ""), single: script.dataset.oneCueAtATime !== undefined, keys: fileCues, file: null, blank: new Set(fileCues.filter((cue) => cue.text.trim() === "").map((cue) => cue.key))});
    }
    paintTable(root, key, scrolled);
}

/**
 * @param {string} key
 * @returns {EditedCue[]} the subtitle's list as the person left it
 */
function listOf(key) {
    return cuesOf(key) ?? models.get(key)?.original.map((cue) => ({...cue})) ?? [];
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

/**
 * @param {EditedCue} cue
 * @param {string[]} warnings
 * @returns {string} what a row of this cue shows, but for its number and its measures
 */
function rowContent(cue, warnings) {
    return `${cue.start}\u0000${cue.end}\u0000${cue.text}\u0000${warnings.join("\n")}`;
}

/**
 * Draws the table of the list as the person left it. A change keeps every row whose start, end,
 * text, and warnings it did not change, and whose boxes hold what they were drawn with, moves or
 * numbers it again where the change put it, and writes its measures again only where they
 * changed, which the measures of the row before a changed cue do, because its gap ends at that
 * cue. Every other row is drawn again, so the table is the same as a full redraw gives, with a
 * change to one cue of thousands costing that cue's row.
 *
 * @param {HTMLElement} root
 * @param {string} key
 * @param {number} [scrolled] where a list drawn from nothing is scrolled to
 */
function paintTable(root, key, scrolled = 0) {
    const model = models.get(key);
    const host = root.querySelector("[data-edit-table]");
    if (!model || !(host instanceof HTMLElement)) {
        return;
    }
    const cues = listOf(key);
    model.shown = cues;
    const warnings = cueWarnings(cues, model.single, model.blank, !key.startsWith("external:"));
    const measures = cueMeasures(cues);
    const drawn = host.querySelector(":scope > table.sm-edit-table");
    if (drawn instanceof HTMLTableElement && drawn.dataset.editKey === key && drawn.tBodies[0]) {
        patchRows(drawn.tBodies[0], cues, warnings, measures);
    } else {
        host.replaceChildren(tableOf(key, cues, warnings, measures));
        if (scrolled > 0) {
            host.scrollTop = scrolled;
        }
    }
    paintSelection(root, model);
    paintWarnings(root, warnings);
    paintHistory(root, model);
    paintDownload(root, key);
    const words = () => [{kind: /** @type {"text"} */ ("text"), text: shownOnVideo(cues, model)}];
    if (isEventFormat(model)) {
        useEditedAss(root, (source) => editedAss(model, cues, source), words);
    } else {
        useSubtitles(root, words());
    }
    paintWave(root, key, cues, model.checked);
    paintPlaying(root, playingAt(cues, videoMs(root) ?? -1), true);
    if (focusAfterPaint !== null) {
        const {index, field, show} = focusAfterPaint;
        focusAfterPaint = null;
        const button = field.startsWith("action:") ? root.querySelector(`[data-action="${field.slice(7)}"]:not(:disabled)`) : null;
        const target = button
            ?? host.querySelector(`[data-edit-row="${index}"] [data-edit-field="${field}"]`)
            ?? host.querySelector(`[data-edit-row="${Math.max(0, model.current)}"] .sm-edit-play`);
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            const row = target.closest("[data-edit-row]");
            if (!(row instanceof HTMLElement)) {
                target.scrollIntoView({block: "nearest"});
            } else if (show || !isFollowing(root)) {
                // The cue a button made or changed takes the cursor, so its row comes into view, as the
                // cue of a click does. The focus a change only gives back to a row never pulls the list
                // away from the video.
                revealRow(root, host, row);
            }
        }
    }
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
    last.rows.forEach((row) => {
        row.classList.remove("is-playing");
        row.removeAttribute("aria-current");
    });
    if (drawn && cues.join() !== last.cues.join()) {
        // The change moved the cue being spoken, so a list that follows goes to its row again.
        last.follows = false;
    }
    last.cues = cues;
    last.rows = cues.map((index) => rowAt(root, index)).filter((row) => row !== null);
    last.rows.forEach((row) => {
        row.classList.add("is-playing");
        row.setAttribute("aria-current", "true");
    });
    spoken.set(root, last);
    paintWavePlaying(root, cues);
    return began;
}

/**
 * @param {HTMLElement} root
 * @param {number} index
 * @returns {HTMLElement | null} the row of a cue
 */
function rowAt(root, index) {
    return root.querySelector(`[data-edit-table] [data-edit-row="${index}"]`);
}

/**
 * @param {string} key
 * @param {EditedCue[]} cues
 * @param {string[][]} warnings
 * @param {Measures[]} measures
 * @returns {HTMLTableElement}
 */
function tableOf(key, cues, warnings, measures) {
    const table = document.createElement("table");
    table.className = "data-table data-table--sm data-table--sticky data-table--top data-table--select sm-edit-table";
    table.dataset.editKey = key;
    const head = table.createTHead().insertRow();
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
    const body = table.createTBody();
    cues.forEach((cue, index) => body.append(cueRow(cue, index, warnings[index], measures[index])));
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
 * Brings the drawn rows to the list: a row that shows a cue as it is now stays, in its new place
 * and with its new number, and the rows of changed cues are drawn again. A row whose boxes hold what a
 * person just typed for its cue stays as well, so the box keeps the cursor and its own undo.
 *
 * @param {HTMLTableSectionElement} body
 * @param {EditedCue[]} cues
 * @param {string[][]} warnings
 * @param {Measures[]} measures
 */
function patchRows(body, cues, warnings, measures) {
    /** @type {Map<string, HTMLTableRowElement[]>} */
    const kept = new Map();
    for (const row of body.rows) {
        const content = drawnRows.get(row);
        if (content !== undefined) {
            kept.set(content, [...(kept.get(content) ?? []), row]);
        }
    }
    const same = cues.map((cue, index) => {
        const rows = kept.get(rowContent(cue, warnings[index]));
        const found = rows?.findIndex((row) => holdsAsDrawn(row, cue)) ?? -1;
        return rows && found >= 0 ? rows.splice(found, 1)[0] : null;
    });
    // Only a row no cue matched can hold what a person typed, which is a row or two of thousands.
    /** @type {Map<string, HTMLTableRowElement>} */
    const typed = new Map();
    kept.forEach((rows) => rows.forEach((row) => {
        const now = typedIn(row);
        if (now !== null) {
            typed.set(now, row);
        }
    }));
    const placed = cues.map((cue, index) => {
        const row = same[index] ?? takeTyped(typed, kept, cue, warnings[index]);
        if (!row) {
            return cueRow(cue, index, warnings[index], measures[index]);
        }
        if (Number(row.dataset.editRow) !== index) {
            numberRow(row, index);
        }
        paintMeasures(row, measures[index]);
        return row;
    });
    // The rows no cue keeps go first, so every kept row after a changed one stays where it is,
    // because moving a row makes the browser lay the whole table out again.
    for (const rest of kept.values()) {
        rest.forEach((row) => row.remove());
    }
    let at = body.firstElementChild;
    for (const row of placed) {
        if (row === at) {
            at = at.nextElementSibling;
        } else {
            body.insertBefore(row, at);
        }
    }
}

/**
 * Takes the row in whose boxes a person typed this cue, and counts what they typed as drawn.
 *
 * @param {Map<string, HTMLTableRowElement>} typed the rows a person typed in, by what their boxes hold
 * @param {Map<string, HTMLTableRowElement[]>} kept the rows no cue has taken, by what they were drawn with
 * @param {EditedCue} cue
 * @param {string[]} warnings
 * @returns {HTMLTableRowElement | null}
 */
function takeTyped(typed, kept, cue, warnings) {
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
    paintSign(row, warnings);
    drawnRows.set(row, rowContent(cue, warnings));
    return row;
}

/**
 * Whether a row's boxes hold what they were drawn with, which typing that was never taken
 * changes, and which a full redraw would put back.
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
    const typed = (/** @type {HTMLTableRowElement | null} */ tr) => {
        const cue = tr ? cues[Number(tr.dataset.editRow)] : undefined;
        if (!tr || !cue) {
            return undefined;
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
    const above = /** @type {HTMLTableRowElement | null} */ (row.previousElementSibling);
    const below = /** @type {HTMLTableRowElement | null} */ (row.nextElementSibling);
    const own = typed(row);
    if (!own) {
        return;
    }
    paintMeasures(row, cueMeasure(own, typed(below)));
    const before = typed(above);
    if (above && before) {
        paintMeasures(above, cueMeasure(before, own));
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
    const rows = host ? host.querySelectorAll("[data-edit-row]") : [];
    for (const row of rows) {
        const on = model.checked.has(Number(/** @type {HTMLElement} */ (row).dataset.editRow));
        row.classList.toggle("is-selected", on);
        const box = row.querySelector('[data-edit-field="check"]');
        if (box instanceof HTMLInputElement) {
            box.checked = on;
        }
    }
    paintWaveSelection(root, model.checked);
    const all = host?.querySelector('[data-action-change="subtitles.edit-check-all"]');
    if (all instanceof HTMLInputElement) {
        all.checked = rows.length > 0 && model.checked.size === rows.length;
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
    const count = (/** @type {string} */ warning) => warnings.filter((list) => list.includes(warning)).length;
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
            focusAfterPaint = {index: model.current, field: target.field, show: focus !== null};
        }
        paintTable(root, key);
        // The list on the left and the Apply button count the files a person changed, which the
        // server draws, so step 2 is drawn again when this file turns edited or unedited. The table
        // and the buttons stay in the page, so nothing a person does until the answer comes is lost.
        if (wasOwn !== isOwn) {
            requestStepRender();
        }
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
    at.model.anchor = -1;
    commit(at.root, list, null, false);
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
    "subtitles.edit-set-in": (element) => setEdge(element, "start"),
    "subtitles.edit-set-out": (element) => setEdge(element, "end"),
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
                const text = at.root.querySelector(`[data-edit-row="${index}"] [data-edit-field="text"]`);
                const list = at.root.querySelector("[data-edit-table]");
                const row = rowAt(at.root, index);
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
    const at = row instanceof HTMLElement ? context(row) : null;
    if (at && row instanceof HTMLElement) {
        at.model.current = Number(row.dataset.editRow);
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
    return row instanceof HTMLTableRowElement && at ? {row, index: Number(row.dataset.editRow), at} : null;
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
        const row = rowAt(root, index);
        if (list instanceof HTMLElement && row) {
            revealRow(root, list, row, autoScroll(root) ? "center" : "nearest");
        }
    },
    preview(root, index, start, end) {
        const at = context(root);
        const row = root.querySelector(`[data-edit-table] [data-edit-row="${index}"]`);
        if (!at || !(row instanceof HTMLTableRowElement)) {
            return;
        }
        for (const [field, ms] of [["start", start], ["end", end]]) {
            const box = row.querySelector(`[data-edit-field="${field}"]`);
            if (box instanceof HTMLInputElement) {
                box.value = formatTime(Number(ms));
            }
        }
        measureLive(row, at.cues);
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
        const row = next === undefined ? null : rowAt(root, next);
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
    const {at, index} = found;
    const order = at.cues.map((_, position) => position);
    const modifiers = box ? {ctrl: !event.shiftKey, shift: event.shiftKey} : {ctrl: event.ctrlKey || event.metaKey, shift: event.shiftKey};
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

// The measures follow what a person types in a row, before the change is taken.
document.addEventListener("input", (event) => {
    const found = rowEvent(event.target);
    if (found && /** @type {Element} */ (event.target).matches("[data-edit-field]")) {
        measureLive(found.row, found.at.cues);
    }
    if (found && event.target instanceof HTMLTextAreaElement) {
        event.target.dir = cueDirection(event.target.value);
    }
});

// A time the arrow keys stepped is taken as one change when its box is left, as a typed one is.
document.addEventListener("focusout", (event) => {
    const box = event.target;
    if (box instanceof HTMLInputElement && box.dataset.editStepped !== undefined) {
        delete box.dataset.editStepped;
        box.dispatchEvent(new Event("change", {bubbles: true}));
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
