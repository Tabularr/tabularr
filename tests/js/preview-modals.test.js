/**
 * Tests for preview-modals.js. Subtitle/time parsers.
 *
 * Mirrors: web/assets/js/app/preview-modals.js
 */

import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';

// The player mount posts its HLS stops through app/csrf, so the transport is replaced
// wholesale rather than reaching the network.
vi.mock('app/csrf', () => ({
    csrfToken: () => 'test-csrf',
    postForm: vi.fn(() => Promise.resolve({ ok: true })),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ ok: true })),
}));

vi.mock('app/task-picker', () => ({ setActionsStatus: vi.fn() }));
vi.mock('app/desktop-open', () => ({
    openOnThisMachine: vi.fn(() => Promise.resolve({ok: true, error: ''})),
}));
// The Default Apps rule list itself belongs to opening-rules.test.js; here a row's resolved
// choice is whatever a test asks for, defaulting to the view every unloaded rule falls back to.
vi.mock('app/opening-rules', () => ({
    resolveOpenAction: vi.fn(() => ({type: 'view', view: 'preview'})),
    missingAppNote: vi.fn((action) => (action.missingApp ? `${action.missingApp} is not on this computer.` : '')),
}));

import { openOnThisMachine } from 'app/desktop-open';
import { resolveOpenAction } from 'app/opening-rules';
import { installDesktopShell, resetDesktopShellForTests } from 'app/desktop-shell';
import {appState} from 'app/state';
import {setActionsStatus} from 'app/task-picker';
import {
    audioPreviewPills,
    isPreviewableExtension,
    _videoErrorMessage,
    previewTrackLabel,
    buildPreviewShell,
    closeCliViewerModal,
    closePreviewModal,
    getBitmapSubtitleModePreference,
    getCliViewerPrefs,
    getCookie,
    openMediaRow,
    openCliViewerModal,
    openImagePreviewModal,
    openInternalXmlWindow,
    openPreviewModal,
    openTextPreviewModal,
    openTrashPreviewModal,
    openTrashedVersionPreviewModal,
    openStagedOutputPreview,
    renderSubtitleLines,
    saveCliViewerPrefs,
    setBitmapSubtitleModePreference,
    setCookie,
} from 'app/preview-modals';

describe('preview track labels', () => {
    it('shows a subtitle title once when it repeats the language', () => {
        expect(previewTrackLabel({title: 'English', language_name: 'English', display_format: 'SRT'}, 'subtitle'))
            .toBe('English [SRT]');
    });

    it('keeps distinct titles and puts audio and subtitle details in brackets', () => {
        expect(previewTrackLabel({title: 'Commentary', language_name: 'English', display_format: 'TrueHD', channels: 6}, 'audio'))
            .toBe('Commentary [English] [TrueHD] [6ch]');
        expect(previewTrackLabel({title: 'Signs', language_name: 'English', display_format: 'SRT', forced: true}, 'subtitle'))
            .toBe('Signs [English] [SRT] [Forced]');
    });

    it('shows external subtitles and a fallback track name', () => {
        expect(previewTrackLabel({label: 'English', format: 'SRT', isExternal: true}, 'subtitle'))
            .toBe('English [External SRT]');
        expect(previewTrackLabel({}, 'subtitle', 3)).toBe('Track 3');
    });
});

// isPreviewableExtension

describe('isPreviewableExtension()', () => {
    /**
     * Audio is the case that was broken, and it is worth stating why it survived so long.
     * The row context menu kept its own hand-written union of the preview extensions and
     * that copy listed no audio format at all, so right-clicking an MP3 offered no "Open"
     * while double-clicking the very same row played it, because the dblclick path calls
     * openPreviewModal() without consulting any list. A feature that works one way and not
     * the other reads as "I must have mis-clicked", not as a bug worth reporting.
     */
    it.each(['mp3', 'flac', 'm4a', 'opus', 'wav', 'aac', 'ogg', 'wma', 'alac', 'dts'])(
        'treats %s as previewable — the modal has a full audio player',
        (ext) => {
            expect(isPreviewableExtension(ext)).toBe(true);
        },
    );

    it.each(['mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm'])('accepts the video container %s', (ext) => {
        expect(isPreviewableExtension(ext)).toBe(true);
    });

    it.each(['srt', 'vtt', 'ass', 'ssa', 'nfo', 'txt', 'json', 'xml', 'log'])(
        'accepts the text format %s',
        (ext) => {
            expect(isPreviewableExtension(ext)).toBe(true);
        },
    );

    it.each(['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'])('accepts the image format %s', (ext) => {
        expect(isPreviewableExtension(ext)).toBe(true);
    });

    it('rejects a format the modal would drop to the download fallback', () => {
        for (const ext of ['exe', 'iso', 'zip', 'part', 'idx', 'sub', 'vob', 'rm']) {
            expect(isPreviewableExtension(ext)).toBe(false);
        }
    });

    /**
     * Normalization has to match openPreviewModal()'s own, or the control appears and the
     * modal it opens disagrees about what it is looking at. Callers pass whatever the row
     * carries, which is not normalized on the way into the database.
     */
    it('normalizes case and a leading dot the same way the dispatcher does', () => {
        for (const spelling of ['MP3', '.mp3', '.MP3', 'Mp3']) {
            expect(isPreviewableExtension(spelling)).toBe(true);
        }
    });

    it('survives the empty and nullish inputs a missing extension produces', () => {
        expect(isPreviewableExtension('')).toBe(false);
        expect(isPreviewableExtension(null)).toBe(false);
        expect(isPreviewableExtension(undefined)).toBe(false);
    });
});

// videoErrorMessage

describe('_videoErrorMessage()', () => {
    it('returns message for code 1 (aborted)', () => {
        expect(_videoErrorMessage(1)).toContain('aborted');
    });

    it('returns message for code 2 (network)', () => {
        expect(_videoErrorMessage(2)).toContain('network');
    });

    it('returns message for code 3 (decode)', () => {
        expect(_videoErrorMessage(3)).toContain('decode');
    });

    it('returns message for code 4 (codec)', () => {
        expect(_videoErrorMessage(4)).toContain('codec');
    });

    it('returns fallback for unknown codes', () => {
        expect(_videoErrorMessage(99)).toContain('cannot play');
    });
});

