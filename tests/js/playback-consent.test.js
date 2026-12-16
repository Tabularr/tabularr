/**
 * Tests for playback-consent.js: the conversion preferences, the consent prompt and the
 * direct-play decision a player's caller makes before it mounts.
 *
 * Mirrors: web/assets/js/app/playback-consent.js
 */

import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';

// The consent dialog's "remember my answer" is the only network call this module makes,
// and it is the thing worth asserting about it, so the transport is replaced wholesale.
vi.mock('app/csrf', () => ({
    csrfToken: () => 'test-csrf',
    postForm: vi.fn(() => Promise.resolve({ ok: true })),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ ok: true })),
}));

import { postForm } from 'app/csrf';
import {
    decideVideoPlayback,
    friendlyVideoCodecLabel,
    requestVideoTranscodeConsent,
    transcodeResolutionPreference,
    transcodeUrlParams,
    videoTranscodePreference,
} from 'app/playback-consent';

// The conversion consent gate

describe('the conversion preferences the layout publishes', () => {
    beforeEach(() => {
        window.mediaUiBootstrap.player = {};
    });

    describe('videoTranscodePreference()', () => {
        it.each(['always', 'never'])('passes through the stored answer %s', (mode) => {
            window.mediaUiBootstrap.player = { videoTranscode: mode };

            expect(videoTranscodePreference()).toBe(mode);
        });

        /**
         * Everything unrecognized has to land on "ask", and this is the direction
         * that matters: the failure mode of guessing wrong is a server quietly starting a
         * full-rate video encode nobody agreed to. A hand-edited row, a settings bundle
         * from a newer version, or a page rendered before the key existed all arrive
         * looking exactly like this.
         */
        it.each([undefined, '', 'ASK', 'yes', 'true', '1', null])(
            'falls back to asking for %s',
            (stored) => {
                window.mediaUiBootstrap.player = { videoTranscode: stored };

                expect(videoTranscodePreference()).toBe('ask');
            },
        );

        it('falls back to asking when the layout published no player object at all', () => {
            delete window.mediaUiBootstrap.player;

            expect(videoTranscodePreference()).toBe('ask');
        });
    });

    describe('transcodeResolutionPreference()', () => {
        it.each(['source', '1080p', '720p', '480p'])('passes through the stored cap %s', (value) => {
            window.mediaUiBootstrap.player = { transcodeResolution: value };

            expect(transcodeResolutionPreference()).toBe(value);
        });

        /**
         * Unrecognized means "do not shrink it", never a guessed size: a wrong guess
         * degrades every conversion on the install, with nothing on screen to say why.
         */
        it.each([undefined, '', '2160p', '720', 'medium'])('falls back to source for %s', (value) => {
            window.mediaUiBootstrap.player = { transcodeResolution: value };

            expect(transcodeResolutionPreference()).toBe('source');
        });
    });
});

describe('transcodeUrlParams()', () => {
    /**
     * `source` must send no `vres` at all. The server keys an HLS session directory on
     * these parameters, so a redundant one would move every full-size conversion into a
     * different directory than the URLs already issued for it point at.
     */
    it('sends no size parameter for a source-resolution conversion', () => {
        expect(transcodeUrlParams('source')).toBe('&vcodec=h264');
    });

    it.each(['1080p', '720p', '480p'])('carries the cap %s alongside the codec', (value) => {
        expect(transcodeUrlParams(value)).toBe('&vcodec=h264&vres=' + value);
    });
});

describe('friendlyVideoCodecLabel()', () => {
    it.each([
        ['HEVC', 'H.265 (HEVC)'],
        ['hevc', 'H.265 (HEVC)'],
        ['H.265', 'H.265 (HEVC)'],
        ['AV1', 'AV1'],
        ['VP9', 'VP9'],
    ])('calls %s by the name a person would recognize', (codec, expected) => {
        expect(friendlyVideoCodecLabel(codec)).toBe(expected);
    });

    /** The label lands mid-sentence ("cannot play ... video"), so the gap has to read. */
    it.each([null, undefined, ''])('degrades to a usable word for %s', (codec) => {
        expect(friendlyVideoCodecLabel(codec)).toBe('this');
    });
});

