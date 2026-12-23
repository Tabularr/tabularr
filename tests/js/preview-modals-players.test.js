/**
 * Tests for preview-modals.js: the addresses each player opens a file through.
 *
 * The Media page, the Trash page, the task monitor, and the Staged Files page open a video or an
 * audio file through one of four kinds of route: a library row, a trashed version by its row, a
 * trash copy by its copy id, and a staged output by its row and index. Each player reads the
 * file's embedded subtitles, converts what the browser cannot decode, and stops its conversion
 * through the routes of its own kind, never through a library row it does not have.
 *
 * Mirrors: web/assets/js/app/preview-modals.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/csrf', () => ({
    csrfToken: () => 'test-csrf',
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ok: true})),
}));
vi.mock('app/task-picker', () => ({setActionsStatus: vi.fn()}));
vi.mock('app/player-runtime', async (original) => ({...await original(), ensurePlayerRuntime: vi.fn(() => Promise.resolve())}));
// The player itself is app/player-mount's, whose own tests cover how it plays. Here it records
// what the preview asked of it.
vi.mock('app/player-mount', () => ({
    mountVideoPlayer: vi.fn(() => ({
        ready: Promise.resolve(),
        setAudio: vi.fn(() => Promise.resolve()),
        setSubtitles: vi.fn(() => Promise.resolve()),
        subtitleState: () => ({burnTrack: null, burnProfile: null, bitmapActive: false, bitmapError: ''}),
        destroy: vi.fn(),
    })),
    playbackTokenParam: () => '&_csrf=test-csrf',
}));
// The decision is app/playback-consent's. Here the file always plays, converted when the test
// says the browser cannot decode it.
vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn((host, abort, info) => Promise.resolve({
        outcome: 'play',
        videoPlayable: true,
        containerPlayable: true,
        codecLabel: 'H.264',
        videoCodecParam: '',
        canDirectPlay: !(info?.needs_transcode ?? false),
        audioIndex: 0,
    })),
}));
vi.mock('app/audio-conversion', () => ({
    convertAudioInto: vi.fn(() => ({ready: Promise.resolve(true), failure: () => '', destroy: vi.fn()})),
}));

import {mountVideoPlayer} from 'app/player-mount';
import {decideVideoPlayback} from 'app/playback-consent';
import {convertAudioInto} from 'app/audio-conversion';
import {
    closePreviewModal,
    openPreviewModal,
    openStagedOutputPreview,
    openTrashedVersionPreviewModal,
    openTrashPreviewModal,
} from 'app/preview-modals';

/** A video with an SRT and a PGS track and AC-3 audio, as MediaInfo reports it. */
const VIDEO_INFO = {
    duration_seconds: 60,
    needs_transcode: true,
    audio_tracks: [{index: 0, format: 'AC-3', needs_transcode: true, channels: 6}],
    text_tracks: [
        {index: 0, label: 'English', language: 'en', format: 'UTF-8', display_format: 'SRT', is_default: true},
        {index: 1, label: 'English', language: 'en', format: 'PGS', is_bitmap: true},
    ],
};

/** An audio file in DTS, which no browser decodes. */
const DTS_INFO = {
    duration_seconds: 184,
    needs_transcode: true,
    audio_tracks: [{index: 0, format: 'DTS', needs_transcode: true, channels: 6}],
};

/**
 * Answers each request by its address: the MediaInfo route with `info`, a staged subtitles list
 * with `subtitles`, and anything else with an empty answer.
 *
 * @param {*} info
 * @param {Array<*>} [subtitles]
 */
function answer(info, subtitles = []) {
    vi.stubGlobal('fetch', vi.fn((url) => {
        const address = String(url);
        const body = address.endsWith('/mediainfo') || address.endsWith('/trashed-mediainfo')
            ? {ok: true, data: info}
            : address.endsWith('/subtitles') ? {ok: true, data: {subtitles}} : {ok: true, data: null};

        return Promise.resolve({
            ok: true,
            status: 200,
            headers: new Headers({'content-type': 'application/json'}),
            json: () => Promise.resolve(body),
            text: () => Promise.resolve(JSON.stringify(body)),
        });
    }));
}

