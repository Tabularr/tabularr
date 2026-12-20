/**
 * An ASS or SSA file as its events and what stands between them, so the video of the Edit step shows
 * an unsaved list of cues in the text a save writes: the file's own header, styles, fonts, and
 * comments, each event the person did not touch as it was, and the others with only their times and
 * their text new.
 *
 * The same rules run on the server, in `CueFile` and `EventCueFormat`, whose docblocks say why each is
 * there, and one list of examples in tests/Fixtures/edited-event-files.json holds the two to each
 * other.
 */

/**
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {{parts: string[], startAt: number, endAt: number, textAt: number, start: number, end: number, text: string, shown: boolean}} FileEvent
 *          an event as its fields cut apart, and where its start, its end, and its text stand among them
 * @typedef {{text: string, event: FileEvent | null}} Piece a line that holds an event, or the lines between two
 * @typedef {{pieces: Piece[], places: number[], lineEnding: string}} EventFile `places` holds the piece of each event, in the file's order
 */

/** The event fields of a file that names none, where the first field is Layer in ASS and Marked in SSA. */
const DEFAULT_FIELDS = ["layer", "start", "end", "style", "name", "marginl", "marginr", "marginv", "effect", "text"];

// The spaces are named one by one, because the server's patterns count these as spaces and no other.
const SPACE = "[ \\t\\n\\v\\f\\r]";

const EVENT = new RegExp(`^(${SPACE}*[A-Za-z]+[ \\t]*:[ \\t]*)([^\\r\\n]*)([\\r\\n]*)$`);

const TIME = new RegExp(`^(${SPACE}*)(\\d+:\\d{1,2}:\\d{1,2}[.:,]\\d{1,3})(${SPACE}*)$`);

const EDGES = /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g;

/** @param {string} text */
const lower = (text) => text.replace(/[A-Z]/g, (letter) => letter.toLowerCase());

/**
 * @param {string} time `H:MM:SS.cc`, whose last sign some files write as a comma or a third colon
 * @returns {number} milliseconds
 */
function timeMs(time) {
    const [, hours, minutes, seconds, fraction] = /^(\d+):(\d+):(\d+)[.:,](\d+)$/.exec(time) ?? ["", "0", "0", "0", "0"];
    return ((Number(hours) * 60 + Number(minutes)) * 60 + Number(seconds)) * 1000 + Number(fraction.padEnd(3, "0"));
}

/** @param {number} ms @returns {string} `H:MM:SS.cc` */
function eventTime(ms) {
    const hundredths = Math.max(0, Math.round(ms / 10));
    const two = (/** @type {number} */ value) => String(value).padStart(2, "0");
    return `${Math.floor(hundredths / 360000)}:${two(Math.floor(hundredths / 6000) % 60)}:${two(Math.floor(hundredths / 100) % 60)}.${two(hundredths % 100)}`;
}

/**
 * @param {string} line
 * @param {string[]} fields
 * @returns {FileEvent | null} null for a line that names no event, or whose times cannot be read
 */
function eventOf(line, fields) {
    const [start, end, text] = ["start", "end", "text"].map((name) => fields.indexOf(name));
    const event = start < 0 || end < 0 || text < 0 || start > text || end > text ? null : EVENT.exec(line);
    if (!event) {
        return null;
    }
    const cut = event[2].split(",");
    if (cut.length < text + 1) {
        return null;
    }
    const values = [...cut.slice(0, text), cut.slice(text).join(",")];
    const from = TIME.exec(values[start]);
    const to = TIME.exec(values[end]);
    if (!from || !to) {
        return null;
    }
    const parts = [event[1]];
    /** @type {number[]} */
    const at = [];
    values.forEach((value, index) => {
        parts.push(index === 0 ? "" : ",");
        if (index === start || index === end) {
            const time = index === start ? from : to;
            parts.push(time[1]);
            at[index] = parts.length;
            parts.push(time[2], time[3]);
            return;
        }
        at[index] = parts.length;
        parts.push(value);
    });
    parts.push(event[3]);

    return {
        parts,
        startAt: at[start],
        endAt: at[end],
        textAt: at[text],
        start: timeMs(from[2]),
        end: timeMs(to[2]),
        text: values[text].replace(/\\[Nn]/g, "\n"),
        shown: !/^comment/i.test(event[1].replace(EDGES, "")),
    };
}

/** @param {string} text @returns {string} the line ending most of the text's lines use */
function mostUsedEnding(text) {
    const count = (/** @type {RegExp} */ pattern) => (text.match(pattern) ?? []).length;
    const windows = count(/\r\n/g);
    const counts = /** @type {[string, number][]} */ ([["\n", count(/\n/g) - windows], ["\r\n", windows], ["\r", count(/\r/g) - windows]]);
    const most = Math.max(...counts.map(([, found]) => found));
    return most === 0 ? "\n" : counts.filter(([, found]) => found === most)[0][0];
}

