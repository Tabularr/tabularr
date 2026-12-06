/**
 * The audio preview player: transport, a scrubbable waveform and the track header, mounted
 * in the preview modal for an audio file.
 *
 * Seeking needs `Accept-Ranges` on `/ui/files/{id}/serve`, which `Response::serveFile`
 * sends. No adaptive-streaming engine is loaded, because a progressive file behind a
 * range-capable URL is served by the media element alone.
 *
 * The waveform is an enhancement. Every control works before it arrives, and a file that is
 * too large, a codec the browser cannot decode and an absent Web Audio each leave the same
 * scrubber drawn as a plain progress track.
 *
 * The player draws no border and no card background, because it is mounted as the sole
 * content of the modal and the modal is the container.
 */

import {badgeClass} from "app/badge";
import {emptyLineClass} from "app/empty-state";
import {escapeHtml, setParts} from "app/core";
import {iconClasses, iconGlyph, iconHtml} from "app/icons";
import {readStoredVolume, storeVolume} from "app/player-volume";
import {setValueTitle} from "app/value-title";

/** Peak resolution held in memory. The canvas resamples it down to the bar count. */
const PEAK_BUCKETS = 2048;

/**
 * Sample rate the waveform is decoded at.
 *
 * decodeAudioData resamples to the decoding context's rate, so a low rate keeps a
 * full-album FLAC from decoding into half a gigabyte of Float32 to draw about 600 bars.
 * 8 kHz is inside every browser's OfflineAudioContext range.
 */
const WAVEFORM_SAMPLE_RATE = 8000;

/** Above this size the waveform is skipped, because the transfer is not worth it. */
const WAVEFORM_MAX_BYTES = 64 * 1024 * 1024;

const BAR_WIDTH_PX = 2;
const BAR_GAP_PX = 1;
const MIN_BAR_HEIGHT_PX = 2;
/** Ceiling on the gain that lifts a quiet master, so the envelope stays readable. */
const MAX_NORMALIZE_GAIN = 8;

const SEEK_STEP_SECONDS = 5;
const SEEK_STEP_LARGE_SECONDS = 30;
const SKIP_SECONDS = 10;
const PLAYBACK_RATES = [1, 1.25, 1.5, 2, 0.75];

/**
 * Formats a media time as `m:ss`, or `h:mm:ss` past an hour.
 *
 * A value that is not a usable number renders as a placeholder, because an audio element
 * reports a non-finite duration until its metadata lands.
 *
 * @param {number} seconds
 * @returns {string}
 */
export function formatClock(seconds) {
    if (typeof seconds !== "number" || !Number.isFinite(seconds) || seconds < 0) {
        return "--:--";
    }

    const total = Math.floor(seconds);
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
    }

    return `${minutes}:${String(secs).padStart(2, "0")}`;
}

/**
 * Reduces decoded PCM to a min and max envelope of `bucketCount` pairs, interleaved as
 * [min0, max0, min1, max1] and so on.
 *
 * Channels are averaged first, so a stereo file draws one shape rather than two.
 *
 * @param {Array<Float32Array>} channels
 * @param {number} bucketCount
 * @returns {Float32Array}
 */
export function computePeaks(channels, bucketCount) {
    const buckets = Math.max(0, Math.floor(bucketCount));
    const usable = Array.isArray(channels) ? channels.filter((c) => c && c.length > 0) : [];
    if (buckets === 0 || usable.length === 0) {
        return new Float32Array(0);
    }

    const sampleCount = usable[0].length;
    const out = new Float32Array(buckets * 2);
    const step = sampleCount / buckets;

    for (let bucket = 0; bucket < buckets; bucket += 1) {
        const start = Math.floor(bucket * step);
        const end = Math.min(sampleCount, Math.max(start + 1, Math.floor((bucket + 1) * step)));

        let min = 0;
        let max = 0;
        for (let i = start; i < end; i += 1) {
            let value = 0;
            for (let c = 0; c < usable.length; c += 1) {
                value += usable[c][i];
            }
            value /= usable.length;

            if (value < min) {
                min = value;
            }
            if (value > max) {
                max = value;
            }
        }

        out[bucket * 2] = min;
        out[bucket * 2 + 1] = max;
    }

    return out;
}

