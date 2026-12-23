/**
 * The optional video of a step 2 panel: mounted the first time it shows, playing from a cue
 * on a double-click, and destroyed when its host leaves the page.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {mountVideoPlayer} from 'app/player-mount';
import {decideVideoPlayback} from 'app/playback-consent';
import {carryVideo, releaseDetached, showVideo, syncFixPlayer, useEditedAss, useSubtitles} from 'app/subtitle-step-player';
import {forgetAudioPicks} from 'app/subtitle-audio';

vi.mock('app/player-mount', () => ({mountVideoPlayer: vi.fn()}));
vi.mock('app/playback-consent', () => ({decideVideoPlayback: vi.fn()}));

function drawPanel() {
    document.body.innerHTML = `<div id="subtitle-manager">
        <div data-step-player data-video-id="12" data-source="external:12:/tv/show.en.srt" data-player-kind="text" hidden></div>
        <div data-diff><div class="diff-view__row" data-start="4200"><span class="cue-diff__x">Cue</span></div></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

/** Draws the panel of another video in its place, with a still frame. @param {HTMLElement} root @param {number} videoId */
function replaceHost(root, videoId) {
    const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]')?.cloneNode(false));
    Object.assign(host.dataset, {videoId: String(videoId), stepPoster: ''});
    root.querySelector('[data-step-player]')?.replaceWith(host);
    return host;
}

