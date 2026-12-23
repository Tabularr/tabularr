import {extractErrorMessage, playedUrl} from "app/core";
import {csrfToken, postForm, postFormBeacon} from "app/csrf";
import {emptyLineClass, emptyLineHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {ensurePlayerRuntime} from "app/player-runtime";
import {readStoredVolume, storeVolume} from "app/player-volume";
import {followPlayerWindow} from "app/player-window";
import {spinnerHtml} from "app/spinner";
import {facesFor} from "app/subtitle-fonts";

/**
 * The video player as a mount: one video in any element, its HLS sessions, its subtitles and
 * its teardown.
 *
 * {@link mountVideoPlayer} appends the player to a host element and returns a handle that
 * switches the audio stream, shows up to two subtitle tracks, seeks and reports the time.
 * `destroy()` stops every HLS session the mount started, and a page refresh or navigation
 * stops the sessions of every mount still alive, so a closed player never leaves the server
 * encoding.
 *
 * Subtitles reach the player four ways. A text track given by URL is drawn by shaka. A text
 * track given as VTT or SRT text, or placed at the top, is drawn by the mount's own cue layer,
 * which holds one track at the bottom and one at the top and is replaced as often as a
 * preview changes. ASS goes through JASSUB, and a bitmap track goes through the bitmap
 * renderer or is burned in by the server.
 */

const SLOW_STREAM_NOTICE_DELAY_MS = 2000;

/**
 * How often an open player tells the server it is still there, which matches
 * SettingsRegistry::HLS_ALIVE_SECONDS. The server ends a session that heard nothing for five
 * minutes, so a browser that slows a background tab's timers to once a minute still keeps it.
 */
const HLS_ALIVE_INTERVAL_MS = 60_000;

/** What JASSUB loads. The layout publishes each with the stamp that lets a browser keep it. */
const JASSUB_FILES = {
    workerUrl: "/assets/js/jassub-worker-bundle.js",
    wasmUrl: "/assets/js/jassub-worker.wasm",
    wasmWorkerUrl: "/assets/js/jassub-worker.js",
    modernWasmUrl: "/assets/js/jassub-worker-modern.wasm",
    modernWasmWorkerUrl: "/assets/js/jassub-worker-modern.js",
    fontUrl: "/assets/js/jassub-default.woff2",
};

/**
 * Tracks the HLS sessions of one player, keyed by audio stream, subtitle track and burn
 * profile, so each can be stopped on its own and all of them on teardown.
 *
 * `playerId` makes each session id unique to this player, so two players on one file never
 * stop each other's sessions. While any session runs, the tracker sends each one a "still
 * here" request every minute, paused or not, because the server ends a session no player asked
 * for in five minutes, which is how a crashed or sleeping browser's conversion stops. `fileBase` is the route the file's HLS addresses start with,
 * such as `/ui/files/42` or `/ui/staged/3/outputs/1`.
 *
 * @param {string} fileBase
 * @param {string} playerId
 * @param {string} videoCodecParam
 */
export function createHlsSessionTracker(fileBase, playerId, videoCodecParam) {
    const sessions = new Map();
    let nextId = 0;
    const keyFor = (audioIdx, subtitleTrack, burnProfile) =>
        String(audioIdx) + ":" + (subtitleTrack === null ? "none" : String(subtitleTrack) + ":" + String(burnProfile || "full"));
    let aliveTimer = null;
    const liveSessions = () => [...sessions.values()].filter((session) => !session.stopped);
    const sendAlive = () => {
        const live = liveSessions();
        if (live.length === 0) {
            window.clearInterval(aliveTimer);
            aliveTimer = null;
            return;
        }
        // A fetch rather than a beacon, because a fetch carries the page's mark: a paused video
        // left in a tab is kept alive without counting as somebody using Tabularr, while a
        // playing one counts. See app/page-sent-requests.
        live.forEach((session) => {
            void postForm(session.aliveUrl, {}).catch(() => {});
        });
    };
    const stopSession = (session) => {
        if (session.stopped) {
            return;
        }
        session.stopped = true;
        postFormBeacon(session.stopUrl);
        if (aliveTimer !== null && liveSessions().length === 0) {
            window.clearInterval(aliveTimer);
            aliveTimer = null;
        }
    };

    return {
        track(audioIdx, subtitleTrack = null, burnProfile = null) {
            const key = keyFor(audioIdx, subtitleTrack, burnProfile);
            const previous = sessions.get(key);
            if (previous) {
                stopSession(previous);
            }
            const sessionId = playerId + "-" + (++nextId);
            const suffix = "?sid=" + encodeURIComponent(sessionId)
                + (subtitleTrack === null ? "" : "&sub=" + encodeURIComponent(String(subtitleTrack))
                    + "&burn=" + encodeURIComponent(String(burnProfile || "full")))
                + videoCodecParam;
            const session = {
                sessionId,
                stopUrl: fileBase + "/hls/" + audioIdx + "/stop" + suffix,
                aliveUrl: fileBase + "/hls/" + audioIdx + "/alive" + suffix,
                stopped: false,
            };
            sessions.set(key, session);
            if (aliveTimer === null) {
                aliveTimer = window.setInterval(sendAlive, HLS_ALIVE_INTERVAL_MS);
            }
            return sessionId;
        },
        stop(audioIdx, subtitleTrack = null, burnProfile = null) {
            const session = sessions.get(keyFor(audioIdx, subtitleTrack, burnProfile));
            if (session) {
                stopSession(session);
            }
        },
        stopAll() {
            sessions.forEach(stopSession);
        },
    };
}

/**
 * The HLS stop of every mounted player.
 *
 * A page refresh or a navigation never runs a player's teardown, which leaves the background
 * transcoder encoding and holding disk and CPU for minutes after the player is gone. pagehide
 * is the one lifecycle hook that fires on a refresh, a tab close and a navigation, and
 * sendBeacon survives the teardown that cancels a fetch.
 *
 * @type {Set<() => void>}
 */
const liveHlsStops = new Set();

window.addEventListener("pagehide", () => {
    liveHlsStops.forEach((stop) => {
        try {
            stop();
        } catch {
        }
    });
});

/** Returns the status shown when preparing a stream takes longer than expected. */
export function slowStreamPreparationMessage(transcodesVideo, burnsSubtitle) {
    if (burnsSubtitle) {
        return "The video is being converted with the subtitles drawn into it. Playback will start when enough is ready.";
    }
    if (transcodesVideo) {
        return "Video and audio are being transcoded. Playback will start when enough is ready.";
    }

    return "Audio is being transcoded. Playback will start when enough is ready.";
}

/** Schedules the detailed preparation status without flashing it during a normal start. */
export function scheduleSlowStreamNotice(status, transcodesVideo, burnsSubtitle) {
    return window.setTimeout(() => {
        status.textContent = slowStreamPreparationMessage(transcodesVideo, burnsSubtitle);
    }, SLOW_STREAM_NOTICE_DELAY_MS);
}

/**
 * Parses WebVTT text into cue objects of { start, end, text }, in seconds.
 *
 * It handles plain VTT and simple SRT-style blocks.
 * @param {string} vttText
 * @returns {Array<{start: number, end: number, text: string}>}
 */
export function parseVttCues(vttText) {
    const cues = [];
    const blocks = String(vttText || "").replace(/\r\n/g, "\n").replace(/\r/g, "\n").split(/\n{2,}/);
    for (const block of blocks) {
        const lines = block.trim().split("\n");
        let timeLine = -1;
        for (let i = 0; i < lines.length; i++) {
            if (lines[i].includes("-->")) {
                timeLine = i;
                break;
            }
        }
        if (timeLine === -1) {
            continue;
        }
        const parts = lines[timeLine].split("-->");
        if (parts.length < 2) {
            continue;
        }
        const start = vttTimeSecs(parts[0].trim());
        const end = vttTimeSecs(parts[1].trim().replace(/\s.*/, ""));
        if (isNaN(start) || isNaN(end)) {
            continue;
        }
        const text = lines.slice(timeLine + 1).join("\n").trim();
        if (text) {
            cues.push({start, end, text});
        }
    }
    return cues;
}

/** Convert "HH:MM:SS.mmm" or "MM:SS.mmm" or "HH:MM:SS,mmm" to seconds. @param {string} ts */
export function vttTimeSecs(ts) {
    const s = ts.replace(",", ".").trim();
    const p = s.split(":");
    if (p.length === 3) {
        return (+p[0]) * 3600 + (+p[1]) * 60 + parseFloat(p[2]);
    }
    if (p.length === 2) {
        return (+p[0]) * 60 + parseFloat(p[1]);
    }
    return parseFloat(s);
}

/** The inline tags a cue keeps. Every other tag is dropped and its text kept. */
const CUE_INLINE_TAGS = new Set(["i", "b", "u"]);

/** The character references a cue's text may carry, decoded once the tags are split off. */
const CUE_ENTITIES = /** @type {Record<string, string>} */ ({
    "&amp;": "&", "&lt;": "<", "&gt;": ">", "&nbsp;": " ", "&lrm;": "‎", "&rlm;": "‏",
});

/**
 * Builds one cue's text as DOM nodes, keeping italic, bold and underline.
 *
 * Nodes rather than markup, so a cue's text can never become an element. A tag that is not
 * closed ends with the cue, and a stray closing tag is ignored.
 *
 * @param {string} text
 * @returns {DocumentFragment}
 */
export function cueTextFragment(text) {
    const fragment = document.createDocumentFragment();
    /** @type {Array<{tag: string, node: Node}>} */
    const open = [{tag: "", node: fragment}];
    const tagPattern = /<(\/?)([a-z0-9]+)[^>]*>/gi;
    let last = 0;
    const appendText = (raw) => {
        if (raw === "") {
            return;
        }
        const decoded = raw.replace(/&(amp|lt|gt|nbsp|lrm|rlm);/g, (entity) => CUE_ENTITIES[entity] ?? entity);
        const lines = decoded.split("\n");
        lines.forEach((line, index) => {
            if (index > 0) {
                open[open.length - 1].node.appendChild(document.createElement("br"));
            }
            if (line !== "") {
                open[open.length - 1].node.appendChild(document.createTextNode(line));
            }
        });
    };
    for (const match of String(text).matchAll(tagPattern)) {
        appendText(String(text).slice(last, match.index));
        last = (match.index ?? 0) + match[0].length;
        const tag = match[2].toLowerCase();
        if (!CUE_INLINE_TAGS.has(tag)) {
            continue;
        }
        if (match[1] === "/") {
            const at = open.findLastIndex((entry) => entry.tag === tag);
            if (at > 0) {
                open.length = at;
            }
            continue;
        }
        const element = document.createElement(tag);
        open[open.length - 1].node.appendChild(element);
        open.push({tag, node: element});
    }
    appendText(String(text).slice(last));

    return fragment;
}

/**
 * Returns the cues showing at a time, joined by a line break, or "" when none is.
 *
 * @param {Array<{start: number, end: number, text: string}>} cues
 * @param {number} time
 * @returns {string}
 */
export function activeCueText(cues, time) {
    return cues.filter((cue) => cue.start <= time && time < cue.end).map((cue) => cue.text).join("\n");
}

/**
 * The badge's text when the browser renderer cannot draw a bitmap track: the renderer's own
 * reason, and the burn-in options, which draw the track on the server instead.
 *
 * @param {*} error what the renderer threw
 * @returns {string}
 */
export function bitmapFailureText(error) {
    const detail = String(error?.message || error || "").trim();
    const reason = detail === "" ? "" : (/[.!?]$/.test(detail) ? detail : detail + ".") + " ";
    return "This browser could not draw the subtitles. " + reason
        + "Choose Burn in at 480p or Burn in at Full Quality instead.";
}

/** @param {HTMLVideoElement | null} videoEl */
export function destroyBitmapSubtitleRenderer(videoEl) {
    const renderer = videoEl?._bitmapSubRenderer;
    if (!renderer) {
        return;
    }
    try {
        if (typeof renderer.destroy === "function") {
            renderer.destroy();
        }
    } catch {
    }
    videoEl._bitmapSubRenderer = null;
}

/**
 * Makes the browser renderer of a bitmap track and puts it on the video, unless `isCurrent` says
 * by the time it has loaded that another choice or the player's end replaced it. Such a renderer is
 * destroyed and null comes back, because loading reads the whole stream and a second choice can
 * finish first, so a renderer kept after it would draw its track over the one chosen last.
 *
 * @param {HTMLVideoElement} videoEl
 * @param {{rawBitmapSrc?: string, filename?: string}} subtitleTrack
 * @param {() => boolean} [isCurrent] whether the choice that asked for this renderer still stands
 */
export async function createBitmapSubtitleRenderer(videoEl, subtitleTrack, isCurrent = () => true) {
    if (!videoEl || !subtitleTrack?.rawBitmapSrc) {
        throw new Error("The subtitle track has no pictures to draw.");
    }
    const factory = window.BitmapSubtitleRendererFactory;
    if (!factory || typeof factory.create !== "function") {
        throw new Error("The subtitle renderer is not loaded.");
    }
    const renderer = await factory.create({
        video: videoEl, sourceUrl: subtitleTrack.rawBitmapSrc, subtitleTrack,
    });
    if (!renderer || typeof renderer.destroy !== "function") {
        throw new Error("The subtitle renderer did not start.");
    }
    if (!isCurrent()) {
        try {
            renderer.destroy();
        } catch {
        }
        return null;
    }
    videoEl._bitmapSubRenderer = renderer;
    return renderer;
}

/**
 * Puts shaka's own control panel on the player, and falls back to the browser's chrome when
 * it cannot be built.
 *
 * The argument order is why this is a named function with a test.
 * `shaka.ui.Overlay(player, videoContainer, video)` takes the container second and the
 * `<video>` third, and handing it the two the other way round does not throw, log or fail a
 * load. Shaka builds every control inside the `<video>` element, where the HTML parser files
 * them as fallback content and the browser renders none of them, marks that `<video>`
 * `controls`, and playback carries on behind the native player. Everything the mount layers
 * on top keeps running under chrome that knows nothing about it, including the audio and
 * subtitle switches that drive `player.load()`, ASS through JASSUB, PGS and the stall
 * watchdog's reseeks. Native controls handle a direct-played H.264 file well and come apart
 * on a transcoded HLS one, so the wrong order reads as a player that appears only sometimes.
 *
 * Nothing but the DOM distinguishes the two orders, so the guard is a test that reads the
 * DOM.
 *
 * @param {*} shakaLib the loaded shaka namespace
 * @param {*} player the `shaka.Player` already attached to `videoEl`
 * @param {HTMLElement} shakaHost the element the controls are laid out in
 * @param {HTMLVideoElement} videoEl
 * @returns {*} the overlay, or null when there is none. The caller keeps it, so the
 *   teardown can destroy it.
 */
export function mountShakaControls(shakaLib, player, shakaHost, videoEl) {
    // With no UI build loaded, or with the overlay refusing to construct, the native controls
    // are the only way to pause, so they are turned on rather than leaving a bare frame with
    // no transport.
    if (!shakaLib?.ui?.Overlay) {
        videoEl.controls = true;

        return null;
    }

    try {
        const overlay = new shakaLib.ui.Overlay(player, shakaHost, videoEl);
        overlay.configure({
            // Shaka 5 has no `addBigPlayButton` key, because it configures `bigButtons`,
            // which is empty by default, and passing one makes shaka log an unrecognized
            // key on every preview. `addSeekBar` is independent of controlPanelElements and
            // defaults to true only when the config is merged, so a partial configure that
            // omits it can drop the playhead, and it is spelled out here.
            addSeekBar: true,
            controlPanelElements: ["play_pause", "time_and_duration", "spacer", "mute", "volume", "overflow_menu"],
            overflowMenuButtons: ["statistics"],
        });

        return overlay;
    } catch {
        videoEl.controls = true;

        return null;
    }
}

/**
 * Keeps only the selected native subtitle track visible after Shaka changes tracks.
 * @param {HTMLVideoElement} videoEl
 * @param {TextTrack | null} selectedTrack
 */
export function syncNativeSubtitleTracks(videoEl, selectedTrack = null) {
    for (const track of videoEl.textTracks) {
        track.mode = track === selectedTrack ? "showing" : "disabled";
    }
}

/**
 * The player's message when a video cannot play, drawn in the video's place.
 *
 * The video's place is black in either theme, and the light theme's red on black measures 3.44
 * to 1, too low for the message's small text, so the message takes the dark theme's colors in
 * both themes, as the sentence about a subtitle too large for the player does.
 *
 * @param {*} err what the player threw
 * @param {boolean} [converted] whether this playback asked the server to reencode the video,
 *   as playbackErrorMessage() reads it
 * @returns {string}
 */
export function playbackErrorHtml(err, converted = false) {
    return "<div class=\"preview-video-error\" data-theme=\"dark\">"
        + emptyLineHtml(playbackErrorMessage(err, converted), {icon: "error-alert", error: true, fill: true})
        + "</div>";
}

/**
 * A reason the server gave for not starting a stream, which is a sentence written for the
 * person. Any other error the player meets is one of shaka's or of the browser's, and its
 * message is not.
 */
export class StreamRefusal extends Error {
    /**
     * @param {string} message the server's own sentence
     * @param {number} [status] the HTTP status of the refusal, 404 for a file that is gone
     */
    constructor(message, status = 0) {
        super(message);
        this.status = status;
    }
}

/**
 * Turns whatever the player threw into a sentence a person can act on.
 *
 * Shaka's own `error.message` carries the error code and nothing else, which over an
 * all-x265 library on a machine with no HEVC decoder is what every file reports. The two
 * codes below are the ones this player provokes, so they are named, a {@link StreamRefusal}
 * shows the server's own sentence, and everything else keeps a generic message rather than
 * showing a number or a script error that cannot be looked up.
 *
 * The codes follow shaka.util.Error.Code and are written as literals, because the constant
 * is reachable only once shaka has loaded and one of these fires when it has not.
 *
 * @param {*} err
 * @param {boolean} [converted] whether this playback asked the server to reencode the video
 *   to H.264, meaning the browser had already said it could not decode the source. It
 *   changes what 4032 means and therefore what there is to say about it.
 */
export function playbackErrorMessage(err, converted = false) {
    const code = err?.code;
    if (code === 4032) {
        // CONTENT_UNSUPPORTED_BY_BROWSER.
        //
        // Which of the two sentences is true depends on whether a conversion was requested,
        // and the caller is the only one that knows. It is not always requested: the server
        // returns no video_mime for a codec it cannot name meaningfully, the client reads
        // that as no opinion and changes nothing, and the file reaches this code having been
        // stream copied. Naming a conversion there would describe work that never ran.
        return converted
            ? "This browser could not decode the video in this file, even after converting it. "
                + "Try another browser, or enable hardware acceleration if it is switched off."
            : "This browser cannot decode the video in this file. "
                + "Try another browser, or enable hardware acceleration if it is switched off.";
    }
    if (code === 4035) {
        // NO_VARIANTS means the manifest parsed and nothing in it was playable.
        return "The transcoded stream contained nothing this browser can play.";
    }
    return err instanceof StreamRefusal && err.message !== ""
        ? err.message
        : "This file cannot be previewed, because the player could not read its stream.";
}

/**
 * @typedef {Object} TypeQuestion
 * @property {string} asked the browser call, such as `MediaSource.isTypeSupported()`
 * @property {string[]} types the MIME types the call asked about, with their codecs
 * @property {*} answer what the browser answered, or the error it threw
 */

/**
 * Every question the page asked the browser whether it plays a type, with the answer, keyed by
 * the call and what it asked. Shaka keeps the browser's answers for the life of the page, so a
 * later load asks nothing again, and a decode failure reports every question the page asked.
 *
 * @type {Map<string, TypeQuestion>}
 */
const typeQuestions = new Map();

/** The calls {@link recordTypeQuestions} put in the place of the browser's own. @type {WeakSet<Function>} */
const recordingCalls = new WeakSet();

/**
 * Has the browser's answers to whether it plays a type written down from now on, for
 * {@link reportDecodeFailure}. Shaka asks `MediaSource.isTypeSupported()`, or
 * `ManagedMediaSource.isTypeSupported()` where the browser has it, and
 * `navigator.mediaCapabilities.decodingInfo()`, so each is wrapped once for the page, after
 * shaka's polyfills, and answers as the browser does.
 *
 * @param {*} [scope] what holds the browser's calls, the page's global object by default
 */
export function recordTypeQuestions(scope = globalThis) {
    for (const name of ["MediaSource", "ManagedMediaSource"]) {
        const source = scope[name];
        const ask = source?.isTypeSupported;
        if (typeof ask !== "function" || recordingCalls.has(ask)) {
            continue;
        }
        const asked = name + ".isTypeSupported()";
        const recording = function (/** @type {string} */ type) {
            const answer = ask.call(this, type);
            typeQuestions.set(asked + "\0" + type, {asked, types: [String(type)], answer});

            return answer;
        };
        recordingCalls.add(recording);
        source.isTypeSupported = recording;
    }
    const capabilities = scope.navigator?.mediaCapabilities;
    const decodingInfo = capabilities?.decodingInfo;
    if (typeof decodingInfo !== "function" || recordingCalls.has(decodingInfo)) {
        return;
    }
    const asked = "navigator.mediaCapabilities.decodingInfo()";
    const recording = function (/** @type {*} */ configuration) {
        const types = [configuration?.video?.contentType, configuration?.audio?.contentType].filter((type) => typeof type === "string");
        const key = asked + "\0" + JSON.stringify(configuration ?? null);
        return decodingInfo.call(this, configuration).then((/** @type {*} */ info) => {
            typeQuestions.set(key, {asked, types, answer: {supported: info?.supported, smooth: info?.smooth, powerEfficient: info?.powerEfficient}});
            return info;
        }, (/** @type {*} */ error) => {
            typeQuestions.set(key, {asked, types, answer: String(error)});
            throw error;
        });
    };
    recordingCalls.add(recording);
    capabilities.decodingInfo = recording;
}

/**
 * Shaka's codes for a stream the browser refused to decode: CONTENT_UNSUPPORTED_BY_BROWSER, when
 * the browser said it plays none of the stream's codecs, and VIDEO_ERROR, when the video element
 * failed on what it was given.
 */
const DECODE_FAILURES = new Set([4032, 3016]);

/** The failures {@link reportDecodeFailure} wrote, so each is written once. @type {WeakSet<object>} */
const reportedFailures = new WeakSet();

/**
 * Writes to the browser's console, once for each decode failure, the codecs shaka tried, each
 * MIME type it asked the browser about, and each answer, so a person who meets one can send
 * them. Any other failure writes nothing. Nothing a person reads on the page changes.
 *
 * @param {*} err the error shaka gave, from a load or from its error event
 * @param {(line: string, details: {codecs: string[], questions: TypeQuestion[]}) => void} [log]
 * @returns {boolean} whether it wrote the failure
 */
export function reportDecodeFailure(err, log = (line, details) => console.warn(line, details)) {
    if (err === null || typeof err !== "object" || !DECODE_FAILURES.has(err.code) || reportedFailures.has(err)) {
        return false;
    }
    reportedFailures.add(err);
    const questions = [...typeQuestions.values()];
    const codecs = [...new Set(questions.flatMap((question) => question.types)
        .flatMap((type) => (/codecs="?([^";]+)"?/i.exec(type)?.[1] ?? "").split(","))
        .map((codec) => codec.trim())
        .filter((codec) => codec !== ""))];
    log("[player] The browser did not decode the stream (shaka error " + err.code + "). Codecs shaka tried: "
        + (codecs.length === 0 ? "none asked in this page" : codecs.join(", ")) + ". What the browser was asked, and its answers:", {codecs, questions});

    return true;
}

/**
 * @typedef {Object} SubtitleSource
 * @property {"text"|"ass"|"bitmap"|"burn"} kind
 * @property {string} [url] where a text, ASS or bitmap track is fetched from
 * @property {string} [fileName] the name the browser renderer reads a bitmap stream by, whose
 *     extension says which reader it takes, `.sup` for PGS and `.mks` for Matroska
 * @property {string} [text] a text track's VTT or SRT text, or an ASS track's script
 * @property {Array<{start: number, end: number, text: string}>} [cues] a text track's cues, with their
 *   times in seconds, in place of its text
 * @property {"bottom"|"top"} [position] where a text track is drawn, the bottom by default
 * @property {string} [language] a shaka text track's language code
 * @property {string} [label] a shaka text track's label
 * @property {number} [trackIndex] the subtitle stream a burned-in track comes from
 * @property {"preview"|"full"} [profile] the burn-in size, full by default
 */

/**
 * @typedef {Object} PlayerMountOptions
 * @property {number|null} mediaFileId the library row the HLS addresses are keyed on when no
 *   `fileBase` is given
 * @property {string} [fileBase] the route the file's HLS addresses start with,
 *   `/ui/files/{mediaFileId}` by default, and `/ui/trash-copies/{id}` or
 *   `/ui/staged/{id}/outputs/{index}` for a file with no library row
 * @property {string} serveUrl the direct-play URL
 * @property {boolean} canDirectPlay whether the file plays from serveUrl without HLS
 * @property {string} [videoCodecParam] "" or the conversion parameters every HLS URL carries
 * @property {number} [audioIndex] the audio stream playback starts with
 * @property {number} [startSeconds] where playback starts
 * @property {SubtitleSource[]} [subtitles] the tracks shown from the start
 * @property {boolean} [autoplay] whether playback starts on its own, true by default
 */

/**
 * @typedef {Object} SubtitleState
 * @property {number|null} burnTrack the burned-in subtitle stream, or null
 * @property {string|null} burnProfile the burn-in size, or null
 * @property {boolean} bitmapActive whether the bitmap renderer is drawing
 * @property {string} bitmapError why the bitmap renderer failed, or ""
 */

/**
 * Says which renderer draws a source: shaka, the cue layer, JASSUB, the bitmap renderer or a
 * burned-in stream.
 *
 * @param {SubtitleSource} source
 * @returns {"shaka"|"cues"|"ass"|"bitmap"|"burn"}
 */
function rendererFor(source) {
    if (source.kind === "text") {
        return typeof source.text === "string" || source.cues || source.position === "top" ? "cues" : "shaka";
    }

    return source.kind;
}

/**
 * Refuses a set of subtitle sources the player cannot show at once.
 *
 * Two tracks at most. Shaka, JASSUB, the bitmap renderer and a burned-in stream each draw one
 * track over the whole frame, so only one of them is used at a time. The cue layer has one
 * bottom and one top, and shaka's track is drawn at the bottom.
 *
 * @param {SubtitleSource[]} sources
 */
export function assertShowableSubtitles(sources) {
    if (sources.length > 2) {
        throw new TypeError("A player shows at most two subtitle tracks.");
    }
    const renderers = sources.map(rendererFor);
    if (renderers.filter((renderer) => renderer !== "cues").length > 1) {
        throw new TypeError("Only one subtitle track can be drawn by shaka, JASSUB, the bitmap renderer, or a burn-in.");
    }
    const positions = sources.map((source, index) => renderers[index] === "cues" || renderers[index] === "shaka"
        ? (source.position === "top" && renderers[index] === "cues" ? "top" : "bottom")
        : null).filter((position) => position !== null);
    if (new Set(positions).size !== positions.length) {
        throw new TypeError("Two text tracks need different positions, one at the bottom and one at the top.");
    }
    sources.forEach((source) => {
        if ((source.kind === "bitmap" || (source.kind === "text" && typeof source.text !== "string" && !source.cues)) && !source.url) {
            throw new TypeError("A " + source.kind + " subtitle track needs a URL.");
        }
        if (source.kind === "ass" && !source.url && typeof source.text !== "string") {
            throw new TypeError("An ASS subtitle track needs a URL or its text.");
        }
        if (source.kind === "burn" && !Number.isInteger(source.trackIndex)) {
            throw new TypeError("A burned-in subtitle track needs its stream index.");
        }
    });
}

/**
 * Starts playback and swallows a rejection, such as the browser blocking autoplay without a
 * user gesture. `play()` predates promises in some browsers and in jsdom, which return
 * undefined instead, so the result is checked before it is chained.
 * @param {HTMLVideoElement} videoEl
 */
function playSafely(videoEl) {
    const started = videoEl.play();
    if (typeof started?.catch === "function") {
        started.catch(() => {
        });
    }
}

/**
 * The page's token as a query parameter, which every address that starts ffmpeg carries.
 *
 * A media element and shaka's segment requests send no header of the app's, so the server reads
 * the token from the address. It writes the same parameter onto every segment the playlist
 * names, so a page on another site that names one of these addresses starts nothing.
 *
 * @returns {string}
 */
export function playbackTokenParam() {
    return "&_csrf=" + encodeURIComponent(csrfToken());
}

/**
 * Mounts a video player at the end of `host` and starts playback.
 *
 * The handle is returned at once. `ready` settles when the first load finished or failed,
 * and a failure is shown in the player rather than thrown. `destroy()` may be called at any
 * point, including while the runtime is still loading.
 *
 * @param {HTMLElement} host
 * @param {PlayerMountOptions} options
 */
export function mountVideoPlayer(host, options) {
    const fileBase = options.fileBase ?? "/ui/files/" + options.mediaFileId;
    const serveUrl = options.serveUrl;
    const canDirectPlay = options.canDirectPlay;
    const videoCodecParam = options.videoCodecParam ?? "";
    const startSeconds = Math.max(0, Number(options.startSeconds ?? 0) || 0);
    /** Whether the video still has to start by itself once it is loaded, which a pause before that takes back. */
    let autoplay = options.autoplay ?? true;
    let audioIndex = Number(options.audioIndex ?? 0) || 0;
    /** @type {SubtitleSource[]} */
    let sources = [...(options.subtitles ?? [])];
    assertShowableSubtitles(sources);

    const root = document.createElement("div");
    root.className = "preview-player-wrap";
    // A video that waits paused shows its first picture only when the browser reads past the file's
    // header, which a browser reads no further by itself, so the element asks for the whole of it.
    root.innerHTML = "<div class=\"preview-shaka-host\"><video class=\"preview-video\" playsinline preload=\"auto\"></video></div>";
    host.appendChild(root);
    const shakaHost = /** @type {HTMLElement} */ (root.querySelector(".preview-shaka-host"));
    const videoEl = /** @type {HTMLVideoElement} */ (root.querySelector("video"));

    const sessionAbort = new AbortController();
    const playerId = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    const hlsSessions = createHlsSessionTracker(fileBase, playerId, videoCodecParam);
    let hlsStopSent = false;
    const stopHls = () => {
        if (hlsStopSent) {
            return;
        }
        hlsStopSent = true;
        hlsSessions.stopAll();
    };
    liveHlsStops.add(stopHls);

    let destroyed = false;
    /** The number of the last applySubtitles() call, which its own loads compare with theirs. */
    let subtitleGeneration = 0;
    /** @type {*} */
    let player = null;
    /** @type {*} */
    let shakaUi = null;
    /** @type {*} */
    let jassub = null;
    /** The font files the ASS renderer was started with. */
    let assFaces = "";
    /** @type {number|null} */
    let activeBurnTrack = null;
    /** @type {string|null} */
    let activeBurnProfile = null;
    let bitmapError = "";
    /**
     * What a load puts back at its first picture, or null while no stream loads: where the video
     * was, where a person asked to go since, whether it plays, and at which speed. Shaka starts the
     * video at a position of its own once it knows the stream, and the browser sets the speed of a new
     * stream to normal, so none of them would last through the load.
     *
     * `places` says that the player puts the video at `from` itself, as it does for a file played
     * from its own address.
     *
     * @type {{from: number|null, seek: number|null, play: boolean, rate: number, places?: boolean}|null}
     */
    let whileLoading = {from: startSeconds > 0 ? startSeconds : null, seek: null, play: false, rate: 1};
    /** The number of the last load, which an older one still under way compares with its own. */
    let lastLoad = 0;
    /** @type {{audio: number, burn: number|null, profile: string|null}|null} the conversion the last load started */
    let openSession = null;
    /** @type {Map<string, {track: *, native: TextTrack | null}>} */
    const shakaTextTracks = new Map();
    /** @type {Set<(time: number) => void>} */
    const timeListeners = new Set();
    const cueLayer = createCueLayer(shakaHost, videoEl);
    const playerWindow = followPlayerWindow(root, shakaHost, videoEl, {
        moved: () => cueLayer.follow(),
        resized: () => {
            void jassub?.resize(videoEl.paused);
            videoEl._bitmapSubRenderer?.resize?.();
        },
    });
    /** @type {ReturnType<typeof import("app/player-seek-note").createSeekNote> | null} made with shaka, whose seeks it watches */
    let seekNote = null;

    // Open at the remembered level, or at the install's default, which the audio preview uses
    // too, so moving the slider in one settles both. It is set before shaka attaches, because
    // its volume bar and mute glyph render from what the element reports and a level applied
    // afterwards leaves the control disagreeing with the sound.
    videoEl.volume = readStoredVolume();
    videoEl.addEventListener("volumechange", () => {
        // Muting is a transport action rather than a level, and remembering 0 for it opens
        // the next preview silent with nothing to say why.
        if (!videoEl.muted) {
            storeVolume(videoEl.volume);
        }
    });
    videoEl.addEventListener("timeupdate", () => {
        timeListeners.forEach((listener) => listener(videoEl.currentTime));
    });

    if (startSeconds > 0) {
        videoEl.addEventListener("loadedmetadata", () => {
            if (videoEl.currentTime < startSeconds) {
                videoEl.currentTime = startSeconds;
            }
        }, {once: true});
    }

    /** @param {number} audioIdx @param {number|null} [burnTrack] @param {string|null} [sessionId] */
    const buildSrcUrl = (audioIdx, burnTrack = null, sessionId = null) => {
        if (canDirectPlay && burnTrack === null) {
            return playedUrl(serveUrl);
        }
        const base = fileBase + "/hls/" + audioIdx + "/playlist.m3u8?sid=" + encodeURIComponent(sessionId || playerId)
            + playbackTokenParam();
        return (burnTrack === null
            ? base
            : (base + "&sub=" + encodeURIComponent(String(burnTrack)))) + videoCodecParam;
    };
    const nativeSrcUrl = (audioIdx) => buildSrcUrl(audioIdx, null, canDirectPlay ? null : hlsSessions.track(audioIdx));

    /** @returns {{track: number|null, profile: string|null}} */
    const wantedBurn = () => {
        const burn = sources.find((source) => source.kind === "burn");

        return burn ? {track: Number(burn.trackIndex), profile: String(burn.profile || "full")} : {track: null, profile: null};
    };

    const destroyJassub = () => {
        if (jassub) {
            jassub.destroy().catch(() => {
            });
            jassub = null;
        }
    };

    /** @param {TextTrack | null} nativeTrack */
    const selectShakaText = (track = null, nativeTrack = null) => {
        player?.selectTextTrack(track);
        syncNativeSubtitleTracks(videoEl, nativeTrack);
    };

    /**
     * Adds a URL text track to shaka once per load and returns it with its native twin.
     *
     * An unload drops every text track, so the cache is cleared on each load.
     *
     * @param {SubtitleSource} source
     */
    const shakaTextTrack = async (source) => {
        const url = String(source.url);
        const known = shakaTextTracks.get(url);
        if (known) {
            return known;
        }
        const previousNative = [...videoEl.textTracks];
        await player.addTextTrackAsync(
            new URL(url, window.location.href).href, source.language || "und", "subtitles", "text/vtt", "", source.label || "", false,
        );
        const native = [...videoEl.textTracks].find((track) => !previousNative.includes(track)) || null;
        const tracks = player.getTextTracks() || [];
        const wantedLang = String(source.language || "und").toLowerCase();
        const wantedLabel = String(source.label || "");
        const track = tracks.find((t) => (t.language || "").toLowerCase() === wantedLang && String(t.label || "") === wantedLabel)
            || tracks.find((t) => String(t.label || "") === wantedLabel)
            || tracks[0]
            || null;
        const entry = {track, native};
        shakaTextTracks.set(url, entry);

        return entry;
    };

    /** @param {number} time */
    const seekTo = (time) => {
        videoEl.currentTime = time;
        seekNote?.ask(time);
    };

    /**
     * Begins a load and returns its number. It is called before the stream on screen is taken away,
     * because the video forgets its position with it. A load that replaces one still under way
     * takes over where the video was and what was asked of that one.
     *
     * @returns {number}
     */
    const beginLoad = () => {
        whileLoading ??= {
            from: videoEl.currentTime > 0.5 ? videoEl.currentTime : null,
            seek: null,
            play: !videoEl.paused && !videoEl.ended,
            rate: videoEl.playbackRate,
        };
        lastLoad += 1;

        return lastLoad;
    };
    /** @param {number} load */
    const isReplaced = (load) => destroyed || load !== lastLoad;

    /** Takes the stream on screen away for a load, and says whether that load is still wanted. @param {number} load */
    const unloadFor = async (load) => {
        await unloadForAnother(player);

        return !isReplaced(load);
    };

    /** Starts a video that plays by itself, once. */
    const startItself = () => {
        if (autoplay) {
            autoplay = false;
            playSafely(videoEl);
        }
    };

    /** Does what was asked while the stream loaded, at its first picture. */
    const finishLoading = () => {
        const asked = whileLoading;
        whileLoading = null;
        if (asked === null) {
            return;
        }
        const to = asked.seek ?? (asked.places ? asked.from : null);
        if (to !== null) {
            seekTo(to);
        }
        // A speed a person picked while the stream loaded is not the one the browser set.
        if (videoEl.playbackRate === videoEl.defaultPlaybackRate && asked.rate !== videoEl.playbackRate) {
            videoEl.playbackRate = asked.rate;
        }
        if (asked.play) {
            playSafely(videoEl);
        }
    };

    videoEl.addEventListener("loadeddata", finishLoading);

    // Shaka's time bar can be used as soon as the new stream's length is known, before its first
    // picture, and moves the video with no word to the page. Shaka then takes the video to the
    // start of its load again for as long as it finds it at exactly the place the bar left it, so
    // the seek that follows goes a thousandth of a second past it.
    shakaHost.addEventListener("input", (event) => {
        const bar = event.target;
        if (whileLoading && bar instanceof HTMLInputElement && bar.matches(".shaka-seek-bar") && Number(bar.max) > 0) {
            whileLoading.seek = Number(bar.value) + 0.001;
        }
    }, true);

    /** @type {(load: number, audioIdx: number, burnTrack?: number|null, burnProfile?: string|null, skipSubtitles?: boolean) => Promise<void>} */
    let loadStream = async () => {
    };

    /** Reloads the stream at the playhead with the burn-in the sources ask for. */
    const reloadForBurn = async () => {
        const wanted = wantedBurn();
        const load = beginLoad();
        if (await unloadFor(load)) {
            await loadStream(load, audioIndex, wanted.track, wanted.profile, true);
        }
    };

    /**
     * Draws the current sources with the renderer each one needs. Each call is numbered, because a
     * track loads over the network and a second choice can start before the first has loaded:
     * whatever an earlier call loads after a later one started, or after the player closed, is
     * left out, and a bitmap renderer it made is destroyed, so only the last choice draws.
     */
    const applySubtitles = async () => {
        const generation = ++subtitleGeneration;
        const isCurrent = () => !destroyed && generation === subtitleGeneration;
        destroyJassub();
        destroyBitmapSubtitleRenderer(videoEl);
        bitmapError = "";

        const wanted = wantedBurn();
        if (player && (activeBurnTrack !== wanted.track || activeBurnProfile !== wanted.profile)
            && (activeBurnTrack !== null || wanted.track !== null)) {
            await reloadForBurn();
        }
        if (!isCurrent()) {
            return;
        }

        cueLayer.clear();
        let shakaSelected = false;
        for (const source of sources) {
            const renderer = rendererFor(source);
            if (renderer === "cues" && source.cues) {
                cueLayer.set(source.position === "top" ? "top" : "bottom", source.cues);
            } else if (renderer === "cues") {
                const text = typeof source.text === "string"
                    ? source.text
                    : await fetch(String(source.url), {credentials: "same-origin", signal: sessionAbort.signal})
                        .then((r) => r.ok ? r.text() : "")
                        .catch(() => "");
                if (!isCurrent()) {
                    return;
                }
                cueLayer.set(source.position === "top" ? "top" : "bottom", parseVttCues(text));
            } else if (renderer === "shaka" && player) {
                try {
                    const entry = await shakaTextTrack(source);
                    if (!isCurrent()) {
                        return;
                    }
                    selectShakaText(entry.track, entry.native);
                    shakaSelected = true;
                } catch {
                    // A track that fails to load leaves the player without subtitles rather
                    // than without video.
                }
            } else if (renderer === "bitmap") {
                try {
                    await createBitmapSubtitleRenderer(videoEl, {rawBitmapSrc: source.url, filename: source.fileName}, isCurrent);
                } catch (e) {
                    if (isCurrent()) {
                        bitmapError = bitmapFailureText(e);
                    }
                }
                if (!isCurrent()) {
                    return;
                }
            } else if (renderer === "ass") {
                assFaces = facesFor(typeof source.text === "string" ? source.text : null).join();
                // A page that cannot draw the file's styles shows its words, rather than no subtitle.
                const showWords = async () => {
                    if (!isCurrent() || typeof source.text !== "string") {
                        return;
                    }
                    destroyJassub();
                    const {plainCues} = await import("app/subtitle-ass-file");
                    if (isCurrent()) {
                        cueLayer.set("bottom", plainCues(source.text));
                    }
                };
                jassub = createJassub(videoEl, source, () => void showWords());
                if (jassub === null) {
                    await showWords();
                }
            }
        }
        if (!shakaSelected && player) {
            selectShakaText();
        }
    };

    const ready = (async () => {
        try {
            await ensurePlayerRuntime();
        } catch {
            if (!destroyed) {
                shakaHost.innerHTML = `<div class="preview-video-warn">${iconHtml("status-warning")} The video player could not be loaded. Check your connection and try again.</div>`;
            }
            return;
        }
        if (destroyed) {
            return;
        }

        if (typeof shaka === "undefined") {
            videoEl.src = nativeSrcUrl(audioIndex);
            videoEl.load();
            startItself();
            return;
        }

        try {
            shaka.polyfill.installAll();
            recordTypeQuestions();
            if (!shaka.Player.isBrowserSupported()) {
                videoEl.src = nativeSrcUrl(audioIndex);
                videoEl.load();
                startItself();
                return;
            }

            const shakaPlayer = new shaka.Player();
            await shakaPlayer.attach(videoEl);
            player = shakaPlayer;
            const {createSeekNote} = await import("app/player-seek-note");
            if (destroyed) {
                return;
            }
            const note = createSeekNote(shakaHost, videoEl);
            seekNote = note;
            configureShaka(shakaPlayer);
            const isCurrent = () => player === shakaPlayer && !destroyed;
            const loadAgain = async () => {
                const load = beginLoad();
                try {
                    if (await unloadFor(load)) {
                        await loadStream(load, audioIndex, activeBurnTrack, activeBurnProfile, false);
                    }
                } catch (err) {
                    reportDecodeFailure(err);
                    // A file gone from under the player, as one copied over or renamed while it
                    // played, is refused for good, so the player says what happened to it. Any
                    // other refusal, such as a share that does not answer, may pass at the next kick.
                    if (err instanceof StreamRefusal && err.status === 404 && !destroyed) {
                        shakaHost.innerHTML = playbackErrorHtml(err, videoCodecParam !== "");
                    }
                    throw err;
                }
            };
            watchStreamingErrors(shakaPlayer, videoEl, isCurrent, loadAgain);
            watchStalls(shakaPlayer, videoEl, isCurrent, loadAgain, note.nudge);
            watchFilePlay(videoEl, {
                url: serveUrl,
                isFilePlayed: () => player === shakaPlayer && !destroyed && canDirectPlay && activeBurnTrack === null,
                signal: sessionAbort.signal,
                reload: async (wasPlaying) => {
                    const load = beginLoad();
                    if (whileLoading !== null) {
                        whileLoading.play = wasPlaying;
                    }
                    if (await unloadFor(load)) {
                        await loadStream(load, audioIndex, null, null, false);
                    }
                },
                refused: (refusal) => {
                    shakaHost.innerHTML = playbackErrorHtml(refusal);
                },
            });
            shakaPlayer.addEventListener("gapjumped", note.nudge);
            watchStreamEnd(shakaPlayer, videoEl, note.nudge);
            shakaUi = mountShakaControls(shaka, shakaPlayer, shakaHost, videoEl);

            loadStream = async (load, audioIdx, burnTrack = null, burnProfile = null, skipSubtitles = false) => {
                if (isReplaced(load)) {
                    return;
                }
                const startTime = whileLoading?.from ?? null;
                const useHls = !(canDirectPlay && burnTrack === null);
                note.begin(useHls, startTime);
                if (openSession !== null) {
                    hlsSessions.stop(openSession.audio, openSession.burn, openSession.profile);
                }
                openSession = useHls ? {audio: audioIdx, burn: burnTrack, profile: burnProfile} : null;
                // Said before the stream is there, so a choice made while it loads is compared with it.
                activeBurnTrack = burnTrack;
                activeBurnProfile = burnTrack === null ? null : String(burnProfile || "full");
                const sessionId = useHls ? hlsSessions.track(audioIdx, burnTrack, burnProfile) : null;
                // Read after the probe, which renews a stale token.
                const srcUrl = () => buildSrcUrl(audioIdx, burnTrack, sessionId)
                    + (burnTrack === null ? "" : ("&burn=" + encodeURIComponent(String(burnProfile || "full"))));
                if (useHls) {
                    const probed = await probeStream(shakaHost, sessionAbort.signal, {
                        url: fileBase + "/hls/" + audioIdx + "/probe?sid=" + encodeURIComponent(String(sessionId))
                            + playbackTokenParam()
                            + (burnTrack === null ? "" : ("&sub=" + encodeURIComponent(String(burnTrack))
                                + "&burn=" + encodeURIComponent(String(burnProfile || "full"))))
                            + videoCodecParam,
                        transcodesVideo: videoCodecParam !== "",
                        burnsSubtitle: burnTrack !== null,
                    }).catch((error) => {
                        // A newer load stops this one's conversion, which the server then refuses.
                        if (isReplaced(load)) {
                            return false;
                        }
                        throw error;
                    });
                    if (!probed || isReplaced(load)) {
                        return;
                    }
                    const loaded = await loadWithRetries(shakaPlayer, srcUrl(), startTime, sessionAbort.signal, () => !isReplaced(load));
                    if (!loaded) {
                        return;
                    }
                } else {
                    // Shaka puts a video it plays from the file's own address at the start time it is
                    // given only after the first picture, over a seek made while the file loaded, so
                    // it is given none, and the first picture puts the video where it should be.
                    if (whileLoading !== null) {
                        whileLoading.places = true;
                    }
                    await shakaPlayer.load(srcUrl(), null, undefined);
                }
                if (isReplaced(load)) {
                    return;
                }
                shakaTextTracks.clear();
                bitmapError = "";
                if (burnTrack === null) {
                    if (!skipSubtitles) {
                        await applySubtitles();
                    }
                } else {
                    selectShakaText();
                }
            };

            const initialBurn = wantedBurn();
            await loadStream(beginLoad(), audioIndex, initialBurn.track, initialBurn.profile, false);
            if (initialBurn.track !== null && !destroyed) {
                await applySubtitles();
            }
            if (!destroyed) {
                startItself();
            }
        } catch (err) {
            if (sessionAbort.signal.aborted) {
                return;
            }
            reportDecodeFailure(err);
            console.warn("[player] shaka init/load failed", err);
            if (!(canDirectPlay && activeBurnTrack === null)) {
                // The HLS transcode failed, so it shows an error rather than assigning an
                // .m3u8 URL to videoEl.src, which no browser parses natively.
                shakaHost.innerHTML = playbackErrorHtml(err, videoCodecParam !== "");
            } else {
                videoEl.src = nativeSrcUrl(audioIndex);
                videoEl.load();
                startItself();
            }
        }
    })();

    return {
        video: videoEl,
        root,
        ready,

        /**
         * Switches the audio stream, and goes on at the playhead, playing or paused as it was.
         * @param {number} index
         */
        async setAudio(index) {
            audioIndex = Number(index) || 0;
            if (!player || destroyed) {
                return;
            }
            const wanted = wantedBurn();
            const load = beginLoad();
            if (!await unloadFor(load)) {
                return;
            }
            await loadStream(load, audioIndex, wanted.track, wanted.profile, true);
            if (wanted.track === null && !isReplaced(load)) {
                await applySubtitles();
            }
        },

        /**
         * Shows these subtitle tracks in place of the current ones. An empty list shows none.
         * @param {SubtitleSource[]} next
         */
        async setSubtitles(next) {
            assertShowableSubtitles(next);
            sources = [...next];
            if (destroyed) {
                return;
            }
            if (!player) {
                // Before shaka exists only the cue layer can draw, and the first load applies
                // the rest, so the cues of the subtitle before go until then.
                if (sources.every((source) => rendererFor(source) === "cues")) {
                    await applySubtitles();
                } else {
                    subtitleGeneration++;
                    cueLayer.clear();
                }
                return;
            }
            await applySubtitles();
        },

        /**
         * Gives the ASS track JASSUB draws from text new text in place, keeping the renderer,
         * so a script that changes many times a second redraws at once. Resolves false when no
         * such track is drawn, when the text names a face the renderer did not load, or when the
         * renderer refuses the text, and the caller sets the subtitles instead.
         * @param {string} text
         * @param {string} [drawn] the text without the fonts inside it, which the renderer keeps from
         *   the text it drew before, so it reads none of them again
         * @returns {Promise<boolean>}
         */
        async replaceAssText(text, drawn = text) {
            const shown = sources;
            const drawing = jassub;
            const index = shown.findIndex((source) => source.kind === "ass" && typeof source.text === "string");
            if (destroyed || !drawing?.renderer || index < 0) {
                return false;
            }
            // A script naming a face the renderer did not load needs a new renderer, which the
            // caller makes when this returns false.
            const faces = facesFor(drawn).join();
            if (faces !== assFaces) {
                return false;
            }
            try {
                await drawing.renderer.setTrack(drawn);
                await drawing.resize(true);
            } catch (e) {
                if (shown !== sources) {
                    return false;
                }
                console.warn("[JASSUB] refused the new text:", e);

                return false;
            }
            // Another subtitle was chosen while the renderer drew this text, which is not its text.
            if (shown !== sources) {
                return false;
            }
            sources[index] = {...sources[index], text};
            return true;
        },

        /** @returns {SubtitleState} */
        subtitleState() {
            return {
                burnTrack: activeBurnTrack,
                burnProfile: activeBurnProfile,
                bitmapActive: Boolean(videoEl._bitmapSubRenderer),
                bitmapError,
            };
        },

        /** @param {number} seconds */
        seek(seconds) {
            const time = Math.max(0, Number(seconds) || 0);
            if (whileLoading) {
                // The element keeps its position, because shaka puts the video back at the start
                // of its load for as long as it finds it where it was before.
                whileLoading.seek = time;
                return;
            }
            seekTo(time);
        },

        play() {
            if (whileLoading) {
                whileLoading.play = true;
            }
            playSafely(videoEl);
        },

        /** Pauses the video, also while its stream loads, which would play once it is there. */
        pause() {
            autoplay = false;
            if (whileLoading) {
                whileLoading.play = false;
            }
            videoEl.pause();
        },

        /** @returns {boolean} whether the video plays, or will once its stream is loaded */
        isPlaying() {
            return autoplay || (whileLoading === null ? !videoEl.paused && !videoEl.ended : whileLoading.play);
        },

        /** @returns {number} */
        currentTime() {
            return videoEl.currentTime;
        },

        /**
         * Calls `listener` with the playhead in seconds as playback moves.
         * @param {(time: number) => void} listener
         * @returns {() => void} stops the calls
         */
        onTimeUpdate(listener) {
            timeListeners.add(listener);

            return () => timeListeners.delete(listener);
        },

        /** Stops playback and every HLS session, and removes the player. It runs once. */
        destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            sessionAbort.abort();
            stopHls();
            liveHlsStops.delete(stopHls);
            timeListeners.clear();
            // Shaka's own end no longer takes the player out of the window.
            playerWindow.close();
            cueLayer.destroy();
            seekNote?.destroy();
            try {
                shakaUi?.destroy();
            } catch {
            }
            shakaUi = null;
            try {
                player?.destroy();
            } catch {
            }
            player = null;
            destroyJassub();
            destroyBitmapSubtitleRenderer(videoEl);
            try {
                videoEl.pause();
                videoEl.removeAttribute("src");
                videoEl.querySelectorAll("source").forEach((s) => s.removeAttribute("src"));
                videoEl.load();
            } catch {
            }
            root.remove();
        },
    };
}