/**
 * Resamples an envelope down to the number of bars that fit.
 *
 * The extremes of every span it collapses are kept, because averaging flattens transients
 * at narrow widths.
 *
 * @param {Float32Array} peaks
 * @param {number} barCount
 * @returns {Float32Array}
 */
export function resamplePeaks(peaks, barCount) {
    const bars = Math.max(0, Math.floor(barCount));
    const sourceBuckets = Math.floor(peaks.length / 2);
    if (bars === 0 || sourceBuckets === 0) {
        return new Float32Array(0);
    }

    const out = new Float32Array(bars * 2);
    const step = sourceBuckets / bars;

    for (let bar = 0; bar < bars; bar += 1) {
        const start = Math.floor(bar * step);
        const end = Math.min(sourceBuckets, Math.max(start + 1, Math.floor((bar + 1) * step)));

        let min = 0;
        let max = 0;
        for (let i = start; i < end; i += 1) {
            if (peaks[i * 2] < min) {
                min = peaks[i * 2];
            }
            if (peaks[i * 2 + 1] > max) {
                max = peaks[i * 2 + 1];
            }
        }

        out[bar * 2] = min;
        out[bar * 2 + 1] = max;
    }

    return out;
}

/**
 * Returns a pointer's position along a box, clamped to 0..1.
 *
 * A drag that leaves the element sideways pins to the nearest end rather than seeking past
 * it.
 *
 * @param {{left: number, width: number}} rect
 * @param {number} clientX
 * @returns {number}
 */
export function ratioFromClientX(rect, clientX) {
    if (!rect || !(rect.width > 0)) {
        return 0;
    }

    return Math.min(1, Math.max(0, (clientX - rect.left) / rect.width));
}

/**
 * Builds the player and mounts it into `container`.
 *
 * A null `src` leaves the element without a source, for a caller that feeds it a stream
 * itself, as app/audio-conversion feeds it a converted one. Such a caller passes
 * `waveform: false`, because there is no file to draw a waveform from, and the waveform's box
 * becomes a thin time line that still seeks, rather than an empty box with a flat line.
 *
 * @param {{
 *   container: HTMLElement,
 *   src: string | null,
 *   filename: string,
 *   downloadUrl?: string | null,
 *   durationSeconds?: number | null,
 *   music?: Record<string, unknown> | null,
 *   pills?: string[],
 *   waveform?: boolean,
 *   autoplay?: boolean,
 * }} options
 * @returns {{root: HTMLElement, media: HTMLAudioElement, destroy: () => void}}
 */
