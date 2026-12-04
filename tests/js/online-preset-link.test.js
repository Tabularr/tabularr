/**
 * Tests for online-preset-link.js. A link to a preset's page on the website, with its name when Tabularr has it.
 *
 * Mirrors: web/assets/js/app/online-preset-link.js
 */

import { describe, expect, it } from 'vitest';
import { onlinePresetLink, presetSlug } from 'app/online-preset-link';

describe('a link to a preset on the website', () => {
    // Each pair is what presets/src/Catalog/Slug.php makes of the name, read from PHP itself.
    it.each([
        ['4K Episodes', '4k-episodes'],
        ['HDR Colors', 'hdr-colors'],
        ['Ünïcode — Café!', 'unicode-cafe'],
        ['日本語', 'preset'],
        ['  --Ａｂｃ　ＤＥＦ--  ', 'abc-def'],
        ['Œuvre ﬁne ½ İstanbul ẞtraße', 'uvre-fine-1-2-istanbul-tra-e'],
        ['A very long name that goes past sixty characters of slug - for sure, yes indeed', 'a-very-long-name-that-goes-past-sixty-characters-of-slug-for'],
        ['Kelvin K and Ångström Å', 'kelvin-k-and-angstrom-a'],
    ])('names %j in its address as the website does', (name, slug) => {
        expect(presetSlug(name)).toBe(slug);
    });

    it('carries the name when Tabularr has it, so the website has no redirect to make', () => {
        expect(onlinePresetLink('ee54d501', 'View', '4K Episodes').href).toBe('https://presets.tabularr.com/p/ee54d501/4k-episodes');
        expect(onlinePresetLink('ee54d501', 'View').href).toBe('https://presets.tabularr.com/p/ee54d501');
        expect(onlinePresetLink('ee54d501', 'View', '   ').href).toBe('https://presets.tabularr.com/p/ee54d501');
    });
});