/**
 * The shaka settings every converted stream plays with, which app/audio-conversion uses too.
 *
 * @param {*} player
 */
export function configureShaka(player) {
    // Place the HLS content on the timeline by each segment's own PTS. The transcode backend
    // emits segments with -copyts, so they carry real source timestamps, and the SRT and VTT
    // cues live on that same absolute timeline. Two settings do it. `sequenceMode: false`
    // stops segments being glued end to end in playlist order, which is shaka's HLS default.
    // `ignoreManifestTimestampsInSegmentsMode: true` stops segments mode pinning each segment
    // to its manifest-declared start, so MSE appends with an offset of 0.
    //
    // The playlist is VOD, so shaka reads it once and seeks on its EXTINF times for the whole
    // session. The server makes those times true with a segment layout. A file without one
    // keeps the server's guesses, and a seek there lands where the fetched segment's content
    // really starts, which app/player-seek-note tells the person.
    player.configure({
        manifest: {
            hls: {
                sequenceMode: false,
                ignoreManifestTimestampsInSegmentsMode: true,
            },
        },
        // Segments are transcoded on demand, and a request can legitimately take a while
        // when it triggers a seek-restart or the encoder is momentarily behind. Shaka's
        // defaults of two attempts and tight connection and stall timeouts gave up on
        // exactly those requests and raised a CRITICAL error that froze playback for good.
        streaming: {
            retryParameters: {
                maxAttempts: 4,
                baseDelay: 500,
                backoffFactor: 2,
                fuzzFactor: 0.5,
                timeout: 60000,
                connectionTimeout: 30000,
                stallTimeout: 15000,
            },
        },
    });
}

