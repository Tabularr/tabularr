/**
 * The top bar marks the current page in the mint neon on a faint wash of it, with no accent
 * line, and its buttons sit 4px apart now that they draw no edge.
 *
 * A Filters or Libraries box that narrows the media table takes the same amount of the neon as
 * its wash, from the one token both read.
 *
 * Reads web/assets/css/app/layout.css, tokens.css, toolbar.css, and combobox.css.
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
        expect(tokens['--topbar-btn-bg-active']).toBe('color-mix(in oklch, var(--accent-highlight) var(--accent-highlight-wash), var(--topbar-bg))');
        expect(tokens['--accent-highlight-wash']).toBe('13%');
        expect(tokens['--topbar-btn-active-line']).toBeUndefined();
    });

    it('spaces its buttons 4px apart', () => {
        expect(declarations('web/assets/css/app/layout.css', '.topbar-actions').gap).toBe('var(--space-2)');
    });
});

describe('the media table toolbar', () => {
    it('washes a narrowing Filters or Libraries box with the top bar\'s amount of the highlight', () => {
        const atRest = declarations('web/assets/css/app/toolbar.css', '.toolbar-right .combobox--flat.is-active');
        expect(atRest.background).toBe('var(--ctl-narrowing-bg)');

        const hovered = declarations('web/assets/css/app/toolbar.css', '.toolbar-right .combobox--flat.is-active:hover');
        expect(hovered.background).toBe('var(--ctl-narrowing-bg-hover)');
        const tokens = declarations('web/assets/css/app/tokens.css', ':root');
        expect(tokens['--ctl-narrowing-bg']).toBe('color-mix(in oklab, var(--accent-highlight) var(--accent-highlight-wash), var(--elevated-bg-mix))');
        expect(tokens['--ctl-narrowing-bg-hover']).toBe('color-mix(in oklab, var(--accent-highlight) var(--accent-highlight-wash), var(--ctl-bg-hover))');

        // The edge stays where it was, and nothing in the toolbar's sheet edges or washes a box
        // that is not narrowing, so Styles and Columns keep their look.
        expect(declarations('web/assets/css/app/combobox.css', '.combobox--flat.is-active')['border-color']).toBe('var(--modified)');
    });
});

describe('the top bar Tasks link', () => {
    /** Every rule of layout.css whose selector names the Tasks link's name. */
    function rulesOnTheTasksName() {
        const root = postcss.parse(fs.readFileSync(path.join(ROOT, 'web/assets/css/app/layout.css'), 'utf8'));
        const found = [];
        root.walkRules((rule) => {
            if (/topbar-task/u.test(rule.selector) && /topbar-btn-label/u.test(rule.selector)) {
                found.push(rule.selector.replace(/\s+/gu, ' ').trim());
            }
        });
        return found;
    }

    it('shows its name Tasks while nothing runs, as Settings shows its name, and drops it only at the fit step that drops both', () => {
        expect(rulesOnTheTasksName()).toEqual([
            '.topbar[data-fit-steps~="control-icons"] :is(.topbar-tasks-btn, .topbar-settings-btn) .topbar-btn-label',
        ]);
    });

    it('holds the hidden count in place, unseen, while the bar measures its room', () => {
        expect(declarations('web/assets/css/app/layout.css', '.topbar.is-fitting .topbar-task-count[hidden]')).toEqual({
            display: 'inline-flex',
            visibility: 'hidden',
        });
    });
});