export function createAudioPlayer(options) {
    const {
        container,
        src,
        filename,
        downloadUrl = null,
        durationSeconds = null,
        music = null,
        pills = [],
        waveform = true,
        autoplay = false,
    } = options;

    const root = document.createElement("div");
    root.className = "aplayer";

    const media = /** @type {HTMLAudioElement} */ (document.createElement("audio"));
    media.className = "aplayer-media";
    // Autoplay wants the bytes immediately. Without it, metadata is enough to draw the
    // scrubber and the rest waits for a press of play.
    media.preload = autoplay ? "auto" : "metadata";
    if (src !== null && src !== "") {
        media.src = src;
    }

    /** @type {number | null} */
    let frameHandle = null;
    /** @type {AbortController | null} */
    let waveformAbort = null;
    let destroyed = false;
    /** @type {Float32Array} */
    let peaks = new Float32Array(0);
    let rateIndex = 0;
    let scrubbing = false;

    root.appendChild(buildHeader(filename, music, pills));

    const wave = document.createElement("div");
    wave.className = waveform ? "aplayer-wave is-analyzing" : "aplayer-wave aplayer-wave--line";
    wave.tabIndex = 0;
    wave.setAttribute("role", "slider");
    wave.setAttribute("aria-label", "Seek");
    wave.setAttribute("aria-valuemin", "0");

    const restCanvas = document.createElement("canvas");
    restCanvas.className = "aplayer-wave-canvas aplayer-wave-canvas--rest";
    const progressLayer = document.createElement("div");
    progressLayer.className = "aplayer-wave-progress";
    const playedCanvas = document.createElement("canvas");
    playedCanvas.className = "aplayer-wave-canvas aplayer-wave-canvas--played";
    progressLayer.appendChild(playedCanvas);
    const cursor = document.createElement("div");
    cursor.className = "aplayer-wave-cursor";
    const hoverTip = document.createElement("div");
    hoverTip.className = "aplayer-wave-hover";
    hoverTip.hidden = true;

    wave.append(restCanvas, progressLayer, cursor, hoverTip);
    root.appendChild(wave);

    const times = document.createElement("div");
    times.className = "aplayer-times";
    const timeCurrent = document.createElement("span");
    timeCurrent.className = "aplayer-time aplayer-time--current";
    timeCurrent.textContent = "0:00";
    const timeTotal = document.createElement("span");
    timeTotal.className = "aplayer-time aplayer-time--total";
    timeTotal.textContent = formatClock(durationSeconds ?? NaN);
    times.append(timeCurrent, timeTotal);
    root.appendChild(times);

    const controls = document.createElement("div");
    controls.className = "aplayer-controls";

    const backBtn = buildIconButton(iconGlyph("skip-back"), `Back ${SKIP_SECONDS} seconds`, "aplayer-skip");
    const playBtn = buildIconButton(iconGlyph("transport-play"), "Play", "btn--lg aplayer-play");
    const forwardBtn = buildIconButton("fa-rotate-right", `Forward ${SKIP_SECONDS} seconds`, "aplayer-skip");
    const muteBtn = buildIconButton(iconGlyph("volume-high"), "Mute", "aplayer-mute");

    const volume = document.createElement("input");
    volume.type = "range";
    volume.className = "aplayer-volume";
    volume.min = "0";
    volume.max = "1";
    volume.step = "0.01";
    const initialVolume = readStoredVolume();
    volume.value = String(initialVolume);
    volume.setAttribute("aria-label", "Volume");
    media.volume = initialVolume;

    const rateBtn = document.createElement("button");
    rateBtn.type = "button";
    rateBtn.className = "btn aplayer-rate";
    rateBtn.textContent = "1×";
    rateBtn.setAttribute("aria-label", "Playback speed");

    const transport = document.createElement("div");
    transport.className = "aplayer-transport";
    transport.append(backBtn, playBtn, forwardBtn);

    const volumeGroup = document.createElement("div");
    volumeGroup.className = "aplayer-volume-group";
    volumeGroup.append(muteBtn, volume);

    controls.append(transport, volumeGroup, rateBtn);

    if (typeof downloadUrl === "string" && downloadUrl !== "") {
        const download = document.createElement("a");
        download.className = "btn btn--icon btn--round aplayer-download";
        download.href = downloadUrl;
        download.download = filename;
        download.setAttribute("aria-label", "Download");
        download.innerHTML = `<i class="${iconClasses("download")}" aria-hidden="true"></i>`;
        controls.appendChild(download);
    }

    root.appendChild(controls);

    const status = document.createElement("div");
    status.className = emptyLineClass({error: true, extra: "aplayer-status"});
    status.setAttribute("role", "alert");
    status.hidden = true;
    root.appendChild(status);

    root.appendChild(media);
    container.appendChild(root);

    // ---- geometry -------------------------------------------------------

    /** The element's own duration once it is known, else what mediainfo reported. */
    const effectiveDuration = () => {
        if (Number.isFinite(media.duration) && media.duration > 0) {
            return media.duration;
        }
        if (typeof durationSeconds === "number" && Number.isFinite(durationSeconds) && durationSeconds > 0) {
            return durationSeconds;
        }
        return 0;
    };

    const paintWave = () => {
        const rect = wave.getBoundingClientRect();
        if (!(rect.width > 0) || !(rect.height > 0)) {
            return;
        }

        const dpr = window.devicePixelRatio || 1;
        const barPitch = BAR_WIDTH_PX + BAR_GAP_PX;
        const barCount = Math.max(1, Math.floor(rect.width / barPitch));
        const bars = resamplePeaks(peaks, barCount);
        const gain = normalizeGain(bars);

        drawBars(restCanvas, rect, dpr, bars, gain, colorOf(restCanvas));
        drawBars(playedCanvas, rect, dpr, bars, gain, colorOf(playedCanvas));
    };

    const paintProgress = () => {
        const duration = effectiveDuration();
        const ratio = duration > 0 ? Math.min(1, Math.max(0, media.currentTime / duration)) : 0;
        const percent = `${(ratio * 100).toFixed(3)}%`;

        wave.style.setProperty("--aplayer-progress", percent);
        timeCurrent.textContent = formatClock(media.currentTime);
        timeTotal.textContent = formatClock(duration > 0 ? duration : NaN);
        wave.setAttribute("aria-valuemax", duration > 0 ? duration.toFixed(0) : "0");
        wave.setAttribute("aria-valuenow", media.currentTime.toFixed(0));
        wave.setAttribute("aria-valuetext", `${formatClock(media.currentTime)} of ${formatClock(duration > 0 ? duration : NaN)}`);
    };

    const tick = () => {
        paintProgress();
        frameHandle = window.requestAnimationFrame(tick);
    };

    const startTicking = () => {
        if (frameHandle === null) {
            frameHandle = window.requestAnimationFrame(tick);
        }
    };

    const stopTicking = () => {
        if (frameHandle !== null) {
            window.cancelAnimationFrame(frameHandle);
            frameHandle = null;
        }
    };

    // ---- transport ------------------------------------------------------

    const seekTo = (seconds) => {
        const duration = effectiveDuration();
        const capped = duration > 0 ? Math.min(duration - 0.05, Math.max(0, seconds)) : Math.max(0, seconds);
        try {
            media.currentTime = capped;
        } catch { /* seeking before metadata, and the next attempt lands */
        }
        paintProgress();
    };

    const nudge = (delta) => seekTo(media.currentTime + delta);

    const togglePlay = () => {
        if (media.paused) {
            const started = media.play();
            if (typeof started?.catch === "function") {
                started.catch(() => showStatus("Playback was blocked by the browser. Press play again."));
            }
        } else {
            media.pause();
        }
    };

    const showStatus = (message) => {
        status.innerHTML = iconHtml("error-alert", "empty-state__icon") + `<span>${escapeHtml(message)}</span>`;
        status.hidden = false;
    };

    const syncPlayButton = () => {
        const icon = playBtn.querySelector("i");
        if (icon) {
            icon.className = media.paused ? iconClasses("transport-play") : iconClasses("transport-pause");
        }
        playBtn.setAttribute("aria-label", media.paused ? "Play" : "Pause");
        root.classList.toggle("is-playing", !media.paused);
        root.querySelector("[data-aplayer-art]")?.classList.toggle("is-live", !media.paused);
    };

    const syncVolumeButton = () => {
        const icon = muteBtn.querySelector("i");
        if (icon) {
            icon.className = media.muted || media.volume === 0
                ? "fa-solid fa-volume-xmark"
                : (media.volume < 0.5 ? "fa-solid fa-volume-low" : iconClasses("volume-high"));
        }
        muteBtn.setAttribute("aria-label", media.muted ? "Unmute" : "Mute");
    };

    // ---- listeners ------------------------------------------------------

    /** @type {Array<[EventTarget, string, EventListener]>} */
    const bindings = [];
    /** @param {EventTarget} target @param {string} type @param {EventListener} handler */
    const on = (target, type, handler) => {
        target.addEventListener(type, handler);
        bindings.push([target, type, handler]);
    };

    on(playBtn, "click", togglePlay);
    on(backBtn, "click", () => nudge(-SKIP_SECONDS));
    on(forwardBtn, "click", () => nudge(SKIP_SECONDS));

    on(muteBtn, "click", () => {
        media.muted = !media.muted;
        syncVolumeButton();
    });

    on(volume, "input", () => {
        const level = Number(volume.value);
        media.volume = level;
        media.muted = level === 0;
        // Dragging to the bottom is a mute rather than a level worth keeping. The key is
        // shared with the video preview in app/player-volume, so storing a zero here starts
        // the next preview of either player silent.
        if (level > 0) {
            storeVolume(level);
        }
        syncVolumeButton();
    });

    on(rateBtn, "click", () => {
        rateIndex = (rateIndex + 1) % PLAYBACK_RATES.length;
        media.playbackRate = PLAYBACK_RATES[rateIndex];
        rateBtn.textContent = `${PLAYBACK_RATES[rateIndex]}×`;
    });

    on(media, "play", () => {
        syncPlayButton();
        startTicking();
    });
    on(media, "pause", () => {
        syncPlayButton();
        stopTicking();
        paintProgress();
    });
    on(media, "ended", () => {
        syncPlayButton();
        stopTicking();
        paintProgress();
    });
    on(media, "loadedmetadata", paintProgress);
    on(media, "timeupdate", () => {
        if (frameHandle === null) {
            paintProgress();
        }
    });
    on(media, "error", () => {
        stopTicking();
        showStatus(mediaErrorMessage(media));
    });

    // Pointer events rather than mouse events, so touch and pen drag the scrubber too.
    // Pointer capture lets a drag continue after the cursor leaves the waveform box.
    on(wave, "pointerdown", /** @type {EventListener} */ ((event) => {
        const pointerEvent = /** @type {PointerEvent} */ (event);
        if (pointerEvent.button !== undefined && pointerEvent.button !== 0) {
            return;
        }
        scrubbing = true;
        wave.classList.add("is-scrubbing");
        if (typeof wave.setPointerCapture === "function" && pointerEvent.pointerId !== undefined) {
            try {
                wave.setPointerCapture(pointerEvent.pointerId);
            } catch { /* capture is a nicety, not a requirement */
            }
        }
        seekTo(ratioFromClientX(wave.getBoundingClientRect(), pointerEvent.clientX) * effectiveDuration());
        event.preventDefault();
    }));

    on(wave, "pointermove", /** @type {EventListener} */ ((event) => {
        const pointerEvent = /** @type {PointerEvent} */ (event);
        const ratio = ratioFromClientX(wave.getBoundingClientRect(), pointerEvent.clientX);

        if (scrubbing) {
            seekTo(ratio * effectiveDuration());
        }

        const duration = effectiveDuration();
        if (duration > 0) {
            hoverTip.hidden = false;
            hoverTip.textContent = formatClock(ratio * duration);
            hoverTip.style.setProperty("--aplayer-hover", `${(ratio * 100).toFixed(3)}%`);
        }
    }));

    const endScrub = /** @type {EventListener} */ ((event) => {
        if (!scrubbing) {
            return;
        }
        scrubbing = false;
        wave.classList.remove("is-scrubbing");
        const pointerEvent = /** @type {PointerEvent} */ (event);
        if (typeof wave.releasePointerCapture === "function" && pointerEvent.pointerId !== undefined) {
            try {
                wave.releasePointerCapture(pointerEvent.pointerId);
            } catch { /* already released */
            }
        }
    });
    on(wave, "pointerup", endScrub);
    on(wave, "pointercancel", endScrub);

    on(wave, "pointerleave", () => {
        hoverTip.hidden = true;
    });

    on(wave, "keydown", /** @type {EventListener} */ ((event) => {
        const keyEvent = /** @type {KeyboardEvent} */ (event);
        const large = keyEvent.shiftKey ? SEEK_STEP_LARGE_SECONDS : SEEK_STEP_SECONDS;

        switch (keyEvent.key) {
            case "ArrowRight":
                nudge(large);
                break;
            case "ArrowLeft":
                nudge(-large);
                break;
            case "Home":
                seekTo(0);
                break;
            case "End":
                seekTo(Math.max(0, effectiveDuration() - 1));
                break;
            case " ":
            case "Enter":
                togglePlay();
                break;
            default:
                return;
        }

        keyEvent.preventDefault();
    }));

    // ---- sizing ---------------------------------------------------------

    /** @type {ResizeObserver | null} */
    let resizeObserver = null;
    if (typeof window.ResizeObserver === "function") {
        resizeObserver = new window.ResizeObserver(() => paintWave());
        resizeObserver.observe(wave);
    } else {
        on(window, "resize", () => paintWave());
    }

    // The canvas colors come from the resolved `color` of the two layers, so a theme change
    // has to repaint. A canvas keeps the pixels it was given and never sees a var()
    // resubstitution.
    /** @type {MutationObserver | null} */
    let themeObserver = null;
    if (typeof window.MutationObserver === "function") {
        themeObserver = new window.MutationObserver(() => paintWave());
        themeObserver.observe(document.documentElement, {attributes: true, attributeFilter: ["data-theme"]});
    }

    syncPlayButton();
    syncVolumeButton();
    paintProgress();
    paintWave();

    // Autoplay is a request rather than a guarantee, because a browser refuses it in a tab
    // with no user activation. A refusal leaves the transport live and raises no status
    // line, unlike a play button the person pressed.
    if (autoplay) {
        const started = media.play();
        if (typeof started?.catch === "function") {
            started.catch(() => {
                // The player stays paused.
            });
        }
    }

    if (waveform) {
        waveformAbort = new AbortController();
        void loadPeaks(src, waveformAbort.signal)
            .then((decoded) => {
                if (destroyed) {
                    return;
                }
                wave.classList.remove("is-analyzing");
                if (decoded !== null) {
                    peaks = decoded;
                    wave.classList.add("has-waveform");
                    paintWave();
                }
            })
            .catch(() => {
                if (!destroyed) {
                    wave.classList.remove("is-analyzing");
                }
            });
    } else {
        wave.classList.remove("is-analyzing");
    }

    const destroy = () => {
        if (destroyed) {
            return;
        }
        destroyed = true;
        stopTicking();

        if (waveformAbort !== null) {
            try {
                waveformAbort.abort();
            } catch { /* ignore */
            }
            waveformAbort = null;
        }
        if (resizeObserver !== null) {
            resizeObserver.disconnect();
            resizeObserver = null;
        }
        if (themeObserver !== null) {
            themeObserver.disconnect();
            themeObserver = null;
        }

        bindings.forEach(([target, type, handler]) => target.removeEventListener(type, handler));
        bindings.length = 0;

        try {
            media.pause();
            media.removeAttribute("src");
            media.load();
        } catch { /* the element is going away anyway */
        }

        peaks = new Float32Array(0);
    };

    return {root, media, destroy};
}