/** The header of the last segment, which is FileStreamController::LAST_SEGMENT_HEADER in lower case. */
const LAST_SEGMENT_HEADER = "x-tabularr-last-segment";

/** The header of the newest segment of a file still being copied, FileStreamController::EARLIER_SEGMENT_HEADER in lower case. */
const EARLIER_SEGMENT_HEADER = "x-tabularr-earlier-segment";

/**
 * Ends a converted stream where the video really ends, and watches the segments of one player for
 * the last one.
 *
 * The playlist of a file whose keyframes Tabularr cannot list, such as a transport stream, is a
 * guess, and it can name more segments than the file has. The server marks the last segment there
 * is, and shaka is then told that the stream goes no further, so it asks for nothing more, the
 * video plays to its end, and the time bar shows its real length.
 *
 * A seek past the real end finds no picture, and shaka only ever jumps forward to one. So once the
 * last segment is there, such a seek goes back to the first picture before the end.
 *
 * A file that is still being copied has no last segment yet. A seek past what has been copied gets
 * the newest part there is, which the server marks as earlier than asked, so the player goes back
 * to it in the same way, and the stream goes on, because a later seek finds more.
 *
 * @param {*} player the `shaka.Player`
 * @param {HTMLMediaElement} media
 * @param {(reason: import("app/player-seek-note").OwnMoveReason) => void} [moved] told after the media
 *     was moved back, which no person asked for, with "copying" for a move back to the newest part
 *     of a file still being copied and "end" for a move back from past the end
 */
