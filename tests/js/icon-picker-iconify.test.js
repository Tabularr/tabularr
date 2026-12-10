import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {
    ICONIFY_FEW_ICONS, ICONIFY_PREFIX_LABELS, ICONIFY_PREFIX_MAP, ICONIFY_PREFIXES, ICONIFY_SYNONYM_SEARCHES,
    iconifyPreviewIsUnavailable, iconifySpec, iconifySvgUrl, searchIconify, searchIconifyWithSynonyms,
} from 'app/icon-picker-iconify';

const PREFIXES = [
    ['fa-solid-', 'fa-solid', 'Font Awesome Icons'], ['simple-icons-', 'simple-icons', 'Simple Icons'],
    ['solar-', 'solar', 'Solar Icons'], ['tabler-', 'tabler', 'Tabler Icons'],
    ['phosphor-', 'phosphor', 'Phosphor Icons'], ['mdi-', 'mdi', 'Material Design Icons'],
    ['fa-', 'fa-solid', 'Font Awesome Icons'], ['md-', 'mdi', 'Material Design Icons'],
    ['si-', 'simple-icons', 'Simple Icons'], ['so-', 'solar', 'Solar Icons'],
    ['ti-', 'tabler', 'Tabler Icons'], ['ph-', 'phosphor', 'Phosphor Icons'],
];

/** Returns a catalog response without contacting the proxy. */
function searchResponse(data, catalog = 'reachable') {
    return {ok: true, headers: new Headers({'X-Icon-Catalog': catalog}), json: async () => data};
}

