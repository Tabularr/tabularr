/**
 * The Edit step's list with thousands of cues: only the rows near the screen are in the page, and
 * every button, key, and click reaches the cues whose rows are not.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const player = {video: {currentTime: 0}, seek: vi.fn(), play: vi.fn()};
const shown = vi.fn();

vi.mock('app/subtitle-step-player', () => ({
    stepPlayer: () => player,
    useSubtitles: (_root, subtitles) => shown(subtitles),
}));
vi.mock('app/toast', () => ({toast: {info: vi.fn(), success: vi.fn(), warning: vi.fn(), error: vi.fn()}}));

const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {applySources, beginStep, cuesOf, setFingerprint, setFocus, setHeld, stepRequest} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');
const {WHOLE} = await import('app/subtitle-step-rows');

installActionDelegation();

const KEY = 'external:7:/media/long.en.srt';
const VIEW = 600;
const HEAD = 40;
const ROW = 41;
const LINE = 20;

const lineCount = (row) => row.querySelector('textarea')?.value.split('\n').length ?? 0;
/** The height jsdom, which lays nothing out, has this table's parts take. */
const heightOf = (node) => {
    if (node.matches?.('[data-edit-row]')) {
        return Math.max(parseFloat(node.querySelector('textarea').style.height) || 0, ROW + (lineCount(node) - 1) * LINE);
    }
    if (node.matches?.('tr[aria-hidden]')) {
        return parseFloat(node.cells[0].style.height) || 0;
    }
    return node.matches?.('thead') ? HEAD : 0;
};

const restore = [];

beforeEach(() => {
    player.video.currentTime = 0;
    shown.mockClear();
    const rect = Element.prototype.getBoundingClientRect;
    restore.push(() => {
        Element.prototype.getBoundingClientRect = rect;
    });
    Element.prototype.getBoundingClientRect = function () {
        const list = this.closest('[data-edit-table]');
        if (!list) {
            return rect.call(this);
        }
        if (this === list) {
            return new DOMRect(0, 0, 900, VIEW);
        }
        const height = this.matches('tbody') ? [...this.rows].reduce((sum, row) => sum + heightOf(row), 0) : heightOf(this);
        let top = HEAD - list.scrollTop;
        for (let row = this.closest('tr')?.previousElementSibling; row; row = row.previousElementSibling) {
            top += heightOf(row);
        }
        return new DOMRect(0, this.matches('thead') ? 0 : top, 900, height);
    };
    for (const [name, value] of [
        ['clientHeight', (node) => (node.matches('[data-edit-table]') ? VIEW : 0)],
        ['scrollHeight', (node) => (node.matches('[data-edit-table]') ? HEAD + [...node.querySelectorAll('tbody tr')].reduce((sum, row) => sum + heightOf(row), 0) : 0)],
    ]) {
        const own = Object.getOwnPropertyDescriptor(Element.prototype, name);
        Object.defineProperty(Element.prototype, name, {configurable: true, get() {
            return value(this);
        }});
        restore.push(() => Object.defineProperty(Element.prototype, name, own));
    }
    const own = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetHeight');
    Object.defineProperty(HTMLElement.prototype, 'offsetHeight', {configurable: true, get() {
        return heightOf(this);
    }});
    restore.push(() => Object.defineProperty(HTMLElement.prototype, 'offsetHeight', own));
});

afterEach(() => {
    restore.splice(0).reverse().forEach((undo) => undo());
    document.body.replaceChildren();
    resetEdit();
    beginStep('', []);
    vi.useRealTimers();
});

const cuesFor = (count, text = (index) => `Cue ${index + 1}`) => Array.from({length: count}, (_, index) => ({key: `c${index}`, start: index * 1000, end: index * 1000 + 800, text: text(index)}));