export function watchStreamEnd(player, media, moved = () => undefined) {
    /** @type {Map<{startTime: number, endTime: number}, number>} the end each had in the playlist */
    const last = new Map();
    /** @type {Set<{startTime: number, endTime: number}>} the segments that hold the newest part there is, earlier than asked */
    const earlier = new Set();

    /**
     * Moves a seek that waits past the newest picture back to the first picture of the newest part.
     *
     * @param {import("app/player-seek-note").OwnMoveReason} reason
     */
    const backToNewest = (reason) => {
        const buffered = media.buffered;
        const at = buffered.length - 1;
        if (at >= 0 && media.currentTime >= buffered.end(at)) {
            media.currentTime = buffered.start(at);
            moved(reason);
        }
    };

    player.getNetworkingEngine()?.registerResponseFilter((/** @type {*} */ _type, /** @type {*} */ response, /** @type {*} */ context) => {
        const segment = context?.segment;
        if (!segment) {
            return;
        }
        if (response.headers?.[EARLIER_SEGMENT_HEADER]) {
            earlier.add(segment);
        } else {
            earlier.delete(segment);
        }
        if (response.headers?.[LAST_SEGMENT_HEADER]) {
            last.set(segment, last.get(segment) ?? segment.endTime);
        } else if (last.has(segment)) {
            // After another seek, the same name holds another part of the video, with more to come.
            segment.endTime = last.get(segment);
            last.delete(segment);
        }
    });

    player.addEventListener("segmentappended", (/** @type {*} */ event) => {
        const newest = [...earlier].find((entry) => entry.startTime === event.start);
        if (newest) {
            earlier.delete(newest);
            backToNewest("copying");
        }
        const segment = [...last.keys()].find((entry) => entry.startTime === event.start);
        if (!segment) {
            return;
        }
        // Shaka ends the stream when the last segment it took reaches the end of the playlist.
        segment.endTime = Number.POSITIVE_INFINITY;
        backToNewest("end");
    });
}

