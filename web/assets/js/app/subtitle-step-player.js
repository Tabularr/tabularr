/**
 * The optional video of a step 2 panel: the focused subtitle's video with the subtitle as
 * it is now, mounted when `app/subtitle-step-layout` first shows it. A host marked
 * `data-step-poster` shows its panel's still frame until Play is pressed, and mounts then.
 *
 * The panel's player host keeps its element across the redraws of step 2 while it shows the
 * same video, so a Keep, an option change, or the choice of another subtitle of the video never
 * restarts the stream, and {@link keepPlayer} gives the player the other subtitle. A host that
 * leaves the page takes its player with it, which stops the HLS sessions. Double-clicking a
 * cue in the diff plays the video from it.
 *
 * The host holds the video's black box, which {@link screenOf} makes, and below it the row of the
 * audio track menu of `app/subtitle-audio`, for a video with more than one audio track.
 */

import {extractErrorMessage} from "app/core";
import {emptyLineHtml} from "app/empty-state";
import {requestJson} from "app/json-request";
import {decideVideoPlayback} from "app/playback-consent";
import {mountVideoPlayer} from "app/player-mount";
import {audioBar, audioPicked, drawAudioMenu, keepAudioPick, startingAudio, subtitleLanguage} from "app/subtitle-audio";
import {registerActions} from "app/actions";

/**
 * @typedef {{start: number, end: number, text: string}} StepCue a cue with its times in seconds
 * @typedef {{kind: "ass" | "text", text?: string, cues?: StepCue[]}} StepSubtitle a text subtitle has its text or its cues
 * @typedef {{text: string, drawn: string}} EditedAss the whole ASS text, and the part of it the renderer needs when it drew the file before
 * @typedef {{forceTranscodeConsent?: boolean, forceTranscodeResolution?: string, autoplay?: boolean}} Consent
 * @typedef {{abort: AbortController, player: ReturnType<typeof mountVideoPlayer> | null, source: StepSubtitle[], shown: StepSubtitle[] | null, tracks: Array<*>, audio: number | null,
 *   fallback: number, read: AbortController | null, reading: Promise<void>, refusal: string, resumes: boolean | null, consent: Consent, from?: Carried}} Mount `fallback` is the
 *   audio track playback would choose, `read` is set while the subtitle is read, `refusal` is why it cannot be, `resumes` whether a held player played, and
 *   `from` where the video it replaced stood
 * @typedef {{seconds: number, plays: boolean, rate: number, volume: number, muted: boolean, consent: Consent}} Carried where a video that was replaced stood
 */

/** @type {Map<HTMLElement, Mount>} */
const mounts = new Map();

/** @type {WeakMap<HTMLElement, StepSubtitle[]>} the subtitle a panel asked a host to show in place of its source */
const chosen = new WeakMap();

/** @type {WeakMap<HTMLElement, (source: string | null) => void>} what puts a person's edits in the file's ASS text, or in no text where it could not be read */
const edits = new WeakMap();

/**
 * The places of replaced videos, by the ID of the one that took its place, until that one mounts.
 *
 * @type {Map<number, Carried>}
 */
const carried = new Map();

/**
 * Has the video that took the place of the one a dialog shows start where that one is, as loud, as
 * fast, with the same sound track, and playing if it plays.
 *
 * @param {ParentNode} root
 * @param {Record<number, number>} replaced the ID of the video now, by the ID of the one it replaced
 */