/**
 * Builds the track header from the tagged title or the file name, plus what the library
 * knows about the recording.
 *
 * The header is built as nodes rather than through innerHTML, so tag text from a file
 * cannot carry markup into the page.
 *
 * @param {string} filename
 * @param {Record<string, unknown> | null} music
 * @param {string[]} pills
 * @returns {HTMLElement}
 */
function buildHeader(filename, music, pills) {
    const header = document.createElement("div");
    header.className = "aplayer-header";

    const art = document.createElement("div");
    art.className = "icon-tile icon-tile--lg";
    art.dataset.aplayerArt = "";
    art.innerHTML = `<i class="${iconClasses("music")}" aria-hidden="true"></i>`;
    header.appendChild(art);

    const idents = document.createElement("div");
    idents.className = "aplayer-idents";

    const title = document.createElement("div");
    title.className = "aplayer-title";
    title.textContent = stringTag(music, "title") ?? filename;
    setValueTitle(title, filename);
    idents.appendChild(title);

    const subtitleParts = [
        displayArtist(music),
        stringTag(music, "album"),
        music && typeof music.year === "number" ? String(music.year) : null,
    ].filter((part) => part !== null && part !== "");

    if (subtitleParts.length > 0) {
        const subtitle = document.createElement("div");
        subtitle.className = "aplayer-subtitle";
        setParts(subtitle, subtitleParts, {cut: true});
        idents.appendChild(subtitle);
    }

    if (pills.length > 0) {
        const meta = document.createElement("div");
        meta.className = "aplayer-pills";
        pills.forEach((text) => {
            const pill = document.createElement("span");
            pill.className = badgeClass({small: true});
            pill.textContent = text;
            meta.appendChild(pill);
        });
        idents.appendChild(meta);
    }

    header.appendChild(idents);

    return header;
}

