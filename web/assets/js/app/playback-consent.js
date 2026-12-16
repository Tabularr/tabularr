import {escapeHtml} from "app/core";
import {createComboBox} from "app/combobox";
import {postForm} from "app/csrf";
import {graphicsAccelerationNote} from "app/graphics-acceleration";
import {iconHtml} from "app/icons";

/**
 * How a video plays in this browser: directly, as an HLS stream, or converted by the server,
 * and the consent a conversion needs.
 *
 * A file the browser cannot decode, or whose container cannot be streamed without encoding its
 * video, is converted by the server, and that conversion is asked for rather than assumed, because it spends a full-rate encode per viewer. `ui.player_video
 * _transcode` and `ui.player_transcode_resolution` carry the standing answer.
 * {@link decideVideoPlayback} is what a player's caller runs before it mounts.
 */

/**
 * Returns the name to call a file's video codec in a sentence a person reads.
 *
 * mediainfo's own spelling is not what a browser's settings screen calls it, and this string
 * lands in both the conversion prompt and the playback note.
 *
 * @param {string|null} videoCodec the `video_codec` mediainfo reported
 * @returns {string}
 */
function friendlyVideoCodecLabel(videoCodec) {
    const fmt = String(videoCodec || "").toUpperCase();
    if (fmt.includes("HEVC") || fmt.includes("H.265")) {
        return "H.265 (HEVC)";
    }
    if (fmt.includes("AV1")) {
        return "AV1";
    }
    if (fmt.includes("VP9")) {
        return "VP9";
    }

    return videoCodec || "this";
}

/**
 * The resolution caps the conversion prompt offers, in the order it offers them.
 *
 * The values are what `ui.player_transcode_resolution` stores and what an HLS URL carries as
 * `vres`. They are not turned into an ffmpeg mode here. `HlsVideoMode` does that on the side
 * that runs the encoder, so the mapping from a label to a height exists once.
 */
const TRANSCODE_RESOLUTIONS = [
    {value: "source", label: "Source Resolution"},
    {value: "1080p", label: "Up to 1080p"},
    {value: "720p", label: "Up to 720p"},
    {value: "480p", label: "Up to 480p"},
];

/**
 * Returns the install's answer to whether the server may reencode video this browser cannot
 * decode, which the layout publishes from `ui.player_video_transcode`.
 *
 * An unrecognized value reads as ask, which is the rule `VideoTranscodePrompt` applies on the
 * server. It is restated here only because this side may be reading a stale bootstrap object,
 * and never as a second source for the default.
 *
 * @returns {"ask"|"always"|"never"}
 */
function videoTranscodePreference() {
    const mode = String(window.mediaUiBootstrap?.player?.videoTranscode || "");

    return mode === "always" || mode === "never" ? mode : "ask";
}

/**
 * Returns the install's cap on how large a converted picture may be, from
 * `ui.player_transcode_resolution`.
 *
 * An unrecognized value means the picture is not shrunk, because a wrong guess here would
 * degrade every conversion with nothing on screen to say why.
 *
 * @returns {string}
 */
function transcodeResolutionPreference() {
    const value = String(window.mediaUiBootstrap?.player?.transcodeResolution || "");

    return TRANSCODE_RESOLUTIONS.some((option) => option.value === value) ? value : "source";
}

/**
 * Returns the `vcodec` and `vres` pair that asks the server to reencode this file's video,
 * ready to append to every URL that scopes an HLS session.
 *
 * The server keys the session directory on both, so the two travel together everywhere or
 * the segments a playlist asks for land in a different directory than the playlist came
 * from. `source` sends no `vres`, so a full-size conversion's URLs are unchanged.
 *
 * @param {string} resolution
 * @returns {string}
 */
function transcodeUrlParams(resolution) {
    return "&vcodec=h264" + (resolution !== "source" ? "&vres=" + encodeURIComponent(resolution) : "");
}

/**
 * Persists the answers, so the prompt stops appearing.
 *
 * The in-page bootstrap object is updated first and synchronously, because the next preview
 * can open before the request lands and asking again after the remember box was checked reads
 * as the box not working.
 *
 * A failed write is silent. The answer has already been honored for this playback, and an
 * error toast about a preference would interrupt the film that just started.
 *
 * @param {"always"|"never"} mode
 * @param {string} resolution
 */
function rememberVideoTranscodePreference(mode, resolution) {
    if (window.mediaUiBootstrap && typeof window.mediaUiBootstrap === "object") {
        window.mediaUiBootstrap.player = window.mediaUiBootstrap.player || {};
        window.mediaUiBootstrap.player.videoTranscode = mode;
        window.mediaUiBootstrap.player.transcodeResolution = resolution;
    }

    postForm("/ui/player/video-transcode", {mode, resolution}).catch(() => {
    });
}

