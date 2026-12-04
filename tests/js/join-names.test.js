/**
 * Mirrors: web/assets/js/app/join-names.js
 */
import {expect, it} from 'vitest';
import {joinNames} from 'app/join-names';

it.each([
    [[], 'and', ''],
    [['A'], 'and', 'A'],
    [['A', 'B'], 'or', 'A or B'],
    [['A', 'B', 'C'], 'and', 'A, B, and C'],
])('joins %j with %s', (names, word, text) => {
    expect(joinNames(names, word)).toBe(text);
});