/**
 * Every separator `MultiValueSplitter` treats as a tag delimiter, in the same spellings.
 *
 * `;`, NUL and `\\` count on their own, and `/`, `\` and `|` count only with whitespace on
 * each side, so `AC/DC` and `M|A|R|R|S` read as one name. Keep this in step with
 * App\MediaInfo\Parsing\MultiValueSplitter::SEPARATOR_PATTERN.
 */
const CREDIT_LIST_SEPARATOR = /\x00|\\{2}|\/\/|\s\/\s|\s\\\s|\s\|\s|;/u;

/**
 * Returns the name to bill the track under.
 *
 * The performer wins unless it holds a tag separator. mediainfo's `Performer` is a
 * multi-value field, and a well-tagged rip fills it with the whole session credit list, so
 * a separator means the tagger wrote a list rather than a display name and the album artist
 * is used instead. The mediainfo viewer still shows the full credits.
 *
 * @param {Record<string, unknown> | null} music
 * @returns {string | null}
 */
function displayArtist(music) {
    const performer = stringTag(music, "artist");
    const albumArtist = stringTag(music, "album_artist");

    if (performer === null) {
        return albumArtist;
    }
    if (CREDIT_LIST_SEPARATOR.test(performer) && albumArtist !== null) {
        return albumArtist;
    }

    return performer;
}