describe('requestVideoTranscodeConsent()', () => {
    beforeEach(() => {
        vi.mocked(postForm).mockClear();
        window.mediaUiBootstrap.player = {};
    });

    /** A modal body carrying a sentinel, so "rendered nothing" is observable. */
    function bodyWithSentinel() {
        const body = document.createElement('div');
        body.innerHTML = '<p>untouched</p>';

        return body;
    }

    /**
     * A remembered answer must not put a dialog on screen in EITHER direction.
     *
     * Checking "remember" is a request to stop being interrupted; rendering the prompt and
     * auto-answering it would flash up the very thing they asked never to see again. And
     * "never" has to be as silent as "always" -- it is a standing decision, not an error.
     */
    it('answers "always" without rendering anything', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'always', transcodeResolution: '720p' };
        const body = bodyWithSentinel();

        const answer = await requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');

        expect(answer).toEqual({ decision: 'granted', resolution: '720p' });
        expect(body.innerHTML).toBe('<p>untouched</p>');
    });

    it('answers "never" without rendering anything', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'never', transcodeResolution: 'source' };
        const body = bodyWithSentinel();

        const answer = await requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');

        expect(answer).toEqual({ decision: 'declined', resolution: 'source' });
        expect(body.innerHTML).toBe('<p>untouched</p>');
    });

    it('renders the prompt when the install has not decided', () => {
        const body = document.createElement('div');

        void requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');

        expect(body.querySelector('.preview-consent')).not.toBeNull();
        expect(body.querySelector('.preview-consent-accept')).not.toBeNull();
        expect(body.querySelector('.preview-consent-decline')).not.toBeNull();
        expect(body.textContent).toContain('H.265 (HEVC)');
    });

    it('draws a ghost Do Not Convert, then one solid Convert and Play', () => {
        const body = document.createElement('div');

        void requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');

        const row = [...body.querySelectorAll('.preview-consent-actions .btn')]
            .map((button) => [button.textContent.trim(), [...button.classList].filter((name) => name.startsWith('btn--'))]);
        expect(row).toEqual([
            ['Do Not Convert', ['btn--ghost']],
            ['Convert and Play', ['btn--primary']],
        ]);
    });

    /**
     * Closing the modal has to SETTLE the promise, not orphan it.
     *
     * openVideoPreviewModal awaits this before it does anything else, so a promise left
     * pending when someone closes the preview strands that call frame -- and with it the
     * abort controller and the mediainfo it holds -- for the life of the page.
     */
    it('resolves as declined when the modal closes underneath it', async () => {
        const body = document.createElement('div');
        const abort = new AbortController();
        window.mediaUiBootstrap.player = { transcodeResolution: '480p' };

        const pending = requestVideoTranscodeConsent(body, abort, 'AV1');
        abort.abort();

        expect(await pending).toEqual({ decision: 'declined', resolution: '480p' });
    });

    it('resolves as granted when the conversion is accepted', async () => {
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-accept').click();

        expect(await pending).toEqual({ decision: 'granted', resolution: 'source' });
    });

    it('resolves as declined when the conversion is refused', async () => {
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-decline').click();

        expect(await pending).toEqual({ decision: 'declined', resolution: 'source' });
    });

    /**
     * "Remember" has to keep the SIZE as well as the answer.
     *
     * The size picker sits in the same dialog as the checkbox, so remembering "always
     * convert" while forgetting "at 480p" would start doing the expensive thing at full
     * size -- an answer nobody gave, assembled out of two they did.
     */
    it('stores both the answer and the chosen size when asked to remember', async () => {
        window.mediaUiBootstrap.player = { transcodeResolution: '480p' };
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-remember-input').checked = true;
        body.querySelector('.preview-consent-accept').click();
        await pending;

        expect(postForm).toHaveBeenCalledWith(
            '/ui/player/video-transcode',
            { mode: 'always', resolution: '480p' },
        );
    });

    it('remembers a refusal as "never"', async () => {
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-remember-input').checked = true;
        body.querySelector('.preview-consent-decline').click();
        await pending;

        expect(postForm).toHaveBeenCalledWith(
            '/ui/player/video-transcode',
            { mode: 'never', resolution: 'source' },
        );
    });

    /** An un-checked box stores nothing: that answer was about this file, once. */
    it('writes nothing when the box is left alone', async () => {
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-accept').click();
        await pending;

        expect(postForm).not.toHaveBeenCalled();
    });

    /**
     * The answer is applied to the in-page bootstrap synchronously, because the next
     * preview can be opened long before the POST lands -- and being asked again straight
     * after checking "remember" reads as the box not working.
     */
    it('applies the remembered answer in-page without waiting for the write', async () => {
        const body = document.createElement('div');

        const pending = requestVideoTranscodeConsent(body, new AbortController(), 'H.265 (HEVC)');
        body.querySelector('.preview-consent-remember-input').checked = true;
        body.querySelector('.preview-consent-accept').click();
        await pending;

        expect(videoTranscodePreference()).toBe('always');
    });
});