// Escape handling for the preview / CLI viewer shells (regression)
//
// Both modals are layers on app/escape-layers. A confirm.js dialog opened over
// one, such as a delete confirmation from the preview, is the layer above it, so
// the press that cancels the confirm leaves the modal underneath open.
import { buildPreviewShell, closePreviewModal, openCliViewerModal, closeCliViewerModal, openAudioPreviewModal } from 'app/preview-modals';
import { confirmAsk } from 'app/confirm';
import { getCombobox } from 'app/combobox';

/** Picks an output format in the viewer's list, as a click on its option does. @param {string} value */
function pickFormat(value) {
    getCombobox('cli-viewer-format').open();
    /** @type {HTMLElement} */ (document.querySelector(`#cli-viewer-format .combobox-option[data-value="${value}"]`)).click();
}
import { hasOpenLayer } from 'app/escape-layers';

/** Opens a real confirm dialog over whatever is open, as a delete from the preview would. */
function openConfirm() {
    return confirmAsk({ title: 'Delete this file?' });
}

describe('preview modal Escape behavior', () => {
    afterEach(() => {
        closePreviewModal();
    });

    function pressEscape() {
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    }

    it('Escape closes the preview modal', () => {
        buildPreviewShell('file.mkv');
        const overlay = document.getElementById('preview-modal-overlay');
        expect(overlay).not.toBeNull();
        expect(overlay.classList).toContain('modal-backdrop--viewer');
        expect(overlay.querySelector('.preview-modal-dialog').classList).toContain('modal-content--viewer');
        pressEscape();
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('Escape is owned by a stacked confirm dialog — the preview stays open', async () => {
        buildPreviewShell('file.mkv');
        const answer = openConfirm();

        pressEscape();
        expect((await answer).confirmed).toBe(false);
        expect(document.getElementById('preview-modal-overlay')).not.toBeNull();

        pressEscape();
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });
});

describe('CLI viewer Escape behavior', () => {
    afterEach(() => {
        closeCliViewerModal();
    });

    function pressEscape() {
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    }

    it('Escape closes the viewer, but not while a confirm dialog is up', async () => {
        openCliViewerModal(1, 'mediainfo', 'file.mkv');
        const overlay = document.getElementById('cli-viewer-overlay');
        expect(overlay).not.toBeNull();
        expect(overlay.classList).toContain('modal-backdrop--viewer');
        expect(overlay.querySelector('.cli-viewer-dialog').classList).toContain('modal-content--viewer');
        expect(overlay.querySelector('.cli-viewer-format-select .combobox').classList).toContain('combobox--sm');

        const answer = openConfirm();
        pressEscape();
        expect((await answer).confirmed).toBe(false);
        expect(document.getElementById('cli-viewer-overlay')).not.toBeNull();

        pressEscape();
        expect(document.getElementById('cli-viewer-overlay')).toBeNull();
    });
});

// audioPreviewPills

describe('audioPreviewPills()', () => {
    it('summarizes codec, layout, rate, depth, bitrate and size in order', () => {
        const pills = audioPreviewPills({
            audio_tracks: [{
                format: 'FLAC',
                channels: 2,
                sampling_rate: 44100,
                bit_depth: 24,
                bit_rate: 1058000,
                bit_rate_mode: 'vbr',
            }],
            container: {file_size: 41235968},
        });

        expect(pills).toEqual(['FLAC', 'Stereo', '44.1 kHz', '24-bit', '1058 kbps VBR', '39.33 MB']);
    });

    it.each([[512, '512 B'], [1023, '1,023 B'], [1536, '1.50 KB'], [2 * 1024 ** 4, '2.00 TB']])(
        'shows %s bytes in the audio size pill', (bytes, expected) => {
            expect(audioPreviewPills({container: {file_size: bytes}})).toEqual([expected]);
        },
    );

    it('uses the display format for a profiled audio track', () => {
        expect(audioPreviewPills({audio_tracks: [{format: 'MPEG Audio', display_format: 'MP3'}]})).toEqual(['MP3']);
    });

    it('names mono and multichannel layouts', () => {
        expect(audioPreviewPills({audio_tracks: [{channels: 1}]})).toEqual(['Mono']);
        expect(audioPreviewPills({audio_tracks: [{channels: 6}]})).toEqual(['6ch']);
    });

    it('omits every figure mediainfo did not report rather than printing a zero', () => {
        const pills = audioPreviewPills({
            audio_tracks: [{format: 'MPEG Audio', channels: null, sampling_rate: null, bit_depth: null, bit_rate: null}],
            container: {file_size: null, overall_bit_rate: null},
        });

        expect(pills).toEqual(['MPEG Audio']);
    });

    it('falls back to the container bitrate when the track has none', () => {
        const pills = audioPreviewPills({
            audio_tracks: [{format: 'MPEG Audio'}],
            container: {overall_bit_rate: 320000},
        });

        expect(pills).toEqual(['MPEG Audio', '320 kbps']);
    });

    it('returns nothing when mediainfo is unavailable', () => {
        expect(audioPreviewPills(null)).toEqual([]);
        expect(audioPreviewPills({})).toEqual([]);
    });
});

// audio preview dialog
//
// The audio preview used to reuse the video viewer's geometry. A 92vw dialog
// up to 1200px wide, with a bordered player card centered on a tinted slab
// inside it. That is two containers drawn for one player. The dialog now
// shrinks to the player instead, and this pins BOTH halves of that: the
// modifier that shrinks it, and the fact that only audio gets it.

describe('audio preview dialog', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let playSpy;

    beforeEach(() => {
        // mediainfo is best-effort; a refusal exercises the same mount path.
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new Error('offline'))));

        // Autoplay runs inside createAudioPlayer, before any per-instance stub
        // could be installed, so the prototype is the only place to intercept
        // it. Jsdom's own play/pause/load are "not implemented" throwers.
        playSpy = vi.fn(() => Promise.resolve());
        vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockImplementation(playSpy);
        vi.spyOn(window.HTMLMediaElement.prototype, 'pause').mockImplementation(() => undefined);
        vi.spyOn(window.HTMLMediaElement.prototype, 'load').mockImplementation(() => undefined);
    });

    afterEach(() => {
        closePreviewModal();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('shrinks the dialog around the player and mounts it without a card of its own', async () => {
        await openAudioPreviewModal(7, 'track.flac', 'flac');

        const dialog = document.querySelector('.preview-modal-dialog');
        expect(dialog.classList).toContain('modal-size--md');

        // The header still comes from the shared shell. The point was never to
        // build a different modal, only a smaller one.
        expect(dialog.querySelector('.preview-modal-header')).not.toBeNull();
        expect(dialog.querySelector('.preview-modal-title').textContent).toBe('track.flac');

        // One box: the stage holds the player directly.
        const stage = dialog.querySelector('.preview-audio-wrap');
        expect(stage.firstElementChild.classList).toContain('aplayer');
    });

    it('shows the whole file name in the tooltip of its title, by pointer and by keyboard', async () => {
        await openAudioPreviewModal(7, 'A track with a "long" name.flac', 'flac');

        const title = /** @type {HTMLElement} */ (document.querySelector('.preview-modal-title'));
        expect(title.dataset.tooltip).toBe('A track with a "long" name.flac');
        expect(title.tabIndex).toBe(0);
        expect(title.hasAttribute('title')).toBe(false);
    });

    it('starts playing as soon as it is open', async () => {
        await openAudioPreviewModal(7, 'track.flac', 'flac');

        expect(playSpy).toHaveBeenCalled();
        expect(document.querySelector('audio.aplayer-media').preload).toBe('auto');
    });

    it('leaves every other preview on the full-size viewer', () => {
        buildPreviewShell('movie.mkv');

        const dialog = document.querySelector('.preview-modal-dialog');
        expect(dialog.classList).toContain('modal-content--viewer');
        expect(dialog.classList).not.toContain('modal-size--md');
    });
});

