import {formatClock} from "app/audio-player";
import {readingTimeMs} from "app/toast";

/**
 * The note that tells a person a video went on somewhere other than where they asked.
 *
 * A converted stream that copies the video can only start at a keyframe. Tabularr reads where
 * the keyframes are in most files, and a seek there lands where it was asked to. A file that has
 * no list of them, such as a transport stream, plays by a guess, and shaka then jumps from the
 * time asked for to the first picture it has. The note names both times, and it is told apart by
 * where the seek landed, so nothing has to know which files those are.
 *
 * A file that is still being copied has not got the part a person asked for yet, so the player
 * goes back to the newest part copied, and the note gives that reason in place of the other.
 */

/** How far from the time asked for a seek may land before the note says so, in seconds. */
const NOTICED_SECONDS = 1;

/** Two reads of one playhead position, which a browser may round, are this close in seconds. */
const SAME_POSITION_SECONDS = 0.01;

/**
 * @param {number} asked
 * @param {number} landed
 * @returns {string}
 */
export function seekNoteText(asked, landed) {
    return `This video can only start at certain points, so it plays from ${formatClock(landed)} instead of ${formatClock(asked)}.`;
}

/**
 * @param {number} landed
 * @returns {string}
 */
export function copyingNoteText(landed) {
    return `This video is still being copied, so it plays from ${formatClock(landed)}, the last part copied so far.`;
}

/**
 * Why the player itself moved the video: "copying" when it went back to the newest part of a file
 * still being copied, or "end" when it went back from past the end of the video.
 *
 * @typedef {"copying"|"end"} OwnMoveReason
 */

/**
 * Watches the seeks of one player and shows the note over its picture.
 *
 * A person seeks through a caller's {@link ask} or through shaka's own seek bar, which moves the
 * video element with no word to the page. So every move of the element counts as a person's
 * unless the player said it makes it itself: it calls `begin()` before it loads a stream, which
 * lasts until the stream can play, and `nudge()` for a single move, with the reason of a move back
 * to the newest part of a file still being copied. Shaka names its own moves
 * over a gap with `gapjumped`, and the first picture after such a move is where the seek landed.
 *
 * @param {HTMLElement} shakaHost
 * @param {HTMLVideoElement} videoEl
 */
export function createSeekNote(shakaHost, videoEl) {
    // A screen reader reads what appears inside a live region that was on the page before it.
    const region = document.createElement("div");
    region.className = "preview-seek-note";
    region.setAttribute("role", "status");
    shakaHost.appendChild(region);

    /** @type {number|null} the time a person asked for, until the video shows a picture there */
    let asked = null;
    /** @type {number|null} where shaka or the player moved the video last, until its event comes */
    let ownMove = null;
    /** Whether the player went back to the newest part copied since the time asked for. */
    let copying = false;
    let loading = false;
    let loadedFromStart = false;
    /** Where the video's first picture is, which a seek to its start lands on. */
    let opening = 0;
    let watching = false;
    let timer = 0;

    const hide = () => {
        window.clearTimeout(timer);
        region.replaceChildren();
    };
    /** @param {number} landed */
    const show = (landed) => {
        const text = copying ? copyingNoteText(landed) : seekNoteText(Number(asked), landed);
        const box = document.createElement("span");
        box.className = "preview-seek-note__text";
        box.textContent = text;
        region.replaceChildren(box);
        timer = window.setTimeout(hide, readingTimeMs(text, "info"));
    };

    const onSeeking = () => {
        const isOwn = ownMove !== null && Math.abs(videoEl.currentTime - ownMove) < SAME_POSITION_SECONDS;
        ownMove = null;
        if (!watching || loading || isOwn) {
            return;
        }
        hide();
        asked = videoEl.currentTime;
        copying = false;
    };
    const onSeeked = () => {
        if (asked === null || videoEl.seeking) {
            return;
        }
        const landed = videoEl.currentTime;
        if (Math.abs(landed - asked) > NOTICED_SECONDS && asked >= Math.max(NOTICED_SECONDS, opening)) {
            show(landed);
        }
        asked = null;
        copying = false;
    };
    const onCanPlay = () => {
        if (loading && loadedFromStart && asked === null) {
            opening = videoEl.currentTime;
        }
        loading = false;
    };
    const events = /** @type {Array<[string, () => void]>} */ ([["seeking", onSeeking], ["seeked", onSeeked], ["canplay", onCanPlay]]);
    events.forEach(([name, handler]) => videoEl.addEventListener(name, handler));

    return {
        /**
         * Starts the watch of a stream the player loads now, at `startTime` or at its beginning.
         * A file the browser plays directly lands every seek right, and shaka is not on it.
         *
         * @param {boolean} converted whether the stream comes over HLS
         * @param {number|null} startTime
         */
        begin(converted, startTime) {
            hide();
            asked = null;
            ownMove = null;
            copying = false;
            watching = converted;
            loading = true;
            loadedFromStart = startTime === null || startTime === 0;
        },
        /**
         * Notes the time a person asked for, so a seek made while the stream still loads counts.
         * @param {number} seconds
         */
        ask(seconds) {
            if (!watching) {
                return;
            }
            hide();
            asked = Number.isFinite(videoEl.duration) ? Math.min(seconds, videoEl.duration) : seconds;
            copying = false;
        },
        /**
         * Says that the video is moved by the player itself, at the position it has now.
         *
         * @param {OwnMoveReason|*} [reason] why, which shaka's own events leave out
         */
        nudge(reason) {
            ownMove = videoEl.currentTime;
            copying = reason === "copying";
        },
        destroy() {
            hide();
            events.forEach(([name, handler]) => videoEl.removeEventListener(name, handler));
        },
    };
}
