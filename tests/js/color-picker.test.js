/**
 * Tests for color-picker.js. The palette and the pure value helpers shared by
 * the Style Preset Builder and the Title Tag editor.
 *
 * Mirrors: web/assets/js/app/color-picker.js
 *
 * The value rules here are duplicated on the server in
 * App\Library\TitleTags\Models\TitleTag::cssColor(); TitleTagServiceTest
 * asserts the same table from that side. If the two ever disagree, a chip
 * renders one color server-side and a different one after a client re-render.
 */

import { describe, it, expect, beforeEach } from 'vitest';
import {readFileSync} from 'node:fs';
import CSS_NAMED_COLORS from 'app/css-named-colors';
import {ratio} from '../../tools/css-tone-contrast.mjs';
import {
    COLOR_SWATCHES,
    COLOR_THEME_TOKENS,
    colorCssValue,
    colorLabel,
    fillCssValue,
    fillInkCssValue,
    isAdaptiveColor,
    isCompleteColor,
    mixSpace,
    markSelectedColor,
    normalizeColor,
    renderColorChoices,
    renderColorSwatches,
    renderColorPopoverBody,
    bindColorPopover,
    closeColorPopovers,
    textCssValue,
} from 'app/color-picker';

describe('COLOR_SWATCHES', () => {
    it('is the theme-token palette, not raw colors', () => {
        expect(COLOR_SWATCHES.length).toBe(20);
        COLOR_SWATCHES.forEach((token) => {
            expect(token.startsWith('style-')).toBe(true);
        });
    });

    it('has no duplicates', () => {
        expect(new Set(COLOR_SWATCHES).size).toBe(COLOR_SWATCHES.length);
    });

    it('has a soft fill, a solid fill, and a solid-fill foreground in every theme', () => {
        for (const theme of ['light', 'dark', 'auto']) {
            const css = readFileSync(`web/assets/css/themes/${theme}.css`, 'utf8');
            for (const token of COLOR_SWATCHES) {
                expect(css).toContain(`--${token}-fill:`);
                expect(css).toContain(`--${token}-solid:`);
                expect(css).toContain(`--${token}-content:`);
            }
        }
    });
});

describe('fills and their text', () => {
    const {cases} = JSON.parse(readFileSync('tests/Fixtures/style-fill-parity.json', 'utf8'));

    // StyleDecorationTest reads the same cases.
    it.each(cases)('draws $color, soft $soft, as the server does', ({color, soft, fill, ink}) => {
        expect(fillCssValue(color, soft)).toBe(fill);
        expect(fillInkCssValue(color, soft)).toBe(ink);
    });

    it('draws nothing for an unset fill', () => {
        expect(fillCssValue('')).toBe('');
        expect(fillCssValue('', true)).toBe('');
        expect(fillInkCssValue('', true)).toBe('');
    });

    it('gives every CSS color name a solid fill whose text reads at 4.5 to 1', () => {
        const rgb = (hex) => [1, 3, 5].map((offset) => parseInt(hex.slice(offset, offset + 2), 16) / 255);
        const names = Object.entries(CSS_NAMED_COLORS);

        expect(names.length).toBeGreaterThan(100);
        for (const [name, hex] of names) {
            expect(ratio(rgb(hex), rgb(fillInkCssValue(name))), name).toBeGreaterThanOrEqual(4.5);
        }
    });
});

describe('fillInkCssValue()', () => {
    it('uses the theme foreground for a palette fill', () => {
        expect(fillInkCssValue('style-blue')).toBe('var(--style-blue-content)');
    });

    it('chooses a contrasting foreground for hex fills', () => {
        expect(fillInkCssValue('#000000')).toBe('#ffffff');
        expect(fillInkCssValue('#fff')).toBe('#000000');
    });

    it('chooses a contrasting foreground for named fills', () => {
        expect(fillInkCssValue('aquamarine')).toBe('#000000');
        expect(fillInkCssValue('navy')).toBe('#ffffff');
        expect(fillInkCssValue('__proto__')).toBe('');
    });
});

