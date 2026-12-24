/**
 * The timeline dialog a task's output is adjusted on: Adjust Cuts on a staged split in Staged
 * Files, and Choose Where to Cut on a file the split left whole because it found no break for a
 * cut, from the file's row in the Task Monitor and from the file's menu.
 *
 * The dialog opens on the cuts the run used, or for a skipped file on the cuts it found and the
 * even share for each one it did not find, and picks no place for the person. The timeline shows
 * each cut's search window with every black screen, chapter mark, nearly black screen, and scene
 * change during a silence the run found in it, which a click moves the selected cut to. Below it the
 * selected cut's stretch shows the keyframes near the cut, and a legend under it names each mark
 * the strips draw. A black screen or a nearly black screen wide enough for its name carries it
 * inside its box. A cut is dragged on either strip, and its keys step it.
 *
 * The Exact Cuts switch at the end of the legend's row starts at the run's option, and a callout below
 * says how the part after the selected cut starts, because a person does not know that a copy can only
 * start on a keyframe. With it on, the part starts exactly at the cut, the cut stays where it is
 * put, and the callout first gives the seconds that are re-encoded, which diagonal lines mark on the
 * selected cut's stretch: from the cut to the next keyframe, and the few frames before the cut that
 * need a frame past it. The run cuts the whole file on keyframes when one cut has no keyframe within
 * reach, which the server says of every place near a cut, so there the callout says so and why, no lines
 * show, and the cut stays where it is put.
 * With it off, or for a file Exact Cuts does not cut, whose reason the keyframes' answer gives, the
 * part starts on the first keyframe at or after the cut, so the cut snaps to a keyframe: a drag to
 * the nearest keyframe of its stretch, a click on a candidate and Move Cut Here to the keyframe the
 * part would start on there, and its arrow keys from keyframe to keyframe. When a snap moves the
 * cut off the place chosen, the callout says where it went and why.
 *
 * Beside both strips a small preview of `app/timeline-preview` shows the file at the blue
 * playhead, which both strips draw. It plays with the player's own controls inside the video, as
 * every player of Tabularr does, and its seek bar and the playhead follow each other. It opens
 * paused where the part after the selected cut starts, and goes there again whenever the cut
 * moves, so the yellow marker is the cut alone and the playhead what the preview shows. A click on
 * an empty spot of either strip moves the playhead and never the cut. The buttons below the
 * preview go to the cut and move the cut to the playhead. Where the frame the preview shows after a
 * seek is more than half a second from the playhead, as a stream that copies the video may show, a
 * line under the preview names that keyframe. Closing the dialog ends the preview's stream.
 *
 * Apply sends the cuts in milliseconds, the episode each part becomes, and the Exact Cuts switch,
 * and the choice beside it says whether the new parts wait in Staged Files or are installed at
 * once, which the browser remembers for the next time.
 *
 * A task that declares its timeline with `removes`, as Join Video Parts does for Trim at the Joins,
 * opens the dialog on the output that waits, the joined file, with no mark set and a line at each
 * join. The task writes where a part starts counted from the start of the file, as its chapter is, and
 * every time of the dialog counts from the start of the video, so the dialog reads the video's start as
 * it opens, before any mark is set, and draws each join that much earlier. Its marks bound stretches, each with a Keep box in place of an episode, and Apply sends
 * each stretch left unchecked as a start and an end in milliseconds to cut out.
 */

import {registerActions} from "app/actions";
import {createComboBox} from "app/combobox";
import {escapeHtml, markedHtml, markedName, nameHtml} from "app/core";
import {countText, position} from "app/count-formatter";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {calloutHtml} from "app/callout";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createTimelinePreview, keyframeNoteText} from "app/timeline-preview";
import {toast} from "app/toast";
import {toggleSwitchHtml} from "app/toggle-switch";

/** The least length of a part, in seconds, as the split's plan refuses a shorter one. */
const MINIMUM_PART_SECONDS = 60;

/** How much of the file the stretch under the timeline shows on each side of the selected cut. */
const STRETCH_SECONDS = 15;

/**
 * How far the frame the preview shows may be from the playhead before the line under the preview
 * names it, in seconds. The full player's own note waits for a whole second, because it tells a
 * person who asked for a time where the video went on, and the dialog is about where a cut lands,
 * where half a second is a line or two of speech.
 */
const NOTE_SECONDS = 0.5;

/** The step of a frame when the file's frame rate is not known yet, one frame at 24 frames a second. */
const DEFAULT_FRAME_SECONDS = 1 / 24;

/** Where the browser remembers Apply's last choice. */
const THEN_KEY = "tabularr.timeline-adjust.then";

/**
 * @typedef {{number: number, title: string}} EpisodeChoice
 * @typedef {{source: string, staged_id?: number, job_id?: number, media_file_id?: number, title: string, task_label: string,
 *     mark: string, marks: string, adds: boolean, keyframes: boolean, duration: number, cuts: number[], expected: number[],
 *     windows: number[][], blacks: number[][], chapters: number[], faint?: number[][], scenes?: number[], season: number, parts: number[], episodes: EpisodeChoice[],
 *     removes?: boolean, joins?: number[], file_name: string, play: {file_id: number, staged_id: number, index: number|null, ext: string}, exact_cuts?: boolean}} TimelineData
 */

/** What stands for the time of the cut in the server's reason that the run cuts on keyframes. */
const PLACE_OF_CUT = "{cut}";

/** The least length of a stretch to cut out, in seconds, as the task refuses a shorter one. */
const MINIMUM_TRIM_SECONDS = 1;

/**
 * The dialog's state. `reencodedFrom` holds, for each stretch whose keyframes were read, every frame in
 * it with the first frame that an exact cut there re-encodes. `playhead` is where the preview is, `follows` whether it was put on the
 * selected mark rather than by the person, `shown` the time of the frame the preview shows after its
 * last seek, and `stream` how the file reaches the browser, once the preview knows. `exact` is the
 * Exact Cuts switch, null for a task without it, `refusal` why the file keeps the cuts a copy makes,
 * "" when it does not, null until the keyframes' answer says, and `unread` that the keyframes could
 * not be read. `moved` is the last place a snap moved the selected cut from and to, and `snap` the
 * place of a cut that snaps once the keyframes near it are read. `videoStart` is how far after the start
 * of the file its video starts, 0 until the keyframes' answer gives it, and `opened` ends once a dialog
 * that opens with no mark has read it. `places` holds what the server said of the places near the cuts:
 * from after a time up to another, why the run cuts the whole file on keyframes for a cut there, or null where
 * it cuts exactly, and where the file ends when no keyframe follows. `indexed` is what an answer told of how
 * the file is read, which the next question hands back, and `asked` the questions made about places the
 * first read could not tell. `opens` holds whether the start of the file was asked about, which one question does, and why it
 * keeps the whole file from being cut exactly, or "". `lostBefore` holds each keyframe read before which a cut on
 * keyframes leaves frames out, with how many.
 *
 * @type {{opens: {asked: boolean, refusal: string}, lostBefore: [number, number][], places: [number, number, string|null, number|null][], indexed: boolean|null, asked: Set<string>, reencodedFrom: Map<number, number[][]>, data: TimelineData|null, cuts: number[], episodes: number[], keeps: boolean[], selected: number, keyframes: Map<number, number[]>,
 *     frame: number, applying: boolean, opener: HTMLElement|null, dragging: number, dragged: boolean, playhead: number, follows: boolean,
 *     shown: number|null, stream: import("app/timeline-preview").StreamKind|null, exact: boolean|null, refusal: string|null, unread: boolean,
 *     moved: {from: number, to: number}|null, snap: {index: number, at: number, nearest: boolean}|null, reading: Set<number>, videoStart: number, opened: Promise<void>}}
 */
const dialog = {
    opens: {asked: false, refusal: ""}, lostBefore: [], reencodedFrom: new Map(), places: [], indexed: null, asked: new Set(),
    data: null, cuts: [], episodes: [], keeps: [true], selected: 0, keyframes: new Map(), frame: DEFAULT_FRAME_SECONDS, applying: false, opener: null, dragging: -1,
    dragged: false, playhead: 0, follows: true, shown: null, stream: null, exact: null, refusal: null, unread: false, moved: null, snap: null, reading: new Set(), videoStart: 0, opened: Promise.resolve(),
};

/** @type {ReturnType<typeof createTimelinePreview> | null} The preview of the open dialog. */
let preview = null;

/** @type {import("app/combobox").ComboboxApi[]} The episode pickers of the parts, drawn again with the dialog. */
let pickers = [];

/** @returns {HTMLElement} the dialog, added to the page the first time it opens */
function modal() {
    const found = document.getElementById("timeline-adjust-modal");
    if (found instanceof HTMLElement) {
        return found;
    }
    const root = document.createElement("div");
    root.id = "timeline-adjust-modal";
    root.className = "modal-backdrop tla-backdrop";
    root.hidden = true;
    root.innerHTML = `<div class="modal-content modal-size--wide tla" role="dialog" aria-modal="true" aria-labelledby="timeline-adjust-title">
        <div class="modal-header"><div class="modal-header__main" data-tla-title></div>
            <div class="modal-header__actions" data-tla-actions></div></div>
        <div class="modal-body modal-body--scrollable" data-tla-body></div>
        <div class="modal-footer" data-tla-footer></div>
    </div>`;
    document.body.appendChild(root);
    wireModalBackdropClose(root, () => close());
    root.addEventListener("pointerdown", startDrag);
    root.addEventListener("keydown", stepWithKeys);
    root.addEventListener("change", changed);
    root.addEventListener("click", clickStrip);

    return root;
}

/**
 * Opens the dialog on what `url` answers.
 * @param {string} url
 * @param {HTMLElement|null} opener
 */