beforeEach(() => {
    vi.stubGlobal('fetch', vi.fn());
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('Iconify prefixes and URLs', () => {
    it('exports the supported prefixes and their display labels', () => {
        expect(ICONIFY_PREFIXES).toEqual(PREFIXES.map(([prefix]) => prefix));
        expect(ICONIFY_PREFIX_MAP).toEqual(Object.fromEntries(PREFIXES.map(([prefix, collection]) => [prefix, collection])));
        expect(ICONIFY_PREFIX_LABELS).toEqual(Object.fromEntries(PREFIXES.map(([prefix, , label]) => [prefix, label])));
        expect(Object.isFrozen(ICONIFY_PREFIX_MAP)).toBe(true);
        expect(Object.isFrozen(ICONIFY_PREFIX_LABELS)).toBe(true);
        expect(Object.isFrozen(ICONIFY_PREFIXES)).toBe(true);
    });

    it.each([
        ['fa-solid', 'fa-solid-'], ['simple-icons', 'simple-icons-'], ['solar', 'solar-'],
        ['tabler', 'tabler-'], ['phosphor', 'phosphor-'], ['mdi', 'mdi-'], ['unknown', ''],
    ])('translates the %s collection into an application spec', (collection, prefix) => {
        expect(iconifySpec(collection, 'arrow-left')).toBe(prefix + 'arrow-left');
    });

    it('encodes both SVG path components', () => {
        expect(iconifySvgUrl('solar/other', 'arrow left?#')).toBe('/ui/icons/iconify/solar%2Fother/arrow%20left%3F%23');
    });
});

describe('searchIconify()', () => {
    it('trims and encodes a GET query with no body and sends the page token', async () => {
        const signal = new AbortController().signal;
        fetch.mockResolvedValue(searchResponse({icons: ['solar:rocket']}));
        expect(await searchIconify('  rocket & moon  ', signal)).toEqual({
            icons: [{prefix: 'solar', name: 'rocket'}], hasMore: false, prefixOnly: '', unreachable: false,
        });
        expect(fetch.mock.calls).toEqual([['/ui/icons/search?query=rocket%20%26%20moon', {signal, headers: {'X-CSRF-Token': 'test-csrf'}}]]);
    });

    it.each(PREFIXES)('narrows %s searches to %s', async (prefix, collection) => {
        fetch.mockResolvedValue(searchResponse({icons: []}));
        await searchIconify(` ${prefix} rocket `);
        expect(fetch.mock.calls).toEqual([[`/ui/icons/search?query=rocket&prefix=${collection}`, {signal: undefined, headers: {'X-CSRF-Token': 'test-csrf'}}]]);
    });

    it.each(['', '   ', 'solar-', 'fa-solid-  '])('avoids a request for an empty search: %s', async (query) => {
        expect(await searchIconify(query)).toEqual({
            icons: [], hasMore: false, prefixOnly: query.trim(), unreachable: false,
        });
        expect(fetch).not.toHaveBeenCalled();
    });

    it('filters malformed and unsupported results', async () => {
        fetch.mockResolvedValue(searchResponse({icons: [
            'solar:rocket', 'mdi:movie', 'other:rocket', ':missing-prefix', 'solar:', 'no-colon', null, 42,
        ]}));
        expect((await searchIconify('rocket')).icons).toEqual([
            {prefix: 'solar', name: 'rocket'}, {prefix: 'mdi', name: 'movie'},
        ]);
    });

    it.each([null, {}, {icons: 'solar:rocket'}])('treats missing result arrays as empty', async (data) => {
        fetch.mockResolvedValue(searchResponse(data));
        expect(await searchIconify('rocket')).toEqual({icons: [], hasMore: false, prefixOnly: '', unreachable: false});
    });

    it('reports truncation from the raw count without sending the limit', async () => {
        fetch.mockResolvedValue(searchResponse({icons: ['solar:rocket', 'other:rocket']}));
        expect((await searchIconify('rocket', undefined, 2)).hasMore).toBe(true);
        expect((await searchIconify('rocket', undefined, 3)).hasMore).toBe(false);
        expect(fetch.mock.calls.every(([url]) => url === '/ui/icons/search?query=rocket')).toBe(true);
    });

    it('uses 256 as the default truncation threshold', async () => {
        fetch.mockResolvedValue(searchResponse({icons: Array(256).fill('solar:rocket')}));
        expect((await searchIconify('rocket')).hasMore).toBe(true);
    });

    it.each([{icons: []}, {icons: ['solar:rocket']}])('reports an unreachable catalog even when cached results exist', async ({icons}) => {
        fetch.mockResolvedValue(searchResponse({icons}, 'unreachable'));
        const found = await searchIconify('rocket');
        expect(found.unreachable).toBe(true);
        expect(found.icons).toHaveLength(icons.length);
    });

    it('rejects an unsuccessful HTTP response before parsing its body', async () => {
        const json = vi.fn();
        fetch.mockResolvedValue({ok: false, status: 503, json});
        await expect(searchIconify('rocket')).rejects.toThrow('Icon search returned 503');
        expect(json).not.toHaveBeenCalled();
    });

    it('propagates network and JSON errors to the caller', async () => {
        fetch.mockRejectedValueOnce(new Error('Offline'));
        await expect(searchIconify('rocket')).rejects.toThrow('Offline');
        fetch.mockResolvedValue({ok: true, headers: new Headers(), json: async () => { throw new SyntaxError('Invalid JSON'); }});
        await expect(searchIconify('rocket')).rejects.toThrow('Invalid JSON');
    });
});

describe('iconifyPreviewIsUnavailable()', () => {
    it.each(['<svg></svg>', '<?xml version="1.0"?><SVG viewBox="0 0 1 1"></SVG>'])('accepts a successful SVG body: %s', async (body) => {
        const signal = new AbortController().signal;
        fetch.mockResolvedValue({ok: true, headers: new Headers({'X-Icon-Catalog': 'unreachable'}), text: async () => body});
        expect(await iconifyPreviewIsUnavailable('/ui/icons/iconify/solar/rocket', signal)).toBe(false);
        expect(fetch.mock.calls).toEqual([['/ui/icons/iconify/solar/rocket', {signal}]]);
    });

    it.each(['', 'No such icon.', '<svgish>'])('rejects a successful response without an SVG: %s', async (body) => {
        fetch.mockResolvedValue({ok: true, text: async () => body});
        expect(await iconifyPreviewIsUnavailable('/preview')).toBe(true);
    });

    it('rejects an HTTP failure without reading the body', async () => {
        const text = vi.fn().mockResolvedValue('<svg></svg>');
        fetch.mockResolvedValue({ok: false, text});
        expect(await iconifyPreviewIsUnavailable('/preview')).toBe(true);
        expect(text).not.toHaveBeenCalled();
    });

    it('reports network and body read errors as unavailable previews', async () => {
        fetch.mockRejectedValueOnce(new Error('Offline'));
        expect(await iconifyPreviewIsUnavailable('/preview')).toBe(true);
        fetch.mockResolvedValue({ok: true, text: async () => { throw new Error('Read failed'); }});
        expect(await iconifyPreviewIsUnavailable('/preview')).toBe(true);
    });

    it('does not report an aborted request as a failed preview', async () => {
        fetch.mockRejectedValue(new DOMException('Canceled', 'AbortError'));
        expect(await iconifyPreviewIsUnavailable('/preview')).toBe(false);
    });
});

describe('Iconify search with synonyms', () => {
    /** Answers each search with the icons the table gives its query. */
    function answerBy(table, catalog = 'reachable') {
        fetch.mockImplementation(async (url) => {
            const query = new URL(String(url), 'http://localhost').searchParams.get('query');
            return searchResponse({icons: table[query] ?? []}, catalog);
        });
    }

    /** @returns {string[]} the queries the catalog was asked, in order */
    function asked() {
        return fetch.mock.calls.map(([url]) => new URL(String(url), 'http://localhost').searchParams.get('query'));
    }

    it('asks for the closest synonyms one after another when the word finds few icons', async () => {
        answerBy({block: ['mdi:block-helper'], cube: ['mdi:cube', 'mdi:block-helper'], square: ['tabler:square']});
        const found = await searchIconifyWithSynonyms('block');
        expect(asked()).toEqual(['block', 'cube', 'square', 'ban', 'stop']);
        expect(asked()).toHaveLength(1 + ICONIFY_SYNONYM_SEARCHES);
        expect(found.icons.map((icon) => icon.prefix + ':' + icon.name))
            .toEqual(['mdi:block-helper', 'mdi:cube', 'tabler:square']);
        expect(found.synonyms).toEqual(['cube', 'square']);
    });

    it('asks for no synonym when the word finds enough icons', async () => {
        answerBy({block: Array.from({length: ICONIFY_FEW_ICONS}, (_, index) => 'mdi:block-' + index)});
        const found = await searchIconifyWithSynonyms('block');
        expect(asked()).toEqual(['block']);
        expect(found.synonyms).toEqual([]);
    });

    it('keeps the collection prefix on every synonym search', async () => {
        answerBy({});
        await searchIconifyWithSynonyms('mdi-film');
        expect(fetch.mock.calls.every(([url]) => String(url).endsWith('&prefix=mdi'))).toBe(true);
        expect(asked()).toEqual(['film', 'movie', 'video', 'clapperboard', 'cinema']);
    });

    it("keeps the word's own icons and the synonyms found so far when a later synonym search fails", async () => {
        fetch.mockImplementation(async (url) => {
            const query = new URL(String(url), 'http://localhost').searchParams.get('query');
            if (query === 'square') {
                return {ok: false, status: 500, headers: new Headers(), json: async () => ({})};
            }
            return searchResponse({icons: {block: ['mdi:block-helper'], cube: ['mdi:cube']}[query] ?? []});
        });
        const found = await searchIconifyWithSynonyms('block');
        expect(found.icons.map((icon) => icon.prefix + ':' + icon.name)).toEqual(['mdi:block-helper', 'mdi:cube']);
        expect(found.synonyms).toEqual(['cube']);
        expect(asked()).toEqual(['block', 'cube', 'square']);
    });

    it('stops at an aborted search rather than keeping what was found', async () => {
        const controller = new AbortController();
        fetch.mockImplementation(async (url) => {
            const query = new URL(String(url), 'http://localhost').searchParams.get('query');
            if (query === 'cube') {
                controller.abort();
                throw new DOMException('The operation was aborted.', 'AbortError');
            }
            return searchResponse({icons: ['mdi:block-helper']});
        });
        await expect(searchIconifyWithSynonyms('block', controller.signal)).rejects.toMatchObject({name: 'AbortError'});
    });

    it('asks for no synonym for two words, a word with none, or an unreachable catalog', async () => {
        answerBy({});
        await searchIconifyWithSynonyms('red block');
        await searchIconifyWithSynonyms('zzzz');
        expect(asked()).toEqual(['red block', 'zzzz']);

        fetch.mockReset();
        answerBy({}, 'unreachable');
        const found = await searchIconifyWithSynonyms('block');
        expect(asked()).toEqual(['block']);
        expect(found.unreachable).toBe(true);
    });
});