/**
 * Reads a file. Every row of `[Events]` that names an event is one, a Comment among them, and a row
 * whose times cannot be read stays as it is.
 *
 * @param {string} text
 * @returns {EventFile}
 */
export function readEventFile(text) {
    /** @type {Piece[]} */
    const pieces = [];
    const places = [];
    let between = "";
    let inEvents = false;
    let fields = DEFAULT_FIELDS;
    for (const line of text.match(/[^\r\n]*(?:\r\n|\n|\r)|[^\r\n]+$/g) ?? []) {
        const trimmed = line.replace(EDGES, "");
        /** @type {FileEvent | null} */
        let event = null;
        if (trimmed.startsWith("[")) {
            inEvents = lower(trimmed) === "[events]";
        } else if (inEvents) {
            const format = /^format[ \t]*:([^\n]*)$/i.exec(trimmed);
            if (format) {
                fields = format[1].split(",").map((field) => lower(field.replace(EDGES, "")));
            } else {
                event = eventOf(line, fields);
            }
        }
        if (event === null) {
            between += line;
            continue;
        }
        if (between !== "") {
            pieces.push({text: between, event: null});
            between = "";
        }
        places.push(pieces.length);
        pieces.push({text: line, event});
    }
    if (between !== "") {
        pieces.push({text: between, event: null});
    }
    return {pieces, places, lineEnding: mostUsedEnding(text)};
}

/**
 * A cue's text as the event writes it: each line joined to the next by the break the cue had there,
 * and by `\N` where the person made the break.
 *
 * @param {string} shown
 * @param {FileEvent | null} was null for a cue the person inserted
 * @returns {string}
 */
function eventText(shown, was) {
    const lines = shown.replace(/\r\n?/g, "\n").split("\n");
    const before = was ? was.text.split("\n") : [""];
    const breaks = was ? was.parts[was.textAt].match(/\\[Nn]/g) ?? [] : [];
    while (lines.length > 1 && lines[0] === "" && before[0] !== "") {
        lines.shift();
    }
    while (lines.length > 1 && lines.at(-1) === "" && before.at(-1) !== "") {
        lines.pop();
    }
    const change = lines.length - before.length;
    const same = (/** @type {string[]} */ a, /** @type {string[]} */ b) => a.length === b.length && a.every((line, index) => line === b[index]);
    let text = lines[0];
    lines.slice(1).forEach((line, index) => {
        const until = index + 1;
        let joint = "\\N";
        if (change === 0 || same(lines.slice(0, until), before.slice(0, until))) {
            joint = breaks[index] ?? "\\N";
        } else if (same(lines.slice(until), before.slice(until - change))) {
            joint = breaks[index - change] ?? "\\N";
        }
        text += joint + line;
    });
    return text.replace(/<i>([^\n]*?)<\/i>/g, "{\\i1}$1{\\i0}");
}

/**
 * The line of an event with the person's times and text.
 *
 * @param {FileEvent} event
 * @param {EditedCue} cue
 * @param {boolean} inserted whether the person inserted the cue, which takes this event's other fields alone
 * @returns {string}
 */
function writtenEvent(event, cue, inserted) {
    const parts = [...event.parts];
    if (cue.start !== event.start) {
        parts[event.startAt] = eventTime(cue.start);
    }
    if (cue.end !== event.end) {
        parts[event.endAt] = eventTime(cue.end);
    }
    if (inserted || cue.text !== event.text) {
        parts[event.textAt] = eventText(cue.text, inserted ? null : event);
    }
    return parts.join("");
}

/**
 * The file's text with the person's cues, as a save writes it. A cue the person changed keeps its
 * place, and a cue they inserted, or the second half of one they split, goes after the last cue that
 * starts no later, in the style, the layer, and the margins of the cue it comes from.
 *
 * @param {EventFile} file
 * @param {EditedCue[]} cues
 * @param {Map<string, number>} order the place of each cue of the file among its events, by the key
 *   the cue's `from` names it by
 * @returns {string}
 */
export function editedEventFile(file, cues, order) {
    const {pieces, places, lineEnding} = file;
    const eventAt = (/** @type {number} */ place) => /** @type {FileEvent} */ (pieces[place].event);
    const saved = cues.filter((cue) => cue.text.trim() !== "" || (cue.from !== "" && eventAt(places[order.get(cue.from) ?? 0]).text.trim() === ""))
        .sort((a, b) => a.start - b.start);
    let previous = places.find((place) => eventAt(place).shown) ?? places[0];
    /** @type {Map<number, {text: string, start: number}>} */
    const placed = new Map();
    /** @type {{text: string, start: number}[]} */
    const pending = [];
    for (const cue of saved) {
        const inserted = cue.from === "";
        const place = inserted ? previous : places[order.get(cue.from) ?? -1];
        if (place === undefined) {
            continue;
        }
        const event = eventAt(place);
        if (inserted || placed.has(place)) {
            pending.push({text: writtenEvent(event, cue, inserted), start: cue.start});
        } else {
            const same = cue.start === event.start && cue.end === event.end && cue.text === event.text;
            placed.set(place, {text: same ? pieces[place].text : writtenEvent(event, cue, false), start: cue.start});
        }
        if (event.shown) {
            previous = place;
        }
    }
    return joined(pieces, places, placed, pending, lineEnding);
}

