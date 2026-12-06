/**
 * Where a Settings page's header shows Save's status: under the buttons while they take one line,
 * and on Save's own line, before Save, once they take two, so the header never grows a third line
 * and its title never moves.
 *
 * jsdom lays nothing out, so each button's place is given as a page lays it out at a width.
 *
 * Mirrors: web/assets/js/app/settings-save-place.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {placeSaveStatus} from 'app/settings-save-place';

/**
 * Builds a header whose buttons sit where `places` says, by id, as `{top, left, width, height}`.
 *
 * @param {Record<string, {top: number, left: number, width: number, height: number}>} places
 */
function header(places) {
    document.body.innerHTML = `
        <div class="settings-action-bar-actions">
            <button id="advanced">Show Advanced</button>
            <button id="reset">Reset Defaults</button>
            <button id="settings-save-btn">Save</button>
            <div class="settings-save-status" aria-live="polite"></div>
        </div>`;
    const actions = /** @type {HTMLElement} */ (document.querySelector('.settings-action-bar-actions'));
    Object.defineProperty(actions, 'clientWidth', {get: () => 400});
    for (const [id, place] of Object.entries(places)) {
        const button = /** @type {HTMLElement} */ (document.getElementById(id));
        Object.defineProperty(button, 'offsetTop', {configurable: true, get: () => place.top});
        Object.defineProperty(button, 'offsetLeft', {get: () => place.left});
        Object.defineProperty(button, 'offsetWidth', {get: () => place.width});
        Object.defineProperty(button, 'offsetHeight', {get: () => place.height});
    }
    return actions;
}

describe("the place of Save's status", () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('stays under the buttons while they take one line', () => {
        const actions = header({
            advanced: {top: 4, left: 40, width: 120, height: 32},
            reset: {top: 4, left: 168, width: 130, height: 32},
            'settings-save-btn': {top: 4, left: 306, width: 94, height: 32},
        });

        placeSaveStatus(actions);

        expect(actions.hasAttribute('data-save-beside')).toBe(false);
    });

    it("goes on Save's line, before Save, once the buttons take two lines", () => {
        const actions = header({
            advanced: {top: 4, left: 142, width: 120, height: 32},
            reset: {top: 4, left: 270, width: 130, height: 32},
            'settings-save-btn': {top: 40, left: 306, width: 94, height: 32},
        });

        placeSaveStatus(actions);

        expect(actions.hasAttribute('data-save-beside')).toBe(true);
        expect(actions.style.getPropertyValue('--save-line-top')).toBe('40px');
        expect(actions.style.getPropertyValue('--save-line-height')).toBe('32px');
        expect(actions.style.getPropertyValue('--save-line-end')).toBe('94px');
    });

    it('goes back under the buttons when they fit one line again', () => {
        const actions = header({
            advanced: {top: 4, left: 142, width: 120, height: 32},
            reset: {top: 4, left: 270, width: 130, height: 32},
            'settings-save-btn': {top: 40, left: 306, width: 94, height: 32},
        });
        placeSaveStatus(actions);
        Object.defineProperty(document.getElementById('settings-save-btn'), 'offsetTop', {configurable: true, get: () => 4});

        placeSaveStatus(actions);

        expect(actions.hasAttribute('data-save-beside')).toBe(false);
    });
});
