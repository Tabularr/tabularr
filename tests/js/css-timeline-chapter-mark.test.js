import {readFileSync} from 'node:fs';
import {describe, expect, it} from 'vitest';

/** @param {string} css @param {string} selector @returns {string} what the last rule for the selector alone holds */
const rule = (css, selector) => [...css.matchAll(new RegExp(`(?:^|\\n|,\\n)${selector.replace(/[.-]/g, '\\$&')} \\{([^}]*)\\}`, 'g'))].at(-1)?.[1] ?? '';

describe('The chapter marks and the joins of the timeline dialog', () => {
    it('have a pink of their own, on the strips and in the legend, that the blue playhead beside them has not', () => {
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        const tokens = readFileSync('web/assets/css/app/tokens.css', 'utf8');

        expect(rule(styles, '.tla-chapter')).toContain('background: var(--chapter-mark);');
        expect(styles).toMatch(/\.tla-legend__sample--chapter,\n\.tla-legend__sample--join \{\s*width: 3px;\s*background: var\(--chapter-mark\);/);
        expect(rule(styles, '.tla-playhead')).toContain('var(--playhead)');
        // Pink is between the purple of the lines, at 295 degrees, and the red of a stretch cut out, at 26.
        const hue = Number(/--chapter-mark: oklch\([\d.]+% [\d.]+ ([\d.]+)deg\);/.exec(tokens)?.[1]);
        expect(hue).toBeGreaterThan(335);
        expect(hue).toBeLessThan(360);
        expect(tokens).toContain('--playhead: var(--info);');
    });
});
