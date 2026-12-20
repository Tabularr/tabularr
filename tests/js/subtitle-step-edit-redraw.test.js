/**
 * A change in the Edit step draws again only the rows it touches and the measures of the row
 * before them, and leaves every row and measure as a full redraw of the table draws them.
 */
import {afterEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/subtitle-step-player', () => ({
    stepPlayer: () => ({video: {currentTime: 0}, seek: () => {}, play: () => {}}),
    useSubtitles: () => {},
}));

const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {beginStep, cuesOf, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

afterEach(() => {
    document.body.replaceChildren();
    resetEdit();
    beginStep('', []);
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

/** Ten cues a second apart, with the fourth and the fifth overlapping so one row is warned. */
const TEN = Array.from({length: 10}, (_, index) => ({key: `k${index}`, start: index * 2000, end: index * 2000 + (index === 3 ? 2500 : 1500), text: `Cue ${index + 1}`}));

function panel() {
    const root = document.createElement('div');
    root.id = 'subtitle-manager';
    root.innerHTML = '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
        + '<script type="application/json" data-edit-cues data-key="external:1"></script>'
        + '<div data-edit-warnings></div>'
        + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>'
        + '<button type="button" data-action="subtitles.edit-insert"></button><button type="button" data-action="subtitles.edit-delete"></button>'
        + '<a data-edit-download data-tooltip="Downloads a.srt as it was last saved"></a>'
        + '<div data-edit-table></div><div data-step-player hidden></div></div></div>';
    root.querySelector('[data-edit-cues]').textContent = JSON.stringify(TEN);
    document.body.append(root);
    beginStep('edit', ['external:1']);
    setFocus('external:1');
    paintEdit(root);
    return root;
}

const rows = (root) => [...root.querySelectorAll('[data-edit-row]')];
const row = (root, index) => root.querySelector(`[data-edit-row="${index}"]`);

/**
 * Every row as a person meets it: its markup, and what its boxes hold and were drawn with. An empty
 * class attribute, which a row keeps once its warning is gone, says nothing.
 */
function snapshot(root) {
    return rows(root).map((tr) => [
        tr.outerHTML.replace(/^(<tr[^>]*?) class=""/, '$1'),
        [...tr.querySelectorAll('input, textarea')].map((box) => [box.value, box.defaultValue, box.checked]),
    ]);
}

/** The table as a full redraw draws it, for the same list and selection. */
function fullRedraw(root) {
    root.querySelector('[data-edit-table]').replaceChildren();
    paintEdit(root);
    return snapshot(root);
}

function edit(box, value) {
    box.value = value;
    box.dispatchEvent(new Event('change', {bubbles: true}));
}

/** The first edit turns the file edited, which the server draws again, so it is made and drawn first. */
async function edited() {
    const root = panel();
    edit(row(root, 9).querySelector('textarea'), 'Cue ten');
    await tick();
    paintEdit(root);
    return root;
}

describe('a change in the Edit step', () => {
    it('leaves the list where it was scrolled when the first edit has the server draw the step again', () => {
        const root = panel();
        const list = root.querySelector('[data-edit-table]');
        // The new step's list is empty until it is painted, so it could not be scrolled before.
        let top = 0;
        Object.defineProperty(list, 'scrollTop', {configurable: true, get: () => top, set: (value) => {
            top = list.querySelector('[data-edit-row]') ? value : 0;
        }});
        list.replaceChildren();

        paintEdit(root, 4200);

        expect(top).toBe(4200);
    });

    it('keeps every row when a text changes, the row typed in as well, and draws the measures again', async () => {
        const root = await edited();
        const before = rows(root);
        const moves = [];
        const watch = new MutationObserver((list) => list.forEach((change) => moves.push(...change.addedNodes, ...change.removedNodes)));
        watch.observe(root.querySelector('tbody'), {childList: true});

        edit(row(root, 5).querySelector('textarea'), 'Cue six, read more slowly now');
        await tick();
        watch.takeRecords().forEach((change) => moves.push(...change.addedNodes, ...change.removedNodes));
        watch.disconnect();

        expect(moves, 'no row leaves its place, so the box typed in keeps the cursor').toHaveLength(0);
        expect(rows(root)).toEqual(before);
        expect(row(root, 5).querySelector('[data-edit-measure="cps"]').textContent).toBe('19.3');
        const drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('moves a row whose new start puts it elsewhere, and keeps the rest', async () => {
        const root = await edited();
        const holding = (text) => rows(root).find((tr) => tr.querySelector('textarea').value === text);
        edit(holding('Cue 2').querySelector('[data-edit-field="end"]'), '0:00:13.000');
        await tick();
        const before = rows(root);

        edit(holding('Cue 2').querySelector('[data-edit-field="start"]'), '0:00:12.500');
        await tick();

        const after = rows(root);
        expect(after.map((tr) => tr.querySelector('textarea').value)).toEqual(['Cue 1', 'Cue 3', 'Cue 4', 'Cue 5', 'Cue 6', 'Cue 7', 'Cue 2', 'Cue 8', 'Cue 9', 'Cue ten']);
        // The row typed in moves with its cue, and the cue it now overlaps only gets its warning.
        expect(after.filter((tr) => !before.includes(tr))).toEqual([]);
        expect(holding('Cue 7').classList.contains('is-warned')).toBe(true);
        const drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('numbers again the rows after a cue that is deleted, without drawing them again', async () => {
        const root = await edited();
        const before = rows(root);
        row(root, 2).querySelector('.sm-edit-play').click();
        root.querySelector('[data-action="subtitles.edit-delete"]').click();
        await tick();

        const after = rows(root);
        expect(after).toHaveLength(9);
        expect(after.slice(2)).toEqual(before.slice(3));
        expect(after.map((tr) => tr.querySelector('.sm-edit-play').textContent)).toEqual(['1', '2', '3', '4', '5', '6', '7', '8', '9']);
        expect(after[4].querySelector('textarea').getAttribute('aria-label')).toBe('Text of cue 5');
        const drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('draws a warning that a change takes away, and one it brings, as a full redraw does', async () => {
        const root = await edited();

        edit(row(root, 3).querySelector('[data-edit-field="end"]'), '0:00:07.500');
        await tick();
        expect(root.querySelectorAll('[data-edit-row].is-warned')).toHaveLength(0);
        let drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);

        edit(row(root, 6).querySelector('[data-edit-field="end"]'), '0:00:16.500');
        await tick();
        expect(rows(root).filter((tr) => tr.classList.contains('is-warned')).map((tr) => Number(tr.dataset.editRow))).toEqual([6]);
        drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('draws an undo and a redo as a full redraw does', async () => {
        const root = await edited();
        edit(row(root, 4).querySelector('textarea'), 'Changed');
        await tick();

        root.querySelector('[data-action="subtitles.edit-undo"]').click();
        await tick();
        expect(row(root, 4).querySelector('textarea').value).toBe('Cue 5');
        let drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);

        root.querySelector('[data-action="subtitles.edit-redo"]').click();
        await tick();
        expect(row(root, 4).querySelector('textarea').value).toBe('Changed');
        drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('keeps what a person is typing in one row when the table is drawn again for another', async () => {
        const root = await edited();
        const typed = row(root, 7).querySelector('textarea');
        typed.focus();
        typed.value = 'Typing here';
        typed.dispatchEvent(new Event('input', {bubbles: true}));
        const speed = row(root, 7).querySelector('[data-edit-measure="cps"]').textContent;

        paintEdit(root);

        expect(row(root, 7).querySelector('textarea')).toBe(typed);
        expect(typed.value).toBe('Typing here');
        expect(row(root, 7).querySelector('[data-edit-measure="cps"]').textContent, 'the measures of what was typed').toBe(speed);
        edit(typed, 'Typing here');
        await tick();
        expect(cuesOf('external:1')[7].text).toBe('Typing here');
        const drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });

    it('draws again the row of a cue that an undo changes, whatever its box holds', async () => {
        const root = await edited();
        edit(row(root, 7).querySelector('textarea'), 'Changed');
        await tick();
        row(root, 7).querySelector('[data-edit-field="start"]').value = 'soon';

        root.querySelector('[data-action="subtitles.edit-undo"]').click();
        await tick();

        expect(row(root, 7).querySelector('textarea').value).toBe('Cue 8');
        const drawn = snapshot(root);
        expect(fullRedraw(root)).toEqual(drawn);
    });
});