async function open(url, opener) {
    const response = await requestJson(url);
    const data = response.ok && response.data?.ok ? /** @type {TimelineData} */ (response.data.data) : null;
    if (!data) {
        toast.error(response.message || "The timeline of the file could not be read.");
        return;
    }
    dialog.data = data;
    dialog.cuts = [...data.cuts];
    dialog.episodes = partEpisodes(data);
    dialog.keeps = dialog.cuts.map(() => true).concat(true);
    dialog.selected = 0;
    dialog.keyframes = new Map();
    dialog.reencodedFrom = new Map();
    dialog.places = [];
    dialog.indexed = null;
    dialog.asked = new Set();
    dialog.frame = DEFAULT_FRAME_SECONDS;
    dialog.applying = false;
    dialog.opener = opener;
    dialog.playhead = dialog.cuts[0] ?? 0;
    dialog.follows = true;
    dialog.shown = null;
    dialog.stream = null;
    dialog.exact = typeof data.exact_cuts === "boolean" ? data.exact_cuts : null;
    dialog.refusal = null;
    dialog.opens = {asked: false, refusal: ""};
    dialog.lostBefore = [];
    dialog.unread = false;
    dialog.moved = null;
    dialog.snap = null;
    dialog.reading = new Set();
    dialog.videoStart = 0;
    dialog.opened = Promise.resolve();
    const root = modal();
    const title = root.querySelector("[data-tla-title]");
    if (title) {
        title.innerHTML = modalTitleHtml(data.title, {icon: "staged-adjust", id: "timeline-adjust-title"});
    }
    // The help names the page of the dialog's own task: the split's cuts or the join's trims.
    const actions = root.querySelector("[data-tla-actions]");
    if (actions) {
        actions.innerHTML = data.removes
            ? `${modalHelpHtml("trim-at-the-joins")}${modalCloseHtml({action: "timeline.close"})}`
            : `${modalHelpHtml("timeline-adjust")}${modalCloseHtml({action: "timeline.close"})}`;
    }
    scaffold(root, data);
    draw();
    openModal(root);
    root.querySelector(".tla-marker.is-selected")?.focus();
    // Every cut's keyframes are read at once, so each part's start in the table is the keyframe
    // it really starts on.
    dialog.cuts.forEach((cut) => void readKeyframes(cut));
    // A dialog with no mark reads the start of the video from the file's first keyframes, because
    // the preview, the playhead, and the joins count from it before the first mark is set.
    if (dialog.cuts.length === 0) {
        dialog.opened = readKeyframes(0);
    }
}

/** @returns {number[]} where each part after the first starts, counted from the start of the video */
function joins() {
    return (dialog.data?.joins ?? []).map((join) => Math.max(0, Math.round((join - dialog.videoStart) * 1000) / 1000));
}

/**
 * The episode each part becomes when the dialog opens: the parts the run named, or the file's
 * episodes in order when it named fewer.
 * @param {TimelineData} data
 * @returns {number[]}
 */
function partEpisodes(data) {
    const numbers = data.episodes.map((episode) => episode.number);
    const parts = data.parts.length === data.cuts.length + 1 ? [...data.parts] : numbers.slice(0, data.cuts.length + 1);
    while (parts.length < data.cuts.length + 1) {
        parts.push((parts[parts.length - 1] ?? 0) + 1);
    }
    return parts;
}

function close() {
    // The preview's stream ends with the dialog, as a closed player's does.
    preview?.destroy();
    preview = null;
    const root = document.getElementById("timeline-adjust-modal");
    if (root instanceof HTMLElement) {
        closeModal(root);
    }
    if (dialog.opener?.isConnected) {
        dialog.opener.focus();
    }
}

/**
 * A time as the dialog writes it, to the hundredth of a second, "22:31.04", because a frame is
 * a few hundredths long and a cut one frame before a keyframe must not read as the keyframe's time.
 * @param {number} seconds
 * @returns {string}
 */
function at(seconds) {
    const hundredths = Math.round(Math.max(0, seconds) * 100);
    return `${position(Math.floor(hundredths / 100))}.${String(hundredths % 100).padStart(2, "0")}`;
}

/**
 * The share of the file a time is at, as a CSS percentage.
 * @param {number} seconds
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function share(seconds, from, to) {
    return `${(Math.min(Math.max((seconds - from) / Math.max(to - from, 0.001), 0), 1) * 100).toFixed(3)}%`;
}

/** @returns {boolean} whether Exact Cuts is on and re-encodes the file's kind of video, so a cut stays where it is put */
function exact() {
    return dialog.exact === true && dialog.refusal === "";
}

/**
 * What the server said of the run at a place, or undefined while no read told. No cut is made at the start
 * or the end of the file, so nothing keeps one there from being exact.
 * @param {number} cut
 * @returns {[number, number, string|null, number|null]|undefined}
 */
function placeOf(cut) {
    if (cut < 0.0005 || cut > (dialog.data?.duration ?? Infinity) - 0.0005) {
        return [cut, cut, null, null];
    }
    return dialog.places.find(([from, to]) => cut > from + 0.0004 && cut < to + 0.0004);
}

/**
 * Whether the run cuts at a mark at all: every cut of a split, and in a trim only a mark that a stretch
 * kept starts or ends at.
 * @param {number} index
 * @returns {boolean}
 */
function isMade(index) {
    const sides = writtenSides(index);
    return sides.before || sides.after;
}

/**
 * Why the run cuts the whole file on keyframes although Exact Cuts is on: no keyframe lies within reach of
 * one of the cuts, the selected one where it is such a cut. In the words of the run's row, with that
 * cut's time, or null when no cut is known to be one.
 * @returns {string|null}
 */
function farReason() {
    if (!exact()) {
        return null;
    }
    for (const index of [dialog.selected, ...dialog.cuts.keys()]) {
        const cut = dialog.cuts[index];
        const reason = cut === undefined || !isMade(index) ? null : placeOf(cut)?.[2] ?? null;
        if (reason !== null) {
            return reason.replace(PLACE_OF_CUT, tenths(cut));
        }
    }
    return null;
}

/** @returns {boolean} whether the parts start exactly at their cuts, as far as the reads tell */
function cutsExactly() {
    return exact() && farReason() === null;
}

/**
 * A time to the tenth of a second, "22:05.4", as the row of a run writes a cut's.
 * @param {number} seconds
 * @returns {string}
 */
function tenths(seconds) {
    const whole = Math.floor(Math.round(seconds * 100) / 10);
    return `${position(Math.floor(whole / 10))}.${whole % 10}`;
}

/**
 * @returns {boolean} whether a cut snaps to a keyframe: the task reads keyframes and copies the video,
 *     with Exact Cuts off or for a file it does not cut
 */
function snaps() {
    return Boolean(dialog.data?.keyframes) && dialog.exact !== null && !exact() && !(dialog.exact === true && dialog.refusal === null);
}

/**
 * Where the part after a cut starts: the cut itself while Exact Cuts cuts the file, or else the first
 * keyframe at or after it, or null while the keyframes near it are not read.
 * @param {number} cut
 * @returns {number|null}
 */
function landing(cut) {
    const times = dialog.keyframes.get(keyOf(cut));
    if (times === undefined) {
        return null;
    }
    if (cutsExactly()) {
        return cut;
    }
    return times.find((time) => time >= cut - 0.0005) ?? null;
}

/**
 * The first keyframe at or after a time, which a copy starts the part on, or null while the keyframes
 * near it are not read.
 * @param {number} time
 * @returns {number|null}
 */
function keyframeFrom(time) {
    return (dialog.keyframes.get(keyOf(time)) ?? []).find((keyframe) => keyframe >= time - 0.0005) ?? null;
}

/**
 * The keyframe nearest a time among those read near it, or null while none is read.
 * @param {number} time
 * @returns {number|null}
 */
function nearestKeyframe(time) {
    const times = dialog.keyframes.get(keyOf(time)) ?? [];
    return times.reduce((best, keyframe) => (best === null || Math.abs(keyframe - time) < Math.abs(best - time) ? keyframe : best), /** @type {number|null} */ (null));
}

/**
 * The keyframes read near a cut are kept by the second they were read around, and the ones read
 * nearest the cut reach furthest past it.
 * @param {number} cut
 * @returns {number}
 */
function keyOf(cut) {
    const near = [...dialog.keyframes.keys()].filter((key) => Math.abs(key - cut) <= STRETCH_SECONDS - 3);
    return near.length === 0 ? Math.round(cut) : near.reduce((best, key) => (Math.abs(key - cut) < Math.abs(best - cut) ? key : best));
}

/**
 * Whether the keyframes near a cut are still to be read: none was read near it, or none of those read
 * follows it and a read around the cut itself, not made before, reaches further.
 * @param {number} cut
 * @returns {boolean}
 */
function unreadNear(cut) {
    const key = keyOf(cut);
    return !dialog.keyframes.has(key) || (!dialog.reading.has(key) && key !== Math.round(cut) && !dialog.asked.has(askedKey(Math.round(cut), false)) && keyframeFrom(cut) === null);
}

/**
 * Which sides of a mark, the selected one unless another is named, an exact cut writes: the end of what is before it and the start of
 * what is after it. A split writes both. A trim writes only a stretch that is kept, and only where the
 * one on the other side of the mark is cut out, because two stretches kept in a row are copied as one.
 * @param {number} [index]
 * @returns {{before: boolean, after: boolean}}
 */
function writtenSides(index = dialog.selected) {
    if (!dialog.data?.removes) {
        return {before: true, after: true};
    }
    const before = dialog.keeps[index] === true;
    const after = dialog.keeps[index + 1] === true;
    return {before: before && !after, after: after && !before};
}

/**
 * What Exact Cuts re-encodes at a place of the selected cut, in seconds of the file: from the first of
 * the few frames before the cut that need a frame past it, to the keyframe the copy goes on from, which
 * is where the file ends when none follows the cut before that, and Infinity when none of those read
 * does. A stretch re-encoded whole is all of it, as {@link reencodedWhole} says. Null while the part does not start exactly at the cut, where no read tells whether it does, while the keyframes there are being read, and where nothing is re-encoded.
 * @param {number} cut
 * @param {number} [key] the read whose keyframes the strip shows
 * @returns {{from: number, to: number}|null}
 */
