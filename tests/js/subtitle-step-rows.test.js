/**
 * The lists the server writes, such as the comparison of Fix: a long one arrives as text, and only the
 * rows near the screen become elements.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {glideList, glideToRow, glidingTo} from 'app/subtitle-step-cue-list';
import {afterHold, drawCues, isLongList, keepListAt, listPlace, openListAt, paintListRows, reachListRow, rowsOf, settleRows, wrappedLines} from 'app/subtitle-step-rows';

const VIEW = 600;
const HEAD = 40;
/** What each row is high, which a test may change. */
let high = (node) => 30 * Number(node.dataset.lines ?? 1);
const isRow = (node) => node.matches?.('.row');
const heightOf = (node) => {
    if (isRow(node)) {
        return high(node);
    }
    if (node.matches?.('[aria-hidden="true"]')) {
        return parseFloat((node.cells?.[0] ?? node).style.height) || 0;
    }
    return node.matches?.('[data-list-head]') ? HEAD : 0;
};
const within = (body) => [...body.children].reduce((sum, row) => sum + heightOf(row), 0);

const restore = [];

beforeEach(() => {
    high = (node) => 30 * Number(node.dataset.lines ?? 1);
    const rect = Element.prototype.getBoundingClientRect;
    restore.push(() => {
        Element.prototype.getBoundingClientRect = rect;
    });
    Element.prototype.getBoundingClientRect = function () {
        const list = this.closest('[data-list-scroll]');
        if (!list || this === list) {
            return new DOMRect(0, 0, 900, list ? VIEW : 0);
        }
        if (this.matches('[data-list-head]')) {
            return new DOMRect(0, 0, 900, HEAD);
        }
        if (this.matches('[data-long-body]')) {
            return new DOMRect(0, HEAD - list.scrollTop, 900, within(this));
        }
        let top = HEAD - list.scrollTop;
        for (let row = this.previousElementSibling; row; row = row.previousElementSibling) {
            top += heightOf(row);
        }
        return new DOMRect(0, top, 900, heightOf(this));
    };
    for (const [name, value] of [
        ['clientHeight', (node) => (node.matches('[data-list-scroll]') ? VIEW : 0)],
        ['scrollHeight', (node) => (node.matches('[data-list-scroll]') ? HEAD + within(node.querySelector('[data-long-body]')) : 0)],
    ]) {
        const own = Object.getOwnPropertyDescriptor(Element.prototype, name);
        Object.defineProperty(Element.prototype, name, {configurable: true, get() {
            return value(this);
        }});
        restore.push(() => Object.defineProperty(Element.prototype, name, own));
    }
});

afterEach(() => {
    restore.splice(0).reverse().forEach((undo) => undo());
    document.body.replaceChildren();
});

/** A comparison as `LongList` writes it: the tag every row repeats is written once, in a row of its own. */
function write(count, {whole = 50, wide = '', lines = () => 1} = {}) {
    const rows = Array.from({length: count}, (_, index) => `
        <div class="row${index % 10 === 0 ? ' is-same' : ''}" data-pos="${index}" data-lines="${lines(index)}" data-size="${Array(lines(index)).fill(10).join(' ')}|5">&~0;Cue ${index}&~1;</row>`);
    document.body.innerHTML = `<div data-list-scroll><div data-host><div data-list-head></div><div data-long-body></div>
        <script type="text/plain" data-long-list="${whole}" data-text=".words" data-wide="${wide}">&~<span class="words">&~</span></div></row>${rows.join('')}</script></div></div>`;
    return document.querySelector('[data-host]');
}

const list = () => document.querySelector('[data-list-scroll]');
const drawn = () => [...document.querySelectorAll('.row')].map((row) => Number(row.dataset.pos));
const scroll = (top) => {
    list().scrollTop = top;
    list().dispatchEvent(new Event('scroll'));
};
/** The row at the top of what the list shows, and how far past its top the list is scrolled. */
const onTop = () => {
    const row = [...document.querySelectorAll('.row')].find((each) => each.getBoundingClientRect().bottom > HEAD);
    return [Number(row.dataset.pos), HEAD - row.getBoundingClientRect().top];
};

