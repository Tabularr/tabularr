import {previewTrackLabel} from "app/track-label";
import {requestJson} from "app/json-request";
import {format} from "app/byte-formatter";
import {registerActions} from "app/actions";
import {createAudioPlayer} from "app/audio-player";
import {convertAudioInto} from "app/audio-conversion";
import {badgeHtml} from "app/badge";
import {getPathFromRow, openSubtitleManager} from "app/context-menus";
import {copyText} from "app/clipboard";
import {escapeHtml, isolate} from "app/core";
import {openOnThisMachine} from "app/desktop-open";
import {emptyLineHtml, loadingStateHtml} from "app/empty-state";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {launchUserApp} from "app/desktop-shell";
import {resolveOpenAction, missingAppNote} from "app/opening-rules";
import {iconClasses, iconHtml} from "app/icons";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {setActionsStatus} from "app/task-picker";
import {toast} from "app/toast";
import {createComboBox} from "app/combobox";
import {countNoun} from "app/count-formatter";
import {ensurePlayerRuntime} from "app/player-runtime";
import {mountVideoPlayer, playbackTokenParam} from "app/player-mount";
import {videoIn} from "app/player-window";
import {graphicsAccelerationNote} from "app/graphics-acceleration";
import {decideVideoPlayback} from "app/playback-consent";
import {appState} from "app/state";
import {gridRowElement} from "app/grid-row-element";
import {onMediaGrid} from "app/media-grid";

/**
 * The preview modals for an image, a video, text, a CLI report, a diff and a subtitle file.
 *
 * `openPreviewModal` dispatches on the file's extension, and `isPreviewableExtension` answers
 * from the same tables, so a new extension is offered everywhere at once. The video player
 * is app/player-mount, how a file plays and the conversion prompt are app/playback-consent,
 * and this module adds the chrome: the audio and subtitle selectors, the playback notes and
 * the PGS rendering mode.
 */


// --- Local cookie helpers ---
/** @param {string} name */
function getCookie(name) {
    const encodedName = encodeURIComponent(name) + "=";
    const parts = String(document.cookie || "").split(";");
    for (let i = 0; i < parts.length; i += 1) {
        const item = parts[i].trim();
        if (item.startsWith(encodedName)) {
            return decodeURIComponent(item.slice(encodedName.length));
        }
    }
    return "";
}

/** @param {string} name @param {string} value @param {number} maxAgeSeconds */
function setCookie(name, value, maxAgeSeconds) {
    document.cookie = `${encodeURIComponent(name)}=${encodeURIComponent(value)}; path=/; max-age=${maxAgeSeconds}; samesite=lax`;
}

// --- Module-level state ---
/**
 * Whether the preview renders `ext` as `family`, from the lists the page carries from
 * App\Web\Presenters\PreviewableMedia, which reads the video containers from
 * App\MediaProcessing\Formats\VideoContainers. The page is the one source, so the preview never
 * offers a file the server would not.
 *
 * @param {"image"|"video"|"audio"|"text"} family
 * @param {string} ext
 * @returns {boolean}
 */
function rendersAs(family, ext) {
    const list = appState.previewFormats?.[family];
    return Array.isArray(list) && list.includes(ext);
}

/**
 * Says whether {@link openPreviewModal} renders this extension rather than falling through
 * to the download.
 *
 * The page's lists are the dispatch table, so this answers from them rather than from
 * a copy at the call site. A hand-written copy goes stale: one that listed no audio extension
 * left a right-clicked MP3 with no Open row while a double-click on the same row played it.
 *
 * The normalization matches openPreviewModal()'s, so a caller passing ".MP3" gets the answer
 * the dispatcher would give it.
 *
 * @param {string} fileExtension
 * @returns {boolean}
 */
function isPreviewableExtension(fileExtension) {
    const ext = String(fileExtension || "").toLowerCase().replace(/^\./, "");

    return rendersAs("image", ext)
        || rendersAs("video", ext)
        || rendersAs("audio", ext)
        || rendersAs("text", ext);
}

/**
 * Shrinks the preview dialog around the audio player.
 *
 * The default viewer geometry is 92vw up to 1200 px. An audio player has a fixed natural width,
 * and a dialog stretched past it reads as a card floating inside a second, larger box, so audio
 * takes the shell's medium size, 640 px.
 */
const AUDIO_DIALOG_CLASS = "modal-size--md";

/**
 * Lets the video player's window take the size its picture fits the browser window at, which
 * {@link fitViewerToPicture} sets, in place of the viewer's 1200 px.
 */
const VIDEO_DIALOG_CLASS = "preview-modal-dialog--video";
const BITMAP_SUBTITLE_MODE_STORAGE_KEY = "mediaUi.bitmapSubtitleMode";
const BITMAP_SUBTITLE_MODE_JS = "js";
const BITMAP_SUBTITLE_MODE_BURN_PREVIEW = "burn_preview";
const BITMAP_SUBTITLE_MODE_BURN_FULL = "burn_full";

/** @type {AbortController | null} */
let activePreviewSessionAbort = null;
/** @type {ReturnType<typeof mountVideoPlayer> | null} */
let activePreviewPlayer = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let previewEscapeLayer = null;
/** What stops the video player's window following the browser window, while a video is open. */
let stopViewerFit = () => {};
/** @type {import("app/escape-layers").EscapeLayer|null} */
let cliViewerEscapeLayer = null;

// --- CLI Viewer constants ---
const CLI_VIEWER_COOKIE = "cli_viewer_prefs";
const CLI_VIEWER_COOKIE_MAX_AGE = 60 * 60 * 24 * 365;

// --- The size of the video player's window ---
// The window takes the largest size at which the whole picture, at the file's own shape, fits the
// browser window beside the window's header and the track bar, so the picture fills the player with no
// black band beside or below it but the film's own letterbox. It follows the browser window when it is
// resized and the picture when its shape becomes known, and leaves a player in full screen to the
// browser.
/** The share of the browser window the player's window may take, as every viewer's 92vw and 92vh. */
const ROOM = 0.92;

/** The shape a picture is drawn at before the file says its own, which most videos have. */
const DEFAULT_ASPECT = 16 / 9;

/**
 * The size of the picture in a browser window of this size, with this much of the player's window
 * around the picture, at the picture's shape.
 *
 * @param {{windowWidth: number, windowHeight: number, chromeWidth: number, chromeHeight: number, aspect: number}} at
 * @returns {{width: number, height: number}}
 */
function pictureSize({windowWidth, windowHeight, chromeWidth, chromeHeight, aspect}) {
    const shape = Number.isFinite(aspect) && aspect > 0 ? aspect : DEFAULT_ASPECT;
    const widest = Math.max(0, windowWidth * ROOM - chromeWidth);
    const tallest = Math.max(0, windowHeight * ROOM - chromeHeight);
    const largest = Math.floor(Math.min(widest, tallest * shape));
    const height = Math.floor(largest / shape);

    // The width follows the whole pixels of the height, so no column of the player is left beside the picture.
    return {width: Math.min(largest, Math.round(height * shape)), height};
}

/**
 * Keeps the player's window `dialog` sized to the picture of the video player in `body`, and gives
 * back what stops it, which the preview calls when it closes.
 *
 * The window's width and the picture's height are set as `--viewer-width` and
 * `--viewer-picture-height` on the window, which the video viewer's rules read. What the window holds
 * around the picture, its header, the track bar, and its borders, is measured each time, so a bar
 * that wraps is counted.
 *
 * @param {HTMLElement} dialog the `.modal-content` of the preview
 * @param {HTMLElement} body the preview's body, which holds the player
 * @returns {() => void}
 */
function fitViewerToPicture(dialog, body) {
    const view = dialog.ownerDocument.defaultView;
    if (view === null) {
        return () => {};
    }
    /** @returns {HTMLVideoElement | null} */
    const video = () => videoIn(body);

    const fit = () => {
        const host = /** @type {HTMLElement | null} */ (body.querySelector(".preview-shaka-host"));
        const player = video();
        if (host === null || dialog.ownerDocument.fullscreenElement) {
            return;
        }
        const aspect = player !== null && player.videoWidth > 0 && player.videoHeight > 0
            ? player.videoWidth / player.videoHeight
            : DEFAULT_ASPECT;
        // Twice, because a track bar that wraps at the first width is taller at the second. What the
        // body cannot hold counts too, because the window stops growing at its largest size and its
        // body then scrolls the rest, which its own height leaves out.
        for (let pass = 0; pass < 2; pass++) {
            const size = pictureSize({
                windowWidth: view.innerWidth,
                windowHeight: view.innerHeight,
                chromeWidth: dialog.offsetWidth - host.clientWidth,
                chromeHeight: dialog.offsetHeight + Math.max(0, body.scrollHeight - body.clientHeight) - host.offsetHeight,
                aspect,
            });
            dialog.style.setProperty("--viewer-width", (size.width + dialog.offsetWidth - host.clientWidth) + "px");
            dialog.style.setProperty("--viewer-picture-height", size.height + "px");
        }
    };

    const stops = new AbortController();
    view.addEventListener("resize", fit, {signal: stops.signal});
    // The picture's shape is known once the video reads its first frame, and a stream that changes
    // its picture fires resize on the video.
    const watched = new Set();
    /** @returns {boolean} whether the video is one not watched before */
    const watch = () => {
        const player = video();
        if (player === null || watched.has(player)) {
            return false;
        }
        watched.add(player);
        player.addEventListener("loadedmetadata", fit, {signal: stops.signal});
        player.addEventListener("resize", fit, {signal: stops.signal});

        return true;
    };
    // The player may put a new video element in place, as a converted stream does. A cue drawn
    // over the picture changes nothing of its size.
    const observer = new MutationObserver(() => {
        if (watch()) {
            fit();
        }
    });
    observer.observe(body, {childList: true, subtree: true});
    stops.signal.addEventListener("abort", () => observer.disconnect());
    watch();
    fit();

    return () => stops.abort();
}