/** shaka.util.Error.Code.BAD_HTTP_STATUS, whose data holds the address and then the status. */
const HTTP_STATUS_ERROR = 1001;

/** How many seconds of the stream the video still holds after the playhead. @param {HTMLVideoElement} videoEl */
function secondsHeld(videoEl) {
    const at = videoEl.currentTime;
    for (let i = 0; i < videoEl.buffered.length; i++) {
        if (videoEl.buffered.start(i) <= at + 0.1 && videoEl.buffered.end(i) >= at) {
            return videoEl.buffered.end(i) - at;
        }
    }

    return 0;
}

/**
 * Resumes streaming after a critical network error, a few times.
 *
 * Even with the retry budget, a critical network error stops shaka's streaming engine for
 * good, and the video then sits on a spinner while the server may recover seconds later,
 * after a fresh transcode briefly saturated the media disk. The budget resets once playback
 * runs.
 *
 * A conversion the server ended answers 409 for good, as it does on Windows when a task replaced the
 * video, so no try of the same stream can pass. The stream is then loaded again, which starts a new
 * conversion, once the video has played what it holds. A video that is paused starts none until a
 * person plays it on, because nobody watches it.
 *
 * @param {*} player
 * @param {HTMLVideoElement} videoEl
 * @param {() => boolean} isCurrent
 * @param {() => Promise<void>} loadAgain loads the stream again where the video stands
 */
