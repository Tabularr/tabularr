/**
 * The waveform of the Edit step of Edit Subtitles: the sound of the video as a strip above the
 * cues, with a box for each cue on it, which a person drags to change the cue's times.
 *
 * The strip is hidden until a person presses Show Waveform, because the first time the server
 * reads the whole video for it, a few seconds for an episode, and keeps it in the runtime cache.
 * It draws the video's audio track in the subtitle's language where the video has one, so the
 * sound of each video is asked for, and kept in the page, once for each language.
 *
 * A first read is shared: the page first asks which track it waits for, then asks the server to
 * read it, and the server reads it in that request or joins a read another tab already runs. How
 * far the read got and its end reach every waiting page on the video's Mercure topic. The page
 * stops waiting when the person presses Stop or Hide Waveform, closes the dialog, or leaves the
 * page, and the server stops the read, with FFmpeg, once no page waits for it.
 * The bytes it answers are one level for each hundredth of a second, on a scale of decibels.
 *
 * The view moves when the person scrolls, zooms, or moves the line under the strip, and for what
 * the Edit step asks: `moveWave()` keeps the playing video's time at its center, and `showCue()`
 * brings the box of a clicked row to its center. Both are told by the Edit step, which leaves them
 * out while Auto Scroll is off. A person who moves the view stops the following, through
 * `app/subtitle-step-follow`.
 *
 * The sound and the boxes are drawn on one track, wider than the view, which a moving view only
 * shifts, so following a playing video draws nothing again until the view nears the track's end.
 *
 * Each box sits on a row of its own when it starts before the cue on the row above ends, so
 * overlapping cues stay whole and draggable. The strip has as many rows as the whole subtitle
 * needs, one when no cue overlaps another, and they are counted when the cues change and never
 * while a box is dragged, so a drag and a scroll never change the strip's height. A drag shows its
 * times in the cue's row as it goes and is one change for the undo list when the box is let go,
 * which the Edit step takes through the handlers it gives `onStrip()`. Within the view the sound
 * stays still under the dragged box, and while the pointer is past an edge the view scrolls that
 * way, so a time out of view is reached without letting go.
 */

