/**
 * Tests for player-mount.js.
 *
 * Mirrors: web/assets/js/app/player-mount.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

// A player's HLS stops are beacons, and which ones were sent is what the teardown tests
// assert, so the transport is replaced wholesale rather than intercepted.
vi.mock("app/csrf", () => ({
    csrfToken: vi.fn(() => "test-csrf"),
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ok: true})),
}));

// The runtime is shaka, JASSUB and the bitmap shims, which the tests stand in for.
vi.mock("app/player-runtime", async (original) => ({...await original(), ensurePlayerRuntime: vi.fn(() => Promise.resolve())}));

import {csrfToken, postForm, postFormBeacon} from "app/csrf";
import {
    activeCueText,
    assertShowableSubtitles,
    createBitmapSubtitleRenderer,
    createHlsSessionTracker,
    cueTextFragment,
    destroyBitmapSubtitleRenderer,
    mountShakaControls,
    mountVideoPlayer,
    parseVttCues,
    playbackErrorHtml,
    playbackErrorMessage,
    recordTypeQuestions,
    reportDecodeFailure,
    StreamRefusal,
    scheduleSlowStreamNotice,
    slowStreamPreparationMessage,
    syncNativeSubtitleTracks,
    vttTimeSecs,
    watchStreamEnd,
} from "app/player-mount";
import {openPlayerWindow, sizeWatches} from "./support/player-window.js";

describe('preview HLS session cleanup', () => {
    afterEach(() => vi.mocked(postFormBeacon).mockClear());

    it('stops each audio and subtitle session by its own key', () => {
        const preview = createHlsSessionTracker('/ui/files/42', 'preview-a', '&vcodec=h264&vres=720p');
        const first = preview.track(0);
        const second = preview.track(1, 3, 'preview');

        preview.stopAll();

        expect(first).not.toBe(second);
        expect(vi.mocked(postFormBeacon).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/0/stop?sid=preview-a-1&vcodec=h264&vres=720p',
            '/ui/files/42/hls/1/stop?sid=preview-a-2&sub=3&burn=preview&vcodec=h264&vres=720p',
        ]);
        preview.stopAll();
        expect(postFormBeacon).toHaveBeenCalledTimes(2);
    });

    it('gives a reopened track a new session and keeps another preview running', () => {
        const firstPreview = createHlsSessionTracker('/ui/files/42', 'first', '');
        const otherPreview = createHlsSessionTracker('/ui/files/42', 'other', '');
        firstPreview.track(0);
        otherPreview.track(0);
        firstPreview.stop(0);
        const reopened = firstPreview.track(0);

        expect(reopened).toBe('first-2');
        expect(vi.mocked(postFormBeacon).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/0/stop?sid=first-1',
        ]);

        firstPreview.stopAll();
        expect(vi.mocked(postFormBeacon).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/0/stop?sid=first-1',
            '/ui/files/42/hls/0/stop?sid=first-2',
        ]);
        otherPreview.stopAll();
        expect(postFormBeacon).toHaveBeenLastCalledWith('/ui/files/42/hls/0/stop?sid=other-1');
    });

    it('a late close from the previous preview cannot stop the reopened preview', () => {
        const closedPreview = createHlsSessionTracker('/ui/files/42', 'closed', '');
        closedPreview.track(0);
        closedPreview.stopAll();
        const reopenedPreview = createHlsSessionTracker('/ui/files/42', 'reopened', '');
        reopenedPreview.track(0);

        closedPreview.stopAll();

        expect(vi.mocked(postFormBeacon).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/0/stop?sid=closed-1',
        ]);
        reopenedPreview.stopAll();
        expect(postFormBeacon).toHaveBeenLastCalledWith('/ui/files/42/hls/0/stop?sid=reopened-1');
    });
});

describe('preview HLS still-here requests', () => {
    afterEach(() => {
        vi.mocked(postFormBeacon).mockClear();
        vi.mocked(postForm).mockClear();
        vi.useRealTimers();
    });

    it('tells the server every minute by a fetch, which carries the page\'s mark, that an open player is still there, paused or not', () => {
        vi.useFakeTimers();
        const preview = createHlsSessionTracker('/ui/files/42', 'open', '&vcodec=h264&vres=720p');
        preview.track(0);
        preview.track(1, 3, 'preview');

        vi.advanceTimersByTime(59_999);
        expect(postForm).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(postFormBeacon).not.toHaveBeenCalled();
        expect(vi.mocked(postForm).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/0/alive?sid=open-1&vcodec=h264&vres=720p',
            '/ui/files/42/hls/1/alive?sid=open-2&sub=3&burn=preview&vcodec=h264&vres=720p',
        ]);
        vi.advanceTimersByTime(60_000);
        expect(postForm).toHaveBeenCalledTimes(4);
        preview.stopAll();
    });

    it('sends nothing for a session it stopped, and nothing at all once every session stopped', () => {
        vi.useFakeTimers();
        const preview = createHlsSessionTracker('/ui/files/42', 'closing', '');
        preview.track(0);
        preview.track(1);
        preview.stop(0);
        vi.mocked(postForm).mockClear();

        vi.advanceTimersByTime(60_000);
        expect(vi.mocked(postForm).mock.calls.map(([url]) => url)).toEqual([
            '/ui/files/42/hls/1/alive?sid=closing-2',
        ]);

        preview.stopAll();
        vi.mocked(postForm).mockClear();
        vi.advanceTimersByTime(600_000);
        expect(postForm).not.toHaveBeenCalled();
        expect(vi.getTimerCount()).toBe(0);
    });
});

describe('slow stream preparation notice', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('keeps the short status for two seconds before explaining audio transcoding', () => {
        vi.useFakeTimers();
        const status = document.createElement('span');
        status.textContent = 'Preparing stream…';

        scheduleSlowStreamNotice(status, false, false);
        vi.advanceTimersByTime(1999);
        expect(status.textContent).toBe('Preparing stream…');

        vi.advanceTimersByTime(1);
        expect(status.textContent).toBe('Audio is being transcoded. Playback will start when enough is ready.');
    });

    it('names the slower video and subtitle preparation paths', () => {
        expect(slowStreamPreparationMessage(true, false)).toContain('Video and audio');
        expect(slowStreamPreparationMessage(false, true)).toContain('subtitles drawn into it');
    });
});

// vttTimeSecs

describe('vttTimeSecs()', () => {
    it('parses HH:MM:SS.mmm', () => {
        expect(vttTimeSecs('01:30:45.500')).toBeCloseTo(5445.5, 1);
    });

    it('parses HH:MM:SS,mmm (comma separator)', () => {
        expect(vttTimeSecs('00:05:30,250')).toBeCloseTo(330.25, 1);
    });

    it('parses MM:SS.mmm', () => {
        expect(vttTimeSecs('02:15.000')).toBeCloseTo(135, 1);
    });

    it('parses bare seconds', () => {
        expect(vttTimeSecs('42.5')).toBeCloseTo(42.5, 1);
    });

    it('handles zero', () => {
        expect(vttTimeSecs('00:00:00.000')).toBe(0);
    });

    it('handles hours > 9', () => {
        expect(vttTimeSecs('12:00:00.000')).toBe(43200);
    });
});

// parseVttCues

describe('parseVttCues()', () => {
    it('parses a simple VTT file', () => {
        const vtt = `WEBVTT

00:00:01.000 --> 00:00:03.000
Hello world

00:00:05.000 --> 00:00:08.000
Second cue`;

        const cues = parseVttCues(vtt);
        expect(cues).toHaveLength(2);
        expect(cues[0].start).toBeCloseTo(1, 1);
        expect(cues[0].end).toBeCloseTo(3, 1);
        expect(cues[0].text).toBe('Hello world');
        expect(cues[1].text).toBe('Second cue');
    });

    it('skips blocks without timestamps', () => {
        const vtt = `WEBVTT

Some comment

00:00:01.000 --> 00:00:02.000
Real cue`;

        const cues = parseVttCues(vtt);
        expect(cues).toHaveLength(1);
    });

    it('handles multi-line cue text', () => {
        const vtt = `WEBVTT

00:00:01.000 --> 00:00:03.000
Line one
Line two`;

        const cues = parseVttCues(vtt);
        expect(cues[0].text).toBe('Line one\nLine two');
    });

    it('handles CRLF line endings', () => {
        const vtt = "WEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nText";
        const cues = parseVttCues(vtt);
        expect(cues).toHaveLength(1);
        expect(cues[0].text).toBe('Text');
    });

    it('returns empty array for empty input', () => {
        expect(parseVttCues('')).toEqual([]);
    });

    it('skips cues where text is empty', () => {
        const vtt = `WEBVTT

00:00:01.000 --> 00:00:02.000
`;
        const cues = parseVttCues(vtt);
        expect(cues).toHaveLength(0);
    });
});

// -- playbackErrorMessage
//
// What the player prints when it gives up. Shaka's own
// error.message is the literal string "Shaka Error 4032" -- that is all it
// carries -- and printing it was the entire explanation an owner got when an
// all-x265 library refused to play on a machine with no HEVC decoder.

// -- playbackErrorHtml
//
// The player's own message when a video cannot play stands over the video's black in either
// theme, and the light theme's red on black measures 3.44 to 1, too low for its small text.
// The message therefore takes the dark theme's colors in both themes, as the sentence about a
// subtitle too large for the player does.

describe('playbackErrorHtml()', () => {
    it("draws the message in the dark theme, whose colors read on the video's black", () => {
        const box = document.createElement('div');
        box.innerHTML = playbackErrorHtml({ code: 4032, message: 'Shaka Error 4032' }, true);

        const wrapper = box.firstElementChild;
        expect(wrapper?.getAttribute('data-theme')).toBe('dark');
        expect(wrapper?.classList.contains('preview-video-error')).toBe(true);
        const line = wrapper?.querySelector('.empty-state--error');
        expect(line).not.toBeNull();
        expect(line?.textContent).toBe(playbackErrorMessage({ code: 4032, message: 'Shaka Error 4032' }, true));
    });

    it('escapes what the player threw', () => {
        const box = document.createElement('div');
        box.innerHTML = playbackErrorHtml(new StreamRefusal('<img src=x onerror=alert(1)>'));

        expect(box.querySelector('img')).toBeNull();
        expect(box.textContent).toContain('<img src=x onerror=alert(1)>');
    });
});

describe('playbackErrorMessage()', () => {
    it('explains 4032 (CONTENT_UNSUPPORTED_BY_BROWSER) instead of printing the number', () => {
        const msg = playbackErrorMessage({ code: 4032, message: 'Shaka Error 4032' }, true);

        expect(msg).not.toContain('4032');
        expect(msg).toContain('decode');
    });

    // A 4032 can arrive with no conversion behind it at all: the server returns no
    // video_mime for a codec it cannot name, the client reads that as "no opinion" and
    // changes nothing, and the stream is copied through untouched. Telling that reader
    // the file failed "even after converting it" describes work that never ran.
    it('does not claim a conversion happened when none was requested', () => {
        const copied = playbackErrorMessage({ code: 4032, message: 'Shaka Error 4032' }, false);

        expect(copied).not.toContain('converting');
        expect(copied).toContain('cannot decode');

        const converted = playbackErrorMessage({ code: 4032, message: 'Shaka Error 4032' }, true);
        expect(converted).toContain('even after converting it');
    });

    // The default matters: every caller that predates the flag, and any future one that
    // forgets it, gets the sentence that claims nothing.
    it('assumes nothing was converted when the caller does not say', () => {
        expect(playbackErrorMessage({ code: 4032 })).not.toContain('converting');
    });

    it('explains 4035 (NO_VARIANTS)', () => {
        expect(playbackErrorMessage({ code: 4035, message: 'Shaka Error 4035' })).toContain('nothing this browser can play');
    });

    it('never shows a bare shaka error code for a code it does not know', () => {
        const msg = playbackErrorMessage({ code: 1001, message: 'Shaka Error 1001' });

        expect(msg).not.toContain('1001');
        expect(msg).toContain('cannot be previewed');
    });

    it('keeps the reason the server gave', () => {
        expect(playbackErrorMessage(new StreamRefusal('Transcode failed (HTTP 503)'))).toBe('Transcode failed (HTTP 503)');
    });

    // What an AVI with B-frames showed: shaka read an almost empty first segment, and its own
    // script error stood in the player.
    it('never shows an error of the player itself', () => {
        const msg = playbackErrorMessage(new TypeError("Cannot read properties of null (reading 'textTime')"));

        expect(msg).not.toContain('textTime');
        expect(msg).toBe('This file cannot be previewed, because the player could not read its stream.');
    });

    it('falls back when there is no error object at all', () => {
        expect(playbackErrorMessage(null)).toContain('cannot be previewed');
    });
});

// mountShakaControls

describe("a decode failure names what the browser was asked", () => {
    /** A browser whose answers the test gives, as MediaSource and navigator.mediaCapabilities. */
    const browser = (supported) => ({
        MediaSource: {isTypeSupported: (type) => supported.includes(type)},
        navigator: {mediaCapabilities: {decodingInfo: (configuration) => Promise.resolve({
            supported: supported.includes(configuration.video?.contentType ?? ""),
            smooth: false,
            powerEfficient: false,
        })}},
    });

    it("writes the codecs shaka tried, each type it asked about, and each answer, once for each failure", async () => {
        const scope = browser(['audio/mp4; codecs="mp4a.40.2"']);
        recordTypeQuestions(scope);
        const recording = scope.MediaSource.isTypeSupported;
        const recordingInfo = scope.navigator.mediaCapabilities.decodingInfo;
        recordTypeQuestions(scope);
        // Each player that mounts asks for the recording, and the browser's calls are wrapped once for the page.
        expect(scope.MediaSource.isTypeSupported).toBe(recording);
        expect(scope.navigator.mediaCapabilities.decodingInfo).toBe(recordingInfo);
        expect(scope.MediaSource.isTypeSupported('video/mp4; codecs="hvc1.1.6.L93.90"')).toBe(false);
        expect(scope.MediaSource.isTypeSupported('audio/mp4; codecs="mp4a.40.2"')).toBe(true);
        await scope.navigator.mediaCapabilities.decodingInfo({
            type: "media-source",
            video: {contentType: 'video/mp4; codecs="hvc1.1.6.L93.90"', width: 1920, height: 1080},
            audio: {contentType: 'audio/mp4; codecs="mp4a.40.2"'},
        });
        const failure = {code: 4032, severity: 2, category: 4, data: []};
        const log = vi.fn();

        expect(reportDecodeFailure(failure, log)).toBe(true);
        expect(reportDecodeFailure(failure, log)).toBe(false);

        expect(log).toHaveBeenCalledTimes(1);
        const [line, details] = log.mock.calls[0];
        expect(line).toContain("4032");
        expect(details.codecs).toEqual(expect.arrayContaining(["hvc1.1.6.L93.90", "mp4a.40.2"]));
        expect(details.questions).toEqual(expect.arrayContaining([
            {asked: "MediaSource.isTypeSupported()", types: ['video/mp4; codecs="hvc1.1.6.L93.90"'], answer: false},
            {asked: "MediaSource.isTypeSupported()", types: ['audio/mp4; codecs="mp4a.40.2"'], answer: true},
            {
                asked: "navigator.mediaCapabilities.decodingInfo()",
                types: ['video/mp4; codecs="hvc1.1.6.L93.90"', 'audio/mp4; codecs="mp4a.40.2"'],
                answer: {supported: false, smooth: false, powerEfficient: false},
            },
        ]));
    });

    it("writes nothing for a failure that is not the browser refusing the media", () => {
        const log = vi.fn();

        expect(reportDecodeFailure({code: 1001, data: ["/seg_00001.ts", 500]}, log)).toBe(false);
        expect(reportDecodeFailure(new StreamRefusal("The file is gone.", 404), log)).toBe(false);
        expect(log).not.toHaveBeenCalled();
    });
});