// The shared modal shell

describe('buildPreviewShell()', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        document.body.className = '';
        closePreviewModal();
    });

    afterEach(() => {
        closePreviewModal();
    });

    it('puts exactly one overlay on the page however many previews are opened', () => {
        buildPreviewShell('First');
        buildPreviewShell('Second');

        const overlays = document.querySelectorAll('#preview-modal-overlay');
        expect(overlays.length).toBe(1);
        expect(overlays[0].querySelector('.preview-modal-title')?.textContent).toBe('Second');
    });

    it('marks the page as having a modal open and clears it on close', () => {
        buildPreviewShell('Title');
        expect(document.body.classList.contains('preview-modal-open')).toBe(true);

        closePreviewModal();
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
        expect(document.body.classList.contains('preview-modal-open')).toBe(false);
    });

    it('escapes a filename so a title cannot inject markup', () => {
        buildPreviewShell('<img src=x onerror=alert(1)>.mkv');

        const title = document.querySelector('.preview-modal-title');
        expect(title?.querySelector('img')).toBeNull();
        expect(title?.textContent).toBe('<img src=x onerror=alert(1)>.mkv');
    });

    /** Audio asks for a smaller dialog while keeping the same header and close behavior. */
    it('carries an extra dialog class when one is asked for', () => {
        buildPreviewShell('Track', 'modal-size--md');

        const dialog = document.querySelector('#preview-modal-overlay .modal-content');
        expect(dialog?.classList.contains('modal-size--md')).toBe(true);
        expect(dialog?.classList.contains('modal-content--viewer')).toBe(true);
    });

    it('closes on the header button', () => {
        buildPreviewShell('Title');
        /** @type {HTMLElement} */ (document.querySelector('.preview-modal-close')).click();

        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('closes on Escape', () => {
        buildPreviewShell('Title');
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    /** A confirm.js dialog stacked above is the top layer, so the press cancels it alone. */
    it('leaves Escape to a confirm dialog stacked above it', async () => {
        buildPreviewShell('Title');
        const answer = openConfirm();

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect((await answer).confirmed).toBe(false);
        expect(document.getElementById('preview-modal-overlay')).not.toBeNull();
    });

    it('ignores every other key', () => {
        buildPreviewShell('Title');
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));

        expect(document.getElementById('preview-modal-overlay')).not.toBeNull();
    });

    /**
     * Closing takes the preview off the Escape stack. closePreviewModal() is idempotent, so a
     * leaked layer looks identical from the outside, and the stack is the only place it shows.
     */
    it('takes its layer off the Escape stack on close rather than leaking one per preview', () => {
        for (let i = 0; i < 3; i += 1) {
            buildPreviewShell('Preview ' + i);
            closePreviewModal();
        }
        expect(hasOpenLayer()).toBe(false);

        buildPreviewShell('Still open');
        expect(hasOpenLayer()).toBe(true);
    });

    /**
     * The audio preview parks its player handle on the <audio> element; destroy() aborts
     * an in-flight waveform download and kills the rAF loop, neither of which a bare
     * pause() would stop.
     */
    it('destroys an audio player parked on the element it is removing', () => {
        const { body } = buildPreviewShell('Track');
        body.innerHTML = '<audio></audio>';
        const audio = /** @type {*} */ (body.querySelector('audio'));
        const destroy = vi.fn();
        audio._audioPlayer = { destroy };
        audio.load = () => {};

        closePreviewModal();

        expect(destroy).toHaveBeenCalledTimes(1);
    });

    it('survives an element whose teardown throws', () => {
        const { body } = buildPreviewShell('Track');
        body.innerHTML = '<audio></audio>';
        const audio = /** @type {*} */ (body.querySelector('audio'));
        audio._audioPlayer = { destroy: () => { throw new Error('already gone'); } };
        audio.load = () => {};

        expect(() => closePreviewModal()).not.toThrow();
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('is safe to close when nothing is open', () => {
        expect(() => closePreviewModal()).not.toThrow();
    });
});

// Image preview

describe('openImagePreviewModal()', () => {
    afterEach(() => closePreviewModal());

    it('serves the image from the file endpoint and names it in the alt text', () => {
        openImagePreviewModal(42, 'poster.jpg');

        const img = /** @type {HTMLImageElement} */ (document.querySelector('.preview-image'));
        expect(img.getAttribute('src')).toBe('/ui/files/42/serve');
        expect(img.getAttribute('alt')).toBe('poster.jpg');
        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('poster.jpg');
    });

    /** Zoom is clamped at both ends, or a few wheel notches leave an invisible image. */
    it('clamps the wheel zoom rather than letting it run away', () => {
        openImagePreviewModal(42, 'poster.jpg');
        const wrap = /** @type {HTMLElement} */ (document.querySelector('.preview-image-wrap'));
        const img = /** @type {HTMLElement} */ (document.querySelector('.preview-image'));

        for (let i = 0; i < 200; i += 1) {
            wrap.dispatchEvent(new WheelEvent('wheel', { deltaY: -1, cancelable: true }));
        }
        expect(img.style.transform).toBe('scale(10)');

        for (let i = 0; i < 400; i += 1) {
            wrap.dispatchEvent(new WheelEvent('wheel', { deltaY: 1, cancelable: true }));
        }
        expect(img.style.transform).toBe('scale(0.1)');
    });

    it('takes the wheel event over from the page so the table behind does not scroll', () => {
        openImagePreviewModal(42, 'poster.jpg');
        const wrap = /** @type {HTMLElement} */ (document.querySelector('.preview-image-wrap'));
        const event = new WheelEvent('wheel', { deltaY: -1, cancelable: true });

        wrap.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });
});

// Text preview

describe('the text preview', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: true, text: () => Promise.resolve('plain') })));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        closePreviewModal();
    });

    it('shows a loading state before the file arrives', () => {
        openTextPreviewModal(42, 'notes.txt', 'txt');

        expect(document.querySelector('.preview-text-loading')).not.toBeNull();
    });

    it('renders the file once it arrives', async () => {
        openTextPreviewModal(42, 'notes.txt', 'txt');

        await vi.waitFor(() => {
            expect(document.querySelector('.preview-text-pre')?.textContent).toBe('plain');
        });
        expect(fetch).toHaveBeenCalledWith('/ui/files/42/serve', expect.objectContaining({
            credentials: 'same-origin',
        }));
    });

    it('pretty-prints JSON', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve('{"a":1,"b":[2,3]}'),
        })));
        openTextPreviewModal(42, 'data.json', 'json');

        await vi.waitFor(() => {
            expect(document.querySelector('.preview-text-pre')?.textContent)
                .toBe('{\n  "a": 1,\n  "b": [\n    2,\n    3\n  ]\n}');
        });
    });

    /**
     * A .json file that is not valid JSON is still worth reading. It is usually how you
     * find out it was truncated. Showing the parse error instead would hide the content.
     */
    it('falls back to the raw text when a .json file will not parse', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve('{"a":1,'),
        })));
        openTextPreviewModal(42, 'truncated.json', 'json');

        await vi.waitFor(() => {
            expect(document.querySelector('.preview-text-pre')?.textContent).toBe('{"a":1,');
        });
    });

    it('colors a subtitle file instead of dumping it plain', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve('1\n00:00:01,000 --> 00:00:02,000\nHello'),
        })));
        openTextPreviewModal(42, 'subs.srt', 'srt');

        await vi.waitFor(() => {
            const pre = document.querySelector('.preview-text-pre');
            expect(pre?.querySelector('.sub-line-index')?.textContent).toBe('1');
            expect(pre?.querySelector('.sub-line-time')?.textContent)
                .toBe('00:00:01,000 --> 00:00:02,000');
        });
    });

    it('hides embedded ASS fonts while retaining later dialogue', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve('[Script Info]\r\nTitle: Episode 2\r\n[Fonts]\r\nfontname: display.ttf\r\n' + 'A'.repeat(600000)
                + '\r\n[Events]\r\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello'),
        })));
        openTextPreviewModal(42, 'episode.ass', 'ass');

        await vi.waitFor(() => {
            const preview = document.querySelector('.preview-text-pre')?.textContent;
            expect(preview).toContain('Title: Episode 2');
            expect(preview).toContain('Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello');
            expect(preview).not.toContain('[Fonts]');
            expect(preview).not.toContain('fontname:');
            expect(document.querySelector('.preview-text-note')?.textContent)
                .toBe('Embedded fonts are hidden in this preview.');
        });
    });

    it('does not show a font note for ASS files without embedded fonts', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve('[Script Info]\nTitle: Episode 2\n[Events]\nDialogue: Hello'),
        })));
        openTextPreviewModal(42, 'episode.ass', 'ass');

        await vi.waitFor(() => {
            expect(document.querySelector('.preview-text-pre')?.textContent).toContain('Dialogue: Hello');
        });
        expect(document.querySelector('.preview-text-note')).toBeNull();
    });

    it('reports a failed load in the modal rather than leaving it spinning', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: false, status: 404 })));
        openTextPreviewModal(42, 'gone.txt', 'txt');

        await vi.waitFor(() => {
            const error = document.querySelector('.preview-text-error');
            expect(error).not.toBeNull();
            expect(error?.textContent).toContain('Status 404');
        });
        expect(document.querySelector('.preview-text-loading')).toBeNull();
    });

    it('reports a network failure the same way', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new Error('offline'))));
        openTextPreviewModal(42, 'gone.txt', 'txt');

        await vi.waitFor(() => {
            expect(document.querySelector('.preview-text-error')?.textContent).toContain('offline');
        });
    });
});

