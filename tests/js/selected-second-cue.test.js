/**
 * A selected row never relies on its wash alone, because the dark theme's selected wash sits
 * next to its hover wash. See docs/STYLE_GUIDELINES.md "The gold selected mark".
 */
import {readFileSync} from 'node:fs';
import {describe, expect, it} from 'vitest';

/**
 * @param {string} file
 * @param {string} selector
 * @returns {string} the declarations of every rule whose whole selector this is
 */
function declarations(file, selector) {
    const css = readFileSync(`web/assets/css/app/${file}`, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
    return [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter((rule) => rule[1].trim() === selector).map((rule) => rule[2]).join('');
}

describe('a selected row with no check or checkbox', () => {
    it.each([
        ['menu.css', '.menu-row.is-selected'],
        ['folder-picker.css', '[data-folder-picker][data-multi="0"] .folder-picker__row.is-selected'],
        ['shared-builder.css', '.shared-builder-templates-choice.is-selected'],
    ])('%s %s takes the gold bar', (file, selector) => {
        expect(declarations(file, selector)).toMatch(/box-shadow: inset 3px 0 0 var\(--accent2\);/);
    });
});