describe('mountShakaControls()', () => {
    /**
     * A stand-in for shaka's UI overlay that records what it was handed and behaves the
     * way the real one does with the two elements: it appends its control panel to the
     * SECOND argument and leaves the third alone.
     */
    function fakeShaka() {
        const calls = [];

        return {
            calls,
            ui: {
                Overlay: class {
                    constructor(player, videoContainer, video) {
                        calls.push({player, videoContainer, video});
                        const panel = document.createElement('div');
                        panel.className = 'shaka-controls-container';
                        videoContainer.appendChild(panel);
                    }

                    configure(config) {
                        this.config = config;
                    }
                },
            },
        };
    }

    function mountHost() {
        const host = document.createElement('div');
        host.className = 'preview-shaka-host';
        const video = document.createElement('video');
        host.appendChild(video);
        document.body.appendChild(host);

        return {host, video};
    }

    afterEach(() => {
        document.querySelectorAll('.preview-shaka-host').forEach((el) => el.remove());
    });

    /**
     * The regression this function was extracted to fence.
     *
     * The two elements were passed the other way round, which shaka accepts without a
     * word: it builds the whole control panel inside the <video>, where the parser
     * treats it as fallback content that is never rendered, and the browser's own
     * controls show instead. Asserting on where the panel LANDS is the only check that
     * distinguishes the two orders, because nothing throws and nothing logs.
     */
    it('lays the controls out in the host, not inside the video element', () => {
        const shaka = fakeShaka();
        const {host, video} = mountHost();

        mountShakaControls(shaka, {}, host, video);

        expect(host.querySelector(':scope > .shaka-controls-container')).not.toBeNull();
        expect(video.querySelector('.shaka-controls-container')).toBeNull();
        expect(shaka.calls[0].videoContainer).toBe(host);
        expect(shaka.calls[0].video).toBe(video);
    });

    /** Shaka owns the transport when it mounted, so the native chrome stays off. */
    it('leaves the native controls off when the overlay mounted', () => {
        const {host, video} = mountHost();

        mountShakaControls(fakeShaka(), {}, host, video);

        expect(video.controls).toBe(false);
    });

    it('falls back to the native controls when there is no UI build', () => {
        const {host, video} = mountHost();

        expect(mountShakaControls({}, {}, host, video)).toBeNull();
        expect(video.controls).toBe(true);
    });

    it('falls back to the native controls when the overlay throws', () => {
        const {host, video} = mountHost();
        const broken = {ui: {Overlay: class {
            constructor() {
                throw new Error('no');
            }
        }}};

        expect(mountShakaControls(broken, {}, host, video)).toBeNull();
        expect(video.controls).toBe(true);
    });

    /**
     * `addBigPlayButton` is not a Shaka 5 config key. Passing it only made the player
     * log "Invalid config, unrecognized key" on every preview that opened.
     */
    it('passes shaka no key it does not recognize', () => {
        const {host, video} = mountHost();

        const overlay = mountShakaControls(fakeShaka(), {}, host, video);

        expect(Object.keys(overlay.config).sort()).toEqual(['addSeekBar', 'controlPanelElements', 'overflowMenuButtons']);
        expect(overlay.config.addSeekBar).toBe(true);
    });
});


