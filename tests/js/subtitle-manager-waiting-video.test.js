/**
 * A step of Edit Subtitles that shows no video for one subtitle, as a comparison that could not be made,
 * keeps the video for the next subtitle of the same file, and lets go of it for another file.
 */
import {afterEach, beforeAll, beforeEach, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {mountVideoPlayer} from 'app/player-mount';
import {showVideo} from 'app/subtitle-step-player';
import {endStep} from 'app/subtitle-step-table';
import {resetTree} from 'app/subtitle-tree';
import 'app/subtitle-manager';
import {mountModal} from './support/subtitle-manager-fixture.js';

vi.mock('app/player-mount', () => ({mountVideoPlayer: vi.fn()}));
vi.mock('app/playback-consent', () => ({decideVideoPlayback: vi.fn().mockResolvedValue({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0})}));

const A = 'external:5:/tv/a.srt';
const BROKEN = 'external:5:/tv/broken.srt';
const OTHER = 'external:6:/tv/broken.srt';
let source = A;
/** @type {any[]} */
let players;

beforeAll(() => installActionDelegation());

beforeEach(() => {
    players = [];
    vi.mocked(mountVideoPlayer).mockImplementation(/** @type {any} */ ((host) => {
        const video = document.createElement('video');
        Object.assign(video, {pause: vi.fn(), play: vi.fn()});
        host.append(video);
        const player = {video, destroy: vi.fn(() => video.remove()), seek: vi.fn(), play: vi.fn(), pause: vi.fn(), isPlaying: () => true, setSubtitles: vi.fn().mockResolvedValue(undefined), setAudio: vi.fn(), replaceAssText: vi.fn()};
        players.push(player);
        return player;
    }));
    vi.stubGlobal('fetch', vi.fn(async (url) => {
        if (String(url).includes('/mediainfo')) {
            return new Response(JSON.stringify({data: {audio_tracks: []}}));
        }
        if (String(url).includes('source-file')) {
            return new Response('words');
        }
        const place = source === A ? `<div data-step-player data-video-id="5" data-source="${source}" data-player-kind="text" data-step-keep="player:5" data-step-keep-always></div>` : '<p>The subtitle could not be read.</p>';
        return new Response(`<div data-step-part="header"></div>
            <div data-step-part="body"><button data-action="subtitles.step-refresh">Again</button><div data-step-focus="${source}"></div>${place}</div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`);
    }));
    window.htmx = {ajax: vi.fn(() => Promise.resolve())};
});

afterEach(() => {
    endStep();
    resetTree();
    document.body.innerHTML = '';
    vi.unstubAllGlobals();
    delete window.htmx;
});

it('keeps the player while the step shows another subtitle of the file without its video', async () => {
    source = A;
    const modal = mountModal();
    /** @type {HTMLElement} */ (document.querySelector('.sm-chips .sm-lc[data-source="1-a"]')).click();
    /** @type {HTMLElement} */ (document.querySelector('[data-subtitle-action="name"]')).click();
    const focus = () => modal.querySelector('[data-step-slot="body"] [data-step-focus]')?.getAttribute('data-step-focus');
    const draw = async (/** @type {string} */ next) => {
        source = next;
        /** @type {HTMLElement} */ (modal.querySelector('[data-action="subtitles.step-refresh"]')).click();
        await vi.waitFor(() => expect(focus()).toBe(next));
    };
    await vi.waitFor(() => expect(focus()).toBe(A));
    showVideo(modal, true);
    await vi.waitFor(() => expect(players).toHaveLength(1));
    const host = modal.querySelector('[data-step-player]');

    await draw(BROKEN);
    expect(modal.querySelector('[data-step-player]')).toBeNull();
    await draw(BROKEN);
    expect(players[0].destroy).not.toHaveBeenCalled();
    await draw(A);
    expect(modal.querySelector('[data-step-player]'), 'the video stays through two steps without it').toBe(host);
    expect(players).toHaveLength(1);

    await draw(BROKEN);
    await draw(OTHER);
    await vi.waitFor(() => expect(players[0].destroy).toHaveBeenCalledTimes(1));
    await draw(A);
    expect(modal.querySelector('[data-step-player]')).not.toBe(host);
});