export function carryVideo(root, replaced) {
    mounts.forEach((state, host) => {
        const now = replaced[Number(host.dataset.videoId || 0)];
        if (!now || !root.contains(host)) {
            return;
        }
        keepAudioPick(Number(host.dataset.videoId), now);
        if (!state.player) {
            // Replaced again before its player was there, so the next one starts where the first one was.
            if (state.from) {
                carried.set(now, state.from);
            }
            return;
        }
        const video = state.player.video;
        carried.set(now, {seconds: video.currentTime, plays: state.resumes ?? state.player.isPlaying(), rate: video.playbackRate, volume: video.volume, muted: video.muted, consent: state.consent});
    });
}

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
 * asks `write` once it has read the file, and so does one that is still reading it, which shows nothing
 * until then. Where `write` gives no text, or the video's subtitle could not be read, the panel shows
 * what `fallback` gives.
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
    } else if (state?.player && state.read === null) {
        useSubtitles(root, fallback());
    }
    edits.set(host, (text) => {
        const own = text === null ? null : write(text);
        chosen.set(host, own === null ? fallback() : [{kind: "ass", text: own.text}]);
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
        && wanted.every((subtitle, index) => subtitle.kind === shown[index].kind && subtitle.text === shown[index].text && sameCues(shown[index].cues, subtitle.cues));
}

/**
 * @param {StepCue[] | undefined} shown
 * @param {StepCue[] | undefined} wanted
 * @returns {boolean}
 */
function sameCues(shown, wanted) {
    return shown === wanted || (shown !== undefined && wanted !== undefined && shown.length === wanted.length && wanted.every((cue, index) => {
        const other = shown[index];
        return cue === other || (cue.start === other.start && cue.end === other.end && cue.text === other.text);
    }));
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
    // A video that took the place of the one that showed here shows at once, because Play was pressed on that one.
    const poster = host.dataset.stepPoster !== undefined && !mounts.has(host) && !carried.has(Number(host.dataset.videoId));
    host.hidden = !on || poster;
    if (!on) {
        const state = mounts.get(host);
        state?.player?.video.pause();
        if (state && state.resumes !== null) {
            state.resumes = false;
        }
        return;
    }
    if (!poster && !mounts.has(host)) {
        void mount(host);
    }
}

/** @type {MutationObserver | null} set while a player is mounted */
let removals = null;

/**
 * Destroys a player as soon as its host leaves the page, whoever removed it, because closing the dialog
 * takes step 2 away with no word to it, and the server would go on with the conversion.
 */
function watchRemovals() {
    removals ??= new MutationObserver(releaseDetached);
    removals.observe(document.body, {childList: true, subtree: true});
}

/** Destroys every player whose host left the page. */
export function releaseDetached() {
    mounts.forEach((state, host) => {
        if (!host.isConnected) {
            release(state);
            mounts.delete(host);
        }
    });
    if (mounts.size === 0) {
        removals?.disconnect();
    }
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
 * Reads the subtitle a host names now, and gives up one it was still reading, which another choice
 * replaced. A person's edits of the subtitle are put in its text as soon as it is there.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 * @returns {Promise<void>}
 */
function readSubtitle(host, state) {
    state.read?.abort();
    const read = new AbortController();
    state.read = read;
    state.reading = (async () => {
        const answer = await fetch("/ui/subtitles/source-file?" + new URLSearchParams({source: String(host.dataset.source || "")}).toString(), {credentials: "same-origin", signal: read.signal})
            .then(subtitleAnswer).catch(() => null);
        if (state.read !== read) {
            return;
        }
        state.read = null;
        state.refusal = answer !== null && typeof answer === "object" ? answer.tooLarge : "";
        state.source = typeof answer === "string" ? [{kind: host.dataset.playerKind === "ass" ? "ass" : "text", text: answer}] : [];
        if (state.refusal === "") {
            edits.get(host)?.(typeof answer === "string" ? answer : null);
        }
    })();
    return state.reading;
}

/**
 * Waits until the subtitle the host names is read, the one chosen meanwhile too.
 *
 * @param {Mount} state
 */
async function subtitleRead(state) {
    let last = null;
    while (last !== state.reading) {
        last = state.reading;
        await last;
    }
}

/**
 * The black box a host shows its video in, made once a host. It is black in either theme, so everything
 * drawn in it takes the dark theme's colors: the question whether to convert the video, the sentence
 * about a subtitle too large to read, and the player with its own messages. The light theme's text
 * measures 1.43 to 1 on that black. The row of the audio track menu stays outside it, in the colors
 * of the page.
 *
 * @param {HTMLElement} host
 * @returns {HTMLElement}
 */
function screenOf(host) {
    const existing = host.querySelector(":scope > .sm-step-screen");
    if (existing instanceof HTMLElement) {
        return existing;
    }
    const screen = document.createElement("div");
    screen.className = "sm-step-screen";
    screen.dataset.theme = "dark";
    host.prepend(screen);
    return screen;
}

/**
 * Decides how the video plays, asking for conversion consent when it must, and mounts the
 * player with the focused subtitle. A subtitle too large to read shows the route's sentence
 * in the video's place instead.
 *
 * @param {HTMLElement} host
 * @param {Consent} [consent]
 */
async function mount(host, consent = {}) {
    const screen = screenOf(host);
    const videoId = Number(host.dataset.videoId || 0);
    if (videoId < 1) {
        return;
    }
    const from = carried.get(videoId);
    carried.delete(videoId);
    consent = {...from?.consent, ...consent};
    /** @type {Mount} */
    const state = {abort: new AbortController(), player: null, source: [], shown: null, tracks: [], audio: null, fallback: 0, read: null, reading: Promise.resolve(), refusal: "", resumes: null, consent, from};
    mounts.set(host, state);
    watchRemovals();
    const [info] = await Promise.all([
        requestJson(`/ui/files/${videoId}/mediainfo`, {signal: state.abort.signal}).then((result) => {
            return result.ok ? result.data : null;
        }),
        readSubtitle(host, state),
    ]);
    await subtitleRead(state);
    if (state.abort.signal.aborted) {
        return;
    }
    if (state.refusal !== "") {
        screen.innerHTML = refusalHtml(state.refusal);
        return;
    }
    const playback = await decideVideoPlayback(screen, state.abort, info?.data ?? null, {
        ...consent,
        onConvertOnce: (resolution) => {
            release(state);
            mounts.delete(host);
            if (from) {
                carried.set(videoId, from);
            }
            void mount(host, {forceTranscodeConsent: true, forceTranscodeResolution: resolution});
        },
    });
    if (playback.outcome !== "play" || state.abort.signal.aborted) {
        return;
    }
    screen.replaceChildren();
    const subtitles = chosen.get(host) ?? state.source;
    state.shown = subtitles;
    state.tracks = info?.data?.audio_tracks ?? [];
    state.fallback = playback.audioIndex;
    const audioIndex = wantedAudio(host, state);
    state.audio = audioIndex;
    state.player = mountVideoPlayer(screen, {
        mediaFileId: info?.data?.media_file_id ?? videoId,
        serveUrl: `/ui/files/${info?.data?.media_file_id ?? videoId}/serve`,
        canDirectPlay: playback.canDirectPlay,
        videoCodecParam: playback.videoCodecParam,
        audioIndex,
        subtitles,
        autoplay: from ? from.plays : consent.autoplay === true || consent.forceTranscodeConsent === true,
        startSeconds: from?.seconds ?? 0,
    });
    if (from) {
        const video = state.player.video;
        Object.assign(video, {volume: from.volume, muted: from.muted});
        // The browser sets the speed back when it loads a stream, and so does the player once it loaded.
        video.addEventListener("loadeddata", () => {
            video.playbackRate = from.rate;
        }, {once: true});
    }
    markTall(host, state.player.video);
    state.player.video.addEventListener("play", () => {
        // The Play key of a keyboard or a headset reaches a video that waits out of sight too. It plays
        // once it shows again.
        if (host.dataset.stepPlayerParked !== undefined) {
            state.resumes = true;
            state.player?.pause();
        }
    });
    drawAudio(host, state);
    showRefusal(host, state);
}

/**
 * Marks a host whose picture is taller than a 4:3 one, such as a phone's portrait video, once the video
 * says its size, so subtitle-step-layout.css gives it at most half of the column in Small.
 *
 * @param {HTMLElement} host
 * @param {HTMLVideoElement} video
 */
function markTall(host, video) {
    const mark = () => {
        if (video.videoWidth > 0 && video.videoHeight > 0) {
            host.toggleAttribute("data-tall", video.videoHeight * 4 > video.videoWidth * 3);
        }
    };
    video.addEventListener("loadedmetadata", mark);
    video.addEventListener("resize", mark);
    mark();
}

/** @param {string} sentence @returns {string} */
function refusalHtml(sentence) {
    return `<div class="sm-step-player-refusal">${emptyLineHtml(sentence, {icon: "error-alert", error: true})}</div>`;
}

/**
 * Shows the sentence about a subtitle too large to read over a player that stays, which pauses behind
 * it, or takes the sentence away and has the player go on.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 */
function showRefusal(host, state) {
    const screen = screenOf(host);
    screen.querySelector(":scope > .sm-step-player-refusal")?.remove();
    const isRefused = state.refusal !== "";
    host.toggleAttribute("data-refused", isRefused);
    if (isRefused) {
        screen.insertAdjacentHTML("afterbegin", refusalHtml(state.refusal));
        hold(state);
    } else {
        goOn(state);
    }
}

/** Pauses a player that no longer shows, and remembers whether it played. @param {Mount} state */
function hold(state) {
    if (state.player && state.resumes === null) {
        state.resumes = state.player.isPlaying();
        state.player.pause();
    }
}

/** Has a player that shows again play on where it was held, if it played. @param {Mount} state */
function goOn(state) {
    const resumes = state.resumes;
    state.resumes = null;
    if (resumes) {
        state.player?.play();
    }
}

/**
 * Gives a host that stays in the page while step 2 is drawn again the subtitle the new step shows. The
 * host stays for as long as the step shows the same video, so the video keeps its place, its sound, its
 * speed, and the conversion it plays from, whichever of its subtitles is chosen. Nothing of the subtitle
 * before stays: not its text, not the text a panel showed in its place, and not a person's edits.
 *
 * @param {Element} host the one that stays, at its place in the page
 * @param {Element} drawn the one the server drew
 */
export function keepPlayer(host, drawn) {
    if (!(host instanceof HTMLElement) || !(drawn instanceof HTMLElement)) {
        return;
    }
    const state = mounts.get(host);
    if (host.dataset.stepPlayerParked !== undefined) {
        delete host.dataset.stepPlayerParked;
        host.dataset.stepPlayer = "";
        if (state && state.refusal === "") {
            goOn(state);
        }
    }
    host.dataset.playerKind = String(drawn.dataset.playerKind || "");
    if (host.dataset.source === drawn.dataset.source) {
        return;
    }
    host.dataset.source = String(drawn.dataset.source || "");
    delete host.dataset.fixMode;
    edits.delete(host);
    chosen.delete(host);
    if (state) {
        void changeSubtitle(host, state);
    }
}

/**
 * Takes the old subtitle off a mounted video at once, and shows the one its host names now, with the
 * sound of its language, once it is read. A video that could not play, and one whose first subtitle was
 * too large to read, is started anew.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 */
async function changeSubtitle(host, state) {
    if (state.player ? state.player.video.isConnected === false : state.refusal !== "") {
        release(state);
        host.replaceChildren();
        await mount(host, state.consent);
        return;
    }
    state.source = [];
    showSubtitles(host, state);
    if (state.player) {
        switchAudio(host, state, wantedAudio(host, state));
    }
    const reading = readSubtitle(host, state);
    await reading;
    if (state.reading !== reading || !state.player || mounts.get(host) !== state) {
        return;
    }
    showRefusal(host, state);
    showSubtitles(host, state);
}

/**
 * The audio track the video plays with the subtitle its host names: the one the person picked, else the
 * one in the subtitle's language, as {@see startingAudio} chooses it.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 * @returns {number}
 */
function wantedAudio(host, state) {
    return startingAudio(Number(host.dataset.videoId || 0), state.tracks, subtitleLanguage(String(host.dataset.source || "")), state.fallback, listenedAudio(host));
}

/** Draws the menu of the audio tracks on the one that plays. @param {HTMLElement} host @param {Mount} state */
function drawAudio(host, state) {
    if (state.player && state.audio !== null) {
        drawAudioMenu(audioBar(host), Number(host.dataset.videoId || 0), state.tracks, state.audio, state.player, (picked) => {
            state.audio = picked;
        });
    }
}

/**
 * Plays another audio track at the same place in the video, unless it plays already.
 *
 * @param {HTMLElement} host
 * @param {Mount} state
 * @param {number} index
 */
function switchAudio(host, state, index) {
    if (!state.player || state.audio === index) {
        return;
    }
    state.audio = index;
    drawAudio(host, state);
    void state.player.setAudio(index);
}

/**
 * Keeps the player of a video whose step has no place for it just now, as while a track is read out of
 * the video or where a subtitle could not be read, so the video goes on where it was with the next
 * subtitle. It is paused, and nothing in the step finds it until {@see keepPlayer} gives it back.
 *
 * @param {HTMLElement} root the dialog
 * @param {HTMLElement} host
 */
export function parkPlayer(root, host) {
    const state = mounts.get(host);
    if (!state?.player) {
        return;
    }
    hold(state);
    delete host.dataset.stepPlayer;
    host.dataset.stepPlayerParked = "";
    const place = document.createElement("div");
    place.hidden = true;
    place.dataset.stepParked = "";
    place.append(host);
    dropParked(root);
    root.append(place);
}

/** @param {ParentNode} root @returns {HTMLElement | null} the host whose player waits for its step to show the video again */
export function parkedPlayer(root) {
    const host = root.querySelector("[data-step-player-parked]");
    return host instanceof HTMLElement ? host : null;
}

/** Takes the player that waits out of the page, for {@see releaseDetached} to destroy. @param {ParentNode} root */
export function dropParked(root) {
    root.querySelector("[data-step-parked]")?.remove();
}

/** Stops what a mount still does, and its player. @param {Mount} state */
function release(state) {
    state.abort.abort();
    state.read?.abort();
    state.read = null;
    state.player?.destroy();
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
    if (!(host instanceof HTMLElement) || !state?.player || index === null || audioPicked(videoId)
        || !state.tracks.some((track) => Number(track.index) === index)) {
        return;
    }
    switchAudio(host, state, index);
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
