/**
 * The Edit step's rows: the Duration, Gap, and Chars/sec columns and their tints, a row selected
 * by a click as the main page selects rows, the selection and the checkboxes as one state, Set In
 * and Set Out, a double-click that moves the video, and the arrow keys in a time box.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const player = {video: {currentTime: 0}, seek: vi.fn(), play: vi.fn()};

vi.mock('app/subtitle-step-player', () => ({
    stepPlayer: () => player,
    useSubtitles: () => {},
}));

const {
    MAX_CPS,
    MAX_DURATION,
    MIN_DURATION,
    MIN_GAP,
    cueMeasures,
    moveTimeCaret,
    paintEdit,
    readingLength,
    resetEdit,
    stepTime,
} = await import('app/subtitle-step-edit');
const {applySources, beginStep, clickSelection, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

const cue = (start, end, text, from = '') => ({start, end, text, from});

beforeEach(() => {
    player.video.currentTime = 0;
    player.seek.mockClear();
    player.play.mockClear();
});

afterEach(() => {
    document.body.replaceChildren();
    resetEdit();
    beginStep('', []);
});

describe('the measures of a cue', () => {
    it('takes its limits from Netflix\'s Timed Text Style Guide', () => {
        expect(MIN_DURATION).toBe(833);
        expect(MAX_DURATION).toBe(7000);
        expect(MIN_GAP).toBe(83);
        expect(MAX_CPS).toBe(20);
    });

    it('counts the characters a viewer reads, spaces included, without tags or line breaks', () => {
        expect(readingLength('<i>Hello,</i>\nworld')).toBe(11);
        expect(readingLength('{\\an8}Up\\Nhere')).toBe(6);
    });

    it('measures the duration, the gap to the next cue, and the reading speed, and tints each past its limit', () => {
        const measures = cueMeasures([
            cue(0, 500, 'Hi'),
            cue(520, 9000, 'A long cue'),
            cue(9100, 10100, 'This line is far too long to read in one second'),
        ]);

        expect(measures[0]).toMatchObject({duration: 500, gap: 20, cps: 4});
        expect(measures[0].tints.duration).toContain('less than 0.833 seconds');
        expect(measures[0].tints.gap).toContain('less than 0.083 seconds');
        expect(measures[0].tints.cps).toBe('');
        expect(measures[1].tints.duration).toContain('more than 7 seconds');
        expect(measures[1].tints.gap).toBe('');
        expect(measures[2].gap).toBeNull();
        expect(measures[2].cps).toBe(47);
        expect(measures[2].tints.cps).toContain('more than 20 characters a second');
    });

    it('says that a cue ends before it starts, rather than that it shows too briefly', () => {
        const measures = cueMeasures([cue(3000, 1000, 'Backwards')]);

        expect(measures[0].tints.duration).toBe('The cue ends before it starts.');
    });

    it('names the gap limit as two frames of a video at 24 frames a second', () => {
        expect(cueMeasures([cue(0, 1000, 'A'), cue(1010, 2000, 'B')])[0].tints.gap).toContain('two frames of a video at 24 frames a second');
    });

    it('tints a gap where the next cue starts before this one ends, and leaves the speed of a cue with no time blank', () => {
        const measures = cueMeasures([cue(0, 2000, 'One'), cue(1500, 1500, 'Two')]);

        expect(measures[0].gap).toBe(-500);
        expect(measures[0].tints.gap).toContain('starts before this cue ends');
        expect(measures[1].cps).toBeNull();
    });
});

describe('the arrow keys in a time box', () => {
    it('changes the unit the caret is on by one, carrying as a clock does', () => {
        expect(stepTime('0:00:59.500', 7, 1)).toEqual({text: '0:01:00.500', caret: 7});
        expect(stepTime('0:59:10.000', 3, 1)).toEqual({text: '1:00:10.000', caret: 3});
        expect(stepTime('0:00:10.999', 10, 1)).toEqual({text: '0:00:11.000', caret: 10});
        expect(stepTime('1:00:00.000', 0, -1)).toEqual({text: '0:00:00.000', caret: 0});
    });

    it('changes it by ten with Shift, carrying as a clock does', () => {
        expect(stepTime('0:00:01.000', 6, 10)).toEqual({text: '0:00:11.000', caret: 6});
        expect(stepTime('0:00:51.250', 6, 10)).toEqual({text: '0:01:01.250', caret: 6});
        expect(stepTime('0:55:00.000', 3, 10)).toEqual({text: '1:05:00.000', caret: 3});
        expect(stepTime('0:00:10.995', 9, 10)).toEqual({text: '0:00:11.005', caret: 9});
        expect(stepTime('0:01:05.000', 6, -10)).toEqual({text: '0:00:55.000', caret: 6});
        expect(stepTime('0:00:05.000', 6, -10)).toEqual({text: '0:00:00.000', caret: 6});
    });

    it('never goes below zero', () => {
        expect(stepTime('0:00:00.400', 6, -1)).toEqual({text: '0:00:00.000', caret: 6});
    });

    it('reads a short time as the unit the caret is on, and leaves text that is not a time', () => {
        expect(stepTime('2:03,5', 0, 1)).toEqual({text: '0:03:03.500', caret: 2});
        expect(stepTime('7.25', 4, 1)).toEqual({text: '0:00:07.251', caret: 10});
        expect(stepTime('soon', 1, 1)).toBeNull();
    });

    it('moves the caret to the start of the previous or the next unit', () => {
        expect(moveTimeCaret('0:01:02.500', 3, 1)).toBe(5);
        expect(moveTimeCaret('0:01:02.500', 5, 1)).toBe(8);
        expect(moveTimeCaret('0:01:02.500', 9, -1)).toBe(5);
        expect(moveTimeCaret('0:01:02.500', 1, -1)).toBe(0);
        expect(moveTimeCaret('soon', 1, -1)).toBeNull();
    });
});

describe('the click that selects', () => {
    it('selects one row, adds or removes one with Ctrl, and a range from the last row clicked with Shift', () => {
        const selected = new Set();
        const order = [0, 1, 2, 3];
        let anchor = clickSelection(selected, -1, 1, {}, order);
        expect([...selected]).toEqual([1]);
        anchor = clickSelection(selected, anchor, 3, {ctrl: true}, order);
        expect([...selected].sort()).toEqual([1, 3]);
        anchor = clickSelection(selected, anchor, 0, {shift: true}, order);
        expect([...selected].sort()).toEqual([0, 1, 2, 3]);
        expect(anchor).toBe(3);
    });
});

describe('the table', () => {
    function panel(cues) {
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.innerHTML = '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
            + '<script type="application/json" data-edit-cues data-key="external:1"></script>'
            + '<div data-edit-warnings></div>'
            + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>'
            + '<button type="button" data-action="subtitles.edit-set-in"></button><button type="button" data-action="subtitles.edit-set-out"></button>'
            + '<button type="button" data-action="subtitles.edit-delete"></button>'
            + '<a data-edit-download data-tooltip="Downloads a.srt as it was last saved"></a>'
            + '<div data-edit-table></div><div data-step-player></div></div></div>';
        root.querySelector('[data-edit-cues]').textContent = JSON.stringify(cues);
        document.body.append(root);
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        paintEdit(root);
        return root;
    }

    const three = [
        {key: 'a', start: 1000, end: 2000, text: 'One'},
        {key: 'b', start: 3000, end: 4000, text: 'Two'},
        {key: 'c', start: 5000, end: 6000, text: 'Three'},
    ];
    const row = (root, index) => root.querySelector(`[data-edit-row="${index}"]`);
    const click = (element, init = {}) => element.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1, ...init}));
    const selectedRows = (root) => [...root.querySelectorAll('[data-edit-row].is-selected')].map((tr) => Number(tr.dataset.editRow));
    const checkedRows = (root) => [...root.querySelectorAll('[data-edit-row] [data-edit-field="check"]')]
        .map((box, index) => (box.checked ? index : -1)).filter((index) => index >= 0);

    it('heads the columns Duration, Gap, and Chars/sec, and has no button beside a time', () => {
        const root = panel(three);

        const heads = [...root.querySelectorAll('thead th')].map((th) => th.textContent);
        expect(heads).toEqual(['', 'Cue', 'Start', 'End', 'Duration', 'Gap', 'Chars/sec', 'Text']);
        expect(row(root, 0).querySelector('[data-edit-measure="duration"]').textContent).toBe('1.000');
        expect(row(root, 0).querySelector('[data-edit-measure="gap"]').textContent).toBe('1.000');
        expect(row(root, 2).querySelector('[data-edit-measure="gap"]').textContent).toBe('');
        expect(row(root, 0).querySelector('[data-edit-measure="cps"]').textContent).toBe('3.0');
        expect(root.querySelector('[data-action="subtitles.edit-set-time"]')).toBeNull();
    });

    it('keeps a place for the warning sign before the number of every row, so no number moves when a sign comes or goes', () => {
        const root = panel([{key: 'a', start: 0, end: 4000, text: 'One'}, {key: 'b', start: 3000, end: 5000, text: 'Two'}, {key: 'c', start: 6000, end: 7000, text: 'Three'}]);

        for (const index of [0, 1, 2]) {
            const cell = row(root, index).cells[1];
            expect([...cell.children].map((part) => part.className)).toEqual(['sm-edit-warn', 'sm-edit-play']);
        }
        const sign = (index) => row(root, index).querySelector('.sm-edit-warn');
        expect(sign(0).getAttribute('role')).toBe('img');
        expect(sign(0).getAttribute('aria-label')).toBe('This cue overlaps the next cue.');
        expect(sign(0).dataset.tooltip).toBe('This cue overlaps the next cue.');
        expect(sign(0).innerHTML).not.toBe('');
        // A place with no sign says nothing to a screen reader and shows no tooltip.
        expect(sign(1).getAttributeNames()).toEqual(['class']);
        expect(sign(1).innerHTML).toBe('');
    });

    it('says how many cues overlap the next cue, in words for one and for more', () => {
        const overlapping = (count) => Array.from({length: count + 1}, (_, i) => ({key: `k${i}`, start: i * 2000, end: i * 2000 + (i < count ? 3000 : 1000), text: 'Text'}));
        expect(panel(overlapping(1)).querySelector('[data-edit-warnings]').textContent.replace(/\s+/g, ' ').trim()).toBe('1 cue overlaps the next cue.');
        resetEdit();
        document.body.replaceChildren();
        expect(panel(overlapping(2)).querySelector('[data-edit-warnings]').textContent.replace(/\s+/g, ' ').trim()).toBe('2 cues overlap the next cue.');
    });

    it('tints a measure past its limit and says why in its tooltip', () => {
        const root = panel([{key: 'a', start: 0, end: 400, text: 'Hi'}, {key: 'b', start: 420, end: 1500, text: 'Yes'}]);

        const duration = row(root, 0).querySelector('[data-edit-measure="duration"]');
        expect(duration.classList.contains('sm-edit-over')).toBe(true);
        expect(duration.dataset.tooltip).toContain('less than 0.833 seconds');
        expect(row(root, 1).querySelector('[data-edit-measure="duration"]').classList.contains('sm-edit-over')).toBe(false);
    });

    it('measures the reading speed again as the text is typed', () => {
        const root = panel(three);
        const text = row(root, 0).querySelector('textarea');

        text.value = 'One more line of words';
        text.dispatchEvent(new Event('input', {bubbles: true}));

        expect(row(root, 0).querySelector('[data-edit-measure="cps"]').textContent).toBe('22.0');
        expect(row(root, 0).querySelector('[data-edit-measure="cps"]').classList.contains('sm-edit-over')).toBe(true);
    });

    it('measures the duration and the gap above again as a time is typed', () => {
        const root = panel(three);
        const start = row(root, 1).querySelector('[data-edit-field="start"]');

        start.value = '0:00:02.500';
        start.dispatchEvent(new Event('input', {bubbles: true}));

        expect(row(root, 1).querySelector('[data-edit-measure="duration"]').textContent).toBe('1.500');
        expect(row(root, 0).querySelector('[data-edit-measure="gap"]').textContent).toBe('0.500');
    });

    it('selects a row by a click on it, and the selection and the checkboxes are one state', () => {
        const root = panel(three);

        click(row(root, 1).querySelector('[data-edit-measure="gap"]'));
        expect(selectedRows(root)).toEqual([1]);
        expect(checkedRows(root)).toEqual([1]);

        click(row(root, 2).cells[0].nextElementSibling, {ctrlKey: true});
        expect(selectedRows(root)).toEqual([1, 2]);

        click(row(root, 0).querySelector('[data-edit-measure="cps"]'), {shiftKey: true});
        expect(selectedRows(root)).toEqual([0, 1, 2]);
        expect(checkedRows(root)).toEqual([0, 1, 2]);
    });

    it('leaves a Ctrl-click on a Mac to the menu, as macOS sends it as a right-click, and adds a row with Cmd', () => {
        document.documentElement.dataset.commandKey = 'Cmd';
        try {
            const root = panel(three);
            click(row(root, 1).querySelector('[data-edit-measure="gap"]'));
            click(row(root, 2).cells[0].nextElementSibling, {ctrlKey: true});
            click(row(root, 0).querySelector('[data-edit-field="check"]'), {ctrlKey: true, cancelable: true});
            expect(selectedRows(root)).toEqual([1]);
            expect(checkedRows(root)).toEqual([1]);

            click(row(root, 2).cells[0].nextElementSibling, {metaKey: true});
            expect(selectedRows(root)).toEqual([1, 2]);
        } finally {
            delete document.documentElement.dataset.commandKey;
        }
    });

    it('selects a row by its checkbox as a Ctrl-click does', () => {
        const root = panel(three);
        click(row(root, 0).querySelector('[data-edit-measure="gap"]'));

        click(row(root, 2).querySelector('[data-edit-field="check"]'));

        expect(selectedRows(root)).toEqual([0, 2]);
        expect(checkedRows(root)).toEqual([0, 2]);
    });

    it('selects nothing when a person clicks or types in a box', () => {
        const root = panel(three);
        click(row(root, 0).querySelector('[data-edit-measure="gap"]'));

        const text = row(root, 2).querySelector('textarea');
        click(text);
        text.focus();
        text.dispatchEvent(new Event('input', {bubbles: true}));

        expect(selectedRows(root)).toEqual([0]);
    });

    it('deletes the selected cues', () => {
        const root = panel(three);
        click(row(root, 0).querySelector('[data-edit-measure="gap"]'));
        click(row(root, 2).querySelector('[data-edit-measure="gap"]'), {ctrlKey: true});

        root.querySelector('[data-action="subtitles.edit-delete"]').click();

        expect(applySources()[0].cues.map((edited) => edited.text)).toEqual(['Two']);
    });

    it('plays the video from the start of a cue whose row is double-clicked', () => {
        const root = panel(three);

        row(root, 1).querySelector('[data-edit-measure="gap"]').dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));

        expect(player.seek).toHaveBeenCalledWith(3);
        expect(player.play).toHaveBeenCalledTimes(1);
    });

    it('sets the start and the end of the one selected cue to the video\'s time, and only then', () => {
        const root = panel(three);
        const setIn = root.querySelector('[data-action="subtitles.edit-set-in"]');
        const setOut = root.querySelector('[data-action="subtitles.edit-set-out"]');
        expect(setIn.disabled).toBe(true);

        click(row(root, 1).querySelector('[data-edit-measure="gap"]'));
        expect(setIn.disabled).toBe(false);
        player.video.currentTime = 2.75;
        setIn.click();
        player.video.currentTime = 4.5;
        setOut.click();

        expect(applySources()[0].cues[1]).toMatchObject({start: 2750, end: 4500, text: 'Two'});

        click(row(root, 2).querySelector('[data-edit-measure="gap"]'), {ctrlKey: true});
        expect(setIn.disabled).toBe(true);
        expect(setOut.disabled).toBe(true);
    });

    it('turns Set In and Set Out off while the video is hidden', () => {
        const root = panel(three);
        root.querySelector('[data-step-player]').hidden = true;

        click(row(root, 1).querySelector('[data-edit-measure="gap"]'));

        expect(root.querySelector('[data-action="subtitles.edit-set-in"]').disabled).toBe(true);
    });

    it('sets the start with Alt+I', () => {
        const root = panel(three);
        click(row(root, 0).querySelector('[data-edit-measure="gap"]'));
        player.video.currentTime = 0.5;

        row(root, 0).querySelector('textarea').dispatchEvent(new KeyboardEvent('keydown', {key: 'i', code: 'KeyI', altKey: true, bubbles: true}));

        expect(applySources()[0].cues[0].start).toBe(500);
    });

    it('sets the end with Alt+O after a click on a row, which leaves the focus on the dialog', () => {
        const root = panel(three);
        click(row(root, 2).querySelector('[data-edit-measure="gap"]'));
        player.video.currentTime = 6.5;

        root.dispatchEvent(new KeyboardEvent('keydown', {key: 'o', code: 'KeyO', altKey: true, bubbles: true}));

        expect(applySources()[0].cues[2].end).toBe(6500);
    });

    it('says Download leaves out the edits that are not saved, while there are any', () => {
        const root = panel(three);
        const download = root.querySelector('[data-edit-download]');
        expect(download.dataset.tooltip).toBe('Downloads a.srt as it was last saved');

        const text = row(root, 0).querySelector('textarea');
        text.value = 'Changed';
        text.dispatchEvent(new Event('change', {bubbles: true}));
        paintEdit(root);

        expect(download.dataset.tooltip).toBe('Downloads a.srt as it was last saved, without the edits you have not saved');
    });

    it('steps a time with the arrow keys and takes the change as one edit when the box is left', async () => {
        const root = panel(three);
        const start = row(root, 1).querySelector('[data-edit-field="start"]');
        start.focus();
        start.setSelectionRange(6, 6);

        start.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        start.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));

        expect(start.value).toBe('0:00:05.000');
        expect(start.selectionStart).toBe(6);
        expect(row(root, 1).querySelector('[data-edit-measure="duration"]').textContent).toBe('-1.000');
        expect(applySources()[0].cues).toBeUndefined();

        start.blur();
        expect(applySources()[0].cues.find((edited) => edited.text === 'Two').start).toBe(5000);
        await new Promise((resolve) => setTimeout(resolve, 0));
        paintEdit(root);
        root.querySelector('[data-action="subtitles.edit-undo"]').click();
        expect(applySources()[0].cues).toBeUndefined();
    });

    it('steps a time by ten with Shift and an arrow key, and leaves Shift with Left and Right to select text', () => {
        const root = panel(three);
        const end = row(root, 1).querySelector('[data-edit-field="end"]');
        const press = (key) => {
            const event = new KeyboardEvent('keydown', {key, shiftKey: true, bubbles: true, cancelable: true});
            end.dispatchEvent(event);
            return event.defaultPrevented;
        };
        end.focus();
        end.setSelectionRange(6, 6);
        const before = end.value;

        expect(press('ArrowUp')).toBe(true);
        expect(end.value).toBe(stepTime(before, 6, 10).text);
        expect(press('ArrowDown')).toBe(true);
        expect(end.value).toBe(before);
        expect(press('ArrowLeft')).toBe(false);
        expect(end.selectionStart).toBe(6);
    });

    it('undoes and redoes with Ctrl+Z and Ctrl+Y after a click on a row, which leaves the focus on the dialog, and never while a person types', () => {
        const root = panel(three);
        root.tabIndex = -1;
        const start = () => row(root, 1).querySelector('[data-edit-field="start"]').value;
        const first = start();
        const press = (target, key) => {
            const event = new KeyboardEvent('keydown', {key, ctrlKey: true, bubbles: true, cancelable: true});
            target.dispatchEvent(event);
            return event.defaultPrevented;
        };
        row(root, 1).cells[4].click();
        player.video.currentTime = 4.2;
        root.querySelector('[data-action="subtitles.edit-set-in"]').click();
        paintEdit(root);
        expect(start()).toBe('0:00:04.200');

        expect(press(root, 'z')).toBe(true);
        paintEdit(root);
        expect(start()).toBe(first);
        expect(press(document.body, 'y')).toBe(true);
        paintEdit(root);
        expect(start()).toBe('0:00:04.200');
        expect(press(row(root, 0).querySelector('textarea'), 'z')).toBe(false);
    });
});
