/**
 * Whether the Edit step of Edit Subtitles follows its video, and the time it follows it at.
 *
 * While the video plays, the Edit step is told the video's time for every frame the browser draws,
 * because the video's own `timeupdate` event comes only a few times a second, and the waveform
 * would move in steps. Some browsers also give `currentTime` in steps of a tenth of a second or
 * less, so {@link tellTime} runs a clock between two of them and keeps it close to the video.
 *
 * Following starts with Play and with a move of the video, such as a click on the sound or the
 * player's time bar. It stops when a person moves the waveform or the list, which those two say
 * through {@link movedByPerson}, so it never pulls the view away from what they look at. A player
 * that loads its stream again and plays on by itself changes nothing, because nobody pressed Play.
 *
 * With each time, the Edit step is told what may scroll: `follow` while it follows the playing
 * video, `show` after the paused video was moved, which only brings what is out of view into view,
 * and `still` otherwise. Nothing may scroll while Auto Scroll is off, while a person drags a box,
 * or while the cursor is in a text box of a row.
 */

import {AUTO_SCROLL_EVENT, autoScroll} from "app/subtitle-step-layout";

/**
 * @typedef {{at: number, now: number, seen: number, since: number}} Clock the time told last and
 *   when, and the time the video gave last and since when
 * @typedef {"follow" | "show" | "still"} How
 * @typedef {{
 *   tell: (root: HTMLElement, ms: number, how: How, dt: number) => void,
 *   held: (root: HTMLElement) => boolean,
 * }} Follower
 * @typedef {{following: boolean, playing: boolean, loaded: boolean, reloading: boolean, frame: number, ms: number, clock: Clock | null}} State
 */

/** How long the clock runs on while the video gives the same time, in milliseconds. */
const RUN_ON = 250;

/** How far the clock may be from the video before it jumps there, in milliseconds. */
const JUMP = 300;

/** A move of the video by more than this, in milliseconds, is a person's and not the player's own. */
const MOVE = 1000;

/** @type {WeakMap<HTMLVideoElement, State>} */
const states = new WeakMap();

/** @type {Follower | null} */
let follower = null;

/** @param {Follower} given the Edit step's own handling of a time, and whether a person holds the view */
export function onFollow(given) {
    follower = given;
}

/**
 * @param {number} ms the video's time
 * @param {number} now
 * @returns {Clock}
 */
export function newClock(ms, now) {
    return {at: ms, now, seen: ms, since: now};
}

/**
 * The video's time at a frame, in milliseconds, which moves evenly although the video gives its own
 * in steps. The clock closes in on the video's time, jumps where the video jumped, and stands still
 * while the video waits for data or gives no new time.
 *
 * @param {Clock} clock
 * @param {number} now the frame's time
 * @param {number} given the video's `currentTime` in milliseconds
 * @param {number} rate
 * @param {boolean} ready whether the video has the data to play on
 * @returns {number}
 */
export function tellTime(clock, now, given, rate, ready) {
    const dt = Math.max(0, now - clock.now);
    clock.now = now;
    if (given !== clock.seen) {
        clock.seen = given;
        clock.since = now;
    }
    const runs = ready && now - clock.since < RUN_ON;
    const video = runs ? given + (now - clock.since) * rate : given;
    const even = clock.at + (runs ? dt * rate : 0);
    clock.at = Math.abs(video - even) > JUMP * Math.max(1, rate) ? video : Math.max(clock.at, even + (video - even) * Math.min(1, dt / 200));
    return clock.at;
}

/**
 * How much of a distance is left after a frame, so a view glides to its place in about a quarter of
 * a second. A person whose system asks for less motion sees the view jump.
 *
 * @param {number} distance in pixels
 * @param {number} dt the time since the last frame, in milliseconds
 * @returns {number}
 */
export function glide(distance, dt) {
    const still = typeof window.matchMedia === "function" && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const left = distance * Math.exp(-dt / 70);
    return still || Math.abs(left) < 0.5 ? 0 : left;
}

/**
 * The video of the Edit step in a dialog, or null in another step and before the video loads.
 *
 * @param {HTMLElement} root
 * @returns {HTMLVideoElement | null}
 */
function videoOf(root) {
    const video = root.querySelector("[data-edit-table]") ? root.querySelector("[data-step-player] video") : null;
    return video instanceof HTMLVideoElement ? video : null;
}

/**
 * @param {HTMLVideoElement} video
 * @returns {State}
 */
function stateOf(video) {
    const known = states.get(video);
    if (known) {
        return known;
    }
    const state = {following: false, playing: false, loaded: video.readyState > 1, reloading: false, frame: 0, ms: video.currentTime * 1000, clock: null};
    states.set(video, state);
    return state;
}

