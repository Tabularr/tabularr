/**
 * The optional video of a step 2 panel: the focused subtitle's video with the subtitle as
 * it is now, mounted when `app/subtitle-step-layout` first shows it. A host marked
 * `data-step-poster` shows its panel's still frame until Play is pressed, and mounts then.
 *
 * The panel's player host keeps its element across the redraws of step 2 while it shows the
 * same subtitle, so a Keep or an option change never restarts the stream. A host that
 * leaves the page takes its player with it, which stops the HLS sessions. Double-clicking a
 * cue in the diff plays the video from it. A video with more than one audio track gets the
 * audio track menu of `app/subtitle-audio` below it.
 */

import {extractErrorMessage} from "app/core";
import {emptyLineHtml} from "app/empty-state";
import {requestJson} from "app/json-request";
import {decideVideoPlayback} from "app/playback-consent";
import {mountVideoPlayer} from "app/player-mount";
import {audioBar, audioPicked, drawAudioMenu, startingAudio, subtitleLanguage} from "app/subtitle-audio";
import {registerActions} from "app/actions";

/**
 * @typedef {{kind: "ass" | "text", text: string}} StepSubtitle
 * @typedef {{text: string, drawn: string}} EditedAss the whole ASS text, and the part of it the renderer needs when it drew the file before
 * @typedef {{abort: AbortController, player: ReturnType<typeof mountVideoPlayer> | null, source: StepSubtitle[], shown: StepSubtitle[] | null, tracks: Array<*>, audio: number | null}} Mount
 */

/** @type {Map<HTMLElement, Mount>} */
const mounts = new Map();

/** @type {WeakMap<HTMLElement, StepSubtitle[]>} the subtitle a panel asked a host to show in place of its source */
const chosen = new WeakMap();

/** @type {WeakMap<HTMLElement, (source: string) => EditedAss | null>} what turns the file's ASS text into the text a panel shows */
const edits = new WeakMap();

/**
 * Shows these subtitles on the panel's video in place of the focused subtitle as it is now,
 * or the subtitle itself again with null. A host not mounted yet shows them once it mounts.
 *
 * @param {ParentNode} root
 * @param {StepSubtitle[] | null} subtitles
 */
