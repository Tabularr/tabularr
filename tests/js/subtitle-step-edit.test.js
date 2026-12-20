/**
 * The Edit step's cue editing: times a person types, the warnings, split, merge, shift, find and
 * replace, the text the video shows, and the list the Apply sends.
 */
import {afterEach, describe, expect, it} from 'vitest';
import {
    changesAsText,
    cueWarnings,
    oneCueAtATime,
    WARN_JOINED,
    WARN_SHORTENED,
    formatTime,
    mergeCues,
    paintEdit,
    parseShift,
    parseTime,
    replaceAll,
    resetEdit,
    sameAsFile,
    shiftCues,
    sortCues,
    splitCue,
    srtOf,
    WARN_BACKWARDS,
    WARN_BLANK,
    WARN_EMPTY,
    WARN_ENDED,
    WARN_OVERLAP,
} from 'app/subtitle-step-edit';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
import {applySources, beginStep, setCues, setFocus} from 'app/subtitle-step-table';
import {installActionDelegation} from 'app/actions';

installActionDelegation();

const cue = (start, end, text, from = '') => ({start, end, text, from});

afterEach(() => {
    document.body.replaceChildren();
    resetEdit();
    beginStep('', []);
});

describe('times', () => {
    it('writes and reads a time with hours, minutes, seconds, and milliseconds', () => {
        expect(formatTime(3723500)).toBe('1:02:03.500');
        expect(parseTime('1:02:03.500')).toBe(3723500);
        expect(parseTime('02:03,5')).toBe(123500);
        expect(parseTime('7.25')).toBe(7250);
        expect(parseTime('soon')).toBeNull();
    });

    it('reads a shift in seconds, with a minus sign for earlier', () => {
        expect(parseShift('-1.5')).toBe(-1500);
        expect(parseShift('+2')).toBe(2000);
        expect(parseShift('')).toBeNull();
        expect(parseShift('a')).toBeNull();
    });
});

describe('warnings', () => {
    it('warns of an overlap, an end before its start, and a cue with no text', () => {
        const warnings = cueWarnings([cue(0, 1500, 'One'), cue(1000, 900, 'Two'), cue(2000, 3000, ' ')]);

        expect(warnings[0]).toEqual([WARN_OVERLAP]);
        expect(warnings[1]).toEqual([WARN_BACKWARDS]);
        expect(warnings[2]).toEqual([WARN_EMPTY]);
    });

    it('says that a save ends a cue of a track where it starts, when it ends before that', () => {
        expect(cueWarnings([cue(1000, 900, 'Two')], false, new Set(), true)).toEqual([[WARN_ENDED]]);
        expect(cueWarnings([cue(1000, 900, 'Two')], true, new Set(), true)).toEqual([[WARN_ENDED]]);
    });

    it('tells a cue that had no text in the file, which a save keeps, from one a person emptied', () => {
        const cues = [cue(0, 900, '', 'a'), cue(1000, 1900, '', 'b'), cue(2000, 2900, '')];

        expect(cueWarnings(cues, false, new Set(['a']))).toEqual([[WARN_BLANK], [WARN_EMPTY], [WARN_EMPTY]]);
        expect(cueWarnings(cues, true, new Set(['a']))[0]).toEqual([WARN_EMPTY]);
    });
});

describe('a video that shows one cue at a time', () => {
    const cues = [cue(1000, 6000, 'Long'), cue(3000, 4000, 'Inner'), cue(8000, 9000, 'One'), cue(8000, 11000, 'Two'), cue(10000, 12000, 'Next'), cue(11000, 13000, '')];

    it('says which cues a save ends sooner and which it joins', () => {
        expect(cueWarnings(cues, true)).toEqual([[WARN_SHORTENED], [], [WARN_JOINED], [WARN_JOINED, WARN_SHORTENED], [], [WARN_EMPTY]]);
    });

    it.each(JSON.parse(readFileSync(resolve(process.cwd(), 'tests/Fixtures/one-cue-at-a-time.json'), 'utf8')))('writes what the server does: $name', ({cues: own, saved}) => {
        expect(oneCueAtATime(own)).toEqual(saved);
    });

    it('keeps the warning of an overlap for every other video and file', () => {
        expect(cueWarnings(cues)[0]).toEqual([WARN_OVERLAP]);
    });

    it('gives the cues a save writes', () => {
        expect(oneCueAtATime(cues)).toEqual([cue(1000, 3000, 'Long'), cue(3000, 4000, 'Inner'), cue(8000, 10000, 'One\nTwo'), cue(10000, 12000, 'Next')]);
        expect(oneCueAtATime([cue(0, 1000, 'Below'), cue(0, 2000, '{\\an8}Above')])).toEqual([cue(0, 2000, 'Above\nBelow')]);
        expect(oneCueAtATime([cue(0, 1000, '{\\an8}A'), cue(0, 900, '{\\an8}B')])).toEqual([cue(0, 1000, '{\\an8}A\nB')]);
    });
});