describe('native subtitle visibility', () => {
    it('shows only the selected track when Shaka leaves embedded and external tracks showing', () => {
        const embedded = {mode: 'showing'};
        const external = {mode: 'showing'};
        const video = {textTracks: [embedded, external]};

        syncNativeSubtitleTracks(video, embedded);
        expect([embedded.mode, external.mode]).toEqual(['showing', 'disabled']);

        syncNativeSubtitleTracks(video, external);
        expect([embedded.mode, external.mode]).toEqual(['disabled', 'showing']);

        syncNativeSubtitleTracks(video);
        expect([embedded.mode, external.mode]).toEqual(['disabled', 'disabled']);
    });
});

describe('the bitmap subtitle renderer lifecycle', () => {
    it('refuses to build a renderer with no bitmap source', async () => {
        await expect(createBitmapSubtitleRenderer(document.createElement('video'), {}))
            .rejects.toThrow('no pictures to draw');
    });

    it('refuses to build one when the renderer bundle never loaded', async () => {
        delete window.BitmapSubtitleRendererFactory;

        await expect(createBitmapSubtitleRenderer(
            document.createElement('video'),
            { rawBitmapSrc: '/ui/files/1/subtitles/0/raw' },
        )).rejects.toThrow('not loaded');
    });

    /**
     * The instance is parked on the <video> so closePreviewModal() can tear it down; one
     * that cannot be destroyed would leak its worker for the life of the page.
     */
    it('refuses an instance it would not be able to destroy', async () => {
        window.BitmapSubtitleRendererFactory = { create: () => Promise.resolve({}) };

        await expect(createBitmapSubtitleRenderer(
            document.createElement('video'),
            { rawBitmapSrc: '/raw' },
        )).rejects.toThrow('did not start');

        delete window.BitmapSubtitleRendererFactory;
    });

    it('parks a usable renderer on the video element', async () => {
        const renderer = { destroy: vi.fn() };
        window.BitmapSubtitleRendererFactory = { create: () => Promise.resolve(renderer) };
        const video = /** @type {*} */ (document.createElement('video'));

        await createBitmapSubtitleRenderer(video, { rawBitmapSrc: '/raw' });
        expect(video._bitmapSubRenderer).toBe(renderer);

        destroyBitmapSubtitleRenderer(video);
        expect(renderer.destroy).toHaveBeenCalledTimes(1);
        expect(video._bitmapSubRenderer).toBeNull();

        delete window.BitmapSubtitleRendererFactory;
    });

    it('does nothing when there is no renderer to destroy', () => {
        expect(() => destroyBitmapSubtitleRenderer(document.createElement('video'))).not.toThrow();
        expect(() => destroyBitmapSubtitleRenderer(null)).not.toThrow();
    });

    it('clears the handle even when destroy() throws', () => {
        const video = /** @type {*} */ (document.createElement('video'));
        video._bitmapSubRenderer = { destroy: () => { throw new Error('worker already gone'); } };

        destroyBitmapSubtitleRenderer(video);

        expect(video._bitmapSubRenderer).toBeNull();
    });
});

// The cue layer

describe("cueTextFragment()", () => {
    /** @param {string} text */
    const html = (text) => {
        const box = document.createElement("div");
        box.appendChild(cueTextFragment(text));

        return box.innerHTML;
    };

    it("keeps italic, bold and underline and breaks lines", () => {
        expect(html("<i>Who's</i> <b>there</b>?\n<u>Now</u>")).toBe("<i>Who's</i> <b>there</b>?<br><u>Now</u>");
    });

    it("drops any other tag and keeps its text", () => {
        expect(html("<v Anna>Hello</v> <c.yellow>you</c> <font color=\"red\">there</font>")).toBe("Hello you there");
    });

    it("never turns a cue into an element it did not allow", () => {
        const box = document.createElement("div");
        box.appendChild(cueTextFragment("<img src=x onerror=alert(1)>&lt;script&gt;"));

        expect(box.querySelector("img, script")).toBeNull();
        expect(box.textContent).toBe("<script>");
    });

    it("closes an open tag with the cue and ignores a stray closing tag", () => {
        expect(html("</b><i>open")).toBe("<i>open</i>");
    });
});

describe("activeCueText()", () => {
    const cues = [{start: 1, end: 3, text: "One"}, {start: 2, end: 4, text: "Two"}, {start: 5, end: 6, text: "Three"}];

    it("joins the cues showing at a time and treats the end as exclusive", () => {
        expect(activeCueText(cues, 2.5)).toBe("One\nTwo");
        expect(activeCueText(cues, 3)).toBe("Two");
        expect(activeCueText(cues, 4.5)).toBe("");
    });
});

describe("assertShowableSubtitles()", () => {
    it("accepts one track per renderer and two text tracks at different positions", () => {
        expect(() => assertShowableSubtitles([])).not.toThrow();
        expect(() => assertShowableSubtitles([
            {kind: "text", text: "WEBVTT", position: "top"},
            {kind: "text", text: "WEBVTT"},
        ])).not.toThrow();
        expect(() => assertShowableSubtitles([
            {kind: "ass", text: "[Script Info]"},
            {kind: "text", text: "WEBVTT", position: "top"},
        ])).not.toThrow();
        expect(() => assertShowableSubtitles([
            {kind: "text", url: "/a.vtt"},
            {kind: "text", url: "/b.vtt", position: "top"},
        ])).not.toThrow();
    });

    it("refuses a third track", () => {
        expect(() => assertShowableSubtitles([
            {kind: "text", text: ""}, {kind: "text", text: "", position: "top"}, {kind: "text", text: ""},
        ])).toThrow("at most two");
    });

    it("refuses two tracks for one renderer or one position", () => {
        expect(() => assertShowableSubtitles([{kind: "ass", url: "/a.ass"}, {kind: "text", url: "/b.vtt"}]))
            .toThrow("Only one");
        expect(() => assertShowableSubtitles([{kind: "text", url: "/a.vtt"}, {kind: "text", text: "WEBVTT"}]))
            .toThrow("different positions");
    });

    it("refuses a track with nothing to read", () => {
        expect(() => assertShowableSubtitles([{kind: "text"}])).toThrow("needs a URL");
        expect(() => assertShowableSubtitles([{kind: "ass"}])).toThrow("URL or its text");
        expect(() => assertShowableSubtitles([{kind: "burn"}])).toThrow("stream index");
    });
});

// The mount

/**
 * A stand-in for shaka that records what each player loaded, selected and destroyed, with no
 * UI build, so the mount falls back to native controls.
 */
function installFakeShaka() {
    const players = [];
    globalThis.shaka = {
        polyfill: {installAll: () => undefined},
        util: {Error: {Severity: {CRITICAL: 2}, Category: {NETWORK: 1}}},
        Player: class {
            static isBrowserSupported() {
                return true;
            }

            constructor() {
                this.loads = [];
                this.textTracks = [];
                this.selected = [];
                this.destroyed = false;
                players.push(this);
            }

            attach(video) {
                this.video = video;
                return Promise.resolve();
            }

            configure() {
            }

            addEventListener(name, listener) {
                (this.listeners ??= {})[name] = listener;
            }

            getNetworkingEngine() {
                return {registerResponseFilter: (filter) => {
                    this.responseFilter = filter;
                }};
            }

            load(url, start, mime) {
                this.loads.push({url, start, mime});
                return Promise.resolve();
            }

            unload(...args) {
                (this.unloads ??= []).push(args);
                this.textTracks = [];
                return Promise.resolve();
            }

            destroy() {
                this.destroyed = true;
            }

            addTextTrackAsync(url, language, kind, mime, codec, label) {
                this.textTracks.push({url, language, label});
                return Promise.resolve();
            }

            getTextTracks() {
                return this.textTracks;
            }

            selectTextTrack(track) {
                this.selected.push(track);
            }
        },
    };

    return players;
}

/** @returns {string[]} */
const beaconUrls = () => vi.mocked(postFormBeacon).mock.calls.map(([url]) => String(url));

/** @param {*} player the fake shaka player @returns {string|null} */
const sessionOf = (player) => new URL(player.loads[0].url, "http://localhost").searchParams.get("sid");