describe('a long list the server writes', () => {
    it('becomes elements only near the screen, with the tags its rows share', () => {
        const host = write(10_000);

        paintListRows(host);

        expect(isLongList(host)).toBe(true);
        expect(drawn().length).toBeLessThan(80);
        expect(drawn().slice(0, 3)).toEqual([0, 1, 2]);
        expect(document.querySelector('[data-pos="1"]').innerHTML).toBe('<span class="words">Cue 1</span>');
        expect(document.querySelector('script')).toBeNull();
        expect(list().scrollHeight).toBe(HEAD + 10_000 * 30);
    });

    it('draws the rows where it is scrolled to, at any place', () => {
        paintListRows(write(10_000));

        for (const row of [5000, 9950, 12]) {
            scroll(row * 30);
            expect(onTop()).toEqual([row, 0]);
        }
    });

    it('ends at the top when the rows measured on the way moved the end of a scroll there', async () => {
        paintListRows(write(10_000));
        scroll(3000);
        // The rows above turn out higher than those drawn so far told.
        high = (node) => (Number(node.dataset.pos) < 95 ? 37 : 30);
        list().scrollTop = 1200;
        list().dispatchEvent(new Event('scroll'));
        expect(list().scrollTop - 1200).toBeGreaterThan(20);

        list().scrollTop = 20;
        list().dispatchEvent(new Event('scroll'));
        await new Promise((resolve) => setTimeout(resolve, 200));
        expect(list().scrollTop).toBe(0);

        scroll(20);
        await new Promise((resolve) => setTimeout(resolve, 200));
        expect(list().scrollTop).toBe(20);
    });

    it('stays where it was once the server has drawn it again, in its middle and within its first row', async () => {
        for (const at of [3000 * 30 + 12, 15]) {
            paintListRows(write(10_000));
            scroll(at);
            const place = listPlace(list());
            const again = write(10_000);
            openListAt(list(), place);
            // The browser cannot scroll a list that holds no rows yet.
            list().scrollTop = 0;
            paintListRows(again);
            list().dispatchEvent(new Event('scroll'));
            await new Promise((resolve) => setTimeout(resolve, 200));

            expect(list().scrollTop).toBe(at);
        }
    });

    it('covers the screen at once with rows much lower than a row is taken for', () => {
        high = () => 8;
        paintListRows(write(10_000));

        expect(drawn().filter((row) => row < 9999).length * 8).toBeGreaterThan(VIEW);
    });

    it('is not scrolled by the browser too when its rows change their height', () => {
        paintListRows(write(10_000));
        expect(list().style.overflowAnchor).toBe('none');

        paintListRows(write(30));
        expect(list().style.overflowAnchor).toBe('');
    });

    it('remembers how high a row was once it has left the page', () => {
        const lines = (index) => (index === 8000 ? 3 : 1);
        high = (node) => (node.dataset.pos === '5000' ? 100 : 30 * Number(node.dataset.lines));
        paintListRows(write(10_000, {lines}));
        scroll(5000 * 30);
        // The first row of three lines tells how high such rows are, so every height is worked out again.
        scroll(8000 * 30);

        expect(drawn()).not.toContain(5000);
        expect(drawn()).toContain(8000);
        expect(list().scrollHeight).toBe(HEAD + 10_000 * 30 + 70 + 60);
    });

    it('is drawn again at the row it stands at when its width changes', () => {
        /** @type {Array<() => void>} */
        const told = [];
        const watched = [];
        vi.stubGlobal('ResizeObserver', class {
            constructor(tell) {
                told.push(tell);
            }

            observe(node) {
                watched.push(node);
            }

            disconnect() {}
        });
        vi.stubGlobal('requestAnimationFrame', (draw) => {
            draw();
            return 0;
        });
        let width = 400;
        const own = Object.getOwnPropertyDescriptor(Element.prototype, 'clientWidth');
        Object.defineProperty(Element.prototype, 'clientWidth', {configurable: true, get() {
            return this.matches('.words') ? width : 0;
        }});
        restore.push(() => vi.unstubAllGlobals(), () => Object.defineProperty(Element.prototype, 'clientWidth', own));
        paintListRows(write(10_000));
        scroll(5000 * 30);
        expect(watched).toEqual([document.querySelector('[data-long-body]'), list()]);

        width = 200;
        high = () => 45;
        told.at(-1)();
        expect(onTop()).toEqual([5000, 0]);
    });

    it('says what every row is, drawn or not', () => {
        const rows = rowsOf(write(10_000), '.row');

        expect(rows).toHaveLength(10_000);
        expect([rows[9000].data.pos, rows[9000].is('is-same'), rows[9001].is('is-same'), rows[9000].node]).toEqual(['9000', true, false, null]);
    });

    it('tells a screen reader how many rows there are and which one each is', () => {
        const host = write(10_000);
        paintListRows(host);
        scroll(300_000);

        const last = document.querySelector('[data-pos="9999"]');
        expect([last.getAttribute('role'), last.getAttribute('aria-posinset'), last.getAttribute('aria-setsize')]).toEqual(['listitem', '10000', '10000']);
        expect(host.querySelector('[data-long-body]').getAttribute('role')).toBe('list');
    });

    it('leaves out hidden rows, and takes another order', () => {
        const host = write(10_000);
        const rows = rowsOf(host, '.row');
        rows.forEach((row) => {
            row.hidden = !row.is('is-same');
        });

        paintListRows(host, [...rows].reverse());

        expect(drawn().slice(0, 3)).toEqual([9990, 9980, 9970]);
        expect(list().scrollHeight).toBe(HEAD + 1000 * 30);
        expect(document.querySelector('.row').getAttribute('aria-setsize')).toBe('1000');
    });

    it('is drawn whole when no more rows are left than a short list has', () => {
        const host = write(10_000);
        rowsOf(host, '.row').forEach((row) => {
            row.hidden = Number(row.data.pos) >= 50;
        });

        paintListRows(host);

        expect(drawn()).toHaveLength(50);
    });

    it('brings a row that is not in the page to its place, and none for a hidden one', () => {
        const host = write(10_000);
        const rows = rowsOf(host, '.row');
        rows[7001].hidden = true;
        paintListRows(host);

        expect(reachListRow(host, rows[7000]).textContent).toBe('Cue 7000');
        expect(reachListRow(host, rows[7001])).toBeNull();
        expect(onTop()).toEqual([0, 0]);
    });

    it('keeps a mark and what the page wrote into a row that is drawn later', () => {
        const host = write(10_000);
        const rows = rowsOf(host, '.row');
        paintListRows(host);
        rows[6000].mark('is-showing', true);
        rows[6000].paintWith((node) => node.querySelector('.words').append('!'));

        scroll(6000 * 30);

        const row = document.querySelector('[data-pos="6000"]');
        expect([row.classList.contains('is-showing'), row.textContent]).toEqual([true, 'Cue 6000!']);
        scroll(0);
        scroll(6000 * 30);
        expect(document.querySelector('[data-pos="6000"]').textContent).toBe('Cue 6000!');
    });

    it('keeps the rows with the longest value of each column, so no column changes its width', () => {
        paintListRows(write(10_000, {wide: '4000 8000'}));

        expect(drawn()).toEqual(expect.arrayContaining([4000, 8000]));
        scroll(60_000);
        expect(drawn()).toEqual(expect.arrayContaining([4000, 8000]));
    });

    it('keeps the row a person is in, with the ones the Tab key goes to', () => {
        const host = write(10_000);
        paintListRows(host);
        const row = document.querySelector('[data-pos="3"]');
        row.tabIndex = -1;
        row.focus();

        scroll(150_000);

        expect(drawn()).toEqual(expect.arrayContaining([2, 3, 4, 5000]));
        expect(document.activeElement).toBe(row);
    });

    it('opens at the row it stood at once the server has drawn it again with other heights above', () => {
        paintListRows(write(10_000));
        scroll(5000 * 30 + 7);
        const place = listPlace(list());

        const host = write(10_000, {lines: (index) => (index < 100 ? 4 : 1)});
        openListAt(list(), place);
        paintListRows(host);

        expect(onTop()).toEqual([5000, 7]);
    });

    it('opens within a row that is higher than it was taken for', () => {
        high = () => 79;
        paintListRows(write(10_000));
        scroll(5000 * 79 + 60);
        const place = listPlace(list());

        // The first rows of the new list are not in the page yet, so each is taken for one line high.
        const host = write(10_000);
        openListAt(list(), place);
        paintListRows(host);

        expect(onTop()).toEqual([5000, 60]);
    });

    it('opens at the row after the fold that was at its top', () => {
        const host = write(10_000);
        const rows = rowsOf(host, '.row');
        rows[5001].data.fold = '9';
        delete rows[5001].data.pos;
        paintListRows(host);
        scroll(5001 * 30 + 10);

        expect(listPlace(list())).toMatchObject({row: 5002, within: -20});
    });

    it('is put back at its row when it is in the page whole, whatever its rows above became', () => {
        const host = write(40);
        paintListRows(host);
        scroll(20 * 30 + 7);
        const place = listPlace(list());
        expect(place).toMatchObject({row: 18, within: 27});

        high = (node) => (Number(node.dataset.pos) < 10 ? 70 : 30);
        openListAt(list(), place);
        const before = list().scrollTop;
        keepListAt(list(), place);
        expect(list().scrollTop - before).toBe(10 * 40);
    });

    it('opens at the nearest row after one that is gone', () => {
        paintListRows(write(10_000));
        scroll(5001 * 30);
        const place = listPlace(list());

        const host = write(10_000);
        rowsOf(host, '.row').forEach((row) => {
            row.hidden = !row.is('is-same');
        });
        openListAt(list(), place);
        paintListRows(host);

        expect(onTop()[0]).toBe(5010);
    });

    it('works the heights of rows it never drew out from how long their lines are', () => {
        paintListRows(write(10_000, {lines: (index) => (index % 2 === 0 ? 1 : 3)}));

        expect(list().scrollHeight).toBe(HEAD + 5000 * 30 + 5000 * 90);
    });

    it('is no higher than a browser shows, and still reaches its last row', () => {
        high = () => 600;
        const host = write(30_000);

        paintListRows(host);

        expect(list().scrollHeight).toBeGreaterThan(14_000_000);
        expect(list().scrollHeight).toBeLessThan(15_100_000);
        scroll(list().scrollHeight - VIEW);
        expect(document.querySelector('[data-pos="29999"]').getBoundingClientRect().bottom).toBeCloseTo(VIEW, 0);
        expect(onTop()[0]).toBe(29_999);
    });
});

