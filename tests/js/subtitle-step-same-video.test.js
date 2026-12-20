/**
 * Another subtitle of the same video in step 2 keeps the player, so the video stays where it was and
 * plays on, with the other subtitle, the sound of its language, and nothing of the one before.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {mountVideoPlayer} from 'app/player-mount';
import {decideVideoPlayback} from 'app/playback-consent';
import {dropParked, keepPlayer, parkedPlayer, parkPlayer, releaseDetached, showVideo, stepPlayer, useEditedAss, useSubtitles} from 'app/subtitle-step-player';
import {forgetAudioPicks} from 'app/subtitle-audio';

vi.mock('app/player-mount', () => ({mountVideoPlayer: vi.fn()}));
vi.mock('app/playback-consent', () => ({decideVideoPlayback: vi.fn()}));

const AUDIO = [
    {index: 0, language: 'en', language_name: 'English', display_format: 'AAC', channels: 2, is_default: true},
    {index: 1, language: 'fr', language_name: 'French', display_format: 'AAC', channels: 2, is_default: false},
];
const key = (name) => `external:12:/tv/show.${name}`;
const settle = async () => {
    for (let turn = 0; turn < 6; turn++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

/** @type {Record<string, string | {tooLarge: string} | Promise<string>>} what the route answers for each subtitle */
let files;
/** @type {any[]} */
let players;

const newPlayer = (host) => {
    const root = document.createElement('div');
    const video = document.createElement('video');
    root.append(video);
    host.append(root);
    let playing = false;
    const player = {
        video, root,
        destroy: vi.fn(() => root.remove()), seek: vi.fn(),
        play: vi.fn(() => {
            playing = true;
        }),
        pause: vi.fn(() => {
            playing = false;
        }),
        isPlaying: () => playing,
        setSubtitles: vi.fn().mockResolvedValue(undefined), setAudio: vi.fn().mockResolvedValue(undefined), replaceAssText: vi.fn().mockResolvedValue(true),
    };
    players.push(player);
    return player;
};

function drawn(name, kind = 'text', videoId = 12) {
    const host = document.createElement('div');
    Object.assign(host.dataset, {stepPlayer: '', videoId: String(videoId), source: name, playerKind: kind, stepKeep: `player:${videoId}`});
    return host;
}

function open(name, kind = 'text') {
    document.body.innerHTML = `<div id="subtitle-manager"><div class="sm-row" data-key="${key('en.srt')}" data-language="en"></div>
        <div class="sm-row" data-key="${key('fr.srt')}" data-language="fr"></div><div data-slot></div></div>`;
    const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
    root.querySelector('[data-slot]').append(drawn(key(name), kind));
    showVideo(root, true);
    return root;
}

/** What a redraw of step 2 does with the host it keeps. */
function choose(root, name, kind = 'text') {
    const host = root.querySelector('[data-step-player]');
    const next = drawn(key(name), kind);
    root.querySelector('[data-slot]').replaceChildren(next);
    next.replaceWith(host);
    keepPlayer(host, next);
    return host;
}

beforeEach(() => {
    players = [];
    files = {'en.srt': 'English words', 'fr.srt': 'French words', 'de.ass': '[Events]\nDialogue: one\n', 'es.ass': '[Events]\nDialogue: uno\n'};
    vi.mocked(mountVideoPlayer).mockImplementation(/** @type {any} */ (newPlayer));
    vi.mocked(decideVideoPlayback).mockResolvedValue(/** @type {any} */ ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0}));
    vi.stubGlobal('fetch', vi.fn(async (url) => {
        if (!String(url).includes('source-file')) {
            return new Response(JSON.stringify({data: {audio_tracks: AUDIO}}));
        }
        const name = new URLSearchParams(String(url).split('?')[1]).get('source').split('show.')[1];
        const file = await files[name];
        if (file === undefined) {
            return new Response('{"ok":false}', {status: 404});
        }
        return typeof file === 'object'
            ? new Response(JSON.stringify({ok: false, error: {code: 'too_large', message: file.tooLarge}}), {status: 413})
            : new Response(file);
    }));
    forgetAudioPicks();
});

