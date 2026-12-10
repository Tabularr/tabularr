/**
 * Tests for utf-symbols.js. UTF_SYMBOLS validation, searchUtfSymbols(),
 * flagGlyphToCountryCode(), flagImageUrl().
 *
 * Mirrors: web/assets/js/app/utf-symbols.js
 */

import { describe, it, expect } from 'vitest';
import { UTF_SYMBOLS, searchUtfSymbols, flagGlyphToCountryCode, flagImageUrl } from 'app/utf-symbols';

// UTF_SYMBOLS data validation

describe('UTF_SYMBOLS', () => {
    it('is a non-empty array', () => {
        expect(Array.isArray(UTF_SYMBOLS)).toBe(true);
        expect(UTF_SYMBOLS.length).toBeGreaterThan(100);
    });

    it('every entry has a glyph string', () => {
        for (const entry of UTF_SYMBOLS) {
            expect(typeof entry.glyph).toBe('string');
            expect(entry.glyph.length).toBeGreaterThan(0);
        }
    });

    it('every entry has a keywords array', () => {
        for (const entry of UTF_SYMBOLS) {
            expect(Array.isArray(entry.keywords)).toBe(true);
            expect(entry.keywords.length).toBeGreaterThan(0);
        }
    });

    it('every entry has at least one keyword', () => {
        for (const entry of UTF_SYMBOLS) {
            expect(entry.keywords.length).toBeGreaterThanOrEqual(1);
        }
    });

    it('no unexpected duplicate glyphs', () => {
        const seen = new Set();
        const duplicates = [];
        for (const entry of UTF_SYMBOLS) {
            if (seen.has(entry.glyph)) {
                duplicates.push(entry.glyph);
            }
            seen.add(entry.glyph);
        }
        // Known intentional duplicates. Same glyph listed in multiple
        // categories (e.g. ▶ as both an arrow and a media symbol).
        const knownDuplicates = ['⇧', '⏎', '⊕', '▶', '♥'];
        // Sort both for stable comparison.
        duplicates.sort();
        expect(duplicates).toEqual([...knownDuplicates].sort());
    });

    it('all keywords are lowercase', () => {
        for (const entry of UTF_SYMBOLS) {
            for (const kw of entry.keywords) {
                expect(kw).toBe(kw.toLowerCase());
            }
        }
    });

    it('flag entries have isFlag: true', () => {
        const flags = UTF_SYMBOLS.filter(e => e.isFlag);
        expect(flags.length).toBeGreaterThan(20);
        for (const flag of flags) {
            expect(flag.isFlag).toBe(true);
        }
    });
});

// searchUtfSymbols

