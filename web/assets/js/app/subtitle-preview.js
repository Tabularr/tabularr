import {requestJson} from "app/json-request";
import {registerActions} from "app/actions";
import {addMercureTopicsFromUrl, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";
import {decideVideoPlayback} from "app/playback-consent";
import {mountVideoPlayer} from "app/player-mount";
import {hearInPageAndWindow, placeInPage} from "app/player-runtime";
import {audioBar, drawAudioMenu, startingAudio, subtitleLanguage} from "app/subtitle-audio";
import {activeCueRow, cueEntries, markPlayingRow, paintCueRows, revealRow, searchCueRows, sortCueRows} from "app/subtitle-cue-table";

/**
 * The preview column of Edit Subtitles: the player for the focused source, its cue table and
 * its coverage bar.
 *
 * The server renders the column as `partials/subtitle-preview.php`, and this module mounts it
 * through `data-on-mount`. A column swapped out for another source of the same video hands
 * its player to the new column rather than tearing it down, so moving the focus between the
 * tracks of one video never restarts a stream. A player nobody reclaims is destroyed, which
 * stops its HLS sessions. A video with more than one audio track gets the audio track menu of
 * `app/subtitle-audio` below the player, which follows the player to the next column, and a
 * column of a subtitle in another language switches to its language's audio unless a track was
 * picked for the video.
 *
 * Follow video keeps the playing cue in view. A scroll of the cue list that a person makes, with
 * the wheel, a touch, the scroll bar, or a key, turns it off and its switch shows Off, so the
 * list stays where the person put it while the video plays, and turning the switch on again
 * scrolls back to the playing cue. The scrolls Follow video makes itself leave it on. The next
 * column of the same video, which takes the player, keeps Follow video as the last column left it,
 * and a column of another video starts with it on.
 *
 * A pending embedded track waits for `embedded.text.extracted` on its video's topic and then
 * asks for the column again. Nothing polls. Mounting, collapsing and expanding dispatch
 * `subtitle-preview:toggle` with `{collapsed}`, for the modal that sizes the column.
 */

/** How long a parked player waits for a column of its video before it is destroyed. */
const PARK_MS = 1500;

/**
 * How long after a person's wheel, touch, key, or press in a cue list a scroll of the list counts
 * as theirs, long enough for the glide a touchpad or a touch screen adds after the input ends.
 */
const PERSON_SCROLL_MS = 1500;

/** When a person last used the wheel, a touch, a key, or a press that can scroll a cue list. */
let personInputAt = -Infinity;

/** Whether a press that began in a cue list, such as a drag of its scroll bar, is still held. */
let pressHeld = false;

/**
 * @typedef {Object} ColumnState
 * @property {number} videoId
 * @property {AbortController} abort
 * @property {ReturnType<typeof mountVideoPlayer> | null} player
 * @property {boolean} started whether the player was asked for, which a collapsed column defers
 * @property {boolean} follow
 * @property {number} autoTop where Follow video last left the cue list's scroll position
 * @property {import("app/subtitle-cue-table").CueEntry[]} entries
 * @property {import("app/subtitle-cue-table").ListRow | null} playing
 * @property {Array<() => void>} offs
 * @property {PlayerAudio | null} audio the video's audio tracks and the stream the player plays
 */

/**
 * @typedef {Object} PlayerAudio
 * @property {Array<*>} tracks the `audio_tracks` of `/ui/files/{id}/mediainfo`
 * @property {number} fallback the stream playback chose, the default or the first
 * @property {number} index the stream the player plays now
 */

/** @type {Map<HTMLElement, ColumnState>} */
const columns = new Map();

/**
 * A player whose column was removed, kept briefly for the next column of the same video, with
 * whether Follow video was on, which that column takes as it was left.
 */
/** @type {{videoId: number, player: ReturnType<typeof mountVideoPlayer>, playing: boolean, audio: PlayerAudio | null, follow: boolean, timer: number} | null} */
let parked = null;

/** Watches the document for a mounted column leaving it, while any column is mounted. */
/** @type {MutationObserver | null} */
let observer = null;

/**
 * Mounts one column: the player, the Follow video tracking and the wait for a pending track.
 *
 * @param {HTMLElement} column
 */
export function mountColumn(column) {
    if (columns.has(column)) {
        return;
    }
    const videoId = Number(column.dataset.videoId || 0);
    /** @type {ColumnState} */
    const state = {videoId, abort: new AbortController(), player: null, started: false, follow: true, autoTop: 0, entries: [], playing: null, offs: [], audio: null};
    columns.set(column, state);
    watchRemovals();

    const table = /** @type {HTMLTableElement | null} */ (column.querySelector(".sp-cues"));
    if (table) {
        paintCueRows(table);
    }
    state.entries = table ? cueEntries(table) : [];
    const scroller = column.querySelector(".sp-cues-scroll");
    if (scroller instanceof HTMLElement) {
        state.autoTop = scroller.scrollTop;
        scroller.addEventListener("scroll", () => onCueListScroll(column, state, scroller), {passive: true, signal: state.abort.signal});
    }
    if (column.dataset.mercureUrl) {
        waitForExtraction(column, state);
    }
    if (videoId > 0 && !column.classList.contains("is-collapsed")) {
        void attachPlayer(column, state);
    }
    // A column requested folded can arrive after the user opened the grid again, so the
    // modal follows the fold of each column that lands.
    column.dispatchEvent(new CustomEvent("subtitle-preview:toggle", {bubbles: true, detail: {collapsed: column.classList.contains("is-collapsed")}}));
}

/**
 * Releases a column that left the document. Its player is parked for the next column of the
 * same video.
 *
 * @param {HTMLElement} column
 */
export function unmountColumn(column) {
    const state = columns.get(column);
    if (!state) {
        return;
    }
    columns.delete(column);
    state.abort.abort();
    state.offs.forEach((off) => off());
    removeMercureTopics(topicKey(column));
    if (state.player) {
        park(state.videoId, state.player, state.audio, state.follow);
    }
    if (columns.size === 0 && observer) {
        observer.disconnect();
        observer = null;
    }
}

/** @param {HTMLElement} column */
function topicKey(column) {
    return "subtitle-preview:" + String(column.dataset.source || "");
}

/**
 * Subscribes to the video's extraction topic and asks for the column again when the end is
 * published. The dev server has no hub, so the column also offers Check Again.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 */
function waitForExtraction(column, state) {
    addMercureTopicsFromUrl(topicKey(column), String(column.dataset.mercureUrl));
    const eventName = window.mediaUiBootstrap?.mercure?.events?.EMBEDDED_TEXT_EXTRACTED || "embedded.text.extracted";
    state.offs.push(onMercureEvent(eventName, (frame) => {
        let payload = frame.data;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        if (Number(payload?.media_file_id) === state.videoId) {
            void refreshColumn(column);
        }
    }));
    // An extraction that ended before the video's topic reached the hub, or while live updates
    // were down, sent its end to nobody, so the column is asked for again each time they open.
    state.offs.push(onMercureOpen(() => void refreshColumn(column)));
}

/**
 * Asks the server for the column again, which swaps it in place.
 *
 * @param {HTMLElement} column * @returns {Promise<void>} settles once the answer is swapped in
 */
function refreshColumn(column) {
    const url = column.dataset.refreshUrl;
    if (!url || !window.htmx) {
        return Promise.resolve();
    }
    const collapsed = column.classList.contains("is-collapsed") ? "&collapsed=1" : "";

    return Promise.resolve(window.htmx.ajax("GET", url + collapsed, {target: column, swap: "outerHTML"}));
}

/**
 * Gives the column a player: the parked one when it plays the same video, or a new one once
 * the playback decision is made. The subtitle the player shows is fetched meanwhile.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 */
async function attachPlayer(column, state) {
    const host = /** @type {HTMLElement | null} */ (column.querySelector("[data-player-host]"));
    if (!host || state.started || column.dataset.playerKind === "none") {
        return;
    }
    state.started = true;
    const subtitlesPromise = playerSubtitles(column, state.abort.signal);
    const reused = reclaim(state.videoId);
    if (!reused) {
        await startPlayer(column, state, host, subtitlesPromise, {});
        return;
    }
    host.appendChild(reused.player.root);
    state.player = reused.player;
    keepFollow(column, state, reused.follow);
    if (reused.audio !== null) {
        const audio = reused.audio;
        const wanted = startingAudio(state.videoId, audio.tracks, subtitleLanguage(String(column.dataset.source || "")), audio.fallback);
        if (wanted !== audio.index) {
            audio.index = wanted;
            void reused.player.setAudio(wanted);
        }
        state.audio = audio;
        drawAudioMenu(audioBar(host), state.videoId, audio.tracks, audio.index, reused.player, (index) => {
            audio.index = index;
        });
    }
    trackPlayback(column, state);
    const subtitles = await subtitlesPromise;
    if (state.abort.signal.aborted) {
        return;
    }
    await reused.player.setSubtitles(subtitles);
    if (reused.playing) {
        reused.player.play();
    }
}

/**
 * Decides how the video plays, asking for conversion consent when it must, and mounts the
 * player. The declined panel's one-time conversion comes back here with its consent.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 * @param {HTMLElement} host
 * @param {Promise<import("app/player-mount").SubtitleSource[]>} subtitlesPromise
 * @param {{forceTranscodeConsent?: boolean, forceTranscodeResolution?: string}} consent
 */
async function startPlayer(column, state, host, subtitlesPromise, consent) {
    const info = await requestJson("/ui/files/" + state.videoId + "/mediainfo", {signal: state.abort.signal}).then((result) => {
            return result.ok ? result.data : null;
        });
    if (state.abort.signal.aborted) {
        return;
    }
    const playback = await decideVideoPlayback(host, state.abort, info?.data ?? null, {
        ...consent,
        onConvertOnce: (resolution) => void startPlayer(column, state, host, subtitlesPromise, {
            forceTranscodeConsent: true, forceTranscodeResolution: resolution,
        }),
    });
    const subtitles = await subtitlesPromise;
    if (playback.outcome !== "play" || state.abort.signal.aborted) {
        return;
    }
    host.replaceChildren(...host.querySelectorAll(".sp-player-note"));
    const tracks = info?.data?.audio_tracks ?? [];
    /** @type {PlayerAudio} */
    const audio = {tracks, fallback: playback.audioIndex, index: playback.audioIndex};
    audio.index = startingAudio(state.videoId, tracks, subtitleLanguage(String(column.dataset.source || "")), playback.audioIndex);
    state.audio = audio;
    state.player = mountVideoPlayer(host, {
        mediaFileId: info?.data?.media_file_id ?? state.videoId,
        serveUrl: "/ui/files/" + (info?.data?.media_file_id ?? state.videoId) + "/serve",
        canDirectPlay: playback.canDirectPlay,
        videoCodecParam: playback.videoCodecParam,
        audioIndex: audio.index,
        subtitles,
        autoplay: consent.forceTranscodeConsent === true,
    });
    drawAudioMenu(audioBar(host), state.videoId, tracks, audio.index, state.player, (index) => {
        audio.index = index;
    });
    trackPlayback(column, state);
}

/**
 * The subtitle the player shows for the column's source: its text for the cue layer or
 * JASSUB, or its PGS stream for the bitmap renderer.
 *
 * @param {HTMLElement} column
 * @param {AbortSignal} signal
 * @returns {Promise<import("app/player-mount").SubtitleSource[]>}
 */
async function playerSubtitles(column, signal) {
    const kind = String(column.dataset.playerKind || "");
    const url = String(column.dataset.playerUrl || "");
    if (url === "" || kind === "") {
        return [];
    }
    if (kind === "bitmap") {
        return [{kind: "bitmap", url}];
    }
    const text = await fetch(url, {credentials: "same-origin", signal})
        .then((response) => response.ok ? response.text() : null)
        .catch(() => null);
    if (text === null) {
        return [];
    }

    return kind === "ass" ? [{kind: "ass", text}] : [{kind: "text", text}];
}

/**
 * Follows the playhead in the cue table and on the coverage bar.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 */
function trackPlayback(column, state) {
    const player = state.player;
    if (!player) {
        return;
    }
    const scroller = /** @type {HTMLElement | null} */ (column.querySelector(".sp-cues-scroll"));
    const coverage = /** @type {HTMLElement | null} */ (column.querySelector(".sp-coverage"));
    const head = /** @type {HTMLElement | null} */ (column.querySelector(".sp-cov-head"));
    const axisMs = Number(coverage?.dataset.axisMs || 0);
    state.offs.push(player.onTimeUpdate((seconds) => {
        const timeMs = seconds * 1000;
        if (scroller) {
            const next = activeCueRow(state.entries, timeMs);
            markPlayingRow(scroller, state.playing, next, state.follow);
            state.playing = next;
            if (state.follow) {
                state.autoTop = scroller.scrollTop;
            }
        }
        if (head && axisMs > 0) {
            head.hidden = false;
            head.style.left = Math.min(100, timeMs / axisMs * 100).toFixed(2) + "%";
        }
    }));
}

/**
 * Turns Follow video off when a person scrolled the cue list. A scroll counts as theirs when it
 * comes soon after their input and moved the list away from where Follow video left it, so the
 * scrolls Follow video makes itself, and a list that moves while nobody touched it, as one the
 * search shortens does, leave Follow video on.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 * @param {HTMLElement} scroller
 */
function onCueListScroll(column, state, scroller) {
    if (!state.follow || Math.abs(scroller.scrollTop - state.autoTop) <= 1) {
        return;
    }
    if (!pressHeld && Date.now() - personInputAt > PERSON_SCROLL_MS) {
        return;
    }
    state.follow = false;
    const toggle = column.querySelector('[data-action-change="subtitle-preview.follow"]');
    if (toggle instanceof HTMLInputElement) {
        toggle.checked = false;
    }
}

/**
 * Notes a person's input that can scroll a cue list: the wheel, a touch, or a press inside one,
 * and a key anywhere but in a field that takes text, because a key scrolls the list a person
 * last clicked in while the focus stays on the page.
 *
 * @param {Event} event
 */
function onPersonInput(event) {
    const target = event.target instanceof Element ? event.target : null;
    if (event.type === "keydown") {
        if (target?.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]')) {
            return;
        }
    } else if (event.type === "pointerup" || event.type === "pointercancel") {
        pressHeld = false;
    } else if (!target?.closest(".sp-cues-scroll")) {
        return;
    } else if (event.type === "pointerdown") {
        pressHeld = true;
    }
    personInputAt = Date.now();
}