/**
 * The time of the Edit step's video in milliseconds, as it was told last, or null with no video.
 *
 * @param {HTMLElement} root
 * @returns {number | null}
 */
export function videoMs(root) {
    const video = videoOf(root);
    return video ? stateOf(video).ms : null;
}

/**
 * Whether the waveform and the list follow the playing video now.
 *
 * @param {HTMLElement} root
 * @returns {boolean}
 */
export function isFollowing(root) {
    const video = videoOf(root);
    return video !== null && !video.paused && stateOf(video).following && autoScroll(root);
}

/**
 * Stops following, because a person moved the waveform or the list, until the next Play or the next
 * move of the video.
 *
 * @param {HTMLElement} root
 */
export function movedByPerson(root) {
    const video = videoOf(root);
    if (video) {
        stateOf(video).following = false;
    }
}

/**
 * Follows the video again, because a person moved it from the list or the waveform.
 *
 * @param {HTMLElement} root
 */
export function followVideo(root) {
    const video = videoOf(root);
    if (video) {
        stateOf(video).following = true;
    }
}

/**
 * Tells the Edit step the video's time, and what may scroll to it.
 *
 * @param {HTMLElement} root
 * @param {HTMLVideoElement} video
 * @param {State} state
 * @param {boolean} moved whether the video was moved rather than played on
 * @param {number} dt
 */
function tell(root, video, state, moved, dt) {
    const free = follower !== null && autoScroll(root) && !follower.held(root);
    const how = free && !video.paused && state.following ? "follow" : free && video.paused && moved ? "show" : "still";
    follower?.tell(root, state.ms, how, dt);
}

/**
 * Tells the Edit step the time for every frame until the video stops or leaves the dialog.
 *
 * @param {HTMLVideoElement} video
 * @param {State} state
 */
function run(video, state) {
    if (state.frame !== 0) {
        return;
    }
    state.clock = null;
    const draw = (/** @type {number} */ now) => {
        state.frame = 0;
        const root = rootOf(video);
        if (!root || video.paused) {
            return;
        }
        const given = video.currentTime * 1000;
        const dt = state.clock ? now - state.clock.now : 16;
        state.clock ??= newClock(given, now);
        state.ms = tellTime(state.clock, now, given, video.playbackRate, video.readyState > 2);
        state.frame = requestAnimationFrame(draw);
        tell(root, video, state, false, dt);
    };
    state.frame = requestAnimationFrame(draw);
}

/**
 * The dialog whose Edit step shows this video, or null.
 *
 * @param {HTMLVideoElement} video
 * @returns {HTMLElement | null}
 */
function rootOf(video) {
    const root = video.closest("#subtitle-manager");
    return root instanceof HTMLElement && video.isConnected && videoOf(root) === video ? root : null;
}

/** @param {Event} event a media event of the Edit step's video */
function heard(event) {
    const video = event.target;
    const root = video instanceof HTMLVideoElement ? rootOf(video) : null;
    if (!root || !(video instanceof HTMLVideoElement)) {
        return;
    }
    const state = stateOf(video);
    if (event.type === "emptied") {
        state.reloading = state.playing;
        state.playing = false;
        state.loaded = false;
        return;
    }
    if (event.type === "loadeddata") {
        state.loaded = true;
    }
    if (event.type === "play") {
        state.following ||= !state.reloading;
        state.reloading = false;
        state.playing = true;
        run(video, state);
        return;
    }
    if (event.type === "pause" || event.type === "ended") {
        state.playing = false;
    }
    if (video.readyState === 0) {
        // A stream that loads again has no time of its own yet.
        return;
    }
    const given = video.currentTime * 1000;
    // A stream that loads takes its video to its start, or back to where it was, by itself.
    const moved = event.type === "seeking" && state.loaded && Math.abs(given - state.ms) > 1;
    if (moved && Math.abs(given - state.ms) > MOVE) {
        state.following = true;
    }
    if (video.paused || moved) {
        state.ms = given;
        state.clock = null;
        tell(root, video, state, moved, 0);
    }
}

// Media events do not bubble, so the document hears them on their way down.
for (const name of ["play", "pause", "ended", "seeking", "seeked", "timeupdate", "emptied", "loadeddata"]) {
    document.addEventListener(name, heard, true);
}

// Auto Scroll turned on follows a playing video at once.
document.addEventListener(AUTO_SCROLL_EVENT, (event) => {
    if (event.target instanceof HTMLElement && autoScroll(event.target)) {
        followVideo(event.target);
    }
}, true);