function reencoded(cut, key = keyOf(cut)) {
    const times = dialog.keyframes.get(key);
    const place = placeOf(cut);
    if (!cutsExactly() || place === undefined || times === undefined || dialog.reading.has(key)) {
        return null;
    }
    const sides = writtenSides();
    const whole = reencodedWhole(cut);
    if (whole !== null) {
        return whole;
    }
    const first = (dialog.reencodedFrom.get(key) ?? []).find(([frame]) => frame >= cut - 0.0005)?.[1] ?? cut;
    const from = sides.before ? Math.min(first, cut) : cut;
    const to = sides.after ? Math.max(times.find((time) => time >= cut - 0.0005) ?? place[3] ?? Infinity, cut) : cut;
    return to - from < 0.0005 ? null : {from, to};
}

/**
 * The stretch a trim keeps beside the selected mark, from the mark that starts it to the one that ends it,
 * when no keyframe lies in it, so no frame of it can be copied and the run re-encodes it whole. Null for
 * a stretch that holds a keyframe or that starts or ends with the file, and for a split, whose parts are
 * all long enough to hold one.
 * @param {number} cut where the selected mark is
 * @returns {{from: number, to: number}|null}
 */
function reencodedWhole(cut) {
    const sides = writtenSides();
    if (!dialog.data?.removes || sides.before === sides.after) {
        return null;
    }
    // Stretches kept in a row are written as one, up to the next mark beside one that is cut out.
    let other = dialog.selected;
    do {
        other += sides.after ? 1 : -1;
    } while (dialog.cuts[other] !== undefined && dialog.keeps[other] && dialog.keeps[other + 1]);
    const mark = dialog.cuts[other];
    if (mark === undefined) {
        return null;
    }
    const [from, to] = sides.after ? [cut, mark] : [mark, cut];
    // Exact Cuts cuts only where a keyframe lies within 15 seconds before a mark, so a longer stretch holds one.
    const holdsOne = to - from > STRETCH_SECONDS || [...dialog.keyframes.values()].some((times) => times.some((time) => time >= from - 0.0005 && time < to - 0.0005));
    return holdsOne || to <= from ? null : {from, to};
}

/**
 * Where to read again for a cut whose place no read told, or null when none is to be made: first from
 * twice as far around its whole second, which tells every place near it but a few, and then around the cut
 * itself, exactly as the run reads it.
 * @param {number} cut
 * @returns {{around: number, wide: boolean}|null}
 */
function readAgain(cut) {
    if (!exact() || placeOf(cut) !== undefined || dialog.reading.has(keyOf(cut))) {
        return null;
    }
    const reads = [{around: Math.round(cut), wide: true}, {around: Math.round(cut * 1000) / 1000, wide: false}];
    return reads.find(({around, wide}) => !dialog.asked.has(askedKey(around, wide))) ?? null;
}

/**
 * @param {number} around
 * @param {boolean} wide
 * @returns {string}
 */
function askedKey(around, wide) {
    return `${around}|${wide}|${wide ? dialog.indexed : ""}`;
}

/**
 * Reads the keyframes near a cut, the selected one unless another is named, once for each stretch, and
 * again where that read does not tell whether the run cuts there exactly.
 * @param {number|undefined} [cut]
 */
async function readKeyframes(cut = dialog.cuts[dialog.selected]) {
    const data = dialog.data;
    if (!data || !data.keyframes || cut === undefined) {
        return;
    }
    const read = unreadNear(cut) ? {around: Math.round(cut), wide: false} : readAgain(cut);
    if (read === null) {
        return;
    }
    const {around, wide} = read;
    dialog.asked.add(askedKey(around, wide));
    const readBefore = dialog.keyframes.has(keyOf(cut));
    if (!dialog.keyframes.has(around)) {
        dialog.keyframes.set(around, []);
    }
    dialog.reading.add(around);
    // The dialog shows what an earlier read near the cut said, which does not reach the next keyframe.
    if (readBefore) {
        draw();
    }
    const query = new URLSearchParams({at: String(around), staged_id: String(data.staged_id ?? 0), file_id: String(data.media_file_id ?? data.play.file_id)});
    if (wide) {
        query.set("wide", "1");
    }
    if (dialog.indexed !== null) {
        query.set("indexed", dialog.indexed ? "1" : "0");
    }
    // The start of the file is read once, with the first answer, because it can keep the whole file from being cut exactly.
    const opens = !dialog.opens.asked;
    if (opens) {
        dialog.opens.asked = true;
        query.set("opens", "1");
    }
    const response = await requestJson(`/ui/timeline/keyframes?${query}`);
    dialog.reading.delete(around);
    if (!response.ok) {
        dialog.opens.asked = dialog.opens.asked && !opens;
        dialog.keyframes.delete(around);
        dialog.asked.delete(askedKey(around, wide));
        dialog.unread = true;
        draw();
        toast.error(response.message || "The keyframes near the cut could not be read.");
        return;
    }
    const times = Array.isArray(response.data?.data?.times) ? response.data.data.times.map(Number) : [];
    const frame = Number(response.data?.data?.frame || 0);
    if (frame > 0) {
        dialog.frame = frame;
    }
    // The browser counts from the start of the file, and the dialog from the start of its video.
    dialog.videoStart = Math.max(0, Number(response.data?.data?.video_start || 0));
    preview?.setVideoStart(dialog.videoStart, frame);
    const refusal = response.data?.data?.exact_refusal;
    if (opens && typeof refusal === "string") {
        dialog.opens.refusal = refusal;
    }
    dialog.refusal = typeof refusal === "string" ? refusal : dialog.opens.refusal;
    dialog.lostBefore.push(...(Array.isArray(response.data?.data?.lost_before) ? response.data.data.lost_before : []));
    dialog.unread = false;
    dialog.keyframes.set(around, times);
    dialog.reencodedFrom.set(around, Array.isArray(response.data?.data?.reencoded_from) ? response.data.data.reencoded_from : []);
    dialog.places.push(...(Array.isArray(response.data?.data?.exact_places) ? response.data.data.exact_places : []));
    dialog.indexed = typeof response.data?.data?.indexed === "boolean" ? response.data.data.indexed : dialog.indexed;
    // A cut that snaps to a keyframe waited for these, so it snaps now.
    const snap = dialog.snap;
    if (snap !== null && !exact() && dialog.keyframes.has(keyOf(snap.at))) {
        dialog.snap = null;
        snapCut(snap.index, snap.at, snap.nearest);
        return;
    }
    dialog.snap = null;
    draw();
    // The keyframe the part starts on is known only now, so a preview that waits on the mark goes there.
    if (dialog.follows) {
        followMark();
    }
    // A cut whose place this read did not tell is read again, but for one a person is dragging.
    if (dialog.dragging < 0) {
        dialog.cuts.forEach((other) => void readKeyframes(other));
    }
}

/** Why Apply cannot run with the cuts as they are, or "" when it can. */
function problem() {
    const data = dialog.data;
    if (!data) {
        return "";
    }
    if (data.removes) {
        return trimProblem(data);
    }
    if (dialog.cuts.length === 0) {
        return `A split needs at least one ${data.mark}.`;
    }
    let before = 0;
    for (const cut of dialog.cuts) {
        if (cut - before < MINIMUM_PART_SECONDS) {
            return `Each part is at least a minute long, and the ${data.mark} at ${at(cut)} leaves a shorter one.`;
        }
        before = cut;
    }
    if (data.duration - before < MINIMUM_PART_SECONDS) {
        return `The last part is at least a minute long, and the ${data.mark} at ${at(before)} leaves a shorter one.`;
    }
    if (new Set(dialog.episodes).size !== dialog.episodes.length) {
        return "Each part becomes a different episode.";
    }
    return "";
}

/**
 * Why Apply cannot cut out the stretches as they are, or "" when it can.
 * @param {TimelineData} data
 * @returns {string}
 */
function trimProblem(data) {
    const bounds = [0, ...dialog.cuts, data.duration];
    const cut = dialog.keeps.map((keep, index) => (keep ? null : [bounds[index], bounds[index + 1]])).filter((stretch) => stretch !== null);
    if (cut.length === 0) {
        return `Add a ${data.mark} on each side of the stretch to cut out, and clear its Keep box.`;
    }
    const short = cut.find(([from, to]) => to - from < MINIMUM_TRIM_SECONDS);
    if (short) {
        return `A stretch to cut out is at least a second long, and the one at ${at(short[0])} is shorter.`;
    }
    if (!dialog.keeps.some((keep) => keep)) {
        return "Keep some of the joined file, because cutting out all of it leaves nothing.";
    }
    return "";
}

/**
 * Puts the dialog's regions in its body once when it opens. The preview keeps its place through
 * every redraw, because a video taken out of the page stops, and each redraw fills the regions
 * around it.
 * @param {HTMLElement} root
 * @param {TimelineData} data
 */
function scaffold(root, data) {
    const body = root.querySelector("[data-tla-body]");
    if (!body) {
        return;
    }
    preview?.destroy();
    // The preview runs beside both strips, from the top of the whole file's to the foot of the stretch,
    // and the stretch's times and the preview's buttons share the row below them. Under the times the
    // legend names the marks, with the Exact Cuts switch at the end of its row, and the callout below
    // says how the part starts.
    body.innerHTML = '<div data-tla-top></div><div class="tla-cut"><div class="tla-cut__strips" data-tla-main></div>'
        + '<div class="tla-preview" data-tla-preview></div><div class="tla-cut__scale" data-tla-scale></div>'
        + '<div class="tla-cut__side"><div class="tla-preview-controls" data-tla-controls></div><p class="tla-preview-note" data-tla-note role="status"></p></div>'
        + '<div class="tla-cut__below"><div class="tla-legend-row"><div data-tla-legend></div><div class="tla-exact" data-tla-exact></div></div>'
        + '<div class="tla-says" data-tla-says></div></div></div>'
        + "<div data-tla-table></div>";
    const host = body.querySelector("[data-tla-preview]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    preview = createTimelinePreview(host, data.play, dialog.playhead, {
        onTime: (seconds) => {
            dialog.playhead = seconds;
            dialog.follows = false;
            dialog.shown = null;
            placePlayhead();
            drawNote();
        },
        onShown: (seconds, stream) => {
            dialog.shown = seconds;
            dialog.stream = stream;
            drawNote();
        },
    });
}