/**
 * Keeps a removed column's player for {@link PARK_MS}, destroying any player parked before.
 *
 * @param {number} videoId
 * @param {ReturnType<typeof mountVideoPlayer>} player
 * @param {PlayerAudio | null} audio
 * @param {boolean} follow whether Follow video was on in the column
 */
function park(videoId, player, audio, follow) {
    destroyParked();
    const playing = player.video.dataset.spPlaying === "1";
    player.root.remove();
    parked = {videoId, player, playing, audio, follow, timer: window.setTimeout(destroyParked, PARK_MS)};
}

/**
 * Sets Follow video in a column that took the player of the last column of its video, and its
 * switch with it, so the setting stays as the person left it.
 *
 * @param {HTMLElement} column
 * @param {ColumnState} state
 * @param {boolean} follow
 */
function keepFollow(column, state, follow) {
    state.follow = follow;
    const toggle = column.querySelector('[data-action-change="subtitle-preview.follow"]');
    if (toggle instanceof HTMLInputElement) {
        toggle.checked = follow;
    }
}

/**
 * Takes the parked player when it plays this video.
 *
 * @param {number} videoId
 */
function reclaim(videoId) {
    if (!parked || parked.videoId !== videoId) {
        destroyParked();
        return null;
    }
    const taken = parked;
    window.clearTimeout(taken.timer);
    parked = null;

    return taken;
}

