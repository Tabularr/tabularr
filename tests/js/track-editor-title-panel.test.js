/**
 * Tests for track-editor-title-panel.js. The title button's shared popover.
 *
 * Mirrors: web/assets/js/app/track-editor-title-panel.js
 * Covers opening one popover for the whole dialog from any row's button, the
 * format list and the combine choice reflecting and writing the row, Custom
 * handing over to the editor, and the ways it closes.
 */

import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {fileById} from 'app/track-editor-model';
import {drawnRow} from 'app/track-editor-view';
import {fileView, mountDialog, trackView} from './support/edit-tracks-dialog.js';

const PARENS = '{language_name} ({properties})';

const CONFIG = {
    tokens: [{id: 'language_name', label: 'Language name', description: 'Language'}],
    premades: [{name: 'Language name', template: '{language_name}'}, {name: 'Language (properties)', template: PARENS}],
    saved: [{id: '4', name: 'Mine', template: '{codec}'}],
    languageNames: {EN: 'English'},
};

function mount() {
    document.body.innerHTML = '';
    mountDialog([fileView({id: 1, tracks: [
        trackView({id: 1, uid: 'a1', title: 'Orig', tokens: {codec_display: 'AAC'}, flags: {forced: 'on'}}),
        trackView({id: 2, uid: 'a2', title: 'Second', tokens: {codec_display: 'AAC'}, flags: {forced: 'on'}}),
    ]})], {outside: `<script type="application/json" id="et-title-format-config" data-lang-names>${JSON.stringify(CONFIG)}</script>`});
}

/** The record of a track. @param {string} uid */
const track = (uid) => fileById('1').tracks.find((each) => each.uid === uid);

async function settle() {
    document.dispatchEvent(new Event('htmx:afterSettle'));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

const row = (uid) => drawnRow(track(uid));
const button = (uid) => row(uid).querySelector('.et-title-format');
const title = (uid) => row(uid).querySelector('[data-field="title"]').value;
const panel = () => document.querySelector('.et-title-panel');
const formatItems = () => [...panel().querySelectorAll('.et-title-panel-formats .menu-item')];
const checkedFormat = () => formatItems().find((item) => item.getAttribute('aria-checked') === 'true')?.textContent.trim();
const pressedCombine = () => [...panel().querySelectorAll('[data-title-policy][aria-pressed="true"]')].map((item) => item.textContent.trim());
const formatItem = (label) => formatItems().find((item) => item.textContent.trim() === label);
const combineItem = (label) => [...panel().querySelectorAll('[data-title-policy]')].find((item) => item.textContent.trim() === label);

/** @type {any} */ let titlePanel;

beforeEach(async () => {
    await import('app/track-editor-title-format');
    titlePanel = await import('app/track-editor-title-panel');
    mount();
    await settle();
});

afterEach(() => {
    titlePanel.closePanel({focusButton: false});
    document.body.innerHTML = '';
});

describe('opening', () => {
    it('lists None, the shipped and saved formats and Custom, with None checked and no combine choice', () => {
        button('a1').click();

        expect(panel().hidden).toBe(false);
        expect(formatItems().map((item) => item.textContent.trim()))
            .toEqual(['None', 'Language name', 'Language (properties)', 'Mine', 'Custom…']);
        expect(checkedFormat()).toBe('None');
        expect(pressedCombine()).toEqual([]);
        expect([...panel().querySelectorAll('[data-title-policy]')].map((item) => item.textContent.trim()))
            .toEqual(['Replace', 'Add After', 'Add Before', 'Only If Empty', 'Clear']);
        expect(button('a1').getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(formatItem('None'));
    });

    it('shares one popover across the rows and shows the row it is opened on', () => {
        button('a1').click();
        formatItem('Language name').click();

        button('a2').click();

        expect(document.querySelectorAll('.et-title-panel')).toHaveLength(1);
        expect(checkedFormat()).toBe('None');
        expect(button('a1').getAttribute('aria-expanded')).toBe('false');
        button('a1').click();
        expect(checkedFormat()).toBe('Language name');
        expect(pressedCombine()).toEqual(['Replace']);
    });

    it('checks Custom for a template no format names', () => {
        track('a1').titleFormat = '{language_name} – {codec}';
        track('a1').titlePolicy = 'append';

        button('a1').click();

        expect(checkedFormat()).toBe('Custom…');
        expect(pressedCombine()).toEqual(['Add After']);
    });
});

describe('picking', () => {
    it('writes the row title from a format and stays open', () => {
        button('a1').click();

        formatItem('Language (properties)').click();

        expect(title('a1')).toBe('English (Forced)');
        expect(panel().hidden).toBe(false);
        expect(checkedFormat()).toBe('Language (properties)');
        expect(pressedCombine()).toEqual(['Replace']);
    });

    it('combines with the current title through the combine choice', () => {
        button('a1').click();
        formatItem('Language name').click();

        combineItem('Add Before').click();

        expect(title('a1')).toBe('English Orig');
        expect(pressedCombine()).toEqual(['Add Before']);
    });

    it('clears the title and returns to None, and None restores it', () => {
        button('a1').click();
        formatItem('Language name').click();

        combineItem('Clear').click();
        expect(title('a1')).toBe('');
        expect(checkedFormat()).toBe('None');
        expect(pressedCombine()).toEqual(['Clear']);

        formatItem('None').click();
        expect(title('a1')).toBe('Orig');
        expect(pressedCombine()).toEqual([]);
    });

    it('hands Custom over to the editor anchored on the same button', () => {
        button('a1').click();

        formatItem('Custom…').click();

        expect(panel().hidden).toBe(true);
        expect(document.querySelector('.et-format-panel').hidden).toBe(false);
        expect(button('a1').getAttribute('aria-expanded')).toBe('false');
    });
});

describe('closing', () => {
    it('closes on Escape before the dialog hears it, and puts focus back on the button', () => {
        let dialogHeard = false;
        const listener = () => {
            dialogHeard = true;
        };
        document.addEventListener('keydown', listener);
        button('a1').click();

        formatItem('None').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        document.removeEventListener('keydown', listener);
        expect(panel().hidden).toBe(true);
        expect(dialogHeard).toBe(false);
        expect(document.activeElement).toBe(button('a1'));
    });

    it('closes on a click outside, and its own button toggles it closed', () => {
        button('a1').click();
        panel().dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        panel().dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(panel().hidden).toBe(false);

        button('a1').dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        expect(panel().hidden).toBe(false);
        button('a1').click();
        expect(panel().hidden).toBe(true);

        button('a1').click();
        row('a2').dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        row('a2').dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(panel().hidden).toBe(true);
    });

    it('closes once the dialog that owns its button is gone', async () => {
        button('a1').click();

        document.querySelector('.et-modal').remove();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(panel().hidden).toBe(true);
    });
});

describe('the keyboard', () => {
    it('moves through the formats with the arrow keys, wrapping at both ends', () => {
        button('a1').click();
        const press = (key) => document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true}));

        press('ArrowDown');
        expect(document.activeElement).toBe(formatItem('Language name'));
        press('ArrowUp');
        press('ArrowUp');
        expect(document.activeElement).toBe(formatItem('Custom…'));
    });
});