describe("mountVideoPlayer()", () => {
    /** @type {ReturnType<typeof installFakeShaka>} */
    let players;

    beforeEach(() => {
        document.body.innerHTML = "";
        players = installFakeShaka();
        // Every probe answers that the encode is ready.
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: true, json: () => Promise.resolve({}), text: () => Promise.resolve("")})));
        vi.mocked(postFormBeacon).mockClear();
        vi.spyOn(HTMLMediaElement.prototype, "play").mockImplementation(() => Promise.resolve());
        vi.spyOn(HTMLMediaElement.prototype, "pause").mockImplementation(() => undefined);
        vi.spyOn(HTMLMediaElement.prototype, "load").mockImplementation(() => undefined);
    });

    afterEach(() => {
        delete globalThis.shaka;
        delete globalThis.JASSubModule;
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    /** @returns {HTMLElement} */
    const newHost = () => {
        const host = document.createElement("div");
        document.body.appendChild(host);

        return host;
    };

    it("plays a file the browser decodes from its serve URL, with no HLS session", async () => {
        const host = newHost();

        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: true});
        await mounted.ready;

        expect(host.querySelector(".preview-player-wrap .preview-shaka-host video.preview-video")).toBe(mounted.video);
        expect(players[0].loads).toEqual([{url: "/ui/files/7/serve?play=1", start: null, mime: undefined}]);
        mounted.destroy();
        expect(beaconUrls()).toEqual([]);
        expect(host.querySelector(".preview-player-wrap")).toBeNull();
        expect(players[0].destroyed).toBe(true);
    });

    /**
     * A video that waits paused, as the timeline dialog's preview does, shows its first picture only once
     * the browser reads more than the file's header, which a video that reads only its metadata never does.
     */
    it("reads the picture a video that does not start by itself opens on", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: true, autoplay: false, startSeconds: 72});
        await mounted.ready;

        expect(mounted.video.preload).toBe("auto");
        mounted.destroy();
    });

    /** Shaka puts such a video at the start time it was given after its first picture, over the seek. */
    it("goes where it was asked while a file that plays itself loaded, and gives shaka no start time to put it back to", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: true, autoplay: false, startSeconds: 71.999});
        mounted.seek(72);
        await mounted.ready;

        expect(players[0].loads).toEqual([{url: "/ui/files/7/serve?play=1", start: null, mime: undefined}]);
        mounted.video.dispatchEvent(new Event("loadeddata"));
        expect(mounted.video.currentTime).toBe(72);
        mounted.destroy();
    });

    /** The server ends a conversion on Windows when a task replaces its video, and answers 409 from then on. */
    it("writes what the browser was asked once when the video element fails to decode while it plays", async () => {
        const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;
        const failure = {severity: 2, category: 3, code: 3016, data: [3]};

        players[0].listeners.error({detail: failure});
        players[0].listeners.error({detail: failure});

        expect(warn.mock.calls.filter(([line]) => String(line).includes("shaka error 3016"))).toHaveLength(1);
        mounted.destroy();
    });

    it("writes what the browser was asked when a stream started again does not decode", async () => {
        vi.useFakeTimers();
        const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;
        mounted.video.dispatchEvent(new Event("loadeddata"));
        Object.defineProperty(mounted.video, "paused", {configurable: true, get: () => false});
        Object.defineProperty(mounted.video, "buffered", {configurable: true, value: {length: 1, start: () => 0, end: () => 20}});
        mounted.video.currentTime = 19.9;
        const refusal = Object.assign(new Error("Shaka Error 4032"), {code: 4032, severity: 2, category: 4, data: []});
        players[0].load = () => Promise.reject(refusal);

        players[0].listeners.error({detail: {severity: 2, category: 1, code: 1001, data: ["/seg_00005.ts", 409]}});
        // The load is tried three times, 400 ms apart, before the failure reaches the player.
        await vi.advanceTimersByTimeAsync(3000);
        vi.useRealTimers();

        expect(warn.mock.calls.filter(([line]) => String(line).includes("shaka error 4032"))).toHaveLength(1);
        mounted.destroy();
    });

    it("starts an ended conversion again once the video played what it holds, and not while it is paused", async () => {
        vi.useFakeTimers();
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;
        mounted.video.dispatchEvent(new Event("loadeddata"));
        let paused = false;
        Object.defineProperty(mounted.video, "paused", {configurable: true, get: () => paused});
        Object.defineProperty(mounted.video, "buffered", {configurable: true, value: {length: 1, start: () => 0, end: () => 20}});
        mounted.video.currentTime = 12;
        const refuse = () => players[0].listeners.error({detail: {severity: 2, category: 1, code: 1001, data: ["/seg_00005.ts", 409]}});

        refuse();
        refuse();
        await vi.advanceTimersByTimeAsync(1000);
        expect(players[0].loads).toHaveLength(1);
        mounted.video.currentTime = 19.9;
        paused = true;
        await vi.advanceTimersByTimeAsync(1000);
        expect(players[0].loads).toHaveLength(1);
        paused = false;
        await vi.advanceTimersByTimeAsync(300);
        vi.useRealTimers();

        expect(players[0].loads).toHaveLength(2);
        expect(players[0].loads[1].start).toBe(19.9);
        expect(sessionOf({loads: [players[0].loads[1]]})).not.toBe(sessionOf(players[0]));
        mounted.destroy();
    });

    it("writes what the browser was asked to the console once when a converted stream does not decode", async () => {
        const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);
        vi.stubGlobal("MediaSource", {isTypeSupported: () => false});
        const refusal = Object.assign(new Error("Shaka Error 4032"), {code: 4032, severity: 2, category: 4, data: []});
        // The player asks the browser as shaka does once it reads the stream, and the load then fails.
        globalThis.shaka.Player.prototype.load = function () {
            MediaSource.isTypeSupported('video/mp4; codecs="hvc1.2.4.L120.90"');
            return Promise.reject(refusal);
        };
        const host = newHost();

        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;

        const reports = warn.mock.calls.filter(([line]) => String(line).includes("shaka error 4032"));
        expect(reports).toHaveLength(1);
        expect(reports[0][1].questions).toEqual(expect.arrayContaining([
            {asked: "MediaSource.isTypeSupported()", types: ['video/mp4; codecs="hvc1.2.4.L120.90"'], answer: false},
        ]));
        expect(host.textContent).toContain("This browser cannot decode the video in this file.");
        mounted.destroy();
    });

    /** A read of the file that failed, as the browser reports it. @param {HTMLVideoElement} video @param {number} code */
    const failRead = (video, code = 2) => {
        Object.defineProperty(video, "error", {configurable: true, value: {code}});
        video.dispatchEvent(new Event("error"));
        video.dispatchEvent(new Event("pause"));
    };

    /** A save replaced the video while it played, and the server answers with the copy in the trash once the move is done. */
    it("goes on where it was when a read of a file that plays itself fails", async () => {
        vi.useFakeTimers();
        vi.stubGlobal("MediaError", {MEDIA_ERR_NETWORK: 2});
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: true});
        await mounted.ready;
        mounted.video.dispatchEvent(new Event("loadeddata"));
        mounted.video.dispatchEvent(new Event("play"));
        mounted.video.currentTime = 425;
        vi.mocked(HTMLMediaElement.prototype.play).mockClear();
        vi.mocked(fetch).mockResolvedValueOnce(/** @type {*} */ ({ok: false, status: 404, json: () => Promise.resolve({})}));

        failRead(mounted.video);
        await vi.advanceTimersByTimeAsync(600);
        expect(players[0].loads).toHaveLength(1);
        await vi.advanceTimersByTimeAsync(1600);
        vi.useRealTimers();

        expect(vi.mocked(fetch).mock.calls.at(-1)).toEqual(["/ui/files/7/serve?play=1", expect.objectContaining({headers: {Range: "bytes=0-0"}})]);
        expect(players[0].loads.at(-1)).toEqual({url: "/ui/files/7/serve?play=1", start: null, mime: undefined});
        mounted.video.currentTime = 0;
        mounted.video.dispatchEvent(new Event("loadeddata"));
        expect(mounted.video.currentTime).toBe(425);
        expect(HTMLMediaElement.prototype.play).toHaveBeenCalled();
        mounted.destroy();
    });

    it("says why a file that plays itself can no longer be read", async () => {
        vi.useFakeTimers();
        vi.stubGlobal("MediaError", {MEDIA_ERR_NETWORK: 2});
        const host = newHost();
        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: true});
        await mounted.ready;
        const message = "The file was renamed after the player opened it. Open it again under its new name.";
        vi.mocked(fetch).mockResolvedValue(/** @type {*} */ ({ok: false, status: 404, json: () => Promise.resolve({ok: false, error: {message}})}));

        failRead(mounted.video);
        await vi.advanceTimersByTimeAsync(5500);
        expect(host.textContent).not.toContain(message);
        await vi.advanceTimersByTimeAsync(6000);
        vi.useRealTimers();

        expect(host.querySelector(".preview-video-error")?.textContent).toContain(message);
        expect(players[0].loads).toHaveLength(1);
        mounted.destroy();
    });

    it("loads nothing again for a file whose picture the browser cannot decode", async () => {
        vi.useFakeTimers();
        vi.stubGlobal("MediaError", {MEDIA_ERR_NETWORK: 2});
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;
        failRead(mounted.video, 3);
        await vi.advanceTimersByTimeAsync(20000);
        vi.useRealTimers();
        expect(players[0].loads).toHaveLength(1);
        mounted.destroy();
    });

    /** A file with no library row plays converted through the route of its own kind. */
    it("addresses every HLS request through the file base it is given", async () => {
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: null, fileBase: "/ui/staged/3/outputs/1", serveUrl: "/ui/staged/3/outputs/1/serve", canDirectPlay: false,
        });
        await mounted.ready;

        expect(String(vi.mocked(fetch).mock.calls[0][0])).toMatch(/^\/ui\/staged\/3\/outputs\/1\/hls\/0\/probe\?sid=/);
        expect(players[0].loads[0].url).toMatch(/^\/ui\/staged\/3\/outputs\/1\/hls\/0\/playlist\.m3u8\?sid=/);
        mounted.destroy();
        expect(beaconUrls()).toHaveLength(1);
        expect(beaconUrls()[0]).toMatch(/^\/ui\/staged\/3\/outputs\/1\/hls\/0\/stop\?sid=/);
    });

    it("probes the encode before handing its playlist to shaka", async () => {
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, videoCodecParam: "&vcodec=h264", audioIndex: 2, startSeconds: 30,
        });
        await mounted.ready;

        const probe = String(vi.mocked(fetch).mock.calls[0][0]);
        expect(probe).toMatch(/^\/ui\/files\/7\/hls\/2\/probe\?sid=[a-z0-9]+-1&_csrf=test-csrf&vcodec=h264$/);
        expect(players[0].loads[0].url).toMatch(/^\/ui\/files\/7\/hls\/2\/playlist\.m3u8\?sid=[a-z0-9]+-1&_csrf=test-csrf&vcodec=h264$/);
        expect(players[0].loads[0].start).toBe(30);
        expect(players[0].loads[0].mime).toBe("application/vnd.apple.mpegurl");
        mounted.destroy();
    });

    /**
     * Every address that starts ffmpeg carries the page's token, the native fallback's too, so
     * a page on another site that names one starts nothing. A served file needs none.
     */
    it("puts the page's token on every address that transcodes, and none on a served file", async () => {
        delete globalThis.shaka;
        const native = mountVideoPlayer(newHost(), {mediaFileId: 9, serveUrl: "/ui/files/9/serve", canDirectPlay: false});
        await native.ready;
        expect(new URL(native.video.src, "http://localhost").searchParams.get("_csrf")).toBe("test-csrf");
        native.destroy();

        const served = mountVideoPlayer(newHost(), {mediaFileId: 9, serveUrl: "/ui/files/9/serve", canDirectPlay: true});
        await served.ready;
        expect(served.video.getAttribute("src")).toBe("/ui/files/9/serve?play=1");
        served.destroy();
    });

    /**
     * Each player owns its sessions, so tearing one down stops exactly its own and a second
     * player on the same file keeps playing.
     */
    it("tears down two players in one document with no session left running", async () => {
        const first = newHost();
        const second = newHost();

        const a = mountVideoPlayer(first, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        const b = mountVideoPlayer(second, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await Promise.all([a.ready, b.ready]);
        const [sidA, sidB] = [sessionOf(players[0]), sessionOf(players[1])];
        expect(sidA).not.toBe(sidB);

        a.destroy();
        expect(beaconUrls()).toEqual([`/ui/files/7/hls/0/stop?sid=${sidA}`]);
        expect(second.querySelector("video")).not.toBeNull();

        b.destroy();
        a.destroy();
        expect(beaconUrls()).toEqual([`/ui/files/7/hls/0/stop?sid=${sidA}`, `/ui/files/7/hls/0/stop?sid=${sidB}`]);
        expect(document.querySelectorAll(".preview-player-wrap")).toHaveLength(0);
        expect(players.every((player) => player.destroyed)).toBe(true);
    });

    it("stops the sessions of the players still mounted when the page goes away", async () => {
        const gone = mountVideoPlayer(newHost(), {mediaFileId: 3, serveUrl: "/serve", canDirectPlay: false});
        const live = mountVideoPlayer(newHost(), {mediaFileId: 4, serveUrl: "/serve", canDirectPlay: false});
        await Promise.all([gone.ready, live.ready]);
        gone.destroy();
        vi.mocked(postFormBeacon).mockClear();

        window.dispatchEvent(new Event("pagehide"));

        expect(beaconUrls()).toHaveLength(1);
        expect(beaconUrls()[0]).toMatch(/^\/ui\/files\/4\/hls\/0\/stop\?sid=/);
        live.destroy();
        expect(beaconUrls()).toHaveLength(1);
    });

    it("builds nothing when it is destroyed while the runtime loads", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        mounted.destroy();
        await mounted.ready;

        expect(players).toHaveLength(0);
        expect(beaconUrls()).toEqual([]);
    });

    it("switches the audio stream and stops the stream it left", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;
        const firstSid = sessionOf(players[0]);

        await mounted.setAudio(1);

        expect(beaconUrls()).toEqual([`/ui/files/7/hls/0/stop?sid=${firstSid}`]);
        expect(players[0].loads[1].url).toMatch(/^\/ui\/files\/7\/hls\/1\/playlist\.m3u8\?sid=/);
        mounted.destroy();
    });

    it("draws a text track through shaka when it is given by URL", async () => {
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true,
            subtitles: [{kind: "text", url: "/ui/files/9/subtitle-vtt", language: "en", label: "English"}],
        });
        await mounted.ready;

        expect(players[0].textTracks).toEqual([{url: new URL("/ui/files/9/subtitle-vtt", window.location.href).href, language: "en", label: "English"}]);
        expect(players[0].selected.at(-1)).toBe(players[0].textTracks[0]);

        await mounted.setSubtitles([]);
        expect(players[0].selected.at(-1)).toBeNull();
        mounted.destroy();
    });

    /** A preview's After text reaches the player with no file behind it, and can change. */
    it("draws text given as VTT at the bottom and the top, and replaces it", async () => {
        const host = newHost();
        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;
        mounted.video.dispatchEvent(new Event("loadeddata"));
        let now = 12;
        Object.defineProperty(mounted.video, "currentTime", {
            configurable: true,
            get: () => now,
            set: (value) => {
                now = value;
            },
        });

        await mounted.setSubtitles([
            {kind: "text", text: "WEBVTT\n\n00:00:10.000 --> 00:00:14.000\n<i>Who's there?</i>"},
            {kind: "text", text: "1\n00:00:11,000 --> 00:00:13,000\n[door creaks]", position: "top"},
        ]);

        const bottom = /** @type {HTMLElement} */ (host.querySelector(".preview-subtitle-overlay:not(.preview-subtitle-overlay--top)"));
        const top = /** @type {HTMLElement} */ (host.querySelector(".preview-subtitle-overlay--top"));
        expect(bottom.innerHTML).toBe("<i>Who's there?</i>");
        expect(bottom.hidden).toBe(false);
        expect(top.textContent).toBe("[door creaks]");

        mounted.seek(13.5);
        mounted.video.dispatchEvent(new Event("seeked"));
        expect(top.hidden).toBe(true);
        expect(bottom.textContent).toBe("Who's there?");

        await mounted.setSubtitles([{kind: "text", text: "WEBVTT\n\n00:00:13.000 --> 00:00:15.000\nAfter"}]);
        expect(bottom.textContent).toBe("After");
        expect(top.hidden).toBe(true);
        expect(players[0].selected.at(-1)).toBeNull();
        mounted.destroy();
    });

    describe("in the Picture-in-Picture window", () => {
        /** @type {*} */
        let view;
        /** @type {Array<(now: number) => void>} */
        let frames;
        /** @type {ReturnType<typeof mountVideoPlayer>} */
        let mounted;

        /** Opens the window for a player that shows these subtitles. */
        const open = async (subtitles, options = {}) => {
            vi.stubGlobal("ResizeObserver", class {
                observe() {}

                disconnect() {}
            });
            mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles, ...options});
            await mounted.ready;
            mounted.video.dispatchEvent(new Event("loadeddata"));
            ({view, frames} = openPlayerWindow(mounted.root, /** @type {HTMLElement} */ (mounted.root.querySelector(".preview-shaka-host"))));
        };

        afterEach(() => mounted.destroy());

        it("draws the page's own text by the frames of the window, which go on while the page's tab is hidden", async () => {
            const page = [];
            vi.stubGlobal("requestAnimationFrame", (run) => page.push(run));
            vi.stubGlobal("cancelAnimationFrame", () => undefined);
            await open([{kind: "text", text: "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nOne\n\n00:00:02.000 --> 00:00:03.000\nTwo"}]);
            const at = {currentTime: 1.5, paused: false};
            for (const name of ["currentTime", "paused"]) {
                Object.defineProperty(mounted.video, name, {configurable: true, get: () => at[name]});
            }
            page.length = 0;
            frames.splice(0).forEach((run) => run(0));
            const overlay = view.document.querySelector(".preview-subtitle-overlay");
            expect(overlay.textContent).toBe("One");

            at.currentTime = 2.5;
            frames.splice(0).forEach((run) => run(16));
            expect(overlay.textContent).toBe("Two");
            expect(page).toEqual([]);

            // A frame the closed window still owes never comes, so the page takes over.
            view.close();
            at.currentTime = 1.5;
            page.splice(0).forEach((run) => run(32));
            expect(overlay.textContent).toBe("One");
        });

        it("fits the canvas of an ASS track and of an image-based one to each new size of the video", async () => {
            const resize = vi.fn(() => Promise.resolve());
            globalThis.JASSubModule = {default: class {
                ready = Promise.resolve();

                resize = resize;

                destroy() {
                    return Promise.resolve();
                }
            }};
            await open([{kind: "ass", text: "[Script Info]"}]);
            /** @type {*} */ (mounted.video)._bitmapSubRenderer = {destroy: vi.fn(), resize: vi.fn()};
            const bitmap = /** @type {*} */ (mounted.video)._bitmapSubRenderer;

            sizeWatches.at(-1)?.told();

            expect(resize).toHaveBeenCalledTimes(1);
            expect(bitmap.resize).toHaveBeenCalledTimes(1);
        });

        it("stays open while another sound track loads, and closes with the player", async () => {
            await open([]);
            const close = vi.spyOn(view, "close");

            await mounted.setAudio(1);
            expect(players[0].unloads).toEqual([[true, false, true]]);
            expect(close).not.toHaveBeenCalled();

            mounted.destroy();
            expect(close).toHaveBeenCalledTimes(1);
        });
    });

    it("takes the cues off at once when a subtitle of another kind is chosen before the player is there", () => {
        const host = newHost();
        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: []});
        void mounted.setSubtitles([{kind: "text", text: "WEBVTT\n\n00:00:00.000 --> 00:00:15.000\nBefore"}]);
        const bottom = /** @type {HTMLElement} */ (host.querySelector(".preview-subtitle-overlay:not(.preview-subtitle-overlay--top)"));
        expect([bottom.textContent, bottom.hidden, players.length]).toEqual(["Before", false, 0]);

        void mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle/2", format: "pgs"}]);
        expect(bottom.hidden).toBe(true);
        mounted.destroy();
    });

    it("keeps a seek made while a stream loads, which the load would start over", async () => {
        // A load is done before the video has a picture, and then starts it at its own position.
        const firstPicture = (start) => {
            player.video.currentTime = start;
            player.video.dispatchEvent(new Event("seeked"));
            player.video.dispatchEvent(new Event("loadeddata"));
        };
        const player = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay: false, autoplay: false});
        player.seek(317);
        player.play();
        expect(player.currentTime()).toBe(0);
        vi.mocked(HTMLMediaElement.prototype.play).mockClear();
        await player.ready;
        firstPicture(0);

        expect(player.currentTime()).toBe(317);
        expect(player.root.querySelector(".preview-seek-note")?.textContent).toBe("");
        expect(HTMLMediaElement.prototype.play).toHaveBeenCalledTimes(1);

        const switched = player.setAudio(1);
        player.seek(42);
        await switched;
        firstPicture(317);
        expect(player.currentTime()).toBe(42);

        await player.setAudio(0);
        firstPicture(42);
        expect(player.currentTime()).toBe(42);
        player.destroy();
    });

    /**
     * What a person asks of the player while it changes streams, in each way a stream changes. The
     * video is an element whose place and pause the test keeps, because jsdom plays nothing, and
     * taking a stream away sends both back to their start, as a browser does.
     */
    describe("while a stream loads", () => {
        /** @type {*} */
        let player;
        let paused = true;
        const firstPicture = () => {
            player.video.currentTime = players[0].loads.at(-1).start;
            player.video.dispatchEvent(new Event("loadeddata"));
        };
        /** Lets the promises of the steps before a load run. */
        const steps = () => new Promise((resolve) => {
            setTimeout(resolve, 0);
        });
        const burn = [{kind: "burn", trackIndex: 0, profile: "preview"}];

        beforeEach(async () => {
            vi.mocked(HTMLMediaElement.prototype.play).mockImplementation(() => {
                paused = false;
                return Promise.resolve();
            });
            player = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, autoplay: false});
            paused = true;
            Object.defineProperty(player.video, "paused", {configurable: true, get: () => paused});
            await player.ready;
            firstPicture();
            player.video.currentTime = 300;
            const unload = players[0].unload.bind(players[0]);
            players[0].unload = () => {
                player.video.currentTime = 0;
                paused = true;
                return unload();
            };
        });

        afterEach(() => player.destroy());

        it.each([
            ["the sound track changes", () => player.setAudio(1)],
            ["a subtitle is burned in", () => player.setSubtitles(burn)],
        ])("keeps a click made right as %s", async (_name, change) => {
            const changed = change();
            player.seek(600);
            await changed;
            firstPicture();

            expect(player.currentTime()).toBe(600);
        });

        it("keeps the last of several clicks, and a place picked on the time bar", async () => {
            const bar = document.createElement("input");
            bar.className = "shaka-seek-bar";
            bar.type = "range";
            bar.max = "0";
            player.root.querySelector(".preview-shaka-host").appendChild(bar);
            const changed = player.setSubtitles(burn);
            player.seek(42);
            player.seek(600);
            // The bar has no length until the new stream is known, so it names no place yet.
            bar.dispatchEvent(new Event("input", {bubbles: true}));
            await changed;
            firstPicture();
            expect(player.currentTime()).toBe(600);

            const again = player.setSubtitles([]);
            bar.max = "1200";
            bar.value = "90";
            bar.dispatchEvent(new Event("input", {bubbles: true}));
            await again;
            firstPicture();
            // Exactly 90 is where the bar itself left the video, which shaka takes for a start it
            // has to make again.
            expect(player.currentTime()).toBeCloseTo(90, 2);
            expect(player.currentTime()).not.toBe(90);
        });

        it.each([
            ["the sound track", () => player.setAudio(1)],
            ["the burned-in subtitle", () => player.setSubtitles(burn)],
        ])("plays on after a change of %s when it played, and stays paused when it did not", async (_name, change) => {
            await change();
            player.seek(600);
            firstPicture();
            expect(paused).toBe(true);

            player.play();
            await player.setSubtitles([]);
            await player.setAudio(2);
            firstPicture();
            expect(paused).toBe(false);
            expect(player.currentTime()).toBe(600);
        });

        it("keeps the speed a person set, which the browser forgets with the stream", async () => {
            player.video.playbackRate = 1.5;
            const changed = player.setAudio(1);
            await steps();
            player.video.playbackRate = 1;
            await changed;
            firstPicture();
            expect(player.video.playbackRate).toBe(1.5);

            const again = player.setAudio(0);
            await steps();
            player.video.playbackRate = 2;
            await again;
            firstPicture();
            expect(player.video.playbackRate, "a speed picked meanwhile stays").toBe(2);
        });

        it("stays paused when it was paused while the stream loaded, and says whether it plays", async () => {
            player.play();
            expect(player.isPlaying()).toBe(true);
            const changed = player.setAudio(1);
            await steps();
            expect(player.isPlaying(), "it plays on once the stream is there").toBe(true);
            player.pause();
            expect(player.isPlaying()).toBe(false);
            await changed;
            firstPicture();

            expect(paused).toBe(true);
        });

        it("does not start by itself once it was paused before its stream was there", async () => {
            const own = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, autoplay: true});
            own.pause();
            expect(own.isPlaying()).toBe(false);
            vi.mocked(HTMLMediaElement.prototype.play).mockClear();
            await own.ready;
            own.video.dispatchEvent(new Event("loadeddata"));

            expect(HTMLMediaElement.prototype.play).not.toHaveBeenCalled();
            own.destroy();
        });

        it("does not count the start it made by itself once a person paused the video", async () => {
            const own = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, autoplay: true});
            let stopped = true;
            Object.defineProperty(own.video, "paused", {configurable: true, get: () => stopped});
            expect(own.isPlaying(), "it will play once its stream is loaded").toBe(true);
            await own.ready;
            own.video.dispatchEvent(new Event("loadeddata"));
            stopped = true;
            void own.setAudio(1);

            expect(own.isPlaying()).toBe(false);
            own.destroy();
        });

        it("goes on from the same place when a second change comes before the first has loaded", async () => {
            const first = player.setAudio(1);
            await steps();
            const second = player.setAudio(0);
            await Promise.all([first, second]);
            firstPicture();

            expect(players[0].loads.at(-1).url).toMatch(/\/hls\/0\/playlist/);
            expect(player.currentTime()).toBe(300);
        });

        it("leaves the newer stream alone when the one it replaced fails", async () => {
            let refuse = () => undefined;
            const load = players[0].load.bind(players[0]);
            players[0].load = () => {
                players[0].load = load;
                return new Promise((_resolve, reject) => {
                    refuse = () => reject(new Error("LOAD_INTERRUPTED"));
                });
            };
            const first = player.setAudio(1);
            await steps();
            const second = player.setAudio(2);
            await steps();
            const unloads = vi.spyOn(players[0], "unload");
            refuse();
            await Promise.all([first, second]);

            expect(unloads).not.toHaveBeenCalled();
            expect(players[0].loads.at(-1).url).toMatch(/\/hls\/2\/playlist/);
        });

        it("takes a burned-in subtitle out again when it is unchosen before it has loaded", async () => {
            const chosen = player.setSubtitles(burn);
            await steps();
            await player.setSubtitles([]);
            await chosen;

            expect(players[0].loads.at(-1).url).not.toContain("sub=");
            expect(player.subtitleState().burnTrack).toBeNull();
            player.destroy();
            expect(new Set(beaconUrls()).size).toBe(beaconUrls().length);
        });

        it("keeps a click made while the player recovers from a stall", async () => {
            vi.useFakeTimers();
            const stalled = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, autoplay: false});
            await stalled.ready;
            stalled.video.dispatchEvent(new Event("loadeddata"));
            const own = players.at(-1);
            let playing = true;
            Object.defineProperty(stalled.video, "paused", {configurable: true, get: () => !playing});
            stalled.video.currentTime = 300;
            own.unload = () => {
                stalled.video.currentTime = 0;
                playing = false;
                stalled.seek(600);
                return Promise.resolve();
            };
            // The first kick nudges the video, and the second loads the stream again.
            await vi.advanceTimersByTimeAsync(40000);
            vi.useRealTimers();
            expect(own.loads).toHaveLength(2);
            expect(own.loads[1].start).toBeCloseTo(300.1);
            stalled.video.currentTime = own.loads[1].start;
            stalled.video.dispatchEvent(new Event("loadeddata"));

            expect(stalled.currentTime()).toBe(600);
            stalled.destroy();
        });
    });

    it.each([
        [404, "The file changed on disk after the player opened it. Open it again to play it as it is now.", true],
        [503, "The drive that holds the file is not answering.", false],
    ])("says why a stream it loads again after a stall is refused for good, and only then: %s", async (status, message, shown) => {
        vi.useFakeTimers();
        vi.spyOn(console, "warn").mockImplementation(() => undefined);
        const host = newHost();
        const stalled = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false, autoplay: false});
        await stalled.ready;
        stalled.video.dispatchEvent(new Event("loadeddata"));
        Object.defineProperty(stalled.video, "paused", {configurable: true, get: () => false});
        stalled.video.currentTime = 300;
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: false, status, json: () => Promise.resolve({ok: false, error: {code: "not_found", message}})})));

        // The first kick nudges the video, and the second loads the stream again.
        await vi.advanceTimersByTimeAsync(40000);
        vi.useRealTimers();

        expect(host.querySelector(".empty-state--error")?.textContent?.includes(message) ?? false).toBe(shown);
        stalled.destroy();
    });

    it("tells the person when shaka jumped away from the time they asked for, over HLS alone", async () => {
        for (const canDirectPlay of [false, true]) {
            const player = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/ui/files/7/serve", canDirectPlay});
            await player.ready;
            player.video.dispatchEvent(new Event("loadeddata"));
            player.video.dispatchEvent(new Event("canplay"));
            player.seek(81);
            player.video.dispatchEvent(new Event("seeking"));
            player.video.currentTime = 106;
            players.at(-1).listeners.gapjumped();
            player.video.dispatchEvent(new Event("seeking"));
            player.video.dispatchEvent(new Event("seeked"));

            expect(player.root.querySelector(".preview-seek-note")?.textContent).toBe(
                canDirectPlay ? "" : "This video can only start at certain points, so it plays from 1:46 instead of 1:21.",
            );
            player.destroy();
        }
    });

    it("reports the playhead to a listener until it unsubscribes", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;
        const times = [];
        const stop = mounted.onTimeUpdate((time) => times.push(time));

        mounted.video.dispatchEvent(new Event("timeupdate"));
        stop();
        mounted.video.dispatchEvent(new Event("timeupdate"));

        expect(times).toEqual([mounted.currentTime()]);
        mounted.destroy();
    });

    it("shows the words of an ASS script where its renderer is missing, throws, or cannot start", async () => {
        const text = "[Events]\nDialogue: 0,0:00:00.00,0:00:09.00,Default,,0,0,0,,{\\i1}Hush{\\i0} now\n";
        vi.spyOn(console, "error").mockImplementation(() => {});
        vi.spyOn(console, "warn").mockImplementation(() => {});
        const renderers = [
            undefined,
            class {
                constructor() {
                    throw new Error("no canvas");
                }
            },
            class {
                ready = Promise.reject(new Error("no WebAssembly"));

                destroy() {
                    return Promise.resolve();
                }
            },
        ];
        for (const renderer of renderers) {
            globalThis.JASSubModule = renderer && {default: renderer};
            const host = newHost();
            const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: [{kind: "ass", text}]});
            await mounted.ready;
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(host.querySelector(".preview-subtitle-overlay")?.textContent).toBe("Hush now");
            mounted.destroy();
        }
    });

    it("hands an ASS script given as text to JASSUB", async () => {
        const options = [];
        globalThis.JASSubModule = {
            default: class {
                constructor(opts) {
                    options.push(opts);
                    this._canvas = null;
                    this.ready = Promise.resolve();
                }

                destroy() {
                    return Promise.resolve();
                }
            },
        };
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: [{kind: "ass", text: "[Script Info]"}],
        });
        await mounted.ready;

        expect(options).toHaveLength(1);
        expect(options[0].subContent).toBe("[Script Info]");
        expect(options[0].subUrl).toBeUndefined();
        expect(options[0].workerUrl).toBe("/assets/js/jassub-worker-bundle.js");
        mounted.destroy();
    });

    it("loads every file of JASSUB at the address the layout published, so no two versions mix", async () => {
        const options = [];
        globalThis.JASSubModule = {
            default: class {
                constructor(opts) {
                    options.push(opts);
                    this._canvas = null;
                    this.ready = Promise.resolve();
                }

                destroy() {
                    return Promise.resolve();
                }
            },
        };
        const before = window.mediaUiBootstrap;
        const jassub = {workerUrl: "/w?v=1", wasmUrl: "/a?v=2", wasmWorkerUrl: "/b?v=3", modernWasmUrl: "/c?v=4", modernWasmWorkerUrl: "/d?v=5", fontUrl: "/f?v=6"};
        window.mediaUiBootstrap = {...before, playerAssets: {styles: [], scripts: [], jassub}};
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: [{kind: "ass", text: "[Script Info]"}],
        });
        await mounted.ready;
        window.mediaUiBootstrap = before;

        const {fontUrl, ...files} = jassub;
        expect(options[0]).toMatchObject(files);
        expect(options[0].availableFonts).toEqual({"liberation sans": fontUrl});
        mounted.destroy();
    });

    it("gives up a live edit the renderer refuses, so the caller mounts the text again", async () => {
        globalThis.JASSubModule = {
            default: class {
                constructor() {
                    this._canvas = null;
                    this.ready = Promise.resolve();
                    this.renderer = {setTrack: () => Promise.reject(new Error("not a valid track"))};
                }

                resize() {
                    return Promise.resolve();
                }

                destroy() {
                    return Promise.resolve();
                }
            },
        };
        const mounted = mountVideoPlayer(newHost(), {
            mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: [{kind: "ass", text: "[Script Info]"}],
        });
        await mounted.ready;

        await expect(mounted.replaceAssText("[Script Info]\n; ")).resolves.toBe(false);
        mounted.destroy();
    });

    it("gives up a live edit of an ASS text that another subtitle replaced while it was drawn, refused or not", async () => {
        const refused = vi.spyOn(console, "warn").mockImplementation(() => {});
        for (const end of ["resolve", "reject"]) {
            /** @type {() => void} */
            let drawn = () => {};
            globalThis.JASSubModule = {
                default: class {
                    constructor() {
                        this._canvas = null;
                        this.ready = Promise.resolve();
                        this.renderer = {setTrack: () => new Promise((resolve, reject) => {
                            drawn = () => (end === "resolve" ? resolve(undefined) : reject(new Error("the renderer is gone")));
                        })};
                    }

                    resize() {
                        return Promise.resolve();
                    }

                    destroy() {
                        return Promise.resolve();
                    }
                },
            };
            const mounted = mountVideoPlayer(newHost(), {
                mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true, subtitles: [{kind: "ass", text: "[Script Info]"}],
            });
            await mounted.ready;
            const edited = mounted.replaceAssText("[Script Info]\n; ");
            await mounted.setSubtitles([]);
            drawn();

            await expect(edited, end).resolves.toBe(false);
            mounted.destroy();
        }
        expect(refused, "nothing is wrong with the text").not.toHaveBeenCalled();
        refused.mockRestore();
    });

    /** libbitsub chooses its reader by the file name, so a Matroska stream named .sup reads as PGS. */
    it("hands the bitmap renderer the stream's file name", async () => {
        const create = vi.fn(() => Promise.resolve({destroy: vi.fn()}));
        window.BitmapSubtitleRendererFactory = {create};
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;

        await mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle?track=0&format=mks", fileName: "track.mks"}]);

        expect(create).toHaveBeenCalledTimes(1);
        expect(create.mock.calls[0][0].sourceUrl).toBe("/ui/files/7/embedded-subtitle?track=0&format=mks");
        expect(create.mock.calls[0][0].subtitleTrack.filename).toBe("track.mks");
        mounted.destroy();
        delete window.BitmapSubtitleRendererFactory;
    });

    /**
     * A track chosen while the one before it is still loading replaces it: the renderer of the
     * earlier choice is destroyed whenever it finishes loading, so only the last choice draws.
     */
    it("keeps only the renderer of the last track chosen when two choices load at once", async () => {
        /** @type {Array<{resolve: (value: any) => void, renderer: {destroy: any}}>} */
        const loads = [];
        window.BitmapSubtitleRendererFactory = {create: vi.fn(() => new Promise((resolve) => {
            loads.push({resolve, renderer: {destroy: vi.fn()}});
        }))};
        const host = newHost();
        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;

        const first = mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle?track=1&format=sup", fileName: "track.sup"}]);
        await vi.waitFor(() => expect(loads).toHaveLength(1));
        const second = mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle?track=0&format=mks", fileName: "track.mks"}]);
        await vi.waitFor(() => expect(loads).toHaveLength(2));
        loads[1].resolve(loads[1].renderer);
        await second;
        loads[0].resolve(loads[0].renderer);
        await first;

        const video = /** @type {any} */ (host.querySelector("video"));
        expect(loads[0].renderer.destroy).toHaveBeenCalled();
        expect(loads[1].renderer.destroy).not.toHaveBeenCalled();
        expect(video._bitmapSubRenderer).toBe(loads[1].renderer);
        mounted.destroy();
        expect(loads[1].renderer.destroy).toHaveBeenCalled();
        delete window.BitmapSubtitleRendererFactory;
    });

    /** A renderer that finishes loading after the player closed is destroyed, so it draws on nothing. */
    it("destroys a bitmap renderer that finishes loading after the player closed", async () => {
        /** @type {(value: any) => void} */
        let finish = () => {};
        const renderer = {destroy: vi.fn()};
        window.BitmapSubtitleRendererFactory = {create: vi.fn(() => new Promise((resolve) => {
            finish = resolve;
        }))};
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;

        const shown = mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle?track=0&format=mks", fileName: "track.mks"}]);
        await vi.waitFor(() => expect(window.BitmapSubtitleRendererFactory.create).toHaveBeenCalledTimes(1));
        mounted.destroy();
        finish(renderer);
        await shown;

        expect(renderer.destroy).toHaveBeenCalled();
        delete window.BitmapSubtitleRendererFactory;
    });

    /** The badge shows the renderer's error, and a burn-in draws what the browser cannot. */
    it("reports why the bitmap renderer failed and suggests a burn-in", async () => {
        window.BitmapSubtitleRendererFactory = {create: vi.fn(() => Promise.reject(new Error("The subtitle track holds no picture that this browser can read.")))};
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;

        await mounted.setSubtitles([{kind: "bitmap", url: "/ui/files/7/embedded-subtitle?track=0&format=pes", fileName: "track.dvb"}]);

        expect(mounted.subtitleState().bitmapActive).toBe(false);
        expect(mounted.subtitleState().bitmapError).toBe("This browser could not draw the subtitles. "
            + "The subtitle track holds no picture that this browser can read. "
            + "Choose Burn in at 480p or Burn in at Full Quality instead.");
        mounted.destroy();
        delete window.BitmapSubtitleRendererFactory;
    });

    it("reloads the stream with a burned-in track and reports it", async () => {
        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: true});
        await mounted.ready;

        await mounted.setSubtitles([{kind: "burn", trackIndex: 3, profile: "preview"}]);

        expect(players[0].loads[1].url).toMatch(/^\/ui\/files\/7\/hls\/0\/playlist\.m3u8\?sid=[a-z0-9]+-1&_csrf=test-csrf&sub=3&burn=preview$/);
        expect(mounted.subtitleState()).toEqual({burnTrack: 3, burnProfile: "preview", bitmapActive: false, bitmapError: ""});

        await mounted.setSubtitles([]);
        expect(players[0].loads[2].url).toBe("/serve?play=1");
        expect(beaconUrls()).toHaveLength(1);
        expect(beaconUrls()[0]).toMatch(/&sub=3&burn=preview$/);
        expect(mounted.subtitleState().burnTrack).toBeNull();
        mounted.destroy();
    });

    it.each([
        ["the stream's own refusal", {ok: false, error: {code: "transcode_failed", message: "Transcode timed out."}}, "Transcode timed out."],
        ["a token the page could not renew", {ok: false, error: "This request could not be verified.", code: "csrf"}, "This request could not be verified."],
        ["an answer that gives no reason", {}, "Transcode failed (HTTP 503)"],
    ])("shows why the stream failed rather than throwing: %s", async (_name, body, message) => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: false, status: 503, json: () => Promise.resolve(body)})));
        vi.spyOn(console, "warn").mockImplementation(() => undefined);
        const host = newHost();

        const mounted = mountVideoPlayer(host, {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;

        expect(host.querySelector(".empty-state--error")?.textContent).toContain(message);
        mounted.destroy();
    });

    it("asks for the playlist with the token the probe renewed", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => {
            vi.mocked(csrfToken).mockReturnValue("renewed");
            return {ok: true, json: async () => ({}), text: async () => ""};
        }));

        const mounted = mountVideoPlayer(newHost(), {mediaFileId: 7, serveUrl: "/serve", canDirectPlay: false});
        await mounted.ready;

        expect(new URL(players[0].loads[0].url, "http://localhost").searchParams.get("_csrf")).toBe("renewed");
        mounted.destroy();
        vi.mocked(csrfToken).mockReturnValue("test-csrf");
    });
});