/**
 * The text of the file: what stands between the events, those that kept their place, and the others,
 * each after the last kept one that starts no later than it, or before the first.
 *
 * @param {Piece[]} pieces
 * @param {number[]} places
 * @param {Map<number, {text: string, start: number}>} placed
 * @param {{text: string, start: number}[]} pending in the order of their starts
 * @param {string} lineEnding
 * @returns {string}
 */
function joined(pieces, places, placed, pending, lineEnding) {
    const kept = [...placed.keys()].sort((a, b) => a - b);
    const first = kept[0] ?? places[0] ?? pieces.length;
    /** @type {Map<number, string[]>} */
    const after = new Map();
    /** @type {string[]} */
    const beforeFirst = [];
    let at = kept.length - 1;
    for (const {text, start} of [...pending].reverse()) {
        while (at >= 0 && Number(placed.get(kept[at])?.start) > start) {
            at--;
        }
        if (at < 0) {
            beforeFirst.unshift(text);
        } else {
            after.set(kept[at], [text, ...(after.get(kept[at]) ?? [])]);
        }
    }
    /** @type {{text: string, place: number}[]} a piece the person's list added has no place */
    const order = [];
    const add = (/** @type {string[]} */ texts) => texts.forEach((text) => order.push({text, place: -1}));
    for (let place = 0; place <= pieces.length; place++) {
        if (place === first) {
            add(beforeFirst);
        }
        if (place === pieces.length) {
            break;
        }
        const own = pieces[place].event === null ? pieces[place].text : placed.get(place)?.text;
        if (own !== undefined) {
            order.push({text: own, place});
        }
        add(after.get(place) ?? []);
    }
    const endsLine = (/** @type {string} */ text) => text === "" || /[\r\n]$/.test(text);
    const last = order.length - 1;
    const text = order.map((piece, index) => {
        const meets = index === last || (piece.place >= 0 && order[index + 1].place === piece.place + 1);
        return meets || endsLine(piece.text) ? piece.text : piece.text + lineEnding;
    }).join("");
    if (last < 0 || order[last].place === pieces.length - 1) {
        return text;
    }
    return text.replace(/(?:\r\n|\r|\n)$/, "") + (endsLine(pieces[pieces.length - 1].text) ? lineEnding : "");
}

/** A section's header as libass finds it, which a line of a font's bytes never reads like. */
const SECTION = /(?:^|[\r\n])[ \t]*\[(script info|v4\+? styles\+?|events|fonts|graphics|aegisub[^\]\r\n]*)\]/gi;

/**
 * The text without the fonts and the pictures in it, which a renderer that drew the file once holds
 * already, so new text for it costs none of their bytes.
 *
 * @param {string} text
 * @returns {string}
 */
export function withoutAttachments(text) {
    const sections = [...text.matchAll(SECTION)];
    let kept = "";
    let from = 0;
    sections.forEach(({1: name, index}, number) => {
        if (/^(?:fonts|graphics)$/i.test(name)) {
            kept += text.slice(from, index);
            from = sections[number + 1]?.index ?? text.length;
        }
    });
    return kept + text.slice(from);
}

/**
 * The words of an event's text, with no tag and no drawing. A drawing is the text after a `\p1`,
 * which draws a shape until `\p0`.
 *
 * @param {string} text
 * @returns {string}
 */
export function plainText(text) {
    let drawing = false;
    return text.split(/(\{[^}]*\})/).map((part) => {
        if (!/^\{[^}]*\}$/.test(part)) {
            return drawing ? "" : part;
        }
        for (const [, scale] of part.matchAll(/\\p(\d+)/g)) {
            drawing = Number(scale) > 0;
        }
        return "";
    }).join("").replaceAll("\\h", "\u00A0").trim();
}

/**
 * The words the file shows and when, with no comment, for a page that cannot draw its styles.
 *
 * @param {string} text
 * @returns {{start: number, end: number, text: string}[]} in seconds
 */
export function plainCues(text) {
    return readEventFile(text).pieces.flatMap(({event}) => event?.shown ? [{start: event.start / 1000, end: event.end / 1000, text: plainText(event.text)}] : [])
        .filter((cue) => cue.text !== "" && cue.end > cue.start);
}
