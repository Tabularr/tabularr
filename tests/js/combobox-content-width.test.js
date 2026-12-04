/**
 * Content-width fallback for browsers without `field-sizing: content`.
 *
 * Firefox gained that property well after 140 ESR. The build Debian 13 ships,
 * and without it an <input> carrying no width of its own falls back to the
 * 20-character default of its `size` attribute. Every flat (toolbar) combobox
 * therefore rendered 179px wide whatever its label said, which is what made
 * Styles / Columns / Filters / Libraries come out half again too wide there
 * while the settings pages, whose comboboxes are `width: 100%`, looked right.
 *
 * jsdom stands in for that browser: the suite forces the component's
 * `field-sizing` feature test to report false (see below) so the measured path
 * is the one exercised. It has no layout either, so the text measures 0px wide
 * every assertion here is about WHICH inputs get an explicit width and WHEN,
 * never about the number.
 *
 * Mirrors: web/assets/js/app/combobox.js, web/assets/css/app/combobox.css
 */

import { describe, it, expect, afterEach, beforeAll, afterAll } from 'vitest';
import { readFileSync } from 'node:fs';
import { createComboBox } from 'app/combobox';

const OPTIONS = [
    { value: 'a', label: 'All Styles' },
    { value: 'b', label: 'A considerably longer preset name' },
];

const PX = /^\d+px$/;

/** Stand in for the CSS rule that marks an input as content-sized. */
function markContentSized(input) {
    input.style.setProperty('--combobox-content-sized', '1');
}

describe('combobox content-width fallback', () => {
    // Pin the feature test to false: this file is about the fallback that runs
    // WITHOUT `field-sizing: content`, so it must not depend on what the
    // environment happens to claim. jsdom 29 had no CSS.supports at all and
    // reported false by accident; jsdom 30 added it and answers true for every
    // property it can parse, including `field-sizing`, which it does not
    // implement, which sent these tests down the native path where the
    // component deliberately writes no width.
    const nativeSupports = CSS.supports;

    beforeAll(() => {
        CSS.supports = () => false;
    });

    afterAll(() => {
        CSS.supports = nativeSupports;
    });

    /** @type {HTMLElement | null} */
    let container = null;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
        container = null;
    });

    function build() {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({ container, options: OPTIONS, selectedValue: 'a' });
        return { cb, input: container.querySelector('.combobox-input') };
    }

    it('leaves a parent-sized combobox alone', () => {
        const { cb, input } = build();

        // The default combobox is `width: 100%`; measuring it would fight the
        // layout that owns it, so an unmarked input must never be touched.
        expect(input.style.width).toBe('');

        cb.setValue('b');
        expect(input.style.width).toBe('');
    });

    it('sizes a content-sized input, and re-sizes it on every value change', () => {
        const { cb, input } = build();
        markContentSized(input);

        cb.setValue('b');
        expect(input.style.width).toMatch(PX);

        // Not a one-shot: the width belongs to the value on display, so the next
        // value gets its own measurement rather than inheriting this one.
        input.style.removeProperty('width');
        cb.setValue('a');
        expect(input.style.width).toMatch(PX);
    });

    it('measures on open, for a combobox built into a detached container', () => {
        // A detached element has no computed style to read a font off, so no
        // width can be taken at construction time. Opening is the next moment the
        // trigger is certainly in the document and about to be looked at.
        const detached = document.createElement('div');
        const cb = createComboBox({ container: detached, options: OPTIONS, selectedValue: 'a' });
        const input = detached.querySelector('.combobox-input');
        expect(input.style.width).toBe('');

        container = document.createElement('div');
        document.body.appendChild(container);
        container.appendChild(detached);
        markContentSized(input);

        cb.open();
        expect(input.style.width).toMatch(PX);
        cb.destroy();
    });
});

describe('flat combobox CSS contract', () => {
    /** Declarations only. A mention inside a comment is not a rule. */
    const css = readFileSync('web/assets/css/app/combobox.css', 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

    it('pairs every `field-sizing: content` with the fallback marker', () => {
        // The JS fallback finds content-sized inputs by the marker alone, so the
        // two declarations are one decision and must not drift apart: a rule
        // carrying only `field-sizing` gets no fallback on Firefox ESR, and one
        // carrying only the marker gets a measured width it never asked for.
        const blocks = css.split('}');
        const sized = blocks.filter((b) => /field-sizing:\s*content/.test(b));
        const marked = blocks.filter((b) => /--combobox-content-sized:\s*1/.test(b));

        expect(sized.length).toBeGreaterThan(0);
        expect(marked.length).toBe(sized.length);
        for (const block of sized) {
            expect(block).toMatch(/--combobox-content-sized:\s*1/);
        }
    });
});