function watchStreamingErrors(player, videoEl, isCurrent, loadAgain) {
    let attempts = 0;
    /** @type {ReturnType<typeof setInterval>|null} */
    let ended = null;
    const goOnOncePlayed = () => {
        ended ??= setInterval(() => {
            const gone = !isCurrent();
            if (!gone && (videoEl.paused || secondsHeld(videoEl) > 1)) {
                return;
            }
            clearInterval(/** @type {ReturnType<typeof setInterval>} */ (ended));
            ended = null;
            if (!gone) {
                loadAgain().catch((e) => {
                    console.warn("[player] could not start the ended stream again:", e);
                });
            }
        }, 250);
    };
    player.addEventListener("error", (event) => {
        const detail = /** @type {*} */ (event).detail;
        reportDecodeFailure(detail);
        const isCritical = detail && detail.severity === shaka.util.Error.Severity.CRITICAL;
        const isNetwork = detail && detail.category === shaka.util.Error.Category.NETWORK;
        if (!isCritical || !isNetwork || attempts >= 5) {
            return;
        }
        if (detail.code === HTTP_STATUS_ERROR && detail.data?.[1] === 409) {
            goOnOncePlayed();
            return;
        }
        attempts += 1;
        const delayMs = 1500 * attempts;
        console.warn("[player] streaming network error (code " + detail.code + ") — resuming in "
            + delayMs + "ms (attempt " + attempts + "/5)");
        setTimeout(() => {
            if (!isCurrent()) {
                return;
            }
            try {
                if (typeof player.retryStreaming === "function") {
                    player.retryStreaming();
                }
            } catch {
            }
        }, delayMs);
    });
    videoEl.addEventListener("playing", () => {
        attempts = 0;
    });
}