import {registerActions} from "app/actions";
import {postFormBeacon} from "app/csrf";
import {watchDialogRemoval} from "app/dialog-removal";
import {pushLayer} from "app/escape-layers";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {addsToSelection, ariaCommandKey, commandHeld, commandKey, opensTheMenu} from "app/key-caps";
import {addMercureTopicsFromUrl, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";
import {videoIn} from "app/player-runtime";
import {payloadOf, readProgressText} from "app/subtitle-diff";
import {glide, isFollowing, movedByPerson} from "app/subtitle-step-follow";

/** How many levels the server sends for each second of sound. */
export const RATE = 100;

/** The stretches of time the strip can show, in milliseconds, from the closest zoom out. */
export const SPANS = [3000, 5000, 8000, 12000, 20000, 30000, 45000, 60000];

/** The zoom a strip opens at, 12 seconds. */
const FIRST_ZOOM = 3;

/** How far a key moves a cue's time, in milliseconds. */
export const NUDGE = 100;

/** The shortest a drag leaves a cue, in milliseconds. */
export const SHORTEST = 100;

/** The height of a row of boxes and the gap above the boxes, in pixels. */
const LANE = 24;
const LANE_GAP = 3;

/** The height of the strip with one row of boxes, in pixels, as the stylesheet gives it. */
const VIEW_HEIGHT = 101;
const TICKS = 16;

/** How often the words and the frame that say where the view is change while it follows the video, in milliseconds. */
const TELL_EVERY = 250;

/**
 * @typedef {{start: number, end: number, text: string}} StripCue
 * @typedef {{ctrl: boolean, shift: boolean}} Mods
 * @typedef {{
 *   select: (root: HTMLElement, index: number, mods: Mods) => void,
 *   preview: (root: HTMLElement, index: number, start: number, end: number) => void,
 *   commit: (root: HTMLElement, index: number, start: number, end: number) => void,
 *   nudge: (root: HTMLElement, edge: string, by: number, total: number) => void,
 *   seek: (root: HTMLElement, ms: number) => void,
 * }} Handlers
 * @typedef {{key: string, video: number, language: string, host: HTMLElement | null, levels: Uint8Array | null, error: string,
 *   stream: number | null, progress: {read: number, total: number | null} | null, early: Record<string, unknown>[],
 *   page: string, asks: Set<AbortController>, released: boolean, stop: () => void}} Sound `host` is the
 *   strip that waits for the sound, and null once the sound came, so no closed dialog is kept with it
 * @typedef {{zoom: number, start: number}} View
 * @typedef {{from: number, to: number, total: number, span: number, width: number}} Track the stretch
 *   of time drawn, in milliseconds, with the time and the width in pixels of the view it was drawn for
 * @typedef {{index: number, edge: string, x: number, at: number, grabbed: number, start: number, end: number,
 *   moved: boolean, frame: number, now: number, hold: {again: () => void, stop: () => void}}} Drag where the
 *   pointer was pressed and is, the time it was pressed at, the cue's times then, the frame that scrolls
 *   past the edge, and the hold on the pointer
 * @typedef {{root: HTMLElement, key: string, cues: StripCue[], selected: Set<number>, playing: Set<number>, lanes: number[],
 *   track: Track | null, ms: number | null, aim: number | null, told: number, drag: Drag | null}} Strip
 *   `ms` is the video's time as the Edit step told it last, and `aim` where a following view aims
 */

/** @type {Map<string, Sound>} the sound of each video, by its media file and the subtitle's language */
const sounds = new Map();

/** @type {Map<string, View>} where each subtitle's strip looks, by its key */
const views = new Map();

/** @type {WeakMap<HTMLElement, Strip>} */
const strips = new WeakMap();

/** Whether a person showed the waveform, which lasts while the page is open. */
let shown = false;

/**
 * A new name for one wait of this page for a read, so the server knows when no page waits, and a
 * request the page sent before it stopped waiting cannot make that wait begin again.
 *
 * @returns {string}
 */
export function waitName() {
    return typeof crypto !== "undefined" && typeof crypto.randomUUID === "function"
        ? crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
}

/** The route a page stops waiting through. */
const RELEASE_URL = "/ui/subtitles/waveform/release";

/** @type {Handlers | null} */
let handlers = null;

/** @param {Handlers} given the Edit step's own handling of a selection, a drag, and a seek */
export function onStrip(given) {
    handlers = given;
}

/** Forgets every sound and view, for the tests. */
export function resetStrip() {
    sounds.forEach((sound) => sound.stop());
    sounds.clear();
    views.clear();
    shown = false;
}

/**
 * The row of boxes each cue sits on: the first row that is free when the cue starts, so a cue that
 * starts before the cue on the first row ends goes on the second row, a third cue at once on a
 * third, and every box stays whole and draggable however many cues overlap.
 *
 * @param {StripCue[]} cues sorted by start
 * @returns {number[]}
 */
export function cueRows(cues) {
    /** @type {number[]} where the last cue on each row ends */
    const ends = [];
    return cues.map((cue) => {
        const free = ends.findIndex((end) => cue.start >= end);
        const row = free === -1 ? ends.length : free;
        ends[row] = cue.end;
        return row;
    });
}

/** The level drawn as no height, in decibels below full scale. */
const FLOOR_DB = -42;

/** How much faster the height grows near the top than at the floor. */
const GROWTH = 1.7;

/**
 * The height a level is drawn at, from 0 to 1. A kept level runs from 60 dB below full scale at 0
 * to full scale at 1, and the strip draws nothing up to 42 dB below full scale and grows the
 * height faster near the top, so speech stands out over music and a loud scene keeps its shape.
 * The kept levels stay as they are, so a waveform already kept draws this way with nothing read
 * again.
 *
 * @param {number} level from 0 to 1, as {@link levelAt} gives it
 * @returns {number}
 */
export function heightAt(level) {
    const db = -60 + level * 60;
    return Math.pow(Math.min(1, Math.max(0, (db - FLOOR_DB) / -FLOOR_DB)), GROWTH);
}

/**
 * The loudest level from one time to another, from 0 for silence to 1 for full scale.
 *
 * @param {Uint8Array} levels
 * @param {number} from in milliseconds
 * @param {number} to in milliseconds
 * @returns {number}
 */
export function levelAt(levels, from, to) {
    const first = Math.max(0, Math.floor(from * RATE / 1000));
    const last = Math.min(levels.length - 1, Math.floor(to * RATE / 1000));
    let loudest = 0;
    for (let at = first; at <= last; at++) {
        loudest = Math.max(loudest, levels[at]);
    }
    return loudest / 255;
}

/**
 * The time a strip shows at a zoom, never more than the whole sound.
 *
 * @param {number} zoom an index into SPANS
 * @param {number} total the length of the sound in milliseconds
 * @returns {number}
 */
export function spanAt(zoom, total) {
    return Math.max(1000, Math.min(SPANS[zoom], total));
}

/**
 * A start that keeps the view inside the sound.
 *
 * @param {number} start
 * @param {number} span
 * @param {number} total
 * @returns {number}
 */
export function clampStart(start, span, total) {
    return Math.max(0, Math.min(start, Math.max(0, total - span)));
}

/**
 * The times a drag gives a cue: an edge moves alone and never past the other edge, the middle
 * moves both, no time goes below 0, and no time goes past the end of the sound, though a cue
 * already past it is not pulled back.
 *
 * @param {{start: number, end: number}} cue the times when the drag began
 * @param {string} edge "start", "end", or "" for the middle
 * @param {number} by milliseconds, later when positive
 * @param {number} [total] the length of the sound in milliseconds
 * @returns {{start: number, end: number}}
 */
export function dragged(cue, edge, by, total = Infinity) {
    const ms = Math.round(by);
    const last = Math.max(total, cue.end);
    if (edge === "start") {
        return {start: Math.max(0, Math.min(cue.end - SHORTEST, cue.start + ms)), end: cue.end};
    }
    if (edge === "end") {
        return {start: cue.start, end: Math.max(cue.start + SHORTEST, Math.min(last, cue.end + ms))};
    }
    const move = Math.max(-cue.start, Math.min(last - cue.end, ms));
    return {start: cue.start + move, end: cue.end + move};
}

/**
 * Draws the strip of the Edit step for a subtitle's cues, once a person showed it.
 *
 * @param {HTMLElement} root the modal
 * @param {string} key the subtitle
 * @param {StripCue[]} cues sorted by start
 * @param {Set<number>} selected
 */
export function paintWave(root, key, cues, selected) {
    const host = root.querySelector("[data-edit-wave]");
    const toggle = root.querySelector("[data-edit-wave-toggle]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    paintToggle(toggle);
    host.hidden = !shown;
    const known = strips.get(host);
    // A copy, because a drag moves its box before the Edit step takes the change.
    // The rows of boxes stay while a box is dragged.
    const lanes = known?.drag && known.lanes.length === cues.length ? known.lanes : cueRows(cues);
    const strip = {root, key, cues: cues.map((cue) => ({...cue})), selected, playing: known?.playing ?? new Set(), lanes, track: null, ms: known?.ms ?? null, aim: known?.aim ?? null, told: 0, drag: known?.drag ?? null};
    strips.set(host, strip);
    // A step drawn again moves the strip in the page, which takes the pointer from a held box.
    strip.drag?.hold.again();
    if (!shown) {
        return;
    }
    build(host);
    const sound = soundOf(host);
    if (sound.levels === null) {
        paintNote(host, sound.error !== "" ? sound.error : readingText(sound), sound.error === "");
        return;
    }
    paintNote(host, "", false);
    drawSoon(host);
}

/** @type {WeakSet<HTMLElement>} the strips whose drawing waits for the Edit step to finish drawing */
const waiting = new WeakSet();

/**
 * Draws the strip once the Edit step has finished drawing its rows again. While it draws them, the
 * strip can measure a width it has only for that moment, and the width is back before the page is
 * painted, so no size change would ever draw the strip again.
 *
 * @param {HTMLElement} host
 */
function drawSoon(host) {
    if (waiting.has(host)) {
        return;
    }
    waiting.add(host);
    setTimeout(() => {
        waiting.delete(host);
        draw(host);
    }, 0);
}

/**
 * Shows the selection on the boxes after a click selected rows.
 *
 * @param {HTMLElement} root
 * @param {Set<number>} selected
 */
export function paintWaveSelection(root, selected) {
    const host = root.querySelector("[data-edit-wave]");
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    if (!(host instanceof HTMLElement) || !strip) {
        return;
    }
    strip.selected = selected;
    host.querySelectorAll("[data-wave-cue]").forEach((box) => {
        box.classList.toggle("is-selected", selected.has(Number(/** @type {HTMLElement} */ (box).dataset.waveCue)));
    });
}

/**
 * Marks the boxes of the cues being spoken, which the selection never changes with.
 *
 * @param {HTMLElement} root
 * @param {number[]} playing
 */
export function paintWavePlaying(root, playing) {
    const host = root.querySelector("[data-edit-wave]");
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    if (!(host instanceof HTMLElement) || !strip) {
        return;
    }
    strip.playing = new Set(playing);
    host.querySelectorAll("[data-wave-cue]").forEach((box) => {
        box.classList.toggle("is-playing", strip.playing.has(Number(/** @type {HTMLElement} */ (box).dataset.waveCue)));
    });
}

/**
 * Whether a person holds a box of the strip.
 *
 * @param {HTMLElement} root
 * @returns {boolean}
 */
export function isDraggingBox(root) {
    const host = root.querySelector("[data-edit-wave]");
    return host instanceof HTMLElement && (strips.get(host)?.drag ?? null) !== null;
}

/**
 * Keeps a box a person holds on its own cue when a change reaches the list during the drag, such as a
 * typed time that is taken as its text box loses the focus to the strip. The Edit step tells it before
 * it draws the rows again. A change that leaves no cue to hold, such as an undo, ends the drag, and the
 * cue keeps the times the change gives it.
 *
 * @param {HTMLElement} root
 * @param {StripCue[]} cues the cues after the change, sorted by start
 * @param {Map<number, number> | null} moved the place each cue went to, or null when the cues are others now
 */
export function keepDraggedCue(root, cues, moved) {
    const host = root.querySelector("[data-edit-wave]");
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    const drag = strip?.drag;
    if (!(host instanceof HTMLElement) || !strip || !drag) {
        return;
    }
    const index = moved?.get(drag.index);
    if (moved === null || index === undefined || cues.length !== strip.cues.length) {
        cancelDrag(host);
        return;
    }
    const lanes = [...strip.lanes];
    moved.forEach((to, from) => {
        lanes[to] = strip.lanes[from];
    });
    strip.lanes = lanes;
    strip.cues = cues.map((cue) => ({...cue}));
    Object.assign(drag, {index, start: cues[index].start, end: cues[index].end});
}

/**
 * Moves the playhead to the video's time, and the view with it: while the view follows the playing
 * video, the playhead stays at its center, except where the sound starts or ends, and a view that is
 * only shown the time moves when the playhead is out of it.
 *
 * @param {HTMLElement} root
 * @param {number} ms the video's time
 * @param {import("app/subtitle-step-follow").How} how
 * @param {number} dt the time since the last frame, in milliseconds
 */
export function moveWave(root, ms, how, dt) {
    const host = root.querySelector("[data-edit-wave]");
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    if (!(host instanceof HTMLElement) || !strip) {
        return;
    }
    strip.ms = ms;
    const levels = levelsOf(host);
    if (!shown || !levels) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    const centered = clampStart(ms - span / 2, span, total);
    if (how === "follow") {
        // A view that was elsewhere glides to the playhead, and one further away jumps there.
        const per = span / Math.max(1, strip.track?.width ?? 1);
        const off = at.start - clampStart(strip.aim ?? centered, span, total);
        at.start = centered + (Math.abs(off) > 2 * span ? 0 : glide(off / per, dt) * per);
        strip.aim = ms - span / 2;
        show(host, true);
        return;
    }
    const out = how === "show" && (ms < at.start || ms > at.start + span);
    at.start = out ? centered : at.start;
    if (out || strip.aim !== null) {
        // A view that stopped following says exactly where it stopped.
        strip.aim = null;
        show(host);
        return;
    }
    paintPlayhead(host);
}

/**
 * Brings the box of a cue to the center of the view when it is out of view or partly out of view,
 * and the start of a cue longer than the view near its left edge.
 *
 * @param {HTMLElement} root
 * @param {number} index
 */
export function showCue(root, index) {
    const host = root.querySelector("[data-edit-wave]");
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    const levels = host instanceof HTMLElement ? levelsOf(host) : null;
    const cue = strip?.cues[index];
    if (!(host instanceof HTMLElement) || !shown || !strip || !levels || !cue) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    const from = Math.min(cue.start, cue.end);
    const to = Math.max(cue.start, cue.end);
    if (from >= at.start && to <= at.start + span) {
        return;
    }
    moveView(host, strip, to - from > span ? from - span / 10 : (from + to - span) / 2, span, total);
}

/** @param {Element | null} toggle */
function paintToggle(toggle) {
    if (!(toggle instanceof HTMLElement)) {
        return;
    }
    toggle.setAttribute("aria-pressed", String(shown));
    toggle.classList.toggle("is-active", shown);
    const label = toggle.querySelector("[data-edit-wave-label]");
    if (label) {
        label.textContent = shown ? "Hide Waveform" : "Show Waveform";
    }
}

/**
 * The sound of the strip's video, which it asks the server for once. A strip that takes the place of
 * the one that asked, such as of another subtitle of the same video, waits for the same answer.
 *
 * @param {HTMLElement} host
 * @returns {Sound}
 */
function soundOf(host) {
    const video = Number(host.dataset.videoId || 0);
    const language = host.dataset.language ?? "";
    const key = `${video}:${language}`;
    const known = sounds.get(key);
    if (known) {
        known.host = waits(known) ? host : null;
        return known;
    }
    /** @type {Sound} */
    const sound = {key, video, language, host, levels: null, error: "", stream: null, progress: null, early: [], page: waitName(), asks: new Set(), released: false, stop: () => {}};
    sounds.set(key, sound);
    follow(sound, host);
    void ask(sound);
    return sound;
}

/**
 * Listens on the video's topic while the page waits for its sound: progress and the end of the
 * read of its track, and a reopened stream, after which the page asks again, because an end
 * sent while live updates were down reached nobody, and a read whose process ended without one
 * starts again. The page also stops waiting when its strip leaves the dialog.
 *
 * @param {Sound} sound
 * @param {HTMLElement} host the strip that asks
 */
function follow(sound, host) {
    const topicKey = `waveform:${sound.key}`;
    const url = host.dataset.mercureUrl ?? "";
    if (url !== "") {
        addMercureTopicsFromUrl(topicKey, url);
    }
    const events = /** @type {Record<string, string>} */ (/** @type {any} */ (window).mediaUiBootstrap?.mercure?.events || {});
    const offProgress = onMercureEvent(events.WAVEFORM_READ_PROGRESS || "subtitles.waveform.read.progress", (frame) => heard(sound, payloadOf(frame)));
    const offEnded = onMercureEvent(events.WAVEFORM_READ_ENDED || "subtitles.waveform.read.ended", (frame) => heard(sound, payloadOf(frame)));
    const offOpen = onMercureOpen(() => {
        if (waits(sound) && sound.stream !== null) {
            void ask(sound);
        }
    });
    let observer = watchDialogRemoval(() => sound.host, () => release(sound));
    sound.stop = () => {
        offProgress();
        offEnded();
        offOpen();
        observer?.disconnect();
        observer = null;
        if (url !== "") {
            removeMercureTopics(topicKey);
        }
    };
}

/**
 * @param {Sound} sound
 * @returns {boolean} whether the page still waits for the sound
 */
function waits(sound) {
    return !sound.released && sound.levels === null && sound.error === "";
}

/**
 * The levels of the strip's sound once they arrived, or null, without asking for them.
 *
 * @param {HTMLElement} host
 * @returns {Uint8Array | null}
 */
function levelsOf(host) {
    return sounds.get(`${Number(host.dataset.videoId || 0)}:${host.dataset.language ?? ""}`)?.levels ?? null;
}

/**
 * Asks the server for the sound, which answers it when it is kept, and otherwise answers which
 * track the page waits for, and starts a read of it in the background when none runs.
 *
 * @param {Sound} sound
 */
async function ask(sound) {
    const abort = new AbortController();
    sound.asks.add(abort);
    const query = new URLSearchParams({media_file_id: String(sound.video), language: sound.language, page: sound.page});
    try {
        const response = await fetch(`/ui/subtitles/waveform?${query}`, {headers: {Accept: "application/octet-stream"}, signal: abort.signal});
        if (!waits(sound)) {
            return;
        }
        if (response.status === 200) {
            sound.levels = new Uint8Array(await response.arrayBuffer());
            sound.stop();
        } else if (response.status === 202) {
            // The answer has come, so its JSON is read from it rather than asked for again.
            const answer = await requestJson("", {}, async () => response);
            const data = answer.data?.data ?? {};
            sound.stream = Number(data.audio_stream);
            sound.progress = {read: Number(data.read_minutes || 0), total: typeof data.total_minutes === "number" ? data.total_minutes : null};
            const early = sound.early.splice(0);
            early.forEach((frame) => heard(sound, frame));
        } else if (response.status !== 204) {
            const answer = await requestJson("", {}, async () => response);
            // The server's own words, such as for a video with no audio track, else the usual ones.
            const said = answer.data?.error?.message;
            fail(sound, response.status === 422 && typeof said === "string" ? said : "");
        }
    } catch {
        if (!abort.signal.aborted) {
            fail(sound, "");
        }
    } finally {
        sound.asks.delete(abort);
        repaint(sound);
    }
}

/**
 * Takes an event of the video's topic: how far the read of the page's track got, or its end,
 * which asks for the kept sound or says that it could not be read. An event that arrives before
 * the page knows its track waits for that answer.
 *
 * @param {Sound} sound
 * @param {Record<string, unknown> | null} payload
 */
function heard(sound, payload) {
    if (!payload || Number(payload.media_file_id) !== sound.video || !waits(sound)) {
        return;
    }
    if (sound.stream === null) {
        sound.early.push(payload);
        return;
    }
    if (Number(payload.audio_stream) !== sound.stream) {
        return;
    }
    if (typeof payload.read_minutes === "number") {
        sound.progress = {read: payload.read_minutes, total: typeof payload.total_minutes === "number" ? payload.total_minutes : null};
        repaint(sound);
    } else if (payload.read === true) {
        void ask(sound);
    } else if (payload.read === false) {
        fail(sound, "");
        repaint(sound);
    }
}

/**
 * @param {Sound} sound
 * @param {string} message the server's own words, or "" for the usual ones
 */
function fail(sound, message) {
    // Kept until the person presses Show Waveform again, which asks again.
    sound.error = message !== "" ? message : "Tabularr could not read the sound of this video.";
    sound.stop();
}

/**
 * Stops waiting for the sound, as Stop, Hide Waveform, a closed dialog, and a page that is left
 * do, so the server stops a read no other page waits for, and forgets it, so Show Waveform asks
 * again.
 *
 * @param {Sound} sound
 */
function release(sound) {
    if (sound.released) {
        return;
    }
    const waited = waits(sound);
    sound.released = true;
    sound.stop();
    sound.asks.forEach((abort) => abort.abort());
    if (sounds.get(sound.key) === sound) {
        sounds.delete(sound.key);
    }
    if (waited) {
        postFormBeacon(RELEASE_URL, {media_file_id: sound.video, page: sound.page});
    }
}

/** @param {Sound} sound */
function repaint(sound) {
    const strip = sound.host ? strips.get(sound.host) : undefined;
    if (sound.host?.isConnected && strip && sounds.get(sound.key) === sound) {
        paintWave(strip.root, strip.key, strip.cues, strip.selected);
    }
}

/**
 * What the strip says while the page waits for the read: that it reads, and how far it got.
 *
 * @param {Sound} sound
 * @returns {string}
 */
function readingText(sound) {
    const progress = sound.progress;
    return "Tabularr is reading the sound of the video." + (progress && sound.stream !== null ? " " + readProgressText(progress.read, progress.total) : "");
}

/**
 * Builds the strip's parts once; the strip is kept when step 2 is drawn again.
 *
 * @param {HTMLElement} host
 */
function build(host) {
    if (host.dataset.waveBuilt !== undefined) {
        return;
    }
    host.dataset.waveBuilt = "";
    const held = ariaCommandKey();
    host.innerHTML = "<div class=\"sm-wave-bar\"><span class=\"sm-wave-range\" data-wave-range></span>"
        + `<span class="sm-wave-zoom"><button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.wave-zoom" data-step="1" aria-label="Zoom out" data-tooltip="Zoom out (the minus key, or ${commandKey()} and the mouse wheel)">${iconHtml("zoom-out")}</button>`
        + "<span class=\"sm-wave-span\" data-wave-span></span>"
        + `<button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.wave-zoom" data-step="-1" aria-label="Zoom in" data-tooltip="Zoom in (the plus key, or ${commandKey()} and the mouse wheel)">${iconHtml("zoom-in")}</button></span></div>`
        + "<div class=\"sm-wave-view\" data-wave-view tabindex=\"0\" role=\"group\" aria-label=\"Waveform of the video with a box for each cue\""
        + ` aria-keyshortcuts="ArrowLeft ArrowRight Shift+ArrowLeft Shift+ArrowRight ${held}+ArrowLeft ${held}+ArrowRight ${held}+Shift+ArrowLeft ${held}+Shift+ArrowRight Plus Minus"`
        + " data-tooltip=\"Drag a cue's edge to change its start or end, or its middle to move it\">"
        + "<div class=\"sm-wave-track\" data-wave-track><canvas data-wave-canvas aria-hidden=\"true\"></canvas><div class=\"sm-wave-cues\" data-wave-cues></div></div>"
        + "<div class=\"sm-wave-playhead\" data-wave-playhead hidden></div><p class=\"sm-wave-note\" data-wave-note hidden></p></div>"
        + "<div class=\"sm-wave-over\" data-wave-over aria-hidden=\"true\"><canvas data-wave-overview></canvas><div class=\"sm-wave-window\" data-wave-window></div></div>";
    listen(host);
    new ResizeObserver(() => {
        if (shown && levelsOf(host)) {
            draw(host);
        }
    }).observe(host);
}

/**
 * @param {HTMLElement} host
 * @param {string} text the reading or the error, or "" for none
 * @param {boolean} stoppable whether the note offers Stop, while the sound is read
 */
function paintNote(host, text, stoppable) {
    const note = host.querySelector("[data-wave-note]");
    if (note instanceof HTMLElement) {
        const words = document.createElement("span");
        words.textContent = text;
        note.replaceChildren(words);
        if (stoppable) {
            const stop = document.createElement("button");
            stop.type = "button";
            stop.className = "btn btn--xs";
            stop.dataset.action = "subtitles.wave-stop";
            stop.dataset.tooltip = "Stops reading the sound of the video and hides the waveform";
            stop.textContent = "Stop";
            note.append(" ", stop);
        }
        note.hidden = text === "";
    }
    host.classList.toggle("is-reading", text !== "");
}

/**
 * The view of the strip's subtitle, opened at the first selected cue the first time.
 *
 * @param {Strip} strip
 * @param {number} total
 * @returns {View}
 */
function viewOf(strip, total) {
    let view = views.get(strip.key);
    if (!view) {
        const first = Math.min(...strip.selected, Infinity);
        const cue = strip.cues[Number.isFinite(first) ? first : 0];
        const span = spanAt(FIRST_ZOOM, total);
        view = {zoom: FIRST_ZOOM, start: clampStart(cue ? cue.start - span / 4 : 0, span, total)};
        views.set(strip.key, view);
    }
    return view;
}

/**
 * Draws the sound and the boxes on the track, which reaches half a view past either side of the
 * view, the playhead, and the line under the strip.
 *
 * @param {HTMLElement} host
 */
function draw(host) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    const view = host.querySelector("[data-wave-view]");
    if (!strip || !levels || !(view instanceof HTMLElement)) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    at.start = clampStart(at.start, span, total);
    const rows = strip.lanes.reduce((most, lane) => Math.max(most, lane + 1), 1);
    const boxes = rows * LANE + (rows - 1) * LANE_GAP;
    const holder = host.querySelector("[data-wave-cues]");
    if (holder instanceof HTMLElement) {
        holder.style.height = `${boxes}px`;
    }
    view.style.setProperty("--sm-wave-height", `${VIEW_HEIGHT + (rows - 1) * (LANE + LANE_GAP)}px`);
    const width = view.clientWidth;
    const track = {from: Math.max(0, at.start - span / 2), to: Math.min(total, at.start + span * 1.5), total, span, width};
    strip.track = track;
    const css = getComputedStyle(view);
    const ink = css.getPropertyValue("--sm-wave-ink");
    const canvas = host.querySelector("[data-wave-canvas]");
    if (canvas instanceof HTMLCanvasElement && width > 0) {
        canvas.style.width = `${(track.to - track.from) / span * width}px`;
        paintSound(canvas, levels, track.from, track.to, strip.cues, {ticks: span, ink, band: css.getPropertyValue("--sm-wave-band"), muted: css.getPropertyValue("--sm-wave-tick"), boxes: boxes + 6});
    }
    paintBoxes(host, strip);
    paintOverview(host, levels, ink);
    const shownSpan = host.querySelector("[data-wave-span]");
    if (shownSpan) {
        shownSpan.textContent = `${span / 1000} seconds`;
    }
    place(host, strip, at, false);
}

/** @type {WeakMap<HTMLCanvasElement, {levels: Uint8Array, look: string}>} what each line under a strip was drawn with */
const overviews = new WeakMap();

/**
 * Draws the line under the strip, which shows the whole sound, so it is drawn again only when its
 * size, its color, or the sound changed.
 *
 * @param {HTMLElement} host
 * @param {Uint8Array} levels
 * @param {string} ink
 */
function paintOverview(host, levels, ink) {
    const over = host.querySelector("[data-wave-overview]");
    if (!(over instanceof HTMLCanvasElement)) {
        return;
    }
    const look = `${over.clientWidth} ${over.clientHeight} ${window.devicePixelRatio || 1} ${ink}`;
    const drawn = overviews.get(over);
    if (drawn?.levels === levels && drawn.look === look) {
        return;
    }
    overviews.set(over, {levels, look});
    paintSound(over, levels, 0, levels.length * 1000 / RATE, [], {ticks: 0, ink, band: "", muted: "", boxes: 0});
}

/**
 * Shows where the view is now: the track shifts under it where the track reaches that far, and is
 * drawn again where it does not.
 *
 * @param {HTMLElement} host
 * @param {boolean} [following] whether the view follows the playing video, a frame at a time
 */
function show(host, following = false) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    const view = host.querySelector("[data-wave-view]");
    if (!strip || !levels || !(view instanceof HTMLElement)) {
        return;
    }
    const track = strip.track;
    const at = viewOf(strip, levels.length * 1000 / RATE);
    const span = spanAt(at.zoom, levels.length * 1000 / RATE);
    if (track === null || track.span !== span || track.width !== view.clientWidth || at.start < track.from || (at.start + span > track.to && track.to < track.total)) {
        draw(host);
        return;
    }
    place(host, strip, at, following);
}

