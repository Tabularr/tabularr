/**
 * Tests for title-template-input.js. The chip-based template editor.
 *
 * Mirrors: web/assets/js/app/title-template-input.js
 * Exercises serialize/parse round-trips, unknown-token literals, paste
 * re-chipping, Enter prevention, adjacent-chip deletion, and picker insertion.
 */

import {afterEach, describe, expect, it, vi} from 'vitest';
import {createTitleTemplateInput} from 'app/title-template-input';

const CATALOG = [
    {id: 'language_name', label: 'Language name', description: 'Language display name'},
    {id: 'properties', label: 'Flags', description: 'Merged flag words'},
    {id: 'codec', label: 'Codec', description: 'Codec name'},
];

let host;
let api;

function make(opts = {}) {
    host = document.createElement('div');
    document.body.appendChild(host);
    api = createTitleTemplateInput(host, {catalog: CATALOG, ...opts});
    return api;
}

function editor() {
    return host.querySelector('.template-input-editor');
}

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('setValue / getValue round-trip', () => {
    it('parses known tokens into chips and round-trips', () => {
        make();
        api.setValue('{language_name} ({properties})');
        const chips = host.querySelectorAll('.template-input-chip');
        expect(chips.length).toBe(2);
        expect(chips[0].getAttribute('data-token')).toBe('language_name');
        expect(chips[0].textContent).toBe('Language name');
        expect(chips[0].getAttribute('contenteditable')).toBe('false');
        expect(api.getValue()).toBe('{language_name} ({properties})');
    });

    it('keeps unknown {…} as literal text', () => {
        make();
        api.setValue('{language_name} {not_a_token}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
        expect(api.getValue()).toBe('{language_name} {not_a_token}');
    });

    it('preserves literal text between and around chips', () => {
        make();
        api.setValue('pre {codec} - post');
        expect(api.getValue()).toBe('pre {codec} - post');
    });

    it('chip carries its description as a title tooltip', () => {
        make();
        api.setValue('{codec}');
        expect(host.querySelector('.template-input-chip').dataset.tooltip).toBe('Codec name');
    });

    it('parses {a|b} as one chip labeled with "or"', () => {
        make();
        api.setValue('{properties|language_name}');
        const chips = host.querySelectorAll('.template-input-chip');
        expect(chips.length).toBe(1);
        expect(chips[0].getAttribute('data-token')).toBe('properties|language_name');
        expect(chips[0].textContent).toBe('Flags or Language name');
        expect(chips[0].dataset.tooltip).toBe('First non-empty of Flags, Language name.');
        expect(api.getValue()).toBe('{properties|language_name}');
    });

    it('canonicalizes whitespace inside an or-chain on round-trip', () => {
        make();
        api.setValue('{properties | language_name}');
        expect(api.getValue()).toBe('{properties|language_name}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
    });

    it('keeps a pipe between brace pairs as a literal separator', () => {
        make();
        api.setValue('{properties}|{language_name}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(2);
        expect(api.getValue()).toBe('{properties}|{language_name}');
    });
});

describe('onChange / subscribe', () => {
    it('does not fire onChange on programmatic setValue', () => {
        const onChange = vi.fn();
        make({onChange});
        api.setValue('{codec}');
        expect(onChange).not.toHaveBeenCalled();
    });

    it('fires listeners on user input', () => {
        const onChange = vi.fn();
        make({onChange});
        const cb = vi.fn();
        api.subscribe(cb);
        editor().appendChild(document.createTextNode('hi'));
        editor().dispatchEvent(new Event('input', {bubbles: true}));
        expect(onChange).toHaveBeenCalledWith('hi');
        expect(cb).toHaveBeenCalledWith('hi');
    });
});

describe('Enter is prevented', () => {
    it('swallows Enter keydown', () => {
        make();
        const event = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        editor().dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
    });
});

describe('paste re-chips tokens', () => {
    it('inserts pasted text as plain text and re-parses tokens into chips', () => {
        make();
        const event = new Event('paste', {bubbles: true, cancelable: true});
        event.clipboardData = {getData: () => '{language_name} raw'};
        editor().dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
        expect(api.getValue()).toBe('{language_name} raw');
    });
});

describe('adjacent-chip deletion', () => {
    it('Backspace removes the chip immediately before the caret', () => {
        make();
        api.setValue('{codec}');
        const ed = editor();
        // Caret positioned in the editor, after the single chip (offset 1).
        const sel = window.getSelection();
        const range = document.createRange();
        range.setStart(ed, 1);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);

        const event = new KeyboardEvent('keydown', {key: 'Backspace', bubbles: true, cancelable: true});
        ed.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(host.querySelectorAll('.template-input-chip').length).toBe(0);
        expect(api.getValue()).toBe('');
    });

    it('Delete removes the chip immediately after the caret', () => {
        make();
        api.setValue('{codec}');
        const ed = editor();
        const sel = window.getSelection();
        const range = document.createRange();
        range.setStart(ed, 0);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);

        const event = new KeyboardEvent('keydown', {key: 'Delete', bubbles: true, cancelable: true});
        ed.dispatchEvent(event);
        expect(host.querySelectorAll('.template-input-chip').length).toBe(0);
    });
});

describe('token picker', () => {
    it('opens the menu with every catalog token and a live example', () => {
        make({exampleContext: () => ({language_name: 'English', properties: 'SDH', codec: 'SRT'})});
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        const items = host.querySelectorAll('.template-input-menu-item');
        expect(items.length).toBe(3);
        expect(items[0].querySelector('.menu-item-label').textContent).toBe('Language name');
        expect(items[0].querySelector('.menu-item-meta').textContent).toBe('English');
    });

    it('inserting a token from the picker appends a chip and fires onChange', () => {
        const onChange = vi.fn();
        make({onChange});
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        host.querySelector('.template-input-menu-item[data-token="codec"]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
        expect(api.getValue()).toBe('{codec}');
        expect(onChange).toHaveBeenCalledWith('{codec}');
    });

    it('insertToken() puts a chip at the caret the last edit left, for a button outside the field', () => {
        const onChange = vi.fn();
        make({onChange});
        api.setValue('{language_name}');
        const text = document.createTextNode(' dub');
        editor().appendChild(text);
        const range = document.createRange();
        range.setStart(text, 1);
        range.collapse(true);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        editor().dispatchEvent(new Event('input', {bubbles: true}));

        api.insertToken('codec');

        expect(api.getValue()).toBe('{language_name} {codec}dub');
        expect(onChange).toHaveBeenLastCalledWith('{language_name} {codec}dub');
    });

    it('merges a chip typed as | against the previous chip into an or-chain', () => {
        make();
        api.setValue('{properties}');
        const ed = editor();
        ed.appendChild(document.createTextNode('|'));
        const sel = window.getSelection();
        const range = document.createRange();
        range.setStart(ed, 2);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
        ed.dispatchEvent(new Event('mouseup', {bubbles: true}));
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        host.querySelector('.template-input-menu-item[data-token="language_name"]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
        expect(api.getValue()).toBe('{properties|language_name}');
    });

    it('does not merge when the pipe has spaces around it', () => {
        make();
        api.setValue('{properties} | ');
        const ed = editor();
        const sel = window.getSelection();
        const range = document.createRange();
        range.setStart(ed, ed.childNodes.length);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
        ed.dispatchEvent(new Event('mouseup', {bubbles: true}));
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        host.querySelector('.template-input-menu-item[data-token="language_name"]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(host.querySelectorAll('.template-input-chip').length).toBe(2);
        expect(api.getValue()).toBe('{properties} | {language_name}');
    });

    it('shows an or-chain hint in the token menu', () => {
        make();
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        expect(host.querySelector('.template-input-menu .menu-note').textContent).toMatch(/\| between chips/);
    });

    it('an outside click while the menu is open closes it', () => {
        make();
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        expect(host.querySelector('.template-input-menu').hidden).toBe(false);
        document.body.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(host.querySelector('.template-input-menu').hidden).toBe(true);
    });

    it('does not leave a document listener behind once the menu closes', () => {
        const addSpy = vi.spyOn(document, 'addEventListener');
        const removeSpy = vi.spyOn(document, 'removeEventListener');
        make();
        // Open then close via the outside-click dismissal.
        host.querySelector('.template-input-pick').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        document.body.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        const added = addSpy.mock.calls.filter(([type]) => type === 'click').length;
        const removed = removeSpy.mock.calls.filter(([type]) => type === 'click').length;
        // Every armed document click listener must be disarmed on close. No net
        // accumulation survives the modal's lifecycle.
        expect(added).toBe(removed);
    });
});