describe('decideVideoPlayback()', () => {
    /** A host attached to the document, which the decision checks after a prompt. */
    function host() {
        const element = document.createElement('div');
        document.body.appendChild(element);

        return element;
    }

    /** A browser whose MediaSource decodes no video type, as one without an HEVC decoder. */
    function undecodableVideo() {
        vi.stubGlobal('MediaSource', { isTypeSupported: () => false });
    }

    beforeEach(() => {
        document.body.innerHTML = '';
        window.mediaUiBootstrap.player = {};
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('plays a file with one decodable audio stream directly', async () => {
        const decision = await decideVideoPlayback(host(), new AbortController(), {
            audio_tracks: [{ index: 1, is_default: true }], needs_transcode: false, video_mime: null,
        });

        expect(decision).toMatchObject({ outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 1, videoPlayable: true });
    });

    it('streams over HLS when the audio needs converting or there is more than one audio stream', async () => {
        const converted = await decideVideoPlayback(host(), new AbortController(), {
            audio_tracks: [{ index: 1 }], needs_transcode: true,
        });
        const twoStreams = await decideVideoPlayback(host(), new AbortController(), {
            audio_tracks: [{ index: 1 }, { index: 2, is_default: true }], needs_transcode: false,
        });

        expect(converted.canDirectPlay).toBe(false);
        expect(twoStreams).toMatchObject({ canDirectPlay: false, audioIndex: 2 });
    });

    it('streams a file whose clock starts far from 0, which a browser would play on that clock', async () => {
        const info = { audio_tracks: [{ index: 1 }], needs_transcode: false, video_mime: null };

        const late = await decideVideoPlayback(host(), new AbortController(), { ...info, starts_far_from_zero: true });
        const near = await decideVideoPlayback(host(), new AbortController(), { ...info, starts_far_from_zero: false });

        expect(late).toMatchObject({ outcome: 'play', canDirectPlay: false, videoCodecParam: '' });
        expect(near.canDirectPlay).toBe(true);
    });

    it('streams over HLS when the browser cannot open the container, as Safari with Matroska', async () => {
        const canPlayType = vi.spyOn(HTMLMediaElement.prototype, 'canPlayType')
            .mockImplementation((type) => (type === 'video/x-matroska' ? '' : 'maybe'));
        const info = { audio_tracks: [{ index: 1 }], needs_transcode: false, video_mime: null };

        const mkv = await decideVideoPlayback(host(), new AbortController(), { ...info, container_mime: 'video/x-matroska' });
        const mp4 = await decideVideoPlayback(host(), new AbortController(), { ...info, container_mime: 'video/mp4' });
        const forced = await decideVideoPlayback(host(), new AbortController(), { ...info, container_mime: 'video/x-matroska' }, { forceDirectPlay: true });
        canPlayType.mockRestore();

        expect(mkv).toMatchObject({ outcome: 'play', canDirectPlay: false, containerPlayable: false, videoPlayable: true, videoCodecParam: '' });
        expect(mp4).toMatchObject({ canDirectPlay: true, containerPlayable: true });
        expect(forced).toMatchObject({ canDirectPlay: true, containerPlayable: false });
    });

    it('plays a MOV directly where the browser opens MP4, as Chrome does though it refuses QuickTime', async () => {
        const canPlayType = vi.spyOn(HTMLMediaElement.prototype, 'canPlayType')
            .mockImplementation((type) => (type === 'video/mp4' ? 'maybe' : ''));
        const info = { audio_tracks: [{ index: 1 }], needs_transcode: false, video_mime: null };

        const mov = await decideVideoPlayback(host(), new AbortController(), { ...info, container_mime: 'video/quicktime' });
        const avi = await decideVideoPlayback(host(), new AbortController(), { ...info, container_mime: 'video/x-msvideo' });
        canPlayType.mockRestore();

        expect(mov).toMatchObject({ canDirectPlay: true, containerPlayable: true });
        expect(avi).toMatchObject({ canDirectPlay: false, containerPlayable: false });
    });

    it('treats a missing container type as no opinion and plays directly', async () => {
        const canPlayType = vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('');

        const decision = await decideVideoPlayback(host(), new AbortController(), {
            audio_tracks: [{ index: 1 }], needs_transcode: false, container_mime: null,
        });
        canPlayType.mockRestore();

        expect(decision).toMatchObject({ canDirectPlay: true, containerPlayable: true });
    });

    it('treats a missing mediainfo answer as a playable file with no audio to choose', async () => {
        const decision = await decideVideoPlayback(host(), new AbortController(), null);

        expect(decision).toMatchObject({ outcome: 'play', canDirectPlay: true, audioIndex: 0, codecLabel: 'this' });
    });

    it('converts a video the browser cannot decode once the install always allows it', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'always', transcodeResolution: '720p' };
        undecodableVideo();

        const decision = await decideVideoPlayback(host(), new AbortController(), {
            audio_tracks: [{ index: 1 }], video_mime: 'video/mp4; codecs="hvc1"', video_codec: 'HEVC',
        });

        expect(decision).toMatchObject({
            outcome: 'play', videoPlayable: false, canDirectPlay: false,
            videoCodecParam: '&vcodec=h264&vres=720p', codecLabel: 'H.265 (HEVC)',
        });
    });

    it('draws the declined panel and offers a one-time conversion when the install never converts', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'never', transcodeResolution: '480p' };
        undecodableVideo();
        const element = host();
        const onConvertOnce = vi.fn();

        const decision = await decideVideoPlayback(element, new AbortController(), {
            video_mime: 'video/mp4; codecs="av01"', video_codec: 'AV1',
        }, { onConvertOnce });
        const accept = element.querySelector('.preview-consent-accept');
        expect(accept.classList.contains('btn--primary')).toBe(true);
        accept.click();

        expect(decision.outcome).toBe('declined');
        expect(element.textContent).toContain('Not converting AV1 video');
        expect(onConvertOnce).toHaveBeenCalledWith('480p');
    });

    // The browser decodes the video, and the AVI file gives the server no way to copy it.
    const aviWithBFrames = {
        audio_tracks: [{ index: 1 }], video_mime: 'video/mp4; codecs="avc1.640028"', video_codec: 'AVC',
        container_mime: 'video/x-msvideo', needs_video_encode: true,
    };

    it('converts a video its container cannot stream, though the browser decodes it', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'always', transcodeResolution: '1080p' };
        const canPlayType = vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('');

        const converted = await decideVideoPlayback(host(), new AbortController(), aviWithBFrames);
        const copied = await decideVideoPlayback(host(), new AbortController(), { ...aviWithBFrames, needs_video_encode: false });
        canPlayType.mockRestore();

        expect(converted).toMatchObject({ outcome: 'play', videoPlayable: true, containerNeedsEncode: true, canDirectPlay: false, videoCodecParam: '&vcodec=h264&vres=1080p' });
        expect(copied).toMatchObject({ canDirectPlay: false, videoCodecParam: '' });
    });

    it('asks first and names the AVI file as the reason, not the browser', async () => {
        window.mediaUiBootstrap.player = { videoTranscode: 'ask', transcodeResolution: 'source' };
        const canPlayType = vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('');
        const element = host();

        const pending = decideVideoPlayback(element, new AbortController(), aviWithBFrames);
        expect(element.querySelector('.preview-consent-title').textContent).toBe('A browser cannot play this video from an AVI file');
        element.querySelector('.preview-consent-decline').click();
        const decision = await pending;
        canPlayType.mockRestore();

        expect(decision.outcome).toBe('declined');
        expect(element.textContent).toContain('A browser cannot play it from an AVI file');
        expect(element.textContent).not.toContain('no decoder');
    });

    it('skips the question for forced direct play and after a one-time consent', async () => {
        undecodableVideo();
        const info = { audio_tracks: [{ index: 0 }], video_mime: 'video/mp4; codecs="hvc1"' };

        const forced = await decideVideoPlayback(host(), new AbortController(), info, { forceDirectPlay: true });
        const once = await decideVideoPlayback(host(), new AbortController(), info, { forceTranscodeConsent: true, forceTranscodeResolution: '1080p' });

        expect(forced).toMatchObject({ outcome: 'play', canDirectPlay: true, videoPlayable: false });
        expect(once).toMatchObject({ outcome: 'play', canDirectPlay: false, videoCodecParam: '&vcodec=h264&vres=1080p' });
    });

    it('reports closed when the host goes away while the prompt is open', async () => {
        undecodableVideo();
        const abort = new AbortController();

        const pending = decideVideoPlayback(host(), abort, { video_mime: 'video/mp4; codecs="hvc1"' });
        abort.abort();
        const decision = await pending;

        expect(decision.outcome).toBe('closed');
    });
});
