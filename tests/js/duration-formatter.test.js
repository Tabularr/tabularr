import {describe, expect, it} from 'vitest';
import cases from '../Fixtures/duration-formats.json';
import {elapsed, elapsedMs, position, remaining} from '../../web/assets/js/app/duration-formatter.js';

describe('duration formatter', () => {
    it.each(cases.elapsed)('writes %s seconds elapsed as %s', (seconds, text) => {
        expect(elapsed(seconds)).toBe(text);
    });

    it.each(cases.elapsedMs)('writes %s ms elapsed as %s', (ms, text) => {
        expect(elapsedMs(ms)).toBe(text);
    });

    it.each(cases.remaining)('writes %s seconds left as %s', (seconds, text) => {
        expect(remaining(seconds)).toBe(text);
    });

    it.each(cases.position)('writes the position %s as %s', (seconds, text) => {
        expect(position(seconds)).toBe(text);
    });
});