export function useSubtitles(root, subtitles) {
    const host = root.querySelector("[data-step-player]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    edits.delete(host);
    if (subtitles === null) {
        chosen.delete(host);
    } else {
        chosen.set(host, subtitles);
    }
    const state = mounts.get(host);
    if (state?.player) {
        showSubtitles(host, state);
    }
}

/**
 * Shows the panel's ASS file with a person's unsaved edits, which `write` puts in the file's own text,
 * and draws it in place of the text shown before, so the video plays on. A host not mounted yet
 * asks `write` once it has read the file. Where `write` gives no text, or the video's subtitle
 * could not be read, the panel shows what `fallback` gives.
 *
 * @param {ParentNode} root
 * @param {(source: string) => EditedAss | null} write
 * @param {() => StepSubtitle[]} fallback
 */
export function useEditedAss(root, write, fallback) {
    const host = root.querySelector("[data-step-player]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    const state = mounts.get(host);
    const source = state?.source[0];
    const edited = source?.kind === "ass" ? write(source.text) : null;
    if (edited !== null) {
        replaceAss(root, edited.text, edited.drawn);
    } else if (state?.player) {
        useSubtitles(root, fallback());
    }
    edits.set(host, (text) => {
        const own = write(text);
        chosen.set(host, own === null ? fallback() : [{kind: "ass", text: own.text}]);
        return own;
    });
}

/**
 * Draws this ASS text on the panel's video at once, in place of the ASS the panel shows, and
 * remembers it, so the redraw that brings the same script restarts nothing.
 *
 * @param {ParentNode} root
 * @param {string} text
 * @param {string} [drawn] the text without what the renderer holds from the text it drew before, as
 *   the fonts inside the file
 */
export function replaceAss(root, text, drawn = text) {
    const host = root.querySelector("[data-step-player]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    const subtitles = [{kind: /** @type {"ass"} */ ("ass"), text}];
    chosen.set(host, subtitles);
    const state = mounts.get(host);
    if (!state?.player || sameSubtitles(state.shown, subtitles)) {
        return;
    }
    state.shown = subtitles;
    void state.player.replaceAssText(text, drawn).then((done) => {
        if (!done && state.shown === subtitles) {
            state.shown = null;
            showSubtitles(host, state);
        }
    });
}

/**
 * The panel's mounted player, or null before the video shows.
 *
 * @param {ParentNode} root
 * @returns {ReturnType<typeof mountVideoPlayer> | null}
 */
export function stepPlayer(root) {
    const host = root.querySelector("[data-step-player]");
    return host instanceof HTMLElement ? mounts.get(host)?.player ?? null : null;
}

/**
 * @param {StepSubtitle[] | null} shown
 * @param {StepSubtitle[]} wanted
 * @returns {boolean}
 */
function sameSubtitles(shown, wanted) {
    return shown !== null && shown.length === wanted.length
        && wanted.every((subtitle, index) => subtitle.kind === shown[index].kind && subtitle.text === shown[index].text);
}

/**
 * Gives the player the subtitles its host should show, unless it shows them already, so a
 * redraw that changed nothing never restarts the renderer.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 */
function showSubtitles(host, state) {
    const wanted = chosen.get(host) ?? state.source;
    if (state.player && !sameSubtitles(state.shown, wanted)) {
        state.shown = wanted;
        void state.player.setSubtitles(wanted);
    }
}

/**
 * Gives the Fix video the text of the side its Before and After switch shows, through
 * {@see useSubtitles}, so the stream keeps its playhead.
 *
 * @param {ParentNode} root
 */
export function syncFixPlayer(root) {
    const script = root.querySelector("[data-fix-text]");
    const host = root.querySelector("[data-step-player]");
    if (!script || !(host instanceof HTMLElement)) {
        return;
    }
    let texts;
    try {
        texts = JSON.parse(script.textContent || "{}");
    } catch {
        return;
    }
    const mode = host.dataset.fixMode === "before" ? "before" : "after";
    const text = String(texts[mode] || "");
    root.querySelectorAll("[data-action=\"subtitles.fix-video-mode\"]").forEach((button) => {
        button.classList.toggle("is-active", button.getAttribute("data-mode") === mode);
        button.setAttribute("aria-pressed", button.getAttribute("data-mode") === mode ? "true" : "false");
    });
    useSubtitles(root, text === "" ? null : [{kind: "text", text}]);
}

/**
 * Shows or hides the panel's video, mounting the player the first time it shows.
 *
 * @param {ParentNode} root
 * @param {boolean} on
 */
export function showVideo(root, on) {
    const host = root.querySelector("[data-step-player]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    const poster = host.dataset.stepPoster !== undefined && !mounts.has(host);
    host.hidden = !on || poster;
    if (!on) {
        mounts.get(host)?.player?.video.pause();
        return;
    }
    if (!poster && !mounts.has(host)) {
        void mount(host);
    }
}

/** Destroys every player whose host left the page. */
export function releaseDetached() {
    mounts.forEach((state, host) => {
        if (!host.isConnected) {
            state.abort.abort();
            state.player?.destroy();
            mounts.delete(host);
        }
    });
}

/**
 * The subtitle's text, null when the route answered nothing the player can show, or the
 * sentence the route answers with its 413 for a file too large for the player to read, which
 * shows in the video's place so the person learns why the subtitle is not shown.
 *
 * @param {Response} response
 * @returns {Promise<string | {tooLarge: string} | null>}
 */
async function subtitleAnswer(response) {
    if (response.ok) {
        return response.text();
    }
    if (response.status !== 413) {
        return null;
    }
    // The route answers the subtitle as text and a refusal as JSON, so one read serves both.
    let payload = null;
    try {
        payload = JSON.parse(await response.text());
    } catch {
        payload = null;
    }
    return {tooLarge: extractErrorMessage(payload, "The subtitle file is too large for the player to read.")};
}

/**
 * Decides how the video plays, asking for conversion consent when it must, and mounts the
 * player with the focused subtitle. A subtitle too large to read shows the route's sentence
 * in the video's place instead.
 *
 * @param {HTMLElement} host
 * @param {{forceTranscodeConsent?: boolean, forceTranscodeResolution?: string, autoplay?: boolean}} [consent]
 */
async function mount(host, consent = {}) {
    const videoId = Number(host.dataset.videoId || 0);
    if (videoId < 1) {
        return;
    }
    // The video's place is black in either theme, so everything drawn in it takes the dark
    // theme's colors: the question whether to convert the video, the sentence about a subtitle
    // too large to read, and the player with its own messages. The light theme's text measures
    // 1.43 to 1 on that black.
    host.dataset.theme = "dark";
    /** @type {Mount} */
    const state = {abort: new AbortController(), player: null, source: [], shown: null, tracks: [], audio: null};
    mounts.set(host, state);
    const [info, text] = await Promise.all([
        requestJson(`/ui/files/${videoId}/mediainfo`, {signal: state.abort.signal}).then((result) => {
            return result.ok ? result.data : null;
        }),
        fetch("/ui/subtitles/source-file?" + new URLSearchParams({source: String(host.dataset.source || "")}).toString(), {credentials: "same-origin", signal: state.abort.signal})
            .then(subtitleAnswer).catch(() => null),
    ]);
    if (state.abort.signal.aborted) {
        return;
    }
    if (text !== null && typeof text === "object") {
        host.innerHTML = `<div class="sm-step-player-refusal">${emptyLineHtml(text.tooLarge, {icon: "error-alert", error: true})}</div>`;
        return;
    }
    const playback = await decideVideoPlayback(host, state.abort, info?.data ?? null, {
        ...consent,
        onConvertOnce: (resolution) => {
            mounts.delete(host);
            void mount(host, {forceTranscodeConsent: true, forceTranscodeResolution: resolution});
        },
    });
    if (playback.outcome !== "play" || state.abort.signal.aborted) {
        return;
    }
    host.replaceChildren();
    state.source = text === null ? [] : [{kind: host.dataset.playerKind === "ass" ? "ass" : "text", text}];
    if (text !== null) {
        edits.get(host)?.(text);
    }
    const subtitles = chosen.get(host) ?? state.source;
    state.shown = subtitles;
    const tracks = info?.data?.audio_tracks ?? [];
    const audioIndex = startingAudio(videoId, tracks, subtitleLanguage(String(host.dataset.source || "")), playback.audioIndex, listenedAudio(host));
    state.tracks = tracks;
    state.audio = audioIndex;
    state.player = mountVideoPlayer(host, {
        mediaFileId: videoId,
        serveUrl: `/ui/files/${videoId}/serve`,
        canDirectPlay: playback.canDirectPlay,
        videoCodecParam: playback.videoCodecParam,
        audioIndex,
        subtitles,
        autoplay: consent.autoplay === true || consent.forceTranscodeConsent === true,
    });
    drawAudioMenu(audioBar(host), videoId, tracks, audioIndex, state.player, (picked) => {
        state.audio = picked;
    });
}

/**
 * The audio track the check of the panel around a host listened to, by its place among the
 * video's audio tracks, or null when the panel names none, as every step but Sync to Audio.
 *
 * @param {Element} host
 * @returns {number | null}
 */
function listenedAudio(host) {
    const panel = host.closest("[data-speech-panel]");
    const value = panel instanceof HTMLElement ? panel.dataset.audioIndex ?? "" : "";
    const index = value === "" ? NaN : Number(value);

    return Number.isInteger(index) && index >= 0 ? index : null;
}

/**
 * Switches the step's video to the audio track a check against the audio listened to, so a
 * click on the strip of Sync to Audio plays the speech the lines were lined up with, as the
 * Speech row draws it. A track the person picked in the menu for this video stays, and so does
 * a track the video does not have.
 *
 * @param {Element} root the dialog
 * @param {number | null} index the track by its place among the video's audio tracks
 */
export function listenTo(root, index) {
    const host = root.querySelector("[data-step-player]");
    const state = host instanceof HTMLElement ? mounts.get(host) : undefined;
    const videoId = host instanceof HTMLElement ? Number(host.dataset.videoId || 0) : 0;
    if (!(host instanceof HTMLElement) || !state?.player || index === null || state.audio === index || audioPicked(videoId)
        || !state.tracks.some((track) => Number(track.index) === index)) {
        return;
    }
    state.audio = index;
    drawAudioMenu(audioBar(host), videoId, state.tracks, index, state.player, (picked) => {
        state.audio = picked;
    });
    void state.player.setAudio(index);
}

/**
 * Plays the panel's video from the cue a diff row shows.
 *
 * @param {MouseEvent} event
 */
function playFromCue(event) {
    const target = event.target;
    if (!(target instanceof Element) || target.closest("button")) {
        return;
    }
    const row = target.closest("#subtitle-manager [data-diff] .diff-view__row");
    const root = row?.closest("#subtitle-manager");
    const host = root?.querySelector("[data-step-player]");
    if (!(row instanceof HTMLElement) || !(host instanceof HTMLElement) || host.hidden) {
        return;
    }
    const player = mounts.get(host)?.player;
    if (player) {
        player.seek(Number(row.dataset.start || 0) / 1000);
        player.play();
    }
}

document.addEventListener("dblclick", playFromCue);

registerActions({
    "subtitles.video-start": (element) => {
        const host = element.closest("#subtitle-manager")?.querySelector("[data-step-player]");
        if (host instanceof HTMLElement && !mounts.has(host)) {
            host.hidden = false;
            void mount(host, {autoplay: true});
        }
    },
    "subtitles.fix-video-mode": (element) => {
        const root = element.closest("#subtitle-manager");
        const host = root?.querySelector("[data-step-player]");
        if (root instanceof HTMLElement && host instanceof HTMLElement) {
            host.dataset.fixMode = String(element.getAttribute("data-mode") || "after");
            syncFixPlayer(root);
        }
    },
});
