/**
 * The top bar's three-dot More Pages button and its menu, which list the alert pages that fold
 * into it when the bar is short of room.
 *
 * The keys are the System Menu's: the arrows open the menu and move between its rows, and Escape
 * closes it with the focus back on the button. The button sits in a live region that a count's
 * change patches, and the menu stays open through that patch. A row whose page still shows in the
 * bar is not drawn, and the arrows pass it by.
 *
 * Mirrors: web/assets/js/app/topbar-pages.js
 */

import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {initTopbarPages} from 'app/topbar-pages';
import {morphElement} from 'app/dom-morph';
import {resetMenusForTests} from 'app/menu-controller';

function regionHtml(count, expanded = 'false') {
    return '<div id="topbar-alerts" class="topbar-alerts">'
        + `<a id="topbar-alert-staged" class="topbar-alert${count === 0 ? ' is-idle' : ''}" href="/staged">Staged</a>`
        + '<button type="button" id="topbar-more-toggle" class="topbar-more-btn" aria-haspopup="menu"'
        + ` aria-expanded="${expanded}" aria-controls="topbar-pages-menu" aria-label="More Pages"`
        + ` data-name-all="More Pages${count > 0 ? `: Staged Files, ${count} waiting` : ''}"></button>`
        + '</div>';
}

function build() {
    document.body.innerHTML = '<div class="topbar-pages" id="topbar-pages">'
        + regionHtml(0)
        + '<div class="menu menu--end topbar-pages-menu" id="topbar-pages-menu" role="menu" hidden>'
        + '<div id="topbar-pages-rows" role="none">'
        + '<a class="menu-item topbar-pages-item" role="menuitem" href="/staged">Staged Files</a>'
        + '<a class="menu-item topbar-pages-item" role="menuitem" href="/metadata-matches">Metadata Matches</a>'
        + '<a class="menu-item topbar-pages-item" role="menuitem" href="/new-subtitles">New Subtitles</a>'
        + '</div>'
        + '</div></div>';
    initTopbarPages();

    return {
        toggle: () => document.getElementById('topbar-more-toggle'),
        menu: document.getElementById('topbar-pages-menu'),
        rows: Array.from(document.querySelectorAll('.topbar-pages-item')),
    };
}

function press(target, key) {
    target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

describe('the More Pages menu', () => {
    beforeEach(() => resetMenusForTests());
    afterEach(() => {
        resetMenusForTests();
        document.body.innerHTML = '';
    });

    it('opens from a press on the button and closes from a second one', () => {
        const {toggle, menu} = build();

        toggle().click();
        expect(menu.hidden).toBe(false);
        expect(toggle().getAttribute('aria-expanded')).toBe('true');

        toggle().click();
        expect(menu.hidden).toBe(true);
        expect(toggle().getAttribute('aria-expanded')).toBe('false');
    });

    it('opens from ArrowDown with the first page focused, and the arrows walk every row', () => {
        const {toggle, menu, rows} = build();

        press(toggle(), 'ArrowDown');
        expect(menu.hidden).toBe(false);
        expect(document.activeElement).toBe(rows[0]);

        press(menu, 'ArrowDown');
        press(menu, 'ArrowDown');
        expect(document.activeElement, 'the rows are reached in order').toBe(rows[2]);

        press(menu, 'ArrowDown');
        expect(document.activeElement, 'wraps to the first row').toBe(rows[0]);
    });

    /** A page that still shows in the bar has no row drawn, so the arrows pass it by. */
    it('walks only the rows of the pages folded into the button', () => {
        const {toggle, menu, rows} = build();
        rows[0].style.display = 'none';

        press(toggle(), 'ArrowDown');
        expect(document.activeElement).toBe(rows[1]);

        press(menu, 'ArrowDown');
        press(menu, 'ArrowDown');
        expect(document.activeElement, 'wraps past the row that is not drawn').toBe(rows[1]);

        press(menu, 'End');
        expect(document.activeElement).toBe(rows[2]);
    });

    it('closes on Escape and gives the focus back to the button', () => {
        const {toggle, menu} = build();
        press(toggle(), 'ArrowDown');

        press(document, 'Escape');

        expect(menu.hidden).toBe(true);
        expect(document.activeElement).toBe(toggle());
    });

    it('closes when a page is chosen', () => {
        const {toggle, menu, rows} = build();
        toggle().click();
        rows[1].addEventListener('click', (event) => event.preventDefault());

        rows[1].click();

        expect(menu.hidden).toBe(true);
    });

    /** A count that arrives while the menu is open patches the button and leaves the menu open. */
    it('stays open through a count that patches the button', () => {
        const {toggle, menu} = build();
        toggle().click();
        const template = document.createElement('template');
        template.innerHTML = regionHtml(12);

        morphElement(document.getElementById('topbar-alerts'), template.content.firstElementChild);

        expect(menu.hidden).toBe(false);
        expect(toggle().getAttribute('aria-expanded')).toBe('true');
        expect(toggle().getAttribute('data-name-all')).toBe('More Pages: Staged Files, 12 waiting');
        expect(document.getElementById('topbar-alert-staged').classList.contains('is-idle')).toBe(false);

        toggle().click();
        expect(menu.hidden, 'the patched button still closes its menu').toBe(true);
    });

    /**
     * A wider window, or a count that leaves no idle alert to fold, hides the button, and an open
     * menu that stayed would hang under the bar from nothing, empty because no alert has folded.
     */
    describe('when the button stops being drawn', () => {
        /** @type {Array<() => void>} */
        let resizeCallbacks = [];
        const realResizeObserver = globalThis.ResizeObserver;

        beforeEach(() => {
            resizeCallbacks = [];
            globalThis.ResizeObserver = class {
                constructor(callback) {
                    this.callback = () => callback([], this);
                }
                observe() {
                    resizeCallbacks.push(this.callback);
                }
                unobserve() {}
                disconnect() {
                    resizeCallbacks = resizeCallbacks.filter((callback) => callback !== this.callback);
                }
            };
        });
        afterEach(() => {
            globalThis.ResizeObserver = realResizeObserver;
        });

        const resize = () => [...resizeCallbacks].forEach((callback) => callback());

        it('closes the open menu once the bar hides the button', () => {
            const {toggle, menu} = build();
            toggle().click();
            expect(menu.hidden).toBe(false);

            toggle().style.display = 'none';
            resize();

            expect(menu.hidden, 'no menu hangs from a button that is not drawn').toBe(true);
            expect(toggle().getAttribute('aria-expanded')).toBe('false');
        });

        it('keeps the menu open while the button still shows', () => {
            const {toggle, menu} = build();
            toggle().click();

            resize();

            expect(menu.hidden).toBe(false);
        });

        it('stops watching once the menu closes', () => {
            const {toggle} = build();
            toggle().click();
            toggle().click();

            expect(resizeCallbacks, 'a closed menu leaves no observer behind').toEqual([]);
        });
    });
});

describe('topbar-pages registration', () => {
    it('is in the import map and started by main.js', () => {
        const layout = readFileSync('src/Web/Views/layout.php', 'utf8');
        const main = readFileSync('web/assets/js/app/main.js', 'utf8');

        expect(layout).toContain("'topbar-pages'");
        expect(layout).toContain("'menu-button'");
        expect(main).toMatch(/import\s*\{\s*initTopbarPages\s*\}\s*from\s*"app\/topbar-pages"/);
        expect(main).toMatch(/initTopbarPages\(\);/);
    });
});
