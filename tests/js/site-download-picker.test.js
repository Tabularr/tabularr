/**
 * Tests for the website's download picker and a guide's tabs, which show the visitor's own
 * platform first.
 *
 * Mirrors: site/public/assets/site.js
 */

import {readFileSync} from 'node:fs';
import {afterEach, describe, expect, it} from 'vitest';

const SITE_JS = readFileSync('site/public/assets/site.js', 'utf8');

const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
const WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

/** Runs site.js on a download page for a visitor with this agent and touch points. */
function pickFor(userAgent, maxTouchPoints) {
    document.body.innerHTML = ['windows', 'macos', 'deb', 'docker']
        .map((os) => `<button class="pick" data-os="${os}"></button><div class="download-panel" data-panel="${os}"></div>`)
        .join('');
    Object.defineProperty(navigator, 'userAgent', {value: userAgent, configurable: true});
    Object.defineProperty(navigator, 'maxTouchPoints', {value: maxTouchPoints, configurable: true});
    new Function(SITE_JS)();

    return {
        yours: document.querySelector('.pick.is-yours')?.dataset.os ?? null,
        shown: document.querySelector('.download-panel:not([hidden])')?.dataset.panel ?? null,
    };
}

describe('the download picker', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('shows macOS to a Mac', () => {
        expect(pickFor(MAC, 0)).toEqual({yours: 'macos', shown: 'macos'});
    });

    it('shows Docker to an iPad, which names itself Macintosh but has a touch screen', () => {
        expect(pickFor(MAC, 5)).toEqual({yours: 'docker', shown: 'docker'});
    });

    it('shows Windows to Windows', () => {
        expect(pickFor(WINDOWS, 0)).toEqual({yours: 'windows', shown: 'windows'});
    });
});

/** Runs site.js on a guide page whose step has a Linux, a Mac, and a Windows tab, and names the tab shown. */
function tabFor(userAgent, maxTouchPoints) {
    const tabs = ['linux', 'mac', 'windows'];
    document.body.innerHTML = '<div class="docs-tabs" data-tabs><div role="tablist">'
        + tabs.map((slug, index) => `<button role="tab" data-tab="${slug}" aria-selected="${index === 0}"></button>`).join('')
        + '</div>' + tabs.map((slug) => `<div data-panel="${slug}"></div>`).join('') + '</div>';
    Object.defineProperty(navigator, 'userAgent', {value: userAgent, configurable: true});
    Object.defineProperty(navigator, 'maxTouchPoints', {value: maxTouchPoints, configurable: true});
    localStorage.clear();
    new Function(SITE_JS)();

    return document.querySelector("[role='tab'][aria-selected='true']")?.dataset.tab ?? null;
}

describe("a guide's tabs", () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('open the Mac tab for a Mac', () => {
        expect(tabFor(MAC, 0)).toBe('mac');
    });

    it('keep the first tab for an iPad, which names itself Macintosh but has a touch screen', () => {
        expect(tabFor(MAC, 5)).toBe('linux');
    });

    it('open the Windows tab for Windows', () => {
        expect(tabFor(WINDOWS, 0)).toBe('windows');
    });
});
