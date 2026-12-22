/**
 * The small video beside the two strips of the timeline dialog of `app/timeline-adjust`,
 * which shows the file where the dialog's playhead is.
 *
 * It plays the same file the full player would: a staged output by its own addresses, and a library
 * file by its row. Before anything streams it decides how the file plays as every player does, so a
 * file the browser cannot play shows the same question in the preview's place, and nothing streams
 * until the person allows it there. It opens paused and plays with the player's own controls inside
 * the video, as every player of Tabularr does. A seek the person makes with its seek bar moves the
 * dialog's playhead, and a seek the dialog asks for moves the seek bar, so the two follow each other.
 * Destroying it ends its stream, as closing the full player does.
 *
 * A stream that copies the video can only start a segment at a keyframe, so a seek may show a frame
 * other than the one asked for. After each seek the preview reads the time of the frame it shows and
 * hands it to the dialog, which tells the person when that frame is far from the playhead.
 */

import {requestJson} from "app/json-request";
import {decideVideoPlayback} from "app/playback-consent";
import {mountVideoPlayer} from "app/player-mount";

/** How long the preview waits for the browser to name the frame it shows after a seek, in milliseconds. */
const FRAME_WAIT_MS = 1500;

/**
 * @typedef {{file_id: number, staged_id: number, index: number|null, ext: string}} PlaySource
 * @typedef {"direct"|"copy"|"encode"} StreamKind how the file reaches the browser: from its own
 *   address, as a stream that copies the video, or as one that encodes it
 * @typedef {Object} PreviewEvents
 * @property {(seconds: number) => void} onTime the playhead while the preview plays, where it stopped, and where the person sought to
 * @property {(seconds: number, kind: StreamKind) => void} onShown the time of the frame shown after a seek while paused
 */

/**
 * The addresses of the file the preview plays: a staged output's own, or the library file's.
 * @param {PlaySource} play
 * @returns {{fileBase: string, mediainfo: string, serve: string, fileId: number|null, staged: boolean}}
 */
export function previewSource(play) {
    if (play.index !== null && play.staged_id > 0) {
        const base = `/ui/staged/${Number(play.staged_id)}/outputs/${Number(play.index)}`;
        return {fileBase: base, mediainfo: `${base}/mediainfo`, serve: `${base}/serve`, fileId: null, staged: true};
    }
    const base = `/ui/files/${Number(play.file_id)}`;
    return {fileBase: base, mediainfo: `${base}/mediainfo`, serve: `${base}/serve`, fileId: Number(play.file_id), staged: false};
}

/**
 * Starts the preview in `host`, paused at `startSeconds`.
 *
 * @param {HTMLElement} host
 * @param {PlaySource} play
 * @param {number} startSeconds
 * @param {PreviewEvents} events
 */