describe('searchUtfSymbols()', () => {
    it('returns all symbols for empty query', () => {
        const results = searchUtfSymbols('');
        expect(results.length).toBe(UTF_SYMBOLS.length);
    });

    it('returns all symbols for whitespace-only query', () => {
        const results = searchUtfSymbols('   ');
        expect(results.length).toBe(UTF_SYMBOLS.length);
    });

    it('returns all symbols for null/undefined (treated as empty)', () => {
        const results = searchUtfSymbols(null);
        expect(results.length).toBe(UTF_SYMBOLS.length);
    });

    it('finds exact glyph match at top', () => {
        const results = searchUtfSymbols('★');
        expect(results.length).toBeGreaterThan(0);
        expect(results[0].glyph).toBe('★');
    });

    it('finds symbols by keyword substring', () => {
        const results = searchUtfSymbols('arrow');
        expect(results.length).toBeGreaterThan(5);
        // Every result has 'arrow' in its keywords or in its Unicode name.
        for (const r of results) {
            const hasArrow = r.keywords.some(kw => kw.includes('arrow')) || r.name.includes('arrow');
            expect(hasArrow, r.glyph).toBe(true);
        }
    });

    it('finds a symbol by its Unicode name', () => {
        expect(searchUtfSymbols('broken circle')[0].glyph).toBe('⎋');
        expect(searchUtfSymbols('wastebasket')[0].glyph).toBe('🗑');
    });

    it('names every symbol, and every flag by its country', () => {
        for (const entry of UTF_SYMBOLS) {
            expect(entry.name, entry.glyph).toMatch(/^[a-z]/);
            expect(entry.name, entry.glyph).toBe(entry.name.toLowerCase());
            if (entry.isFlag) {
                expect(entry.name, entry.glyph).toMatch(/^flag: /);
            }
        }
    });

    it('ranks exact keyword match above prefix match', () => {
        // "star" should rank (exact match "star") above ☆
        const results = searchUtfSymbols('star');
        // Find index of
        const filledIdx = results.findIndex(r => r.glyph === '★');
        const emptyIdx = results.findIndex(r => r.glyph === '☆');
        // Has exact keyword "star", should rank higher
        expect(filledIdx).toBeLessThan(emptyIdx);
    });

    it('ranks prefix match above substring match', () => {
        // "check" should match "checkbox" as prefix and "check" as exact
        const results = searchUtfSymbols('check');
        // Items with "check" as exact keyword match score 50
        // Items with "checkbox" as prefix match score 30
        // Check ✓ (exact keyword "check") should be before ☐ (prefix "checkbox")
        const checkIdx = results.findIndex(r => r.glyph === '✓');
        const checkboxIdx = results.findIndex(r => r.glyph === '☐');
        expect(checkIdx).toBeLessThan(checkboxIdx);
    });

    it('is case-insensitive', () => {
        const lower = searchUtfSymbols('arrow');
        const upper = searchUtfSymbols('ARROW');
        expect(lower.length).toBe(upper.length);
        expect(lower[0].glyph).toBe(upper[0].glyph);
    });

    it('returns empty array for gibberish query', () => {
        const results = searchUtfSymbols('xyznonexistent123');
        expect(results).toEqual([]);
    });
});

// flagGlyphToCountryCode

describe('flagGlyphToCountryCode()', () => {
    it('converts 🇺🇸 to "us"', () => {
        expect(flagGlyphToCountryCode('🇺🇸')).toBe('us');
    });

    it('converts 🇬🇧 to "gb"', () => {
        expect(flagGlyphToCountryCode('🇬🇧')).toBe('gb');
    });

    it('converts 🇩🇪 to "de"', () => {
        expect(flagGlyphToCountryCode('🇩🇪')).toBe('de');
    });

    it('converts 🇯🇵 to "jp"', () => {
        expect(flagGlyphToCountryCode('🇯🇵')).toBe('jp');
    });

    it('returns empty string for non-flag glyphs', () => {
        expect(flagGlyphToCountryCode('★')).toBe('');
        expect(flagGlyphToCountryCode('→')).toBe('');
    });

    it('returns empty string for empty input', () => {
        expect(flagGlyphToCountryCode('')).toBe('');
    });
});

// flagImageUrl

describe('flagImageUrl()', () => {
    // The flags are vendored under web/assets/flags/, so the URL is on this server. Fetching
    // them from a CDN put a third-party origin in `img-src`, told that origin roughly what was
    // being browsed once per row, and left an offline install with a broken image per row.
    it('returns a URL on this server for 🇺🇸', () => {
        const url = flagImageUrl('🇺🇸');
        expect(url).toBe('/assets/flags/1f1fa-1f1f8.svg');
        expect(url).not.toContain('//');
    });

    it('returns correct codepoint path for 🇺🇸', () => {
        const url = flagImageUrl('🇺🇸');
        // U+1F1FA U+1F1F8 → 1f1fa-1f1f8
        expect(url).toContain('1f1fa-1f1f8');
    });

    it('works for 🇬🇧', () => {
        const url = flagImageUrl('🇬🇧');
        expect(url).toContain('1f1ec-1f1e7');
    });

    it('returns URL with only non-RIS codepoints filtered out for a non-flag', () => {
        const url = flagImageUrl('★');
        // No RIS codepoints → empty codepoint list → "https://...svg/.svg"
        expect(url).toContain('.svg');
    });
});