// --- Preview functions ---
/**
 * Removes an existing preview modal from the DOM and restores the body's scroll.
 *
 * A playing video is stopped first, so the server stream is aborted rather than dropped
 * mid-transfer, which avoids the broken-pipe errors that stall the worker pool.
 */
function closePreviewModal() {
    // Abort any preview bootstrapping that is still in async setup.
    if (activePreviewSessionAbort) {
        try {
            activePreviewSessionAbort.abort();
        } catch {
        }
        activePreviewSessionAbort = null;
    }

    previewEscapeLayer?.release();
    previewEscapeLayer = null;
    stopViewerFit();
    stopViewerFit = () => {};

    // Destroying the player stops its stream and its HLS sessions, rather than dropping them
    // mid-transfer.
    if (activePreviewPlayer) {
        activePreviewPlayer.destroy();
        activePreviewPlayer = null;
    }

    const overlay = document.getElementById("preview-modal-overlay");
    if (overlay) {
        overlay.querySelectorAll("audio").forEach((a) => {
            try {
                // The audio preview player parks its handle here. destroy() aborts a waveform
                // download in flight and stops the animation loop, neither of which a bare
                // pause() would.
                if (a._audioPlayer) {
                    a._audioPlayer.destroy();
                    a._audioPlayer = null;
                }
                a.pause();
                a.removeAttribute("src");
                a.querySelectorAll("source").forEach((s) => s.removeAttribute("src"));
                a.load();
            } catch { /* ignore */
            }
        });
        overlay.remove();
    }
    document.body.classList.remove("preview-modal-open");
}

function getBitmapSubtitleModePreference() {
    const modes = [BITMAP_SUBTITLE_MODE_JS, BITMAP_SUBTITLE_MODE_BURN_PREVIEW, BITMAP_SUBTITLE_MODE_BURN_FULL];
    // The install's starting point, from the Video Player settings, for a browser that has
    // never chosen. Hardcoding one renderer means every browser the library is opened from
    // has to be told again by hand on a machine that cannot run it.
    const fallback = String(window.mediaUiBootstrap?.player?.bitmapSubtitleMode || "");
    try {
        const val = String(window.localStorage?.getItem(BITMAP_SUBTITLE_MODE_STORAGE_KEY) || "").trim();
        if (modes.includes(val)) {
            return val;
        }
    } catch {
    }
    return modes.includes(fallback) ? fallback : BITMAP_SUBTITLE_MODE_JS;
}

/** @param {string} mode */
function setBitmapSubtitleModePreference(mode) {
    try {
        window.localStorage?.setItem(BITMAP_SUBTITLE_MODE_STORAGE_KEY, mode);
    } catch {
    }
}

/**
 * Creates the shared modal overlay shell.
 *
 * `dialogClass` is how a preview asks for different dialog geometry while keeping the header
 * and the close behavior every other modal has. The default is the video-sized viewer, and
 * audio passes the shell's medium size, which shrinks the dialog to its player.
 *
 * @param {string} title  the header label
 * @param {string} [dialogClass]  an extra class on `.modal-content`
 * @param {string} [tooltip]  the whole title of a dialog that can be narrower than it, as a player's can
 * @returns {{ overlay: HTMLElement, body: HTMLElement }}
 */
function buildPreviewShell(title, dialogClass = "", tooltip = "") {
    const dialogClasses = ["modal-content", "modal-content--viewer", "preview-modal-dialog"];
    if (dialogClass !== "") {
        dialogClasses.push(dialogClass);
    }

    closePreviewModal(); // Remove any previous modal first
    const opener = focusedOpener();

    const overlay = document.createElement("div");
    overlay.id = "preview-modal-overlay";
    overlay.className = "modal-backdrop modal-backdrop--viewer preview-modal-overlay";
    overlay.setAttribute("data-modal-dismiss", "closePreviewModal");
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");

    overlay.innerHTML = `
        <div class="${escapeHtml(dialogClasses.join(" "))}">
            <div class="modal-header modal-header--sm preview-modal-header">
                ${modalTitleHtml(title, {extra: "modal-title--sm preview-modal-title", tooltip})}
                ${modalHelpHtml("file-preview")}
                ${modalCloseHtml({label: "Close preview", extra: "preview-modal-close"})}
            </div>
            <div class="modal-body modal-body--viewer preview-modal-body"></div>
        </div>`;

    const closeBtn = /** @type {HTMLElement} */ (overlay.querySelector(".preview-modal-close"));
    closeBtn.addEventListener("click", closePreviewModal);

    document.body.appendChild(overlay);
    document.body.classList.add("preview-modal-open");
    // Escape closes the preview alone, so the detail panel behind it keeps its row.
    previewEscapeLayer = pushLayer({element: overlay, dismiss: closePreviewModal, returnFocus: opener});

    const body = /** @type {HTMLElement} */ (overlay.querySelector(".preview-modal-body"));
    return {overlay, body};
}

/** @param {number} mediaFileId @param {string} filename */
function openImagePreviewModal(mediaFileId, filename) {
    const {body} = buildPreviewShell(filename);
    const url = "/ui/files/" + mediaFileId + "/serve";
    body.innerHTML = `
        <div class="preview-image-wrap">
            <img class="preview-image" src="${escapeHtml(url)}" alt="${escapeHtml(filename)}" draggable="false">
        </div>`;

    // Zoom on the scroll wheel.
    const wrap = /** @type {HTMLElement} */ (body.querySelector(".preview-image-wrap"));
    const img = /** @type {HTMLElement} */ (body.querySelector(".preview-image"));
    let scale = 1;
    wrap.addEventListener("wheel", (/** @type {WheelEvent} */ e) => {
        e.preventDefault();
        const delta = e.deltaY < 0 ? 0.15 : -0.15;
        scale = Math.max(0.1, Math.min(10, scale + delta));
        /** @type {HTMLElement} */ (img).style.transform = `scale(${scale})`;
    }, {passive: false});
}

/**
 * The container a bitmap track is streamed in, and the file name the browser renderer reads it
 * by, because libbitsub picks its reader by the name. FFmpeg's sup muxer takes only PGS. libbitsub
 * reads DVB only from MPEG PES packets, so a DVB track comes as those under a `.dvb` name, and
 * VobSub and every other bitmap codec come as Matroska, which libbitsub reads as VobSub when the
 * name ends in `.mks`.
 *
 * @param {string} format the track's MediaInfo format, in capitals
 * @returns {{format: "sup"|"pes"|"mks", fileName: string}}
 */
function bitmapStreamFor(format) {
    if (format === "PGS") {
        return {format: "sup", fileName: "track.sup"};
    }
    if (format.startsWith("DVB")) {
        return {format: "pes", fileName: "track.dvb"};
    }
    return {format: "mks", fileName: "track.mks"};
}

/**
 * Opens the video player modal.
 *
 * It reads mediainfo for the duration and for an audio codec the browser cannot decode,
 * fetches the subtitle files beside the video, plays the file from its serve route or
 * converted over HLS, and starts shaka with the audio track selector, the subtitle tracks
 * and the right duration.
 *
 * `fileBase` is the route every address of the file starts with: `/ui/files/{id}` for a
 * library file and a trashed version, `/ui/trash-copies/{id}` for a trash copy, and
 * `/ui/staged/{id}/outputs/{index}` for a staged output. The embedded subtitles and the
 * conversion go through it, so a file with no library row of its own plays as a library
 * file plays.
 */
