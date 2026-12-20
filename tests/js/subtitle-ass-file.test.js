/**
 * An ASS or SSA file with a person's unsaved edits, as the video of the Edit step shows it. The
 * examples in the fixture are read by SubtitleCueEditorTest too, which holds them to what a save
 * writes, so the browser and the server cannot drift apart.
 */
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
import {describe, expect, it} from 'vitest';
import {editedEventFile, plainCues, plainText, readEventFile, withoutAttachments} from 'app/subtitle-ass-file';

const examples = JSON.parse(readFileSync(resolve(process.cwd(), 'tests/Fixtures/edited-event-files.json'), 'utf8'));

describe('the text a save writes', () => {
    it.each(examples.map((example) => [example.name, example]))('%s', (_, example) => {
        const file = readEventFile(example.file);
        const order = new Map(file.places.map((place, index) => [`k${index}`, index]));
        const cues = example.cues.map((cue) => ({...cue, from: cue.from === null ? '' : `k${cue.from}`}));

        expect(editedEventFile(file, cues, order)).toBe(example.written);
    });

    it('writes a file nobody edited back as it was, with every row it cannot read', () => {
        const text = '[Events]\r\nDialogue: broken\r\nDialogue: 0,0:00:02.00,0:00:03.00,Default,,0,0,0,,Late\r\nDialogue: 0,0:00:01:50,0:00:02.00,Default,,0,0,0,,Early\r\n; note';
        const file = readEventFile(text);
        const cues = file.places.map((place, index) => ({...file.pieces[place].event, from: `k${index}`}));

        expect(cues.map(({start}) => start)).toEqual([2000, 1500]);
        expect(editedEventFile(file, cues.toReversed(), new Map([['k0', 0], ['k1', 1]]))).toBe(text);
    });
});

describe('the fonts inside a file', () => {
    it('are left out of text for a renderer that holds them, and nothing else is', () => {
        const text = '[Script Info]\nTitle: x\n[Fonts]\nfontname: a.ttf\n[!!#]\nABC\n[Graphics]\nfilename: b.png\nDEF\n[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,[Fonts] on the wall\n';

        expect(withoutAttachments(text)).toBe('[Script Info]\nTitle: x\n[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,[Fonts] on the wall\n');
        expect(withoutAttachments('[Events]\nx')).toBe('[Events]\nx');
    });
});

describe('the words of a file whose styles cannot be drawn', () => {
    it('hold no tag, no drawing, and no comment', () => {
        const event = (kind, text) => `${kind}: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,${text}\n`;
        const text = `[Events]\n${event('Dialogue', '{\\an8\\i1}Hush\\h{\\i0}now\\Nplease')}${event('Comment', 'hidden')}${event('Dialogue', '{\\p1}m 0 0 l 9 9{\\p0}')}`;

        expect(plainCues(text)).toEqual([{start: 1, end: 2.5, text: 'Hush\u00A0now\nplease'}]);
        expect(plainText('{\\p1}m 0 0{\\p0}a {b')).toBe('a {b');
    });
});
