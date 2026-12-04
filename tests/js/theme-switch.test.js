/**
 * Tests for theme-switch.js, the one reader of the theme the server publishes on the page.
 *
 * The General save cannot send a script: the Content Security Policy refuses an inline
 * script in a swapped response, and the nonce that would admit one belongs to the document
 * rather than to the response that arrives later. So the theme arrives as data on an
 * element HTMX swaps out of band, and this module is what makes it visible.
 *
 * The half worth the test is that the attribute reaches `<html>` after the swap has already
 * replaced the element, because that is the order a save happens in, and that a save which
 * published nothing leaves the page on the theme it was served with.
 *
 * Mirrors: web/assets/js/app/theme-switch.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {applyPublishedTheme, initThemeSwitch, publishedTheme, rememberTheme, REMEMBERED_THEME_KEY} from 'app/theme-switch';

/** Publish a theme the way the General page's own markup does. */
function publish(theme) {
    document.body.innerHTML = `<span id="settings-applied-theme" hidden data-applied-theme="${theme}"></span>`;
}

/** Replace the element the way an out-of-band swap does, keeping the id and nothing else. */
function swapPublished(theme) {
    const replacement = document.createElement('span');
    replacement.id = 'settings-applied-theme';
    replacement.hidden = true;
    replacement.dataset.appliedTheme = theme;
    document.getElementById('settings-applied-theme').replaceWith(replacement);
}

function oobSwap() {
    document.body.dispatchEvent(new CustomEvent('htmx:oobAfterSwap', {bubbles: true}));
}

beforeEach(() => {
    document.documentElement.setAttribute('data-theme', 'light');
});

afterEach(() => {
    document.body.innerHTML = '';
    document.documentElement.removeAttribute('data-theme');
    localStorage.clear();
});

describe('publishedTheme()', () => {
    it('reads the theme the page published', () => {
        publish('dark');

        expect(publishedTheme()).toBe('dark');
    });

    /** A page that publishes nothing is every page but General. */
    it('is empty with no element at all', () => {
        document.body.innerHTML = '';

        expect(publishedTheme()).toBe('');
    });

    it('is empty for an element carrying no theme', () => {
        document.body.innerHTML = '<span id="settings-applied-theme" hidden></span>';

        expect(publishedTheme()).toBe('');
    });
});

describe('applyPublishedTheme()', () => {
    /** The attribute goes on `<html>`, which is where a theme stylesheet selects it. */
    it('puts the published theme on the document element', () => {
        publish('dark');

        applyPublishedTheme();

        expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
    });

    /**
     * A save the server refused publishes nothing, and the page was served with the right
     * theme. Writing the empty value would select no theme at all.
     */
    it('leaves the theme alone when nothing is published', () => {
        document.body.innerHTML = '';

        applyPublishedTheme();

        expect(document.documentElement.getAttribute('data-theme')).toBe('light');
    });

    /**
     * A pill's fill fades over its hover transition while its text changes at once, so the
     * new theme's text would sit on the old theme's fill. The transitions land at once, and a
     * keyframe animation such as a spinner keeps running.
     */
    it('finishes the transitions a theme change starts', () => {
        const transition = {transitionProperty: 'background', finish: vi.fn()};
        const spinner = {animationName: 'spin', finish: vi.fn()};
        document.getAnimations = vi.fn(() => [transition, spinner]);
        publish('dark');

        try {
            applyPublishedTheme();
        } finally {
            delete document.getAnimations;
        }

        expect(transition.finish).toHaveBeenCalledOnce();
        expect(spinner.finish).not.toHaveBeenCalled();
    });

    /** A save that keeps the theme cuts short no transition, such as a hover in progress. */
    it('leaves transitions alone when the theme stays the same', () => {
        const transition = {transitionProperty: 'background', finish: vi.fn()};
        document.getAnimations = vi.fn(() => [transition]);
        publish('light');

        try {
            applyPublishedTheme();
        } finally {
            delete document.getAnimations;
        }

        expect(transition.finish).not.toHaveBeenCalled();
    });
});

describe('initThemeSwitch()', () => {
    it('applies the theme the swap left behind', () => {
        publish('light');
        initThemeSwitch();

        swapPublished('dark');
        oobSwap();

        expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
    });

    /** Until a save arrives nothing changes, however many other swaps land. */
    it('keeps the theme through a swap that published nothing new', () => {
        publish('light');
        initThemeSwitch();

        oobSwap();

        expect(document.documentElement.getAttribute('data-theme')).toBe('light');
    });
});

/**
 * The pages drawn through layout-gate.php cannot read the database that holds the theme, so
 * they read the one every other page keeps in the browser's storage under this key.
 */
describe('rememberTheme()', () => {
    it('keeps the theme the page was served with under the key the gate pages read', () => {
        document.documentElement.setAttribute('data-theme', 'auto');

        rememberTheme();

        expect(REMEMBERED_THEME_KEY).toBe('tabularr-theme');
        expect(localStorage.getItem('tabularr-theme')).toBe('auto');
    });

    /** An empty value names no theme, so a choice kept earlier is not overwritten with it. */
    it('keeps nothing from a page served without a theme', () => {
        localStorage.setItem('tabularr-theme', 'dark');
        document.documentElement.removeAttribute('data-theme');

        rememberTheme();

        expect(localStorage.getItem('tabularr-theme')).toBe('dark');
    });

    /** A private window may refuse storage, and the page goes on without it. */
    it('goes on when the browser refuses storage', () => {
        const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('refused', 'SecurityError');
        });

        try {
            expect(() => rememberTheme()).not.toThrow();
        } finally {
            setItem.mockRestore();
        }
    });

    /** A save on the General page changes the theme without a navigation, so it is kept at once. */
    it('keeps the theme a save published', () => {
        publish('dark');

        applyPublishedTheme();

        expect(localStorage.getItem('tabularr-theme')).toBe('dark');
    });
});