/** @param {number | null} mediaFileId @param {string} filename @param {string} ext @param {{mediainfoUrl?: string, subtitlesUrl?: string|null, serveUrl?: string, fileBase?: string, forceTranscodeConsent?: boolean, forceTranscodeResolution?: string, startSeconds?: number}|null} [urlConfig] */
async function openVideoPreviewModal(mediaFileId, filename, ext, urlConfig = null) {
    let _fileBase = urlConfig?.fileBase ?? "/ui/files/" + mediaFileId;
    const _mediainfoUrl = urlConfig?.mediainfoUrl ?? _fileBase + "/mediainfo";
    // An explicit null means the file has no subtitle files to ask for, as a trashed version
    // has none, so only a missing key falls back to the library route.
    const _subtitlesUrl = urlConfig !== null && urlConfig !== undefined && "subtitlesUrl" in urlConfig
        ? urlConfig.subtitlesUrl
        : _fileBase + "/subtitles";
    let _serveUrl = urlConfig?.serveUrl ?? _fileBase + "/serve";
    // Where playback starts, in seconds. Staged Files uses it for a part's last 30 seconds.
    const _startSeconds = Math.max(0, Number(urlConfig?.startSeconds ?? 0) || 0);

    const {overlay, body} = buildPreviewShell(filename, VIDEO_DIALOG_CLASS, filename);
    stopViewerFit = fitViewerToPicture(/** @type {HTMLElement} */ (overlay.querySelector(".preview-modal-dialog")), body);
    body.innerHTML = loadingStateHtml("Loading player…", {fill: true});

    // shaka and JASSUB are fetched on first open rather than on every page load, so this is
    // where they arrive. Every later preview awaits the same resolved promise, and the
    // placeholder above covers the wait.
    try {
        await ensurePlayerRuntime();
    } catch {
        body.innerHTML = `<div class="preview-video-warn">${iconHtml("status-warning")} The video player could not be loaded. Check your connection and try again.</div>`;
        return;
    }

    if (!document.body.contains(body)) {
        return;
    }

    // The abort controller, aborted when the modal closes, so a retry loop and an operation
    // in flight exit rather than holding the page.
    const sessionAbort = new AbortController();
    activePreviewSessionAbort = sessionAbort;

    const [mediainfoData, subsData] = await Promise.all([
        requestJson(_mediainfoUrl).then((result) => (result.ok ? result.data : null)),
        _subtitlesUrl ? requestJson(_subtitlesUrl).then((result) => (result.ok ? result.data : null)) : Promise.resolve(null)]);

    if (sessionAbort.signal.aborted || !document.body.contains(body)) {
        return;
    }

    if (!urlConfig?.fileBase && mediainfoData?.data?.media_file_id) {
        // A file replaced since the page listed it plays as the one that took its place.
        _fileBase = "/ui/files/" + mediainfoData.data.media_file_id;
        _serveUrl = _fileBase + "/serve";
    }
    const audioTracks = mediainfoData?.data?.audio_tracks ?? [];
    const embeddedSubs = mediainfoData?.data?.text_tracks ?? [];
    const externalSubs = subsData?.data?.subtitles ?? [];
    const hasMediaInfo = mediainfoData?.data !== null;

    const allSubtitleTracks = [
        ...embeddedSubs
            .map((/** @type {*} */ t) => {
                const fmt = (t.format || "").toUpperCase();
                const isAssFmt = fmt === "ASS" || fmt === "SSA";
                const baseSrc = _fileBase + "/embedded-subtitle?track=" + t.index + playbackTokenParam();
                const bitmapStream = (t.is_bitmap ?? false) ? bitmapStreamFor(fmt) : null;
                return {
                    label: t.label,
                    title: t.title || "",
                    language_name: t.language_name || "",
                    format: fmt,
                    display_format: t.display_format || fmt,
                    forced: t.forced ?? false,
                    trackIndex: Number.isFinite(Number(t.index)) ? Number(t.index) : null,
                    src: baseSrc,
                    rawSrc: isAssFmt ? baseSrc + "&format=ass" : null,
                    rawBitmapSrc: bitmapStream ? baseSrc + "&format=" + bitmapStream.format : null,
                    bitmapFileName: bitmapStream?.fileName ?? null,
                    srclang: t.language || "und",
                    is_default: t.is_default ?? false,
                    is_bitmap: t.is_bitmap ?? false,
                };
            }), ...externalSubs.map((/** @type {*} */ s) => {
            const fmt = (s.ext || "").toUpperCase();
            const isAssFmt = fmt === "ASS" || fmt === "SSA";
            // Strip the trailing format PHP appended, so it can be replaced with the external
            // form.
            const strippedLabel = fmt
                ? (s.label || "").replace(new RegExp("\\s*\\[" + fmt + "\\]\\s*$", "i"), "").trimEnd()
                : (s.label || "");
            // A library subtitle file is addressed by its own row, and a staged one by the
            // addresses the staged list gives, because it has no row.
            return {
                label: strippedLabel,
                format: fmt,
                isExternal: true,
                trackIndex: null,
                src: s.vtt_url ?? "/ui/files/" + s.media_file_id + "/subtitle-vtt",
                rawSrc: isAssFmt ? (s.raw_url ?? "/ui/files/" + s.media_file_id + "/serve") : null,
                rawBitmapSrc: null,
                bitmapFileName: null,
                srclang: s.label.match(/\(([a-z]{2,3})\)/i)?.[1] ?? "und",
                is_bitmap: false,
            };
        })];

    // How the file plays: directly, over HLS, or converted to H.264 with the viewer's consent.
    const playback = await decideVideoPlayback(body, sessionAbort, mediainfoData?.data ?? null, {
        forceTranscodeConsent: urlConfig?.forceTranscodeConsent === true,
        forceTranscodeResolution: urlConfig?.forceTranscodeResolution,
        onConvertOnce: (resolution) => {
            void openVideoPreviewModal(mediaFileId, filename, ext, {
                ...(urlConfig || {}),
                forceTranscodeConsent: true,
                forceTranscodeResolution: resolution,
            });
        },
    });
    if (playback.outcome === "closed") {
        return;
    }
    if (playback.outcome === "declined") {
        if (activePreviewSessionAbort === sessionAbort) {
            activePreviewSessionAbort = null;
        }
        return;
    }
    const videoPlayable = playback.videoPlayable;
    const videoCodecLabel = playback.codecLabel;
    const videoCodecParam = playback.videoCodecParam;
    const canDirectPlay = playback.canDirectPlay;
    const initialAudioIndex = playback.audioIndex;

    const audioSelectorHtml = hasMediaInfo
        ? `<div class="preview-audio-selector">
            <label class="preview-audio-label"><i class="${iconClasses("music")}" aria-hidden="true"></i> Audio:</label>
            ${audioTracks.length > 0
            ? "<div class=\"preview-audio-combo\"></div>"
            : `<span class="preview-audio-unknown">${mediainfoData?.data ? "None" : "Unknown"}</span>`
        }
           </div>`
        : "";

    const subtitleSelectorHtml = `<div class="preview-audio-selector">
        <label class="preview-audio-label">${iconHtml("track-text")} Subs:</label>
        <div class="preview-subtitle-combo"></div>
    </div>`;

    const hasBitmapSubtitleTracks = allSubtitleTracks.some((s) => s.is_bitmap);
    const bitmapMode = getBitmapSubtitleModePreference();
    const pgsWarningHtml = hasBitmapSubtitleTracks ? `<div class="preview-video-warn preview-pgs-mode-note" hidden>
        ${iconHtml("track-text")}
        <span class="preview-pgs-title">Bitmap Subtitles</span>
        <div class="preview-pgs-mode-combo"></div>
        ${badgeHtml("", {tone: "warning", extra: "preview-bitmap-runtime", attributes: {hidden: true}})}
        <span class="preview-bitmap-mode-note" hidden></span>
    </div>` : "";

    // The note says what is happening rather than what might. Without asking the browser
    // whether it can decode the video, which videoPlayable covers, this panel can only warn
    // that a codec may not play, which the reader cannot act on. There are two things worth
    // saying, and both are facts about this playback.
    // A container this browser refuses goes to HLS, so it needs no note. The acceleration note
    // is appended rather than substituted, because the encode is running and the panel says
    // so. What it adds is the way to stop needing it.
    const conversionReason = !videoPlayable
        ? `This browser cannot decode ${videoCodecLabel} video, so it is being converted to H.264 for playback.`
        : videoCodecParam !== "" && !canDirectPlay ? "A browser cannot play this video from an AVI file, so it is being converted for playback." : "";
    const videoNoteMsg = conversionReason === ""
        ? ""
        : `${conversionReason} That runs an encode on the server, so playback may take a few seconds to start.`
            + (!videoPlayable && graphicsAccelerationNote() !== "" ? ` ${graphicsAccelerationNote()}` : "");
    const hevcWarningHtml = videoNoteMsg !== ""
        ? `<div class="preview-video-warn preview-video-hevc-note" hidden>${iconHtml("status-warning")} ${escapeHtml(videoNoteMsg)}</div>`
        : "";

    const transcodedTracks = audioTracks.filter((/** @type {*} */ t) => t.needs_transcode);
    const hasAudioTranscode = transcodedTracks.length > 0;
    const audioTranscodeMsg = hasAudioTranscode
        ? (() => {
            const codecList = [...new Set(transcodedTracks.map((/** @type {*} */ t) => t.display_format || t.format).filter(Boolean))];
            const codecStr = codecList.length > 0 ? codecList.join(", ") : "incompatible codec";
            return `Audio is being transcoded to AAC for browser compatibility. Original ${countNoun(Math.max(1, codecList.length), "codec", "codecs")}: ${codecStr}.`;
        })()
        : "";
    const audioTranscodeWarningHtml = hasAudioTranscode
        ? `<div class="preview-video-warn preview-audio-transcode-note" hidden>${iconHtml("status-warning")} ${audioTranscodeMsg}</div>`
        : "";

    body.innerHTML = `${hevcWarningHtml}${audioTranscodeWarningHtml}${pgsWarningHtml}<div class="preview-selector-bar">${audioSelectorHtml}${subtitleSelectorHtml}</div>`;

    if (videoNoteMsg !== "") {
        const hevcPanel = body.querySelector(".preview-video-hevc-note");
        const header = body.closest(".preview-modal-dialog")?.querySelector(".preview-modal-header");
        const closeBtn = header?.querySelector(".preview-modal-close");
        if (header && closeBtn && hevcPanel) {
            const warnToggle = document.createElement("button");
            warnToggle.className = "preview-modal-warning-toggle hevc-toggle btn";
            warnToggle.type = "button";
            warnToggle.setAttribute("aria-label", "Show video playback note");
            warnToggle.setAttribute("aria-expanded", "false");
            warnToggle.innerHTML = iconHtml("status-warning");
            warnToggle.addEventListener("click", () => {
                const isHidden = hevcPanel.hasAttribute("hidden");
                hevcPanel.toggleAttribute("hidden", !isHidden);
                warnToggle.setAttribute("aria-expanded", isHidden ? "true" : "false");
                warnToggle.classList.toggle("is-open", isHidden);
            });
            header.insertBefore(warnToggle, closeBtn);
        }
    }

    if (hasAudioTranscode) {
        const audioTranscodePanel = body.querySelector(".preview-audio-transcode-note");
        const header = body.closest(".preview-modal-dialog")?.querySelector(".preview-modal-header");
        const closeBtn = header?.querySelector(".preview-modal-close");
        if (header && closeBtn && audioTranscodePanel) {
            const warnToggle = document.createElement("button");
            warnToggle.className = "preview-modal-warning-toggle audio-transcode-toggle btn";
            warnToggle.type = "button";
            warnToggle.setAttribute("aria-label", "Show audio transcode note");
            warnToggle.setAttribute("aria-expanded", "false");
            warnToggle.innerHTML = iconHtml("status-warning");
            warnToggle.addEventListener("click", () => {
                const isHidden = audioTranscodePanel.hasAttribute("hidden");
                audioTranscodePanel.toggleAttribute("hidden", !isHidden);
                warnToggle.setAttribute("aria-expanded", isHidden ? "true" : "false");
                warnToggle.classList.toggle("is-open", isHidden);
            });
            header.insertBefore(warnToggle, closeBtn);
        }
    }

    // Build the option arrays the comboboxes take.
    const audioOptions = audioTracks.map((/** @type {*} */ t) => ({
        value: String(t.index),
        label: previewTrackLabel(t, "audio"),
    }));
    const subtitleOptions = [
        {value: "-1", label: "None"},
        ...allSubtitleTracks.map((s, i) => {
            return {value: String(i), label: previewTrackLabel(s, "subtitle", i + 1)};
        }),
    ];
    const bitmapModeOptions = [
        {value: BITMAP_SUBTITLE_MODE_JS, label: "Browser Renderer"},
        {value: BITMAP_SUBTITLE_MODE_BURN_PREVIEW, label: "Burn in at 480p"},
        {value: BITMAP_SUBTITLE_MODE_BURN_FULL, label: "Burn in at Full Quality"},
    ];

    // The change handlers are wired later, once the player exists.
    /** @type {((value: string) => void) | null} */
    let onAudioChangeHandler = null;
    /** @type {((value: string) => void) | null} */
    let onSubtitleChangeHandler = null;
    /** @type {((value: string) => void) | null} */
    let onBitmapModeChangeHandler = null;

    // Build the comboboxes that replace the native <select> elements.
    if (hasMediaInfo && audioTracks.length > 0) {
        const container = /** @type {HTMLElement | null} */ (body.querySelector(".preview-audio-combo"));
        if (container) {
            createComboBox({
                container,
                options: audioOptions,
                selectedValue: String(initialAudioIndex),
                className: "preview-audio-combobox",
                onChange: (/** @type {string} */ value) => {
                    if (onAudioChangeHandler) {
                        onAudioChangeHandler(value);
                    }
                },
            });
        }
    }

    /** @type {ReturnType<typeof createComboBox> | null} */
    let subtitleCombo = null;
    {
        const container = /** @type {HTMLElement | null} */ (body.querySelector(".preview-subtitle-combo"));
        if (container) {
            subtitleCombo = createComboBox({
                container,
                options: subtitleOptions,
                selectedValue: "-1",
                className: "preview-subtitle-combobox",
                onChange: (/** @type {string} */ value) => {
                    if (onSubtitleChangeHandler) {
                        onSubtitleChangeHandler(value);
                    }
                },
            });
        }
    }

    /** @type {ReturnType<typeof createComboBox> | null} */
    let bitmapCombo = null;
    if (hasBitmapSubtitleTracks) {
        const container = /** @type {HTMLElement | null} */ (body.querySelector(".preview-pgs-mode-combo"));
        if (container) {
            bitmapCombo = createComboBox({
                container,
                options: bitmapModeOptions,
                selectedValue: bitmapMode,
                className: "preview-pgs-combobox",
                onChange: (/** @type {string} */ value) => {
                    if (onBitmapModeChangeHandler) {
                        onBitmapModeChangeHandler(value);
                    }
                },
            });
        }
    }

    const pgsModePanel = body.querySelector(".preview-pgs-mode-note");
    const bitmapRuntimeBadge = /** @type {HTMLElement | null} */ (body.querySelector(".preview-bitmap-runtime"));
    const bitmapModeNote = /** @type {HTMLElement | null} */ (body.querySelector(".preview-bitmap-mode-note"));
    /** @type {HTMLButtonElement | null} */
    let pgsWarnToggle = null;

    if (hasBitmapSubtitleTracks && pgsModePanel) {
        const header = body.closest(".preview-modal-dialog")?.querySelector(".preview-modal-header");
        const closeBtn = header?.querySelector(".preview-modal-close");
        if (header && closeBtn) {
            pgsWarnToggle = document.createElement("button");
            pgsWarnToggle.className = "preview-modal-warning-toggle pgs-toggle btn";
            pgsWarnToggle.type = "button";
            pgsWarnToggle.setAttribute("aria-label", "Show how bitmap subtitles are drawn");
            pgsWarnToggle.setAttribute("aria-expanded", "false");
            pgsWarnToggle.hidden = true;
            pgsWarnToggle.innerHTML = iconHtml("track-text");
            pgsWarnToggle.addEventListener("click", () => {
                const isHidden = pgsModePanel.hasAttribute("hidden");
                pgsModePanel.toggleAttribute("hidden", !isHidden);
                const toggle = /** @type {HTMLButtonElement} */ (pgsWarnToggle);
                toggle.setAttribute("aria-expanded", isHidden ? "true" : "false");
                toggle.classList.toggle("is-open", isHidden);
            });
            header.insertBefore(pgsWarnToggle, closeBtn);
        }
    }

    /** @param {string} status @param {string} [text] */
    const setBitmapRuntimeStatus = (status, text = "") => {
        if (!bitmapRuntimeBadge) {
            return;
        }
        bitmapRuntimeBadge.classList.remove("is-pending", "is-js", "is-burn-preview", "is-burn-full", "is-error");
        if (status === "off") {
            bitmapRuntimeBadge.hidden = true;
            bitmapRuntimeBadge.textContent = "";
            return;
        }
        bitmapRuntimeBadge.hidden = false;
        if (status === "pending") {
            bitmapRuntimeBadge.classList.add("is-pending");
        }
        if (status === "js") {
            bitmapRuntimeBadge.classList.add("is-js");
        }
        if (status === "burn-preview") {
            bitmapRuntimeBadge.classList.add("is-burn-preview");
        }
        if (status === "burn-full") {
            bitmapRuntimeBadge.classList.add("is-burn-full");
        }
        if (status === "error") {
            bitmapRuntimeBadge.classList.add("is-error");
        }
        bitmapRuntimeBadge.textContent = text;
    };

    const currentBitmapMode = () => {
        const mode = String(bitmapCombo?.getValue() || BITMAP_SUBTITLE_MODE_JS);
        if ([BITMAP_SUBTITLE_MODE_JS, BITMAP_SUBTITLE_MODE_BURN_PREVIEW, BITMAP_SUBTITLE_MODE_BURN_FULL].includes(mode)) {
            return mode;
        }
        return BITMAP_SUBTITLE_MODE_JS;
    };

    /**
     * The tracks the player shows for a subtitle selection: shaka for text, JASSUB for ASS,
     * and for a bitmap track the browser renderer or a server burn-in, as the PGS mode says.
     *
     * @param {string} selectedVal the subtitle selector's value
     * @returns {Array<import("app/player-mount").SubtitleSource>}
     */
    const subtitleSourcesFor = (selectedVal) => {
        const idx = Number(selectedVal);
        const selected = isFinite(idx) && idx >= 0 ? allSubtitleTracks[idx] : null;
        if (!selected) {
            return [];
        }
        if (selected.is_bitmap) {
            const mode = currentBitmapMode();
            if (mode === BITMAP_SUBTITLE_MODE_JS) {
                return [{kind: "bitmap", url: selected.rawBitmapSrc || "", fileName: selected.bitmapFileName || undefined}];
            }
            const trackIndex = Number(selected.trackIndex);
            return isFinite(trackIndex) && trackIndex >= 0
                ? [{kind: "burn", trackIndex, profile: mode === BITMAP_SUBTITLE_MODE_BURN_PREVIEW ? "preview" : "full"}]
                : [];
        }
        if (selected.format === "ASS" || selected.format === "SSA") {
            return selected.rawSrc ? [{kind: "ass", url: selected.rawSrc}] : [];
        }
        return [{kind: "text", url: selected.src, language: selected.srclang || "und", label: selected.label || ""}];
    };

    /** @type {ReturnType<typeof mountVideoPlayer> | null} */
    let player = null;

    const refreshBitmapModeUi = () => {
        if (!subtitleCombo || !bitmapCombo) {
            return;
        }
        const idx = Number(subtitleCombo.getValue());
        const selected = isFinite(idx) && idx >= 0 ? allSubtitleTracks[idx] : null;
        const isBitmap = Boolean(selected?.is_bitmap);
        bitmapCombo.setDisabled(!isBitmap);
        if (!isBitmap) {
            setBitmapRuntimeStatus("off");
            if (pgsWarnToggle) {
                pgsWarnToggle.hidden = true;
                pgsWarnToggle.classList.remove("is-open");
                pgsWarnToggle.setAttribute("aria-expanded", "false");
            }
            if (pgsModePanel) {
                pgsModePanel.setAttribute("hidden", "");
            }
        } else if (pgsWarnToggle) {
            pgsWarnToggle.hidden = false;
        }
        if (!bitmapModeNote) {
            return;
        }
        if (!isBitmap) {
            bitmapModeNote.hidden = true;
            bitmapModeNote.textContent = "";
            return;
        }
        const mode = currentBitmapMode();
        const hints = /** @type {Record<string, string>} */ ({
            [BITMAP_SUBTITLE_MODE_JS]: "This browser draws them, which costs the server nothing.",
            [BITMAP_SUBTITLE_MODE_BURN_PREVIEW]: "The server draws them into the video and converts it at up to 480p.",
            [BITMAP_SUBTITLE_MODE_BURN_FULL]: "The server draws them into the video and converts it at its full size.",
        });
        const state = player ? player.subtitleState() : {burnTrack: null, burnProfile: null, bitmapActive: false, bitmapError: ""};
        const activeError = state.bitmapError.trim();
        // The badge's error says this browser could not draw the track, so the hint that this
        // browser draws them would contradict it and stays hidden until a track draws.
        const browserFailed = mode === BITMAP_SUBTITLE_MODE_JS && !state.bitmapActive && activeError !== "";
        bitmapModeNote.hidden = browserFailed;
        bitmapModeNote.textContent = browserFailed ? "" : hints[mode] || "";

        if (mode === BITMAP_SUBTITLE_MODE_JS) {
            if (state.bitmapActive) {
                setBitmapRuntimeStatus("js", "Drawn by this browser");
            } else if (activeError !== "") {
                setBitmapRuntimeStatus("error", activeError);
            } else {
                setBitmapRuntimeStatus("pending", "This browser will draw them");
            }
            return;
        }

        const expectedProfile = mode === BITMAP_SUBTITLE_MODE_BURN_PREVIEW ? "preview" : "full";
        const selectedTrackIndex = Number(selected?.trackIndex);
        const hasActiveBurn = state.burnTrack !== null
            && isFinite(selectedTrackIndex)
            && state.burnTrack === selectedTrackIndex
            && state.burnProfile === expectedProfile;
        if (hasActiveBurn) {
            setBitmapRuntimeStatus(
                expectedProfile === "preview" ? "burn-preview" : "burn-full", expectedProfile === "preview" ? "Burned in at 480p" : "Burned in at full quality",
            );
        } else {
            setBitmapRuntimeStatus(
                "pending", expectedProfile === "preview" ? "Will burn in at 480p" : "Will burn in at full quality",
            );
        }
    };

    // The track marked default wins, as long as it is not a bitmap track, and otherwise the
    // first playable track does.
    const defaultSubtitleIndex = allSubtitleTracks.findIndex((s) => s.is_default && !s.is_bitmap);
    const firstPlayableIndex = allSubtitleTracks.findIndex((s) => !s.is_bitmap);
    const firstBitmapIndex = allSubtitleTracks.findIndex((s) => s.is_bitmap);
    const autoSubtitleIndex = defaultSubtitleIndex >= 0 ? defaultSubtitleIndex
        : (firstPlayableIndex >= 0 ? firstPlayableIndex : (firstBitmapIndex >= 0 ? firstBitmapIndex : -1));
    if (subtitleCombo && autoSubtitleIndex >= 0) {
        subtitleCombo.setValue(String(autoSubtitleIndex), true);
    }

    const mounted = mountVideoPlayer(body, {
        mediaFileId: mediainfoData?.data?.media_file_id ?? mediaFileId,
        fileBase: _fileBase,
        serveUrl: _serveUrl,
        canDirectPlay,
        videoCodecParam,
        audioIndex: initialAudioIndex,
        startSeconds: _startSeconds,
        subtitles: subtitleSourcesFor(subtitleCombo ? subtitleCombo.getValue() : "-1"),
    });
    player = mounted;
    activePreviewPlayer = mounted;
    if (activePreviewSessionAbort === sessionAbort) {
        activePreviewSessionAbort = null;
    }

    /** Shows the subtitle selection, then says in the PGS panel how it is drawn. */
    const showSelectedSubtitles = () => {
        void mounted.setSubtitles(subtitleSourcesFor(subtitleCombo ? subtitleCombo.getValue() : "-1"))
            .then(refreshBitmapModeUi);
    };
    onAudioChangeHandler = (value) => {
        void mounted.setAudio(Number(value)).then(refreshBitmapModeUi);
    };
    onSubtitleChangeHandler = () => showSelectedSubtitles();
    onBitmapModeChangeHandler = () => {
        setBitmapSubtitleModePreference(currentBitmapMode());
        refreshBitmapModeUi();
        showSelectedSubtitles();
    };

    refreshBitmapModeUi();
    void mounted.ready.then(refreshBitmapModeUi);
}

