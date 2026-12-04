/**
 * Tests for filename-template-input.js. The chip editor for Sonarr filename templates.
 *
 * Mirrors: web/assets/js/app/filename-template-input.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {createFilenameTemplateInput} from 'app/filename-template-input';

let host;
let api;

function make() {
    host = document.createElement('div');
    document.body.appendChild(host);
    api = createFilenameTemplateInput(host, {ariaLabel: 'Filename template'});
    return api;
}

function editor() {
    return host.querySelector('.template-input-editor');
}

/** Select whole child nodes [start, end) of the editor, and let the editor remember it. */
function select(start, end) {
    const el = editor();
    const range = document.createRange();
    range.setStart(el, start);
    range.setEnd(el, end);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    el.dispatchEvent(new Event('mouseup', {bubbles: true}));
    return range;
}

function selectAll() {
    return select(0, editor().childNodes.length);
}

function clipboardEvent(type) {
    const event = new Event(type, {bubbles: true, cancelable: true});
    const stored = {};
    event.clipboardData = {
        setData: (kind, value) => { stored[kind] = value; },
        getData: () => '',
    };
    event.stored = stored;
    return event;
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('setValue / getValue round-trip', () => {
    it('parses known Sonarr tokens into chips, including wrapping', () => {
        make();
        api.setValue('{Series TitleYear} {[Quality Full]}{-Release Group}');
        const chips = host.querySelectorAll('.template-input-chip');
        expect(chips.length).toBe(3);
        expect(chips[1].textContent).toContain('Quality Full');
        expect(chips[1].querySelector('.br-chip-wrap').textContent).toBe('[');
        expect(api.getValue()).toBe('{Series TitleYear} {[Quality Full]}{-Release Group}');
    });

    it('chipifies {video.height} as a group.field token', () => {
        make();
        api.setValue('{video.height}');
        expect(host.querySelector('.template-input-chip').textContent).toBe('video.height');
        expect(api.getValue()).toBe('{video.height}');
    });

    it('keeps unknown {…} as literal text', () => {
        make();
        api.setValue('{Series Title} {Not A Token}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
        expect(api.getValue()).toBe('{Series Title} {Not A Token}');
    });
});

describe('paste and copy', () => {
    it('paste chipifies a TRaSH string', () => {
        make();
        const event = new Event('paste', {bubbles: true, cancelable: true});
        event.clipboardData = {getData: () => '{Series TitleYear} - S{season:00}E{episode:00}'};
        editor().dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(host.querySelectorAll('.template-input-chip').length).toBe(3);
        expect(api.getValue()).toBe('{Series TitleYear} - S{season:00}E{episode:00}');
    });

    it('copy serializes the brace template, not chip labels', () => {
        make();
        api.setValue('{[Quality Full]}');
        selectAll();
        const event = clipboardEvent('copy');
        editor().dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(event.stored['text/plain']).toBe('{[Quality Full]}');
    });

    it('copy takes the selected range, not the whole template', () => {
        make();
        api.setValue('{Series Title} - {Episode Title}');
        // Nodes: [chip, " - ", chip]. Take the separator and the second chip.
        select(1, 3);
        const event = clipboardEvent('copy');
        editor().dispatchEvent(event);
        expect(event.stored['text/plain']).toBe(' - {Episode Title}');
    });

    it('copy with nothing selected puts nothing on the clipboard', () => {
        make();
        api.setValue('{Series Title}');
        select(0, 0);
        const event = clipboardEvent('copy');
        editor().dispatchEvent(event);
        expect(event.stored['text/plain']).toBe('');
    });
});

describe('cut', () => {
    it('removes only the selected range and leaves the rest', () => {
        make();
        api.setValue('{Series Title} - {Episode Title}');
        select(1, 3);
        const event = clipboardEvent('cut');
        editor().dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(event.stored['text/plain']).toBe(' - {Episode Title}');
        expect(api.getValue()).toBe('{Series Title}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
    });

    it('with nothing selected leaves the template alone', () => {
        make();
        api.setValue('{Series Title}');
        select(0, 0);
        const event = clipboardEvent('cut');
        editor().dispatchEvent(event);
        expect(event.stored['text/plain']).toBe('');
        expect(api.getValue()).toBe('{Series Title}');
    });
});

describe('insertRaw', () => {
    it('inserts a token and chipifies it', () => {
        make();
        api.insertRaw('{video.height}');
        expect(api.getValue()).toBe('{video.height}');
        expect(host.querySelectorAll('.template-input-chip').length).toBe(1);
    });

    it('inserts at the caret rather than at the end', () => {
        make();
        api.setValue('AB');
        const el = editor();
        const range = document.createRange();
        range.setStart(el.firstChild, 1);
        range.collapse(true);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        el.dispatchEvent(new Event('mouseup', {bubbles: true}));

        api.insertRaw('{Series Title}');
        expect(api.getValue()).toBe('A{Series Title}B');
    });

    it('leaves the caret after the new chip, so the next insert follows it', () => {
        make();
        api.setValue('AB');
        const el = editor();
        const range = document.createRange();
        range.setStart(el.firstChild, 1);
        range.collapse(true);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        el.dispatchEvent(new Event('mouseup', {bubbles: true}));

        api.insertRaw('{Series Title}');
        api.insertRaw('{Episode Title}');
        expect(api.getValue()).toBe('A{Series Title}{Episode Title}B');
    });

    it('replaces the selected range', () => {
        make();
        api.setValue('{Series Title} - {Episode Title}');
        select(1, 3);
        editor().dispatchEvent(new Event('mouseup', {bubbles: true}));
        api.insertRaw('{Air-Date}');
        expect(api.getValue()).toBe('{Series Title}{Air-Date}');
    });
});