afterEach(() => {
    document.body.replaceChildren();
    releaseDetached();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

describe('another subtitle of the same video', () => {
    it('shows on the player that plays, which goes on', async () => {
        const root = open('en.srt');
        await settle();
        players[0].play();

        const host = choose(root, 'fr.srt');
        showVideo(root, true);
        await settle();

        expect(players.length).toBe(1);
        expect(players[0].destroy).not.toHaveBeenCalled();
        expect(players[0].isPlaying()).toBe(true);
        expect(host.dataset.source).toBe(key('fr.srt'));
        expect(players[0].setSubtitles.mock.calls).toEqual([[[]], [[{kind: 'text', text: 'French words'}]]]);
    });

    it('plays the sound of the other subtitle\'s language, and keeps a track the person picked', async () => {
        const root = open('en.srt');
        await settle();
        choose(root, 'fr.srt');
        await settle();

        expect(players[0].setAudio.mock.calls).toEqual([[1]]);
        expect(root.querySelectorAll('.sm-audio input').length).toBe(1);
        expect(root.querySelector('.sm-audio input').value).toContain('French');

        choose(root, 'fr.srt');
        await settle();
        expect(players[0].setAudio).toHaveBeenCalledTimes(1);

        root.querySelector('.sm-audio .combobox-toggle').click();
        [...document.querySelectorAll('.combobox-menu [role="option"], .combobox-menu .menu-item')].find((option) => option.textContent.includes('English')).click();
        expect(players[0].setAudio.mock.calls).toEqual([[1], [0]]);
        choose(root, 'en.srt');
        choose(root, 'fr.srt');
        await settle();
        expect(players[0].setAudio, 'the track that plays is not started again').toHaveBeenCalledTimes(2);
    });

    it('never shows the unsaved edits of one subtitle on another', async () => {
        const root = open('de.ass', 'ass');
        useEditedAss(root, (source) => ({text: source + 'Dialogue: edited', drawn: 'edited'}), () => []);
        await settle();
        choose(root, 'es.ass', 'ass');
        await settle();

        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'ass', text: files['es.ass']}]]);
        expect(JSON.stringify(players[0].setSubtitles.mock.calls)).not.toContain('edited');
        // The choice of a step, such as Before, is of the subtitle it was made for too.
        choose(root, 'en.srt');
        useSubtitles(root, [{kind: 'text', text: 'the words before'}]);
        choose(root, 'fr.srt');
        await settle();
        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'text', text: 'French words'}]]);
    });

    it('puts the edits of the other subtitle in its own text once that is read, and shows nothing until then', async () => {
        const root = open('de.ass', 'ass');
        await settle();
        let arrive;
        files['es.ass'] = new Promise((resolve) => {
            arrive = () => resolve('[Events]\nDialogue: uno\n');
        });
        choose(root, 'es.ass', 'ass');
        const write = vi.fn((source) => ({text: source.replace('uno', 'dos'), drawn: 'dos'}));
        useEditedAss(root, write, () => [{kind: 'text', text: 'words'}]);
        await settle();

        expect(write).not.toHaveBeenCalled();
        expect(players[0].setSubtitles.mock.calls).toEqual([[[]]]);
        arrive();
        await settle();
        expect(write.mock.calls).toEqual([['[Events]\nDialogue: uno\n']]);
        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'ass', text: '[Events]\nDialogue: dos\n'}]]);
    });

    it('shows the words of an ASS track whose text cannot be read, as one of a copy that waits in Staged Files', async () => {
        const root = open('de.ass', 'ass');
        await settle();
        choose(root, 'waiting.ass', 'ass');
        useEditedAss(root, () => null, () => [{kind: 'text', text: 'words'}]);
        await settle();

        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'text', text: 'words'}]]);
    });

    it('leaves out the text of a subtitle that was passed by before it was read', async () => {
        const root = open('en.srt');
        await settle();
        let arrive;
        files['de.ass'] = new Promise((resolve) => {
            arrive = () => resolve('late');
        });
        choose(root, 'de.ass', 'ass');
        choose(root, 'fr.srt');
        await settle();
        arrive();
        await settle();

        expect(JSON.stringify(players[0].setSubtitles.mock.calls)).not.toContain('late');
        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'text', text: 'French words'}]]);
    });

    it('is the one the player starts with when it was chosen while the video was still prepared', async () => {
        let answer;
        vi.mocked(decideVideoPlayback).mockReturnValue(new Promise((resolve) => {
            answer = () => resolve(/** @type {any} */ ({outcome: 'play', canDirectPlay: false, videoCodecParam: '&vcodec=h264', audioIndex: 0}));
        }));
        const root = open('en.srt');
        await settle();
        choose(root, 'fr.srt');
        await settle();
        answer();
        await settle();

        expect(decideVideoPlayback).toHaveBeenCalledTimes(1);
        expect(mountVideoPlayer).toHaveBeenCalledTimes(1);
        expect(vi.mocked(mountVideoPlayer).mock.calls[0][1]).toMatchObject({subtitles: [{kind: 'text', text: 'French words'}], audioIndex: 1});
    });

    it('that is too large says so in the video\'s place, and the video goes on with the next one', async () => {
        files['fr.srt'] = {tooLarge: 'The subtitle file is too large.'};
        const root = open('en.srt');
        await settle();
        players[0].play();
        const host = choose(root, 'fr.srt');
        await settle();

        expect(host.querySelector('.sm-step-player-refusal').textContent).toContain('too large');
        expect(host.dataset.refused).toBe('');
        expect(players[0].isPlaying()).toBe(false);
        choose(root, 'en.srt');
        await settle();

        expect(host.querySelector('.sm-step-player-refusal')).toBeNull();
        expect(host.dataset.refused).toBeUndefined();
        expect(players[0].isPlaying()).toBe(true);
        expect(players.length).toBe(1);
    });

    it('does not play on behind a video the person hid while its subtitle was too large', async () => {
        files['fr.srt'] = {tooLarge: 'The subtitle file is too large.'};
        const root = open('en.srt');
        await settle();
        players[0].play();
        choose(root, 'fr.srt');
        await settle();
        showVideo(root, false);
        choose(root, 'en.srt');
        showVideo(root, false);
        await settle();

        expect(players[0].isPlaying()).toBe(false);
    });

    it('after one that was too large from the start shows the video', async () => {
        files['fr.srt'] = {tooLarge: 'The subtitle file is too large.'};
        const root = open('fr.srt');
        await settle();
        expect(players.length).toBe(0);
        choose(root, 'en.srt');
        await settle();

        expect(players.length).toBe(1);
        expect(root.querySelector('.sm-step-player-refusal')).toBeNull();
    });

    it('starts a video that could not play anew', async () => {
        const root = open('en.srt');
        await settle();
        players[0].video.remove();
        choose(root, 'fr.srt');
        await settle();

        expect(players[0].destroy).toHaveBeenCalledTimes(1);
        expect(players.length).toBe(2);
    });
});