/**
 * Puts the track, the playhead, the frame on the line under the strip, and the words that say which
 * time shows where the view is. The frame and the words keep their place for a moment while the view
 * follows the video, because the words would change too fast to read.
 *
 * @param {HTMLElement} host
 * @param {Strip} strip
 * @param {View} at
 * @param {boolean} following
 */
function place(host, strip, at, following) {
    const track = strip.track;
    const line = host.querySelector("[data-wave-track]");
    if (track === null || !(line instanceof HTMLElement)) {
        return;
    }
    const by = (track.from - at.start) / track.span * track.width;
    line.style.transform = `translateX(${following ? by.toFixed(2) : Math.round(by)}px)`;
    paintPlayhead(host);
    const now = performance.now();
    if (following && now - strip.told < TELL_EVERY) {
        return;
    }
    strip.told = now;
    const frame = host.querySelector("[data-wave-window]");
    if (frame instanceof HTMLElement) {
        frame.style.left = `${at.start / track.total * 100}%`;
        frame.style.width = `${Math.max(track.span / track.total * 100, 0.5)}%`;
    }
    const range = host.querySelector("[data-wave-range]");
    if (range) {
        const words = range.firstChild ?? range.appendChild(document.createTextNode(""));
        // New words in the same text node wake nobody who watches the page for what is added to it.
        words.nodeValue = `${clock(at.start)} to ${clock(at.start + track.span)}`;
    }
}