describe('a short list the server writes', () => {
    it('is in the page already, and stays as it is', () => {
        document.body.innerHTML = '<div data-list-scroll><div data-host><div class="row" data-pos="0"></div><div class="row" data-pos="1"></div></div></div>';
        const host = document.querySelector('[data-host]');
        const rows = rowsOf(host, '.row');
        rows[1].hidden = true;

        paintListRows(host);

        expect([isLongList(host), rows.length, host.children[1].hidden, reachListRow(host, rows[0])]).toEqual([false, 2, true, host.children[0]]);
    });
});

describe('a list whose rows never agree with what was worked out', () => {
    it('is drawn a few times at most', () => {
        document.body.innerHTML = '<div data-list-scroll><div data-long-body></div></div>';
        const body = document.querySelector('[data-long-body]');
        let looks = 0;
        // Each time the rows are looked at, their text has another width, as under a scroll bar that comes and goes.
        const text = document.createElement('p');
        Object.defineProperty(text, 'clientWidth', {get: () => 100 + ++looks});
        document.body.append(text);
        let made = 0;

        drawCues(list(), body, Array.from({length: 500}, (_, index) => ({index})), {
            whole: 60,
            make: (index) => {
                made++;
                const row = document.createElement('div');
                row.className = 'row';
                row.dataset.pos = String(index);
                return row;
            },
            gap: () => document.createElement('div'),
            text: () => text,
            lines: () => 1 + (looks % 3),
            keep: () => [],
            drawn: () => {},
        });
        settleRows(list(), true);

        expect(looks).toBeLessThan(60);
        expect(made).toBeLessThan(500);
    });
});

