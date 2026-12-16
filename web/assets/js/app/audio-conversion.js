import {requestJson} from "app/json-request";
import {ensurePlayerRuntime} from "app/player-runtime";
import {configureShaka, createHlsSessionTracker, loadWithRetries, playbackTokenParam, watchStreamEnd} from "app/player-mount";

/**
 * Plays an audio file the browser cannot decode, such as DTS, AC-3, or TrueHD, converted to
 * AAC by the server, in the audio preview's own `<audio>` element.
 *
 * The server converts it over HLS as it converts a video's audio track, through the routes of
 * the file's kind: `/ui/files/{id}`, `/ui/trash-copies/{id}`, or
 * `/ui/staged/{id}/outputs/{index}`. The encode is started and awaited through the probe route
 * before shaka reads the playlist, as app/player-mount does, so shaka never asks for segments
 * that do not exist yet. `destroy()` and a page that goes away stop the session, so a closed
 * preview never leaves the server encoding.
 */

/** The stops of every conversion still running, which a page that goes away sends. */
const liveStops = new Set();

window.addEventListener("pagehide", () => {
    liveStops.forEach((stop) => {
        try {
            stop();
        } catch {
        }
    });
});

/**
 * Feeds `media` the converted stream of one audio track.
 *
 * `ready` resolves true once the stream is loaded, and false when the player was closed first
 * or the conversion failed, in which case `failure()` says why in a sentence a person reads.
 *
 * @param {HTMLMediaElement} media
 * @param {{fileBase: string, audioIndex: number}} options
 * @returns {{ready: Promise<boolean>, failure: () => string, destroy: () => void}}
 */
export function convertAudioInto(media, {fileBase, audioIndex}) {
    const abort = new AbortController();
    const playerId = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    const sessions = createHlsSessionTracker(fileBase, playerId, "");
    const stop = () => sessions.stopAll();
    liveStops.add(stop);
    let destroyed = false;
    let failure = "";
    /** @type {*} */
    let player = null;

    const ready = (async () => {
        try {
            await ensurePlayerRuntime();
        } catch {
            failure = "The audio player could not be loaded. Check your connection and try again.";
            return false;
        }
        if (destroyed) {
            return false;
        }
        if (typeof shaka !== "undefined") {
            shaka.polyfill.installAll();
        }
        if (typeof shaka === "undefined" || !shaka.Player.isBrowserSupported()) {
            failure = "This browser cannot play a converted stream.";
            return false;
        }
        const sessionId = sessions.track(audioIndex);
        const query = "?sid=" + encodeURIComponent(sessionId) + playbackTokenParam();
        const probe = await requestJson(fileBase + "/hls/" + audioIndex + "/probe" + query, {signal: abort.signal});
        if (destroyed) {
            return false;
        }
        if (!probe.ok) {
            failure = probe.message !== "" ? probe.message : "The audio could not be converted.";
            return false;
        }
        player = new shaka.Player();
        await player.attach(media);
        configureShaka(player);
        watchStreamEnd(player, media);

        return await loadWithRetries(player, fileBase + "/hls/" + audioIndex + "/playlist.m3u8" + query, null, abort.signal);
    })().catch((error) => {
        if (!destroyed) {
            failure = "The audio could not be converted: " + String(error?.message || error);
        }
        return false;
    });

    return {
        ready,
        failure: () => failure,
        destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            abort.abort();
            stop();
            liveStops.delete(stop);
            try {
                player?.destroy();
            } catch {
            }
            player = null;
        },
    };
}
