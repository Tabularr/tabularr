/**
 * Tests for the PCRE translation the bulk rename preview runs regex mode through.
 * The parity vectors in rename-rule-vectors.json cover what PHP and the preview share.
 */

import {describe, it, expect} from 'vitest';
import {compilePcre, expandPcreReplacement} from 'app/pcre-pattern';

const supportsOptionGroups = (() => {
    try {
        new RegExp('(?i:a)', 'u');
        return true;
    } catch {
        return false;
    }
})();

/** @param {string} find @param {string} text @param {boolean} [caseSensitive] */
function matches(find, text, caseSensitive = false) {
    const compiled = compilePcre(find, caseSensitive);
    if ('error' in compiled) {
        throw new Error(compiled.error);
    }
    return Array.from(text.matchAll(compiled.regex), (match) => match[0]);
}

describe('compilePcre()', () => {
    it('reports a construct JavaScript cannot run as unsupported', () => {
        for (const find of ['(?>a)', 'a++', 'a{2}+', '[[:alpha:]]', '\\h', '(?U)a+', '(*UTF)a', '[\\W]', '(?|a)']) {
            expect(compilePcre(find, false)).toEqual({error: 'unsupported'});
        }
    });

    it('reports a pattern PCRE refuses as invalid', () => {
        for (const find of ['[S0', '(unclosed', 'abc\\', '\\x{zz}', '\\p{Nope}']) {
            expect(compilePcre(find, false)).toEqual({error: 'invalid'});
        }
    });

    it('keeps a leading `]` in a class literal', () => {
        expect(matches('[]a]+', 'x]a]x')).toEqual([']a]']);
        expect(matches('[^]x]+', 'x]abx')).toEqual(['ab']);
    });

    it('drops a pattern comment', () => {
        expect(matches('a(?#note)b', 'ab')).toEqual(['ab']);
    });

    it('reads a single-quoted named group', () => {
        expect(matches("(?'n'a)\\k<n>", 'aa')).toEqual(['aa']);
    });

    it.skipIf(!supportsOptionGroups)('carries an inline option to the end of its group and later alternatives', () => {
        expect(matches('(a(?i)b|c)', 'aB C Ab c', true)).toEqual(['aB', 'C', 'c']);
        expect(matches('x(?i:y)z', 'xYz xYZ', true)).toEqual(['xYz']);
    });

    it.skipIf(supportsOptionGroups)('reports an inline option after the start as unsupported where option groups are missing', () => {
        expect(compilePcre('a(?i)b', false)).toEqual({error: 'unsupported'});
    });
});

describe('expandPcreReplacement()', () => {
    const match = ['b', 'b', undefined];

    it('puts back the groups preg_replace reads', () => {
        expect(expandPcreReplacement('$0|$1|\\1|${1}|$01', match)).toBe('b|b|b|b|b');
    });

    it('puts back nothing for an unmatched or missing group', () => {
        expect(expandPcreReplacement('[$2][$9][$12][${3}]', match)).toBe('[][][][]');
    });

    it('keeps a dollar or backslash that refers to no group', () => {
        expect(expandPcreReplacement('$$ $& $a ${1 \\x $', match)).toBe('$$ $& $a ${1 \\x $');
    });

    it('reads a backslash before a dollar or backslash as making it literal', () => {
        expect(expandPcreReplacement('\\$1 \\\\1 \\\\$1', match)).toBe('$1 \\1 \\b');
    });
});