/** Draws the dialog from its state. */
function draw() {
    const data = dialog.data;
    const root = document.getElementById("timeline-adjust-modal");
    const body = root?.querySelector("[data-tla-body]");
    const footer = root?.querySelector("[data-tla-footer]");
    const top = body?.querySelector("[data-tla-top]");
    const main = body?.querySelector("[data-tla-main]");
    const scale = body?.querySelector("[data-tla-scale]");
    const controls = body?.querySelector("[data-tla-controls]");
    const table = body?.querySelector("[data-tla-table]");
    const legend = body?.querySelector("[data-tla-legend]");
    const exactSlot = body?.querySelector("[data-tla-exact]");
    const says = body?.querySelector("[data-tla-says]");
    if (!data || !root || !body || !footer || !top || !main || !scale || !controls || !table || !legend || !exactSlot || !says) {
        return;
    }
    const cut = dialog.cuts[dialog.selected];
    const focused = focusedControl(root);
    pickers.forEach((picker) => picker.destroy());
    pickers = [];
    const lead = data.removes
        ? "Mark where each stretch to cut out starts and ends, and clear its Keep box below."
        : `Move each ${escapeHtml(data.mark)} to where the next episode starts, and Apply splits the file there.`;
    top.innerHTML = `<p class="tla-file">${nameHtml(data.file_name)}</p>`
        + `<p class="tla-lead">${lead}</p>`;
    main.innerHTML = overviewHtml(data) + (cut === undefined ? noMarkHtml(data) : stretchHtml(data, cut));
    scale.innerHTML = cut === undefined ? "" : stretchScaleHtml(cut);
    controls.innerHTML = controlsHtml(data);
    legend.innerHTML = legendHtml(data, cut !== undefined && reencoded(cut) !== null);
    exactSlot.innerHTML = exactSwitchHtml(data);
    says.innerHTML = saysHtml(data, cut);
    table.innerHTML = data.removes ? stretchesHtml(data) : partsHtml(data);
    table.querySelectorAll("[data-tla-episode]").forEach((slot) => {
        if (!(slot instanceof HTMLElement)) {
            return;
        }
        const part = Number(slot.dataset.tlaEpisode);
        pickers.push(createComboBox({
            container: slot,
            options: episodeChoices(data).map((episode) => ({
                value: String(episode.number),
                label: episodeCode(data.season, episode.number) + (episode.title === "" ? "" : " " + episode.title),
            })),
            selectedValue: String(dialog.episodes[part] ?? ""),
            ariaLabel: `The episode part ${part + 1} becomes`,
            onChange: (/** @type {string} */ value) => {
                dialog.episodes[part] = Number(value);
                draw();
            },
        }));
    });
    drawNote();
    const then = rememberedThen();
    const reason = problem();
    const thenLegend = data.removes ? "<legend>New file</legend>" : "<legend>New parts</legend>";
    footer.innerHTML = `<div class="tla-footer"><fieldset class="tla-then">${thenLegend}`
        + `<label><input type="radio" name="tla-then" value="wait"${then === "wait" ? " checked" : ""}> Wait in Staged Files</label>`
        + `<label><input type="radio" name="tla-then" value="install"${then === "install" ? " checked" : ""}> Install at Once</label></fieldset>`
        + `<span class="tla-problem" role="status">${escapeHtml(reason)}</span>`
        + "<span class=\"tla-spacer\"></span>"
        + '<button type="button" class="btn" data-action="timeline.close">Cancel</button>'
        + `<button type="button" class="btn btn--primary" data-action="timeline.apply"${reason !== "" || dialog.applying ? " disabled" : ""}>Apply</button></div>`;
    focused?.();
}

/** The attributes that tell one control of the dialog from another across a redraw. */
const CONTROL_KEYS = ["aria-label", "data-action", "data-index", "data-to", "name", "value"];

/**
 * What puts the focus back after a redraw, when it is on a control the redraw replaces, or null
 * when it is elsewhere. The dialog draws its body and footer anew whenever its state changes, as
 * it does when the keyframes near a cut arrive, so without this a person using the keyboard would
 * find the focus on the page behind the dialog.
 * @param {HTMLElement} root
 * @returns {(() => void)|null}
 */
function focusedControl(root) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !root.contains(active) || active.closest("[data-tla-body], [data-tla-footer]") === null) {
        return null;
    }
    const signature = (/** @type {Element} */ element) => element.tagName + CONTROL_KEYS.map((key) => `|${element.getAttribute(key) ?? ""}`).join("");
    const same = (/** @type {Element} */ element) => signature(element) === signature(active);
    const nth = [...root.querySelectorAll(active.tagName)].filter(same).indexOf(active);
    return () => {
        const again = [...root.querySelectorAll(active.tagName)].filter(same)[nth];
        if (again instanceof HTMLElement) {
            again.focus();
            return;
        }
        root.querySelector(".tla-marker.is-selected")?.focus();
    };
}

/**
 * The whole file: the parts, each cut's search window with its black screens and chapter marks,
 * and the cuts as markers.
 * @param {TimelineData} data
 * @returns {string}
 */
function overviewHtml(data) {
    const end = data.duration;
    const bounds = [0, ...dialog.cuts, end];
    // Trim at the Joins names each stretch along the top of the strip, clear of the join lines, and
    // a stretch too narrow for its name gives it in a tooltip, as the table below does.
    let html = `<div class="tla-overview${data.removes ? " tla-overview--trim" : ""}" data-tla-strip="overview" data-from="0" data-to="${end}">`;
    for (let i = 0; i + 1 < bounds.length; i++) {
        const tone = data.removes && !dialog.keeps[i] ? "cut" : (i % 2 === 0 ? "odd" : "even");
        const label = data.removes ? (dialog.keeps[i] ? `Stretch ${i + 1}` : "Cut out") : `Part ${i + 1}`;
        const named = data.removes ? ` data-tooltip="${escapeHtml(label)}"` : "";
        html += `<span class="tla-part tla-part--${tone}"${named} style="left: ${share(bounds[i], 0, end)}; width: calc(${share(bounds[i + 1], 0, end)} - ${share(bounds[i], 0, end)})"><span class="tla-part__label">${escapeHtml(label)}</span></span>`;
    }
    data.windows.forEach(([from, to]) => {
        html += `<span class="tla-window" style="left: ${share(from, 0, end)}; width: calc(${share(to, 0, end)} - ${share(from, 0, end)})"></span>`;
    });
    html += candidatesHtml(data, 0, end);
    dialog.cuts.forEach((cut, index) => {
        html += markerHtml(data, cut, index, 0, end);
    });
    html += playheadHtml(0, end);
    return html + `</div><div class="tla-scale"><span>0:00</span><span>${escapeHtml(position(end))}</span></div>`;
}

/**
 * The head of the stretch while no mark is set, as Trim at the Joins opens, with the button that adds
 * the first one.
 * @param {TimelineData} data
 * @returns {string}
 */
function noMarkHtml(data) {
    return data.adds ? `<div class="tla-stretch-head"><span class="tla-spacer"></span>${markActionsHtml(data)}</div>` : "";
}

/**
 * The buttons that add a mark and remove the selected one, at the end of the stretch's head. While no
 * mark is set, only the one that adds the first.
 * @param {TimelineData} data
 * @returns {string}
 */
function markActionsHtml(data) {
    if (!data.adds) {
        return "";
    }
    const mark = escapeHtml(capitalized(data.mark));
    const removes = dialog.cuts[dialog.selected] !== undefined && dialog.cuts.length > (data.removes ? 0 : 1);
    return (removes ? `<button type="button" class="btn btn--sm" data-action="timeline.remove">${iconHtml("close")} Remove ${mark}</button>` : "")
        + `<button type="button" class="btn btn--sm" data-action="timeline.add">${iconHtml("add-item")} Add ${mark}</button>`;
}

/**
 * The buttons under the preview, on one line: Go to Cut and Move Cut Here, named for the dialog's own
 * mark. The player's own controls inside the video play, pause, and seek it.
 * @param {TimelineData} data
 * @returns {string}
 */
function controlsHtml(data) {
    const mark = escapeHtml(capitalized(data.mark));
    const none = dialog.cuts[dialog.selected] === undefined ? " disabled" : "";
    return `<button type="button" class="btn btn--sm" data-action="timeline.goto"${none}>${iconHtml("timeline-go-to-mark")} Go to ${mark}</button>`
        + `<button type="button" class="btn btn--sm" data-action="timeline.here"${none}>${iconHtml("timeline-move-mark")} Move ${mark} Here</button>`;
}

/**
 * The legend under the stretch: a small sample of each mark the strips draw with its name to its
 * right, each mark only where the dialog can draw it, named as its tooltip names it. The lines over
 * what is re-encoded are named only while the strip draws them.
 * @param {TimelineData} data
 * @param {boolean} lined whether the strip draws the lines
 * @returns {string}
 */
function legendHtml(data, lined) {
    const startsOn = data.removes ? "Keyframe the stretch starts on" : "Keyframe the part starts on";
    /** @type {[string, string, boolean][]} */
    const marks = [
        ["cut", capitalized(data.mark), true],
        ["playhead", "Playhead", true],
        ["keyframe", "Keyframe", data.keyframes],
        ["reencoded", "Re-encoded", lined],
        ["landing", startsOn, data.keyframes && !cutsExactly()],
        ["black", "Black screen", data.blacks.length > 0],
        ["faint", "Nearly black screen", (data.faint ?? []).length > 0],
        ["chapter", "Chapter mark", data.chapters.length > 0],
        ["scene", "Scene change during a silence", (data.scenes ?? []).length > 0],
        ["join", "Join", (data.joins ?? []).length > 0],
        ["window", "Search window", data.windows.length > 0],
    ];
    const items = marks.filter(([, , shown]) => shown)
        .map(([kind, label]) => `<li><span class="tla-legend__sample tla-legend__sample--${kind}" aria-hidden="true"></span>${escapeHtml(label)}</li>`);
    return `<ul class="tla-legend" aria-label="What the marks are">${items.join("")}</ul>`;
}

/**
 * The Exact Cuts switch, for a task that has it. A file Exact Cuts does not cut shows it off and turned
 * off, because nothing of that file is cut exactly. The run's own setting stays as it is, so Apply sends it.
 * @param {TimelineData} data
 * @returns {string}
 */