/** @param {Record<string, unknown> | null} music @param {string} key @returns {string | null} */
function stringTag(music, key) {
    if (music === null || typeof music !== "object") {
        return null;
    }
    const value = music[key];

    return typeof value === "string" && value.trim() !== "" ? value.trim() : null;
}

/** @param {string} icon @param {string} label @param {string} extraClass @returns {HTMLButtonElement} */
function buildIconButton(icon, label, extraClass) {
    const button = document.createElement("button");
    button.type = "button";
    button.className = `btn btn--icon btn--round ${extraClass}`;
    button.setAttribute("aria-label", label);
    button.innerHTML = `<i class="fa-solid ${escapeHtml(icon)}" aria-hidden="true"></i>`;

    return button;
}

/**
 * Returns the resolved paint color of a canvas layer.
 *
 * The stylesheet sets `color` on each layer from a theme token. Computed `color` is a
 * concrete color string, which is the one form the cascade and the 2D context agree on.
 *
 * @param {HTMLCanvasElement} canvas
 * @returns {string}
 */
function colorOf(canvas) {
    const computed = window.getComputedStyle(canvas).color;

    return computed !== "" ? computed : "#888888";
}

/**
 * Scales the envelope so the loudest peak nearly fills the box.
 *
 * The gain is capped, so a near-silent file is not amplified into a wall of noise.
 *
 * @param {Float32Array} bars
 * @returns {number}
 */