describe('colorCssValue()', () => {
    it('wraps a palette token in var()', () => {
        expect(colorCssValue('style-red')).toBe('var(--style-red)');
    });

    it('passes a hex through untouched', () => {
        expect(colorCssValue('#7c3aed')).toBe('#7c3aed');
    });

    it('returns an empty string for an unset color', () => {
        expect(colorCssValue('')).toBe('');
        expect(colorCssValue('   ')).toBe('');
        expect(colorCssValue(undefined)).toBe('');
        expect(colorCssValue(null)).toBe('');
    });

    it('passes a CSS color name through without adding a hex marker', () => {
        expect(colorCssValue('aquamarine')).toBe('aquamarine');
        expect(colorCssValue('RebeccaPurple')).toBe('rebeccapurple');
    });

    // StoredColorTest.php reads the same fixture, so a page and the builder draw one color.
    it('reads a color as the server does', () => {
        const cases = JSON.parse(readFileSync('tests/Fixtures/stored-color-cases.json', 'utf8'));
        expect(cases.colors.length).toBeGreaterThan(5);
        for (const {stored, css, text} of cases.colors) {
            expect(colorCssValue(stored), stored).toBe(css);
            expect(textCssValue(stored), stored).toBe(text ?? css);
            expect(isCompleteColor(stored), stored).toBe(true);
        }
        expect(cases.mixes.length).toBeGreaterThan(5);
        for (const {colors, space} of cases.mixes) {
            expect(mixSpace(colors[0], colors[1]), colors.join(' ')).toBe(space);
        }
        expect(cases.none.length).toBeGreaterThan(20);
        for (const text of cases.none) {
            expect(colorCssValue(text), text).toBe('');
            expect(textCssValue(text), text).toBe('');
            expect(fillCssValue(text), text).toBe('');
            expect(fillCssValue(text, true), text).toBe('');
            expect(fillInkCssValue(text), text).toBe('');
            expect(fillInkCssValue(text, true), text).toBe('');
            expect(isCompleteColor(text), text).toBe(false);
            expect(isAdaptiveColor(text), text).toBe(false);
        }
    });

    it('resolves every palette entry to a variable', () => {
        COLOR_SWATCHES.forEach((token) => {
            expect(colorCssValue(token)).toBe(`var(--${token})`);
        });
    });
});

describe('colorLabel()', () => {
    it('strips the token prefix', () => {
        expect(colorLabel('style-teal')).toBe('teal');
    });

    it('leaves a hex alone', () => {
        expect(colorLabel('#abcdef')).toBe('#abcdef');
    });

    it('is empty for an unset color', () => {
        expect(colorLabel('')).toBe('');
    });

    it('names a theme color as a person reads it rather than by its token', () => {
        expect(colorLabel('warning-icon')).toBe('amber (deeper)');
        expect(colorLabel('accent2-icon')).toBe('gold (deeper)');
        expect(colorLabel('contrast')).toBe('black or white');
        expect(colorLabel('info')).toBe('blue (info)');
    });

    it('gives every theme color a name of its own, which no palette color or CSS color has', () => {
        const names = COLOR_THEME_TOKENS.map(colorLabel);
        names.forEach((name, index) => expect(name, COLOR_THEME_TOKENS[index]).not.toBe(COLOR_THEME_TOKENS[index]));
        expect(new Set(names).size).toBe(COLOR_THEME_TOKENS.length);
        names.forEach((name) => {
            expect(COLOR_SWATCHES.map(colorLabel)).not.toContain(name);
            expect(Object.hasOwn(CSS_NAMED_COLORS, name)).toBe(false);
        });
    });
});

describe('normalizeColor()', () => {
    it('promotes a bare palette name to its token', () => {
        expect(normalizeColor('red')).toBe('style-red');
        expect(normalizeColor('  teal  ')).toBe('style-teal');
    });

    it('leaves a name that is not in the palette alone', () => {
        expect(normalizeColor('chartreuse')).toBe('chartreuse');
        expect(normalizeColor('Aquamarine')).toBe('aquamarine');
    });

    it('leaves tokens and hexes alone', () => {
        expect(normalizeColor('style-blue')).toBe('style-blue');
        expect(normalizeColor('#123456')).toBe('#123456');
    });

    it('reads the name of a theme color back as its token, and still takes the token', () => {
        COLOR_THEME_TOKENS.forEach((token) => {
            expect(normalizeColor(colorLabel(token))).toBe(token);
            expect(normalizeColor(colorLabel(token).toUpperCase())).toBe(token);
            expect(normalizeColor(token)).toBe(token);
        });
        expect(normalizeColor('  Amber (Deeper) ')).toBe('warning-icon');
        expect(normalizeColor('amber (deeper', true)).toBe('amber (deeper');
    });

    it('reads no theme color name where only fixed colors are offered', () => {
        expect(normalizeColor('amber (deeper)', false)).toBe('amber (deeper)');
    });

    it('reads a name as its CSS color where only fixed colors are offered', () => {
        expect(normalizeColor('white', false)).toBe('white');
        expect(normalizeColor('Red', false)).toBe('red');
        expect(normalizeColor('slate', false)).toBe('slate');
        expect(normalizeColor('style-red', false)).toBe('style-red');
    });

    it('is empty for empty input', () => {
        expect(normalizeColor('')).toBe('');
        expect(normalizeColor(undefined)).toBe('');
    });
});

