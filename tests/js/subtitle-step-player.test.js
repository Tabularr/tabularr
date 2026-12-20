/**
 * The optional video of a step 2 panel: mounted the first time it shows, playing from a cue
 * on a double-click, and destroyed when its host leaves the page.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {mountVideoPlayer} from 'app/player-mount';
import {decideVideoPlayback} from 'app/playback-consent';
import {releaseDetached, showVideo, syncFixPlayer, useEditedAss, useSubtitles} from 'app/subtitle-step-player';
import {forgetAudioPicks} from 'app/subtitle-audio';

vi.mock('app/player-mount', () => ({mountVideoPlayer: vi.fn()}));
vi.mock('app/playback-consent', () => ({decideVideoPlayback: vi.fn()}));

function drawPanel() {
    document.body.innerHTML = `<div id="subtitle-manager">
        <div data-step-player data-video-id="12" data-source="external:12:/tv/show.en.srt" data-player-kind="text" hidden></div>
        <div data-diff><div class="diff-view__row" data-start="4200"><span class="cue-diff__x">Cue</span></div></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

/** Lets the mount's fetches and decisions settle. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('the optional video of step 2', () => {
    beforeAll(() => installActionDelegation());
    /** @type {{destroy: ReturnType<typeof vi.fn>, seek: ReturnType<typeof vi.fn>, play: ReturnType<typeof vi.fn>, setSubtitles: ReturnType<typeof vi.fn>, video: {pause: ReturnType<typeof vi.fn>}}} */
    let player;

    beforeEach(() => {
        player = {destroy: vi.fn(), seek: vi.fn(), play: vi.fn(), setSubtitles: vi.fn().mockResolvedValue(undefined), video: {pause: vi.fn()}};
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

        showVideo(root, false);
        showVideo(root, true);
        expect(mountVideoPlayer).not.toHaveBeenCalled();
        expect(host.querySelector('.empty-state--error')?.textContent).toBe(sentence);
    });

    it("draws in the dark theme, because the video's place is black in either theme", async () => {
        // The conversion question and the player's own messages are drawn into the host, and the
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