function exactSwitchHtml(data) {
    if (dialog.exact === null || !data.keyframes) {
        return "";
    }
    const refused = typeof dialog.refusal === "string" && dialog.refusal !== "";
    return toggleSwitchHtml({
        checked: dialog.exact === true && !refused,
        caption: "Exact Cuts",
        small: true,
        attributes: {"data-tla-exact-switch": true, ...(refused ? {disabled: true} : {})},
    });
}

/**
 * The callout that says how the part after the selected cut starts, for a task with the Exact Cuts
 * switch. A task without it has no callout, because its parts start where its own rules say.
 * @param {TimelineData} data
 * @param {number|undefined} cut
 * @returns {string}
 */
function saysHtml(data, cut) {
    if (dialog.exact === null || !data.keyframes || cut === undefined) {
        return "";
    }
    // The sentences name Exact Cuts with its marks, which markedHtml draws.
    return calloutHtml(markedHtml(howItStarts(data, cut)), {tone: "info", icon: "status-info", small: true, markup: true, attributes: {role: "status"}});
}

/**
 * Where the part after the cut starts and why, the sentence of the callout under the strips.
 * @param {TimelineData} data
 * @param {number} cut
 * @returns {string}
 */
function howItStarts(data, cut) {
    const part = `${data.removes ? "Stretch" : "Part"} ${dialog.selected + 2}`;
    const mark = data.mark;
    if (!dialog.keyframes.has(keyOf(cut)) || dialog.reading.has(keyOf(cut))) {
        return dialog.unread
            ? `The keyframes near the ${mark} could not be read, so where ${part.toLowerCase()} starts is not known.`
            : `Reading the keyframes near the ${mark}…`;
    }
    if (exact() && isMade(dialog.selected)) {
        const reason = farReason();
        if (reason !== null) {
            return `${data.removes ? "Each stretch starts and ends" : "Each part starts"} on a keyframe, ${reason}. ${whereOnKeyframes(data, cut)}${whatIsLost(data, landing(cut))}`;
        }
        if (placeOf(cut) === undefined) {
            return readAgain(cut) !== null ? `Reading the keyframes near the ${mark}…` : `The keyframes near the ${mark} could not be read, so where ${part.toLowerCase()} starts is not known.`;
        }
    }
    if (exact()) {
        return whatIsReencoded(data, cut);
    }
    const start = landing(cut);
    const where = start === null ? `${part} starts on the first keyframe after the ${mark}` : `${part} starts on the keyframe at ${at(start)}`;
    const why = dialog.exact === true && typeof dialog.refusal === "string" && dialog.refusal !== ""
        ? `, ${dialog.refusal}`
        : `, because ${data.removes ? "the joined file is cut" : "the split copies the video"} without re-encoding, so a ${data.removes ? "stretch" : "part"} can only start on a keyframe`;
    const moved = dialog.moved !== null && Math.abs(dialog.moved.to - cut) < 0.0005
        ? `The ${mark} moved from ${at(dialog.moved.from)} to the keyframe at ${at(dialog.moved.to)}. `
        : "";
    return `${moved}${where}${why}.${whatIsLost(data, start)}`;
}

/**
 * The frames before the keyframe a cut lands on that neither side of it can keep, as a sentence that follows
 * another, or "" when there are none. Exact Cuts is named only for a file it can cut.
 * @param {TimelineData} data
 * @param {number|null} keyframe
 * @returns {string}
 */
function whatIsLost(data, keyframe) {
    const lost = keyframe === null || !writtenSides().before ? 0 : Number(dialog.lostBefore.find(([time]) => Math.abs(time - keyframe) < 0.0005)?.[1] ?? 0);
    if (lost === 0) {
        return "";
    }
    const subject = data.removes ? `Stretch ${dialog.selected + 1} leaves out` : "The parts leave out";
    const kept = dialog.refusal === "" ? ` ${markedName("Exact Cuts")} keeps such frames.` : "";
    return ` ${subject} about ${countText(lost, "frame", "frames")} before that keyframe, because such a frame cannot be shown without it.${kept}`;
}

/**
 * Where the run starts the part after the selected cut, or ends the stretch kept before the selected mark,
 * when it cuts the file on keyframes with Exact Cuts on. A trim with no keyframe after a mark starts the
 * stretch on the last one before it, and lets the one before the mark run on to the end of the file.
 * @param {TimelineData} data
 * @param {number} cut
 * @returns {string}
 */
function whereOnKeyframes(data, cut) {
    const start = landing(cut);
    const ends = !writtenSides().after;
    const subject = ends ? `Stretch ${dialog.selected + 1} ends` : `${data.removes ? "Stretch" : "Part"} ${dialog.selected + 2} starts`;
    if (start !== null) {
        return `${subject} on the keyframe at ${at(start)}.`;
    }
    if (data.removes && placeOf(cut)?.[3]) {
        return ends ? `Stretch ${dialog.selected + 1} runs on to the end of the file.` : `${subject} on the last keyframe before the ${data.mark}.`;
    }
    return `${subject} on the first keyframe after the ${data.mark}.`;
}

/**
 * What Exact Cuts re-encodes at the selected cut, said first, and where the parts then start and end.
 * The seconds count the few frames before the cut too, as the row of the run counts them.
 * @param {TimelineData} data
 * @param {number} cut
 * @returns {string}
 */
function whatIsReencoded(data, cut) {
    const {mark} = data;
    const name = data.removes ? "Stretch" : "Part";
    const [before, after] = [`${name} ${dialog.selected + 1}`, `${name} ${dialog.selected + 2}`];
    const sides = writtenSides();
    if (!sides.before && !sides.after) {
        const kept = dialog.keeps[dialog.selected] ? "kept" : "cut out";
        return `Nothing is re-encoded at the ${mark}, because stretches ${dialog.selected + 1} and ${dialog.selected + 2} are both ${kept}.`;
    }
    const span = reencoded(cut);
    const words = span === null ? "" : amountWords(span.to - span.from);
    if (span !== null && reencodedWhole(cut) !== null) {
        return `${words} re-encoded, the whole of ${sides.after ? after : before}, so it ${sides.after ? "starts" : "ends"} exactly at the ${mark}.`;
    }
    if (!sides.after) {
        return span === null
            ? `Nothing is re-encoded, and ${before} ends exactly at the ${mark}.`
            : `${words} re-encoded at the end of ${before}, so it ends exactly at the ${mark}.`;
    }
    if (span === null) {
        return `Nothing is re-encoded, because the ${mark} is on a keyframe, and ${after} starts exactly there.`;
    }
    if (span.to === Infinity) {
        return `The seconds from the ${mark} to the next keyframe are re-encoded, so ${after} starts exactly at the ${mark}.`;
    }
    if (span.to - cut < 0.0005) {
        return `${words} re-encoded at the end of ${before}, so it ends exactly at the ${mark}, and ${after} starts on the keyframe there.`;
    }
    const until = dialog.keyframes.get(keyOf(cut))?.some((time) => Math.abs(time - span.to) < 0.0005) ? "next keyframe" : "end of the file";
    return `${words} re-encoded, from the ${mark} to the ${until}, so ${after} starts exactly at the ${mark}.`;
}

/**
 * An amount of time with its verb, as "2.2 seconds are", "1 second is", or, for a frame or so that
 * would round to nothing, "Less than 0.1 seconds is".
 * @param {number} seconds
 * @returns {string}
 */
function amountWords(seconds) {
    if (seconds < 0.05) {
        return "Less than 0.1 seconds is";
    }
    const words = secondsWords(seconds);
    return `${words} ${words === "1 second" ? "is" : "are"}`;
}

/**
 * Seconds in words, to the tenth, as "2.2 seconds" or "1 second".
 * @param {number} seconds
 * @returns {string}
 */
function secondsWords(seconds) {
    const tenths = (Math.round(seconds * 10) / 10).toFixed(1).replace(/\.0$/, "");
    return tenths === "1" ? "1 second" : `${tenths} seconds`;
}

/**
 * The playhead on a strip, where the preview is, hidden while it is outside the strip. Its handle
 * below the strip is a slider of its own, apart from the cut's handle above it, which a person drags
 * or steps with the keys.
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function playheadHtml(from, to) {
    const outside = dialog.playhead < from || dialog.playhead > to;
    const duration = dialog.data?.duration ?? 0;
    return `<span class="tla-playhead" style="left: ${share(dialog.playhead, from, to)}"${outside ? " hidden" : ""}>`
        + `<span class="tla-playhead-grip" role="slider" tabindex="0" aria-label="Playhead" aria-valuemin="0" aria-valuemax="${duration}"`
        + ` aria-valuenow="${dialog.playhead}" aria-valuetext="${escapeHtml(at(dialog.playhead))}" data-tooltip="${escapeHtml(playheadTooltip())}"></span></span>`;
}

/** @returns {string} the tooltip of the playhead's handle, with where it is and the keys it takes */
function playheadTooltip() {
    return `Playhead at ${at(dialog.playhead)}. Drag it, or move it with the arrow keys by a frame, with Shift by a second, and with Page Up and Page Down by five seconds.`;
}

/**
 * The selected cut's stretch: its candidates and keyframes, the keyframe its part starts on, and
 * the buttons for that cut.
 * @param {TimelineData} data
 * @param {number} cut
 * @returns {string}
 */
function stretchHtml(data, cut) {
    const from = Math.max(0, cut - STRETCH_SECONDS);
    const to = Math.min(data.duration, cut + STRETCH_SECONDS);
    const start = landing(cut);
    // The callout under the strips says where the part after the cut starts.
    let html = `<div class="tla-stretch-head"><strong>${escapeHtml(capitalized(data.mark))} ${dialog.selected + 1} at ${escapeHtml(at(cut))}</strong>`
        + `<span class="tla-spacer"></span>${markActionsHtml(data)}`
        + `</div><div class="tla-stretch" data-tla-strip="stretch" data-from="${from}" data-to="${to}">`;
    // The lines come first, so every box and mark on the strip is drawn in front of them.
    html += reencodedHtml(reencoded(cut), from, to) + candidatesHtml(data, from, to, true);
    for (const time of dialog.keyframes.get(keyOf(cut)) ?? []) {
        if (time >= from && time <= to) {
            html += `<button type="button" class="tla-keyframe${!cutsExactly() && start !== null && Math.abs(time - start) < 0.0005 ? " is-landing" : ""}" style="left: ${share(time, from, to)}"`
                + ` data-action="timeline.move" data-to="${time}" data-tooltip="Keyframe at ${escapeHtml(at(time))}" aria-label="Move the ${escapeHtml(data.mark)} to the keyframe at ${escapeHtml(at(time))}"></button>`;
        }
    }
    html += markerHtml(data, cut, dialog.selected, from, to);
    html += playheadHtml(from, to);
    return html + "</div>";
}