describe('renderSubtitleLines()', () => {
    it('marks timecodes, index lines and ASS headers, and leaves dialogue text alone', () => {
        const html = renderSubtitleLines([
            '1',
            '00:00:01,000 --> 00:00:02,000',
            'Style: Default,Arial',
            'Just some dialogue',
        ].join('\n'));

        expect(html).toContain('<span class="sub-line-index">1</span>');
        expect(html).toContain('<span class="sub-line-time">00:00:01,000 --&gt; 00:00:02,000</span>');
        expect(html).toContain('<span class="sub-line-meta">Style: Default,Arial</span>');
        expect(html).toContain('\nJust some dialogue');
    });

    it('accepts the VTT dot separator as a timecode too', () => {
        expect(renderSubtitleLines('00:00:01.000 --> 00:00:02.000')).toContain('sub-line-time');
    });

    it('escapes the line before coloring it', () => {
        expect(renderSubtitleLines('<b>bold</b>')).toBe('&lt;b&gt;bold&lt;/b&gt;');
    });
});

// The dispatcher

describe('openPreviewModal()', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: true, text: () => Promise.resolve('') })));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        closePreviewModal();
    });

    it('opens the image viewer for an image', () => {
        openPreviewModal(42, 'PNG', 'poster.png');
        expect(document.querySelector('.preview-image')).not.toBeNull();
    });

    it('opens the text viewer for a text format', () => {
        openPreviewModal(42, '.srt', 'subs.srt');
        expect(document.querySelector('.preview-text-loading')).not.toBeNull();
    });

    /**
     * An unknown type still opens: the download link is the only thing the app can offer
     * for it, and offering nothing at all reads as a broken double-click.
     */
    it('offers a download for a format it cannot render', () => {
        openPreviewModal(42, 'iso', 'disc.iso');

        const link = /** @type {HTMLAnchorElement} */ (document.querySelector('.preview-unknown a'));
        expect(link.getAttribute('href')).toBe('/ui/files/42/serve');
        expect(link.getAttribute('download')).toBe('disc.iso');
        expect(document.querySelector('.preview-unknown')?.textContent).toContain('iso');
    });

    it('falls back to a numbered title when the row has no filename', () => {
        openPreviewModal(42, 'iso', '');
        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('File #42');
    });
});