/**
 * @param {HTMLCanvasElement} canvas
 * @param {Uint8Array} levels
 * @param {number} from
 * @param {number} to
 * @param {StripCue[]} cues
 * @param {{ticks: number, ink: string, band: string, muted: string, boxes: number}} look `ticks` is the
 *   time the view shows, which the marks of the ruler are spaced by, or 0 for no ruler
 */
function paintSound(canvas, levels, from, to, cues, look) {
    const ratio = window.devicePixelRatio || 1;
    const width = canvas.clientWidth;
    const height = canvas.clientHeight;
    canvas.width = Math.round(width * ratio);
    canvas.height = Math.round(height * ratio);
    const pen = canvas.getContext("2d");
    if (!pen || width === 0) {
        return;
    }
    pen.scale(ratio, ratio);
    const per = (to - from) / width;
    const top = look.ticks > 0 ? TICKS : 1;
    const room = Math.max(4, height - top - look.boxes - 2);
    if (look.band !== "") {
        // The cues are faint bands behind the sound, so a gap reads as a gap.
        pen.fillStyle = look.band;
        pen.globalAlpha = 0.12;
        for (const cue of cues) {
            const left = (cue.start - from) / per;
            const right = (cue.end - from) / per;
            if (right > 0 && left < width) {
                pen.fillRect(left, top, Math.max(1, right - left), room);
            }
        }
        pen.globalAlpha = 1;
    }
    pen.fillStyle = look.ink;
    const middle = top + room / 2;
    for (let x = 0; x < width; x++) {
        const half = Math.max(0.5, heightAt(levelAt(levels, from + x * per, from + (x + 1) * per)) * room / 2);
        pen.fillRect(x, middle - half, 1, half * 2);
    }
    if (look.ticks === 0) {
        return;
    }
    pen.fillStyle = look.muted;
    pen.font = "10px ui-monospace, monospace";
    const step = look.ticks > 30000 ? 5000 : look.ticks > 10000 ? 2000 : 1000;
    for (let ms = Math.ceil(from / step) * step; ms < to; ms += step) {
        const x = (ms - from) / per;
        pen.fillRect(x, 0, 1, 4);
        pen.fillText(rulerLabel(ms), x + 3, TICKS - 3);
    }
}