describe('isAdaptiveColor() and isCompleteColor()', () => {
    it('counts every token as adaptive and no hex or CSS name', () => {
        expect(['style-red', 'accent2-icon'].map(isAdaptiveColor)).toEqual([true, true]);
        expect(['', '#fff', 'White', 'navy'].map(isAdaptiveColor)).toEqual([false, false, false, false]);
    });

    it('knows a whole color from one still being typed', () => {
        expect(['style-red', 'navy', '#fff', '#ffffff'].map(isCompleteColor)).toEqual([true, true, true, true]);
        expect(['', '#', '#ff', '#fffff', 'nav', 'style-re', 'toString'].map(isCompleteColor)).toEqual(Array(7).fill(false));
    });
});

describe('renderColorSwatches()', () => {
    /** @param {string} html */
    const groups = (html) => {
        const holder = document.createElement('div');
        holder.innerHTML = html;

        return [...holder.querySelectorAll('.color-swatches')].map((grid) => [
            grid.previousElementSibling?.textContent,
            [...grid.querySelectorAll('.color-swatch')].map((swatch) => swatch.getAttribute('data-color')),
        ]);
    };

    it('renders the palette and the fixed colors as two labeled groups', () => {
        for (const shade of ['', 'solid']) {
            expect(groups(renderColorSwatches('', {}, /** @type {''|'solid'} */ (shade)))).toEqual([
                ['Adapts to the Theme', COLOR_SWATCHES],
                ['Same in Every Theme', ['#ffffff', '#000000']],
            ]);
        }
    });

    it('lists gray once, and no fixed color, for a soft fill', () => {
        const [[label, colors], ...rest] = groups(renderColorSwatches('', {}, 'soft'));

        expect(label).toBe('Adapts to the Theme');
        expect(colors).toEqual(COLOR_SWATCHES.filter((color) => !['style-white', 'style-black'].includes(color)));
        expect(rest).toEqual([]);
        expect(renderColorSwatches('style-black', {}, 'soft')).toContain('is-selected" type="button" data-color="style-gray"');
    });

    it('draws each swatch in the shade it sets', () => {
        expect(renderColorSwatches('', {}, 'soft')).toContain('style="background:var(--style-red-fill)"');
        expect(renderColorSwatches('', {}, 'solid')).toContain('style="background:var(--style-red-solid)"');
        expect(renderColorSwatches('', {}, 'text')).toContain('style="background:var(--style-red-text)"');
        expect(renderColorSwatches('', {}, 'text')).toContain('style="background:#ffffff"');
        expect(renderColorSwatches('', {}, 'solid')).toContain('style="background:#ffffff"');
    });

    it('marks the fixed white for each way of writing it, and never for the adaptive white', () => {
        for (const value of ['#fff', '#FFFFFF', 'white']) {
            expect(renderColorSwatches(value)).toContain('is-selected" type="button" data-color="#ffffff"');
        }
        expect(renderColorSwatches('style-white')).toContain('is-selected" type="button" data-color="style-white"');
        expect(renderColorSwatches('style-white')).not.toContain('is-selected" type="button" data-color="#ffffff"');
    });

    it('colors each palette swatch by its token', () => {
        const html = renderColorSwatches('');

        expect(html).toContain('style="background:var(--style-red)"');
        expect(html).toContain('data-color="style-red"');
    });

    it('marks only the current color as selected', () => {
        const html = renderColorSwatches('style-green');

        expect((html.match(/is-selected/g) || []).length).toBe(1);
        expect(html).toContain('class="color-swatch is-selected" type="button" data-color="style-green"');
    });

    it('marks nothing when the current color is a hex outside the palette', () => {
        expect(renderColorSwatches('#123456')).not.toContain('is-selected');
    });

    it('stamps caller data attributes onto every swatch', () => {
        const html = renderColorSwatches('', { 'rule-id': 'style_1', 'color-target': 'iconColor' });

        expect(html).toContain('data-rule-id="style_1"');
        expect(html).toContain('data-color-target="iconColor"');
    });

    it('escapes a data attribute value rather than emitting it raw', () => {
        const html = renderColorSwatches('', { 'rule-id': '"><img>' });

        expect(html).not.toContain('"><img>');
        expect(html).toContain('&quot;&gt;&lt;img&gt;');
    });
});