describe('changes', () => {
    it('splits a cue at the cursor, at the video time when it lies inside the cue', () => {
        const [first, second] = splitCue(cue(1000, 3000, 'Visit ads.example I will be back', 'k1'), 17, 2200);

        expect(first).toEqual(cue(1000, 2200, 'Visit ads.example', 'k1'));
        expect(second).toEqual(cue(2200, 3000, 'I will be back', 'k1'));
    });

    it('splits by the share of the text when the video time is outside the cue', () => {
        const [first] = splitCue(cue(0, 1000, 'abcd'), 1, null);

        expect(first.end).toBe(250);
    });

    it('merges a cue with the next, each text on its own line', () => {
        expect(mergeCues(cue(0, 1000, 'One', 'a'), cue(900, 2000, 'Two', 'b'))).toEqual(cue(0, 2000, 'One\nTwo', 'a'));
    });

    it('shifts the checked cues and never before the start of the video', () => {
        const shifted = shiftCues([cue(500, 1500, 'A'), cue(3000, 4000, 'B')], [0, 1], -1000);

        expect(shifted).toEqual([cue(0, 1000, 'A'), cue(2000, 3000, 'B')]);
    });

    it('moves the times inside a WebVTT cue with the cue, and those of no other format', () => {
        const spoken = cue(1000, 3000, 'One <00:00:02.000>two');

        expect(shiftCues([spoken], [0], 500, true)).toEqual([cue(1500, 3500, 'One <00:00:02.500>two')]);
        expect(shiftCues([spoken], [0], 500)).toEqual([cue(1500, 3500, 'One <00:00:02.000>two')]);
    });

    it('replaces every match and counts the matches and the cues', () => {
        const replaced = replaceAll([cue(0, 1, 'go go'), cue(1, 2, 'no'), cue(2, 3, 'go')], 'go', 'stop');

        expect(replaced.count).toBe(3);
        expect(replaced.changed).toBe(2);
        expect(replaced.cues[0].text).toBe('stop stop');
    });

    it('sorts by start and remembers where each cue was', () => {
        const sorted = sortCues([cue(2000, 3000, 'B'), cue(0, 1000, 'A')]);

        expect(sorted.cues.map((c) => c.text)).toEqual(['A', 'B']);
        expect(sorted.order).toEqual([1, 0]);
    });

    it('gives the video SubRip text without the cues that would show nothing', () => {
        expect(srtOf([cue(1000, 2500, 'Hi'), cue(3000, 4000, '')])).toBe('1\n00:00:01,000 --> 00:00:02,500\nHi\n');
    });

    it('tells the file own list from a changed one', () => {
        expect(sameAsFile([cue(0, 1, 'A', 'k')], [cue(0, 1, 'A', 'k')])).toBe(true);
        expect(sameAsFile([cue(0, 1, 'B', 'k')], [cue(0, 1, 'A', 'k')])).toBe(false);
    });
});

describe('the panel', () => {
    function panel(cues) {
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.innerHTML = '<div data-step-action="edit"><script type="application/json" data-edit-cues data-key="external:1"></script>'
            + '<div data-edit-warnings></div><div data-edit-table></div>'
            + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button></div>';
        root.querySelector('[data-edit-cues]').textContent = JSON.stringify(cues);
        document.body.append(root);
        return root;
    }

    it('draws a row for each cue with its times and text, and sends nothing until a cue changes', () => {
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        const root = panel([{key: '1000:a', start: 1000, end: 2000, text: 'Hello'}, {key: '3000:b', start: 3000, end: 2500, text: 'Bye'}]);

        paintEdit(root);

        expect(root.querySelectorAll('[data-edit-row]')).toHaveLength(2);
        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="start"]').value).toBe('0:00:01.000');
        expect(root.querySelector('[data-edit-row="1"] textarea').value).toBe('Bye');
        expect(root.querySelector('[data-edit-warnings]').textContent.replace(/\s/g, ' ')).toBe('1 cue ends before it starts.');
        expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(true);
        expect(applySources()[0].cues).toBeUndefined();
    });

    it('sends the whole list once a cue is edited, and undo takes the edit back', async () => {
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        const root = panel([{key: '1000:a', start: 1000, end: 2000, text: 'Hello'}]);
        paintEdit(root);

        const text = root.querySelector('[data-edit-row="0"] textarea');
        text.value = 'Hello there';
        text.dispatchEvent(new Event('change', {bubbles: true}));

        expect(applySources()[0].cues).toEqual([{start: 1000, end: 2000, text: 'Hello there', from: '1000:a'}]);
        // A file that turns edited is drawn again by the server, whose step 2 paints the panel.
        await new Promise((resolve) => setTimeout(resolve, 0));
        paintEdit(root);

        expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(false);
        root.querySelector('[data-action="subtitles.edit-undo"]').click();

        expect(applySources()[0].cues).toBeUndefined();
    });

    it('tells what a person changed, moved, added, and deleted as text to copy', () => {
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        const cues = [{key: 'a', start: 1000, end: 2000, text: 'Stays'}, {key: 'b', start: 3000, end: 4000, text: 'Was'}, {key: 'c', start: 5000, end: 6000, text: 'Gone'}];
        paintEdit(panel(cues));
        expect(changesAsText('external:1')).toBe('');

        setCues('external:1', [cue(1000, 2000, 'Stays', 'a'), cue(3000, 4500, 'Was', 'b'), cue(8000, 9000, 'Mine')]);

        expect(changesAsText('external:1')).toBe('0:00:03.000 --> 0:00:04.500\nWas\n\n0:00:05.000 --> 0:00:06.000\n(Deleted) Gone\n\n0:00:08.000 --> 0:00:09.000\nMine');
    });

    it('shows the edits a save did not write, where the subtitle still holds their cues', () => {
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        setCues('external:1', [cue(1000, 2000, 'Hello there', '1000:Hello'), cue(5000, 6000, 'Inserted')]);
        const root = panel([{key: '1000:Hello', start: 1000, end: 2000, text: 'Hello'}, {key: '3000:Bye', start: 3000, end: 4000, text: 'Bye'}]);

        paintEdit(root);

        expect([...root.querySelectorAll('textarea')].map((box) => box.value)).toEqual(['Hello there', 'Inserted']);
    });
});