/**
 * Draws a box for each cue the track reaches, on its row, with the selected ones, the ones being
 * spoken, and the one a person drags marked.
 *
 * @param {HTMLElement} host
 * @param {Strip} strip
 */
function paintBoxes(host, strip) {
    const holder = host.querySelector("[data-wave-cues]");
    const track = strip.track;
    if (!(holder instanceof HTMLElement) || track === null) {
        return;
    }
    const x = (/** @type {number} */ ms) => (ms - track.from) / track.span * track.width;
    const last = x(track.to);
    const dragged = strip.drag?.moved ? strip.drag.index : -1;
    const parts = [];
    strip.cues.forEach((cue, index) => {
        const left = x(cue.start);
        const right = x(cue.end);
        if (right < -8 || left > last + 8) {
            return;
        }
        const number = index + 1;
        const wide = right - left > 34;
        const text = cue.text.replace(/\s*\n\s*/g, " ").replace(/[&<>"]/g, (c) => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;"})[c] ?? c);
        parts.push(`<div class="sm-wave-cue${strip.selected.has(index) ? " is-selected" : ""}${strip.playing.has(index) ? " is-playing" : ""}${index === dragged ? " is-dragged" : ""}" data-wave-cue="${index}"`
            + ` style="left:${left.toFixed(1)}px;width:${Math.max(3, right - left).toFixed(1)}px;top:${strip.lanes[index] * (LANE + LANE_GAP)}px"`
            + ` data-tooltip="Cue ${number}, ${clock(cue.start)} to ${clock(cue.end)}">`
            + (wide ? `<span class="sm-wave-cue-text"><b>${number}</b> <bdi>${text}</bdi></span>` : "")
            + "<i class=\"sm-wave-edge sm-wave-edge--start\" data-wave-edge=\"start\"></i><i class=\"sm-wave-edge sm-wave-edge--end\" data-wave-edge=\"end\"></i></div>");
    });
    holder.innerHTML = parts.join("");
}