describe('the lines of a row that is not in the page', () => {
    it('are worked out with the room and the font of a row that is', () => {
        const rooms = new Set();
        const text = document.createElement('p');
        Object.defineProperty(text, 'clientWidth', {get: () => 240});
        text.style.paddingLeft = '10px';
        document.body.append(text);
        write(0);
        drawCues(list(), document.querySelector('[data-long-body]'), Array.from({length: 500}, (_, index) => ({index})), {
            whole: 60,
            make: (index) => {
                const row = document.createElement('div');
                row.className = 'row';
                row.dataset.pos = String(index);
                return row;
            },
            gap: () => document.createElement('div'),
            text: () => text,
            lines: (_item, room) => {
                rooms.add(room?.width ?? null);
                return 1;
            },
            keep: () => [],
            drawn: () => {},
        });

        expect([...rooms]).toEqual([null, 230]);
    });
});

describe('a list that glides to a row', () => {
    it('keeps that row in the page until it is there', () => {
        write(0);
        const body = document.querySelector('[data-long-body]');
        drawCues(list(), body, Array.from({length: 500}, (_, index) => ({index})), {
            whole: 60,
            make: (index) => {
                const row = document.createElement('div');
                row.className = 'row';
                row.dataset.pos = row.dataset.editRow = String(index);
                return row;
            },
            gap: () => {
                const gap = document.createElement('div');
                gap.ariaHidden = 'true';
                return gap;
            },
            text: () => null,
            lines: () => 1,
            keep: () => [],
            drawn: () => {},
        });
        glideToRow(list(), document.querySelector('[data-pos="5"]'));
        scroll(9000);
        expect(drawn()).toContain(5);

        glideToRow(list(), null);
        scroll(3000);
        expect(drawn()).not.toContain(5);
    });

    it('goes on when the list is scrolled only because its rows were measured', () => {
        paintListRows(write(10_000));
        scroll(9000);
        const row = document.querySelector('[data-pos="310"]');
        glideToRow(list(), row);
        // The key a person just pressed makes a scroll of the next moment theirs.
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'PageDown'}));
        high = (node) => (Number(node.dataset.pos) < 300 ? 37 : 30);
        settleRows(list(), true);
        expect(list().scrollTop).toBeGreaterThan(9001);

        glideList(list(), 16);
        expect(glidingTo(list())).toBe(row);
    });
});

