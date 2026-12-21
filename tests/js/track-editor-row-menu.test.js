/**
 * Tests for track-editor-row-menu.js, the Select Similar Tracks menu of an Edit Tracks row.
 *
 * Mirrors: web/assets/js/app/track-editor-row-menu.js
 * Opening from the ⋯ button and from a right-click, the entries and their counts, a pick
 * replacing the selection and Ctrl+click adding to it, and the browser's own menu kept on a
 * text field.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {closeRowMenu} from 'app/track-editor-row-menu';
import {clearTrackSelection, selectedTrackRows, trackSelection} from 'app/track-editor-selected';
import {field, mount, press, row, select} from './support/edit-tracks-actions-fixture.js';

const menu = () => document.getElementById('et-row-menu');
const button = (uid) => row(uid).querySelector('.et-like-this');
const heading = () => menu().querySelector('.menu-heading').textContent;
const entries = () => [...menu().querySelectorAll('[data-et-like]')].map((item) => [
    item.querySelector('.menu-item-label').textContent,
    item.querySelector('.menu-item-meta').textContent,
]);
const entry = (text) => [...menu().querySelectorAll('[data-et-like]')].find((item) => item.textContent.includes(text));
const selectedUids = () => selectedTrackRows({includeUnkept: true}).map((track) => track.uid);

/** @param {Element} target @param {Object} [init] */
function rightClick(target, init = {}) {
    const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true, clientX: 40, clientY: 60, ...init});
    target.dispatchEvent(event);
    return event;
}

beforeEach(async () => {
    await mount();
});

afterEach(() => {
    closeRowMenu(false);
    clearTrackSelection();
    document.body.innerHTML = '';
});

describe('opening', () => {
    it('lists the tracks like this one with how many there are, from the ⋯ button', () => {
        press(button('a2'));

        expect(menu().hidden).toBe(false);
        expect(button('a2').getAttribute('aria-expanded')).toBe('true');
        expect(heading()).toBe('Select Similar Tracks');
        expect(entries()).toEqual([
            ['Japanese audio', '2'],
            ['2nd audio track', '2'],
            ['AAC 2.0 audio', '4'],
            ['All audio', '4'],
        ]);
        expect(menu().querySelector('.callout--guide').textContent).toBe('Replaces the selection. Ctrl+click adds to it.');
        expect(document.activeElement).toBe(menu().querySelector('[data-et-like="0"]'));
    });

    it('says Cmd+click on a Mac, where a click with Ctrl held is a right-click', () => {
        document.documentElement.dataset.commandKey = 'Cmd';
        press(button('a2'));
        delete document.documentElement.dataset.commandKey;

        expect(menu().querySelector('.callout--guide').textContent).toBe('Replaces the selection. Cmd+click adds to it.');
    });

    it('closes from its own button and from a press outside', () => {
        press(button('a2'));
        press(button('a2'));
        expect(menu().hidden).toBe(true);
        expect(button('a2').getAttribute('aria-expanded')).toBe('false');

        press(button('a2'));
        press(field('a1', 'title'));
        expect(menu().hidden).toBe(true);
    });

    it('opens at the pointer on a right-click on the row', () => {
        const event = rightClick(row('s1').querySelector('.et-codec'));

        expect(event.defaultPrevented).toBe(true);
        expect(menu().hidden).toBe(false);
        expect(heading()).toBe('Select Similar Tracks');
        expect(menu().style.left).toBe('40px');
        expect(menu().style.top).toBe('60px');
    });

    it('opens under the row button for the keyboard menu key, which reports no pointer', () => {
        rightClick(row('a1').querySelector('.et-codec'), {clientX: 0, clientY: 0});

        expect(menu().hidden).toBe(false);
        expect(button('a1').getAttribute('aria-expanded')).toBe('true');
    });

    it('keeps the browser menu on a text field and on selected text', () => {
        const onTitle = rightClick(field('a2', 'title'));
        expect(onTitle.defaultPrevented).toBe(false);
        expect(menu()?.hidden ?? true).toBe(true);

        const range = document.createRange();
        range.selectNodeContents(row('a2').querySelector('.et-codec'));
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        const onText = rightClick(row('a2').querySelector('.et-codec'));
        window.getSelection().removeAllRanges();
        expect(onText.defaultPrevented).toBe(false);
    });

    it('keeps the concise heading for a removed track and offers no position match', () => {
        field('a2', 'keep').checked = false;
        field('a2', 'keep').dispatchEvent(new Event('change', {bubbles: true}));
        press(button('a2'));

        expect(heading()).toBe('Select Similar Tracks');
        expect(entries().map(([label]) => label)).not.toContain('2nd audio track');
    });
});

describe('picking', () => {
    it('replaces the selection and turns its chips on', () => {
        select('s1');
        press(button('a2'));
        press(entry('Japanese audio'));

        expect(selectedUids()).toEqual(['a2', 'b2']);
        expect(trackSelection().query).not.toBeNull();
        expect(trackSelection().byHand).toBe(false);
        expect(menu().hidden).toBe(true);
        expect(document.activeElement).toBe(button('a2'));
    });

    it('adds to the selection with Ctrl', () => {
        select('s1');
        press(button('a2'));
        entry('2nd audio track').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));

        expect(selectedUids()).toEqual(['a2', 's1', 'b2']);
        expect(trackSelection().query).toBeNull();
        expect(trackSelection().byHand).toBe(true);
    });
});

describe('the keyboard', () => {
    it('moves among the entries with the arrows', () => {
        press(button('a2'));
        const items = [...menu().querySelectorAll('[data-et-like]')];
        items[0].dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(document.activeElement).toBe(items[1]);

        items[1].dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        items[0].dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        expect(document.activeElement).toBe(items[items.length - 1]);
    });

    it('closes on Escape, refocuses the row button and keeps the dialog open', () => {
        const dialogEscape = vi.fn();
        document.addEventListener('keydown', dialogEscape);
        press(button('a2'));
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        document.removeEventListener('keydown', dialogEscape);

        expect(menu().hidden).toBe(true);
        expect(document.activeElement).toBe(button('a2'));
        expect(dialogEscape).not.toHaveBeenCalled();
    });
});