/**
 * Puts the playhead at the video's time while it is in view.
 *
 * @param {HTMLElement} host
 */
function paintPlayhead(host) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    const head = host.querySelector("[data-wave-playhead]");
    const view = host.querySelector("[data-wave-view]");
    const player = strip?.root.querySelector("[data-step-player]") ?? null;
    const video = player === null ? null : videoIn(player);
    if (!strip || !levels || !(head instanceof HTMLElement) || !(view instanceof HTMLElement)) {
        return;
    }
    const at = viewOf(strip, levels.length * 1000 / RATE);
    const span = spanAt(at.zoom, levels.length * 1000 / RATE);
    const ms = video instanceof HTMLVideoElement ? strip.ms ?? video.currentTime * 1000 : -1;
    const left = (ms - at.start) / span * view.clientWidth;
    const hidden = ms < 0 || left < 0 || left > view.clientWidth;
    if (head.hidden !== hidden) {
        // Writing the same value counts as a change to whoever watches the page, in every frame.
        head.hidden = hidden;
    }
    if (!hidden) {
        head.style.transform = `translateX(${left.toFixed(2)}px)`;
    }
}

/**
 * The time at a point of the view.
 *
 * @param {HTMLElement} host
 * @param {number} clientX
 * @returns {number}
 */
function timeAt(host, clientX) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    const view = host.querySelector("[data-wave-view]");
    if (!strip || !levels || !(view instanceof HTMLElement)) {
        return 0;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    return at.start + across(view, clientX) / Math.max(1, view.clientWidth) * spanAt(at.zoom, total);
}

/**
 * How far a pointer is from the left edge of the view, in pixels, inside its border.
 *
 * @param {HTMLElement} view
 * @param {number} clientX
 * @returns {number}
 */
function across(view, clientX) {
    return clientX - view.getBoundingClientRect().left - view.clientLeft;
}

/**
 * Moves the view because a person asked for another place, which stops it from following the video.
 *
 * @param {HTMLElement} host
 * @param {Strip} strip
 * @param {number} start
 * @param {number} span
 * @param {number} total
 */
function moveView(host, strip, start, span, total) {
    const at = viewOf(strip, total);
    const to = clampStart(start, span, total);
    if (to === at.start) {
        return;
    }
    at.start = to;
    movedByPerson(strip.root);
    show(host);
}

/**
 * Zooms the strip by one step, keeping the time at `anchor` where it is on the view. A view that
 * follows the video keeps its center, where the playhead is, and goes on following.
 *
 * @param {HTMLElement} host
 * @param {number} by 1 to zoom out, -1 to zoom in
 * @param {number | null} anchor the time to keep in place, or null for the middle
 */
function zoom(host, by, anchor) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    if (!strip || !levels) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const before = spanAt(at.zoom, total);
    const keep = isFollowing(strip.root) ? at.start + before / 2 : anchor ?? at.start + before / 2;
    const share = (keep - at.start) / before;
    at.zoom = Math.max(0, Math.min(SPANS.length - 1, at.zoom + by));
    const after = spanAt(at.zoom, total);
    at.start = clampStart(keep - share * after, after, total);
    strip.aim = null;
    draw(host);
}

/**
 * Scrolls the strip by a share of what it shows.
 *
 * @param {HTMLElement} host
 * @param {number} share
 */
function scroll(host, share) {
    const strip = strips.get(host);
    const levels = levelsOf(host);
    if (!strip || !levels) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    moveView(host, strip, at.start + span * share, span, total);
}

/** How fast a drag past the edge scrolls, in views a second: at the edge, for each pixel past it, and at most. */
const PAST_SPEED = 0.3;
const PAST_GROWTH = 1 / 60;
const PAST_MOST = 4;

/**
 * How far past an edge of the view the pointer of a drag is, in pixels: below 0 past the left one,
 * above 0 past the right one, and 0 inside the view.
 *
 * @param {HTMLElement} view
 * @param {Drag} drag
 * @returns {number}
 */
function pastEdge(view, drag) {
    const x = across(view, drag.at);
    return x < 0 ? x : Math.max(0, x - view.clientWidth);
}

/**
 * Gives the dragged cue the times its pointer asks for, shows them in its row, and draws its box.
 * A pointer past an edge counts as on that edge, so what it drags stays there.
 *
 * @param {HTMLElement} host
 * @param {Strip} strip
 * @param {Drag} drag
 * @param {number} total
 */
function dragTo(host, strip, drag, total) {
    const view = /** @type {HTMLElement} */ (host.querySelector("[data-wave-view]"));
    const at = viewOf(strip, total);
    const x = Math.max(0, Math.min(view.clientWidth, across(view, drag.at)));
    const time = at.start + x / Math.max(1, view.clientWidth) * spanAt(at.zoom, total);
    const times = dragged(drag, drag.edge, time - drag.grabbed, total);
    strip.cues[drag.index] = {...strip.cues[drag.index], ...times};
    paintBoxes(host, strip);
    handlers?.preview(strip.root, drag.index, times.start, times.end);
}

/**
 * Scrolls the view for as long as the pointer of a drag is past its edge, faster the further out it
 * is, until it comes back, the box is let go, or the view or the dragged edge can go no further.
 *
 * @param {HTMLElement} host
 * @param {Drag} drag
 */