/**
 * The last-resort stall watchdog.
 *
 * Shaka can wedge itself silently: a failed segment request inside its v5 cross-boundary reset
 * path dispatches no error event and schedules no retry, so playback stops with a spinner that
 * never ends. When the video should be progressing but the playhead has not moved for about
 * 12 seconds, the first kick asks shaka to resume and nudges the playhead, and later kicks
 * rebuild the stream at the stuck position through `reload`.
 *
 * @param {*} player
 * @param {HTMLVideoElement} videoEl
 * @param {() => boolean} isCurrent
 * @param {() => Promise<void>} reload loads the stream again where the video stands
 * @param {() => void} nudged told after the playhead was nudged, which no person asked for
 */
function watchStalls(player, videoEl, isCurrent, reload, nudged) {
    let lastTime = -1;
    /** @type {number|null} */
    let stuckSince = null;
    let kicks = 0;
    let recovering = false;
    const timer = setInterval(() => {
        if (!isCurrent()) {
            clearInterval(timer);
            return;
        }
        if (recovering) {
            return;
        }
        const t = videoEl.currentTime;
        // Progress must mean more than the watchdog's own +0.1 s nudge, or each nudge resets
        // the detection and the escalation loops on its first rung forever. Real playback
        // advances about 3 s per tick, and a seek jumps further still.
        const progressed = Math.abs(t - lastTime) > 0.5;
        const active = !videoEl.paused && !videoEl.ended && t > 0;
        lastTime = t;
        if (!active || progressed) {
            stuckSince = null;
            kicks = 0;
            return;
        }
        if (stuckSince === null) {
            stuckSince = Date.now();
            return;
        }
        if (Date.now() - stuckSince < 12000 || kicks >= 4) {
            return;
        }
        kicks += 1;
        stuckSince = Date.now();
        if (kicks === 1) {
            console.warn("[player] playback stalled ~12s — retryStreaming + nudge (kick 1/4)");
            try {
                if (typeof player.retryStreaming === "function") {
                    player.retryStreaming();
                }
                videoEl.currentTime = t + 0.1;
                nudged();
            } catch {
            }
            return;
        }
        console.warn("[player] still stalled — full reload at t=" + t.toFixed(3) + " (kick " + kicks + "/4)");
        recovering = true;
        void (async () => {
            try {
                await reload();
                playSafely(videoEl);
            } catch (e) {
                console.warn("[player] stall-recovery reload failed:", e);
            } finally {
                recovering = false;
            }
        })();
    }, 3000);
}

/**
 * The reason the server gave for refusing a stream or a file, or `fallback` when it gave none.
 *
 * @param {Response} response
 * @param {string} fallback
 * @returns {Promise<StreamRefusal>}
 */
async function refusalOf(response, fallback) {
    const said = await response.json().catch(() => (/** @type {*} */ ({})));

    return new StreamRefusal(extractErrorMessage(said, fallback), response.status);
}

/** How long a file that plays itself waits before each try to go on after a failed read, in milliseconds. */
const FILE_PLAY_RETRY_MS = [500, 1500, 3000, 6000];

const FILE_UNREADABLE = "The video can no longer be read.";

/**
 * Goes on with a file the browser plays itself after one of its reads failed.
 *
 * A media element gives up at the first part of the file it cannot read, with no word to the page,
 * so a save that replaced the video left a stopped picture. The server answers the address of a
 * replaced video with the version in the trash, so the player goes on where it was once the move is
 * done. An address that stays refused shows the server's reason in the player's place.
 *
 * @param {HTMLVideoElement} videoEl
 * @param {{
 *   url: string,
 *   isFilePlayed: () => boolean,
 *   signal: AbortSignal,
 *   reload: (wasPlaying: boolean) => Promise<void>,
 *   refused: (refusal: StreamRefusal) => void,
 * }} file
 */
export function watchFilePlay(videoEl, {url, isFilePlayed, signal, reload, refused}) {
    let playing = false;
    let recovering = false;
    let tries = 0;
    videoEl.addEventListener("play", () => {
        playing = true;
    });
    // The browser pauses a video whose read failed, which nobody asked for.
    videoEl.addEventListener("pause", () => {
        playing = playing && videoEl.error !== null;
    });
    videoEl.addEventListener("timeupdate", () => {
        tries = videoEl.error === null && !recovering ? 0 : tries;
    });
    videoEl.addEventListener("error", () => {
        if (recovering || !isFilePlayed() || videoEl.error?.code !== MediaError.MEDIA_ERR_NETWORK) {
            return;
        }
        recovering = true;
        void (async () => {
            let refusal = new StreamRefusal(FILE_UNREADABLE);
            try {
                while (tries < FILE_PLAY_RETRY_MS.length) {
                    await new Promise((resolve) => {
                        setTimeout(resolve, FILE_PLAY_RETRY_MS[tries]);
                    });
                    tries += 1;
                    if (!isFilePlayed()) {
                        return;
                    }
                    const answer = await fetch(playedUrl(url), {credentials: "same-origin", headers: {Range: "bytes=0-0"}, signal}).catch(() => null);
                    if (answer?.ok) {
                        await reload(playing);
                        return;
                    }
                    refusal = answer === null ? refusal : await refusalOf(answer, FILE_UNREADABLE);
                }
                if (isFilePlayed()) {
                    refused(refusal);
                }
            } catch (e) {
                console.warn("[player] could not go on with the file:", e);
            } finally {
                recovering = false;
            }
        })();
    });
}