function destroyParked() {
    if (!parked) {
        return;
    }
    window.clearTimeout(parked.timer);
    parked.player.destroy();
    parked = null;
}

/**
 * Unmounts a column the moment it leaves the document, whoever removed it: an htmx swap, a
 * modal closing, or a parent replaced wholesale.
 */
function watchRemovals() {
    if (observer || typeof MutationObserver === "undefined") {
        return;
    }
    observer = new MutationObserver(() => {
        for (const column of [...columns.keys()]) {
            if (!column.isConnected) {
                unmountColumn(column);
            }
        }
    });
    observer.observe(document.body, {childList: true, subtree: true});
}

/**
 * The column an action ran in, and its state.
 *
 * @param {HTMLElement} element
 * @returns {{column: HTMLElement, state: ColumnState | undefined} | null}
 */
function columnOf(element) {
    const column = /** @type {HTMLElement | null} */ (element.closest(".subtitle-preview"));

    return column ? {column, state: columns.get(column)} : null;
}

/**
 * Collapses the column to its rail or expands it, and tells the modal.
 *
 * @param {HTMLElement} element
 * @param {boolean} collapsed
 */
function setColumnCollapsed(element, collapsed) {
    const found = columnOf(element);
    if (!found) {
        return;
    }
    found.column.classList.toggle("is-collapsed", collapsed);
    if (collapsed) {
        found.state?.player?.video.pause();
    } else if (found.state && found.state.videoId > 0) {
        void attachPlayer(found.column, found.state);
    }
    found.column.dispatchEvent(new CustomEvent("subtitle-preview:toggle", {bubbles: true, detail: {collapsed}}));
}