function normalizeGain(bars) {
    let loudest = 0;
    for (let i = 0; i < bars.length; i += 1) {
        const magnitude = Math.abs(bars[i]);
        if (magnitude > loudest) {
            loudest = magnitude;
        }
    }

    if (loudest <= 0.0001) {
        return 1;
    }

    return Math.min(MAX_NORMALIZE_GAIN, 0.95 / loudest);
}

/**
 * Paints one layer of the waveform.
 *
 * Both layers get identical geometry and differ only in color. The split between played and
 * unplayed is a clip path on the top layer, so playback costs one CSS variable write per
 * frame rather than a redraw.
 *
 * With no peaks the layer is a flat centered track, which is the same scrubber without the
 * envelope.
 *
 * @param {HTMLCanvasElement} canvas
 * @param {{width: number, height: number}} rect
 * @param {number} dpr
 * @param {Float32Array} bars
 * @param {number} gain
 * @param {string} color
 */
function drawBars(canvas, rect, dpr, bars, gain, color) {
    const width = Math.max(1, Math.round(rect.width * dpr));
    const height = Math.max(1, Math.round(rect.height * dpr));
    canvas.width = width;
    canvas.height = height;

    const context = canvasContext(canvas);
    if (context === null) {
        return;
    }

    context.clearRect(0, 0, width, height);
    context.fillStyle = color;

    const middle = height / 2;
    const barCount = Math.floor(bars.length / 2);

    if (barCount === 0) {
        const trackHeight = Math.max(2 * dpr, MIN_BAR_HEIGHT_PX * dpr);
        context.fillRect(0, middle - trackHeight / 2, width, trackHeight);
        return;
    }

    const barWidth = BAR_WIDTH_PX * dpr;
    const pitch = width / barCount;
    const minHeight = MIN_BAR_HEIGHT_PX * dpr;

    for (let bar = 0; bar < barCount; bar += 1) {
        const top = Math.max(-1, bars[bar * 2 + 1] * gain);
        const bottom = Math.min(1, Math.abs(bars[bar * 2] * gain));
        const extent = Math.max(minHeight, (Math.max(top, bottom) * middle) * 2);
        const x = bar * pitch;

        context.fillRect(x, middle - extent / 2, Math.max(1, Math.min(barWidth, pitch)), extent);
    }
}