/**
 * Asks the server to start the HLS encode and waits for its first segment, under a notice.
 *
 * The probe runs before the playlist reaches shaka, so shaka never makes parallel segment
 * requests before ffmpeg is ready, which would exhaust PHP workers and hang the whole app.
 * Resolves false when the player was torn down meanwhile, and throws the server's reason
 * when the encode failed.
 *
 * @param {HTMLElement} shakaHost
 * @param {AbortSignal} signal
 * @param {{url: string, transcodesVideo: boolean, burnsSubtitle: boolean}} probe
 * @returns {Promise<boolean>}
 */
async function probeStream(shakaHost, signal, probe) {
    const overlay = document.createElement("div");
    overlay.className = emptyLineClass({extra: "empty-state--overlay preview-video-transcoding"});
    overlay.setAttribute("role", "status");
    overlay.innerHTML = `${spinnerHtml()}<span>Preparing stream…</span>`;
    shakaHost.appendChild(overlay);
    const status = overlay.querySelector("span");
    const slowNoticeTimer = status ? scheduleSlowStreamNotice(status, probe.transcodesVideo, probe.burnsSubtitle) : null;
    const settle = () => {
        if (slowNoticeTimer !== null) {
            window.clearTimeout(slowNoticeTimer);
        }
        overlay.remove();
    };

    try {
        const response = await fetch(probe.url, {credentials: "same-origin", signal});
        if (!response.ok) {
            throw await refusalOf(response, "Transcode failed (HTTP " + response.status + ")");
        }
    } catch (e) {
        settle();
        if (signal.aborted) {
            return false;
        }
        throw e;
    }
    settle();

    return !signal.aborted;
}

/**
 * Takes the stream away from shaka because another one follows, which the third argument says. Told
 * nothing, shaka takes the end of a stream for the end of the video, so it leaves full screen and
 * closes the Picture-in-Picture window.
 *
 * @param {*} player
 */
async function unloadForAnother(player) {
    await player.unload(true, false, true).catch(() => {
    });
}

/**
 * Hands an HLS playlist to shaka, retrying a transient failure twice.
 *
 * The app's HLS manifest omits #EXT-X-ENDLIST until the encode finishes, so it can keep
 * growing while playback continues, although it declares #EXT-X-PLAYLIST-TYPE:VOD, which the
 * HLS spec does not allow without ENDLIST. Shaka treats the missing ENDLIST as live and, with
 * no explicit start time, starts at the live edge of a seekable range that is mostly guessed.
 * Passing 0 whenever there is no resume position bypasses that default.
 *
 * @param {*} player
 * @param {string} srcUrl
 * @param {number|null} startTime
 * @param {AbortSignal} signal
 * @param {() => boolean} [isWanted] whether no newer load replaced this one, which ends this one
 *     with an error. Another try would then take the newer stream away again.
 * @returns {Promise<boolean>} false when the player was torn down meanwhile, or a newer load came
 */
export async function loadWithRetries(player, srcUrl, startTime, signal, isWanted = () => true) {
    let lastErr = null;
    for (let attempt = 0; attempt < 3; attempt++) {
        if (signal.aborted || !isWanted()) {
            return false;
        }
        try {
            await player.load(srcUrl, startTime ?? 0, "application/vnd.apple.mpegurl");
            return true;
        } catch (e) {
            if (!isWanted()) {
                return false;
            }
            lastErr = e;
            await unloadForAnother(player);
            if (signal.aborted) {
                return false;
            }
            await /** @type {Promise<void>} */ (new Promise((resolve) => {
                const t = setTimeout(resolve, 400);
                signal.addEventListener("abort", () => {
                    clearTimeout(t);
                    resolve();
                }, {once: true});
            }));
        }
    }
    throw lastErr;
}

/**
 * Renders an ASS track through JASSUB, which is libass in WebAssembly, from a URL or from the
 * script's text. Returns null when JASSUB is missing or refuses the track.
 *
 * The renderer loads Liberation Sans and the bundled face of each family the script names,
 * from `app/subtitle-fonts`. A style naming a font the page lacks, such as Arial, falls back
 * to Liberation Sans in the weight it asks for. JASSUB otherwise loads a face only when no
 * fallback is found, and draws nothing until then.
 *
 * @param {HTMLVideoElement} videoEl
 * @param {SubtitleSource} source
 * @param {() => void} onFailure called when the renderer was made and then could not start
 * @returns {*}
 */
function createJassub(videoEl, source, onFailure) {
    if (typeof JASSubModule === "undefined") {
        console.warn("[JASSUB] JASSubModule is not defined — jassub.js may not have loaded");
        return null;
    }
    const files = {...JASSUB_FILES, ...window.mediaUiBootstrap?.playerAssets?.jassub};
    try {
        const instance = new JASSubModule.default({
            video: videoEl,
            workerUrl: files.workerUrl,
            wasmUrl: files.wasmUrl,
            wasmWorkerUrl: files.wasmWorkerUrl,
            modernWasmUrl: files.modernWasmUrl,
            modernWasmWorkerUrl: files.modernWasmWorkerUrl,
            availableFonts: {"liberation sans": files.fontUrl},
            fonts: facesFor(typeof source.text === "string" ? source.text : null),
            ...(typeof source.text === "string" ? {subContent: source.text} : {subUrl: source.url}),
        });
        const canvas = instance._canvas;
        if (canvas) {
            canvas.style.visibility = "hidden";
            canvas.style.zIndex = "2";
        }
        instance.ready.then(() => {
            if (canvas) {
                canvas.style.zIndex = "2";
                canvas.style.visibility = "visible";
            }
            // JASSUB draws on each new video frame, and a paused video sends none, so a
            // renderer made while paused draws the frame on screen itself.
            if (videoEl.paused && videoEl.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
                void instance.manualRender({mediaTime: videoEl.currentTime, width: videoEl.videoWidth, height: videoEl.videoHeight});
            }
        }).catch((e) => {
            console.error("[JASSUB] renderer ready FAILED:", e);
            onFailure();
        });

        return instance;
    } catch (e) {
        console.error("[JASSUB] constructor threw:", e);

        return null;
    }
}

/**
 * The mount's own text renderer: one region at the bottom and one at the top, each showing
 * the cues active at the playhead.
 *
 * The regions are created on first use, so a player that never asks for them keeps the DOM it
 * had. It follows the playhead on every animation frame while playing and on each seek.
 *
 * @param {HTMLElement} shakaHost
 * @param {HTMLVideoElement} videoEl
 */
function createCueLayer(shakaHost, videoEl) {
    /** @type {Record<"bottom"|"top", {cues: Array<{start: number, end: number, text: string}>, element: HTMLElement|null, shown: string}>} */
    const regions = {
        bottom: {cues: [], element: null, shown: ""},
        top: {cues: [], element: null, shown: ""},
    };
    let frame = 0;
    /** The window the video stands in, whose frames the browser draws also while the page's tab is hidden. */
    let view = window;

    const render = () => {
        for (const position of /** @type {Array<"bottom"|"top">} */ (["bottom", "top"])) {
            const region = regions[position];
            if (!region.element) {
                continue;
            }
            const text = activeCueText(region.cues, videoEl.currentTime);
            if (text === region.shown) {
                continue;
            }
            region.shown = text;
            region.element.replaceChildren(...cueTextFragment(text).childNodes);
            region.element.hidden = text === "";
        }
    };
    const loop = () => {
        render();
        frame = videoEl.paused || videoEl.ended ? 0 : view.requestAnimationFrame(loop);
    };
    const start = () => {
        if (frame === 0) {
            frame = view.requestAnimationFrame(loop);
        }
    };
    const events = /** @type {Array<[string, () => void]>} */ ([["play", start], ["playing", start], ["seeked", render], ["timeupdate", render]]);
    events.forEach(([name, handler]) => videoEl.addEventListener(name, handler));

    return {
        /**
         * @param {"bottom"|"top"} position
         * @param {Array<{start: number, end: number, text: string}>} cues
         */
        set(position, cues) {
            const region = regions[position];
            if (!region.element) {
                region.element = document.createElement("div");
                region.element.dir = "auto";
                region.element.className = "preview-subtitle-overlay" + (position === "top" ? " preview-subtitle-overlay--top" : "");
                region.element.hidden = true;
                shakaHost.appendChild(region.element);
            }
            region.cues = cues;
            region.shown = "\u0000";
            render();
        },
        clear() {
            for (const region of Object.values(regions)) {
                region.cues = [];
                region.shown = "\u0000";
                if (region.element) {
                    region.element.replaceChildren();
                    region.element.hidden = true;
                }
            }
        },
        /** Goes on with the frames of the window the video stands in now. */
        follow() {
            view.cancelAnimationFrame(frame);
            frame = 0;
            view = videoEl.ownerDocument.defaultView ?? window;
            start();
        },
        destroy() {
            if (frame !== 0) {
                view.cancelAnimationFrame(frame);
                frame = 0;
            }
            events.forEach(([name, handler]) => videoEl.removeEventListener(name, handler));
        },
    };
}
