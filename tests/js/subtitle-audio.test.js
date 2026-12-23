/**
 * The audio track menu of Edit Subtitles' players: it starts on the subtitle's language, names
 * each track as the Media page's player does, and a pick holds for its video until the dialog
 * opens again.
 */
import {afterEach, describe, expect, it, vi} from 'vitest';
import {createComboBox} from 'app/combobox';
import {audioBar, drawAudioMenu, forgetAudioPicks, startingAudio, subtitleLanguage} from 'app/subtitle-audio';

vi.mock('app/combobox', () => ({createComboBox: vi.fn()}));

const TRACKS = [
    {index: 0, language: 'ja', language_name: 'Japanese', display_format: 'AAC', channels: 2, is_default: true},
    {index: 1, language: 'en', language_name: 'English', display_format: 'AC-3', channels: 6, is_default: false},
    {index: 2, language: 'en', language_name: 'English', title: 'Commentary', display_format: 'AAC', channels: 2, is_default: false},
];

describe('the audio track menu of Edit Subtitles', () => {
    afterEach(() => {
        forgetAudioPicks();
        document.body.innerHTML = '';
        vi.clearAllMocks();
    });

    it('starts on the first track in the subtitle\'s language, else on what playback chose', () => {
        expect(startingAudio(12, TRACKS, 'en', 0)).toBe(1);
        expect(startingAudio(12, TRACKS, 'EN', 0)).toBe(1);
        expect(startingAudio(12, TRACKS, 'fr', 0)).toBe(0);
        expect(startingAudio(12, TRACKS, '', 2)).toBe(2);
        expect(startingAudio(12, [{...TRACKS[1]}, {...TRACKS[2], is_default: true}], 'en', 0)).toBe(2, 'The default among the matches wins.');
    });

    it('starts on the track a check against the audio listened to, before the subtitle\'s language, but never over a person\'s pick', () => {
        expect(startingAudio(12, TRACKS, 'en', 0, 0)).toBe(0, 'An English subtitle checked against the Japanese original plays the original.');
        expect(startingAudio(12, TRACKS, 'en', 0, 7)).toBe(1, 'A track the video does not have is passed over.');
        expect(startingAudio(12, TRACKS, 'en', 0, null)).toBe(1);
        drawAudioMenu(audioBar(document.body.appendChild(document.createElement('div'))), 12, TRACKS, 1, {setAudio: vi.fn().mockResolvedValue(undefined)});
        vi.mocked(createComboBox).mock.calls[0][0].onChange('2');
        expect(startingAudio(12, TRACKS, 'en', 0, 0)).toBe(2, 'The person\'s pick holds.');
    });

    it('names each track as the Media page does, and a pick switches the audio and holds for the video', () => {
        const host = document.createElement('div');
        document.body.append(host);
        const player = {setAudio: vi.fn().mockResolvedValue(undefined)};
        const picks = vi.fn();

        drawAudioMenu(audioBar(host), 12, TRACKS, 1, player, picks);

        const options = vi.mocked(createComboBox).mock.calls[0][0];
        expect(options.options.map((option) => option.label)).toEqual(['Japanese [AAC] [2ch]', 'English [AC-3] [6ch]', 'Commentary [English] [AAC] [2ch]']);
        expect(options.selectedValue).toBe('1');
        options.onChange('2');
        expect(player.setAudio).toHaveBeenCalledWith(2);
        expect(picks).toHaveBeenCalledWith(2);
        expect(startingAudio(12, TRACKS, 'ja', 0)).toBe(2, 'A pick holds while the dialog moves between the video\'s subtitles.');
        expect(startingAudio(13, TRACKS, 'ja', 0)).toBe(0, 'Another video starts on its own.');

        forgetAudioPicks();
        expect(startingAudio(12, TRACKS, 'ja', 0)).toBe(0);
    });

    it('draws nothing for a video with one audio track, and keeps one bar a host', () => {
        const host = document.createElement('div');
        const bar = audioBar(host);
        drawAudioMenu(bar, 12, [TRACKS[0]], 0, {setAudio: vi.fn()});

        expect(bar.hidden).toBe(true);
        expect(createComboBox).not.toHaveBeenCalled();
        expect(audioBar(host)).toBe(bar);
    });

    it('says Audio beside the music icon, names the menu for a screen reader, and shows a cut track name in the app\'s tooltip', () => {
        const bar = audioBar(document.body.appendChild(document.createElement('div')));
        drawAudioMenu(bar, 12, TRACKS, 1, {setAudio: vi.fn()});

        expect(bar.querySelector('.sm-audio-label')?.textContent?.trim()).toBe('Audio');
        expect(bar.querySelector('.sm-audio-label i')?.className).toContain('fa-music');
        expect(vi.mocked(createComboBox).mock.calls[0][0]).toMatchObject({ariaLabel: 'Audio', className: 'combobox--xs', clippedTooltip: true});
    });

    it('gives a track whose title its label shortens the whole title as a tooltip, and no other', () => {
        const long = {...TRACKS[2], title: 'Commentary by the Director and the Editor'};
        drawAudioMenu(audioBar(document.createElement('div')), 12, [TRACKS[0], long], 0, {setAudio: vi.fn()});

        expect(vi.mocked(createComboBox).mock.calls[0][0].options.map((option) => [option.label, option.title])).toEqual([
            ['Japanese [AAC] [2ch]', undefined],
            ['Commentary by the Directo… [English] [AAC] [2ch]', 'Commentary by the Director and the Editor [English] [AAC] [2ch]'],
        ]);
    });

    it('reads the subtitle\'s language from its row in the dialog\'s tree', () => {
        document.body.innerHTML = `<div id="subtitle-manager">
            <div class="sm-row" data-key="external:12:/tv/a&quot;b.en.srt" data-language="en"></div>
            <div class="sm-row" data-key="embedded:12:order:3" data-language="??"></div></div>`;

        expect(subtitleLanguage('external:12:/tv/a"b.en.srt')).toBe('en');
        expect(subtitleLanguage('embedded:12:order:3')).toBe('');
        expect(subtitleLanguage('embedded:12:order:9')).toBe('');
    });

    it('reads a received file\'s language from its row in the Upload step, which holds the one a person chose there', () => {
        document.body.innerHTML = `<div id="subtitle-manager">
            <div class="sm-row sm-row-received" data-received-id="a1"></div>
            <table><tbody><tr data-step-row="received:a1" data-language="en"></tr><tr data-step-row="received:b2" data-language=""></tr></tbody></table></div>`;

        expect(subtitleLanguage('received:a1')).toBe('en');
        expect(startingAudio(12, TRACKS, subtitleLanguage('received:a1'), 0)).toBe(1, 'The preview of an English file starts on the English audio.');
        expect(subtitleLanguage('received:b2')).toBe('');
    });
});
