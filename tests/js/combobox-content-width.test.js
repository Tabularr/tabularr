/**
 * The width of a content-sized combo box.
 *
 * A closed content-sized box in a form or a dialog, such as Set Episode Order's Media Server, is as
 * wide as its longest option, plus the arrow's cell and a clear gap before it, so no option's
 * text reaches the arrow or is cut while the row has room. combobox.js measures every option's
 * text and writes the width on the input, on every browser, because `field-sizing: content`
 * sizes a field only to the value it shows. A toolbar's box, which its CSS marks sized to its
 * value, is as wide as the name it shows instead. A box whose CSS does not mark it content sized,
 * such as a settings field as wide as its column, gets no width.
 *
 * jsdom has no layout, so the tests that check the number stand a ruler in for the text: each
 * line of text measures seven pixels a character. The others check which inputs get a width and
 * when.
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

describe('combobox content width on a browser without field-sizing', () => {
    // Pin the feature test to false, because the width must not depend on what the
    // environment claims. jsdom answers true for every property it can parse,
    // including `field-sizing`, which it does not implement.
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

    it('sizes a content-sized input, and sizes it again on every value change', () => {
        const { cb, input } = build();
        markContentSized(input);

        cb.setValue('b');
        expect(input.style.width).toMatch(PX);

        // Not a one-shot: a value no option names can be longer than every option,
        // so each value is measured again.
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

describe('a content-sized combo box is as wide as its longest option', () => {
    const LONG = [
        { value: 'best', label: 'Closest Order of Each Series' },
        { value: 'tmdb', label: 'TMDB Aired' },
        { value: 'default', label: 'Library Default' },
    ];
    // The field's own chrome, as combobox.css draws a small box: 6px at the left, a 24px arrow
    // cell and a 6px gap at the right, and a 1px border on each side.
    const CHROME = 6 + 30 + 1 + 1;
    const nativeSupports = CSS.supports;
    const nativeRect = HTMLElement.prototype.getBoundingClientRect;

    beforeAll(() => {
        // A current browser, which sizes a field to its value by itself.
        CSS.supports = () => true;
        // The ruler is the one element off the page to the left, and its widest line is its width.
        HTMLElement.prototype.getBoundingClientRect = function () {
            if (this.style.left === '-9999px') {
                const width = Math.max(...(this.textContent ?? '').split('\n').map((line) => line.length)) * 7;
                return { left: -9999, right: -9999 + width, width, top: 0, bottom: 16, height: 16, x: -9999, y: 0 };
            }
            return nativeRect.call(this);
        };
    });

    afterAll(() => {
        CSS.supports = nativeSupports;
        HTMLElement.prototype.getBoundingClientRect = nativeRect;
    });

    /** @type {HTMLElement | null} */
    let container = null;

    afterEach(() => {
        container?.remove();
        container = null;
    });

    /**
     * @param {string} selected
     * @param {boolean} [marked] whether the CSS marks the box content sized
     */
    function build(selected, marked = true) {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({ container, options: LONG, selectedValue: selected, className: 'combobox--sm combobox--fit' });
        const input = /** @type {HTMLInputElement} */ (container.querySelector('.combobox-input'));
        input.style.cssText = `padding: 0 30px 0 6px; border: 1px solid;${marked ? ' --combobox-content-sized: 1' : ''}`;
        // The stylesheet is not in jsdom, so the box is drawn again once the field has its chrome.
        cb.setOptions(LONG, selected);
        return { cb, input };
    }

    it('is as wide as its longest option while it shows a shorter one', () => {
        const { input } = build('tmdb');

        // 28 characters of the longest option, the chrome, and the pixel that keeps a value
        // from an ellipsis at a width meant to fit it.
        expect(input.style.width).toBe(`${28 * 7 + CHROME + 1}px`);
    });

    it('keeps its width while the person picks another option', () => {
        const { cb, input } = build('best');
        const width = input.style.width;

        cb.setValue('default');

        expect(input.style.width).toBe(width);
    });

    it('measures again when its options are replaced', () => {
        const { cb, input } = build('tmdb');

        cb.setOptions([...LONG, { value: 'longer', label: 'An Order With a Much Longer Name Than Any' }]);

        expect(input.style.width).toBe(`${41 * 7 + CHROME + 1}px`);
    });

    it('gives a box its CSS does not mark content sized no width', () => {
        const { cb, input } = build('tmdb', false);

        cb.setValue('best');

        expect(input.style.width).toBe('');
    });
});

