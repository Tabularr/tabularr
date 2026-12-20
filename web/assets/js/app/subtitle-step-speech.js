/**
 * Step 2's Sync to Audio panel: the switch that shows the video with the subtitle as it is before
 * the sync or as Sync writes it, the Check buttons of the parts and the cue rows that play the
 * video from a line, the strip whose rows play the video from a point and show its line, and the
 * audio track the check listens to.
 *
 * The server draws everything the check found. This module only feeds the step video the text
 * the switch names, which is the subtitle after the sync until a person picks Before the Sync,
 * moves the video and the lines to the point of the strip a person clicks, and asks for
 * step 2 again with another audio track or other speeds to try. A refusal's Ask Bazarr to Sync shows while the strip of
 * New Subtitles under the dialog offers it, and presses the strip's own button, so the ask has one
 * route and the strip shows how it ended.
 */

import {registerActions} from "app/actions";
import {listenTo, stepPlayer, useSubtitles} from "app/subtitle-step-player";
import {paintListRows, reachListRow, rowsOf, settleRows} from "app/subtitle-step-rows";
import {focusKey, requestStepRender, setChoice, setOption} from "app/subtitle-step-table";

export const AUDIO_TRACK = "speech_audio_track";
export const SPEEDS = "speech_speeds";
export const KEEP_EVERY_LINE = "speech_keep_every_line";

/** The prefix of a kept line's choice, before its number, as `SpeechKeptLines` reads it. */
export const KEPT_LINE = "line:";

/** @type {"now" | "after"} */
let view = "after";

/**
 * The row of the strip a click last started the video from, whose line the marked row follows
 * while the video plays, or null once a person scrolls the lines or plays a line of the table.
 *
 * @type {StripLane | null}
 */
let followLane = null;

/** The players whose playhead the marked row listens to, each once. */
const followed = new WeakSet();

/** Starts a new step with the video showing the subtitle after the sync. */
export function resetSpeech() {
    view = "after";
}

/**
 * Shows the switch's choice and gives the step video the text it names.
 *
 * @param {ParentNode} root
 */
