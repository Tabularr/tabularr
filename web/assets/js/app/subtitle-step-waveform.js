/**
 * The waveform of the Edit step of Edit Subtitles: the sound of the video as a strip above the
 * cues, with a box for each cue on it, which a person drags to change the cue's times.
 *
 * The strip is hidden until a person presses Show Waveform, because the first time the server
 * reads the whole video for it, a few seconds for an episode, and keeps it in the runtime cache.
 * The bytes it answers are one level for each hundredth of a second, on a scale of decibels.
 *
 * The view moves only when the person scrolls, zooms, or moves the line under the strip: a drag,
 * a click on a row, and the playing video leave it where it is. Each box sits on one of two rows,
 * the second for a cue that starts before the one on the first row ends, so overlapping cues stay
 * whole and draggable, and the rows are kept while a box is dragged, so the strip never jumps. A
 * drag shows its times in the cue's row as it goes and is one change for the undo list when the
 * box is let go, which the Edit step takes through the handlers it gives `onStrip()`.
 */

import {registerActions} from "app/actions";
import {iconHtml} from "app/icons";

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
const TICKS = 14;

/**
 * @typedef {{start: number, end: number, text: string}} StripCue
 * @typedef {{ctrl: boolean, shift: boolean}} Mods
 * @typedef {{
 *   select: (root: HTMLElement, index: number, mods: Mods) => void,
 *   preview: (root: HTMLElement, index: number, start: number, end: number) => void,
 *   commit: (root: HTMLElement, index: number, start: number, end: number) => void,
 *   seek: (root: HTMLElement, ms: number) => void,
 * }} Handlers
 * @typedef {{levels: Uint8Array | null, error: string, loading: Promise<void> | null}} Sound
 * @typedef {{zoom: number, start: number}} View
 * @typedef {{root: HTMLElement, key: string, cues: StripCue[], selected: Set<number>, lanes: number[],
 *   drag: {index: number, edge: string, x: number, start: number, end: number, moved: boolean} | null}} Strip
 */

/** @type {Map<number, Sound>} the sound of each video, by its media file */
const sounds = new Map();

/** @type {Map<string, View>} where each subtitle's strip looks, by its key */
const views = new Map();

/** @type {WeakMap<HTMLElement, Strip>} */
const strips = new WeakMap();

/** Whether a person showed the waveform, which lasts while the page is open. */
let shown = false;

/** @type {Handlers | null} */
let handlers = null;

/** @param {Handlers} given the Edit step's own handling of a selection, a drag, and a seek */
export function onStrip(given) {
    handlers = given;
}

/** Forgets every sound and view, for the tests. */
export function resetStrip() {
    sounds.clear();
    views.clear();
    shown = false;
}

/**
 * The row of boxes each cue sits on: the first, or the second for a cue that starts before the
 * last cue on the first row ends. A third cue at once shares the second row.
 *
 * @param {StripCue[]} cues sorted by start
 * @returns {number[]}
 */