// Trash previews

describe('the trash previews', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: true, text: () => Promise.resolve('trashed') })));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        closePreviewModal();
    });

    it('addresses a trash companion by its copy id', async () => {
        openTrashPreviewModal(12, 'srt', 'S01E01 subtitles');

        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('S01E01 subtitles');
        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledWith(
                '/ui/trash-copies/12/serve',
                expect.anything(),
            );
        });
    });

    it('falls back to the trash filename when no display name was given', () => {
        openTrashPreviewModal(12, 'srt', '');
        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('Trash copy');
    });

    /**
     * Prefer the id-addressed entry point wherever a row id exists: the server resolves
     * the file from the path it recorded when it trashed it, so the preview keeps working
     * after the trash directory setting changes and can never open a same-named file
     * belonging to a different title.
     */
    it('addresses a superseded version by its row id', async () => {
        openTrashedVersionPreviewModal(7, 'srt', 'Old version');

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledWith('/ui/files/7/trashed-serve', expect.anything());
        });
    });

    /** A staged output is addressed by its row and index, never by a path. */
    it('addresses a staged output by its row and index', async () => {
        openStagedOutputPreview(3, 1, 'srt', 'Show S01E01.srt');

        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('Show S01E01.srt');
        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledWith('/ui/staged/3/outputs/1/serve', expect.anything());
        });
    });

    it('offers a download for a trashed file it cannot render', () => {
        openTrashPreviewModal(12, 'iso', 'thing.iso');

        const link = /** @type {HTMLAnchorElement} */ (document.querySelector('.preview-unknown a'));
        expect(link.getAttribute('href')).toBe('/ui/trash-copies/12/serve');
    });
});

// The CLI viewer