/** Maps a native videoEl.error.code to a message a person reads. Nothing in this file calls
 * it, and it is kept for its test coverage. */
/** @param {number} code */
function _videoErrorMessage(code) {
    const msgByCode = /** @type {Record<number, string>} */ ({
        1: "Playback was aborted before the file finished loading.", 2: "A network error interrupted video playback.", 3: "The file failed to decode in this browser.", 4: "This browser cannot play one or more codecs in this file.",
    });
    return msgByCode[code] || "This browser cannot play this file natively.";
}

/** Read saved CLI viewer preferences from cookie. */
function getCliViewerPrefs() {
    try {
        const raw = getCookie(CLI_VIEWER_COOKIE);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === "object") {
                return parsed;
            }
        }
    } catch { /* ignore */
    }
    return {};
}

/** Save CLI viewer preferences to cookie. */
/** @param {Object<string, *>} prefs */
function saveCliViewerPrefs(prefs) {
    try {
        setCookie(CLI_VIEWER_COOKIE, JSON.stringify(prefs), CLI_VIEWER_COOKIE_MAX_AGE);
    } catch { /* ignore */
    }
}

/**
 * Opens a modal viewer that runs a CLI tool (mediainfo/mkvmerge/ffprobe)
 * against the file and displays the output. Uses HTMX for body loading.
 *
 * @param {number} mediaFileId
 * @param {'mediainfo'|'mkvmerge'|'ffprobe'} tool
 * @param {string} filename
 */