describe('how many lines a text wraps to', () => {
    const wide = () => 10;

    it.each([
        ['one two three', 200, 1],
        ['one two three', 80, 2],
        ['one two three', 50, 3],
        ['abcdefghijkl', 50, 3],
        ['', 50, 1],
    ])('%s in %d pixels takes %d', (text, room, lines) => {
        expect(wrappedLines(text, room, wide)).toBe(lines);
    });
});

describe('a list that is drawn again while a person holds something', () => {
    const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
    const drawn = [];
    const ask = (name) => afterHold(() => drawn.push(name));

    beforeEach(() => {
        drawn.length = 0;
        document.body.innerHTML = '<div id="subtitle-manager"><button>Undo</button><input><div data-edit-table><div class="row">1</div></div></div><input id="search">';
    });

    const send = (target, type, init = {}) => document.querySelector(target).dispatchEvent(new MouseEvent(type, {bubbles: true, ...init}));

    it('waits for the end of a press on the list, and the click comes first', async () => {
        ask('before');
        send('.row', 'pointerdown', {buttons: 1});
        ask('held');
        expect(drawn).toEqual(['before']);
        send('.row', 'pointerup');
        document.querySelector('.row').addEventListener('click', () => drawn.push('click'));
        send('.row', 'click');
        await tick();
        expect(drawn).toEqual(['before', 'click', 'held']);

        send('#subtitle-manager > button', 'pointerdown', {buttons: 1});
        ask('a press on a button holds nothing');
        expect(drawn).toHaveLength(4);
    });

    it('goes on once the pointer comes back with no button, or the browser takes the press', async () => {
        send('.row', 'pointerdown', {buttons: 1});
        ask('outside');
        send('#subtitle-manager', 'pointermove', {buttons: 1});
        await tick();
        expect(drawn).toEqual([]);
        send('#subtitle-manager', 'pointermove', {buttons: 0});
        await tick();
        send('.row', 'pointerdown', {buttons: 1});
        ask('scrolled by touch');
        send('.row', 'pointercancel');
        await tick();
        expect(drawn).toEqual(['outside', 'scrolled by touch']);
    });

    it('waits for the end of a composition of letters in the dialog alone', async () => {
        const compose = (target, type) => document.querySelector(target).dispatchEvent(new CompositionEvent(type, {bubbles: true}));
        compose('#search', 'compositionstart');
        ask('elsewhere');
        expect(drawn).toEqual(['elsewhere']);
        compose('#subtitle-manager > input', 'compositionstart');
        send('.row', 'pointerdown', {buttons: 1});
        ask('both');
        compose('#subtitle-manager > input', 'compositionend');
        await tick();
        expect(drawn).toEqual(['elsewhere']);
        send('.row', 'pointerup');
        await tick();
        expect(drawn).toEqual(['elsewhere', 'both']);
    });
});