/**
 * Asks whether the server may convert a video this browser cannot decode, and at what size,
 * and resolves with the answer.
 *
 * The two facts on either side of the dialog are not the same fact. That the browser cannot
 * decode the file is discovered by the client and is not negotiable. That it should therefore
 * be reencoded spends a full-rate H.264 encode on the server, once per viewer, for as long as
 * the file plays, which on a NAS is the whole machine. Someone who opened a preview to check
 * a filename can say no, someone whose real problem is a browser setting is told so through
 * graphicsAccelerationNote before paying server CPU for it, and someone who wants the
 * conversion says how large, because a live conversion at source resolution is where a small
 * machine loses the race with playback and the viewer sees a stall rather than a resolution.
 *
 * `always` and `never` answer without rendering anything, because someone who checked remember
 * asked not to be interrupted again, in either direction.
 *
 * @param {HTMLElement} body the preview modal body, whose content the prompt replaces
 * @param {AbortController} sessionAbort aborted when the modal closes
 * @param {string} codecLabel the readable codec name, from friendlyVideoCodecLabel()
 * @param {boolean} [fromContainer] whether the AVI file asks for the conversion rather than the
 *   browser, which has a decoder for the video
 * @returns {Promise<{decision: "granted"|"declined", resolution: string}>}
 */
function requestVideoTranscodeConsent(body, sessionAbort, codecLabel, fromContainer = false) {
    const storedResolution = transcodeResolutionPreference();
    const preference = videoTranscodePreference();
    if (preference !== "ask") {
        return Promise.resolve({
            decision: preference === "always" ? "granted" : "declined", resolution: storedResolution,
        });
    }

    const accelNote = fromContainer ? "" : graphicsAccelerationNote();
    const title = fromContainer
        ? "A browser cannot play this video from an AVI file"
        : `This browser cannot play ${codecLabel} video`;
    const conversion = fromContainer ? "convert the video" : "convert the video to H.264";
    body.innerHTML = `
        <div class="preview-consent">
            <div class="preview-consent-icon">${iconHtml("status-warning")}</div>
            <h2 class="preview-consent-title">${escapeHtml(title)}</h2>
            <p class="preview-consent-text">The server can ${conversion} while you watch, and it will
                play. That conversion is a live video encode running on the server for as long as playback lasts,
                once for every person watching, so it can put the machine under real load.</p>
            ${accelNote !== "" ? `<p class="preview-consent-text preview-consent-hint">${iconHtml("status-info")} ${escapeHtml(accelNote)}</p>` : ""}
            <div class="preview-consent-quality">
                <span class="preview-consent-quality-label">Convert At</span>
                <div class="preview-consent-quality-combo"></div>
            </div>
            <p class="preview-consent-text preview-consent-fineprint">A smaller picture is much cheaper to encode.
                Files already smaller than the limit are left alone.</p>
            <label class="preview-consent-remember">
                <input type="checkbox" class="preview-consent-remember-input">
                <span>Remember My Answer and Stop Asking</span>
            </label>
            <div class="preview-consent-actions">
                <button type="button" class="btn btn--ghost preview-consent-decline">Do Not Convert</button>
                <button type="button" class="btn btn--primary preview-consent-accept">Convert and Play</button>
            </div>
        </div>`;

    const qualityHost = /** @type {HTMLElement|null} */ (body.querySelector(".preview-consent-quality-combo"));
    const qualityCombo = qualityHost
        ? createComboBox({
            container: qualityHost,
            options: TRANSCODE_RESOLUTIONS.map((option) => ({value: option.value, label: option.label})),
            selectedValue: storedResolution,
            className: "preview-consent-quality-combobox",
        })
        : null;

    const accept = /** @type {HTMLButtonElement|null} */ (body.querySelector(".preview-consent-accept"));
    const decline = /** @type {HTMLButtonElement|null} */ (body.querySelector(".preview-consent-decline"));
    const remember = /** @type {HTMLInputElement|null} */ (body.querySelector(".preview-consent-remember-input"));
    accept?.focus();

    return /** @type {Promise<{decision: "granted"|"declined", resolution: string}>} */ (new Promise((resolve) => {
        const chosenResolution = () => {
            const value = String(qualityCombo?.getValue() || storedResolution);

            return TRANSCODE_RESOLUTIONS.some((option) => option.value === value) ? value : storedResolution;
        };

        /** @param {"granted"|"declined"} answer */
        const settle = (answer) => {
            const resolution = chosenResolution();
            if (remember?.checked) {
                rememberVideoTranscodePreference(answer === "granted" ? "always" : "never", resolution);
            }
            resolve({decision: answer, resolution});
        };

        accept?.addEventListener("click", () => settle("granted"), {once: true});
        decline?.addEventListener("click", () => settle("declined"), {once: true});
        // Closing the modal resolves the promise rather than leaving it pending, and the
        // caller rechecks the abort signal and returns without touching the DOM.
        sessionAbort.signal.addEventListener(
            "abort", () => resolve({decision: "declined", resolution: storedResolution}), {once: true},
        );
    }));
}