function scrollPast(host, drag) {
    if (drag.frame !== 0) {
        return;
    }
    drag.now = 0;
    const step = (/** @type {number} */ now) => {
        drag.frame = 0;
        const strip = strips.get(host);
        const levels = levelsOf(host);
        const view = host.querySelector("[data-wave-view]");
        if (strip?.drag !== drag || !levels || !(view instanceof HTMLElement)) {
            return;
        }
        const past = pastEdge(view, drag);
        const cue = strip.cues[drag.index];
        const stuck = (drag.edge === "start" && past > 0 && cue.start >= drag.end - SHORTEST) || (drag.edge === "end" && past < 0 && cue.end <= drag.start + SHORTEST);
        if (past === 0 || stuck) {
            return;
        }
        const total = levels.length * 1000 / RATE;
        const at = viewOf(strip, total);
        const span = spanAt(at.zoom, total);
        const before = at.start;
        const views = Math.min(PAST_MOST, PAST_SPEED + Math.abs(past) * PAST_GROWTH) * Math.min(50, drag.now === 0 ? 16 : now - drag.now) / 1000;
        drag.now = now;
        moveView(host, strip, before + Math.sign(past) * views * span, span, total);
        dragTo(host, strip, drag, total);
        if (at.start !== before) {
            drag.frame = requestAnimationFrame(step);
        }
    };
    drag.frame = requestAnimationFrame(step);
}

/** How far a wheel with Ctrl, or a pinch on a touchpad, goes for one step of the zoom, in pixels. */
const ZOOM_STEP = 30;

/** How long a pinch may rest before the next one counts from 0, in milliseconds. */
const PINCH_PAUSE = 400;

/**
 * Follows the pointer that pressed a part of the strip until its main button is let go, wherever that
 * happens. The page hears the pointer too, because the part loses it when the step is drawn again, and
 * a move without the button is a release the page never heard of, such as one outside the window. Escape
 * and a pointer the system takes away cancel the press, and Escape does nothing else.
 *
 * @param {HTMLElement} part
 * @param {PointerEvent} pressed
 * @param {{move: (event: PointerEvent) => void, end: (event: PointerEvent) => void, cancel: () => void}} on
 * @returns {{again: () => void, stop: () => void}} takes the pointer again, and lets it go
 */
function holdPointer(part, pressed, on) {
    const again = () => {
        try {
            part.setPointerCapture(pressed.pointerId);
        } catch {
            // The pointer was let go already, which its next move says.
        }
    };
    const heard = (/** @type {Event} */ event) => {
        if (event.type === "contextmenu") {
            event.preventDefault();
            return;
        }
        const pointer = /** @type {PointerEvent} */ (event);
        if (pointer.pointerId !== pressed.pointerId) {
            return;
        }
        const held = event.type === "pointermove" && (pointer.buttons & 1) === 1;
        if (held && part.isConnected) {
            on.move(pointer);
            return;
        }
        stop();
        if (event.type === "pointercancel" || !part.isConnected) {
            on.cancel();
        } else {
            on.end(pointer);
        }
    };
    const heardFor = ["pointermove", "pointerup", "pointercancel", "contextmenu"];
    const layer = pushLayer({element: part, dismiss: () => {
        stop();
        on.cancel();
    }});
    const stop = () => {
        layer.release();
        heardFor.forEach((name) => document.removeEventListener(name, heard, true));
    };
    heardFor.forEach((name) => document.addEventListener(name, heard, true));
    again();
    return {again, stop};
}

/**
 * Moves the held box with the pointer, from 3 pixels on, so a click with an unsteady hand moves nothing.
 *
 * @param {HTMLElement} host
 * @param {HTMLElement} surface
 * @param {PointerEvent} event
 */
function dragBox(host, surface, event) {
    const strip = strips.get(host);
    const drag = strip?.drag;
    const levels = levelsOf(host);
    if (!strip || !drag || !levels || (!drag.moved && Math.abs(event.clientX - drag.x) < 3)) {
        return;
    }
    drag.moved = true;
    drag.at = event.clientX;
    dragTo(host, strip, drag, levels.length * 1000 / RATE);
    if (pastEdge(surface, drag) !== 0) {
        scrollPast(host, drag);
    }
}

/**
 * Takes the drag as one change when the box is let go, or selects the cue of a box that never moved.
 *
 * @param {HTMLElement} host
 * @param {PointerEvent} event
 */
function drop(host, event) {
    const strip = strips.get(host);
    const drag = strip?.drag;
    if (!strip || !drag) {
        return;
    }
    strip.drag = null;
    cancelAnimationFrame(drag.frame);
    if (!drag.moved) {
        handlers?.select(strip.root, drag.index, {ctrl: addsToSelection(event), shift: event.shiftKey});
        return;
    }
    const cue = strip.cues[drag.index];
    handlers?.commit(strip.root, drag.index, cue.start, cue.end);
}

/**
 * Ends a drag without a change: the box and the row show the cue's own times again.
 *
 * @param {HTMLElement} host
 */
function cancelDrag(host) {
    const strip = strips.get(host);
    const drag = strip?.drag;
    if (!strip || !drag) {
        return;
    }
    strip.drag = null;
    cancelAnimationFrame(drag.frame);
    drag.hold.stop();
    if (drag.moved) {
        strip.cues[drag.index] = {...strip.cues[drag.index], start: drag.start, end: drag.end};
        paintBoxes(host, strip);
        handlers?.preview(strip.root, drag.index, drag.start, drag.end);
    }
}

/**
 * The listeners of one strip, which lives as long as its subtitle's step 2.
 *
 * @param {HTMLElement} host
 */