export function paintSpeech(root) {
    const panel = root.querySelector("[data-speech-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    const shown = paintViews(root);
    const strip = panel.querySelector("[data-speech-strip]");
    if (strip instanceof HTMLElement && strip.offsetHeight > 0) {
        panel.style.setProperty("--speech-strip-height", `${strip.offsetHeight}px`);
    }
    const table = panel.querySelector("[data-speech-cues]");
    if (table instanceof HTMLElement) {
        paintListRows(table);
    }
    const ask = panel.querySelector("[data-action=\"subtitles.speech-ask-bazarr\"]");
    if (ask instanceof HTMLElement) {
        ask.hidden = stripAsk(root) === null;
    }
    const text = subtitleOf(panel, shown);
    const host = panel.closest("#subtitle-manager");
    if (host instanceof HTMLElement && text) {
        useSubtitles(host, [text]);
    }
}

/**
 * Marks the switch's choice, the subtitle after the sync until a person picks Before the Sync,
 * and returns
 * it. Step 2 calls it on a drawn step before the step enters the page as well, so the switch
 * arrives chosen and no frame shows the switch without one.
 *
 * @param {ParentNode} scope
 * @returns {"now" | "after"}
 */
export function paintViews(scope) {
    const panel = scope.querySelector("[data-speech-panel]");
    const shown = panel instanceof HTMLElement && panel.dataset.hasAfter === "1" ? view : "now";
    scope.querySelectorAll("[data-action=\"subtitles.speech-view\"]").forEach((button) => {
        const on = /** @type {HTMLElement} */ (button).dataset.view === shown;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });

    return shown;
}

/**
 * The subtitle the video shows for a choice of the switch, from the JSON the server drew.
 *
 * @param {HTMLElement} panel
 * @param {"now" | "after"} shown
 * @returns {{kind: "ass" | "text", text: string} | null}
 */
export function subtitleOf(panel, shown) {
    const node = panel.querySelector(shown === "after" ? "[data-speech-after]" : "[data-speech-source]");
    let data = null;
    try {
        data = JSON.parse(node?.textContent || "null");
    } catch {
        data = null;
    }
    if (!data || typeof data.text !== "string") {
        return null;
    }
    return {kind: data.kind === "ass" ? "ass" : "text", text: data.text};
}

/**
 * Where a row or a part's Check button starts the video, in seconds: the line's time in the
 * subtitle the switch shows, or the time the button names.
 *
 * @param {HTMLElement} element
 * @param {"now" | "after"} shown
 * @returns {number}
 */
export function seekSeconds(element, shown) {
    if (element.dataset.seekMs !== undefined) {
        return Math.max(0, Number(element.dataset.seekMs || 0)) / 1000;
    }
    const at = shown === "after" ? element.dataset.afterMs : element.dataset.nowMs;
    return Math.max(0, Number(at || 0)) / 1000;
}

/** @typedef {"speech" | "now" | "after"} StripLane */

/**
 * A time as hours, minutes, and seconds, such as 00:12:34, as the lines show their times.
 *
 * @param {number} ms
 * @returns {string}
 */
export function clockOf(ms) {
    const seconds = Math.max(0, Math.floor(ms / 1000));
    const pad = (/** @type {number} */ value) => String(value).padStart(2, "0");

    return `${pad(Math.floor(seconds / 3600))}:${pad(Math.floor(seconds / 60) % 60)}:${pad(seconds % 60)}`;
}

/**
 * The point of the video under a horizontal position over a row of the strip, in ms.
 *
 * @param {Element} lane the row's drawing
 * @param {number} clientX
 * @param {number} lengthMs
 * @returns {number}
 */
export function pointUnder(lane, clientX, lengthMs) {
    const box = lane.getBoundingClientRect();
    if (box.width <= 0) {
        return 0;
    }
    const share = Math.min(1, Math.max(0, (clientX - box.left) / box.width));

    return Math.round(share * lengthMs);
}

/** @typedef {import("app/subtitle-step-rows").ListRow} ListRow */

/**
 * @param {ParentNode} panel
 * @returns {ListRow[]} every line of the panel, in the page or not
 */
function lineRows(panel) {
    const table = panel.querySelector("[data-speech-cues]");
    return table instanceof HTMLElement ? rowsOf(table, ".sm-sync-row") : [];
}

/**
 * The time of a cue row on a row of the strip: its time before the sync on Before the Sync, its
 * time after the sync on After the Sync, which a cue the sync takes out has none of, and on
 * Speech its time in the subtitle the video shows.
 *
 * @param {ListRow} row
 * @param {StripLane} lane
 * @param {"now" | "after"} shown
 * @returns {number | null}
 */
function rowTime(row, lane, shown) {
    const side = lane === "speech" ? shown : lane;
    if (side === "after" && row.is("is-removed")) {
        return null;
    }
    const at = Number(side === "after" ? row.data.afterMs : row.data.nowMs);

    return Number.isFinite(at) ? at : null;
}

/**
 * The line at a point of a row of the strip: the last line that starts at or before the point,
 * or the first line when the point comes before every line, with its time on that row.
 *
 * @param {ParentNode} panel
 * @param {StripLane} lane
 * @param {"now" | "after"} shown
 * @param {number} ms
 * @returns {{row: ListRow, at: number} | null}
 */
export function lineAt(panel, lane, shown, ms) {
    /** @type {{row: ListRow, at: number} | null} */
    let before = null;
    /** @type {{row: ListRow, at: number} | null} */
    let first = null;
    lineRows(panel).forEach((row) => {
        const at = rowTime(row, lane, shown);
        if (at === null) {
            return;
        }
        if (at <= ms && (before === null || at >= before.at)) {
            before = {row, at};
        }
        if (first === null || at < first.at) {
            first = {row, at};
        }
    });

    return before ?? first;
}

/**
 * The points a key steps through on a row of the strip: the start of each stretch of speech on
 * Speech, and each line's time on the other two rows, in order.
 *
 * @param {HTMLElement} panel
 * @param {Element} lane
 * @param {StripLane} name
 * @param {"now" | "after"} shown
 * @param {number} lengthMs
 * @returns {number[]}
 */
function stepsOf(panel, lane, name, shown, lengthMs) {
    const points = name === "speech"
        ? [...lane.querySelectorAll("rect")].map((rect) => Math.round(Number(rect.getAttribute("x") || 0) / 1000 * lengthMs))
        : lineRows(panel).map((row) => rowTime(row, name, shown)).filter((at) => at !== null);

    return [...new Set(/** @type {number[]} */ (points))].sort((a, b) => a - b);
}

/**
 * Scrolls the lines so a row shows just under the strip and the head of the lines, and marks
 * it, without moving anything else of the step.
 *
 * @param {ParentNode} panel
 * @param {ListRow} line
 */
function showRow(panel, line) {
    const table = panel.querySelector("[data-speech-cues]");
    const scroller = table?.closest(".sm-sync-scroll");
    if (!(scroller instanceof HTMLElement) || !(table instanceof HTMLElement)) {
        return;
    }
    lineRows(panel).filter((row) => row.is("is-located")).forEach((row) => row.mark("is-located", false));
    line.mark("is-located", true);
    const row = reachListRow(table, line);
    if (row === null) {
        return;
    }
    const strip = scroller.querySelector("[data-speech-strip]");
    const head = row.closest("table")?.querySelector("thead");
    const covered = (strip instanceof HTMLElement ? strip.offsetHeight : 0) + (head instanceof HTMLElement ? head.offsetHeight : 0);
    const offset = row.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop;
    scroller.scrollTop = Math.max(0, offset - covered);
    settleRows(scroller);
}

/**
 * The audio track the panel's check listened to, by its place among the video's audio tracks,
 * or null when the panel names none.
 *
 * @param {HTMLElement} panel
 * @returns {number | null}
 */
function listenedTrack(panel) {
    const value = panel.dataset.audioIndex ?? "";
    const index = value === "" ? NaN : Number(value);

    return Number.isInteger(index) && index >= 0 ? index : null;
}

/**
 * Moves the video to a point of a row of the strip and the lines to the line there. Before the
 * Sync moves the video to the time the line has now and After the Sync to the time the sync
 * gives it, so a person hears both, and Speech to the point itself. While the video is hidden,
 * only the lines move.
 *
 * @param {HTMLElement} lane the row's drawing
 * @param {number} ms
 */
function jumpTo(lane, ms) {
    const panel = lane.closest("[data-speech-panel]");
    const root = lane.closest("#subtitle-manager");
    if (!(panel instanceof HTMLElement) || !root) {
        return;
    }
    const name = /** @type {StripLane} */ (lane.dataset.lane || "speech");
    const shown = panel.dataset.hasAfter === "1" ? view : "now";
    const line = lineAt(panel, name, shown, ms);
    const at = name === "speech" || line === null ? ms : line.at;
    markPoint(lane, at);
    if (line) {
        showRow(panel, line.row);
    }
    const host = root.querySelector("[data-step-player]");
    const player = stepPlayer(root);
    if (player && host instanceof HTMLElement && !host.hidden) {
        listenTo(root, listenedTrack(panel));
        player.seek(at / 1000);
        player.play();
        followPlayback(root, player, name);
    }
}

/**
 * Keeps the marked row on the line the video plays after a click on the strip, as the line list
 * beside the video does with Follow Video on: the last line that starts at or before the
 * playhead on the row of the strip that was clicked, scrolled into view when it changes.
 *
 * @param {Element} root
 * @param {NonNullable<ReturnType<typeof stepPlayer>>} player
 * @param {StripLane} lane
 */
function followPlayback(root, player, lane) {
    followLane = lane;
    if (followed.has(player)) {
        return;
    }
    followed.add(player);
    player.onTimeUpdate((seconds) => {
        const panel = root.querySelector("[data-speech-panel]");
        if (followLane === null || !(panel instanceof HTMLElement)) {
            return;
        }
        const line = lineAt(panel, followLane, panel.dataset.hasAfter === "1" ? view : "now", seconds * 1000);
        if (line && !line.row.is("is-located")) {
            showRow(panel, line.row);
        }
    });
}

/**
 * Stops the marked row following the video when a person scrolls the lines with the wheel, a
 * touch, or the scroll bar, so the lines stay where the person put them.
 *
 * @param {Event} event
 */
function onLinesScrolledByHand(event) {
    const target = event.target instanceof Element ? event.target : null;
    const scroller = target?.closest(".sm-sync-scroll");
    if (followLane === null || !scroller || target?.closest("[data-speech-strip]")) {
        return;
    }
    if (event.type !== "pointerdown" || target === scroller) {
        followLane = null;
    }
}

document.addEventListener("wheel", onLinesScrolledByHand, {passive: true});
document.addEventListener("touchstart", onLinesScrolledByHand, {passive: true});
document.addEventListener("pointerdown", onLinesScrolledByHand);

/**
 * Keeps a row of the strip's point for a screen reader and for the keys.
 *
 * @param {Element} lane
 * @param {number} ms
 */
function markPoint(lane, ms) {
    lane.setAttribute("aria-valuenow", String(Math.floor(ms / 1000)));
    lane.setAttribute("aria-valuetext", clockOf(ms));
    lane.setAttribute("data-point-ms", String(ms));
}

/**
 * Shows the time of a point over the strip, beside the point, or hides it.
 *
 * @param {Element} lane
 * @param {number | null} ms
 */
function showCursor(lane, ms) {
    const strip = lane.closest("[data-speech-strip]");
    const cursor = strip?.querySelector("[data-speech-cursor]");
    if (!(strip instanceof HTMLElement) || !(cursor instanceof HTMLElement)) {
        return;
    }
    const lengthMs = Number(strip.dataset.lengthMs || 0);
    if (ms === null || lengthMs <= 0) {
        cursor.hidden = true;
        return;
    }
    const box = lane.getBoundingClientRect();
    const frame = strip.getBoundingClientRect();
    const left = box.left - frame.left + ms / lengthMs * box.width;
    cursor.style.left = `${left}px`;
    cursor.classList.toggle("is-flipped", left > frame.width * 0.85);
    const time = cursor.querySelector(".sm-speech-cursor-time");
    if (time) {
        time.textContent = clockOf(ms);
    }
    cursor.hidden = false;
}

/**
 * The row of the strip under an event, with the strip's length, or null.
 *
 * @param {Event} event
 * @returns {{lane: HTMLElement, lengthMs: number} | null}
 */
function laneOf(event) {
    const lane = event.target instanceof Element ? event.target.closest("[data-speech-strip] [data-lane]") : null;
    const strip = lane?.closest("[data-speech-strip]");
    if (!(lane instanceof HTMLElement || lane instanceof SVGElement) || !(strip instanceof HTMLElement)) {
        return null;
    }

    return {lane: /** @type {HTMLElement} */ (/** @type {unknown} */ (lane)), lengthMs: Number(strip.dataset.lengthMs || 0)};
}

// The rows of the strip are drawings, which the app's action attributes do not reach, so the
// strip listens for itself.
document.addEventListener("click", (event) => {
    const hit = laneOf(event);
    if (hit) {
        jumpTo(hit.lane, pointUnder(hit.lane, event.clientX, hit.lengthMs));
    }
});

document.addEventListener("pointermove", (event) => {
    const hit = laneOf(event);
    if (hit) {
        showCursor(hit.lane, pointUnder(hit.lane, event.clientX, hit.lengthMs));
    }
});

document.addEventListener("pointerout", (event) => {
    const hit = laneOf(event);
    if (hit && !(event.relatedTarget instanceof Element && hit.lane.contains(event.relatedTarget))) {
        showCursor(hit.lane, document.activeElement === hit.lane ? Number(hit.lane.dataset.pointMs || 0) : null);
    }
});

document.addEventListener("focusin", (event) => {
    const hit = laneOf(event);
    if (hit) {
        showCursor(hit.lane, Number(hit.lane.dataset.pointMs || 0));
    }
});

document.addEventListener("focusout", (event) => {
    const hit = laneOf(event);
    if (hit) {
        showCursor(hit.lane, null);
    }
});

document.addEventListener("keydown", (event) => {
    const hit = laneOf(event);
    const panel = hit?.lane.closest("[data-speech-panel]");
    if (!hit || !(panel instanceof HTMLElement) || !["ArrowLeft", "ArrowRight", "Home", "End", "Enter", " "].includes(event.key)) {
        return;
    }
    event.preventDefault();
    const name = /** @type {StripLane} */ (hit.lane.dataset.lane || "speech");
    const shown = panel.dataset.hasAfter === "1" ? view : "now";
    const steps = stepsOf(panel, hit.lane, name, shown, hit.lengthMs);
    const point = Number(hit.lane.dataset.pointMs || 0);
    /** @type {number | undefined} */
    let next = point;
    if (event.key === "ArrowRight") {
        next = steps.find((at) => at > point);
    } else if (event.key === "ArrowLeft") {
        next = [...steps].reverse().find((at) => at < point);
    } else if (event.key === "Home") {
        next = steps[0];
    } else if (event.key === "End") {
        next = steps[steps.length - 1];
    }
    if (next === undefined) {
        return;
    }
    jumpTo(hit.lane, next);
    showCursor(hit.lane, Number(hit.lane.dataset.pointMs || next));
});

/**
 * The Ask Bazarr to Sync button of the strip that Edit Subtitles shows when it was opened from a
 * row of New Subtitles, while it can ask, or null.
 *
 * @param {ParentNode} root
 * @returns {HTMLButtonElement | null}
 */
function stripAsk(root) {
    const button = root.querySelector("#new-subtitles-strip [data-strip-ask=\"resync\"]");

    return button instanceof HTMLButtonElement && !button.disabled ? button : null;
}

registerActions({
    "subtitles.speech-ask-bazarr": (element) => {
        const root = element.closest("#subtitle-manager");
        stripAsk(root ?? document)?.click();
    },
    "subtitles.speech-view": (element) => {
        view = element.dataset.view === "now" ? "now" : "after";
        const root = element.closest("#subtitle-manager");
        if (root) {
            paintSpeech(root);
        }
    },
    "subtitles.speech-seek": (element) => {
        const panel = element.closest("[data-speech-panel]");
        const root = element.closest("#subtitle-manager");
        const host = root?.querySelector("[data-step-player]");
        const player = root ? stepPlayer(root) : null;
        if (!(panel instanceof HTMLElement) || !root || !player || !(host instanceof HTMLElement) || host.hidden) {
            return;
        }
        if (element.dataset.view === "after" && panel.dataset.hasAfter === "1" && view !== "after") {
            view = "after";
            paintSpeech(root);
        }
        followLane = null;
        listenTo(root, listenedTrack(panel));
        player.seek(seekSeconds(element, panel.dataset.hasAfter === "1" ? view : "now"));
        player.play();
    },
    "subtitles.speech-track": (element) => {
        const input = element.querySelector("input[name=\"speech_audio_track\"]");
        const value = element.dataset.track ?? (input instanceof HTMLInputElement ? input.value : "0");
        const track = Math.max(0, Math.trunc(Number(value || 0)));
        setOption(AUDIO_TRACK, track === 0 ? undefined : track);
        requestStepRender();
    },
    "subtitles.speech-keep-every": (element) => {
        const box = element instanceof HTMLInputElement ? element : element.querySelector("input[type=\"checkbox\"]");
        setOption(KEEP_EVERY_LINE, box instanceof HTMLInputElement && box.checked);
        requestStepRender();
    },
    "subtitles.speech-keep": (element) => {
        const key = focusKey();
        const line = Math.trunc(Number(element.dataset.line || 0));
        if (key && line > 0) {
            const choice = element.dataset.choice;
            setChoice(key, `${KEPT_LINE}${line}`, choice === "keep" || choice === "remove" ? choice : "");
            requestStepRender();
        }
    },
    "subtitles.speech-speeds": (element) => {
        const input = element.querySelector("input[name=\"speech_speeds\"]");
        const value = input instanceof HTMLInputElement ? input.value : "";
        setOption(SPEEDS, value === "" || value === "pal" ? undefined : value);
        requestStepRender();
    },
});