/** @param {number} mediaFileId @param {'mediainfo'|'mkvmerge'|'ffprobe'} tool @param {string} filename */
function openCliViewerModal(mediaFileId, tool, filename) {
    closeCliViewerModal();
    const cliOpener = focusedOpener();

    const toolNames = {mediainfo: "MediaInfo", mkvmerge: "mkvmerge", ffprobe: "FFprobe"};
    const toolName = toolNames[tool] || tool;
    const prefs = getCliViewerPrefs();
    const savedFormat = prefs[tool + "_format"] || "text";
    const savedPretty = prefs[tool + "_pretty"] !== undefined ? prefs[tool + "_pretty"] : true;

    const overlay = document.createElement("div");
    overlay.id = "cli-viewer-overlay";
    overlay.className = "modal-backdrop modal-backdrop--viewer cli-viewer-overlay";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");

    const availableFormats = [["text", "Plain Text"], ["json", "JSON"]];

    const jsonPrettyChecked = savedPretty ? " checked" : "";

    overlay.innerHTML = `
        <div class="modal-content modal-content--viewer cli-viewer-dialog">
            <div class="modal-header modal-header--sm">
                ${modalTitleHtml(`${toolName}: ${isolate(filename)}`, {extra: "modal-title--sm cli-viewer-title"})}
                <div class="cli-viewer-header-right">
                    <div class="cli-viewer-format-select" id="cli-viewer-format"></div>
                    <label class="cli-viewer-pretty-label" id="cli-viewer-pretty-wrap" style="${savedFormat === "json" ? "" : "display:none"}">
                        <input type="checkbox" id="cli-viewer-pretty"${jsonPrettyChecked}> Pretty
                    </label>
                    <button class="cli-viewer-copy-btn btn" type="button" data-tooltip="Copy to clipboard" aria-label="Copy output to clipboard">
                        <i class="${iconClasses("copy-action")}" aria-hidden="true"></i>
                    </button>
                    ${modalHelpHtml("tool-output")}
                    ${modalCloseHtml({label: "Close viewer", extra: "cli-viewer-close"})}
                </div>
            </div>
            <div class="modal-body modal-body--viewer cli-viewer-body" id="cli-viewer-body">
                ${loadingStateHtml("Loading…", {extra: "cli-viewer-loading"})}
            </div>
        </div>`;

    document.body.appendChild(overlay);
    document.body.classList.add("cli-viewer-open");

    // Wire close
    const closeBtn = /** @type {HTMLElement} */ (overlay.querySelector(".cli-viewer-close"));
    closeBtn.addEventListener("click", closeCliViewerModal);
    // A click on the backdrop dismisses it. The mousedown is tracked, so a drag
    // from the content onto the backdrop does not close the viewer.
    let cliViewerMouseDownTarget = /** @type {EventTarget | null} */ (null);
    overlay.addEventListener("mousedown", (e) => {
        cliViewerMouseDownTarget = e.target;
    });
    overlay.addEventListener("click", (e) => {
        if (e.target === overlay && cliViewerMouseDownTarget === overlay) {
            closeCliViewerModal();
        }
    });

    // Escape closes the viewer alone and returns focus to what opened it.
    cliViewerEscapeLayer = pushLayer({element: overlay, dismiss: closeCliViewerModal, returnFocus: cliOpener});

    // Copy button
    const copyBtn = /** @type {HTMLElement} */ (overlay.querySelector(".cli-viewer-copy-btn"));
    copyBtn.addEventListener("click", () => {
        const pre = overlay.querySelector(".cli-viewer-pre");
        if (!pre) {
            return;
        }
        const text = pre.textContent || "";
        if (text === "") {
            setActionsStatus("Nothing to copy.", "error");
            return;
        }
        void copyText(text).then((copied) => {
            if (copied) {
                setActionsStatus("Copied to clipboard.", "success");
            } else {
                setActionsStatus("Clipboard copy failed.", "error");
            }
        });
    });

    // Save prefs on format/pretty change and reload body via HTMX
    const formatSelect = createComboBox({
        container: /** @type {HTMLElement} */ (overlay.querySelector(".cli-viewer-format-select")),
        options: availableFormats.map(([value, label]) => ({value, label})),
        selectedValue: savedFormat,
        className: "combobox--sm combobox--fit",
        ariaLabel: "Format",
        registryId: "cli-viewer-format",
    });
    const prettyCheck = /** @type {HTMLInputElement | null} */ (overlay.querySelector("#cli-viewer-pretty"));
    const prettyWrap = /** @type {HTMLElement} */ (overlay.querySelector("#cli-viewer-pretty-wrap"));

    const reloadBody = () => {
        const fmt = String(formatSelect.getValue());
        const prt = prettyCheck ? prettyCheck.checked : true;
        const url = "/partials/cli-viewer/" + mediaFileId
            + "?tool=" + encodeURIComponent(tool)
            + "&format=" + encodeURIComponent(fmt)
            + "&pretty=" + (prt ? "1" : "0");
        if (window.htmx) {
            window.htmx.ajax("GET", url, {target: "#cli-viewer-body", swap: "innerHTML"});
        }
    };

    const onFormatChange = () => {
        const fmt = String(formatSelect.getValue());
        prettyWrap.style.display = fmt === "json" ? "" : "none";
        /** @type {Record<string, *>} */ const p = {};
        p[tool + "_format"] = fmt;
        if (fmt === "json") {
            p[tool + "_pretty"] = /** @type {HTMLInputElement} */ (prettyCheck).checked;
        }
        saveCliViewerPrefs(Object.assign(getCliViewerPrefs(), p));
        reloadBody();
    };

    formatSelect.subscribe(onFormatChange);
    if (prettyCheck) {
        prettyCheck.addEventListener("change", () => {
            /** @type {Record<string, *>} */ const p = {};
            p[tool + "_format"] = String(formatSelect.getValue());
            p[tool + "_pretty"] = prettyCheck.checked;
            saveCliViewerPrefs(Object.assign(getCliViewerPrefs(), p));
            reloadBody();
        });
    }

    // Load body via HTMX
    if (window.htmx) {
        const bodyUrl = "/partials/cli-viewer/" + mediaFileId
            + "?tool=" + encodeURIComponent(tool)
            + "&format=" + encodeURIComponent(savedFormat)
            + "&pretty=" + (savedPretty ? "1" : "0");
        window.htmx.ajax("GET", bodyUrl, {target: "#cli-viewer-body", swap: "innerHTML"});
    }
}