/**
 * Renders what the modal shows once the conversion has been declined, including a decline
 * made long ago by setting `ui.player_video_transcode` to "never".
 *
 * It is not a dead end. The setting is about the default rather than about this file, so an
 * install that answered never can still watch the one clip that needs it, and the offer stays
 * here as a one-off that stores nothing.
 *
 * @param {HTMLElement} body
 * @param {string} codecLabel
 * @param {() => void} onConvert reopens this preview with the conversion authorized
 * @param {boolean} [fromContainer] as requestVideoTranscodeConsent() reads it
 */
function renderTranscodeDeclinedPanel(body, codecLabel, onConvert, fromContainer = false) {
    const accelNote = fromContainer ? "" : graphicsAccelerationNote();
    const title = fromContainer ? "Not converting this video" : `Not converting ${codecLabel} video`;
    const reason = fromContainer
        ? "A browser cannot play it from an AVI file, so nothing will appear in the player."
        : "This browser has no decoder for it, so nothing will appear in the player.";
    body.innerHTML = `
        <div class="preview-consent">
            <div class="preview-consent-icon">${iconHtml("status-info")}</div>
            <h2 class="preview-consent-title">${escapeHtml(title)}</h2>
            <p class="preview-consent-text">${reason}</p>
            ${accelNote !== "" ? `<p class="preview-consent-text preview-consent-hint">${iconHtml("status-info")} ${escapeHtml(accelNote)}</p>` : ""}
            <div class="preview-consent-actions">
                <button type="button" class="btn btn--primary preview-consent-accept">Convert and Play This Once</button>
            </div>
        </div>`;

    body.querySelector(".preview-consent-accept")?.addEventListener("click", () => onConvert(), {once: true});
}

/**
 * The types to ask `canPlayType()` about for a container, any one of which opens it.
 *
 * QuickTime is the format MP4 extends, so a browser that opens MP4 opens a QuickTime file of
 * the same streams. Chrome and Edge 157 answer "" for `video/quicktime` and play an H.264 MOV
 * from the serve URL all the same, so asking about QuickTime alone would send it to HLS.
 *
 * @param {string} containerMime
 * @returns {string[]}
 */
function containerQuestions(containerMime) {
    return containerMime === "video/quicktime" ? [containerMime, "video/mp4"] : [containerMime];
}

/**
 * @typedef {Object} PlaybackDecision
 * @property {"play"|"declined"|"closed"} outcome `declined` when the conversion was refused,
 *   with the declined panel drawn in the host, and `closed` when the host went away first
 * @property {boolean} videoPlayable whether this browser decodes the file's video stream
 * @property {boolean} containerNeedsEncode whether the file's container cannot be streamed
 *   without encoding the video, as an AVI file with B-frames cannot
 * @property {boolean} containerPlayable whether this browser opens the file's container directly
 * @property {string} codecLabel the video codec's readable name
 * @property {string} videoCodecParam "" or the conversion parameters every HLS URL carries
 * @property {boolean} canDirectPlay whether the file plays from its serve URL without HLS
 * @property {number} audioIndex the audio stream marked default, or the first one
 */

/**
 * Decides how a video plays, and asks for consent to convert it when the browser cannot
 * decode it and the install has not answered for good.
 *
 * The prompt and, on a refusal, the declined panel are drawn in `host`. The panel's button
 * calls `onConvertOnce` with the size the prompt was left on, and the caller reopens the
 * player with `forceTranscodeConsent`.
 *
 * @param {HTMLElement} host
 * @param {AbortController} sessionAbort aborted when the host closes
 * @param {*} info the `data` of `/ui/files/{id}/mediainfo`, or null when it failed
 * @param {{forceDirectPlay?: boolean, forceTranscodeConsent?: boolean, forceTranscodeResolution?: string, onConvertOnce?: (resolution: string) => void}} [options]
 * @returns {Promise<PlaybackDecision>}
 */