export function cueRows(cues) {
    let firstEnds = -Infinity;
    return cues.map((cue) => {
        if (cue.start >= firstEnds) {
            firstEnds = cue.end;
            return 0;
        }
        return 1;
    });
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
 * moves both, and no time goes below 0.
 *
 * @param {{start: number, end: number}} cue the times when the drag began
 * @param {string} edge "start", "end", or "" for the middle
 * @param {number} by milliseconds, later when positive
 * @returns {{start: number, end: number}}
 */
export function dragged(cue, edge, by) {
    const ms = Math.round(by);
    if (edge === "start") {
        return {start: Math.max(0, Math.min(cue.end - SHORTEST, cue.start + ms)), end: cue.end};
    }
    if (edge === "end") {
        return {start: cue.start, end: Math.max(cue.start + SHORTEST, cue.end + ms)};
    }
    const move = Math.max(-cue.start, ms);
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
    const strip = {root, key, cues: cues.map((cue) => ({...cue})), selected, lanes: cueRows(cues), drag: known?.drag ?? null};
    strips.set(host, strip);
    if (!shown) {
        return;
    }
    build(host);
    const sound = soundOf(host);
    if (sound.levels === null) {
        paintNote(host, sound.error !== "" ? sound.error : "Reading the sound of the video");
        return;
    }
    paintNote(host, "");
    draw(host);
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
 * The sound of the strip's video, which it asks the server for once.
 *
 * @param {HTMLElement} host
 * @returns {Sound}
 */
function soundOf(host) {
    const video = Number(host.dataset.videoId || 0);
    const known = sounds.get(video);
    if (known) {
        return known;
    }
    /** @type {Sound} */
    const sound = {levels: null, error: "", loading: null};
    sounds.set(video, sound);
    sound.loading = fetch(`/ui/subtitles/waveform?media_file_id=${video}`, {headers: {Accept: "application/octet-stream"}})
        .then(async (response) => {
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            sound.levels = new Uint8Array(await response.arrayBuffer());
        })
        .catch(() => {
            // Kept until the person presses Show Waveform again, which asks again.
            sound.error = "Tabularr could not read the sound of this video.";
        })
        .finally(() => {
            sound.loading = null;
            const strip = strips.get(host);
            if (host.isConnected && strip) {
                paintWave(strip.root, strip.key, strip.cues, strip.selected);
            }
        });
    return sound;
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
    host.innerHTML = "<div class=\"sm-wave-bar\"><span class=\"sm-wave-range\" data-wave-range></span>"
        + `<span class="sm-wave-zoom"><button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.wave-zoom" data-step="1" aria-label="Zoom out" data-tooltip="Zoom out (the minus key, or Ctrl and the mouse wheel)">${iconHtml("zoom-out")}</button>`
        + "<span class=\"sm-wave-span\" data-wave-span></span>"
        + `<button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.wave-zoom" data-step="-1" aria-label="Zoom in" data-tooltip="Zoom in (the plus key, or Ctrl and the mouse wheel)">${iconHtml("zoom-in")}</button></span></div>`
        + "<div class=\"sm-wave-view\" data-wave-view tabindex=\"0\" role=\"group\" aria-label=\"Waveform of the video with a box for each cue\""
        + " aria-keyshortcuts=\"ArrowLeft ArrowRight Shift+ArrowLeft Shift+ArrowRight Control+ArrowLeft Control+ArrowRight Control+Shift+ArrowLeft Control+Shift+ArrowRight Plus Minus\""
        + " data-tooltip=\"Drag the edge of a cue's box to change its start or end, or its middle to move it, and click the sound to move the video there. With the strip focused, the left and right arrow keys scroll it and the plus and minus keys zoom it. With one cue selected, Shift and an arrow key move the cue, Ctrl and an arrow key move its start, and Ctrl, Shift, and an arrow key move its end, each by a tenth of a second.\">"
        + "<canvas data-wave-canvas aria-hidden=\"true\"></canvas><div class=\"sm-wave-cues\" data-wave-cues></div>"
        + "<div class=\"sm-wave-playhead\" data-wave-playhead hidden></div><p class=\"sm-wave-note\" data-wave-note hidden></p></div>"
        + "<div class=\"sm-wave-over\" data-wave-over aria-hidden=\"true\"><canvas data-wave-overview></canvas><div class=\"sm-wave-window\" data-wave-window></div></div>";
    listen(host);
    new ResizeObserver(() => {
        if (soundOf(host).levels) {
            draw(host);
        }
    }).observe(host);
}

/**
 * @param {HTMLElement} host
 * @param {string} text the reading or the error, or "" for none
 */
function paintNote(host, text) {
    const note = host.querySelector("[data-wave-note]");
    if (note instanceof HTMLElement) {
        note.textContent = text;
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
 * Draws the sound, the boxes, the playhead, and the line under the strip.
 *
 * @param {HTMLElement} host
 */
function draw(host) {
    const strip = strips.get(host);
    const levels = soundOf(host).levels;
    const view = host.querySelector("[data-wave-view]");
    if (!strip || !levels || !(view instanceof HTMLElement)) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    at.start = clampStart(at.start, span, total);
    const width = view.clientWidth;
    const css = getComputedStyle(view);
    const canvas = host.querySelector("[data-wave-canvas]");
    if (canvas instanceof HTMLCanvasElement && width > 0) {
        paintSound(canvas, levels, at.start, at.start + span, strip.cues, {ticks: true, ink: css.getPropertyValue("--sm-wave-ink"), band: css.getPropertyValue("--sm-wave-band"), muted: css.getPropertyValue("--sm-wave-tick"), boxes: 2 * LANE + LANE_GAP + 6});
    }
    paintBoxes(host, strip, at.start, span, width);
    paintPlayhead(host);
    const over = host.querySelector("[data-wave-overview]");
    if (over instanceof HTMLCanvasElement) {
        paintSound(over, levels, 0, total, [], {ticks: false, ink: css.getPropertyValue("--sm-wave-ink"), band: "", muted: "", boxes: 0});
    }
    const frame = host.querySelector("[data-wave-window]");
    if (frame instanceof HTMLElement) {
        frame.style.left = `${at.start / total * 100}%`;
        frame.style.width = `${Math.max(span / total * 100, 0.5)}%`;
    }
    const range = host.querySelector("[data-wave-range]");
    if (range) {
        range.textContent = `${clock(at.start)} to ${clock(at.start + span)}`;
    }
    const shownSpan = host.querySelector("[data-wave-span]");
    if (shownSpan) {
        shownSpan.textContent = `${span / 1000} seconds`;
    }
}

/**
 * @param {HTMLCanvasElement} canvas
 * @param {Uint8Array} levels
 * @param {number} from
 * @param {number} to
 * @param {StripCue[]} cues
 * @param {{ticks: boolean, ink: string, band: string, muted: string, boxes: number}} look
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
    const top = look.ticks ? TICKS : 1;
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
        const half = Math.max(0.5, levelAt(levels, from + x * per, from + (x + 1) * per) * room / 2);
        pen.fillRect(x, middle - half, 1, half * 2);
    }
    if (!look.ticks) {
        return;
    }
    pen.fillStyle = look.muted;
    pen.font = "10px ui-monospace, monospace";
    const step = to - from > 30000 ? 5000 : to - from > 10000 ? 2000 : 1000;
    for (let ms = Math.ceil(from / step) * step; ms < to; ms += step) {
        const x = (ms - from) / per;
        pen.fillRect(x, 0, 1, 4);
        pen.fillText(clock(ms).slice(2, 9), x + 3, 10);
    }
}

/**
 * Draws a box for each cue in view, on its row, the selected ones marked.
 *
 * @param {HTMLElement} host
 * @param {Strip} strip
 * @param {number} start
 * @param {number} span
 * @param {number} width
 */
function paintBoxes(host, strip, start, span, width) {
    const holder = host.querySelector("[data-wave-cues]");
    if (!(holder instanceof HTMLElement)) {
        return;
    }
    const x = (/** @type {number} */ ms) => (ms - start) / span * width;
    const parts = [];
    strip.cues.forEach((cue, index) => {
        const left = x(cue.start);
        const right = x(cue.end);
        if (right < -8 || left > width + 8) {
            return;
        }
        const number = index + 1;
        const wide = right - left > 34;
        const text = cue.text.replace(/\s*\n\s*/g, " ").replace(/[&<>"]/g, (c) => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;"})[c] ?? c);
        parts.push(`<div class="sm-wave-cue${strip.selected.has(index) ? " is-selected" : ""}" data-wave-cue="${index}"`
            + ` style="left:${left.toFixed(1)}px;width:${Math.max(3, right - left).toFixed(1)}px;top:${strip.lanes[index] * (LANE + LANE_GAP)}px"`
            + ` data-tooltip="Cue ${number}, ${clock(cue.start)} to ${clock(cue.end)}">`
            + (wide ? `<span class="sm-wave-cue-text"><b>${number}</b> ${text}</span>` : "")
            + "<i class=\"sm-wave-edge sm-wave-edge--start\" data-wave-edge=\"start\"></i><i class=\"sm-wave-edge sm-wave-edge--end\" data-wave-edge=\"end\"></i></div>");
    });
    holder.innerHTML = parts.join("");
}

/**
 * Puts the playhead at the video's time while it is in view, without moving the view.
 *
 * @param {HTMLElement} host
 */
function paintPlayhead(host) {
    const strip = strips.get(host);
    const levels = soundOf(host).levels;
    const head = host.querySelector("[data-wave-playhead]");
    const view = host.querySelector("[data-wave-view]");
    const video = strip?.root.querySelector("[data-step-player] video");
    if (!strip || !levels || !(head instanceof HTMLElement) || !(view instanceof HTMLElement)) {
        return;
    }
    const at = viewOf(strip, levels.length * 1000 / RATE);
    const span = spanAt(at.zoom, levels.length * 1000 / RATE);
    const ms = video instanceof HTMLVideoElement ? video.currentTime * 1000 : -1;
    const left = (ms - at.start) / span * view.clientWidth;
    head.hidden = ms < 0 || left < 0 || left > view.clientWidth;
    head.style.left = `${left}px`;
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
    const levels = soundOf(host).levels;
    const view = host.querySelector("[data-wave-view]");
    if (!strip || !levels || !(view instanceof HTMLElement)) {
        return 0;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const box = view.getBoundingClientRect();
    return at.start + (clientX - box.left) / Math.max(1, box.width) * spanAt(at.zoom, total);
}

/**
 * Zooms the strip by one step, keeping the time at `anchor` where it is on the view.
 *
 * @param {HTMLElement} host
 * @param {number} by 1 to zoom out, -1 to zoom in
 * @param {number | null} anchor the time to keep in place, or null for the middle
 */
function zoom(host, by, anchor) {
    const strip = strips.get(host);
    const levels = soundOf(host).levels;
    if (!strip || !levels) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const before = spanAt(at.zoom, total);
    const keep = anchor ?? at.start + before / 2;
    const share = (keep - at.start) / before;
    at.zoom = Math.max(0, Math.min(SPANS.length - 1, at.zoom + by));
    const after = spanAt(at.zoom, total);
    at.start = clampStart(keep - share * after, after, total);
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
    const levels = soundOf(host).levels;
    if (!strip || !levels) {
        return;
    }
    const total = levels.length * 1000 / RATE;
    const at = viewOf(strip, total);
    const span = spanAt(at.zoom, total);
    at.start = clampStart(at.start + span * share, span, total);
    draw(host);
}

/**
 * The listeners of one strip, which lives as long as its subtitle's step 2.
 *
 * @param {HTMLElement} host
 */
function listen(host) {
    const view = /** @type {HTMLElement} */ (host.querySelector("[data-wave-view]"));
    const boxes = /** @type {HTMLElement} */ (host.querySelector("[data-wave-cues]"));
    const over = /** @type {HTMLElement} */ (host.querySelector("[data-wave-over]"));

    boxes.addEventListener("pointerdown", (event) => {
        const strip = strips.get(host);
        const box = /** @type {Element} */ (event.target).closest("[data-wave-cue]");
        if (!strip || !(box instanceof HTMLElement) || event.button !== 0) {
            return;
        }
        const index = Number(box.dataset.waveCue);
        const cue = strip.cues[index];
        const edge = /** @type {HTMLElement} */ (event.target).dataset.waveEdge ?? "";
        strip.drag = {index, edge, x: event.clientX, start: cue.start, end: cue.end, moved: false};
        // The boxes are drawn again as the drag goes, so their holder keeps the pointer.
        boxes.setPointerCapture(event.pointerId);
        event.preventDefault();
        view.focus({preventScroll: true});
    });
    boxes.addEventListener("pointermove", (event) => {
        const strip = strips.get(host);
        const drag = strip?.drag;
        const levels = soundOf(host).levels;
        if (!strip || !drag || !levels) {
            return;
        }
        if (!drag.moved && Math.abs(event.clientX - drag.x) < 3) {
            return;
        }
        drag.moved = true;
        const total = levels.length * 1000 / RATE;
        const at = viewOf(strip, total);
        const by = (event.clientX - drag.x) / Math.max(1, view.clientWidth) * spanAt(at.zoom, total);
        const times = dragged(drag, drag.edge, by);
        strip.cues[drag.index] = {...strip.cues[drag.index], ...times};
        paintBoxes(host, strip, at.start, spanAt(at.zoom, total), view.clientWidth);
        host.querySelector(`[data-wave-cue="${drag.index}"]`)?.classList.add("is-dragged");
        handlers?.preview(strip.root, drag.index, times.start, times.end);
    });
    const drop = (/** @type {PointerEvent} */ event) => {
        const strip = strips.get(host);
        const drag = strip?.drag;
        if (!strip || !drag) {
            return;
        }
        strip.drag = null;
        if (!drag.moved) {
            handlers?.select(strip.root, drag.index, {ctrl: event.ctrlKey || event.metaKey, shift: event.shiftKey});
            return;
        }
        const cue = strip.cues[drag.index];
        handlers?.commit(strip.root, drag.index, cue.start, cue.end);
    };
    boxes.addEventListener("pointerup", drop);
    boxes.addEventListener("pointercancel", drop);

    view.addEventListener("click", (event) => {
        const strip = strips.get(host);
        if (!strip || /** @type {Element} */ (event.target).closest("[data-wave-cue]")) {
            return;
        }
        handlers?.seek(strip.root, Math.max(0, Math.round(timeAt(host, event.clientX))));
    });
    view.addEventListener("wheel", (event) => {
        if (!soundOf(host).levels) {
            return;
        }
        event.preventDefault();
        if (event.ctrlKey || event.metaKey) {
            zoom(host, event.deltaY > 0 ? 1 : -1, timeAt(host, event.clientX));
            return;
        }
        scroll(host, (event.deltaX !== 0 ? event.deltaX : event.deltaY) / Math.max(1, view.clientWidth));
    }, {passive: false});
    view.addEventListener("keydown", (event) => keys(host, event));

    let pan = null;
    over.addEventListener("pointerdown", (event) => {
        const strip = strips.get(host);
        const levels = soundOf(host).levels;
        if (!strip || !levels) {
            return;
        }
        const total = levels.length * 1000 / RATE;
        const at = viewOf(strip, total);
        const span = spanAt(at.zoom, total);
        const box = over.getBoundingClientRect();
        if (!/** @type {Element} */ (event.target).closest("[data-wave-window]")) {
            at.start = clampStart((event.clientX - box.left) / box.width * total - span / 2, span, total);
            draw(host);
        }
        pan = {x: event.clientX, start: at.start, total, width: box.width};
        over.setPointerCapture(event.pointerId);
    });
    over.addEventListener("pointermove", (event) => {
        const strip = strips.get(host);
        if (!strip || !pan) {
            return;
        }
        const at = viewOf(strip, pan.total);
        at.start = clampStart(pan.start + (event.clientX - pan.x) / pan.width * pan.total, spanAt(at.zoom, pan.total), pan.total);
        draw(host);
    });
    over.addEventListener("pointerup", () => {
        pan = null;
    });
}

/**
 * The strip's keys while it holds the focus: Left and Right scroll, Plus and Minus zoom, and
 * with one cue selected, Shift with an arrow moves it, Ctrl moves its start, and Ctrl and Shift
 * move its end, each by a tenth of a second and each as one change.
 *
 * @param {HTMLElement} host
 * @param {KeyboardEvent} event
 */
function keys(host, event) {
    const strip = strips.get(host);
    if (!strip || event.altKey || event.metaKey) {
        return;
    }
    const arrow = event.key === "ArrowLeft" ? -1 : event.key === "ArrowRight" ? 1 : 0;
    if (arrow !== 0 && (event.shiftKey || event.ctrlKey)) {
        event.preventDefault();
        if (strip.selected.size !== 1) {
            return;
        }
        const index = Array.from(strip.selected)[0];
        const cue = strip.cues[index];
        const edge = event.ctrlKey ? (event.shiftKey ? "end" : "start") : "";
        const times = dragged(cue, edge, arrow * NUDGE);
        handlers?.commit(strip.root, index, times.start, times.end);
        return;
    }
    if (arrow !== 0) {
        event.preventDefault();
        scroll(host, arrow / 10);
        return;
    }
    if (!event.ctrlKey && (event.key === "+" || event.key === "=" || event.key === "-")) {
        event.preventDefault();
        zoom(host, event.key === "-" ? 1 : -1, null);
    }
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

// The playhead follows the video without moving the view. Media events do not bubble, so the
// document hears them on their way down.
for (const name of ["timeupdate", "seeked"]) {
    document.addEventListener(name, (event) => {
        const target = event.target;
        const root = target instanceof HTMLElement ? target.closest("#subtitle-manager") : null;
        const host = root?.querySelector("[data-edit-wave]");
        if (host instanceof HTMLElement && !host.hidden && soundOf(host).levels) {
            paintPlayhead(host);
        }
    }, true);
}

registerActions({
    "subtitles.edit-wave": (element) => {
        const root = element.closest("#subtitle-manager");
        const host = root?.querySelector("[data-edit-wave]");
        shown = !shown;
        // A read that failed is asked again.
        for (const [video, sound] of sounds) {
            if (sound.error !== "") {
                sounds.delete(video);
            }
        }
        const strip = host instanceof HTMLElement ? strips.get(host) : undefined;
        if (root instanceof HTMLElement && strip) {
            paintWave(root, strip.key, strip.cues, strip.selected);
        } else {
            paintToggle(element);
        }
    },
    "subtitles.wave-zoom": (element) => {
        const host = element.closest("[data-edit-wave]");
        if (host instanceof HTMLElement) {
            zoom(host, Number(element.dataset.step || 0), null);
        }
    },
});
