import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
import {describe, expect, it} from 'vitest';
import {cueDirection, shownText, withMovedTimes, writtenText} from '../../web/assets/js/app/subtitle-cue-text.js';

// WebVttCueTextTest reads the same examples, so the browser and the server write one text.
const examples = JSON.parse(readFileSync(resolve(process.cwd(), 'tests/Fixtures/webvtt-cue-text.json'), 'utf8'));

describe('the text of a WebVTT cue', () => {
    it.each(examples.shown)('shows $name', ({written, shown}) => {
        expect(shownText(written)).toBe(shown);
    });

    it.each(examples.written)('writes $name', ({shown, before, written}) => {
        expect(writtenText(shown, before)).toBe(written);
    });

    it.each(examples.shown)('writes $name back as the file had it', ({written, shown}) => {
        expect(shownText(writtenText(shown, shown))).toBe(shown);
        expect(writtenText(shown, shown).replaceAll('&gt;', '>')).toBe(written.replaceAll('&gt;', '>'));
    });

    it('moves the times inside the text and keeps how they are written', () => {
        expect(withMovedTimes('a <00:01.500>b <00:00:59.900>c <i>d</i>', 250)).toBe('a <00:01.750>b <00:01:00.150>c <i>d</i>');
        expect(withMovedTimes('a <59:59.900>b', 200)).toBe('a <01:00:00.100>b');
        expect(withMovedTimes('a <00:01.500>b', -2000)).toBe('a <00:00.000>b');
    });
});

describe('the direction of a text box', () => {
    it('is found by the browser for words alone, and from the words where tags stand before them', () => {
        expect(cueDirection('مرحبا.')).toBe('auto');
        expect(cueDirection('Hello, مرحبا')).toBe('auto');
        expect(cueDirection('<i>مرحبا.</i>')).toBe('rtl');
        expect(cueDirection('{\\an8\\i1}שלום (hi).')).toBe('rtl');
        expect(cueDirection('<i>Hello</i> مرحبا')).toBe('ltr');
        expect(cueDirection('&lrm;مرحبا')).toBe('rtl');
        expect(cueDirection('{\\an8}...')).toBe('auto');
    });
});