describe('the CLI viewer', () => {
    beforeEach(() => {
        vi.stubGlobal('isSecureContext', true);
        document.cookie = 'cli_viewer_prefs=; max-age=0; path=/';
        window.htmx = { ajax: vi.fn(), on: vi.fn() };
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        closeCliViewerModal();
        document.cookie = 'cli_viewer_prefs=; max-age=0; path=/';
        delete window.htmx;
    });

    it('names the tool and the file in its header', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');

        expect(document.querySelector('.cli-viewer-title')?.textContent).toBe('MediaInfo: \u2068movie.mkv\u2069');
        expect(document.body.classList.contains('cli-viewer-open')).toBe(true);
    });

    it('falls back to the raw tool id for a tool it has no name for', () => {
        openCliViewerModal(42, 'exiftool', 'movie.mkv');
        expect(document.querySelector('.cli-viewer-title')?.textContent).toBe('exiftool: \u2068movie.mkv\u2069');
    });

    it('loads the output through htmx with the saved format', () => {
        openCliViewerModal(42, 'mkvmerge', 'movie.mkv');

        expect(window.htmx.ajax).toHaveBeenCalledWith(
            'GET',
            '/partials/cli-viewer/42?tool=mkvmerge&format=text&pretty=1',
            expect.objectContaining({ target: '#cli-viewer-body' }),
        );
    });

    /** The Pretty checkbox only means anything for JSON, so it is hidden for plain text. */
    it('reveals the Pretty control only while JSON is selected', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const wrap = /** @type {HTMLElement} */ (document.getElementById('cli-viewer-pretty-wrap'));
        expect(wrap.style.display).toBe('none');

        pickFormat('json');
        expect(wrap.style.display).toBe('');

        pickFormat('text');
        expect(wrap.style.display).toBe('none');
    });

    /**
     * The choice is remembered per tool, so switching MediaInfo to JSON does not silently
     * switch FFprobe with it.
     */
    it('remembers the chosen format per tool', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        pickFormat('json');
        closeCliViewerModal();

        expect(getCliViewerPrefs()).toMatchObject({ mediainfo_format: 'json' });

        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        expect(getCombobox('cli-viewer-format').getValue()).toBe('json');
        closeCliViewerModal();

        openCliViewerModal(42, 'ffprobe', 'movie.mkv');
        expect(getCombobox('cli-viewer-format').getValue()).toBe('text');
    });

    it('reloads the output when the format changes', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        /** @type {*} */ (window.htmx.ajax).mockClear();
        pickFormat('json');

        expect(window.htmx.ajax).toHaveBeenCalledWith(
            'GET',
            '/partials/cli-viewer/42?tool=mediainfo&format=json&pretty=1',
            expect.anything(),
        );
    });

    it('reloads the output when Pretty is toggled', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        /** @type {*} */ (window.htmx.ajax).mockClear();
        const pretty = /** @type {HTMLInputElement} */ (document.getElementById('cli-viewer-pretty'));
        pretty.checked = false;
        pretty.dispatchEvent(new Event('change'));

        expect(window.htmx.ajax).toHaveBeenCalledWith(
            'GET',
            '/partials/cli-viewer/42?tool=mediainfo&format=text&pretty=0',
            expect.anything(),
        );
    });

    it('closes on its own button, on Escape, and on a backdrop click', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        /** @type {HTMLElement} */ (document.querySelector('.cli-viewer-close')).click();
        expect(document.getElementById('cli-viewer-overlay')).toBeNull();
        expect(document.body.classList.contains('cli-viewer-open')).toBe(false);

        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(document.getElementById('cli-viewer-overlay')).toBeNull();

        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const overlay = /** @type {HTMLElement} */ (document.getElementById('cli-viewer-overlay'));
        overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(document.getElementById('cli-viewer-overlay')).toBeNull();
    });

    /**
     * The mousedown target is tracked so dragging a selection from the output out onto
     * the backdrop does not throw the viewer away mid-drag.
     */
    it('stays open when a drag started inside the dialog ends on the backdrop', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const overlay = /** @type {HTMLElement} */ (document.getElementById('cli-viewer-overlay'));
        const dialog = /** @type {HTMLElement} */ (overlay.querySelector('.cli-viewer-dialog'));

        dialog.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(document.getElementById('cli-viewer-overlay')).not.toBeNull();
    });

    it('leaves Escape to a confirm dialog stacked above it', async () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const answer = openConfirm();

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect((await answer).confirmed).toBe(false);
        expect(document.getElementById('cli-viewer-overlay')).not.toBeNull();
    });

    it('opens exactly one viewer however many times it is asked', () => {
        openCliViewerModal(42, 'mediainfo', 'a.mkv');
        openCliViewerModal(43, 'ffprobe', 'b.mkv');

        expect(document.querySelectorAll('#cli-viewer-overlay').length).toBe(1);
        expect(document.querySelector('.cli-viewer-title')?.textContent).toBe('FFprobe: \u2068b.mkv\u2069');
    });

    it('copies the output to the clipboard', async () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const body = /** @type {HTMLElement} */ (document.getElementById('cli-viewer-body'));
        body.innerHTML = '<pre class="cli-viewer-pre">the output</pre>';
        const writeText = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', { clipboard: { writeText } });

        /** @type {HTMLElement} */ (document.querySelector('.cli-viewer-copy-btn')).click();

        expect(writeText).toHaveBeenCalledWith('the output');
        vi.unstubAllGlobals();
    });

    it('copies nothing when there is no output yet', () => {
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        const writeText = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', { clipboard: { writeText } });

        /** @type {HTMLElement} */ (document.querySelector('.cli-viewer-copy-btn')).click();

        expect(writeText).not.toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('is safe to close when nothing is open', () => {
        expect(() => closeCliViewerModal()).not.toThrow();
    });
});

describe('CLI viewer copy feedback', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('isSecureContext', true);
        window.htmx = {ajax: vi.fn()};
        openCliViewerModal(42, 'mediainfo', 'movie.mkv');
        document.getElementById('cli-viewer-body').innerHTML = '<pre class="cli-viewer-pre">  output\nnext line\n</pre>';
        vi.mocked(setActionsStatus).mockClear();
    });

    afterEach(() => {
        closeCliViewerModal();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        delete document.execCommand;
        delete window.htmx;
    });

    it.each([true, false])('copies the output with its existing feedback on success=%s', async (success) => {
        let resolve;
        let reject;
        const writeText = vi.fn(() => new Promise((yes, no) => { resolve = yes; reject = no; }));
        vi.stubGlobal('navigator', {clipboard: {writeText}});
        document.execCommand = vi.fn(() => false);
        const button = document.querySelector('.cli-viewer-copy-btn');
        button.click();
        expect(writeText).toHaveBeenCalledExactlyOnceWith('  output\nnext line\n');
        await vi.advanceTimersByTimeAsync(300);
        expect(setActionsStatus).not.toHaveBeenCalled();
        expect(button.hasAttribute('aria-busy')).toBe(false);
        if (success) resolve();
        else reject(new Error('denied'));
        await vi.advanceTimersByTimeAsync(0);
        expect(setActionsStatus).toHaveBeenCalledExactlyOnceWith(success ? 'Copied to clipboard.' : 'Clipboard copy failed.', success ? 'success' : 'error');
        await vi.advanceTimersByTimeAsync(1000);
        expect(setActionsStatus).toHaveBeenCalledOnce();
        expect(button.hasAttribute('aria-busy')).toBe(false);
    });

    it('falls back when the API rejects and reports success', async () => {
        vi.stubGlobal('navigator', {clipboard: {writeText: vi.fn().mockRejectedValue(new Error('denied'))}});
        document.execCommand = vi.fn(() => {
            expect(document.querySelector('textarea').value).toBe('  output\nnext line\n');
            return true;
        });
        document.querySelector('.cli-viewer-copy-btn').click();
        await vi.advanceTimersByTimeAsync(0);
        expect(setActionsStatus).toHaveBeenCalledExactlyOnceWith('Copied to clipboard.', 'success');
        expect(document.execCommand).toHaveBeenCalledExactlyOnceWith('copy');
    });

    it.each([true, false])('uses legacy copying without the API and reports success=%s', async (success) => {
        vi.stubGlobal('navigator', {});
        document.execCommand = vi.fn(() => {
            expect(document.querySelector('textarea').value).toBe('  output\nnext line\n');
            return success;
        });
        document.querySelector('.cli-viewer-copy-btn').click();
        expect(document.execCommand).toHaveBeenCalledExactlyOnceWith('copy');
        await vi.advanceTimersByTimeAsync(0);
        expect(setActionsStatus).toHaveBeenCalledExactlyOnceWith(success ? 'Copied to clipboard.' : 'Clipboard copy failed.', success ? 'success' : 'error');
        expect(document.querySelector('textarea')).toBeNull();
    });

    it.each([true, false])('reports empty output without touching the clipboard with API=%s', async (available) => {
        document.querySelector('.cli-viewer-pre').textContent = '';
        const writeText = vi.fn().mockResolvedValue();
        vi.stubGlobal('navigator', available ? {clipboard: {writeText}} : {});
        document.execCommand = vi.fn();
        document.querySelector('.cli-viewer-copy-btn').click();
        await vi.advanceTimersByTimeAsync(0);
        expect(writeText).not.toHaveBeenCalled();
        expect(document.execCommand).not.toHaveBeenCalled();
        expect(setActionsStatus).toHaveBeenCalledExactlyOnceWith('Nothing to copy.', 'error');
    });

    it('keeps the clipboard and status unchanged before output arrives', async () => {
        document.getElementById('cli-viewer-body').innerHTML = '';
        const writeText = vi.fn();
        vi.stubGlobal('navigator', {clipboard: {writeText}});
        document.querySelector('.cli-viewer-copy-btn').click();
        await vi.advanceTimersByTimeAsync(1000);
        expect(writeText).not.toHaveBeenCalled();
        expect(setActionsStatus).not.toHaveBeenCalled();
    });
});