async function decideVideoPlayback(host, sessionAbort, info, options = {}) {
    const audioTracks = info?.audio_tracks ?? [];
    const needsTranscode = info?.needs_transcode ?? false;
    const forceDirectPlay = options.forceDirectPlay ?? false;

    // Whether this browser, on this machine, can decode the file's video stream.
    //
    // The server names the codec as an RFC 6381 type in video_mime, which
    // MediaFormatClassifier::browserVideoMimeType builds, and the browser answers, because
    // only the browser knows. The same x265 file plays on a desktop with a GPU and fails
    // inside a VM running the identical build, because HEVC decoding is a hardware
    // capability there. A null video_mime means the server has no opinion, for an unknown
    // or exotic codec, and the file is assumed playable. Being wrong that way costs what it
    // cost before this existed, and being wrong the other way spends a video encode on
    // every file that already plays.
    const videoMime = info?.video_mime ?? null;
    const videoPlayable = !videoMime
        || typeof MediaSource === "undefined"
        || MediaSource.isTypeSupported(videoMime);
    // Whether this browser opens the file's container from the serve URL. A decodable codec
    // can sit in a container the element refuses, such as Matroska in Safari, which then
    // shows a silent black frame that reports itself as playing. HLS repackages the streams
    // into a container every browser opens, so a refusal here only rules out direct play.
    // A null container_mime is no opinion, as with video_mime.
    const containerMime = info?.container_mime ?? null;
    const containerPlayable = !containerMime
        || typeof document === "undefined"
        || containerQuestions(containerMime).some((type) => document.createElement("video").canPlayType(type) !== "");
    // Whether the server can copy this video into a stream at all, which VideoCopyCheck reads
    // from the file. It matters only where the file does not play from its serve URL.
    const containerNeedsEncode = info?.needs_video_encode === true;
    // A file whose clock starts far from 0 plays from its serve URL on that clock, so its time bar
    // and its subtitles would not count from 0. The stream counts from 0, as for any other file.
    const startsFarFromZero = info?.starts_far_from_zero === true;
    const playsDirectly = forceDirectPlay || (!needsTranscode && audioTracks.length <= 1 && videoPlayable && containerPlayable && !startsFarFromZero);
    const codecLabel = friendlyVideoCodecLabel(info?.video_codec ?? null);
    // The size the conversion is capped at, which is the install's setting unless the
    // convert-once button carries the size its own dialog was left on.
    let resolution = options.forceTranscodeResolution ?? transcodeResolutionPreference();
    const defaultAudio = audioTracks.findIndex((/** @type {*} */ t) => t.is_default);
    const decision = /** @type {PlaybackDecision} */ ({
        outcome: "play",
        videoPlayable,
        containerNeedsEncode,
        containerPlayable,
        codecLabel,
        videoCodecParam: "",
        canDirectPlay: false,
        audioIndex: defaultAudio >= 0 ? Number(audioTracks[defaultAudio].index) || 0 : 0,
    });

    // Knowing the conversion is needed is not permission to run it. `&vcodec=h264` puts a
    // full-rate H.264 encode on the server for the length of the file, once per viewer, so
    // the question is asked unless it has already been answered for good. Forced direct
    // play, which is a trashed copy with no HLS endpoints behind it, has no conversion to
    // consent to.
    const fromContainer = videoPlayable && containerNeedsEncode;
    if ((!videoPlayable || containerNeedsEncode) && !playsDirectly && options.forceTranscodeConsent !== true) {
        const answer = await requestVideoTranscodeConsent(host, sessionAbort, codecLabel, fromContainer);
        if (sessionAbort.signal.aborted || !document.body.contains(host)) {
            return {...decision, outcome: "closed"};
        }
        resolution = answer.resolution;
        if (answer.decision !== "granted") {
            renderTranscodeDeclinedPanel(host, codecLabel, () => options.onConvertOnce?.(answer.resolution), fromContainer);
            return {...decision, outcome: "declined"};
        }
    }

    // A browser that cannot decode the video cannot decode it from the raw file either, so
    // direct play is not an option and the transcode is the only way the file plays.
    return {
        ...decision,
        videoCodecParam: videoPlayable && !containerNeedsEncode ? "" : transcodeUrlParams(resolution),
        canDirectPlay: playsDirectly,
    };
}

export {
    decideVideoPlayback,
    friendlyVideoCodecLabel,
    renderTranscodeDeclinedPanel,
    requestVideoTranscodeConsent,
    transcodeResolutionPreference,
    transcodeUrlParams,
    videoTranscodePreference,
};
