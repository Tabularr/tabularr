/**
 * Every link takes the accent color with no underline, in place of the browser's blue, and the
 * rule that says so lives in base.css alone. On hover a link takes the stronger accent, and a
 * person who moves by keyboard sees a ring around the link that has focus.
 *
 * Reads every stylesheet under web/assets/css/app.
 */

import fs from 'node:fs';
import path from 'node:path';
import postcss from 'postcss';
import {describe, it, expect} from 'vitest';

const ROOT = path.resolve(import.meta.dirname, '..', '..');
const APP_CSS = path.join(ROOT, 'web', 'assets', 'css', 'app');

/**
 * The declarations of every rule whose selector is exactly `selector`, the later winning.
 *
 * @param {string} file
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declarations(file, selector) {
    const root = postcss.parse(fs.readFileSync(path.join(APP_CSS, file), 'utf8'));
    /** @type {Record<string, string>} */
    const found = {};
    root.walkRules((rule) => {
        if (rule.selector.replace(/\s+/gu, ' ').trim() === selector) {
            rule.walkDecls((decl) => {
                found[decl.prop] = decl.value;
            });
        }
    });
    return found;
}

/**
 * Every selector of every app stylesheet that draws an underline, with its file.
 *
 * @returns {string[]}
 */
function underlinedSelectors() {
    /** @type {string[]} */
    const found = [];
    for (const file of fs.readdirSync(APP_CSS).filter((name) => name.endsWith('.css'))) {
        postcss.parse(fs.readFileSync(path.join(APP_CSS, file), 'utf8')).walkRules((rule) => {
            let underlines = false;
            rule.walkDecls(/^text-decoration(-line)?$/u, (decl) => {
                underlines ||= /\bunderline\b/u.test(decl.value);
            });
            if (underlines) {
                for (const selector of rule.selectors) {
                    found.push(`${file} ${selector.replace(/\s+/gu, ' ').trim()}`);
                }
            }
        });
    }
    return found.sort();
}

describe('links', () => {
    it('take the accent with no underline, the stronger accent on hover, and a ring on keyboard focus', () => {
        const link = declarations('base.css', ':where(a:any-link)');
        expect(link.color).toBe('var(--accent-text)');
        expect(link['text-decoration']).toBe('none');
        expect(declarations('base.css', ':where(a:any-link:hover)').color).toBe('var(--accent-text-emphasis)');
        const focus = declarations('base.css', ':where(a:any-link:focus-visible)');
        expect(focus.outline).toBe('2px solid var(--ctl-focus-border)');
        expect(focus['outline-offset']).toBe('2px');
    });

    it('are styled by base.css alone, so no other stylesheet sets every link of a region again', () => {
        expect(declarations('help-page.css', '.help-body a:not([class])')).toEqual({});
        expect(declarations('settings.css', '.settings-section-desc a')).toEqual({});
    });

    it('draw no underline at rest or on hover, except the few that are not links in the accent', () => {
        expect(underlinedSelectors()).toEqual([
            // A placeholder in a code sample, which a dashed underline marks as text to replace.
            'help-page.css .help-code .help-code-placeholder',
            // The Clear button of a saved secret, a danger action rather than a link.
            'settings-connections.css .connection-secret-clear',
            // Links drawn in a warning or an information color, whose hover cannot be a color.
            'provider-match.css .pm-shows__wrong:hover',
            'settings-title-tags-page.css a.ttag-sync-app-when--review:hover',
            // A provider's credit and a source's name in the detail band, which keep the text color
            // over artwork, where the accent disappears, so the underline alone marks the link.
            'provider-credit.css .provider-credit-link:focus-visible',
            'provider-credit.css .provider-credit-link:hover',
            // The reason of a failed file in the task monitor, inside a row a person points at.
            'task-monitor.css .tm-failure-cause:hover .tm-failure-reason',
        ].sort());
    });
});