describe('a step that shows no video for a while', () => {
    it('keeps the player of the video paused and out of reach, and goes on where it was', async () => {
        const root = open('en.srt');
        await settle();
        players[0].play();
        const host = root.querySelector('[data-step-player]');
        root.querySelector('[data-slot]').replaceChildren();
        parkPlayer(root, host);
        releaseDetached();

        expect(stepPlayer(root)).toBeNull();
        expect(players[0].isPlaying()).toBe(false);
        expect(players[0].destroy).not.toHaveBeenCalled();
        expect(parkedPlayer(root)).toBe(host);

        const next = drawn(key('fr.srt'));
        root.querySelector('[data-slot]').replaceChildren(next);
        next.replaceWith(host);
        keepPlayer(host, next);
        await settle();

        expect(stepPlayer(root)).toBe(players[0]);
        expect(players[0].isPlaying()).toBe(true);
        expect(parkedPlayer(root)).toBeNull();
    });

    it('stays paused when a Play key reaches it out of sight, and plays once it shows again', async () => {
        const root = open('en.srt');
        await settle();
        const host = root.querySelector('[data-step-player]');
        const pressPlay = () => {
            players[0].play();
            players[0].video.dispatchEvent(new Event('play'));
        };
        root.querySelector('[data-slot]').replaceChildren();
        parkPlayer(root, host);
        pressPlay();
        expect(players[0].isPlaying()).toBe(false);

        const next = drawn(key('en.srt'));
        root.querySelector('[data-slot]').replaceChildren(next);
        next.replaceWith(host);
        keepPlayer(host, next);
        expect(players[0].isPlaying()).toBe(true);
        players[0].pause();
        pressPlay();
        expect(players[0].isPlaying()).toBe(true);
    });

    it('lets go of the player when the step closes', async () => {
        const root = open('en.srt');
        await settle();
        parkPlayer(root, root.querySelector('[data-step-player]'));
        dropParked(root);
        releaseDetached();

        expect(players[0].destroy).toHaveBeenCalledTimes(1);
    });

    it('lets go of the player when the dialog is closed with the step open, parked or not', async () => {
        open('en.srt');
        await settle();
        document.getElementById('subtitle-manager').remove();
        await settle();
        expect(players[0].destroy).toHaveBeenCalledTimes(1);

        const root = open('en.srt');
        await settle();
        parkPlayer(root, root.querySelector('[data-step-player]'));
        await settle();
        expect(players[1].destroy).not.toHaveBeenCalled();
        root.remove();
        await settle();
        expect(players[1].destroy).toHaveBeenCalledTimes(1);
    });

    it('gives a step that chose its own text that text alone', async () => {
        const root = open('en.srt');
        useSubtitles(root, [{kind: 'text', text: 'After'}]);
        await settle();
        choose(root, 'fr.srt');
        useSubtitles(root, [{kind: 'text', text: 'After, French'}]);
        await settle();

        expect(players[0].setSubtitles.mock.lastCall).toEqual([[{kind: 'text', text: 'After, French'}]]);
    });
});