/**
 * Folds or opens the column an element holds, when it holds one that stands otherwise.
 *
 * @param {Element} host
 * @param {boolean} collapsed
 */
export function foldPreviewIn(host, collapsed) {
    const column = host.querySelector(".subtitle-preview");
    if (column instanceof HTMLElement && column.classList.contains("is-collapsed") !== collapsed) {
        setColumnCollapsed(column, collapsed);
    }
}

/**
 * Plays from a cue the user double-clicked.
 *
 * @param {MouseEvent} event
 */
function onCueDoubleClick(event) {
    const row = event.target instanceof Element ? event.target.closest(".subtitle-preview .sp-cues tbody tr") : null;
    if (!(row instanceof HTMLTableRowElement)) {
        return;
    }
    const found = columnOf(row);
    const player = found?.state?.player;
    if (!player) {
        return;
    }
    player.seek(Number(row.dataset.start || 0) / 1000);
    player.play();
}

/**
 * Remembers whether a column's player was playing, so a player moved to the next column
 * resumes. A pause while the video is out of the document is the move itself and does not
 * count.
 *
 * @param {Event} event
 */
function onMediaState(event) {
    const video = event.target;
    if (!(video instanceof HTMLVideoElement) || (video.isConnected && !placeInPage(video).closest(".sp-player"))) {
        return;
    }
    if (event.type === "playing") {
        video.dataset.spPlaying = "1";
    } else if (video.isConnected) {
        video.dataset.spPlaying = "0";
    }
}