/**
 * The diagonal lines over what is re-encoded, hidden while nothing is, so a drag can show them.
 * @param {{from: number, to: number}|null} span
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function reencodedHtml(span, from, to) {
    const place = reencodedPlace(span, from, to);
    return `<span class="tla-reencoded" aria-hidden="true" style="left: ${place.left}; width: ${place.width}"${span === null ? " hidden" : ""}></span>`;
}

/**
 * Where the lines lie on the strip, which they never leave.
 * @param {{from: number, to: number}|null} span
 * @param {number} from
 * @param {number} to
 * @returns {{left: string, width: string}}
 */
function reencodedPlace(span, from, to) {
    const left = share(span?.from ?? from, from, to);
    return {left, width: `calc(${share(span?.to ?? from, from, to)} - ${left})`};
}

/**
 * Moves the lines with the selected cut while it is dragged on its stretch, and names them in the
 * legend while they show.
 * @param {number} cut
 * @param {number} key the read whose keyframes the strip shows
 * @param {number} from
 * @param {number} to
 */
function dragReencoded(cut, key, from, to) {
    const found = document.querySelector("#timeline-adjust-modal .tla-reencoded");
    const legend = document.querySelector("#timeline-adjust-modal [data-tla-legend]");
    if (!(found instanceof HTMLElement) || !legend || !dialog.data) {
        return;
    }
    const span = reencoded(cut, key);
    Object.assign(found.style, reencodedPlace(span, from, to));
    if (found.hidden !== (span === null)) {
        found.hidden = span === null;
        legend.innerHTML = legendHtml(dialog.data, span !== null);
    }
}

/**
 * The times at the ends of the selected cut's stretch, under it in the row the preview's buttons share.
 * @param {number} cut
 * @returns {string}
 */
function stretchScaleHtml(cut) {
    const data = dialog.data;
    const from = Math.max(0, cut - STRETCH_SECONDS);
    const to = Math.min(data?.duration ?? cut + STRETCH_SECONDS, cut + STRETCH_SECONDS);
    return `<div class="tla-scale"><span>${escapeHtml(at(from))}</span><span>${escapeHtml(at(to))}</span></div>`;
}

/**
 * The name a black screen or a nearly black screen carries inside its box on the stretch strip, on
 * one line where it has room and on two where it has less, which the label's own width decides, so
 * it holds at every window width. Its button's name and tooltip say the same for a screen reader
 * and for a box too narrow for any of it.
 *
 * The selected mark's line runs through the box when the mark lies in it, as it does by default at
 * a black screen's middle, so there the label takes the wider side of the box and ends 2 pixels
 * from the line, which is 4 pixels wide, and the line runs beside the name rather than through it.
 * @param {string} first
 * @param {string} second
 * @param {number} start where the box starts
 * @param {number} end where the box ends
 * @returns {string}
 */
function boxLabelHtml(first, second, start, end) {
    const mark = dialog.cuts[dialog.selected];
    let style = "";
    if (mark !== undefined && mark > start && mark < end) {
        const share = (mark - start) / (end - start);
        style = share >= 0.5
            ? ` style="right: calc(${Number(((1 - share) * 100).toFixed(3))}% + 2px)"`
            : ` style="left: calc(${Number((share * 100).toFixed(3))}% + 2px)"`;
    }
    return `<span class="tla-box-label"${style} aria-hidden="true"><span class="tla-box-label__text"><span>${escapeHtml(first)}</span> <span>${escapeHtml(second)}</span></span></span>`;
}

/**
 * The black screens, chapter marks, nearly black screens, and scene changes during a silence
 * between two times, each a button that moves the selected cut to it: a black screen's middle, as
 * the split cuts at, a chapter mark's start, or the moment of a scene change.
 * @param {TimelineData} data
 * @param {number} from
 * @param {number} to
 * @param {boolean} [labeled] whether each box carries its name, as on the stretch strip
 * @returns {string}
 */
function candidatesHtml(data, from, to, labeled = false) {
    let html = "";
    data.blacks.forEach(([start, end]) => {
        if (end < from || start > to) {
            return;
        }
        const middle = (start + end) / 2;
        html += `<button type="button" class="tla-black" style="left: ${share(start, from, to)}; width: max(4px, calc(${share(end, from, to)} - ${share(start, from, to)}))"`
            + ` data-action="timeline.move" data-to="${middle}" data-tooltip="Black screen from ${escapeHtml(at(start))} to ${escapeHtml(at(end))}"`
            + ` aria-label="Move the ${escapeHtml(data.mark)} to the black screen at ${escapeHtml(at(middle))}">${labeled ? boxLabelHtml("Black", "Screen", start, end) : ""}</button>`;
    });
    (data.faint ?? []).forEach(([start, end]) => {
        if (end < from || start > to) {
            return;
        }
        const middle = (start + end) / 2;
        html += `<button type="button" class="tla-faint" style="left: ${share(start, from, to)}; width: max(4px, calc(${share(end, from, to)} - ${share(start, from, to)}))"`
            + ` data-action="timeline.move" data-to="${middle}" data-tooltip="Nearly black screen from ${escapeHtml(at(start))} to ${escapeHtml(at(end))}"`
            + ` aria-label="Move the ${escapeHtml(data.mark)} to the nearly black screen at ${escapeHtml(at(middle))}">${labeled ? boxLabelHtml("Nearly Black", "Screen", start, end) : ""}</button>`;
    });
    (data.scenes ?? []).forEach((scene) => {
        if (scene < from || scene > to) {
            return;
        }
        html += `<button type="button" class="tla-scene" style="left: ${share(scene, from, to)}" data-action="timeline.move" data-to="${scene}"`
            + ` data-tooltip="Scene change during a silence at ${escapeHtml(at(scene))}" aria-label="Move the ${escapeHtml(data.mark)} to the scene change at ${escapeHtml(at(scene))}"></button>`;
    });
    data.chapters.forEach((chapter) => {
        if (chapter < from || chapter > to) {
            return;
        }
        html += `<button type="button" class="tla-chapter" style="left: ${share(chapter, from, to)}" data-action="timeline.move" data-to="${chapter}"`
            + ` data-tooltip="Chapter mark at ${escapeHtml(at(chapter))}" aria-label="Move the ${escapeHtml(data.mark)} to the chapter mark at ${escapeHtml(at(chapter))}"></button>`;
    });
    joins().forEach((join, index) => {
        if (join < from || join > to) {
            return;
        }
        html += `<button type="button" class="tla-chapter" style="left: ${share(join, from, to)}" data-action="timeline.move" data-to="${join}"`
            + ` data-tooltip="Join at ${escapeHtml(at(join))}, where part ${index + 2} starts" aria-label="Move the ${escapeHtml(data.mark)} to the join at ${escapeHtml(at(join))}"></button>`;
    });
    return html;
}

/**
 * A cut's marker, a slider a person drags or steps with the keys.
 * @param {TimelineData} data
 * @param {number} cut
 * @param {number} index
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function markerHtml(data, cut, index, from, to) {
    const label = `${capitalized(data.mark)} ${index + 1}`;
    const keys = snaps()
        ? "Drag it to a keyframe, or move it with the arrow keys from keyframe to keyframe."
        : "Drag it, or move it with the arrow keys by a frame, with Shift by a second, and with Page Up and Page Down by five seconds.";
    return `<span class="tla-marker${index === dialog.selected ? " is-selected" : ""}" role="slider" tabindex="0" style="left: ${share(cut, from, to)}"`
        + ` data-index="${index}" aria-label="${escapeHtml(label)}" aria-valuemin="0" aria-valuemax="${data.duration}" aria-valuenow="${cut}" aria-valuetext="${escapeHtml(at(cut))}"`
        + ` data-tooltip="${escapeHtml(label)} at ${escapeHtml(at(cut))}. ${keys}"></span>`;
}

/**
 * The parts with where each starts and the episode it becomes, which a person changes among the
 * episodes the file's name and Sonarr name, through a combobox drawn into each part's slot.
 * @param {TimelineData} data
 * @returns {string}
 */
function partsHtml(data) {
    // A part starts on the keyframe its cut lands on, once the keyframes near the cut are read.
    const bounds = [0, ...dialog.cuts.map((cut) => landing(cut) ?? cut), data.duration];
    let rows = "";
    for (let i = 0; i + 1 < bounds.length; i++) {
        rows += `<tr><th scope="row">Part ${i + 1}</th><td>${escapeHtml(at(bounds[i]))}</td><td>${escapeHtml(position(bounds[i + 1] - bounds[i]))}</td>`
            + `<td><span class="tla-episode" data-tla-episode="${i}"></span></td></tr>`;
    }
    return `<table class="data-table data-table--sm tla-parts"><thead><tr><th>Part</th><th>Starts</th><th>Length</th><th>Becomes</th></tr></thead><tbody>${rows}</tbody></table>`;
}

/**
 * The stretches the marks bound, with where each starts, its length, and a Keep box, which a person
 * clears on a stretch to cut out.
 * @param {TimelineData} data
 * @returns {string}
 */
function stretchesHtml(data) {
    const bounds = [0, ...dialog.cuts.map((cut) => landing(cut) ?? cut), data.duration];
    let rows = "";
    for (let i = 0; i + 1 < bounds.length; i++) {
        rows += `<tr><th scope="row">Stretch ${i + 1}</th><td>${escapeHtml(at(bounds[i]))}</td><td>${escapeHtml(position(bounds[i + 1] - bounds[i]))}</td>`
            + `<td><input type="checkbox" data-tla-keep="${i}"${dialog.keeps[i] ? " checked" : ""} aria-label="Keep stretch ${i + 1}"></td></tr>`;
    }
    return `<table class="data-table data-table--sm tla-parts"><thead><tr><th>Stretch</th><th>Starts</th><th>Length</th><th>Keep</th></tr></thead><tbody>${rows}</tbody></table>`;
}

