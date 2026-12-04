/**
 * Tests for audio-player.js. The mp3/flac preview player.
 *
 * Mirrors: web/assets/js/app/audio-player.js
 *
 * jsdom supplies no layout, no 2D canvas and no media pipeline, so the three
 * things the player leans on are stubbed explicitly per test: the waveform's
 * bounding box (otherwise every rect is 0×0 and the player correctly declines
 * to paint), `getContext` (jsdom has none), and play/pause/currentTime. Each
 * stub is a documented answer, never the host's accidental one.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {
    computePeaks,
    createAudioPlayer,
    formatClock,
    ratioFromClientX,
    resamplePeaks,
} from "app/audio-player";
import {iconGlyph} from "app/icons";

// formatClock

describe("formatClock()", () => {
    it("formats under an hour as m:ss", () => {
        expect(formatClock(0)).toBe("0:00");
        expect(formatClock(41.7)).toBe("0:41");
        expect(formatClock(605)).toBe("10:05");
    });

    it("formats an hour or more as h:mm:ss", () => {
        expect(formatClock(3600)).toBe("1:00:00");
        expect(formatClock(3725)).toBe("1:02:05");
    });

    it("renders a placeholder for values a media element has not resolved yet", () => {
        expect(formatClock(NaN)).toBe("--:--");
        expect(formatClock(Infinity)).toBe("--:--");
        expect(formatClock(-1)).toBe("--:--");
        expect(formatClock(/** @type {*} */ (null))).toBe("--:--");
    });
});

// computePeaks

describe("computePeaks()", () => {
    it("returns one interleaved min/max pair per bucket", () => {
        const samples = Float32Array.from([1, -1, 0.5, -0.5]);

        const peaks = computePeaks([samples], 2);

        expect(peaks.length).toBe(4);
        expect(peaks[0]).toBeCloseTo(-1, 5);
        expect(peaks[1]).toBeCloseTo(1, 5);
        expect(peaks[2]).toBeCloseTo(-0.5, 5);
        expect(peaks[3]).toBeCloseTo(0.5, 5);
    });

    it("averages channels so a stereo file draws one envelope", () => {
        const left = Float32Array.from([1, 1]);
        const right = Float32Array.from([0, 0]);

        const peaks = computePeaks([left, right], 1);

        expect(peaks[1]).toBeCloseTo(0.5, 5);
    });

    it("keeps digital silence flat rather than inventing a floor", () => {
        const peaks = computePeaks([new Float32Array(64)], 4);

        expect(Array.from(peaks)).toEqual([0, 0, 0, 0, 0, 0, 0, 0]);
    });

    it("returns an empty envelope for no channels or no buckets", () => {
        expect(computePeaks([], 16).length).toBe(0);
        expect(computePeaks([Float32Array.from([1])], 0).length).toBe(0);
        expect(computePeaks([new Float32Array(0)], 8).length).toBe(0);
    });

    it("covers every sample when buckets do not divide the length evenly", () => {
        // 5 samples into 2 buckets: the loud sample sits in the tail bucket,
        // which a naive floor() split would drop off the end.
        const samples = Float32Array.from([0, 0, 0, 0, 1]);

        const peaks = computePeaks([samples], 2);

        expect(peaks[3]).toBeCloseTo(1, 5);
    });

    it("gives every bucket at least one sample when there are more buckets than samples", () => {
        const peaks = computePeaks([Float32Array.from([0.25, 0.75])], 8);

        expect(peaks.length).toBe(16);
        // No bucket may read past the end and come back as NaN.
        expect(Array.from(peaks).every((value) => Number.isFinite(value))).toBe(true);
    });
});

// resamplePeaks

describe("resamplePeaks()", () => {
    it("keeps the extremes of each collapsed span instead of averaging them", () => {
        // Two buckets: a loud one and a silent one. Collapsed to a single bar,
        // the transient must survive.
        const peaks = Float32Array.from([-1, 1, 0, 0]);

        const bars = resamplePeaks(peaks, 1);

        expect(bars[0]).toBeCloseTo(-1, 5);
        expect(bars[1]).toBeCloseTo(1, 5);
    });

    it("returns the requested bar count", () => {
        const peaks = computePeaks([Float32Array.from(Array.from({length: 400}, (_, i) => Math.sin(i)))], 200);

        expect(resamplePeaks(peaks, 37).length).toBe(74);
    });

    it("returns an empty envelope for empty input or zero bars", () => {
        expect(resamplePeaks(new Float32Array(0), 10).length).toBe(0);
        expect(resamplePeaks(Float32Array.from([-1, 1]), 0).length).toBe(0);
    });
});