/** Removes the CLI viewer modal from the DOM. */
function closeCliViewerModal() {
    cliViewerEscapeLayer?.release();
    cliViewerEscapeLayer = null;
    const overlay = document.getElementById("cli-viewer-overlay");
    if (overlay) {
        overlay.remove();
    }
    document.body.classList.remove("cli-viewer-open");
}

/**
 * Opens a new browser window showing the internal database XML for a media file.
 * The browser's native XML viewer handles collapsible tree structure, syntax
 * highlighting, and line numbers automatically.
 *
 * @param {number} mediaFileId
 * @param {string} _filename
 */
function openInternalXmlWindow(mediaFileId, _filename) {
    window.open("/partials/internal-xml/" + mediaFileId, "_blank");
}

/** @param {number} mediaFileId @param {string} filename @param {string} ext */
function openTextPreviewModal(mediaFileId, filename, ext) {
    const {body} = buildPreviewShell(filename);
    loadTextPreviewInto(body, "/ui/files/" + mediaFileId + "/serve", ext);
}

/**
 * Fetches a text-like file and renders it into an already-built preview body,
 * showing a loading state first and an error state on failure. Shared by
 * openTextPreviewModal and the text branch of openTrashPreviewModal.
 */
/** @param {HTMLElement} body @param {string} url @param {string} ext */
function loadTextPreviewInto(body, url, ext) {
    body.innerHTML = loadingStateHtml("Loading…", {extra: "preview-text-loading"});

    fetch(url, {
        credentials: "same-origin", headers: {"X-Requested-With": "XMLHttpRequest"},
    })
        .then((r) => r.ok ? r.text() : Promise.reject(new Error("Status " + r.status)))
        .then((text) => {
            let renderedHtml;
            let fontSectionOmitted = false;
            if (ext === "json") {
                try {
                    renderedHtml = escapeHtml(JSON.stringify(JSON.parse(text), null, 2));
                } catch {
                    renderedHtml = escapeHtml(text);
                }
            } else if (ext === "srt" || ext === "ass" || ext === "vtt") {
                if (ext === "ass") {
                    const result = omitAssFonts(text);
                    text = result.text;
                    fontSectionOmitted = result.fontSectionOmitted;
                }
                renderedHtml = renderSubtitleLines(text);
            } else {
                renderedHtml = escapeHtml(text);
            }
            const noteHtml = fontSectionOmitted
                ? '<div class="modal-code-note preview-text-note" role="note">Embedded fonts are hidden in this preview.</div>'
                : "";
            body.innerHTML = `${noteHtml}<pre class="modal-code-output preview-text-pre">${renderedHtml}</pre>`;
        })
        .catch((err) => {
            body.innerHTML = emptyLineHtml(`Failed to load file: ${String(err.message || err)}`, {icon: "error-alert", error: true, extra: "preview-text-error"});
        });
}

/**
 * Opens an audio player modal for a library audio file (mp3, flac, aac, ogg, wav, etc.).
 *
 * {@link openAudioPreview} says how it plays.
 */
/** @param {number} mediaFileId @param {string} filename @param {string} _ext */
async function openAudioPreviewModal(mediaFileId, filename, _ext) {
    const fileBase = "/ui/files/" + mediaFileId;
    await openAudioPreview({filename, serveUrl: fileBase + "/serve", mediainfoUrl: fileBase + "/mediainfo", fileBase});
}

/**
 * Opens the audio player for any audio file a preview plays: a library file, a trashed
 * version, a trash copy, or a staged output.
 *
 * It fetches MediaInfo for the codec and fidelity pills and any music tags, then mounts
 * app/audio-player's scrubbable player. A file the browser decodes plays from its serve
 * route, where seeking works because `Response::serveFile` answers a Range request.
 *
 * No browser decodes DTS, AC-3, or TrueHD, so a file in one of them plays converted to AAC
 * over HLS through `fileBase`, as the video player converts such a track, and a note above the
 * player says so. The converted player draws no waveform, because there is no file to decode
 * one from, and closing the preview ends the conversion.
 *
 * A file with more than one audio track offers the video player's Audio list above the player.
 * An `<audio>` element plays only a file's default track, so another track plays converted,
 * which the conversion's track index allows, and a change of track mounts the player again.
 *
 * @param {{filename: string, serveUrl: string, mediainfoUrl: string, fileBase: string}} file
 */
async function openAudioPreview({filename, serveUrl, mediainfoUrl, fileBase}) {
    const {body} = buildPreviewShell(filename, AUDIO_DIALOG_CLASS, filename);
    body.innerHTML = loadingStateHtml("Loading player…", {fill: true});

    // MediaInfo is best-effort, and the player renders without it.
    const resp = await requestJson(mediainfoUrl);
    const info = resp.ok ? (resp.data?.data ?? null) : null;

    if (!document.body.contains(body)) {
        return;
    }
    if (info?.media_file_id) {
        // A file replaced since the page listed it plays as the one that took its place.
        fileBase = "/ui/files/" + info.media_file_id;
        serveUrl = fileBase + "/serve";
    }

    /** @type {Array<{index: number, is_default?: boolean, needs_transcode?: boolean, format?: string, display_format?: string}>} */
    const audioTracks = info?.audio_tracks ?? [];
    const converts = (info?.needs_transcode ?? false) === true;
    const formats = [...new Set(audioTracks
        .filter((t) => t.needs_transcode)
        .map((t) => t.display_format || t.format)
        .filter(Boolean))];
    // Two formats read "DTS or Dolby Digital", and three take the serial comma before "or".
    const named = formats.length > 0 ? new Intl.ListFormat("en", {type: "disjunction"}).format(formats) : "this audio format";
    const noteText = converts
        ? `This browser cannot decode ${named}, so Tabularr converts the audio to AAC for playback, which may take a few seconds to start.`
        : "This browser plays only the first audio track of a file, so Tabularr converts this track to AAC for playback, which may take a few seconds to start.";
    const selectorHtml = audioTracks.length > 1
        ? `<div class="preview-selector-bar"><div class="preview-audio-selector">
            <label class="preview-audio-label"><i class="${iconClasses("music")}" aria-hidden="true"></i> Audio:</label>
            <div class="preview-audio-combo"></div>
           </div></div>`
        : "";

    body.innerHTML = `<div class="preview-audio-warn" data-conversion-note hidden></div>${selectorHtml}<div class="preview-audio-wrap"></div>`;
    const stage = /** @type {HTMLElement | null} */ (body.querySelector(".preview-audio-wrap"));
    const note = /** @type {HTMLElement | null} */ (body.querySelector("[data-conversion-note]"));
    if (!stage || !note) {
        return;
    }

    const playing = audioTracks.find((t) => t.is_default) ?? audioTracks[0] ?? null;
    /** @param {typeof playing} track */
    const mountTrack = (track) => {
        // The default track of a file the browser decodes plays from the serve route, where the
        // waveform is drawn. Any other track plays converted.
        const direct = !converts && track === playing;
        note.hidden = direct;
        note.innerHTML = direct ? "" : `${iconHtml("status-warning")} ${escapeHtml(noteText)}`;
        body.querySelectorAll(".preview-audio-warn[role=alert]").forEach((warn) => warn.remove());
        /** @type {*} */
        const previous = stage.querySelector("audio");
        previous?._audioPlayer?.destroy();
        stage.replaceChildren();
        mountAudioPlayer(stage, {
            src: direct ? serveUrl : null,
            waveform: direct,
            // A converted stream starts once it is loaded, which app/audio-conversion reports.
            autoplay: direct,
            filename,
            downloadUrl: serveUrl,
            durationSeconds: info?.duration_seconds ?? null,
            music: info?.music ?? null,
            pills: audioPreviewPills(info, track),
        }, direct ? null : {fileBase, audioIndex: Number(track?.index ?? 0) || 0});
    };
    mountTrack(playing);

    const combo = /** @type {HTMLElement | null} */ (body.querySelector(".preview-audio-combo"));
    if (combo) {
        createComboBox({
            container: combo,
            options: audioTracks.map((t) => ({value: String(t.index), label: previewTrackLabel(t, "audio")})),
            selectedValue: String(playing?.index ?? ""),
            className: "preview-audio-combobox",
            onChange: (/** @type {string} */ value) => {
                const chosen = audioTracks.find((t) => String(t.index) === value);
                if (chosen) {
                    mountTrack(chosen);
                }
            },
        });
    }
}