describe('the CLI viewer preferences cookie', () => {
    afterEach(() => {
        document.cookie = 'cli_viewer_prefs=; max-age=0; path=/';
    });

    it('round-trips through the cookie', () => {
        saveCliViewerPrefs({ mediainfo_format: 'json', mediainfo_pretty: false });

        expect(getCliViewerPrefs()).toEqual({ mediainfo_format: 'json', mediainfo_pretty: false });
    });

    it('reads as empty when the cookie is unset', () => {
        expect(getCliViewerPrefs()).toEqual({});
    });

    /** A cookie someone else wrote is not a reason for the viewer to fail to open. */
    it('reads as empty when the cookie is not JSON', () => {
        setCookie('cli_viewer_prefs', 'not json', 60);

        expect(getCliViewerPrefs()).toEqual({});
    });

    it('reads as empty when the cookie holds a bare value', () => {
        setCookie('cli_viewer_prefs', '"just a string"', 60);

        expect(getCliViewerPrefs()).toEqual({});
    });

    it('encodes a value that would otherwise break the cookie', () => {
        setCookie('preview_test_cookie', 'a=b; c', 60);

        expect(getCookie('preview_test_cookie')).toBe('a=b; c');
        setCookie('preview_test_cookie', '', 0);
    });

    it('reads an absent cookie as an empty string', () => {
        expect(getCookie('no_such_preview_cookie')).toBe('');
    });
});

// The bitmap-subtitle renderer preference

describe('the bitmap subtitle mode preference', () => {
    afterEach(() => {
        window.localStorage.clear();
        delete window.mediaUiBootstrap.player;
    });

    it('remembers the browser choice over the install default', () => {
        window.mediaUiBootstrap.player = { bitmapSubtitleMode: 'burn_full' };
        setBitmapSubtitleModePreference('burn_preview');

        expect(getBitmapSubtitleModePreference()).toBe('burn_preview');
    });

    /**
     * The install's starting point exists because the JS renderer is not always usable:
     * hardcoded, every browser anyone opens the library from has to be told again by hand.
     */
    it('falls back to the install default for a browser that has never chosen', () => {
        window.mediaUiBootstrap.player = { bitmapSubtitleMode: 'burn_full' };

        expect(getBitmapSubtitleModePreference()).toBe('burn_full');
    });

    it('ignores a stored value that is not one of the modes', () => {
        window.localStorage.setItem('mediaUi.bitmapSubtitleMode', 'interpretive-dance');

        expect(getBitmapSubtitleModePreference()).toBe('js');
    });

    it('ignores an install default that is not one of the modes', () => {
        window.mediaUiBootstrap.player = { bitmapSubtitleMode: 'nonsense' };

        expect(getBitmapSubtitleModePreference()).toBe('js');
    });

    it('survives a browser that refuses local storage', () => {
        const getItem = vi.spyOn(window.localStorage, 'getItem').mockImplementation(() => {
            throw new Error('storage disabled');
        });
        const setItem = vi.spyOn(window.localStorage, 'setItem').mockImplementation(() => {
            throw new Error('storage disabled');
        });

        expect(() => setBitmapSubtitleModePreference('js')).not.toThrow();
        expect(getBitmapSubtitleModePreference()).toBe('js');

        getItem.mockRestore();
        setItem.mockRestore();
    });
});

// Opening a row, which a double click on the grid and the Open key run