// ratioFromClientX

describe("ratioFromClientX()", () => {
    const rect = {left: 100, width: 200};

    it("maps a position inside the box to 0..1", () => {
        expect(ratioFromClientX(rect, 100)).toBeCloseTo(0, 5);
        expect(ratioFromClientX(rect, 200)).toBeCloseTo(0.5, 5);
        expect(ratioFromClientX(rect, 300)).toBeCloseTo(1, 5);
    });

    it("clamps a drag that leaves the element sideways", () => {
        expect(ratioFromClientX(rect, -400)).toBe(0);
        expect(ratioFromClientX(rect, 9999)).toBe(1);
    });

    it("returns 0 for a collapsed box rather than dividing by zero", () => {
        expect(ratioFromClientX({left: 0, width: 0}, 50)).toBe(0);
        expect(ratioFromClientX(/** @type {*} */ (null), 50)).toBe(0);
    });
});

// createAudioPlayer

describe("createAudioPlayer()", () => {
    /** @type {HTMLElement} */
    let container;
    /** @type {ReturnType<typeof createAudioPlayer> | null} */
    let player = null;
    /** @type {number} */
    let currentTime = 0;
    /** @type {boolean} */
    let paused = true;

    /**
     * jsdom's HTMLMediaElement is inert: play/pause/load are "not implemented"
     * and duration/currentTime are read-only. These stubs give the player a
     * media element that behaves, and let a test read back what it asked for.
     *
     * @param {HTMLAudioElement} media
     * @param {number} duration
     */
    const stubMedia = (media, duration) => {
        Object.defineProperty(media, "duration", {value: duration, configurable: true});
        Object.defineProperty(media, "paused", {get: () => paused, configurable: true});
        Object.defineProperty(media, "currentTime", {
            get: () => currentTime,
            set: (value) => {
                currentTime = value;
            },
            configurable: true,
        });
        media.play = vi.fn(() => {
            paused = false;
            media.dispatchEvent(new Event("play"));
            return Promise.resolve();
        });
        media.pause = vi.fn(() => {
            paused = true;
            media.dispatchEvent(new Event("pause"));
        });
        media.load = vi.fn();
    };

    /**
     * Gives the waveform a real box and a no-op 2D context, so the paint path
     * runs end to end instead of bailing out on a 0×0 rect.
     *
     * @param {HTMLElement} wave
     */
    const stubGeometry = (wave) => {
        wave.getBoundingClientRect = () => /** @type {DOMRect} */ (/** @type {*} */ ({
            left: 0, top: 0, right: 400, bottom: 76, width: 400, height: 76, x: 0, y: 0,
        }));
        wave.querySelectorAll("canvas").forEach((canvas) => {
            canvas.getContext = /** @type {*} */ (() => ({
                clearRect: vi.fn(),
                fillRect: vi.fn(),
                fillStyle: "",
            }));
        });
    };

    /** @param {Partial<Record<string, unknown>>} [overrides] */
    const mount = (overrides = {}) => {
        player = createAudioPlayer({
            container,
            src: "/ui/files/7/serve",
            filename: "track.flac",
            downloadUrl: "/ui/files/7/serve",
            durationSeconds: 200,
            waveform: false,
            ...overrides,
        });
        stubMedia(player.media, 200);
        const wave = /** @type {HTMLElement} */ (container.querySelector(".aplayer-wave"));
        stubGeometry(wave);

        return {wave};
    };

    beforeEach(() => {
        container = document.createElement("div");
        document.body.appendChild(container);
        currentTime = 0;
        paused = true;
        window.localStorage.clear();
    });

    afterEach(() => {
        player?.destroy();
        player = null;
        container.remove();
    });

    it("renders the transport, the scrubber and a hidden media element", () => {
        mount();

        expect(container.querySelector(".aplayer-play")).not.toBeNull();
        expect(container.querySelector(".aplayer-wave")).not.toBeNull();
        expect(container.querySelector("audio.aplayer-media")).not.toBeNull();
        expect(container.querySelector(".aplayer-download")?.getAttribute("href")).toBe("/ui/files/7/serve");
    });

    // The glyph reaches a class attribute through a template literal, and it is escaped on
    // the way in. Every caller passes a literal or a catalog lookup, so the escape must be
    // invisible here: a button whose icon stopped rendering is what getting it wrong looks
    // like.
    it("renders each transport button's glyph", () => {
        mount();

        const icon = container.querySelector(".aplayer-play i");
        expect(icon).not.toBeNull();
        expect(icon.className).toContain("fa-solid");
        expect(icon.className).toContain(iconGlyph("transport-play"));
        expect(container.querySelector(".aplayer-mute i")?.className)
            .toContain(iconGlyph("volume-high"));
    });

    it("exposes the scrubber as a slider so it is reachable without a mouse", () => {
        const {wave} = mount();

        expect(wave.getAttribute("role")).toBe("slider");
        expect(wave.tabIndex).toBe(0);
        expect(wave.getAttribute("aria-valuemin")).toBe("0");
    });

    it("falls back to the mediainfo duration before the element reports one", () => {
        player = createAudioPlayer({
            container,
            src: "/x",
            filename: "t.mp3",
            durationSeconds: 125,
            waveform: false,
        });
        // NaN duration is what a media element reports before metadata lands.
        stubMedia(player.media, NaN);
        player.media.dispatchEvent(new Event("loadedmetadata"));

        expect(container.querySelector(".aplayer-time--total")?.textContent).toBe("2:05");

        // And the scrubber scales against that fallback, so a click seeks to a
        // real position instead of into a zero-length timeline.
        const wave = /** @type {HTMLElement} */ (container.querySelector(".aplayer-wave"));
        stubGeometry(wave);
        wave.dispatchEvent(new window.PointerEvent("pointerdown", {clientX: 200, bubbles: true, button: 0}));

        expect(currentTime).toBeCloseTo(62.5, 1);
    });

    it("shows the tagged title and artist when the file carries music tags", () => {
        mount({
            music: {title: "Bad Guy", artist: "Billie Eilish", album: "When We All Fall Asleep", year: 2019},
        });

        expect(container.querySelector(".aplayer-title")?.textContent).toBe("Bad Guy");
        expect(container.querySelector(".aplayer-subtitle")?.textContent)
            .toBe("Billie Eilish · When We All Fall Asleep · 2019");
    });

    // Real library data: mediainfo's Performer is multi-value, and a well-tagged
    // rip fills it with the whole session credit list while album_artist holds
    // the name the track is actually billed under.
    it("bills a semicolon-separated credits list under the album artist instead", () => {
        mount({
            music: {
                artist: "John Bertsche (electric guitar);Marc Shulman (electric guitar);Marion Raven (percussion)",
                album_artist: "M2M",
                album: "Shades of Purple",
                year: 2000,
            },
        });

        expect(container.querySelector(".aplayer-subtitle")?.textContent)
            .toBe("M2M · Shades of Purple · 2000");
    });

    // The other tag delimiters mean a list just as much as a semicolon does, and
    // real library rows carry each of these spellings.
    it.each([
        ["spaced slash", "Jimmy Bralower / Marit Larsen"],
        ["double slash", "Jimmy Bralower//Marit Larsen"],
        ["spaced pipe", "John Zorn | Bill Laswell"],
        ["spaced backslash", "Joe Hisaishi \\ Arr. Toshio Mashima"],
        ["mp3tag double backslash", "Artist One\\\\Artist Two"],
        ["NUL", "Artist One\u0000Artist Two"],
    ])("bills a %s separated credits list under the album artist instead", (_label, artist) => {
        mount({music: {artist, album_artist: "M2M"}});

        expect(container.querySelector(".aplayer-subtitle")?.textContent).toBe("M2M");
    });

    it("keeps a single-value performer even when an album artist exists", () => {
        mount({music: {artist: "Marion Raven", album_artist: "M2M"}});

        expect(container.querySelector(".aplayer-subtitle")?.textContent).toBe("Marion Raven");
    });

    // A bare `/`, `|` or `\` belongs to the name, so these must NOT be mistaken
    // for lists. The same rule MultiValueSplitter enforces server-side.
    it.each([["AC/DC"], ["M|A|R|R|S"], ["AC\\DC"], ["Bralower, Jimmy"]])(
        "keeps %s as a display name rather than reading it as a list",
        (artist) => {
            mount({music: {artist, album_artist: "M2M"}});

            expect(container.querySelector(".aplayer-subtitle")?.textContent).toBe(artist);
        },
    );

    it("keeps a credits list when there is no album artist to fall back to", () => {
        mount({music: {artist: "One (guitar);Two (drums)"}});

        expect(container.querySelector(".aplayer-subtitle")?.textContent).toBe("One (guitar);Two (drums)");
    });

    it("falls back to the file name when there are no tags", () => {
        mount({music: null});

        expect(container.querySelector(".aplayer-title")?.textContent).toBe("track.flac");
        expect(container.querySelector(".aplayer-subtitle")).toBeNull();
    });

    it("renders tag text as text — a crafted tag cannot inject markup", () => {
        mount({music: {title: "<img src=x onerror=alert(1)>"}});

        const title = /** @type {HTMLElement} */ (container.querySelector(".aplayer-title"));
        expect(title.querySelector("img")).toBeNull();
        expect(title.textContent).toBe("<img src=x onerror=alert(1)>");
    });

    it("renders the fidelity pills it is given", () => {
        mount({pills: ["FLAC", "Stereo", "44.1 kHz", "24-bit"]});

        const labels = Array.from(container.querySelectorAll(".aplayer-pills .badge")).map((p) => p.textContent);
        expect(labels).toEqual(["FLAC", "Stereo", "44.1 kHz", "24-bit"]);
    });

    it("toggles playback and swaps the button icon", () => {
        mount();
        const playBtn = /** @type {HTMLButtonElement} */ (container.querySelector(".aplayer-play"));

        playBtn.click();
        expect(paused).toBe(false);
        expect(playBtn.querySelector("i")?.className).toBe("fa-solid fa-pause");
        expect(playBtn.getAttribute("aria-label")).toBe("Pause");

        playBtn.click();
        expect(paused).toBe(true);
        expect(playBtn.querySelector("i")?.className).toBe("fa-solid fa-play");
    });

    it("breathes the art tile's edge only while the track plays", () => {
        mount();
        const playBtn = /** @type {HTMLButtonElement} */ (container.querySelector(".aplayer-play"));
        const art = container.querySelector("[data-aplayer-art]");

        expect(art?.classList.contains("icon-tile")).toBe(true);
        expect(art?.classList.contains("is-live")).toBe(false);
        playBtn.click();
        expect(art?.classList.contains("is-live")).toBe(true);
        playBtn.click();
        expect(art?.classList.contains("is-live")).toBe(false);
    });

    // The regression this whole change exists for: a click at x% of the
    // scrubber must move the playhead to x% of the file.
    it("seeks to the clicked position", () => {
        const {wave} = mount();

        wave.dispatchEvent(new window.PointerEvent("pointerdown", {
            clientX: 100, bubbles: true, cancelable: true, button: 0,
        }));

        expect(currentTime).toBeCloseTo(50, 1);
    });

    it("keeps seeking while the pointer is dragged, and stops once it is released", () => {
        const {wave} = mount();

        wave.dispatchEvent(new window.PointerEvent("pointerdown", {clientX: 40, bubbles: true, button: 0}));
        wave.dispatchEvent(new window.PointerEvent("pointermove", {clientX: 200, bubbles: true}));
        expect(currentTime).toBeCloseTo(100, 1);

        wave.dispatchEvent(new window.PointerEvent("pointerup", {clientX: 200, bubbles: true}));
        wave.dispatchEvent(new window.PointerEvent("pointermove", {clientX: 380, bubbles: true}));
        expect(currentTime).toBeCloseTo(100, 1);
    });

    it("ignores a non-primary button so a right-click never seeks", () => {
        const {wave} = mount();

        wave.dispatchEvent(new window.PointerEvent("pointerdown", {clientX: 200, bubbles: true, button: 2}));

        expect(currentTime).toBe(0);
    });

    it("clamps a seek to just short of the end so it does not fire 'ended'", () => {
        const {wave} = mount();

        wave.dispatchEvent(new window.PointerEvent("pointerdown", {clientX: 400, bubbles: true, button: 0}));

        expect(currentTime).toBeLessThan(200);
        expect(currentTime).toBeGreaterThan(199);
    });

    it("seeks with the arrow keys, and further with shift held", () => {
        const {wave} = mount();
        currentTime = 100;

        wave.dispatchEvent(new window.KeyboardEvent("keydown", {key: "ArrowRight", bubbles: true}));
        expect(currentTime).toBeCloseTo(105, 5);

        wave.dispatchEvent(new window.KeyboardEvent("keydown", {key: "ArrowLeft", shiftKey: true, bubbles: true}));
        expect(currentTime).toBeCloseTo(75, 5);

        wave.dispatchEvent(new window.KeyboardEvent("keydown", {key: "Home", bubbles: true}));
        expect(currentTime).toBe(0);
    });

    it("leaves unrelated keys to the rest of the page", () => {
        const {wave} = mount();
        const event = new window.KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true});

        wave.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
    });

    it("skips by ten seconds with the transport buttons", () => {
        mount();
        currentTime = 30;

        /** @type {HTMLButtonElement} */ (container.querySelectorAll(".aplayer-skip")[1]).click();
        expect(currentTime).toBeCloseTo(40, 5);

        /** @type {HTMLButtonElement} */ (container.querySelectorAll(".aplayer-skip")[0]).click();
        expect(currentTime).toBeCloseTo(30, 5);
    });

    it("never seeks below zero", () => {
        mount();
        currentTime = 3;

        /** @type {HTMLButtonElement} */ (container.querySelectorAll(".aplayer-skip")[0]).click();

        expect(currentTime).toBe(0);
    });

    it("cycles the playback rate", () => {
        mount();
        const rateBtn = /** @type {HTMLButtonElement} */ (container.querySelector(".aplayer-rate"));

        expect(rateBtn.textContent).toBe("1×");
        rateBtn.click();
        expect(rateBtn.textContent).toBe("1.25×");
        expect(player?.media.playbackRate).toBe(1.25);
    });

    it("persists the volume across players", () => {
        mount();
        const volume = /** @type {HTMLInputElement} */ (container.querySelector(".aplayer-volume"));

        volume.value = "0.4";
        volume.dispatchEvent(new Event("input"));
        expect(player?.media.volume).toBeCloseTo(0.4, 5);

        player?.destroy();
        player = null;
        container.innerHTML = "";
        mount();

        expect(/** @type {HTMLInputElement} */ (container.querySelector(".aplayer-volume")).value).toBe("0.4");
    });

    it("mutes when the volume is dragged to zero", () => {
        mount();
        const volume = /** @type {HTMLInputElement} */ (container.querySelector(".aplayer-volume"));

        volume.value = "0";
        volume.dispatchEvent(new Event("input"));

        expect(player?.media.muted).toBe(true);
        expect(container.querySelector(".aplayer-mute i")?.className).toBe("fa-solid fa-volume-xmark");
    });

    /**
     * Dragging to the bottom mutes THIS player; it does not redefine silence as
     * everyone's starting volume.
     *
     * The zero used to be written to storage like any other level, and the key is shared
     * with the video preview -- so muting a track here opened the next preview of either
     * player silent, with the slider at the far left and no way to tell why. That is the
     * same symptom as the absent-key bug app/player-volume was extracted to kill, arrived
     * at from the opposite direction, which is why the guard lives at both ends.
     */
    it("does not persist a drag to zero as the remembered level", () => {
        mount();
        const volume = /** @type {HTMLInputElement} */ (container.querySelector(".aplayer-volume"));

        volume.value = "0.6";
        volume.dispatchEvent(new Event("input"));
        volume.value = "0";
        volume.dispatchEvent(new Event("input"));

        player?.destroy();
        player = null;
        container.innerHTML = "";
        mount();

        expect(/** @type {HTMLInputElement} */ (container.querySelector(".aplayer-volume")).value).toBe("0.6");
        expect(player?.media.volume).toBeCloseTo(0.6, 5);
    });

    it("names the missing decoder when the browser cannot play the codec", () => {
        mount();
        Object.defineProperty(player?.media, "error", {value: {code: 4}, configurable: true});

        player?.media.dispatchEvent(new Event("error"));

        const status = /** @type {HTMLElement} */ (container.querySelector(".aplayer-status"));
        expect(status.hidden).toBe(false);
        expect(status.textContent).toContain("no decoder");
    });

    it("marks the scrubber as analyzing only while a waveform is being fetched", () => {
        const {wave} = mount({waveform: false});

        expect(wave.classList.contains("is-analyzing")).toBe(false);
    });

    it("turns the waveform box into a thin time line when there is no waveform to draw", () => {
        const {wave} = mount({waveform: false});

        expect(wave.classList.contains("aplayer-wave--line")).toBe(true);
        expect(wave.getAttribute("role")).toBe("slider");
        expect(container.querySelector(".aplayer-times")).not.toBeNull();
    });

    it("drops its listeners, its frame loop and its media source on destroy", () => {
        const {wave} = mount();
        const playBtn = /** @type {HTMLButtonElement} */ (container.querySelector(".aplayer-play"));
        const cancelFrame = vi.spyOn(window, "cancelAnimationFrame");

        playBtn.click();
        const media = /** @type {HTMLAudioElement} */ (player?.media);
        player?.destroy();

        expect(cancelFrame).toHaveBeenCalled();
        expect(media.pause).toHaveBeenCalled();
        expect(media.hasAttribute("src")).toBe(false);

        // A click after teardown must not reach the element any more.
        const callsAfterDestroy = /** @type {*} */ (media.play).mock.calls.length;
        playBtn.click();
        wave.dispatchEvent(new window.PointerEvent("pointerdown", {clientX: 200, bubbles: true, button: 0}));
        expect(/** @type {*} */ (media.play).mock.calls.length).toBe(callsAfterDestroy);

        cancelFrame.mockRestore();
        player = null;
    });

    it("is safe to destroy twice", () => {
        mount();

        player?.destroy();
        expect(() => player?.destroy()).not.toThrow();
        player = null;
    });
});