/**
 * The short fidelity summary above the waveform: codec, channel layout, sample
 * rate, bit depth, bitrate, file size, of the track that plays. Anything mediainfo did not
 * report is simply absent, because a preview invents no figure it does not have.
 *
 * @param {*} info
 * @param {*} [playing] The track that plays, the file's first when none is named.
 * @returns {string[]}
 */
function audioPreviewPills(info, playing = null) {
    if (!info) {
        return [];
    }

    const track = playing ?? (info.audio_tracks ?? [])[0] ?? null;
    const container = info.container ?? null;
    const pills = [];

    if (track?.display_format || track?.format) {
        pills.push(String(track.display_format || track.format));
    }
    if (track?.channels > 0) {
        pills.push(channelLayoutLabel(track.channels));
    }
    if (track?.sampling_rate > 0) {
        pills.push(`${Math.round(track.sampling_rate / 100) / 10} kHz`);
    }
    if (track?.bit_depth > 0) {
        pills.push(`${track.bit_depth}-bit`);
    }

    const bitRate = track?.bit_rate ?? container?.overall_bit_rate ?? 0;
    if (bitRate > 0) {
        const mode = track?.bit_rate_mode ? ` ${String(track.bit_rate_mode).toUpperCase()}` : "";
        pills.push(`${Math.round(bitRate / 1000)} kbps${mode}`);
    }
    if (container?.file_size > 0) {
        pills.push(format(container.file_size));
    }

    return pills;
}

/** @param {number} channels @returns {string} */
function channelLayoutLabel(channels) {
    if (channels === 1) {
        return "Mono";
    }
    if (channels === 2) {
        return "Stereo";
    }

    return `${channels}ch`;
}

/**
 * Mounts the player and parks the teardown handle on the &lt;audio&gt; element.
 * closePreviewModal already walks every `audio` in the overlay, so hanging the
 * instance there is what makes an abandoned waveform fetch and its rAF loop die
 * with the modal, which is the arrangement the video branch uses for shaka.
 *
 * Playback starts on its own. Opening a preview asks for the file to play, and the modal
 * exists for no other reason, so the click that opened it is the activation the autoplay
 * policy asks for and the pause button is there for silence. A caller may still pass
 * `autoplay: false`.
 *
 * With `conversion` the player gets no source of its own, and app/audio-conversion feeds its
 * element the converted stream. The handle parked on the element then ends the conversion
 * before it tears the player down, so closing the preview stops the server's encode.
 *
 * @param {HTMLElement} stage
 * @param {*} config
 * @param {{fileBase: string, audioIndex: number}|null} [conversion]
 */
function mountAudioPlayer(stage, config, conversion = null) {
    const player = createAudioPlayer({container: stage, autoplay: true, ...config});
    if (conversion === null) {
        player.media._audioPlayer = player;
        return;
    }
    const converted = convertAudioInto(player.media, conversion);
    player.media._audioPlayer = {
        destroy: () => {
            converted.destroy();
            player.destroy();
        },
    };
    void converted.ready.then((loaded) => {
        if (loaded) {
            const started = player.media.play();
            if (typeof started?.catch === "function") {
                started.catch(() => {
                    // A refused autoplay leaves the player paused with its transport live.
                });
            }
            return;
        }
        // A conversion the server refused says why above the player, which would otherwise
        // sit at 0:00 with nothing to explain it.
        if (converted.failure() !== "" && document.body.contains(stage)) {
            stage.insertAdjacentHTML("beforebegin", `<div class="preview-audio-warn" role="alert">${iconHtml("status-warning")} ${escapeHtml(converted.failure())}</div>`);
        }
    });
}

/**
 * Renders the "no preview available, here's a download link" fallback body.
 * Shared by openPreviewModal and openTrashPreviewModal for unknown extensions.
 */
/** @param {HTMLElement} body @param {string} ext @param {string} downloadUrl @param {string} downloadName */
function renderNoPreviewFallback(body, ext, downloadUrl, downloadName) {
    body.innerHTML = `
        <div class="preview-unknown">
            <i class="fa-solid fa-file fa-2x" aria-hidden="true"></i>
            <p>No preview available for <strong>${escapeHtml(ext || "this file type")}</strong>.</p>
            <a class="btn" href="${escapeHtml(downloadUrl)}" download="${escapeHtml(downloadName)}">
                <i class="${iconClasses("download")} button-icon" aria-hidden="true"></i>Download
            </a>
        </div>`;
}

/** Subtitle syntax coloring: a timecode amber, an index line muted, a separator dimmed. */
/** @param {string} text */
function renderSubtitleLines(text) {
    return text.split("\n").map((line) => {
        const esc = escapeHtml(line);
        // SRT/VTT timecode line: 00:00:00,000 --> 00:00:00,000
        if (/^\d{1,2}:\d{2}:\d{2}[,\.]\d{3}\s*-->\s*\d{1,2}:\d{2}:\d{2}[,\.]\d{3}/.test(line)) {
            return `<span class="sub-line-time">${esc}</span>`;
        }
        // SRT index line: lone integer
        if (/^\d+$/.test(line.trim())) {
            return `<span class="sub-line-index">${esc}</span>`;
        }
        // ASS header/style line
        if (/^(Title|ScriptType|PlayResX|PlayResY|Style:|Dialogue:)/i.test(line.trim())) {
            return `<span class="sub-line-meta">${esc}</span>`;
        }
        return esc;
    }).join("\n");
}

/** @param {string} text @returns {{text: string, fontSectionOmitted: boolean}} */
function omitAssFonts(text) {
    const visible = [];
    let inFonts = false;
    let fontSectionOmitted = false;
    for (const line of text.split(/\r?\n/)) {
        if (/^\s*\[[^\]\r\n]+\]\s*$/.test(line)) {
            inFonts = /^\s*\[Fonts\]\s*$/i.test(line);
            fontSectionOmitted ||= inFonts;
        }
        if (!inFonts) {
            visible.push(line);
        }
    }
    return {text: visible.join("\n"), fontSectionOmitted};
}

/**
 * The entry point, which dispatches to the modal type the file extension calls for. The
 * dblclick handler calls it.
 */
/** @param {number} mediaFileId @param {string} fileExtension @param {string} filename */
function openPreviewModal(mediaFileId, fileExtension, filename) {
    const ext = String(fileExtension || "").toLowerCase().replace(/^\./, "");
    const name = filename || ("File #" + mediaFileId);

    if (rendersAs("image", ext)) {
        openImagePreviewModal(mediaFileId, name);
    } else if (rendersAs("video", ext)) {
        void openVideoPreviewModal(mediaFileId, name, ext);
    } else if (rendersAs("audio", ext)) {
        void openAudioPreviewModal(mediaFileId, name, ext);
    } else if (rendersAs("text", ext)) {
        openTextPreviewModal(mediaFileId, name, ext);
    } else {
        openNoPreviewFallback(mediaFileId, ext, name);
    }
}

/**
 * The download-link fallback a type the preview modal does not recognize gets, and what a
 * Default Apps rule with no browser view resolves to.
 *
 * @param {number} mediaFileId @param {string} ext @param {string} name
 */
function openNoPreviewFallback(mediaFileId, ext, name) {
    const {body} = buildPreviewShell(name);
    renderNoPreviewFallback(body, ext, "/ui/files/" + mediaFileId + "/serve", name);
}

/**
 * Opens a preview modal for a copy a task run kept in the trash, such as an extracted
 * subtitle, a cleaned sidecar, or a file the run replaced, served via
 * /ui/trash-copies/{id}/serve with mediainfo from the matching /mediainfo route.
 *
 * It is addressed by its trash copy id, because the copy has no media_files row of its own.
 * Its embedded subtitles and its conversion go through /ui/trash-copies/{id} as a library
 * file's go through its row, so it plays as the Media page plays the same file.
 *
 * @param {number} copyId
 * @param {string} fileExtension
 * @param {string} displayName
 */
function openTrashPreviewModal(copyId, fileExtension, displayName) {
    const fileBase = `/ui/trash-copies/${Number(copyId)}`;
    openTrashedFilePreview(fileBase + "/serve", fileBase + "/mediainfo", fileExtension, displayName || "Trash copy", fileBase, null);
}

/**
 * Preview the trashed copy of a superseded version, addressed by its media_files.id
 * instead of by filename.
 *
 * Prefer this over openTrashPreviewModal wherever a row id is available: the server
 * resolves the file from the path it recorded when it trashed it, so the preview keeps
 * working after the trash directory setting is changed, and it can never open a
 * same-named file belonging to a different title. Its embedded subtitles and its conversion
 * go through the row's own routes, which resolve the row to the trashed copy on disk.
 */
