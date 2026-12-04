/**
 * Tests for confirm-lines.js, which reads the lines a page declares for its confirms.
 *
 * Mirrors: web/assets/js/app/confirm-lines.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {confirmLines} from 'app/confirm-lines';

/** @param {string} json */
function declare(json) {
    const script = document.createElement('script');
    script.type = 'application/json';
    script.id = 'confirm-lines';
    script.textContent = json;
    document.body.appendChild(script);
}

afterEach(() => {
    document.getElementById('confirm-lines')?.remove();
});

describe('confirmLines', () => {
    it('returns the lines declared under the name', () => {
        declare('{"purge":["One","Two"]}');
        expect(confirmLines('purge')).toEqual(['One', 'Two']);
    });

    it('returns nothing for a name the page does not declare', () => {
        declare('{"purge":["One"]}');
        expect(confirmLines('remove')).toEqual([]);
    });

    it('returns nothing when the page declares nothing or the declaration is broken', () => {
        expect(confirmLines('purge')).toEqual([]);
        declare('{');
        expect(confirmLines('purge')).toEqual([]);
    });
});