// autoplay
//
// Opening the preview is the "play this" gesture, so the player starts itself.
// Its own tests live apart from the ones above because autoplay fires *during*
// createAudioPlayer. A per-instance stub installed on the returned element is
// already too late, so play/pause/load are stubbed on the prototype here.

describe("createAudioPlayer() autoplay", () => {
    /** @type {HTMLElement} */
    let container;
    /** @type {ReturnType<typeof createAudioPlayer> | null} */
    let player = null;
    /** @type {ReturnType<typeof vi.fn>} */
    let playSpy;

    /** @param {Record<string, unknown>} [overrides] */
    const mount = (overrides = {}) => {
        player = createAudioPlayer({
            container,
            src: "/ui/files/7/serve",
            filename: "track.flac",
            durationSeconds: 200,
            waveform: false,
            ...overrides,
        });
        return player;
    };

    beforeEach(() => {
        container = document.createElement("div");
        document.body.appendChild(container);
        playSpy = vi.fn(() => Promise.resolve());
        vi.spyOn(window.HTMLMediaElement.prototype, "play").mockImplementation(playSpy);
        vi.spyOn(window.HTMLMediaElement.prototype, "pause").mockImplementation(() => undefined);
        vi.spyOn(window.HTMLMediaElement.prototype, "load").mockImplementation(() => undefined);
    });

    afterEach(() => {
        player?.destroy();
        player = null;
        container.remove();
        vi.restoreAllMocks();
    });

    it("starts playback and asks for the whole file when autoplay is on", () => {
        mount({autoplay: true});

        expect(playSpy).toHaveBeenCalledTimes(1);
        expect(player?.media.preload).toBe("auto");
    });

    it("stays silent — and only fetches metadata — when it is not asked to autoplay", () => {
        mount();

        expect(playSpy).not.toHaveBeenCalled();
        expect(player?.media.preload).toBe("metadata");
    });

    it("treats a refused autoplay as normal: no error line, transport still live", async () => {
        // What a browser does when the tab has no user activation.
        playSpy.mockImplementation(() => Promise.reject(new Error("NotAllowedError")));
        mount({autoplay: true});

        // Let the rejection handler run.
        await Promise.resolve();
        await Promise.resolve();

        const status = /** @type {HTMLElement} */ (container.querySelector(".aplayer-status"));
        expect(status.hidden).toBe(true);
        expect(container.querySelector(".aplayer-play")).not.toBeNull();
    });
});