describe("a toolbar's combo box is as wide as the name it shows", () => {
    const NAMES = [
        { value: 'default', label: 'Default' },
        { value: 'browser', label: 'Movie Browser' },
        { value: 'long', label: 'English Audio Without English Subtitles' },
    ];
    // The field's own chrome, as combobox.css draws a toolbar's box: no left padding, because the
    // wrapper holds it, and a gutter before the arrow at the right.
    const CHROME = 20;
    const nativeSupports = CSS.supports;
    const nativeRect = HTMLElement.prototype.getBoundingClientRect;

    beforeAll(() => {
        CSS.supports = () => true;
        HTMLElement.prototype.getBoundingClientRect = function () {
            if (this.style.left === '-9999px') {
                const width = Math.max(...(this.textContent ?? '').split('\n').map((line) => line.length)) * 7;
                return { left: -9999, right: -9999 + width, width, top: 0, bottom: 16, height: 16, x: -9999, y: 0 };
            }
            return nativeRect.call(this);
        };
    });

    afterAll(() => {
        CSS.supports = nativeSupports;
        HTMLElement.prototype.getBoundingClientRect = nativeRect;
    });

    /** @type {HTMLElement | null} */
    let container = null;

    afterEach(() => {
        container?.remove();
        container = null;
    });

    /** Builds a toolbar's box, with the two markers the flat variant's CSS sets on its input. */
    function build(selected) {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({ container, options: NAMES, selectedValue: selected, className: 'combobox--flat' });
        const input = /** @type {HTMLInputElement} */ (container.querySelector('.combobox-input'));
        input.style.cssText = `padding: 0 ${CHROME}px 0 0; border: 0; --combobox-content-sized: 1; --combobox-sized-to-value: 1`;
        cb.setOptions(NAMES, selected);
        return { cb, input };
    }

    it('is no wider than its shown name and the gap and arrow after it', () => {
        const { input } = build('default');

        expect(input.style.width).toBe(`${'Default'.length * 7 + CHROME + 1}px`);
    });

    it("takes the new name's width when the person picks another", () => {
        const { cb, input } = build('default');

        cb.setValue('browser');
        expect(input.style.width).toBe(`${'Movie Browser'.length * 7 + CHROME + 1}px`);

        cb.setValue('long');
        expect(input.style.width).toBe(`${'English Audio Without English Subtitles'.length * 7 + CHROME + 1}px`);
    });

    it('is measured again when a mark such as Modified widens its gutter', () => {
        const { cb, input } = build('default');

        // The has-mark rule widens the gutter, which jsdom does not apply, so the test does.
        input.style.paddingRight = `${CHROME + 60}px`;
        cb.setMark({ label: 'Modified' });
        expect(input.style.width).toBe(`${'Default'.length * 7 + CHROME + 60 + 1}px`);
    });

    it('is marked in the CSS of the toolbar variant and of a fitted box in a row of fields, and of no other box', () => {
        const css = readFileSync('web/assets/css/app/combobox.css', 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        const block = (selector) => css.split('}').find((b) => b.trim().split('{')[0].trim() === selector) ?? '';

        expect(block('.combobox--flat .combobox-input')).toMatch(/--combobox-sized-to-value:\s*1/);
        expect(block('.combobox--fit-value .combobox-input')).toMatch(/--combobox-sized-to-value:\s*1/);
        expect(block('.combobox--fit .combobox-input')).not.toMatch(/--combobox-sized-to-value/);
        expect(css.match(/--combobox-sized-to-value:\s*1/g)).toHaveLength(2);
    });
});

describe('the gutter before the arrow', () => {
    /** Declarations only. A mention inside a comment is not a rule. */
    const css = readFileSync('web/assets/css/app/combobox.css', 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

    /**
     * Works out a calc() of the stylesheet with the given values of its custom properties.
     *
     * @param {string} expression
     * @param {Record<string, number>} values
     */
    function solve(expression, values) {
        const plain = expression
            .replace(/var\((--[\w-]+)(?:,\s*([\d.]+)px)?\)/g, (_, name, fallback) => String(values[name] ?? Number(fallback ?? NaN)))
            .replace(/calc\(/g, '(')
            .replace(/px/g, '');
        expect(plain).toMatch(/^[\d\s.+\-*()]+$/);
        return Function(`return ${plain};`)();
    }

    /** @param {string} selector */
    function declaration(selector, property) {
        const block = css.split('}').find((b) => b.trim().split('{')[0].trim() === selector);
        const match = block?.match(new RegExp(`(?:^|[;{\\s])${property}:\\s*([^;]+);`));
        return match?.[1].trim() ?? '';
    }

    // A box with a border keeps the arrow in a cell set in from the border, so the gap from the
    // text to the cell is the gutter and the 1px border, less the inset and the cell.
    const BOXES = [
        { name: 'a standard box', values: { '--combobox-toggle-width': 32, '--combobox-toggle-inset': 1, '--ctl-padding-x': 10 } },
        { name: 'a small box', values: { '--combobox-toggle-width': 24, '--combobox-toggle-inset': 1, '--ctl-padding-x': 6 } },
        { name: 'a builder box with its arrow 2px in', values: { '--combobox-toggle-width': 32, '--combobox-toggle-inset': 2, '--ctl-padding-x': 10 } },
    ];

    for (const { name, values } of BOXES) {
        it(`keeps the text of ${name} as far from the arrow as from its left edge`, () => {
            const gutter = solve(declaration('.combobox .combobox-input', 'padding-right'), values);

            expect(gutter + 1 - values['--combobox-toggle-inset'] - values['--combobox-toggle-width']).toBe(values['--ctl-padding-x']);
        });

        it(`keeps the text of ${name} with marks as far from the marks as from its left edge`, () => {
            const marks = { ...values, '--combobox-marks-width': 40 };
            const gutter = solve(declaration('.combobox.has-marks > .combobox-input', 'padding-right'), marks);
            const marksFromEdge = solve(declaration('.combobox-marks', 'right'), marks) + 40;

            expect(gutter + 1 - marksFromEdge).toBe(values['--ctl-padding-x']);
        });
    }

    it('sizes the arrow cell and sets it in by the values the gutter is worked out from', () => {
        expect(declaration('.combobox-toggle', 'width')).toBe('var(--combobox-toggle-width)');
        expect(declaration('.combobox-toggle', 'right')).toBe('var(--combobox-toggle-inset)');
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