describe('renderColorChoices()', () => {
    /** @param {string} current */
    const choices = (current) => {
        const holder = document.createElement('div');
        holder.innerHTML = renderColorChoices(current, {'color-target': 'textColor'});

        return [...holder.querySelectorAll('.color-choice')];
    };

    it('offers Automatic, White, and Black', () => {
        expect(choices('').map((choice) => [choice.textContent, choice.getAttribute('data-color')]))
            .toEqual([['Automatic', ''], ['White', '#ffffff'], ['Black', '#000000']]);
        expect(choices('').every((choice) => choice.getAttribute('data-color-target') === 'textColor')).toBe(true);
    });

    it('marks the current choice, and none for a color it does not offer', () => {
        const selected = (current) => choices(current).filter((choice) => choice.classList.contains('is-selected')).map((choice) => choice.textContent);

        expect(selected('')).toEqual(['Automatic']);
        expect(selected('#fff')).toEqual(['White']);
        expect(selected('black')).toEqual(['Black']);
        expect(selected('style-white')).toEqual([]);
        expect(selected('#123456')).toEqual([]);
    });

    it('moves the mark with markSelectedColor()', () => {
        const holder = document.createElement('div');
        holder.innerHTML = renderColorChoices('');
        markSelectedColor(holder, '#FFF');

        expect([...holder.querySelectorAll('[aria-pressed="true"]')].map((choice) => choice.textContent)).toEqual(['White']);
        expect(holder.querySelectorAll('.is-selected')).toHaveLength(1);
    });

    it('marks gray for white and black among the soft fills alone', () => {
        const marked = (shade) => {
            const holder = document.createElement('div');
            holder.innerHTML = renderColorSwatches('', {}, shade);
            markSelectedColor(holder, 'style-white');

            return [...holder.querySelectorAll('.is-selected')].map((swatch) => swatch.getAttribute('data-color'));
        };

        expect(marked('soft')).toEqual(['style-gray']);
        expect(marked('solid')).toEqual(['style-white']);
    });
});

describe('bindColorPopover()', () => {
    /** @type {HTMLElement} */
    let popover;
    /** @type {string} */
    let value;

    beforeEach(() => {
        document.body.innerHTML = '<div class="color-popover" hidden></div>';
        popover = /** @type {HTMLElement} */ (document.querySelector('.color-popover'));
        popover.innerHTML = renderColorPopoverBody();
        value = 'style-red';
    });

    /** @returns {{open: Function, close: Function, refresh: Function}} */
    function bind() {
        return bindColorPopover({
            popover,
            getValue: () => value,
            onChange: (next) => { value = next; },
        });
    }

    it('renders the swatch grid from the value at open time, not at bind time', () => {
        const picker = bind();
        value = 'style-blue';
        picker.refresh();

        const selected = popover.querySelector('.color-swatch.is-selected');
        expect(selected?.getAttribute('data-color')).toBe('style-blue');
        expect(/** @type {HTMLInputElement} */ (popover.querySelector('.color-hex-input')).value).toBe('blue');
    });

    it('reports the picked swatch and closes', () => {
        const picker = bind();
        picker.refresh();

        /** @type {HTMLElement} */ (popover.querySelector('.color-swatch[data-color="style-lime"]')).click();

        expect(value).toBe('style-lime');
        expect(popover.hidden).toBe(true);
    });

    it('accepts a bare palette name typed into the hex box', () => {
        const picker = bind();
        picker.refresh();

        const hex = /** @type {HTMLInputElement} */ (popover.querySelector('.color-hex-input'));
        hex.value = 'coral';
        hex.dispatchEvent(new Event('input', { bubbles: true }));

        expect(value).toBe('style-coral');
        expect(popover.querySelector('.color-swatch.is-selected')?.getAttribute('data-color')).toBe('style-coral');
    });

    it('accepts a CSS color name typed into the shared color input', () => {
        bind().refresh();

        const input = /** @type {HTMLInputElement} */ (popover.querySelector('.color-hex-input'));
        input.value = 'Aquamarine';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(value).toBe('aquamarine');
        expect(colorCssValue(value)).toBe('aquamarine');
    });

    it('clears the color on reset and closes', () => {
        const picker = bind();
        picker.refresh();

        /** @type {HTMLElement} */ (popover.querySelector('.color-reset')).click();

        expect(value).toBe('');
        expect(popover.hidden).toBe(true);
        expect(popover.querySelector('.color-swatch.is-selected')).toBeNull();
    });
});

describe('closeColorPopovers()', () => {
    it('hides every popover, or all but the one to keep', () => {
        document.body.innerHTML = '<div class="color-popover" id="a"></div><div class="color-popover" id="b"></div>';
        const a = /** @type {HTMLElement} */ (document.getElementById('a'));
        const b = /** @type {HTMLElement} */ (document.getElementById('b'));

        closeColorPopovers(b);
        expect(a.hidden).toBe(true);
        expect(b.hidden).toBe(false);

        closeColorPopovers();
        expect(b.hidden).toBe(true);
    });
});