describe('openMediaRow()', () => {
    /** A copy of a grid row with its cells, as app/grid-row-element builds it. */
    function table(rowHtml) {
        const body = document.createElement('tbody');
        body.innerHTML = rowHtml;

        return /** @type {HTMLElement} */ (body.querySelector('.media-row'));
    }

    afterEach(() => {
        appState.selectMode = false;
        closePreviewModal();
        resetDesktopShellForTests();
        document.body.innerHTML = '';
        vi.mocked(openOnThisMachine).mockClear();
    });

    it('opens the preview named by the row', () => {
        const row = table('<tr class="media-row" data-row-id="42">'
            + '<td data-column-key="file.file_extension">.PNG</td>'
            + '<td data-column-key="file.filename"><span>poster.png</span></td></tr>');

        openMediaRow(row);

        expect(document.querySelector('.preview-modal-title')?.textContent).toBe('poster.png');
        expect(document.querySelector('.preview-image')).not.toBeNull();
    });

    /**
     * A row with no extension column still opens: the extension is recovered from the
     * filename cell's title, which carries the full path.
     */
    it('recovers the extension from the filename when the column is not shown', () => {
        const row = table('<tr class="media-row" data-row-id="42">'
            + '<td data-column-key="file.filename" title="/media/movies/poster.png">poster.png</td></tr>');

        openMediaRow(row);

        expect(document.querySelector('.preview-image')).not.toBeNull();
    });

    /** A deleted file has nothing to serve, so opening it has to say so. */
    it('refuses to open a row whose file has been deleted', () => {
        const row = table('<tr class="media-row" data-row-id="42" data-deleted="1">'
            + '<td data-column-key="file.file_extension">png</td>'
            + '<td data-column-key="file.filename">poster.png</td></tr>');

        openMediaRow(row);

        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('ignores a row with no id', () => {
        const row = table('<tr class="media-row">'
            + '<td data-column-key="file.file_extension">png</td></tr>');

        openMediaRow(row);

        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('opens the in-app preview from a browser tab', () => {
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/poster.png">'
            + '<td data-column-key="file.file_extension">png</td>'
            + '<td data-column-key="file.filename">poster.png</td></tr>');

        openMediaRow(row);

        expect(document.querySelector('.preview-image')).not.toBeNull();
        expect(openOnThisMachine).not.toHaveBeenCalled();
    });

    it('opens the browser choice and says so when the rule names an app this computer lacks', () => {
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'view', view: 'preview', missingApp: 'VLC'});
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/poster.png">'
            + '<td data-column-key="file.file_extension">png</td>'
            + '<td data-column-key="file.filename">poster.png</td></tr>');

        openMediaRow(row);

        expect(document.querySelector('.preview-image')).not.toBeNull();
        expect(document.body.textContent).toContain('VLC is not on this computer.');
    });

    it('hands the row to the OS default app when its rule resolves to one', () => {
        installDesktopShell({
            core: {invoke: () => Promise.resolve(null)},
            event: {listen: () => Promise.resolve(() => {})},
        });
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'default_app'});
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/Episode.mkv">'
            + '<td data-column-key="file.file_extension">mkv</td>'
            + '<td data-column-key="file.filename">Episode.mkv</td></tr>');

        openMediaRow(row);

        expect(openOnThisMachine).toHaveBeenCalledWith('desktop-open', '/media/Episode.mkv');
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('asks the OS to choose when the rule resolves to Ask Each Time', () => {
        installDesktopShell({
            core: {invoke: () => Promise.resolve(null)},
            event: {listen: () => Promise.resolve(() => {})},
        });
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'ask'});
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/Episode.mkv">'
            + '<td data-column-key="file.file_extension">mkv</td>'
            + '<td data-column-key="file.filename">Episode.mkv</td></tr>');

        openMediaRow(row);

        expect(openOnThisMachine).toHaveBeenCalledWith('desktop-open-with', '/media/Episode.mkv');
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('launches a named app when the rule resolves to one of this machine\'s own', async () => {
        const invoke = vi.fn(() => Promise.resolve(null));
        installDesktopShell({
            core: {invoke},
            event: {listen: () => Promise.resolve(() => {})},
        });
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'user_app', name: 'VLC'});
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/Episode.mkv">'
            + '<td data-column-key="file.file_extension">mkv</td>'
            + '<td data-column-key="file.filename">Episode.mkv</td></tr>');

        openMediaRow(row);

        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith('launch_user_app', expect.objectContaining({name: 'VLC'})));
        expect(openOnThisMachine).not.toHaveBeenCalled();
        expect(document.getElementById('preview-modal-overlay')).toBeNull();
    });

    it('opens the in-app preview when the rule resolves to it, in the shell too', () => {
        installDesktopShell({
            core: {invoke: () => Promise.resolve(null)},
            event: {listen: () => Promise.resolve(() => {})},
        });
        const row = table('<tr class="media-row" data-row-id="42" data-file-path="/media/poster.png">'
            + '<td data-column-key="file.file_extension">png</td>'
            + '<td data-column-key="file.filename">poster.png</td></tr>');

        openMediaRow(row);

        expect(document.querySelector('.preview-image')).not.toBeNull();
        expect(openOnThisMachine).not.toHaveBeenCalled();
    });

    it('refuses a deleted row before either the player or the preview', () => {
        installDesktopShell({
            core: {invoke: () => Promise.resolve({open_action: 'player'})},
            event: {listen: () => Promise.resolve(() => {})},
        });
        const row = table('<tr class="media-row" data-row-id="42" data-deleted="1" data-file-path="/media/gone.png">'
            + '<td data-column-key="file.file_extension">png</td>'
            + '<td data-column-key="file.filename">gone.png</td></tr>');

        openMediaRow(row);

        expect(document.getElementById('preview-modal-overlay')).toBeNull();
        expect(openOnThisMachine).not.toHaveBeenCalled();
    });
});

// Internal XML

describe('openInternalXmlWindow()', () => {
    it('opens the raw XML in a new tab, where the browser renders it natively', () => {
        const open = vi.fn();
        vi.stubGlobal('open', open);

        openInternalXmlWindow(42, 'movie.mkv');

        expect(open).toHaveBeenCalledWith('/partials/internal-xml/42', '_blank');
        vi.unstubAllGlobals();
    });
});

// The CLI viewer, where a template literal builds markup
//
// It is a sink the escaping ratchet watches: a template literal assigned to innerHTML. The
// viewer's format options moved out of the template into a value built and named as markup,
// which may not turn a line of a file into an element.

describe('markup built by the preview modals', () => {
    afterEach(() => {
        closePreviewModal();
        closeCliViewerModal();
    });

    it('still offers both output formats after the options moved out of the template', () => {
        openCliViewerModal(1, 'mediainfo', 'file.mkv');

        getCombobox('cli-viewer-format').open();
        const options = Array.from(document.querySelectorAll('#cli-viewer-format .combobox-option'));
        expect(options.map((option) => option.dataset.value)).toEqual(['text', 'json']);
        expect(options.map((option) => option.textContent.trim())).toEqual(['Plain Text', 'JSON']);
        expect(document.querySelector('#cli-viewer-format select, #cli-viewer-format option')).toBeNull();
    });
});
