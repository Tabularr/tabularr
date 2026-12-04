/**
 * Tests for the Media Table addresses app/core builds: the folder jump and the title page a
 * page other than the Media Table opens, the title page's name segment, and the address the
 * table shows while a title is the place.
 *
 * Mirrors: web/assets/js/app/core.js
 *
 * A full page load re-applies every remembered control the URL does not carry, so a jump's URL
 * names filter_preset_id=__none__ when the jump drops the preset. The library stays out,
 * because the server sets All libraries when the remembered library does not hold the place.
 */

import { afterEach, describe, it, expect } from 'vitest';
import {
    buildCrossPagePathNavUrl,
    buildCrossPageTitleUrl,
    locationTableParams,
    mediaTableUrl,
    SHOW_ALL_FILTER_PRESET_ID,
    titlePageUrl,
    titleSlug,
} from 'app/core';

describe('buildCrossPagePathNavUrl()', () => {
    it('names the path and No Preset when the jump drops the preset', () => {
        const url = buildCrossPagePathNavUrl('/movies/Batman (1989)', false);
        const params = new URLSearchParams(url.split('?')[1]);

        expect(url.startsWith('/media?')).toBe(true);
        expect(params.get('path')).toBe('/movies/Batman (1989)');
        expect(params.get('filter_preset_id')).toBe(SHOW_ALL_FILTER_PRESET_ID);
    });

    it('leaves the library to the server, which gives way on one that does not hold the path', () => {
        for (const keep of [true, false]) {
            const params = new URLSearchParams(buildCrossPagePathNavUrl('/movies/Batman (1989)', keep).split('?')[1]);

            expect(params.has('library_ids')).toBe(false);
        }
    });

    it('encodes special characters in the path', () => {
        const params = new URLSearchParams(buildCrossPagePathNavUrl('/tv/Grey\'s Anatomy & Co/S01', false).split('?')[1]);

        expect(params.get('path')).toBe('/tv/Grey\'s Anatomy & Co/S01');
    });

    it('names the path alone when the jump keeps the preset', () => {
        const params = new URLSearchParams(buildCrossPagePathNavUrl('/movies/Batman (1989)', true).split('?')[1]);

        expect(params.get('path')).toBe('/movies/Batman (1989)');
        expect(params.has('filter_preset_id')).toBe(false);
    });

    it('falls back to bare /media when the path is empty', () => {
        expect(buildCrossPagePathNavUrl('', false)).toBe('/media');
    });
});

describe('titleSlug()', () => {
    it('joins lowercase words with hyphens and drops an apostrophe', () => {
        expect(titleSlug('Bob\'s Burgers')).toBe('bobs-burgers');
        expect(titleSlug('  Batman (1989) ')).toBe('batman-1989');
        expect(titleSlug('Amélie')).toBe('amélie');
    });

    it('is empty for a name with no letters or digits', () => {
        expect(titleSlug('')).toBe('');
        expect(titleSlug('!!!')).toBe('');
    });

    it('cuts a long name at a word boundary', () => {
        const slug = titleSlug('word '.repeat(30));

        expect(slug.length).toBeLessThanOrEqual(60);
        expect(slug.endsWith('-')).toBe(false);
        expect(slug.startsWith('word-word')).toBe(true);
    });
});

describe('titlePageUrl()', () => {
    it('names the id, then the readable name, then the query', () => {
        expect(titlePageUrl(42, 'The Wire', {filter_preset_id: '7'})).toBe('/media/title/42/the-wire?filter_preset_id=7');
    });

    it('leaves out an empty name segment and an empty query', () => {
        expect(titlePageUrl(42, '')).toBe('/media/title/42');
    });
});

describe('buildCrossPageTitleUrl()', () => {
    it('names No Preset when opening a title drops the preset', () => {
        const url = buildCrossPageTitleUrl(42, 'The Wire', false);

        expect(url).toBe('/media/title/42/the-wire?filter_preset_id=' + SHOW_ALL_FILTER_PRESET_ID);
    });

    it('names the file an episode selects inside the title', () => {
        const params = new URLSearchParams(buildCrossPageTitleUrl(42, 'The Wire', true, 900).split('?')[1]);

        expect(params.get('select_file')).toBe('900');
        expect(params.has('filter_preset_id')).toBe(false);
    });
});

describe('mediaTableUrl()', () => {
    it('is /media with the controls while a path is the place', () => {
        expect(mediaTableUrl(new URLSearchParams({path: '/tv/A'}), '')).toBe('/media?path=%2Ftv%2FA');
        expect(mediaTableUrl(new URLSearchParams(), '')).toBe('/media');
    });

    it('names the title in place of its folder while a title is the place', () => {
        const params = new URLSearchParams({path: '/tv/The Wire (2002)', title_id: '42', view: 'tree'});

        expect(mediaTableUrl(params, 'The Wire')).toBe('/media/title/42/the-wire?view=tree');
    });
});

describe('locationTableParams()', () => {
    afterEach(() => {
        window.history.replaceState(null, '', '/');
    });

    it('reads the title id out of a title page address', () => {
        window.history.replaceState(null, '', '/media/title/42/the-wire?view=tree');

        const params = locationTableParams();

        expect(params.get('title_id')).toBe('42');
        expect(params.get('view')).toBe('tree');
    });

    it('reads a /media address as its query', () => {
        window.history.replaceState(null, '', '/media?path=%2Ftv');

        expect(locationTableParams().get('path')).toBe('/tv');
        expect(locationTableParams().has('title_id')).toBe(false);
    });
});
