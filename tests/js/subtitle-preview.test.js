/**
 * Tests for subtitle-preview.js: the player a column mounts, the player handed between two
 * columns of one video, the wait for a pending track, and the column's controls.
 *
 * Mirrors: web/assets/js/app/subtitle-preview.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

const players = [];

vi.mock('app/player-mount', () => ({
    mountVideoPlayer: vi.fn((host, options) => {
        const root = document.createElement('div');
        root.className = 'preview-player-wrap';
        const video = document.createElement('video');
        root.appendChild(video);
        host.appendChild(root);
        const listeners = new Set();
        const player = {
            options, root, video, listeners,
            setSubtitles: vi.fn(() => Promise.resolve()),
            seek: vi.fn(),
            play: vi.fn(),
            destroy: vi.fn(() => root.remove()),
            onTimeUpdate: vi.fn((listener) => {
                listeners.add(listener);
                return () => listeners.delete(listener);
            }),
            tick(seconds) {
                listeners.forEach((listener) => listener(seconds));
            },
        };
        players.push(player);

        return player;
    }),
}));

vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn(() => Promise.resolve({
        outcome: 'play', videoPlayable: true, codecLabel: 'H.264', videoCodecParam: '', canDirectPlay: true, audioIndex: 1,
    })),
}));

const mercure = vi.hoisted(() => ({handlers: new Map(), topics: new Map()}));
vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn((key, url) => mercure.topics.set(key, url)),
    removeMercureTopics: vi.fn((key) => mercure.topics.delete(key)),
    onMercureEvent: vi.fn((name, handler) => {
        mercure.handlers.set(name, handler);
        return () => mercure.handlers.delete(name);
    }),
    onMercureOpen: vi.fn(() => () => undefined),
}));

import {installActionDelegation} from 'app/actions';
import {mountVideoPlayer} from 'app/player-mount';
import {decideVideoPlayback} from 'app/playback-consent';
import {mountColumn, resetSubtitlePreviewForTests} from 'app/subtitle-preview';

beforeAll(() => installActionDelegation());

/** Lets queued promises and a MutationObserver callback run. */
async function settle() {
    for (let i = 0; i < 6; i++) {
        await Promise.resolve();
    }
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/**
 * A column as the partial renders it for a ready source.
 * @param {{videoId?: number, kind?: string, source?: string, collapsed?: boolean, state?: string, mercureUrl?: string}} [options]
 */
function column(options = {}) {
    const section = document.createElement('section');
    section.className = 'subtitle-preview' + (options.collapsed ? ' is-collapsed' : '');
    section.dataset.source = options.source ?? 'external:12:/tv/a.en.srt';
    section.dataset.state = options.state ?? 'ready';
    section.dataset.refreshUrl = '/partials/subtitles/preview?source=' + encodeURIComponent(section.dataset.source);
    section.dataset.videoId = String(options.videoId ?? 12);
    section.dataset.playerKind = options.kind ?? 'text';
    section.dataset.playerUrl = '/ui/subtitles/source-file?source=x';
    if (options.mercureUrl) {
        section.dataset.mercureUrl = options.mercureUrl;
    }
    section.innerHTML = `
        <button data-action="subtitle-preview.collapse" class="collapse"></button>
        <button data-action="subtitle-preview.expand" class="expand"></button>
        <button data-action="subtitle-preview.refresh" class="refresh"></button>
        <button data-action="subtitle-preview.toggle-raw" data-raw-url="/partials/subtitles/preview/raw?source=x" class="raw" aria-pressed="false"></button>
        <div class="sp-coverage" data-action="subtitle-preview.seek-coverage" data-axis-ms="10000"><span class="sp-cov-head" hidden></span></div>
        <div data-player-host></div>
        <input type="search" data-action-input="subtitle-preview.search">
        <input type="checkbox" class="follow" data-action-change="subtitle-preview.follow" checked>
        <input type="checkbox" class="timing" data-action-change="subtitle-preview.timing">
        <div class="sp-cues-scroll"><table class="sp-cues"><thead><tr><th data-sort-key="start" aria-sort="none"><button type="button" class="data-table__sort" data-action="subtitle-preview.sort">Start</button></th><th data-sort-key="text" aria-sort="none"><button type="button" class="data-table__sort" data-action="subtitle-preview.sort">Text</button></th></tr></thead><tbody>
            <tr data-start="1000" data-end="2000"><td>1</td><td>Tide</td></tr>
            <tr data-start="3000" data-end="4000"><td>2</td><td>Bell</td></tr>
        </tbody></table></div>
        <div class="sp-raw" hidden></div>`;
    document.body.appendChild(section);

    return section;
}

describe('subtitle-preview', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        players.length = 0;
        mercure.handlers.clear();
        mercure.topics.clear();
        vi.mocked(mountVideoPlayer).mockClear();
        vi.mocked(decideVideoPlayback).mockClear();
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve({
            ok: true,
            text: () => Promise.resolve(String(url).includes('source-file') ? '1\n00:00:01,000 --> 00:00:02,000\nTide\n' : ''),
            json: () => Promise.resolve({data: {audio_tracks: [{index: 1, is_default: true}]}}),
        })));
        window.htmx = {ajax: vi.fn()};
        window.mediaUiBootstrap.mercure = {events: {EMBEDDED_TEXT_EXTRACTED: 'embedded.text.extracted'}};
    });

    afterEach(() => {
        resetSubtitlePreviewForTests();
        vi.unstubAllGlobals();
        delete window.htmx;
    });

    it('mounts a paused player on the video with the source text for the cue layer', async () => {
        mountColumn(column());
        await settle();

        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
        const options = players[0].options;
        expect(options).toMatchObject({mediaFileId: 12, serveUrl: '/ui/files/12/serve', canDirectPlay: true, audioIndex: 1, autoplay: false});
        expect(options.subtitles).toEqual([{kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nTide\n'}]);
        expect(vi.mocked(fetch).mock.calls.map((call) => String(call[0]))).toContain('/ui/files/12/mediainfo');
    });

    it('hands an ASS script to JASSUB and a PGS stream to the bitmap renderer by URL', async () => {
        mountColumn(column({kind: 'ass'}));
        await settle();
        expect(players[0].options.subtitles[0].kind).toBe('ass');

        document.body.innerHTML = '';
        resetSubtitlePreviewForTests();
        mountColumn(column({kind: 'bitmap', videoId: 13}));
        await settle();
        expect(players[1].options.subtitles).toEqual([{kind: 'bitmap', url: '/ui/subtitles/source-file?source=x'}]);
    });

    it('mounts no player when the conversion is declined', async () => {
        vi.mocked(decideVideoPlayback).mockResolvedValueOnce({outcome: 'declined'});

        mountColumn(column());
        await settle();

        expect(mountVideoPlayer).not.toHaveBeenCalled();
    });

    it('mounts no player and asks nothing when the video is gone from its folder', async () => {
        mountColumn(column({kind: 'none'}));
        await settle();

        expect(decideVideoPlayback).not.toHaveBeenCalled();
        expect(mountVideoPlayer).not.toHaveBeenCalled();
        expect(vi.mocked(fetch).mock.calls.map((call) => String(call[0]))).not.toContain('/ui/files/12/mediainfo');
    });

    it('plays from a cue that is double-clicked', async () => {
        const section = column();
        mountColumn(section);
        await settle();

        section.querySelectorAll('tbody tr')[1].dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));

        expect(players[0].seek).toHaveBeenCalledWith(3);
        expect(players[0].play).toHaveBeenCalled();
    });

    it('marks the playing cue and moves the coverage head as the video plays', async () => {
        const section = column();
        mountColumn(section);
        await settle();

        players[0].tick(3.5);

        const rows = section.querySelectorAll('tbody tr');
        expect(rows[1].classList.contains('is-playing')).toBe(true);
        expect(rows[0].classList.contains('is-playing')).toBe(false);
        const head = /** @type {HTMLElement} */ (section.querySelector('.sp-cov-head'));
        expect(head.hidden).toBe(false);
        expect(head.style.left).toBe('35%');
    });

    it('seeks to where the coverage bar is clicked', async () => {
        const section = column();
        mountColumn(section);
        await settle();
        const bar = /** @type {HTMLElement} */ (section.querySelector('.sp-coverage'));
        bar.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 100, width: 200});

        bar.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX: 150}));

        expect(players[0].seek).toHaveBeenCalledWith(2.5);
    });

    it('hands the player to the next column of the same video instead of mounting another', async () => {
        const first = column();
        mountColumn(first);
        await settle();

        first.remove();
        await settle();
        const second = column({source: 'embedded:12:uid:9', kind: 'ass'});
        mountColumn(second);
        await settle();

        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
        expect(players[0].destroy).not.toHaveBeenCalled();
        expect(second.querySelector('[data-player-host] .preview-player-wrap')).toBe(players[0].root);
        expect(players[0].setSubtitles).toHaveBeenCalledWith([{kind: 'ass', text: '1\n00:00:01,000 --> 00:00:02,000\nTide\n'}]);
    });

    it('starts on the audio in the language of the subtitle and follows the next subtitle to its own language', async () => {
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve({
            ok: true,
            text: () => Promise.resolve(String(url).includes('source-file') ? '1\n00:00:01,000 --> 00:00:02,000\nTide\n' : ''),
            json: () => Promise.resolve({data: {audio_tracks: [
                {index: 1, language: 'ja', language_name: 'Japanese', display_format: 'AAC', is_default: true},
                {index: 2, language: 'en', language_name: 'English', display_format: 'AC-3'},
            ]}}),
        })));
        document.body.insertAdjacentHTML('beforeend', `<div id="subtitle-manager">
            <div class="sm-row" data-key="external:12:/tv/a.en.srt" data-language="en"></div>
            <div class="sm-row" data-key="embedded:12:uid:9" data-language="ja"></div></div>`);
        const first = column();
        mountColumn(first);
        await settle();

        expect(players[0].options.audioIndex).toBe(2);
        expect(/** @type {HTMLInputElement} */ (first.querySelector('[data-player-host] .sm-audio input')).value).toBe('English [AC-3]');

        players[0].setAudio = vi.fn(() => Promise.resolve());
        first.remove();
        await settle();
        const second = column({source: 'embedded:12:uid:9'});
        mountColumn(second);
        await settle();

        expect(players[0].setAudio).toHaveBeenCalledWith(1);
        expect(second.querySelectorAll('.sm-audio')).toHaveLength(1);
    });

    it('destroys the player when the next column plays another video', async () => {
        const first = column();
        mountColumn(first);
        await settle();

        first.remove();
        await settle();
        mountColumn(column({videoId: 99}));
        await settle();

        expect(players[0].destroy).toHaveBeenCalled();
        expect(mountVideoPlayer).toHaveBeenCalledTimes(2);
    });

    it('destroys a parked player nobody reclaims', async () => {
        vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
        try {
            const first = column();
            mountColumn(first);
            await vi.waitFor(() => expect(players).toHaveLength(1));

            first.remove();
            await vi.waitFor(() => expect(players[0].root.isConnected).toBe(false));
            vi.advanceTimersByTime(1600);

            expect(players[0].destroy).toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('waits on a pending track topic and asks for the column when its video is extracted', async () => {
        const section = column({state: 'pending', kind: '', mercureUrl: '/.well-known/mercure?match=%2Fsubtitles%2Fembedded%2F12'});
        mountColumn(section);
        await settle();
        expect(mercure.topics.get('subtitle-preview:external:12:/tv/a.en.srt')).toBe('/.well-known/mercure?match=%2Fsubtitles%2Fembedded%2F12');

        mercure.handlers.get('embedded.text.extracted')?.({type: 'embedded.text.extracted', data: '{"media_file_id":7}', lastEventId: ''});
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        mercure.handlers.get('embedded.text.extracted')?.({type: 'embedded.text.extracted', data: '{"media_file_id":12,"state":"ready"}', lastEventId: ''});

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', section.dataset.refreshUrl, {target: section, swap: 'outerHTML'});

        section.remove();
        await settle();
        expect(mercure.topics.size).toBe(0);
        expect(mercure.handlers.size).toBe(0);
    });

    it('asks for the column again from Check again, keeping it collapsed', () => {
        const section = column({collapsed: true});
        mountColumn(section);

        /** @type {HTMLElement} */ (section.querySelector('.refresh')).click();

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', section.dataset.refreshUrl + '&collapsed=1', {target: section, swap: 'outerHTML'});
    });

    it('reports its fold on mount, collapses to the rail and tells the modal, and a collapsed column mounts its player on expand', async () => {
        const section = column({collapsed: true});
        const toggles = [];
        document.body.addEventListener('subtitle-preview:toggle', (event) => toggles.push(/** @type {CustomEvent} */ (event).detail));
        mountColumn(section);
        await settle();
        expect(mountVideoPlayer).not.toHaveBeenCalled();

        /** @type {HTMLElement} */ (section.querySelector('.expand')).click();
        await settle();
        expect(section.classList.contains('is-collapsed')).toBe(false);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);

        const pause = vi.spyOn(players[0].video, 'pause').mockImplementation(() => {});
        /** @type {HTMLElement} */ (section.querySelector('.collapse')).click();
        expect(section.classList.contains('is-collapsed')).toBe(true);
        expect(pause).toHaveBeenCalled();
        expect(toggles).toEqual([{collapsed: true}, {collapsed: false}, {collapsed: true}]);
    });

    it('shows the raw file, loading it once', () => {
        const section = column();
        mountColumn(section);
        const button = /** @type {HTMLElement} */ (section.querySelector('.raw'));
        const raw = /** @type {HTMLElement} */ (section.querySelector('.sp-raw'));

        button.click();
        expect(section.classList.contains('is-raw')).toBe(true);
        expect(raw.hidden).toBe(false);
        expect(button.getAttribute('aria-pressed')).toBe('true');
        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/subtitles/preview/raw?source=x', {target: raw, swap: 'innerHTML'});

        raw.innerHTML = '<pre>text</pre>';
        button.click();
        button.click();
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(section.classList.contains('is-raw')).toBe(true);
    });

    it('searches, sorts and shows the timing columns', () => {
        const section = column();
        mountColumn(section);
        const search = /** @type {HTMLInputElement} */ (section.querySelector('input[type="search"]'));
        const timing = /** @type {HTMLInputElement} */ (section.querySelector('.timing'));

        search.value = 'bell';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        expect([...section.querySelectorAll('tbody tr')].map((row) => row.hidden)).toEqual([true, false]);

        /** @type {HTMLElement} */ (section.querySelector('th[data-sort-key="start"] button')).click();
        /** @type {HTMLElement} */ (section.querySelector('th[data-sort-key="start"] button')).click();
        expect(section.querySelector('tbody tr')?.getAttribute('data-start')).toBe('3000');

        timing.checked = true;
        timing.dispatchEvent(new Event('change', {bubbles: true}));
        expect(section.querySelector('.sp-cues')?.classList.contains('is-timing')).toBe(true);
    });

    it('stops following the video when Follow video is turned off', async () => {
        const section = column();
        mountColumn(section);
        await settle();
        const scroller = /** @type {HTMLElement} */ (section.querySelector('.sp-cues-scroll'));
        Object.defineProperty(scroller, 'clientHeight', {value: 10});
        const second = /** @type {HTMLElement} */ (section.querySelectorAll('tbody tr')[1]);
        Object.defineProperty(second, 'offsetTop', {value: 300});
        const follow = /** @type {HTMLInputElement} */ (section.querySelector('.follow'));
        follow.checked = false;
        follow.dispatchEvent(new Event('change', {bubbles: true}));

        players[0].tick(3.5);

        expect(second.classList.contains('is-playing')).toBe(true);
        expect(scroller.scrollTop).toBe(0);
    });
});
