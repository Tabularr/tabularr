/**
 * The top bar marks the current page in the mint neon on a faint wash of it, with no accent
 * line, and its buttons sit 4px apart now that they draw no edge.
 *
 * Reads web/assets/css/app/layout.css and tokens.css.
 */

import fs from 'node:fs';
import path from 'node:path';
import postcss from 'postcss';
import {describe, it, expect} from 'vitest';

const ROOT = path.resolve(import.meta.dirname, '..', '..');

/**
 * The declarations of every rule whose selector is exactly `selector`, the later winning.
 *
 * @param {string} file
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declarations(file, selector) {
    const root = postcss.parse(fs.readFileSync(path.join(ROOT, file), 'utf8'));
    /** @type {Record<string, string>} */
    const found = {};
    let seen = false;
    root.walkRules((rule) => {
        if (rule.selector.replace(/\s+/gu, ' ').trim() !== selector) {
            return;
        }
        seen = true;
        rule.walkDecls((decl) => {
            found[decl.prop] = decl.value;
        });
    });
    expect(seen, `${file} has no rule for ${selector}`).toBe(true);
    return found;
}

describe('the top bar', () => {
    it('draws the current page in the neon on a faint wash of it, with no accent line', () => {
        const active = declarations('web/assets/css/app/layout.css', ':is(.topbar-settings-btn, .topbar-tasks-btn, .topbar-alert).is-active');
        expect(active.color).toBe('var(--topbar-btn-text-active)');
        expect(active.background).toBe('var(--topbar-btn-bg-active)');
        expect(active['box-shadow']).toBeUndefined();

        const tokens = declarations('web/assets/css/app/tokens.css', ':root');
        expect(tokens['--topbar-btn-text-active']).toBe('var(--accent-highlight)');
        expect(tokens['--topbar-btn-bg-active']).toBe('color-mix(in oklch, var(--accent-highlight) 13%, var(--topbar-bg))');
        expect(tokens['--topbar-btn-active-line']).toBeUndefined();
    });

    it('spaces its buttons 4px apart', () => {
        expect(declarations('web/assets/css/app/layout.css', '.topbar-actions').gap).toBe('var(--space-2)');
    });
});
