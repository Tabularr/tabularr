/**
 * The top bar's Pages button and its menu, which list every page of Tabularr's own.
 *
 * The keys are the System Menu's: the arrows open the menu and move between its rows, and Escape
 * closes it with the focus back on the button. The button sits in a live region that a count's
 * change patches, and the menu stays open through that patch.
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
        + `<a id="topbar-alert-staged" class="topbar-alert" href="/staged"${count === 0 ? ' hidden' : ''}>Staged</a>`
        + '<button type="button" id="topbar-pages-toggle" class="topbar-pages-btn" aria-haspopup="menu"'
        + ` aria-expanded="${expanded}" aria-controls="topbar-pages-menu" aria-label="Pages${count > 0 ? `: Staged Files, ${count} waiting` : ''}">Pages</button>`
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
        toggle: () => document.getElementById('topbar-pages-toggle'),
        menu: document.getElementById('topbar-pages-menu'),
        rows: Array.from(document.querySelectorAll('.topbar-pages-item')),
    };
}

function press(target, key) {
    target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

describe('the Pages menu', () => {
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
        expect(toggle().getAttribute('aria-label')).toBe('Pages: Staged Files, 12 waiting');
        expect(document.getElementById('topbar-alert-staged').hidden).toBe(false);

        toggle().click();
        expect(menu.hidden, 'the patched button still closes its menu').toBe(true);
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