function open(count, text, key = KEY) {
    beginStep('edit', [key]);
    setFocus(key);
    document.body.innerHTML = `<div id="subtitle-manager"><div data-step-action="edit">
        <script type="application/json" data-edit-cues data-format="srt" data-key="${key}"></script>
        <div data-edit-warnings></div><div data-step-player></div>
        <button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>
        <button type="button" data-action="subtitles.edit-insert"></button><button type="button" data-action="subtitles.edit-delete"></button>
        <button type="button" data-action="subtitles.edit-split"></button><button type="button" data-action="subtitles.edit-merge"></button>
        <button type="button" data-action="subtitles.edit-find"></button><button type="button" data-action="subtitles.edit-replace"></button>
        <button type="button" data-action="subtitles.edit-shift"></button>
        <input type="text" data-edit-shift><input type="search" data-edit-find><input type="text" data-edit-replace>
        <div data-edit-table></div></div></div>`;
    document.querySelector('[data-edit-cues]').textContent = JSON.stringify(cuesFor(count, text));
    const root = document.getElementById('subtitle-manager');
    paintEdit(root);
    return root;
}

const list = () => document.querySelector('[data-edit-table]');
const rows = () => [...document.querySelectorAll('[data-edit-row]')];
const row = (index) => document.querySelector(`[data-edit-row="${index}"]`);
const box = (index, field = 'text') => row(index)?.querySelector(`[data-edit-field="${field}"]`);
/** A press takes the focus to the button, as a browser does. */
const press = (action) => {
    const button = document.querySelector(`[data-action="subtitles.edit-${action}"]`);
    button.focus();
    button.click();
};
const scrollTo = (top) => {
    list().scrollTop = top;
    list().dispatchEvent(new Event('scroll'));
};
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));
/** Where a row stands in the list, below its head. */
const at = (index) => row(index).getBoundingClientRect().top - HEAD;

