/**
 * Tests for subtitle-cue-table.js: sorting, search, and the row that is playing.
 *
 * Mirrors: web/assets/js/app/subtitle-cue-table.js
 */

import {beforeEach, describe, expect, it} from 'vitest';
import {activeCueRow, cueEntries, filterCueRows, markPlayingRow, searchCueRows, sortCueRows} from 'app/subtitle-cue-table';

/**
 * A cue table as the partial renders it.
 * @param {Array<[number, number, number, string]>} cues index, start and end in ms, text
 */
function table(cues) {
    const element = document.createElement('table');
    element.innerHTML = '<thead><tr>'
        + '<th data-sort-key="index" aria-sort="ascending" data-sort-default="asc">#</th><th data-sort-key="start" aria-sort="none">Start</th>'
        + '<th data-sort-key="end" aria-sort="none">End</th><th data-sort-key="length" aria-sort="none">Length</th>'
        + '<th data-sort-key="text" aria-sort="none">Text</th></tr></thead><tbody>'
        + cues.map(([index, start, end, text]) => `<tr data-start="${start}" data-end="${end}"><td>${index}</td><td></td><td></td><td></td><td>${text}</td></tr>`).join('')
        + '</tbody>';
    document.body.appendChild(element);

    return element;
}

/** @param {HTMLTableElement} element */
function order(element) {
    return [...element.tBodies[0].rows].map((row) => Number(row.cells[0].textContent));
}

/** @param {HTMLTableElement} element @param {string} key */
function header(element, key) {
    return /** @type {HTMLTableCellElement} */ (element.querySelector(`th[data-sort-key="${key}"]`));
}

describe('sortCueRows()', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('sorts ascending on the first click and descending on the next, marking the header', () => {
        const cues = table([[1, 3000, 4000, 'b'], [2, 1000, 5000, 'a'], [3, 2000, 2500, 'c']]);

        expect(sortCueRows(cues, header(cues, 'start'))).toBe('asc');
        expect(order(cues)).toEqual([2, 3, 1]);
        expect(header(cues, 'start').getAttribute('aria-sort')).toBe('ascending');

        expect(sortCueRows(cues, header(cues, 'start'))).toBe('desc');
        expect(order(cues)).toEqual([1, 3, 2]);
    });

    it('sorts by end, length, text and number, and clears the other headers', () => {
        const cues = table([[10, 3000, 4000, 'Beta'], [2, 1000, 5000, 'alpha'], [3, 2000, 2500, 'Gamma']]);

        sortCueRows(cues, header(cues, 'end'));
        expect(order(cues)).toEqual([3, 10, 2]);
        sortCueRows(cues, header(cues, 'length'));
        expect(order(cues)).toEqual([3, 10, 2]);
        expect(header(cues, 'end').getAttribute('aria-sort')).toBe('none');
        sortCueRows(cues, header(cues, 'text'));
        expect(order(cues)).toEqual([2, 10, 3]);
        sortCueRows(cues, header(cues, 'index'));
        expect(order(cues)).toEqual([2, 3, 10]);
    });

    it('keeps rows with equal values in their order', () => {
        const cues = table([[1, 1000, 2000, 'x'], [2, 1000, 3000, 'x'], [3, 1000, 4000, 'x']]);

        sortCueRows(cues, header(cues, 'text'));
        expect(order(cues)).toEqual([1, 2, 3]);
        sortCueRows(cues, header(cues, 'text'));
        expect(order(cues)).toEqual([1, 2, 3]);
    });
});

describe('filterCueRows()', () => {
    it('hides the rows that do not hold the text, ignoring case, and shows all for an empty query', () => {
        document.body.innerHTML = '';
        const cues = table([[1, 0, 1, 'The tide table'], [2, 1, 2, 'Fog bell'], [3, 2, 3, 'TIDE again']]);

        expect(filterCueRows(cues, ' tide ')).toBe(2);
        expect([...cues.tBodies[0].rows].map((row) => row.hidden)).toEqual([false, true, false]);
        expect(filterCueRows(cues, '')).toBe(3);
        expect([...cues.tBodies[0].rows].some((row) => row.hidden)).toBe(false);
    });
});

describe('searchCueRows()', () => {
    it('says in place of the cues that none matches', () => {
        document.body.innerHTML = '<div class="sp-cues-scroll"></div>';
        const cues = table([[1, 0, 1, 'The tide table']]);
        const host = document.querySelector('.sp-cues-scroll');
        host.append(cues);
        const note = () => host.querySelector('.hidden-line--place')?.textContent ?? null;

        searchCueRows(cues, 'tide');
        expect(note()).toBeNull();
        searchCueRows(cues, 'fog');
        expect(note()).toBe('No cue matches the search.');
        searchCueRows(cues, '');
        expect(note()).toBeNull();
    });
});

describe('activeCueRow()', () => {
    it('finds the cue showing at a time, the latest start winning an overlap, and none in a gap', () => {
        document.body.innerHTML = '';
        const cues = table([[2, 5000, 9000, 'long'], [1, 1000, 2000, 'first'], [3, 6000, 7000, 'inside']]);
        const entries = cueEntries(cues);

        expect(entries.map((entry) => entry.start)).toEqual([1000, 5000, 6000]);
        expect(activeCueRow(entries, 1500)?.node.cells[0].textContent).toBe('1');
        expect(activeCueRow(entries, 2000)).toBeNull();
        expect(activeCueRow(entries, 6500)?.node.cells[0].textContent).toBe('3');
        expect(activeCueRow(entries, 8000)?.node.cells[0].textContent).toBe('2');
        expect(activeCueRow(entries, 500)).toBeNull();
        expect(activeCueRow([], 500)).toBeNull();
    });
});

describe('markPlayingRow()', () => {
    it('moves the playing mark and scrolls the row into view only while following', () => {
        document.body.innerHTML = '';
        const cues = table([[1, 0, 1, 'a'], [2, 1, 2, 'b']]);
        const [first, second] = cues.tBodies[0].rows;
        const [one, two] = cueEntries(cues).map((entry) => entry.row);
        const scroller = document.createElement('div');
        scroller.append(cues);
        Object.defineProperty(scroller, 'clientHeight', {value: 90});
        Object.defineProperty(second, 'offsetTop', {value: 400});
        Object.defineProperty(second, 'offsetHeight', {value: 20});

        markPlayingRow(scroller, null, one, true);
        expect(first.classList.contains('is-playing')).toBe(true);

        markPlayingRow(scroller, one, two, false);
        expect(first.classList.contains('is-playing')).toBe(false);
        expect(second.classList.contains('is-playing')).toBe(true);
        expect(scroller.scrollTop).toBe(0);

        markPlayingRow(scroller, two, null, true);
        markPlayingRow(scroller, null, two, true);
        expect(scroller.scrollTop).toBe(370);
    });
});