/**
 * A stand-in for shaka that takes one segment at a time: the answer passes the response filter, its
 * pictures join the buffer, and the player says the segment was taken.
 */
describe("the real end of a converted stream", () => {
    /** @type {*} */
    let media;
    /** @type {Array<[number, number]>} */
    let ranges;
    /** @type {(segment: {startTime: number, endTime: number}, holds: [number, number], isLast?: boolean, isEarlier?: boolean) => void} */
    let take;
    const moved = vi.fn();

    beforeEach(() => {
        ranges = [];
        moved.mockClear();
        media = {currentTime: 0, buffered: {
            get length() {
                return ranges.length;
            },
            start: (/** @type {number} */ at) => ranges[at][0],
            end: (/** @type {number} */ at) => ranges[at][1],
        }};
        let filter = /** @type {(...args: *[]) => void} */ (() => undefined);
        const listeners = /** @type {Record<string, (event: *) => void>} */ ({});
        watchStreamEnd({
            getNetworkingEngine: () => ({registerResponseFilter: (/** @type {*} */ given) => {
                filter = given;
            }}),
            addEventListener: (/** @type {string} */ name, /** @type {*} */ listener) => {
                listeners[name] = listener;
            },
        }, media, moved);
        take = (segment, holds, isLast = false, isEarlier = false) => {
            filter(1, {headers: {...(isLast ? {"x-tabularr-last-segment": "1"} : {}), ...(isEarlier ? {"x-tabularr-earlier-segment": "1"} : {})}}, {segment});
            ranges = [holds];
            listeners.segmentappended({start: segment.startTime, end: segment.endTime});
        };
    });

    it("ends the stream after the segment the server marks, and after no other", () => {
        const middle = {startTime: 1180, endTime: 1184};
        const last = {startTime: 1184, endTime: 1188};

        take(middle, [1150, 1196]);
        take(last, [1150, 1200], true);

        expect(middle.endTime).toBe(1184);
        expect(last.endTime).toBe(Infinity);
    });

    it("leaves a seek that found its picture where it is", () => {
        media.currentTime = 1190;

        take({startTime: 1184, endTime: 1188}, [1150, 1200], true);

        expect(media.currentTime).toBe(1190);
        expect(moved).not.toHaveBeenCalled();
    });

    it("takes a seek past the end back to the first picture before it, and says it was its own move", () => {
        media.currentTime = 1225;

        take({startTime: 1216, endTime: 1220}, [1150, 1184]);
        expect(media.currentTime).toBe(1225);
        take({startTime: 1220, endTime: 1224}, [1184, 1200], true);

        expect(media.currentTime).toBe(1184);
        expect(moved).toHaveBeenCalledTimes(1);
        expect(moved).toHaveBeenCalledWith("end");
    });

    it("takes a seek past what has been copied back to the newest part, and keeps the stream open", () => {
        media.currentTime = 600;
        const newest = {startTime: 600, endTime: 604};

        take(newest, [160, 170], false, true);

        expect(media.currentTime).toBe(160);
        expect(moved).toHaveBeenCalledTimes(1);
        expect(moved).toHaveBeenCalledWith("copying");
        expect(newest.endTime).toBe(604);
        media.currentTime = 900;
        take({startTime: 900, endTime: 904}, [160, 500]);
        expect(media.currentTime).toBe(900);
    });

    it("goes on past a segment that was the last one before another seek and is not now", () => {
        const segment = {startTime: 1184, endTime: 1188};
        take(segment, [1184, 1200], true);

        take(segment, [1150, 1184], true);
        take(segment, [1140, 1184]);

        expect(segment.endTime).toBe(1188);
    });
});