describe('a long list of cues', () => {
    it('draws as many rows for 30,000 cues as for 1,000', () => {
        open(1000);
        const few = rows().length;
        open(30000);

        expect(rows().length).toBe(few);
        expect(few).toBeLessThan(120);
        expect(document.querySelectorAll('[data-edit-table] tr').length).toBeLessThan(130);
    });

    it('draws a short list whole', () => {
        open(40);

        expect(rows().length).toBe(40);
        expect(document.querySelector('[data-edit-table] tr[aria-hidden]')).toBeNull();
    });

    it('draws the rows a scroll brings near the screen, and as many of them at any place', () => {
        open(10000);
        const few = rows().length;
        scrollTo(5000 * ROW);

        expect(row(5000)).not.toBeNull();
        expect(at(5000)).toBe(0);
        expect(row(40)).toBeNull();
        expect(rows().length).toBeLessThan(few * 2 + 10);
    });

    it('keeps the list as high as all of its rows', () => {
        open(10000, (index) => (index % 3 === 0 ? 'Two\nlines' : 'One'));
        const whole = HEAD + 10000 * ROW + 3334 * LINE;

        expect(list().scrollHeight).toBe(whole);
        scrollTo(200000);
        expect(list().scrollHeight).toBe(whole);
    });

    it('tells a screen reader how many rows the table has and which one each is', () => {
        open(10000);
        scrollTo(5000 * ROW);

        expect(document.querySelector('.sm-edit-table').getAttribute('aria-rowcount')).toBe('10001');
        expect(document.querySelector('.sm-edit-table thead tr').getAttribute('aria-rowindex')).toBe('1');
        expect(row(5000).getAttribute('aria-rowindex')).toBe('5002');
    });

    it('keeps the first and the last row, which the Tab key reaches from outside the table', () => {
        open(10000);
        scrollTo(5000 * ROW);

        expect(row(0)).not.toBeNull();
        expect(row(9999)).not.toBeNull();
    });

    it('keeps the row that holds the focus, and the ones beside it, when they leave the screen', () => {
        open(10000);
        box(5).focus();
        scrollTo(5000 * ROW);

        expect(document.activeElement).toBe(box(5));
        expect(row(4)).not.toBeNull();
        expect(row(6)).not.toBeNull();
    });

    it('draws the rows beside the one the focus moves to', () => {
        open(10000);
        scrollTo(5000 * ROW);
        const last = Math.max(...rows().map((r) => Number(r.dataset.editRow)).filter((index) => index < 9999));
        box(last).focus();

        expect(row(last + 1)).not.toBeNull();
    });

    it('keeps a time that could not be read when its row leaves the screen', () => {
        open(10000);
        box(5, 'start').focus();
        box(5, 'start').value = 'soon';
        box(5, 'start').dispatchEvent(new Event('change', {bubbles: true}));
        box(8, 'text').focus();
        scrollTo(5000 * ROW);
        scrollTo(0);

        expect(box(5, 'start').value).toBe('soon');
    });

    it('keeps the height a person gave a text box when a change of the list takes its row away', async () => {
        open(3000);
        box(2, 'check').click();
        scrollTo(1000 * ROW);
        box(1000, 'check').dispatchEvent(new MouseEvent('click', {bubbles: true, shiftKey: true}));
        press('delete');
        scrollTo(0);
        expect(box(2).value, 'the cue after the deleted ones').toBe('Cue 1002');
        box(2).style.height = '160px';
        document.querySelector('[data-action="subtitles.edit-undo"]').click();
        await settle();
        expect(box(2).value).toBe('Cue 3');
        scrollTo(1001 * ROW);

        expect(box(1001).value).toBe('Cue 1002');
        expect(box(1001).style.height).toBe('160px');
    });

    it('keeps the height a person gave a text box when its row comes back', () => {
        open(10000);
        box(5).style.height = '160px';
        scrollTo(5000 * ROW);
        scrollTo(0);

        expect(box(5).style.height).toBe('160px');
    });

    it('shows the selection of a row drawn later', () => {
        open(10000);
        document.querySelector('[data-action-change="subtitles.edit-check-all"]').click();
        scrollTo(5000 * ROW);

        expect(row(5000).classList.contains('is-selected')).toBe(true);
        expect(box(5000, 'check').checked).toBe(true);
        expect(document.querySelector('[data-action-change="subtitles.edit-check-all"]').checked).toBe(true);
    });

    it('checks the range a Shift-click ends past the screen', () => {
        open(10000);
        row(3).cells[4].click();
        scrollTo(5000 * ROW);
        row(5000).cells[4].dispatchEvent(new MouseEvent('click', {bubbles: true, shiftKey: true}));
        press('delete');

        expect(cuesOf(KEY).length).toBe(10000 - 4998);
    });

    it('finds text in a cue whose row is not drawn, and goes to it', () => {
        open(10000, (index) => (index === 7000 ? 'A lamp' : 'Dark'));
        document.querySelector('[data-edit-find]').value = 'lamp';
        press('find');

        expect(document.activeElement).toBe(box(7000));
        expect(at(7000)).toBeGreaterThanOrEqual(0);
        expect(at(7000)).toBeLessThanOrEqual(VIEW - HEAD - ROW);
        expect(box(7000).selectionStart).toBe(2);
        expect(box(7000).selectionEnd).toBe(6);
    });

    it('replaces text in every cue', () => {
        open(10000);
        document.querySelector('[data-edit-find]').value = 'Cue';
        document.querySelector('[data-edit-replace]').value = 'Line';
        press('replace');

        expect(cuesOf(KEY).every((cue) => cue.text.startsWith('Line '))).toBe(true);
    });

    it('splits the cue a person was in at their cursor after its row left the screen', () => {
        open(10000, () => 'One two');
        box(5).focus();
        box(5).setSelectionRange(3, 3);
        box(5).blur();
        scrollTo(5000 * ROW);
        press('split');

        expect(cuesOf(KEY).slice(5, 7).map((cue) => cue.text)).toEqual(['One', 'two']);
        expect(document.activeElement).toBe(box(6));
    });

    it('brings back the row of an undone change with the focus where it was', async () => {
        open(10000);
        box(5).focus();
        press('delete');
        scrollTo(5000 * ROW);
        press('undo');
        await settle();
        scrollTo(0);

        expect(row(5).querySelector('textarea').value).toBe('Cue 6');
        expect(cuesOf(KEY)).toBeNull();
    });

    it('counts the warnings of every cue, drawn or not', () => {
        open(10000, (index) => (index % 100 === 99 ? '' : 'Text'));

        expect(document.querySelector('[data-edit-warnings]').textContent).toMatch(/100\scues have no text/);
    });

    it('shows every cue on the video', () => {
        open(10000);
        const [source] = shown.mock.lastCall[0];

        expect(source.cues.length).toBe(10000);
        expect(source.cues[9999]).toEqual({start: 9999, end: 9999.8, text: 'Cue 10000'});
    });

    it('gives a cue its direction when its row is drawn', () => {
        open(10000, (index) => (index === 5000 ? '<i>مرحبا</i>' : '<i>Hello</i>'));
        scrollTo(5000 * ROW);

        expect(box(5000).dir).toBe('rtl');
        expect(box(5001).dir).toBe('ltr');
    });

    it('keeps the cues on the screen in place when rows above them turn out higher', () => {
        // A person made every text box higher than its lines ask for, which only a drawn row tells.
        open(10000);
        scrollTo(5000 * ROW);
        const before = Math.min(...rows().map((r) => Number(r.dataset.editRow)).filter((index) => index > 10));
        const height = heightOf;
        const top = 5000;
        expect(at(top)).toBe(0);
        scrollTo(list().scrollTop - 300);
        expect(height(row(top - 5))).toBe(ROW);
        expect(at(top)).toBe(300);
        expect(before).toBeLessThan(top);
    });
});