document.addEventListener("dblclick", onCueDoubleClick);
["wheel", "touchstart", "touchmove", "touchend", "pointerdown", "pointerup", "pointercancel", "keydown"].forEach((name) => {
    document.addEventListener(name, onPersonInput, {capture: true, passive: true});
});
hearInPageAndWindow(document, ["playing", "pause"], onMediaState);

registerActions({
    "subtitle-preview.mount": (element) => mountColumn(element),
    "subtitle-preview.collapse": (element) => setColumnCollapsed(element, true),
    "subtitle-preview.expand": (element) => setColumnCollapsed(element, false),
    "subtitle-preview.refresh": (element) => {
        const found = columnOf(element);

        return found ? refreshColumn(found.column) : undefined;
    },
    "subtitle-preview.toggle-raw": (element) => {
        const found = columnOf(element);
        const raw = /** @type {HTMLElement | null} */ (found?.column.querySelector(".sp-raw") ?? null);
        if (!found || !raw) {
            return;
        }
        const showing = !found.column.classList.contains("is-raw");
        found.column.classList.toggle("is-raw", showing);
        raw.hidden = !showing;
        element.setAttribute("aria-pressed", showing ? "true" : "false");
        if (showing && raw.childElementCount === 0 && element.dataset.rawUrl && window.htmx) {
            window.htmx.ajax("GET", element.dataset.rawUrl, {target: raw, swap: "innerHTML"});
        }
    },
    "subtitle-preview.search": (element) => {
        const table = /** @type {HTMLTableElement | null} */ (columnOf(element)?.column.querySelector(".sp-cues") ?? null);
        if (table && element instanceof HTMLInputElement) {
            searchCueRows(table, element.value);
        }
    },
    "subtitle-preview.follow": (element) => {
        const found = columnOf(element);
        const state = found?.state;
        if (!found || !state || !(element instanceof HTMLInputElement)) {
            return;
        }
        state.follow = element.checked;
        const scroller = found.column.querySelector(".sp-cues-scroll");
        if (state.follow && state.playing && scroller instanceof HTMLElement) {
            revealRow(scroller, state.playing);
            state.autoTop = scroller.scrollTop;
        }
    },
    "subtitle-preview.timing": (element) => {
        const table = columnOf(element)?.column.querySelector(".sp-cues");
        if (table && element instanceof HTMLInputElement) {
            table.classList.toggle("is-timing", element.checked);
        }
    },
    "subtitle-preview.sort": (element) => {
        const table = /** @type {HTMLTableElement | null} */ (element.closest("table"));
        const heading = element.closest("th");
        if (table && heading instanceof HTMLTableCellElement) {
            sortCueRows(table, heading);
        }
    },
    "subtitle-preview.seek-coverage": (element, event) => {
        const player = columnOf(element)?.state?.player;
        const axisMs = Number(element.dataset.axisMs || 0);
        if (!player || axisMs <= 0 || !(event instanceof MouseEvent)) {
            return;
        }
        const box = element.getBoundingClientRect();
        const share = box.width > 0 ? Math.min(1, Math.max(0, (event.clientX - box.left) / box.width)) : 0;
        player.seek(share * axisMs / 1000);
        player.play();
    },
});

/** Resets the module between tests. Nothing else calls it. */
export function resetSubtitlePreviewForTests() {
    [...columns.keys()].forEach(unmountColumn);
    destroyParked();
    personInputAt = -Infinity;
    pressHeld = false;
}