/**
 * The episodes a part may become: those the file's name and Sonarr name, each episode a part
 * already becomes, and the episode after the highest of them, which a part added past the named
 * episodes becomes.
 * @param {TimelineData} data
 * @returns {EpisodeChoice[]}
 */
function episodeChoices(data) {
    const choices = new Map(data.episodes.map((episode) => [episode.number, episode.title]));
    dialog.episodes.forEach((number) => {
        if (!choices.has(number)) {
            choices.set(number, "");
        }
    });
    const next = Math.max(0, ...choices.keys()) + 1;
    choices.set(next, choices.get(next) ?? "");
    return [...choices].sort((a, b) => a[0] - b[0]).map(([number, title]) => ({number, title}));
}

/**
 * @param {number} season
 * @param {number} episode
 * @returns {string}
 */
function episodeCode(season, episode) {
    const pad = (/** @type {number} */ value) => String(value).padStart(2, "0");
    return season > 0 ? `S${pad(season)}E${pad(episode)}` : `Episode ${episode}`;
}

/**
 * @param {string} text
 * @returns {string}
 */
function capitalized(text) {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

/** @returns {string} Apply's remembered choice, "wait" unless "install" was chosen last */
function rememberedThen() {
    try {
        return localStorage.getItem(THEN_KEY) === "install" ? "install" : "wait";
    } catch {
        return "wait";
    }
}

/**
 * Moves a cut, keeps the cuts in order, and keeps the selection on the moved cut. The preview goes
 * to the keyframe the part after it starts on, unless the cut was moved to the playhead.
 * @param {number} index
 * @param {number} seconds
 * @param {boolean} [follow]
 */
function moveCut(index, seconds, follow = true) {
    const data = dialog.data;
    if (!data || index < 0 || index >= dialog.cuts.length) {
        return;
    }
    if (dialog.moved !== null && Math.abs(dialog.moved.to - seconds) >= 0.0005) {
        dialog.moved = null;
    }
    const moved = Math.round(Math.min(Math.max(seconds, 0), data.duration) * 1000) / 1000;
    dialog.cuts[index] = moved;
    dialog.cuts.sort((a, b) => a - b);
    dialog.selected = dialog.cuts.indexOf(moved);
    draw();
    if (follow) {
        followMark();
    }
    void readKeyframes();
}

/**
 * Moves a cut to `seconds`, and while cuts snap, onto a keyframe there: the nearest one for a drag,
 * and for a click on a mark, Move Cut Here, or a key, the first one at or after the place, which a
 * copy would start the part on. A cut whose keyframes are not read yet stands at the place and snaps
 * once they are. When a snap moves the cut off the place, the callout says where it went.
 * @param {number} index
 * @param {number} seconds
 * @param {boolean} nearest
 * @param {boolean} [follow]
 */
function snapCut(index, seconds, nearest, follow = true) {
    if (!snaps()) {
        moveCut(index, seconds, follow);
        return;
    }
    const keyframe = dialog.keyframes.has(keyOf(seconds)) && !dialog.reading.has(keyOf(seconds)) ? (nearest ? nearestKeyframe(seconds) : keyframeFrom(seconds)) : null;
    if (keyframe === null) {
        moveCut(index, seconds, follow);
        dialog.snap = {index: dialog.selected, at: seconds, nearest};
        dialog.moved = null;
        return;
    }
    dialog.moved = Math.abs(keyframe - seconds) >= 0.0005 ? {from: Math.round(seconds * 1000) / 1000, to: keyframe} : null;
    moveCut(index, keyframe, follow);
}

/**
 * Steps a cut that snaps from keyframe to keyframe, the next after it or the one before, reading the
 * keyframes past the stretch when none is read there.
 * @param {number} index
 * @param {number} direction 1 for the next keyframe, -1 for the one before
 */
function stepToKeyframe(index, direction) {
    const cut = dialog.cuts[index];
    const times = dialog.keyframes.get(keyOf(cut)) ?? [];
    const target = direction > 0 ? times.find((time) => time > cut + 0.0005) : [...times].reverse().find((time) => time < cut - 0.0005);
    if (target === undefined) {
        snapCut(index, cut + direction * STRETCH_SECONDS, true);
        return;
    }
    dialog.moved = null;
    moveCut(index, target);
}

/**
 * Puts the playhead and the preview on the keyframe the part after the selected mark starts on, or
 * on the mark itself while its keyframes are not read.
 */
function followMark() {
    const cut = dialog.cuts[dialog.selected];
    if (cut === undefined) {
        return;
    }
    setPlayhead(landing(cut) ?? cut, true);
}

/**
 * Moves the playhead and the preview.
 * @param {number} seconds
 * @param {boolean} follows whether it is put on the selected mark rather than by the person
 */
function setPlayhead(seconds, follows) {
    const time = Math.min(Math.max(seconds, 0), dialog.data?.duration ?? seconds);
    dialog.follows = follows;
    // A step of a frame leaves the part on the same keyframe, and the preview is there already.
    if (Math.abs(time - dialog.playhead) < 0.0005 && dialog.shown !== null) {
        return;
    }
    dialog.playhead = time;
    dialog.shown = null;
    preview?.seek(time);
    placePlayhead();
    drawNote();
}

/** Moves the playhead on both strips to where the preview is. */
function placePlayhead() {
    document.querySelectorAll("#timeline-adjust-modal [data-tla-strip]").forEach((strip) => {
        const line = strip.querySelector(".tla-playhead");
        if (!(strip instanceof HTMLElement) || !(line instanceof HTMLElement)) {
            return;
        }
        const from = Number(strip.dataset.from);
        const to = Number(strip.dataset.to);
        line.style.left = share(dialog.playhead, from, to);
        line.hidden = dialog.playhead < from || dialog.playhead > to;
        const grip = line.querySelector(".tla-playhead-grip");
        if (grip instanceof HTMLElement) {
            grip.setAttribute("aria-valuenow", String(dialog.playhead));
            grip.setAttribute("aria-valuetext", at(dialog.playhead));
            grip.dataset.tooltip = playheadTooltip();
        }
    });
}

/** Writes the line under the preview that names the keyframe it shows, when that is far from the playhead. */
function drawNote() {
    const note = document.querySelector("#timeline-adjust-modal [data-tla-note]");
    if (!(note instanceof HTMLElement)) {
        return;
    }
    const cut = dialog.cuts[dialog.selected];
    const near = cut === undefined ? [] : dialog.keyframes.get(keyOf(cut)) ?? [];
    const text = keyframeNoteText(dialog.playhead, dialog.shown, dialog.stream, near, at, NOTE_SECONDS);
    note.textContent = text;
    note.hidden = text === "";
}

/**
 * Moves the playhead and the preview to the place clicked on an empty spot of either strip, and
 * leaves every cut where it is. A click on a mark, a black screen, or a keyframe is that control's.
 * @param {MouseEvent} event
 */
function clickStrip(event) {
    const target = event.target;
    if (!(target instanceof Element) || dialog.dragged) {
        return;
    }
    const strip = target.closest("[data-tla-strip]");
    if (!(strip instanceof HTMLElement) || target.closest("button, .tla-marker, .tla-playhead-grip") !== null) {
        return;
    }
    const from = Number(strip.dataset.from);
    const to = Number(strip.dataset.to);
    const box = strip.getBoundingClientRect();
    const seconds = from + (Math.min(Math.max(event.clientX - box.left, 0), box.width) / Math.max(box.width, 1)) * (to - from);
    setPlayhead(Math.round(seconds * 1000) / 1000, false);
}

/** @param {number} seconds how far to move the playhead, back when below zero */
function stepPlayhead(seconds) {
    setPlayhead(dialog.playhead + seconds, false);
}

/** Moves the selected mark to the playhead, which stays where it is. */
function moveMarkHere() {
    if (dialog.cuts[dialog.selected] === undefined) {
        return;
    }
    const playhead = dialog.playhead;
    snapCut(dialog.selected, playhead, false, false);
    dialog.follows = false;
}

/** @param {Event} event */
function changed(event) {
    const target = event.target;
    if (target instanceof HTMLInputElement && target.dataset.tlaKeep !== undefined) {
        dialog.keeps[Number(target.dataset.tlaKeep)] = target.checked;
        draw();
        document.querySelector(`#timeline-adjust-modal [data-tla-keep="${target.dataset.tlaKeep}"]`)?.focus();
        return;
    }
    if (target instanceof HTMLInputElement && target.dataset.tlaExactSwitch !== undefined) {
        dialog.exact = target.checked;
        dialog.moved = null;
        draw();
        followMark();
        document.querySelector("#timeline-adjust-modal [data-tla-exact-switch]")?.focus();
        return;
    }
    if (target instanceof HTMLInputElement && target.name === "tla-then") {
        try {
            localStorage.setItem(THEN_KEY, target.value === "install" ? "install" : "wait");
        } catch {
            // A browser that keeps nothing asks again next time.
        }
    }
}

/**
 * Steps the focused marker: a frame with an arrow key, a second with Shift, five seconds with Page
 * Up and Page Down.
 * @param {KeyboardEvent} event
 */
function stepWithKeys(event) {
    const marker = event.target;
    const isGrip = marker instanceof HTMLElement && marker.classList.contains("tla-playhead-grip");
    if (!(marker instanceof HTMLElement) || (!marker.classList.contains("tla-marker") && !isGrip)) {
        return;
    }
    const steps = {ArrowLeft: -1, ArrowRight: 1, ArrowDown: -1, ArrowUp: 1, PageDown: -5, PageUp: 5};
    const step = steps[/** @type {keyof typeof steps} */ (event.key)];
    if (step === undefined) {
        return;
    }
    event.preventDefault();
    const size = event.key.startsWith("Page") ? 1 : (event.shiftKey ? 1 : dialog.frame);
    if (isGrip) {
        // The playhead's handle stays where it is through the step, so it keeps the focus.
        stepPlayhead(Math.round(step * size * 1000) / 1000);
        return;
    }
    const index = Number(marker.dataset.index);
    if (snaps()) {
        stepToKeyframe(index, Math.sign(step));
    } else {
        moveCut(index, dialog.cuts[index] + step * size);
    }
    document.querySelector(`#timeline-adjust-modal .tla-marker[data-index="${dialog.selected}"]`)?.focus();
}

/**
 * Starts dragging a marker on either strip.
 * @param {PointerEvent} event
 */
function startDrag(event) {
    const marker = event.target;
    if (marker instanceof HTMLElement && marker.classList.contains("tla-playhead-grip")) {
        dragPlayhead(event, marker);
        return;
    }
    if (!(marker instanceof HTMLElement) || !marker.classList.contains("tla-marker")) {
        return;
    }
    const strip = marker.closest("[data-tla-strip]");
    if (!(strip instanceof HTMLElement)) {
        return;
    }
    event.preventDefault();
    dialog.dragging = Number(marker.dataset.index);
    dialog.selected = dialog.dragging;
    const from = Number(strip.dataset.from);
    const to = Number(strip.dataset.to);
    const box = strip.getBoundingClientRect();
    const which = strip.dataset.tlaStrip;
    const key = keyOf(dialog.cuts[dialog.dragging]);
    const move = (/** @type {PointerEvent} */ moved) => {
        const seconds = from + (Math.min(Math.max(moved.clientX - box.left, 0), box.width) / Math.max(box.width, 1)) * (to - from);
        dialog.cuts[dialog.dragging] = Math.round(seconds * 1000) / 1000;
        const live = document.querySelector(`#timeline-adjust-modal [data-tla-strip="${which}"] .tla-marker[data-index="${dialog.dragging}"]`);
        if (live instanceof HTMLElement) {
            live.style.left = share(seconds, from, to);
        }
        if (which === "stretch") {
            dragReencoded(dialog.cuts[dialog.dragging], key, from, to);
        }
    };
    const end = () => {
        window.removeEventListener("pointermove", move);
        window.removeEventListener("pointerup", end);
        const index = dialog.dragging;
        dialog.dragging = -1;
        // The click that ends a drag lands on the strip, where it would move the playhead.
        dialog.dragged = true;
        window.setTimeout(() => {
            dialog.dragged = false;
        }, 0);
        snapCut(index, dialog.cuts[index], true);
        document.querySelector(`#timeline-adjust-modal .tla-marker[data-index="${dialog.selected}"]`)?.focus();
    };
    window.addEventListener("pointermove", move);
    window.addEventListener("pointerup", end);
}

/**
 * Drags the playhead by its handle on either strip. The line follows the pointer, and the preview goes
 * there once the handle is let go, because a stream that copies the video starts again at each seek.
 * @param {PointerEvent} event
 * @param {HTMLElement} grip
 */
function dragPlayhead(event, grip) {
    const strip = grip.closest("[data-tla-strip]");
    if (!(strip instanceof HTMLElement)) {
        return;
    }
    event.preventDefault();
    const from = Number(strip.dataset.from);
    const to = Number(strip.dataset.to);
    const box = strip.getBoundingClientRect();
    const line = grip.parentElement;
    let seconds = dialog.playhead;
    const move = (/** @type {PointerEvent} */ moved) => {
        seconds = Math.round((from + (Math.min(Math.max(moved.clientX - box.left, 0), box.width) / Math.max(box.width, 1)) * (to - from)) * 1000) / 1000;
        if (line instanceof HTMLElement) {
            line.style.left = share(seconds, from, to);
        }
    };
    const end = () => {
        window.removeEventListener("pointermove", move);
        window.removeEventListener("pointerup", end);
        dialog.dragged = true;
        window.setTimeout(() => {
            dialog.dragged = false;
        }, 0);
        setPlayhead(seconds, false);
        grip.focus();
    };
    window.addEventListener("pointermove", move);
    window.addEventListener("pointerup", end);
}

/**
 * The cut a place on the timeline moves: the selected cut on its own stretch, and on the whole
 * file the cut nearest the place, whose search window the place is in.
 * @param {number} seconds
 * @returns {number}
 */
function nearestCut(seconds) {
    const selected = dialog.cuts[dialog.selected];
    if (selected !== undefined && Math.abs(selected - seconds) <= STRETCH_SECONDS) {
        return dialog.selected;
    }
    let nearest = 0;
    dialog.cuts.forEach((cut, index) => {
        if (Math.abs(cut - seconds) < Math.abs(dialog.cuts[nearest] - seconds)) {
            nearest = index;
        }
    });
    return nearest;
}

/**
 * Adds a mark that bounds stretches: at the first join no mark is on yet, so a person starts where
 * a repeat usually is, or in the middle of the longest stretch when every join has one. The new
 * stretch is kept until the person clears its box.
 * @param {TimelineData} data
 */
function addTrimMark(data) {
    const taken = (/** @type {number} */ time) => dialog.cuts.some((cut) => Math.abs(cut - time) < 0.5);
    const bounds = [0, ...dialog.cuts, data.duration];
    let longest = 0;
    for (let i = 1; i + 1 < bounds.length; i++) {
        if (bounds[i + 1] - bounds[i] > bounds[longest + 1] - bounds[longest]) {
            longest = i;
        }
    }
    const place = joins().find((join) => !taken(join)) ?? Math.round((bounds[longest] + bounds[longest + 1]) / 2);
    const after = dialog.cuts.filter((cut) => cut < place).length;
    dialog.keeps.splice(after + 1, 0, dialog.keeps[after] ?? true);
    dialog.cuts.push(place);
    moveCut(dialog.cuts.length - 1, place);
}

/** Adds a cut in the middle of the longest part, with the next episode for the new part. */
async function addCut() {
    const data = dialog.data;
    if (!data) {
        return;
    }
    if (data.removes) {
        // The join's place is known once the start of the video is read, which a quick press is ahead of.
        await dialog.opened;
        if (dialog.data === data) {
            addTrimMark(data);
        }
        return;
    }
    const bounds = [0, ...dialog.cuts, data.duration];
    let longest = 0;
    for (let i = 1; i + 1 < bounds.length; i++) {
        if (bounds[i + 1] - bounds[i] > bounds[longest + 1] - bounds[longest]) {
            longest = i;
        }
    }
    const middle = Math.round((bounds[longest] + bounds[longest + 1]) / 2);
    const taken = new Set(dialog.episodes);
    const next = episodeChoices(data).map((episode) => episode.number).find((number) => !taken.has(number)) ?? Math.max(0, ...dialog.episodes) + 1;
    dialog.episodes.splice(longest + 1, 0, next);
    dialog.cuts.push(middle);
    moveCut(dialog.cuts.length - 1, middle);
}

/** Removes the selected cut, and the episode of the part after it, or the stretch after it. */
function removeCut() {
    if (dialog.cuts.length < (dialog.data?.removes ? 1 : 2)) {
        return;
    }
    dialog.cuts.splice(dialog.selected, 1);
    dialog.episodes.splice(dialog.selected + 1, 1);
    dialog.keeps.splice(dialog.selected + 1, 1);
    dialog.selected = Math.max(0, dialog.selected - 1);
    draw();
    followMark();
    void readKeyframes();
}

/** Runs the task with the person's cuts. */
async function apply() {
    const data = dialog.data;
    if (!data || dialog.applying || problem() !== "") {
        return;
    }
    dialog.applying = true;
    draw();
    const then = rememberedThen();
    const bounds = [0, ...dialog.cuts, data.duration].map((time) => Math.round(time * 1000));
    const trims = dialog.keeps.map((keep, index) => (keep ? null : [bounds[index], bounds[index + 1]])).filter((stretch) => stretch !== null);
    const exactCuts = dialog.exact === null ? {} : {exact_cuts: dialog.exact};
    const body = data.removes ? {trims_ms: trims, then, ...exactCuts} : {cuts_ms: dialog.cuts.map((cut) => Math.round(cut * 1000)), episodes: dialog.episodes, then, ...exactCuts};
    const response = data.source === "staged"
        ? await requestJson(`/ui/timeline/staged/${encodeURIComponent(String(data.staged_id))}`, {json: body})
        : await requestJson("/ui/timeline/skipped", {json: {...body, job_id: data.job_id, file_id: data.media_file_id}});
    dialog.applying = false;
    if (!response.ok) {
        draw();
        toast.error(response.message || `${data.task_label} could not be run with these ${data.marks}.`);
        return;
    }
    const jobId = Number(response.data?.data?.job_id || 0);
    close();
    const made = data.removes ? "the new file" : "the new parts";
    const placed = then === "install" ? (data.removes ? "is installed at once" : "are installed at once") : (data.removes ? "waits in Staged Files" : "wait in Staged Files");
    toast.success(`${data.task_label} runs with your ${data.marks}${jobId > 0 ? ` as task #${jobId}` : ""}, and ${made} ${placed}.`);
}

/**
 * Opens Adjust Cuts on a staged output.
 * @param {string} stagedId
 * @param {HTMLElement|null} [opener]
 */
export function openStagedTimeline(stagedId, opener = null) {
    void open(`/ui/timeline/staged/${encodeURIComponent(stagedId)}`, opener);
}

/**
 * Opens Choose Where to Cut on a file a run skipped, or with no run the last run that left a
 * timeline for the file.
 * @param {number} jobId
 * @param {number} fileId
 * @param {HTMLElement|null} [opener]
 */
export function openSkippedTimeline(jobId, fileId, opener = null) {
    const query = new URLSearchParams({job_id: String(jobId), file_id: String(fileId)});
    void open(`/ui/timeline/skipped?${query}`, opener);
}

registerActions({
    "timeline.close": () => close(),
    "timeline.move": (element) => snapCut(nearestCut(Number(element.dataset.to)), Number(element.dataset.to), false),
    "timeline.goto": () => followMark(),
    "timeline.here": () => moveMarkHere(),
    "timeline.add": () => void addCut(),
    "timeline.remove": () => removeCut(),
    "timeline.apply": () => void apply(),
});
