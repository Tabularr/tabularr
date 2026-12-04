/**
 * A robot stands on nothing: the boxes that hold one in an empty screen and in a confirm dialog
 * draw no glow, shade, or backing of their own.
 */

import fs from 'node:fs';
import path from 'node:path';
import {describe, expect, it} from 'vitest';

const CSS = path.resolve(import.meta.dirname, '..', '..', 'web', 'assets', 'css');
const ROBOT = /\.(?:empty-state|confirm-dialog)__(?:art|illustration)\b/;
const DRAWS = /(?:^|;)\s*(?:background(?:-[a-z]+)?|box-shadow|filter|backdrop-filter|mask(?:-[a-z]+)?|content)\s*:/;

/**
 * Every rule of a sheet whose selector names a robot's box, with its declarations.
 *
 * @param {string} css
 * @returns {Array<{selector: string, body: string}>}
 */
function robotRules(css) {
    const text = css.replace(/\/\*[\s\S]*?\*\//g, '');
    return [...text.matchAll(/([^{};]+)\{([^{}]*)\}/g)]
        .map((match) => ({selector: match[1].trim(), body: match[2]}))
        .filter((rule) => ROBOT.test(rule.selector));
}

const draws = (rule) => /::?(?:before|after)\b/.test(rule.selector) || DRAWS.test(rule.body);

describe('a robot in an empty screen or a confirm dialog', () => {
    it('stands on nothing a stylesheet draws', () => {
        const sheets = fs.readdirSync(CSS, {recursive: true}).map(String).filter((file) => file.endsWith('.css'));
        const rules = sheets.flatMap((file) => robotRules(fs.readFileSync(path.join(CSS, file), 'utf8')));
        const named = new Set(rules.map((rule) => ROBOT.exec(rule.selector)?.[0]));

        expect([...named].sort()).toEqual(['.confirm-dialog__art', '.confirm-dialog__illustration', '.empty-state__art', '.empty-state__illustration']);
        expect(rules.filter(draws).map((rule) => rule.selector)).toEqual([]);
    });

    it.each([
        ['.empty-state__art::before { content: ""; background: radial-gradient(closest-side, red, transparent); }'],
        ['.confirm-dialog--alert .confirm-dialog__art { width: 230px; background-image: radial-gradient(red, transparent); }'],
        ['@media (width > 10px) { .confirm-dialog__illustration { filter: drop-shadow(0 0 9px red); } }'],
        ['.x, .empty-state__illustration { display: block; box-shadow: 0 0 9px red; }'],
    ])('is seen in %s', (css) => {
        expect(robotRules(css).filter(draws)).toHaveLength(1);
    });
});
