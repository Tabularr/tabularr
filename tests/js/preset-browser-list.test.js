/**
 * Mirrors: web/assets/js/app/preset-browser-list.js
 */

import {describe, expect, it} from 'vitest';
import {browsePresets, categoryCounts, ratingStars, sortOptions} from 'app/preset-browser-list';

const preset = (id, name, extra = {}) => ({
    id, name, category: 'Video', description: '', keywords: [], author: '', card: {columns: []},
    standing: {count: 0, average: null, order: null}, saves: 0, published: '', updated: '', refused: '', ...extra,
});

describe('narrowing presets', () => {
    const presets = [
        preset('a', 'Cinema HDR', {description: 'Dolby Vision as pills', standing: {count: 38, average: 4.7, order: 4.5}, saves: 412, published: '2026-09-01', updated: '2026-11-22'}),
        preset('b', 'Colorblind Codecs', {category: 'Audio', keywords: ['palette'], standing: {count: 52, average: 4.8, order: 4.6}, saves: 530, published: '2026-10-01', updated: '2026-10-02'}),
        preset('c', 'Everything Marked', {card: {columns: ['Video · HDR Format']}, standing: {count: 3, average: null, order: null}, saves: 900, published: '2026-11-01', updated: '2026-11-01', author: 'basalt-example'}),
        preset('d', 'Broken One', {refused: 'It names a field this version does not have.', published: '2026-08-01'}),
    ];

    it('finds every word in the name, the description, the words, the author, or the columns', () => {
        expect(browsePresets(presets, {query: 'dolby PILLS'}).map((p) => p.id)).toEqual(['a']);
        expect(browsePresets(presets, {query: 'palette'}).map((p) => p.id)).toEqual(['b']);
        expect(browsePresets(presets, {query: 'hdr format'}).map((p) => p.id)).toEqual(['c']);
        expect(browsePresets(presets, {query: 'basalt'}).map((p) => p.id)).toEqual(['c']);
    });

    it('keeps one category, a least rating, and only what this version reads', () => {
        expect(browsePresets(presets, {category: 'Audio'}).map((p) => p.id)).toEqual(['b']);
        expect(browsePresets(presets, {rating: 4.75}).map((p) => p.id)).toEqual(['b']);
        expect(browsePresets(presets, {rating: 4}).map((p) => p.id).sort()).toEqual(['a', 'b'], 'A preset with too few ratings has no average to meet.');
        expect(browsePresets(presets, {onlyWorking: true}).map((p) => p.id)).not.toContain('d');
    });

    it('orders by each of the six sorts', () => {
        const order = (sort) => browsePresets(presets, {sort}).map((p) => p.id);
        expect(order('best')).toEqual(['b', 'a', 'c', 'd']);
        expect(order('saved')).toEqual(['c', 'b', 'a', 'd']);
        expect(order('newest')).toEqual(['c', 'b', 'a', 'd']);
        expect(order('updated')).toEqual(['a', 'c', 'b', 'd']);
        expect(order('name')).toEqual(['d', 'a', 'b', 'c']);
        expect(order('category')).toEqual(['b', 'd', 'a', 'c']);
    });

    it('counts each category among what the other narrowings keep', () => {
        expect(categoryCounts(browsePresets(presets, {query: 'co'}))).toEqual([['Audio', 1]]);
        expect(categoryCounts(presets)).toEqual([['Audio', 1], ['Video', 3]]);
    });

    it('keeps a preset with no category under Other, where the rail counts it', () => {
        const unfiled = [preset('e', 'No Shelf', {category: ''}), preset('f', 'Named Other', {category: 'Other'}), ...presets];

        expect(categoryCounts(unfiled)).toContainEqual(['Other', 2]);
        expect(browsePresets(unfiled, {category: 'Other'}).map((p) => p.id)).toEqual(['f', 'e']);
    });

    it('offers the website sorts only for people\'s presets', () => {
        expect(sortOptions('included').map((option) => option.value)).toEqual(['name', 'category']);
        expect(sortOptions('online').map((option) => option.value)).toEqual(['best', 'saved', 'newest', 'updated', 'name', 'category']);
    });
});

describe('stars', () => {
    it('rounds an average to the nearest half star', () => {
        expect(ratingStars(4.7)).toEqual({full: 4, half: 1, empty: 0});
        expect(ratingStars(4.8)).toEqual({full: 5, half: 0, empty: 0});
        expect(ratingStars(3.2)).toEqual({full: 3, half: 0, empty: 2});
        expect(ratingStars(0)).toEqual({full: 0, half: 0, empty: 5});
    });
});