/** @param {number} mediaFileId @param {string} fileExtension @param {string} displayName */
function openTrashedVersionPreviewModal(mediaFileId, fileExtension, displayName) {
    const fileBase = "/ui/files/" + Number(mediaFileId);
    openTrashedFilePreview(fileBase + "/trashed-serve", fileBase + "/trashed-mediainfo", fileExtension, displayName || ("File #" + mediaFileId), fileBase, Number(mediaFileId));
}

/**
 * The body the trash and staged preview entry points share. Everything below the
 * addresses is identical, so only the addressing differs.
 *
 * `fileBase` is where the file's embedded subtitles and conversion are found, so a trashed
 * MKV carrying E-AC-3, DTS or TrueHD audio, none of which a browser decodes, plays converted
 * with sound, as the Media page plays it. `mediaFileId` is the library row of a trashed
 * version, and null for a file that has none.
 */
/** @param {string} serveUrl @param {string} mediainfoUrl @param {string} fileExtension @param {string} name @param {string} fileBase @param {number | null} mediaFileId */
function openTrashedFilePreview(serveUrl, mediainfoUrl, fileExtension, name, fileBase, mediaFileId) {
    const ext = String(fileExtension || "").toLowerCase().replace(/^\./, "");

    if (rendersAs("video", ext)) {
        void openVideoPreviewModal(mediaFileId, name, ext, {mediainfoUrl, subtitlesUrl: null, serveUrl, fileBase});
    } else if (rendersAs("audio", ext)) {
        void openAudioPreview({filename: name, serveUrl, mediainfoUrl, fileBase});
    } else if (rendersAs("text", ext)) {
        const {body} = buildPreviewShell(name);
        loadTextPreviewInto(body, serveUrl, ext);
    } else {
        const {body} = buildPreviewShell(name);
        renderNoPreviewFallback(body, ext, serveUrl, name);
    }
}

/** Whether every canvas grid the page builds opens a file row on a double click. */
let gridPreviewInstalled = false;

/** Opens a file row on a double click in every canvas grid the page builds. Runs once. */
function initPreviewOnDblClick() {
    if (!gridPreviewInstalled) {
        gridPreviewInstalled = true;
        onMediaGrid(bindGridPreview);
    }
}

/**
 * Opens a file row of the canvas grid on a double click, from a copy of the row with its
 * cells. A double click on a link, a tag chip or a checkbox opens nothing. app/grid-folders
 * opens a folder row.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function bindGridPreview(grid) {
    grid.on("dblclick", (detail) => {
        if (appState.selectMode || detail.row.kind !== "file" || detail.act || detail.part === "checkbox") {
            return;
        }
        detail.preventDefault();
        openMediaRow(gridRowElement(grid, detail.row, {cells: true}));
    });
}

/**
 * Opens a file row as a double-click on it does, which the Open key runs too.
 *
 * What that does is the first Default Apps rule whose group still claims the extension:
 * {@link resolveOpenAction}. Default App, Ask Each Time, and one of this machine's own apps
 * run through the shell and need only the row's path; the two views need its media file id.
 *
 * @param {HTMLElement} row a `.media-row`
 * @returns {boolean} whether the row is a file that could be opened
 */
function openMediaRow(row) {
    if (row.dataset.deleted === "1") {
        setActionsStatus("The file is no longer in its folder, so it cannot be opened.", "error");
        return true;
    }

    // The extension comes from its column, else from the end of the file name.
    const extCell = row.querySelector('[data-column-key="file.file_extension"]');
    let ext = extCell ? extCell.textContent.trim().replace(/^\./, "") : "";
    if (!ext) {
        const nameCell = row.querySelector('[data-column-key="file.filename"]');
        const titleAttr = nameCell ? (nameCell.getAttribute("title") || nameCell.textContent.trim()) : "";
        const match = /\.([a-zA-Z0-9]+)$/.exec(titleAttr);
        ext = match ? match[1] : "";
    }

    const action = resolveOpenAction(ext);
    const note = missingAppNote(action);
    if (note !== "") {
        toast.info(note);
    }

    if (action.type === "default_app" || action.type === "ask" || action.type === "user_app") {
        const path = getPathFromRow(row);
        if (path === "") {
            return false;
        }
        if (action.type === "user_app") {
            void launchUserApp(action.name, path).then(undefined, (error) => {
                toast.error(String(error?.message ?? error));
            });
        } else {
            void openOnThisMachine(action.type === "ask" ? "desktop-open-with" : "desktop-open", path).then((done) => {
                if (!done.ok) {
                    toast.error(done.error);
                }
            });
        }
        return true;
    }

    const mediaFileId = row.dataset.rowId;
    if (!mediaFileId) {
        return false;
    }

    if (action.type === "view" && action.view === "subtitle_manager") {
        void openSubtitleManager([Number(mediaFileId)]);
        return true;
    }

    const nameCell = row.querySelector('[data-column-key="file.filename"] span, [data-column-key="file.filename"]');
    const filename = nameCell ? nameCell.textContent.trim() : ("File #" + mediaFileId);

    if (action.type === "none") {
        openNoPreviewFallback(Number(mediaFileId), ext, filename);
    } else {
        openPreviewModal(Number(mediaFileId), ext, filename);
    }
    return true;
}

/**
 * Plays a staged output from Staged Files, addressed by its row id and its index in that row
 * so the server serves only what the row names, from `startSeconds` when given.
 *
 * A staged output has no library row, so every address goes through
 * /ui/staged/{id}/outputs/{index}: its embedded subtitles, its conversion when the browser
 * cannot decode its audio or video, and the subtitle outputs the row holds beside it, which
 * the Subs menu offers. Accept and Reject end its conversions on the server.
 *
 * @param {number} stagedId
 * @param {number} index
 * @param {string} fileExtension
 * @param {string} name
 * @param {number} [startSeconds]
 */
function openStagedOutputPreview(stagedId, index, fileExtension, name, startSeconds = 0) {
    const base = "/ui/staged/" + Number(stagedId) + "/outputs/" + Number(index);
    const ext = String(fileExtension || "").toLowerCase().replace(/^\./, "");
    if (rendersAs("video", ext)) {
        void openVideoPreviewModal(null, name, ext, {
            mediainfoUrl: base + "/mediainfo", subtitlesUrl: base + "/subtitles", serveUrl: base + "/serve", fileBase: base, startSeconds,
        });
        return;
    }
    openTrashedFilePreview(base + "/serve", base + "/mediainfo", ext, name, base, null);
}

// The preview eyes on a file row, wherever one is drawn: the task monitor, the history
// timeline and the trash table all render the same three controls.
//
// Each stops the click reaching the row behind it, because a row that opens a detail panel
// on click would open one under the preview that just appeared.
export {previewTrackLabel};
export {fitViewerToPicture, pictureSize};

registerActions({
    "preview.open": (element, event) => {
        event.stopPropagation();
        openPreviewModal(Number(element.dataset.fileId || 0), String(element.dataset.ext || ""), String(element.dataset.label || ""));
    },
    // The copy the run moved to trash, addressed by the row it belongs to, which lets the
    // server transcode it.
    "preview.open-trashed-version": (element, event) => {
        event.stopPropagation();
        openTrashedVersionPreviewModal(Number(element.dataset.fileId || 0), String(element.dataset.ext || ""), String(element.dataset.label || ""));
    },
    // A trash companion addressed by its trash copy id. A missing id is 0, which the server
    // answers with a 404.
    "preview.open-trash": (element, event) => {
        event.stopPropagation();
        openTrashPreviewModal(Number(element.dataset.copyId || 0), String(element.dataset.ext || ""), String(element.dataset.label || ""));
    },
    // A subtitle track a run wrote into a video, read out of it as SRT text by the address the
    // row names, which is the video's while it waits in Staged Files and the library file's after.
    "preview.open-subtitle-track": (element, event) => {
        event.stopPropagation();
        const {body} = buildPreviewShell(String(element.dataset.label || ""));
        // Reading the track starts ffmpeg, so the address carries the page's token.
        // A track is read in its own format, SRT unless the run wrote ASS or WebVTT.
        loadTextPreviewInto(body, String(element.dataset.url || "") + playbackTokenParam(), String(element.dataset.format || "srt"));
    },
    // An output that waits in Staged Files, addressed by its staged row and its index there,
    // which the task monitor offers before Accept as Staged Files does.
    "preview.open-staged": (element, event) => {
        event.stopPropagation();
        openStagedOutputPreview(
            Number(element.dataset.stagedId || 0),
            Number(element.dataset.index || 0),
            String(element.dataset.ext || ""),
            String(element.dataset.label || ""),
            Number(element.dataset.offset || 0),
        );
    },
});

export {
    openStagedOutputPreview,
    _videoErrorMessage,
    audioPreviewPills,
    buildPreviewShell,
    closeCliViewerModal,
    closePreviewModal,
    getBitmapSubtitleModePreference,
    getCliViewerPrefs,
    getCookie,
    initPreviewOnDblClick,
    isPreviewableExtension,
    openAudioPreviewModal,
    openCliViewerModal,
    openImagePreviewModal,
    openInternalXmlWindow,
    openMediaRow,
    openPreviewModal,
    openTextPreviewModal,
    openTrashPreviewModal,
    openTrashedVersionPreviewModal,
    openVideoPreviewModal,
    renderSubtitleLines,
    saveCliViewerPrefs,
    setBitmapSubtitleModePreference,
    setCookie,
};
