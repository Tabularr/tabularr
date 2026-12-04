/** Tests the shared open and close behavior of the quick options menus. */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {resetEscapeLayersForTests} from 'app/escape-layers';
import {createOptionsMenu} from 'app/options-menu';

const markup = `
    <input id="outside" type="text">
    <button id="options-btn" aria-expanded="false">Options</button>
    <div id="options-menu" hidden>
        <label><input id="first" type="checkbox" disabled>First</label>
        <label><input id="second" type="checkbox">Second</label>
    </div>`;

const el = (id) => document.getElementById(id);

/** @type {import('app/options-menu').OptionsMenu} */
let optionsMenu;
let syncMenuState;

beforeEach(() => {
    resetEscapeLayersForTests();
    document.body.innerHTML = markup;
    syncMenuState = vi.fn();
    optionsMenu = createOptionsMenu({
        menu: () => el('options-menu'),
        button: () => el('options-btn'),
        syncMenuState,
    });
});

afterEach(() => {
    optionsMenu.close();
});

describe('createOptionsMenu', () => {
    it('opens under its button, syncs the rows and focuses the first enabled checkbox', () => {
        optionsMenu.toggle();
        expect(el('options-menu').hidden).toBe(false);
        expect(el('options-menu').style.position).toBe('fixed');
        expect(el('options-btn').getAttribute('aria-expanded')).toBe('true');
        expect(syncMenuState).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(el('second'));
    });

    it('closes on a second toggle and clears its placement', () => {
        optionsMenu.toggle();
        optionsMenu.toggle();
        expect(el('options-menu').hidden).toBe(true);
        expect(el('options-menu').style.position).toBe('');
        expect(el('options-btn').getAttribute('aria-expanded')).toBe('false');
    });

    it('opens at the pointer inside the viewport', () => {
        optionsMenu.openAtPointer(40, 60);
        expect(el('options-menu').hidden).toBe(false);
        expect(el('options-menu').style.left).toBe('40px');
        expect(el('options-menu').style.top).toBe('60px');
        expect(el('options-btn').getAttribute('aria-expanded')).toBe('false');
    });

    it('opens a menu asked to open below under its button and under the pointer, and scrolls it inside itself', () => {
        optionsMenu.close();
        optionsMenu = createOptionsMenu({
            menu: () => el('options-menu'),
            button: () => el('options-btn'),
            syncMenuState,
            below: true,
        });
        const menu = el('options-menu');
        Object.defineProperty(menu, 'scrollHeight', {value: 900, configurable: true});
        Object.defineProperty(menu, 'offsetHeight', {value: 900, configurable: true});
        el('options-btn').getBoundingClientRect = () => ({left: 40, top: 300, right: 80, bottom: 330, width: 40, height: 30, x: 40, y: 300, toJSON: () => ({})});

        optionsMenu.toggle();
        expect(menu.style.top).toBe('334px');
        expect(menu.style.bottom).toBe('auto');
        expect(menu.style.maxHeight).toBe(`${window.innerHeight - 334 - 8}px`);
        optionsMenu.close();

        optionsMenu.openAtPointer(40, 200);
        expect(menu.style.top).toBe('200px');
        expect(menu.style.maxHeight).toBe(`${window.innerHeight - 200 - 8}px`);
        expect(menu.style.overflowY).toBe('auto');
        optionsMenu.close();
        expect(menu.style.maxHeight).toBe('');
    });

    it('keeps a pointer menu open while its own rows scroll and closes on a page scroll', () => {
        optionsMenu.openAtPointer(40, 60);
        el('options-menu').dispatchEvent(new Event('scroll'));
        expect(el('options-menu').hidden).toBe(false);
        window.dispatchEvent(new Event('scroll'));
        expect(el('options-menu').hidden).toBe(true);
    });

    it('consumes Escape before a bubble listener and returns focus to the button', () => {
        const competing = vi.fn();
        document.addEventListener('keydown', competing);
        el('options-btn').focus();
        optionsMenu.toggle();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(el('options-menu').hidden).toBe(true);
        expect(document.activeElement).toBe(el('options-btn'));
        expect(competing).not.toHaveBeenCalled();
        document.removeEventListener('keydown', competing);
    });

    it('returns focus from a pointer menu to the control that had it', () => {
        el('outside').focus();
        optionsMenu.openAtPointer(40, 60);
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(document.activeElement).toBe(el('outside'));
    });

    it('closes on a click outside, but not on one inside the menu or on its button', () => {
        /** @param {string} id */
        const click = (id) => {
            el(id).dispatchEvent(new Event('pointerdown', {bubbles: true}));
            el(id).dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        };
        optionsMenu.toggle();
        click('second');
        el('options-btn').dispatchEvent(new Event('pointerdown', {bubbles: true}));
        expect(el('options-menu').hidden).toBe(false);
        click('outside');
        expect(el('options-menu').hidden).toBe(true);
    });

    it('moves an open menu to a button an HTMX swap put in place of its own', () => {
        optionsMenu.toggle();
        el('options-btn').outerHTML = '<button id="options-btn" aria-expanded="false">Options</button>';
        document.dispatchEvent(new Event('htmx:afterSettle'));
        expect(el('options-btn').getAttribute('aria-expanded')).toBe('true');
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(document.activeElement).toBe(el('options-btn'));
    });
});
