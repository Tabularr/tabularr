import {describe, expect, it} from 'vitest';
import {noBreakHtml} from 'app/no-break-text';
import cases from '../Fixtures/no-break-text.json';

// NoBreakTextTest reads the same rows, so the browser and the server join the same spaces.
describe('no-break text shared with PHPUnit', () => {
    it.each(cases)('$name', ({html, expected}) => {
        expect(noBreakHtml(html)).toBe(expected);
    });

    it.each(cases)('$name, on a second pass', ({html, expected}) => {
        expect(noBreakHtml(noBreakHtml(html))).toBe(expected);
    });

    it('reads a sentence that starts with a number and an entity', () => {
        const names = cases.map((row) => row.name);
        expect(names).toContain('a sentence that starts with a number');
        expect(names).toContain('an entity counts as one character and joins onward');
    });
});