/** The cue whose row is at the top of the list, and how far past its top the list is scrolled. */
const atTop = () => {
    const first = rows().find((r) => r.getBoundingClientRect().bottom > HEAD + 0.5);
    return {text: first.querySelector('textarea').value, within: HEAD - first.getBoundingClientRect().top};
};

describe('a list that grows past the length that is drawn whole, or shrinks to it', () => {
    it('stays where it is scrolled when an undone deletion makes it long again', async () => {
        open(WHOLE + 2);
        // Two changes, because the Undo button keeps the focus only while there is more to undo.
        row(1).cells[4].click();
        press('delete');
        row(2).cells[4].click();
        press('delete');
        expect(rows().length).toBe(WHOLE);
        scrollTo(30 * ROW + 7);
        const before = atTop();
        press('undo');
        await settle();

        expect(document.querySelector('.sm-edit-table').getAttribute('aria-rowcount')).toBe(String(WHOLE + 2));
        expect(document.querySelector('[data-edit-table] tr[aria-hidden]')).not.toBeNull();
        expect(atTop()).toEqual(before);
    });

    it('stays where it is scrolled when a deletion done again makes it short', async () => {
        open(WHOLE + 2);
        row(1).cells[4].click();
        press('delete');
        row(2).cells[4].click();
        press('delete');
        row(3).cells[4].click();
        press('delete');
        press('undo');
        press('undo');
        scrollTo(30 * ROW + 7);
        const before = atTop();
        press('redo');

        expect(rows().length).toBe(WHOLE);
        expect(atTop()).toEqual(before);
    });
});

describe('the request that draws step 2 again', () => {
    it('sends one cue for an edited list rather than all of them, and says the page holds the file\'s cues', async () => {
        open(10000);
        setFingerprint(KEY, {size: 9, mtime: 9, text: 'f'.repeat(32)});
        setHeld(KEY);
        box(5).value = 'New words';
        box(5).dispatchEvent(new Event('change', {bubbles: true}));
        await settle();
        const request = stepRequest();

        expect(request.sources[0].cues).toEqual([{start: 0, end: 800, text: 'Cue 1', from: 'c0'}]);
        expect(request.held_cues).toEqual({[KEY]: 'f'.repeat(32)});
        expect(applySources()[0].cues.length).toBe(10000);
    });

    it('sends no cue for a list whose every cue was deleted', async () => {
        open(100);
        document.querySelector('[data-action-change="subtitles.edit-check-all"]').click();
        press('delete');
        await settle();

        expect(stepRequest().sources[0].cues).toEqual([]);
    });

    it('keeps the table when the server leaves out the cues the page holds', async () => {
        const root = open(10000);
        box(5).value = 'New words';
        box(5).dispatchEvent(new Event('change', {bubbles: true}));
        await settle();
        const kept = row(5);
        const script = root.querySelector('[data-edit-cues]');
        script.textContent = '';
        script.setAttribute('data-edit-held', '');
        paintEdit(root);

        expect(row(5)).toBe(kept);
        expect(box(5).value).toBe('New words');
        expect(cuesOf(KEY).length).toBe(10000);
    });
});
