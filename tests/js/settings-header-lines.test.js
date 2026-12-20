/**
 * The room a Settings page's header has for its description and for Save's status: the description
 * ends before a second line of buttons, and the status stands at the right end of the description's
 * second line, so the header never grows and nothing in it moves.
 *
 * jsdom lays nothing out, so each part's place is given as a page lays it out at a width.
 *
 * Mirrors: web/assets/js/app/settings-header-lines.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';
import {readFileSync} from 'node:fs';
import {placeHeaderLines} from 'app/settings-header-lines';

/**
 * @param {number} left
 * @param {number} top
 * @param {number} width
 * @param {number} height
 */
const rect = (left, top, width, height) => ({left, top, width, height, right: left + width, bottom: top + height});

/** A header 600 wide from 100, whose description has two lines of 20 from 74 down. */
const HEADER = rect(100, 0, 600, 114);
const DESCRIPTION = rect(100, 74, 600, 40);

/**
 * Builds a header whose buttons and lines of text sit where the arguments say.
 *
 * @param {Array<ReturnType<typeof rect>>} buttons Show Advanced, Reset Defaults, and Save
 * @param {Array<ReturnType<typeof rect>>} lines the description's lines of text
 * @param {boolean} [saves] whether the page has Save's status
 */
function header(buttons, lines, saves = true) {
    document.body.innerHTML = `
        <header class="settings-action-bar">
            <div class="settings-header-text"><h1>Scanning</h1><p class="settings-header-sub">What a scan reads.</p></div>
            <div class="settings-action-bar-actions">
                <button></button><button></button><button id="settings-save-btn"></button>
                ${saves ? '<div class="settings-save-status"></div>' : ''}
            </div>
        </header>`;
    const bar = /** @type {HTMLElement} */ (document.querySelector('.settings-action-bar'));
    const place = (/** @type {Element} */ part, /** @type {any} */ at) => { part.getBoundingClientRect = () => at; };
    place(bar, HEADER);
    place(/** @type {Element} */ (bar.querySelector('.settings-header-sub')), DESCRIPTION);
    bar.querySelectorAll('button').forEach((button, index) => place(button, buttons[index]));
    vi.spyOn(document, 'createRange').mockReturnValue(/** @type {any} */ ({selectNodeContents() {}, getClientRects: () => lines}));
    placeHeaderLines(bar);
    return (/** @type {string} */ name) => bar.style.getPropertyValue(name);
}

const ONE_LINE = [rect(320, 32, 130, 38), rect(458, 32, 140, 38), rect(606, 32, 94, 38)];
const TWO_LINES = [rect(422, 32, 130, 38), rect(560, 32, 140, 38), rect(606, 74, 94, 38)];

describe("the lines of a Settings header", () => {
    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('gives the description the whole width, and the status its whole second line, beside one line of buttons', () => {
        const value = header(ONE_LINE, [rect(100, 76, 440, 16)]);

        expect(value('--settings-header-sub-beside')).toBe('0px');
        expect(value('--save-status-top')).toBe('94px');
        expect(value('--save-status-height')).toBe('20px');
        expect(value('--save-status-right')).toBe('0px');
        expect(value('--save-status-room')).toBe('600px');
    });

    it("ends the description and the status before the buttons' second line", () => {
        const value = header(TWO_LINES, [rect(100, 76, 400, 16)]);

        expect(value('--settings-header-sub-beside')).toBe('106px');
        expect(value('--save-status-right')).toBe('106px');
        expect(value('--save-status-room')).toBe('494px');
    });

    it('starts the status after a description that takes two lines', () => {
        const value = header(ONE_LINE, [rect(100, 76, 590, 16), rect(100, 96, 80, 16), rect(180, 96, 120, 16)]);

        expect(value('--save-status-room')).toBe('388px');
    });

    it('leaves the description its width where a button only reaches its first line', () => {
        const value = header([ONE_LINE[0], ONE_LINE[1], rect(606, 38, 94, 38)], [rect(100, 76, 440, 16)]);

        expect(value('--settings-header-sub-beside')).toBe('0px');
    });

    it('lets the description be an item of the header, so the column of the title does not hold it', () => {
        const css = readFileSync('web/assets/css/app/settings-shell.css', 'utf8').replace(/\/\*.*?\*\//gs, '');

        expect(css).toMatch(/\.settings-page \.settings-header-text \{\s*display: contents;\s*\}/);
    });

    it('ends the description before the buttons of a page that has no Save', () => {
        const value = header(TWO_LINES, [rect(100, 76, 400, 16)], false);

        expect(value('--settings-header-sub-beside')).toBe('106px');
        expect(value('--save-status-top')).toBe('');
    });
});