export function createTimelinePreview(host, play, startSeconds, events) {
    /** @type {ReturnType<typeof mountVideoPlayer> | null} */
    let player = null;
    let abort = new AbortController();
    let destroyed = false;
    /** Where the preview goes once its player is there, which a seek before that moves. */
    let wanted = Math.max(0, startSeconds);
    /** @type {StreamKind|null} */
    let kind = null;
    let frameWait = 0;
    /** The browser's call for the next frame drawn, which a newer read or playing takes back. */
    let frameCall = 0;
    /** The time of a seek the dialog asked for and the player has not finished, which is no seek of the person's. */
    let asked = /** @type {number|null} */ (null);

    /** Stops waiting for the frame of an earlier seek, so its answer never lands on a later one. */
    const stopFrameRead = () => {
        window.clearTimeout(frameWait);
        if (frameCall !== 0) {
            player?.video.cancelVideoFrameCallback?.(frameCall);
            frameCall = 0;
        }
    };

    /** Reads the frame the video shows once a seek settles while it is paused. */
    const readShownFrame = () => {
        const video = player?.video;
        if (!video || !kind || !video.paused) {
            return;
        }
        stopFrameRead();
        let told = false;
        const tell = (/** @type {number} */ seconds) => {
            if (told || destroyed || !kind) {
                return;
            }
            told = true;
            stopFrameRead();
            events.onShown(seconds, kind);
        };
        // The frame's own time comes with the next frame the browser draws, which a seek makes
        // it draw. A browser that does not say falls back to where the video stands.
        if (typeof video.requestVideoFrameCallback === "function") {
            frameCall = video.requestVideoFrameCallback((_now, frame) => {
                frameCall = 0;
                tell(Number(frame.mediaTime));
            });
        }
        frameWait = window.setTimeout(() => tell(video.currentTime), FRAME_WAIT_MS);
    };

    /** @param {{forceTranscodeConsent?: boolean, forceTranscodeResolution?: string}} consent */
    const mount = async (consent) => {
        const source = previewSource(play);
        const answer = await requestJson(source.mediainfo, {signal: abort.signal});
        if (destroyed || abort.signal.aborted) {
            return;
        }
        const info = answer.ok ? answer.data?.data ?? null : null;
        // The video's place is black in either theme, so the question and the player's own messages
        // in it take the dark theme's colors, as in Edit Subtitles.
        host.dataset.theme = "dark";
        const playback = await decideVideoPlayback(host, abort, info, {
            ...consent,
            onConvertOnce: (resolution) => {
                abort.abort();
                abort = new AbortController();
                void mount({forceTranscodeConsent: true, forceTranscodeResolution: resolution});
            },
        });
        if (playback.outcome !== "play" || destroyed || abort.signal.aborted) {
            return;
        }
        host.replaceChildren();
        // A library file replaced since the dialog opened plays as the one that took its place.
        const fileId = source.staged ? null : Number(info?.media_file_id ?? source.fileId);
        const fileBase = source.staged ? source.fileBase : `/ui/files/${fileId}`;
        kind = playback.canDirectPlay ? "direct" : (playback.videoCodecParam === "" ? "copy" : "encode");
        player = mountVideoPlayer(host, {
            mediaFileId: fileId,
            fileBase,
            serveUrl: source.staged ? source.serve : `${fileBase}/serve`,
            canDirectPlay: playback.canDirectPlay,
            videoCodecParam: playback.videoCodecParam,
            audioIndex: playback.audioIndex,
            startSeconds: wanted,
            subtitles: [],
            autoplay: false,
        });
        const video = player.video;
        // The player puts the video where the preview opens by itself, which is no seek of the person's.
        asked = wanted;
        video.addEventListener("play", () => {
            stopFrameRead();
        });
        // The playhead stops where the picture stopped, which the last time update while it played is short of.
        video.addEventListener("pause", () => {
            events.onTime(video.currentTime);
        });
        // A seek the person makes on the player's own seek bar moves the playhead there. One the dialog
        // asked for leaves the playhead where the dialog put it, which a stream that copies the video can
        // show a keyframe away from.
        video.addEventListener("seeked", () => {
            if (asked === null) {
                events.onTime(video.currentTime);
            }
            asked = null;
            readShownFrame();
        });
        video.addEventListener("loadeddata", readShownFrame, {once: true});
        player.onTimeUpdate((seconds) => {
            if (player?.isPlaying()) {
                events.onTime(seconds);
            }
        });
    };
    void mount({});

    return {
        /** @param {number} seconds */
        seek(seconds) {
            wanted = Math.max(0, seconds);
            if (player) {
                asked = wanted;
                player.seek(wanted);
            }
        },
        /** Ends the preview's stream and takes the player away. It runs once. */
        destroy() {
            if (destroyed) {
                return;
            }
            stopFrameRead();
            destroyed = true;
            abort.abort();
            player?.destroy();
            player = null;
            host.replaceChildren();
        },
    };
}

/**
 * The line under the preview that names the keyframe the preview shows, when that frame is more than
 * `farSeconds` from the playhead, or "" when it is close enough or the browser plays the file
 * directly, which shows every frame.
 *
 * @param {number} playhead
 * @param {number|null} shown
 * @param {StreamKind|null} kind
 * @param {number[]} keyframes the keyframes read near the mark, which name the frame shown when one is there
 * @param {(seconds: number) => string} at the dialog's own time format
 * @param {number} farSeconds
 * @returns {string}
 */
export function keyframeNoteText(playhead, shown, kind, keyframes, at, farSeconds) {
    if (shown === null || kind === null || kind === "direct" || Math.abs(shown - playhead) <= farSeconds) {
        return "";
    }
    // The browser names a frame by its own clock, a few thousandths from the time the keyframes
    // are read at, so the keyframe nearest it within a frame names it.
    const nearest = keyframes.reduce((best, time) => (Math.abs(time - shown) < Math.abs(best - shown) ? time : best), Number.POSITIVE_INFINITY);
    const keyframe = Math.abs(nearest - shown) <= 0.05 ? nearest : shown;
    const gap = Math.abs(keyframe - playhead).toFixed(1);
    return `The preview shows the keyframe at ${at(keyframe)}, ${gap} s ${keyframe > playhead ? "after" : "before"} the playhead.`;
}
