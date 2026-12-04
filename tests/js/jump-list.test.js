import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

let jump;
let listeners;

beforeEach(async () => {
    vi.resetModules();
    listeners = [];
    vi.spyOn(document, 'addEventListener').mockImplementation((type, fn, options) => {
        listeners.push([type, fn, options]);
        EventTarget.prototype.addEventListener.call(document, type, fn, options);
    });
    document.body.innerHTML = '';
    jump = await import('app/jump-list');
    jump.initJumpLists();
});

afterEach(() => {
    listeners.forEach(([type, fn, options]) => document.removeEventListener(type, fn, options));
    vi.restoreAllMocks();
});

function panel(tag = 'a', values = ['Movies', 'TV', 'Music']) {
    const root = document.createElement('div');
    root.dataset.jumpList = '';
    root.innerHTML = '<input data-jump-list-search><div data-jump-list-body>'
        + values.map(value => `<div data-jump-list-search-text="${value}"><${tag} data-jump-list-link ${tag === 'a' ? 'href="#"' : 'type="button"'}>${value}</${tag}><button data-row-action></button></div>`).join('')
        + '<div data-jump-list-no-match hidden>No matches.</div></div>';
    document.body.append(root);
    return root;
}

function search(root, value) {
    const input = root.querySelector('input');
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
    return input;
}

function key(element, value) {
    const event = new KeyboardEvent('keydown', {key: value, bubbles: true, cancelable: true});
    element.dispatchEvent(event);
    return event;
}

describe('filtering', () => {
    it('matches case-insensitively and scopes the filter to one root', () => {
        const first = panel();
        const second = panel();
        const filtered = vi.fn();
        first.addEventListener('jump-list:filtered', filtered);
        search(first, '  MOV  ');
        expect(Array.from(first.querySelectorAll('[data-jump-list-search-text]')).map(row => row.hidden)).toEqual([false, true, true]);
        expect(second.querySelectorAll('[hidden]')).toHaveLength(1);
        expect(filtered).toHaveBeenCalledTimes(1);
    });

    it('shows no-match only for a nonempty list with no matches', () => {
        const root = panel();
        search(root, 'absent');
        expect(root.querySelector('[data-jump-list-no-match]').hidden).toBe(false);
        search(root, '');
        expect(root.querySelector('[data-jump-list-no-match]').hidden).toBe(true);
        const empty = panel('button', []);
        search(empty, 'absent');
        expect(empty.querySelector('[data-jump-list-no-match]').hidden).toBe(true);
    });

    it('ignores an input outside a list', () => {
        const input = document.createElement('input');
        expect(() => jump.filterJumpList(input)).not.toThrow();
    });
});

describe.each(['a', 'button'])('keyboard over %s rows', tag => {
    it('enters from search, moves relative to row actions, and returns to search', () => {
        const root = panel(tag);
        const input = root.querySelector('input');
        const links = root.querySelectorAll('[data-jump-list-link]');
        key(input, 'ArrowDown');
        expect(document.activeElement).toBe(links[0]);
        key(root.querySelectorAll('[data-row-action]')[0], 'ArrowDown');
        expect(document.activeElement).toBe(links[1]);
        key(links[1], 'ArrowUp');
        key(links[0], 'ArrowUp');
        expect(document.activeElement).toBe(input);
    });

    it('enters at the end on Up and stops at the end on Down', () => {
        const root = panel(tag);
        const last = root.querySelectorAll('[data-jump-list-link]')[2];
        key(root.querySelector('input'), 'ArrowUp');
        expect(document.activeElement).toBe(last);
        key(last, 'ArrowDown');
        expect(document.activeElement).toBe(last);
    });

    it('skips filtered rows and activates the first visible row from search', () => {
        const root = panel(tag);
        const input = search(root, 'TV');
        const link = root.querySelectorAll('[data-jump-list-link]')[1];
        const click = vi.fn(event => event.preventDefault());
        link.addEventListener('click', click);
        key(input, 'ArrowDown');
        expect(document.activeElement).toBe(link);
        expect(key(input, 'Enter').defaultPrevented).toBe(true);
        expect(click).toHaveBeenCalledTimes(1);
    });

    it('leaves native Enter activation on rows alone', () => {
        const root = panel(tag);
        expect(key(root.querySelector('[data-jump-list-link]'), 'Enter').defaultPrevented).toBe(false);
    });

    it('leaves arrows alone and still swallows Enter when no row is visible', () => {
        const root = panel(tag);
        const input = search(root, 'absent');
        expect(key(input, 'ArrowDown').defaultPrevented).toBe(false);
        // A list inside the Move dialog's form would otherwise submit the move.
        expect(key(input, 'Enter').defaultPrevented).toBe(true);
    });
});

it('focuses a swapped search input and ignores unrelated swaps', () => {
    const root = panel();
    const input = root.querySelector('input');
    document.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: root}}));
    expect(document.activeElement).toBe(input);
    document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: document.createElement('div')}}));
    expect(document.activeElement).toBe(input);
});

it('installs delegated listeners only once', () => {
    const count = listeners.length;
    jump.initJumpLists();
    expect(listeners).toHaveLength(count);
});
