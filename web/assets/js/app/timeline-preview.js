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
 * The dialog counts its times from the start of the video stream, as the split does, while the
 * browser counts from the start of the file, which is the earliest start of any of its tracks. In a
 * file whose video starts after its sound, such as an MP4 whose video starts 21 milliseconds late,
 * the same time would show the frame before the part's first, so the preview adds how far after the
 * file's start the video starts, which the keyframes' answer gives, to every time it is sent to and
 * takes it off every time it hands back. A browser shows the frame whose time span holds the time it
 * is sent to, while the split starts a part on the first frame at or after its cut, counting a frame
 * that starts half a thousandth before the cut as at it. So the preview is sent one frame less 0.55
 * thousandths of a second past the time, which lies in that first frame wherever the time falls
 * within a frame, by the length of a frame the keyframes' answer gives too. In such an MP4 cut at
 * 1:00.22 the preview showed frame 1505 by the video's start alone, and the part starts on frame
 * 1506, at 1:00.24.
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
    /** The browser's time the dialog last sent the preview to, where a seek the player ends again is the dialog's too. */
    let sent = /** @type {number|null} */ (null);
    /** How far after the start of the file its video starts, in seconds. */
    let videoStart = 0;
    /** Whether the person moved the preview since the dialog last sent it somewhere. */
    let moved = false;
    /** The length of one frame, in seconds, or 0 while it is not known. */
    let frameSeconds = 0;

    /**
     * @param {number} seconds a time of the dialog's, from the start of the video
     * @returns {number} the browser's time inside the first frame at or after it
     */
    const toPlayer = (seconds) => Math.max(0, Math.round((seconds + videoStart + (frameSeconds > 0 ? frameSeconds - 0.00055 : 0)) * 1e6) / 1e6);
    /** @param {number} seconds a time of the browser's @returns {number} the dialog's time of it, to the microsecond */
    const fromPlayer = (seconds) => Math.round((seconds - videoStart) * 1e6) / 1e6;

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
            events.onShown(fromPlayer(seconds), kind);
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
        sent = toPlayer(wanted);
        player = mountVideoPlayer(host, {
            mediaFileId: fileId,
            fileBase,
            serveUrl: source.staged ? source.serve : `${fileBase}/serve`,
            canDirectPlay: playback.canDirectPlay,
            videoCodecParam: playback.videoCodecParam,
            audioIndex: playback.audioIndex,
            startSeconds: sent,
            subtitles: [],
            autoplay: false,
        });
        const video = player.video;
        // The player puts the video where the preview opens by itself, which is no seek of the person's.
        asked = wanted;
        video.addEventListener("play", () => {
            moved = true;
            stopFrameRead();
        });
        // The playhead stops where the picture stopped, which the last time update while it played is short of.
        video.addEventListener("pause", () => {
            events.onTime(fromPlayer(video.currentTime));
        });
        // A seek the person makes on the player's own seek bar moves the playhead there. One the dialog
        // asked for leaves the playhead where the dialog put it, which a stream that copies the video can
        // show a keyframe away from.
        video.addEventListener("seeked", () => {
            // The player can end one seek twice, as it puts the video where it opens, so a seek that
            // ends where the dialog last sent it is the dialog's too.
            if (asked === null && (sent === null || Math.abs(video.currentTime - sent) > 0.002)) {
                moved = true;
                events.onTime(fromPlayer(video.currentTime));
            }
            asked = null;
            readShownFrame();
        });
        video.addEventListener("loadeddata", readShownFrame, {once: true});
        player.onTimeUpdate((seconds) => {
            if (player?.isPlaying()) {
                events.onTime(fromPlayer(seconds));
            }
        });
    };
    void mount({});

    return {
        /** @param {number} seconds */
        seek(seconds) {
            wanted = Math.max(0, seconds);
            moved = false;
            if (player) {
                asked = wanted;
                sent = toPlayer(wanted);
                player.seek(sent);
            }
        },
        /**
         * Sets how far after the start of the file its video starts and the length of one of its
         * frames, and puts the preview where the dialog wants it by them. A preview the person moved
         * in the meantime stays on its picture, and the dialog is told its time again.
         * @param {number} seconds
         * @param {number} frame
         */
        setVideoStart(seconds, frame) {
            const start = Number.isFinite(seconds) ? Math.max(0, seconds) : 0;
            const length = Number.isFinite(frame) && frame > 0 ? frame : 0;
            if (start === videoStart && length === frameSeconds) {
                return;
            }
            videoStart = start;
            frameSeconds = length;
            if (player && moved) {
                events.onTime(fromPlayer(player.video.currentTime));
                return;
            }
            if (player) {
                asked = wanted;
                sent = toPlayer(wanted);
                player.seek(sent);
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