function listen(host) {
    const surface = /** @type {HTMLElement} */ (host.querySelector("[data-wave-view]"));
    const boxes = /** @type {HTMLElement} */ (host.querySelector("[data-wave-cues]"));
    const over = /** @type {HTMLElement} */ (host.querySelector("[data-wave-over]"));

    boxes.addEventListener("pointerdown", (event) => {
        const strip = strips.get(host);
        const box = /** @type {Element} */ (event.target).closest("[data-wave-cue]");
        // A Ctrl+click on a Mac is a right-click, which neither drags nor selects a box.
        if (!strip || strip.drag || !(box instanceof HTMLElement) || event.button !== 0 || opensTheMenu(event)) {
            return;
        }
        const index = Number(box.dataset.waveCue);
        const cue = strip.cues[index];
        const edge = /** @type {HTMLElement} */ (event.target).dataset.waveEdge ?? "";
        // The boxes are drawn again as the drag goes, so their holder keeps the pointer.
        const hold = holdPointer(boxes, event, {move: (to) => dragBox(host, surface, to), end: (at) => drop(host, at), cancel: () => cancelDrag(host)});
        strip.drag = {index, edge, x: event.clientX, at: event.clientX, grabbed: timeAt(host, event.clientX), start: cue.start, end: cue.end, moved: false, frame: 0, now: 0, hold};
        event.preventDefault();
        // The text box that loses the focus here gives the Edit step what a person typed in it, which can
        // move this cue to another place, as `keepDraggedCue()` is told.
        surface.focus({preventScroll: true});
    });

    // A press on a box and its click are the box's own, wherever the pointer was let go, so only a press
    // on the sound moves the video. The browser gives the click of a held pointer to what holds it.
    let onBox = false;
    surface.addEventListener("pointerdown", (event) => {
        onBox = /** @type {Element} */ (event.target).closest("[data-wave-cue]") !== null;
    }, true);
    surface.addEventListener("click", (event) => {
        const strip = strips.get(host);
        if (!strip || onBox || /** @type {Element} */ (event.target).closest("[data-wave-cue]")) {
            return;
        }
        handlers?.seek(strip.root, Math.max(0, Math.round(timeAt(host, event.clientX))));
    });
    let pinched = {by: 0, at: 0};
    surface.addEventListener("wheel", (event) => {
        if (!levelsOf(host)) {
            return;
        }
        event.preventDefault();
        if (event.ctrlKey || event.metaKey) {
            // A pinch on a touchpad sends many small steps, where a wheel sends one large one.
            const on = event.timeStamp - pinched.at < PINCH_PAUSE && Math.sign(event.deltaY) === Math.sign(pinched.by);
            pinched = {by: (on ? pinched.by : 0) + event.deltaY, at: event.timeStamp};
            if (Math.abs(pinched.by) >= ZOOM_STEP) {
                zoom(host, Math.sign(pinched.by), timeAt(host, event.clientX));
                pinched.by = 0;
            }
            return;
        }
        // Two fingers never move straight up or straight to a side, so the larger of the two counts.
        const by = Math.abs(event.deltaX) > Math.abs(event.deltaY) ? event.deltaX : event.deltaY;
        scroll(host, by / Math.max(1, surface.clientWidth));
    }, {passive: false});
    surface.addEventListener("keydown", (event) => keys(host, event));

    over.addEventListener("pointerdown", (event) => {
        const strip = strips.get(host);
        const levels = levelsOf(host);
        if (!strip || !levels || event.button !== 0) {
            return;
        }
        const total = levels.length * 1000 / RATE;
        const at = viewOf(strip, total);
        const span = spanAt(at.zoom, total);
        const box = over.getBoundingClientRect();
        const first = at.start;
        const go = (/** @type {number} */ start) => {
            const now = strips.get(host);
            if (now) {
                moveView(host, now, start, spanAt(viewOf(now, total).zoom, total), total);
            }
        };
        if (!/** @type {Element} */ (event.target).closest("[data-wave-window]")) {
            go((event.clientX - box.left) / box.width * total - span / 2);
        }
        const start = at.start;
        holdPointer(over, event, {move: (to) => go(start + (to.clientX - event.clientX) / box.width * total), end: () => {}, cancel: () => go(first)});
    });
}

/**
 * The strip's keys while it holds the focus: Left and Right scroll, Plus and Minus zoom, and
 * with one cue selected, Shift with an arrow moves it, Ctrl moves its start, and Ctrl and Shift
 * move its end, each by a tenth of a second and each as one change. On a Mac Cmd does what Ctrl
 * does, because macOS moves between its desktops with Ctrl and an arrow.
 *
 * @param {HTMLElement} host
 * @param {KeyboardEvent} event
 */
function keys(host, event) {
    const strip = strips.get(host);
    if (!strip || event.altKey || (event.metaKey && !commandHeld(event))) {
        return;
    }
    const held = commandHeld(event);
    const arrow = event.key === "ArrowLeft" ? -1 : event.key === "ArrowRight" ? 1 : 0;
    if (arrow !== 0 && (event.shiftKey || held)) {
        event.preventDefault();
        // The Edit step moves the cue from its own list, which holds every earlier press even
        // before the strip is drawn again, so no press of a held key is lost.
        const edge = held ? (event.shiftKey ? "end" : "start") : "";
        const levels = levelsOf(host);
        handlers?.nudge(strip.root, edge, arrow * NUDGE, levels ? levels.length * 1000 / RATE : Infinity);
        return;
    }
    if (arrow !== 0) {
        event.preventDefault();
        scroll(host, arrow / 10);
        return;
    }
    if (!held && (event.key === "+" || event.key === "=" || event.key === "-")) {
        event.preventDefault();
        zoom(host, event.key === "-" ? 1 : -1, null);
    }
}

/**
 * A time on the ruler, which marks whole seconds: minutes and seconds, such as 1:05, with the
 * hour in front past the first hour, such as 1:02:05, so a mark late in a long film names its
 * hour.
 *
 * @param {number} ms
 * @returns {string}
 */
export function rulerLabel(ms) {
    const seconds = Math.max(0, Math.round(ms / 1000));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor(seconds / 60) % 60;
    const rest = String(seconds % 60).padStart(2, "0");
    return hours > 0 ? `${hours}:${String(minutes).padStart(2, "0")}:${rest}` : `${minutes}:${rest}`;
}

/**
 * @param {number} ms
 * @returns {string} as 0:01:02.500
 */
function clock(ms) {
    const value = Math.max(0, Math.round(ms));
    const hours = Math.floor(value / 3600000);
    const minutes = Math.floor(value / 60000) % 60;
    const seconds = Math.floor(value / 1000) % 60;
    return `${hours}:${String(minutes).padStart(2, "0")}:${String(seconds).padStart(2, "0")}.${String(value % 1000).padStart(3, "0")}`;
}

/**
 * Shows or hides the strip. Hiding it stops waiting for a sound still being read, and a read that
 * failed is asked again the next time it is shown.
 *
 * @param {Element} element the button pressed
 * @param {boolean} on
 */
function setShown(element, on) {
    const root = element.closest("#subtitle-manager");
    const host = root?.querySelector("[data-edit-wave]");
    shown = on;
    for (const sound of [...sounds.values()]) {
        if (sound.error !== "") {
            sounds.delete(sound.key);
        } else if (!on && waits(sound)) {
            release(sound);
        }
    }
    const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
    if (root instanceof HTMLElement && strip) {
        paintWave(root, strip.key, strip.cues, strip.selected);
    } else {
        paintToggle(root?.querySelector("[data-edit-wave-toggle]") ?? element);
    }
}

// A page that is left stops waiting for every sound it waits for, through a beacon, which is
// the one send that outlives the page.
window.addEventListener("pagehide", () => {
    [...sounds.values()].forEach((sound) => {
        if (waits(sound)) {
            release(sound);
        }
    });
});

registerActions({
    "subtitles.edit-wave": (element) => {
        setShown(element, !shown);
    },
    "subtitles.wave-stop": (element) => {
        const toggle = element.closest("#subtitle-manager")?.querySelector("[data-edit-wave-toggle]");
        setShown(element, false);
        // Stop leaves with the strip, so the focus goes to the button that shows it again.
        if (toggle instanceof HTMLElement) {
            toggle.focus();
        }
    },
    "subtitles.wave-zoom": (element) => {
        const host = element.closest("[data-edit-wave]");
        if (host instanceof HTMLElement) {
            zoom(host, Number(element.dataset.step || 0), null);
        }
    },
});