/** @returns {Promise<*>} the options the last video player was mounted with */
async function mountedPlayer() {
    await vi.waitFor(() => expect(mountVideoPlayer).toHaveBeenCalled());

    return vi.mocked(mountVideoPlayer).mock.calls.at(-1)[1];
}

/** @returns {string} the track the Subs menu shows chosen */
function chosenSubtitle() {
    return String(/** @type {HTMLInputElement|null} */ (document.querySelector('.preview-subtitle-combo .combobox-input'))?.value ?? '');
}

beforeEach(() => {
    vi.mocked(mountVideoPlayer).mockClear();
    vi.mocked(decideVideoPlayback).mockClear();
    vi.mocked(convertAudioInto).mockClear();
    vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockImplementation(() => Promise.resolve());
    vi.spyOn(window.HTMLMediaElement.prototype, 'pause').mockImplementation(() => undefined);
    vi.spyOn(window.HTMLMediaElement.prototype, 'load').mockImplementation(() => undefined);
});

afterEach(() => {
    closePreviewModal();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('the size of the player window', () => {
    it('lets a video player window grow to its picture and follows the browser window until it closes', async () => {
        answer(VIDEO_INFO);
        const listens = vi.spyOn(window, 'addEventListener');

        openPreviewModal(5, 'mkv', 'Film.mkv');
        await mountedPlayer();

        expect(document.querySelector('.preview-modal-dialog')?.classList.contains('preview-modal-dialog--video')).toBe(true);
        expect(listens.mock.calls.some(([type]) => type === 'resize')).toBe(true);
    });

    it('keeps the audio player window at its own size', async () => {
        answer(DTS_INFO);

        openPreviewModal(5, 'dts', 'Track.dts');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        const dialog = document.querySelector('.preview-modal-dialog');
        expect(dialog?.classList.contains('preview-modal-dialog--video')).toBe(false);
        expect(dialog?.classList.contains('modal-size--md')).toBe(true);
    });
});

describe('the title of the player', () => {
    it('shows the whole file name in its tooltip, by pointer and by keyboard, because a portrait video cuts it', async () => {
        answer(VIDEO_INFO);

        openStagedOutputPreview(3, 1, 'mkv', 'Player Show (2020) - S01E04.mkv', 0);
        await mountedPlayer();

        const title = /** @type {HTMLElement} */ (document.querySelector('.preview-modal-title'));
        expect(title.dataset.tooltip).toBe('Player Show (2020) - S01E04.mkv');
        expect(title.tabIndex).toBe(0);
        expect(title.hasAttribute('title')).toBe(false);
    });
});

describe('the Staged Files player', () => {
    it('reads embedded subtitles and converts through the staged output, never a library row', async () => {
        answer(VIDEO_INFO);

        openStagedOutputPreview(3, 1, 'mkv', 'Movie.mkv', 30);
        const options = await mountedPlayer();

        expect(options.fileBase).toBe('/ui/staged/3/outputs/1');
        expect(options.canDirectPlay).toBe(false);
        expect(options.startSeconds).toBe(30);
        expect(options.subtitles).toEqual([
            {kind: 'text', url: '/ui/staged/3/outputs/1/embedded-subtitle?track=0&_csrf=test-csrf', language: 'en', label: 'English'},
        ]);
        expect(JSON.stringify(options)).not.toContain('/ui/files/null');
        expect(decideVideoPlayback.mock.calls[0][3]?.forceDirectPlay ?? false).toBe(false);
    });

    it('offers the subtitle output the row holds beside the video', async () => {
        answer({...VIDEO_INFO, text_tracks: []}, [{
            filename: 'Movie - pt2.en.srt', ext: 'srt', label: 'English [SRT]',
            vtt_url: '/ui/staged/3/outputs/3/subtitle-vtt', raw_url: '/ui/staged/3/outputs/3/serve',
        }]);

        openStagedOutputPreview(3, 2, 'mkv', 'Movie - pt2.mkv');
        const options = await mountedPlayer();

        expect(vi.mocked(fetch).mock.calls.map(([url]) => String(url))).toContain('/ui/staged/3/outputs/2/subtitles');
        expect(options.subtitles).toEqual([
            {kind: 'text', url: '/ui/staged/3/outputs/3/subtitle-vtt', language: 'und', label: 'English'},
        ]);
        expect(chosenSubtitle()).toBe('English [External SRT]');
    });

    it('converts an audio file the browser cannot decode through the staged output', async () => {
        answer(DTS_INFO);

        openStagedOutputPreview(3, 0, 'dts', 'Track.dts');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/staged/3/outputs/0', audioIndex: 0});
        expect(document.querySelector('.preview-audio-warn')?.textContent).toContain('cannot decode DTS, so Tabularr converts the audio to AAC');
        expect(document.querySelector('.preview-audio-warn a[download]')).toBeNull();
    });
});

describe('the note above a converted audio file', () => {
    it('names two formats as a sentence with or', async () => {
        answer({...DTS_INFO, audio_tracks: [
            {index: 0, format: 'DTS', needs_transcode: true, channels: 2},
            {index: 1, format: 'AC-3', display_format: 'Dolby Digital', needs_transcode: true, channels: 2},
        ]});

        openStagedOutputPreview(3, 0, 'mka', 'Tones.mka');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(document.querySelector('.preview-audio-warn')?.textContent?.trim())
            .toBe('This browser cannot decode DTS or Dolby Digital, so Tabularr converts the audio to AAC for playback, which may take a few seconds to start.');
    });
});

describe('a trash copy addressed by its copy id', () => {
    it('reads embedded subtitles and converts through the trash copy', async () => {
        answer(VIDEO_INFO);

        openTrashPreviewModal(12, 'mkv', 'Movie.mkv');
        const options = await mountedPlayer();

        expect(options.fileBase).toBe('/ui/trash-copies/12');
        expect(options.canDirectPlay).toBe(false);
        expect(options.subtitles[0].url).toBe('/ui/trash-copies/12/embedded-subtitle?track=0&_csrf=test-csrf');
        expect(decideVideoPlayback.mock.calls[0][3]?.forceDirectPlay ?? false).toBe(false);
    });

    it('converts an audio file the browser cannot decode through the trash copy', async () => {
        answer(DTS_INFO);

        openTrashPreviewModal(12, 'dts', 'Track.dts');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/trash-copies/12', audioIndex: 0});
    });
});

describe('a trashed version addressed by its row id', () => {
    it('keeps reading and converting through its row, as it did', async () => {
        answer(VIDEO_INFO);

        openTrashedVersionPreviewModal(7, 'mkv', 'Old.mkv');
        const options = await mountedPlayer();

        expect(options.fileBase).toBe('/ui/files/7');
        expect(options.mediaFileId).toBe(7);
        expect(options.canDirectPlay).toBe(false);
        expect(options.subtitles[0].url).toBe('/ui/files/7/embedded-subtitle?track=0&_csrf=test-csrf');
        expect(vi.mocked(fetch).mock.calls.map(([url]) => String(url))).toContain('/ui/files/7/trashed-mediainfo');
    });

    it('converts an audio file the browser cannot decode through its row', async () => {
        answer(DTS_INFO);

        openTrashedVersionPreviewModal(7, 'dts', 'Old.dts');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/files/7', audioIndex: 0});
    });
});

describe('the Media page player', () => {
    it('reads embedded subtitles through the library row', async () => {
        answer(VIDEO_INFO);

        openPreviewModal(5, 'mkv', 'Movie.mkv');
        const options = await mountedPlayer();

        expect(options.fileBase).toBe('/ui/files/5');
        expect(options.subtitles[0].url).toBe('/ui/files/5/embedded-subtitle?track=0&_csrf=test-csrf');
    });

    /**
     * FFmpeg's sup muxer takes only PGS, so a VobSub track asked for as sup arrives empty and
     * draws nothing. libbitsub reads DVB only from MPEG PES packets, so a DVB track comes as
     * those, and every other bitmap codec comes as Matroska. Each comes under a name that
     * tells libbitsub which reader to use.
     */
    it.each([
        ['PGS', 'sup', 'track.sup'],
        ['VobSub', 'mks', 'track.mks'],
        ['DVB Subtitle', 'pes', 'track.dvb'],
    ])('asks for a %s track as %s', async (format, wanted, fileName) => {
        answer({...VIDEO_INFO, text_tracks: [{index: 0, label: 'English', language: 'en', format, is_bitmap: true}]});

        openPreviewModal(5, 'mkv', 'Movie.mkv');
        const options = await mountedPlayer();

        expect(options.subtitles).toEqual([
            {kind: 'bitmap', url: '/ui/files/5/embedded-subtitle?track=0&_csrf=test-csrf&format=' + wanted, fileName},
        ]);
    });

    /**
     * The badge's error says this browser could not draw the track, so the hint that this browser
     * draws them is hidden beside it, and it shows again once another track draws.
     */
    it('hides the mode hint while the badge shows an error and shows it when another track draws', async () => {
        let state = {
            burnTrack: null,
            burnProfile: null,
            bitmapActive: false,
            bitmapError: 'This browser could not draw the subtitles. Matroska Segment element not found.',
        };
        vi.mocked(mountVideoPlayer).mockReturnValueOnce(/** @type {*} */ ({
            ready: Promise.resolve(),
            setAudio: vi.fn(() => Promise.resolve()),
            setSubtitles: vi.fn(() => Promise.resolve()),
            subtitleState: () => state,
            destroy: vi.fn(),
        }));
        answer({...VIDEO_INFO, text_tracks: [
            {index: 0, label: 'English', language: 'en', format: 'VobSub', is_bitmap: true},
            {index: 1, label: 'French', language: 'fr', format: 'PGS', is_bitmap: true},
        ]});

        openPreviewModal(5, 'mkv', 'Movie.mkv');
        await mountedPlayer();
        const badge = /** @type {HTMLElement} */ (document.querySelector('.preview-bitmap-runtime'));
        const hint = /** @type {HTMLElement} */ (document.querySelector('.preview-bitmap-mode-note'));

        await vi.waitFor(() => expect(badge.classList.contains('is-error')).toBe(true));
        expect(badge.textContent).toContain('could not draw');
        expect(hint.hidden).toBe(true);
        expect(hint.textContent).toBe('');

        state = {burnTrack: null, burnProfile: null, bitmapActive: true, bitmapError: ''};
        const combo = /** @type {HTMLElement} */ (document.querySelector('.preview-subtitle-combo'));
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-input')).click();
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-option[data-value="1"]')).click();

        await vi.waitFor(() => expect(badge.classList.contains('is-js')).toBe(true));
        expect(hint.hidden).toBe(false);
        expect(hint.textContent).toBe('This browser draws them, which costs the server nothing.');
    });

    /** An audio file in DTS plays converted rather than offering only a download. */
    it('shows None as the audio of a video without sound', async () => {
        answer({...VIDEO_INFO, audio_tracks: []});

        openPreviewModal(7, 'avi', 'Movie.avi');
        await mountedPlayer();

        expect(document.querySelector('.preview-audio-unknown')?.textContent).toBe('None');
    });

    it('shows Unknown as the audio while the MediaInfo of the video cannot be read', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('offline'))));

        openPreviewModal(7, 'avi', 'Movie.avi');
        await mountedPlayer();

        expect(document.querySelector('.preview-audio-unknown')?.textContent).toBe('Unknown');
    });

    it('converts an audio file the browser cannot decode', async () => {
        answer(DTS_INFO);

        openPreviewModal(5, 'dts', 'Track.dts');

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/files/5', audioIndex: 0});
        expect(document.querySelector('.preview-audio-warn a[download]')).toBeNull();
        expect(document.querySelector('audio.aplayer-media')?.getAttribute('src')).toBeNull();
    });

    it('plays an audio file the browser decodes from its serve route', async () => {
        answer({...DTS_INFO, needs_transcode: false, audio_tracks: [{index: 0, format: 'FLAC', needs_transcode: false}]});

        openPreviewModal(5, 'flac', 'Track.flac');

        await vi.waitFor(() => expect(document.querySelector('audio.aplayer-media')).not.toBeNull());
        expect(document.querySelector('audio.aplayer-media')?.getAttribute('src')).toBe('/ui/files/5/serve?play=1');
        expect(convertAudioInto).not.toHaveBeenCalled();
    });

    it('says why above the player when the conversion fails', async () => {
        answer(DTS_INFO);
        vi.mocked(convertAudioInto).mockReturnValueOnce({
            ready: Promise.resolve(false),
            failure: () => 'Transcode timed out. ffmpeg may have failed for this file.',
            destroy: vi.fn(),
        });

        openPreviewModal(5, 'dts', 'Track.dts');

        await vi.waitFor(() => expect(document.querySelector('.preview-audio-warn[role="alert"]')).not.toBeNull());
        expect(document.querySelector('.preview-audio-warn[role="alert"]')?.textContent).toContain('Transcode timed out.');
    });

    /** A Matroska audio file with a DTS and an AC-3 track can play either, from the Audio list. */
    it('offers the Audio list for an audio file with several tracks and plays the chosen one', async () => {
        answer({...DTS_INFO, audio_tracks: [
            {index: 0, format: 'DTS', needs_transcode: true, channels: 6, is_default: true, title: 'DTS'},
            {index: 1, format: 'AC-3', needs_transcode: true, channels: 6, title: 'AC-3'},
        ]});

        openPreviewModal(5, 'mka', 'Tones.mka');
        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/files/5', audioIndex: 0});
        const first = convertAudioInto.mock.results[0].value;

        const combo = /** @type {HTMLElement} */ (document.querySelector('.preview-audio-combo'));
        expect(combo).not.toBeNull();
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-input')).click();
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-option[data-value="1"]')).click();

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalledTimes(2));
        expect(convertAudioInto.mock.calls[1][1]).toEqual({fileBase: '/ui/files/5', audioIndex: 1});
        expect(first.destroy).toHaveBeenCalled();
        expect(document.querySelectorAll('audio.aplayer-media')).toHaveLength(1);
    });

    /** The first track of a file the browser decodes plays from its serve route, and another track plays converted. */
    it('converts a second track the browser could decode, because an audio element plays only the first', async () => {
        answer({...DTS_INFO, needs_transcode: false, audio_tracks: [
            {index: 0, format: 'AAC', needs_transcode: false, is_default: true},
            {index: 1, format: 'AAC', needs_transcode: false},
        ]});

        openPreviewModal(5, 'mka', 'Two.mka');
        await vi.waitFor(() => expect(document.querySelector('audio.aplayer-media')?.getAttribute('src')).toBe('/ui/files/5/serve?play=1'));
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-conversion-note]')).hidden).toBe(true);

        const combo = /** @type {HTMLElement} */ (document.querySelector('.preview-audio-combo'));
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-input')).click();
        /** @type {HTMLElement} */ (combo.querySelector('.combobox-option[data-value="1"]')).click();

        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        expect(convertAudioInto.mock.calls[0][1]).toEqual({fileBase: '/ui/files/5', audioIndex: 1});
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-conversion-note]')).hidden).toBe(false);
    });

    it('offers no Audio list for an audio file with one track', async () => {
        answer(DTS_INFO);

        openPreviewModal(5, 'dts', 'Track.dts');
        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());

        expect(document.querySelector('.preview-audio-combo')).toBeNull();
    });

    /** Closing the preview ends the audio conversion, so the server stops encoding. */
    it('ends the audio conversion when the preview closes', async () => {
        answer(DTS_INFO);

        openPreviewModal(5, 'dts', 'Track.dts');
        await vi.waitFor(() => expect(convertAudioInto).toHaveBeenCalled());
        const conversion = convertAudioInto.mock.results[0].value;

        closePreviewModal();

        expect(conversion.destroy).toHaveBeenCalled();
    });
});
