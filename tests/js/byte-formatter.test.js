import {describe, expect, it} from 'vitest';
import {format, formatRounded, formatStaged} from 'app/byte-formatter';
import cases from '../Fixtures/byte-formats.json';

// ByteFormatterTest reads the same rows, so the browser and the server cannot drift apart.
describe('byte formats shared with PHPUnit', () => {
    it.each(cases)('$bytes bytes', ({bytes, format: standard, rounded, staged}) => {
        expect(format(bytes)).toBe(standard);
        expect(formatRounded(bytes)).toBe(rounded);
        expect(formatStaged(bytes)).toBe(staged);
    });
});
