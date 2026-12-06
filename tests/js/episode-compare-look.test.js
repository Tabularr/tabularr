/**
 * How Compare Episodes lays out a row, read from episode-orders.css.
 *
 * A row whose provider episode's title wraps to two lines keeps its Change link in the middle of
 * the row, as every other cell is, rather than on the first line's baseline above the middle.
 *
 * Mirrors: web/assets/css/app/episode-orders.css
 */

import fs from 'node:fs';
import path from 'node:path';
import postcss from 'postcss';
import {describe, expect, it} from 'vitest';

const CSS = fs.readFileSync(path.resolve(import.meta.dirname, '..', '..', 'web/assets/css/app/episode-orders.css'), 'utf8');

/** The declarations of the rules whose selector is exactly `selector`, the later winning. */
function declarations(selector) {
    const found = {};
    postcss.parse(CSS).walkRules((rule) => {
        if (rule.selector.replace(/\s+/gu, ' ').trim() === selector) {
            rule.walkDecls((decl) => {
                found[decl.prop] = decl.value;
            });
        }
    });
    return found;
}

describe('a Compare Episodes row', () => {
    it("centers the Change link on the row, whatever lines the episode's title takes", () => {
        expect(declarations('.eo-sure')['align-items']).toBe('center');
    });
});