/** Lets the mount's fetches and decisions settle. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('the optional video of step 2', () => {
    beforeAll(() => installActionDelegation());
    /** @type {{destroy: ReturnType<typeof vi.fn>, seek: ReturnType<typeof vi.fn>, play: ReturnType<typeof vi.fn>, setSubtitles: ReturnType<typeof vi.fn>, video: EventTarget & {pause: ReturnType<typeof vi.fn>}}} */
    let player;

    beforeEach(() => {
        player = {destroy: vi.fn(), seek: vi.fn(), play: vi.fn(), setSubtitles: vi.fn().mockResolvedValue(undefined), video: Object.assign(new EventTarget(), {pause: vi.fn()})};
        vi.mocked(mountVideoPlayer).mockReturnValue(/** @type {any} */ (player));
        vi.mocked(decideVideoPlayback).mockResolvedValue(/** @type {any} */ ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0}));
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file')
            ? new Response('1\n00:00:04,200 --> 00:00:05,000\nCue\n')
            : new Response('{"data":{}}'))));
    });

    afterEach(() => {
        document.body.innerHTML = '';
        releaseDetached();
        vi.unstubAllGlobals();
        vi.clearAllMocks();
    });

    it('mounts the player with the subtitle the first time the video shows', async () => {
        const root = drawPanel();

        showVideo(root, true);
        await settle();
        await settle();

        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        expect(host.hidden).toBe(false);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({
            mediaFileId: 12,
            canDirectPlay: true,
            autoplay: false,
            subtitles: [{kind: 'text', text: '1\n00:00:04,200 --> 00:00:05,000\nCue\n'}],
        });

        showVideo(root, false);
        showVideo(root, true);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
        expect(player.video.pause).toHaveBeenCalled();
    });

    it('marks a picture taller than 4:3 once the video says its size, and takes the mark back from a wider one', async () => {
        const root = drawPanel();
        showVideo(root, true);
        await settle();
        await settle();
        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        const marked = [host.hasAttribute('data-tall')];

        for (const [videoWidth, videoHeight] of [[1080, 1920], [640, 480], [480, 480], [1920, 1080]]) {
            Object.assign(player.video, {videoWidth, videoHeight});
            player.video.dispatchEvent(new Event(marked.length === 1 ? 'loadedmetadata' : 'resize'));
            marked.push(host.hasAttribute('data-tall'));
        }

        expect(marked).toEqual([false, true, false, true, false]);
    });

    it('starts on the audio in the language of the subtitle and draws the audio track menu', async () => {
        const audio = [
            {index: 0, language: 'ja', language_name: 'Japanese', display_format: 'AAC', channels: 2, is_default: true},
            {index: 1, language: 'en', language_name: 'English', display_format: 'AC-3', channels: 6, is_default: false},
        ];
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file')
            ? new Response('1\n00:00:04,200 --> 00:00:05,000\nCue\n')
            : new Response(JSON.stringify({data: {audio_tracks: audio}})))));
        player.setAudio = vi.fn().mockResolvedValue(undefined);
        forgetAudioPicks();
        const root = drawPanel();
        root.insertAdjacentHTML('afterbegin', '<div class="sm-row" data-key="external:12:/tv/show.en.srt" data-language="en"></div>');

        showVideo(root, true);
        await settle();
        await settle();

        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({audioIndex: 1});
        const bar = /** @type {HTMLElement} */ (root.querySelector('[data-step-player] .sm-audio'));
        expect(bar.hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (bar.querySelector('input')).value).toBe('English [AC-3] [6ch]');

        // The menu is a row of its own below the video, in the colors of the page's theme, and the
        // black box with the dark theme's colors holds the player alone.
        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        const screen = vi.mocked(mountVideoPlayer).mock.calls[0][0];
        expect([...host.children]).toEqual([screen, bar]);
        expect(screen.className).toBe('sm-step-screen');
        expect(screen.contains(bar)).toBe(false);
        expect(bar.closest('[data-theme]')).toBeNull();
    });

    it('plays from the cue a diff row shows on a double-click', async () => {
        const root = drawPanel();
        showVideo(root, true);
        await settle();
        await settle();

        root.querySelector('.cue-diff__x')?.dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));

        expect(player.seek).toHaveBeenCalledWith(4.2);
        expect(player.play).toHaveBeenCalled();
    });

    it('mounts with the subtitle a panel chose and switches back to the source without repeating a switch', async () => {
        const root = drawPanel();
        const after = [{kind: /** @type {'ass'} */ ('ass'), text: '[Script Info]'}];
        useSubtitles(root, after);

        showVideo(root, true);
        await settle();
        await settle();

        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({subtitles: after});
        useSubtitles(root, after);
        expect(player.setSubtitles).not.toHaveBeenCalled();

        useSubtitles(root, null);
        expect(player.setSubtitles).toHaveBeenCalledWith([{kind: 'text', text: '1\n00:00:04,200 --> 00:00:05,000\nCue\n'}]);
        useSubtitles(root, null);
        expect(player.setSubtitles).toHaveBeenCalledTimes(1);
    });

    it('destroys the player once its host leaves the page', async () => {
        const root = drawPanel();
        showVideo(root, true);
        await settle();
        await settle();

        root.remove();
        releaseDetached();

        expect(player.destroy).toHaveBeenCalledTimes(1);
    });

    it('shows After first and switches to Before without remounting the video', async () => {
        const root = drawPanel();
        root.insertAdjacentHTML('beforeend', `<script type="application/json" data-fix-text>{"before":"Before text","after":"After text"}</script>
            <button data-action="subtitles.fix-video-mode" data-mode="before">Before</button>
            <button data-action="subtitles.fix-video-mode" data-mode="after">After</button>`);
        syncFixPlayer(root);
        showVideo(root, true);
        await settle();
        await settle();

        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1].subtitles).toEqual([{kind: 'text', text: 'After text'}]);
        /** @type {HTMLElement} */ (root.querySelector('[data-mode="before"]')).click();
        expect(player.setSubtitles).toHaveBeenCalledWith([{kind: 'text', text: 'Before text'}]);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
    });

    it('keeps a panel\'s still frame until Play is pressed, then mounts and plays', async () => {
        const root = drawPanel();
        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        host.dataset.stepPoster = '';
        root.insertAdjacentHTML('beforeend', '<button data-action="subtitles.video-start">Play</button>');

        showVideo(root, true);
        await settle();
        expect(host.hidden).toBe(true);
        expect(decideVideoPlayback).not.toHaveBeenCalled();

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.video-start"]')).click();
        await settle();
        await settle();
        expect(host.hidden).toBe(false);
        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({autoplay: true});

        showVideo(root, false);
        showVideo(root, true);
        expect(host.hidden).toBe(false);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
    });

    it('goes on in the video that took the place of the one it shows, also where a panel keeps a still frame', async () => {
        Object.assign(player, {isPlaying: () => true});
        player.video = Object.assign(new EventTarget(), {pause: vi.fn(), currentTime: 41.5, playbackRate: 1.5, volume: 0.4, muted: true});
        const root = drawPanel();
        showVideo(root, true);
        await settle();
        await settle();

        carryVideo(root, {12: 13});
        let host = replaceHost(root, 13);
        showVideo(root, true);
        // The second replacement comes before the player of the first one is there.
        carryVideo(root, {13: 14});
        host = replaceHost(root, 14);
        showVideo(root, true);
        await settle();
        await settle();

        expect(host.hidden).toBe(false);
        const mounted = vi.mocked(mountVideoPlayer).mock.calls.map((call) => call[1]);
        expect(mounted.map((options) => options.mediaFileId)).toEqual([12, 14]);
        expect(mounted[1]).toMatchObject({startSeconds: 41.5, autoplay: true});
        const video = /** @type {any} */ (player.video);
        video.playbackRate = 1;
        video.dispatchEvent(new Event('loadeddata'));
        expect([video.volume, video.muted, video.playbackRate]).toEqual([0.4, true, 1.5]);
    });

    it('plays the file the library names now, which is not the one the page drew where that one was replaced', async () => {
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file')
            ? new Response('1\n00:00:04,200 --> 00:00:05,000\nCue\n')
            : new Response('{"data":{"media_file_id":19}}'))));
        const root = drawPanel();

        showVideo(root, true);
        await settle();
        await settle();

        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({mediaFileId: 19, serveUrl: '/ui/files/19/serve'});
    });

    it('shows the sentence the subtitle route answers for a file too large to read, in place of the video', async () => {
        const sentence = 'The subtitle file is larger than 16 MB, which the player does not read.';
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file')
            ? new Response(JSON.stringify({ok: false, error: {code: 'too_large', message: sentence, meta: []}}), {status: 413, headers: {'Content-Type': 'application/json'}})
            : new Response('{"data":{}}'))));
        const root = drawPanel();

        showVideo(root, true);
        await settle();
        await settle();
        await settle();

        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        expect(mountVideoPlayer).not.toHaveBeenCalled();
        expect(decideVideoPlayback).not.toHaveBeenCalled();
        expect(host.hidden).toBe(false);
        expect(host.querySelector('.empty-state--error')?.textContent).toBe(sentence);
        expect(host.querySelector('.empty-state--error')?.closest('.sm-step-screen')?.parentElement).toBe(host);

        showVideo(root, false);
        showVideo(root, true);
        expect(mountVideoPlayer).not.toHaveBeenCalled();
        expect(host.querySelector('.empty-state--error')?.textContent).toBe(sentence);
    });

    it("draws in the dark theme, because the video's place is black in either theme", async () => {
        // The conversion question and the player's own messages are drawn into the black box, and the
        // light theme's text measures 1.43 to 1 on that black.
        /** @type {string[]} */
        const themes = [];
        vi.mocked(decideVideoPlayback).mockImplementation(async (host) => {
            themes.push(String(/** @type {HTMLElement} */ (host).dataset.theme));
            return /** @type {any} */ ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0});
        });
        const root = drawPanel();

        showVideo(root, true);
        await settle();
        await settle();

        expect(themes).toEqual(['dark']);
        expect(vi.mocked(mountVideoPlayer).mock.calls[0][0].closest('[data-theme]')?.getAttribute('data-theme')).toBe('dark');
    });

    it('plays with no subtitles when the subtitle route fails for another reason', async () => {
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file')
            ? new Response('{"ok":false}', {status: 500})
            : new Response('{"data":{}}'))));
        const root = drawPanel();

        showVideo(root, true);
        await settle();
        await settle();

        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({subtitles: []});
    });

    describe('an ASS file with unsaved edits', () => {
        const SOURCE = '[Events]\nDialogue: one\n';
        /** @param {string} own */
        const write = (own) => ({text: own.replace('one', 'two'), drawn: 'two'});

        async function mounted() {
            vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(String(url).includes('source-file') ? new Response(SOURCE) : new Response('{"data":{}}'))));
            player.replaceAssText = vi.fn().mockResolvedValue(true);
            const root = drawPanel();
            /** @type {HTMLElement} */ (root.querySelector('[data-step-player]')).dataset.playerKind = 'ass';
            return root;
        }

        it('is mounted with the edits, and each later edit is drawn in place', async () => {
            const root = await mounted();
            useEditedAss(root, write, () => []);
            showVideo(root, true);
            await settle();
            await settle();
            expect(vi.mocked(mountVideoPlayer).mock.calls[0][1].subtitles).toEqual([{kind: 'ass', text: write(SOURCE).text}]);

            useEditedAss(root, write, () => []);
            expect(player.replaceAssText).not.toHaveBeenCalled();
            useEditedAss(root, () => ({text: 'three', drawn: 'lean'}), () => []);
            await settle();

            expect(player.replaceAssText.mock.calls).toEqual([['three', 'lean']]);
            expect(player.setSubtitles).not.toHaveBeenCalled();
        });

        it('starts the renderer again where it cannot draw the edit in place', async () => {
            const root = await mounted();
            showVideo(root, true);
            await settle();
            await settle();
            player.replaceAssText.mockResolvedValue(false);

            useEditedAss(root, write, () => []);
            await settle();

            expect(player.setSubtitles.mock.calls).toEqual([[[{kind: 'ass', text: write(SOURCE).text}]]]);
        });

        it('shows the words alone where the edits do not fit the file', async () => {
            const root = await mounted();
            showVideo(root, true);
            await settle();
            await settle();

            useEditedAss(root, () => null, () => [{kind: 'text', text: 'words'}]);

            expect(player.setSubtitles).toHaveBeenCalledWith([{kind: 'text', text: 'words'}]);
        });
    });
});