/**
 * Returns the 2D context of a canvas, or null when there is none.
 *
 * jsdom has no 2D context and a zero-sized modal has nothing to paint into, and neither may
 * throw out of a repaint.
 *
 * @param {HTMLCanvasElement} canvas
 * @returns {CanvasRenderingContext2D | null}
 */
function canvasContext(canvas) {
    if (typeof canvas.getContext !== "function") {
        return null;
    }

    try {
        return canvas.getContext("2d");
    } catch {
        return null;
    }
}

/**
 * Downloads and decodes the file to extract its envelope, then discards the PCM.
 *
 * It returns null rather than throwing for every case that leaves the player without a
 * waveform: an oversized file, a codec with no decoder, no Web Audio, and an aborted modal.
 *
 * @param {string} url
 * @param {AbortSignal} signal
 * @returns {Promise<Float32Array | null>}
 */
async function loadPeaks(url, signal) {
    const DecoderContext = window.OfflineAudioContext
        || /** @type {typeof OfflineAudioContext | undefined} */ (
            /** @type {Record<string, unknown>} */ (window).webkitOfflineAudioContext
        );
    if (typeof DecoderContext !== "function" || typeof window.fetch !== "function") {
        return null;
    }

    let decoder = null;
    try {
        const response = await window.fetch(url, {credentials: "same-origin", signal});
        if (!response.ok) {
            return null;
        }

        const declaredLength = Number(response.headers.get("content-length"));
        if (Number.isFinite(declaredLength) && declaredLength > WAVEFORM_MAX_BYTES) {
            return null;
        }

        const bytes = await response.arrayBuffer();
        if (bytes.byteLength > WAVEFORM_MAX_BYTES || signal.aborted) {
            return null;
        }

        decoder = new DecoderContext(1, 1, WAVEFORM_SAMPLE_RATE);
        const buffer = await decoder.decodeAudioData(bytes);

        const channels = [];
        for (let channel = 0; channel < buffer.numberOfChannels; channel += 1) {
            channels.push(buffer.getChannelData(channel));
        }

        return computePeaks(channels, PEAK_BUCKETS);
    } catch {
        return null;
    } finally {
        if (decoder !== null && typeof decoder.close === "function") {
            try {
                void decoder.close();
            } catch { /* nothing left to release */
            }
        }
    }
}

/**
 * Turns a MediaError into a message a person can act on.
 *
 * The codec case is the common one, because DTS, TrueHD and WMA have no browser decoder.
 *
 * @param {HTMLAudioElement} media
 * @returns {string}
 */
function mediaErrorMessage(media) {
    const code = media.error ? media.error.code : 0;

    switch (code) {
        case 1:
            return "Playback was aborted.";
        case 2:
            return "Network error while streaming this file.";
        case 3:
            return "This file could not be decoded. It may be damaged.";
        case 4:
            return "Your browser has no decoder for this audio format. Download the file to play it locally.";
        default:
            return "This file could not be played.";
    }
}
