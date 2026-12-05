/**
 * Tests for filename-token-builder.js, the collapsible token builder under the Bulk
 * rename Template editor.
 *
 * Mirrors: web/assets/js/app/filename-token-builder.js
 * They cover what the builder promises the user: the two columns and their samples, the
 * scope switch, the search across categories, the tags, and the exact text each
 * modifier inserts. The rename engine itself is covered by filename-template.test.js.
 */

import {beforeEach, describe, expect, it} from 'vitest';
import {createFilenameTokenBuilder} from 'app/filename-token-builder';
import {columnCategoryHeadingHtml} from 'app/builder-columns';

const scopes = {
    series: {
        label: 'Series',
        categories: [
            {
                key: 'series',
                label: 'Series',
                note: 'Clean drops punctuation.',
                rows: [
                    row({insert: 'Series Title', key: 'seriestitle', sample: "The Series Title's!", modifiers: ['wrap', 'truncate']}),
                    row({insert: 'Series Year', key: 'seriesyear', sample: '2010'}),
                ],
            },
            {
                key: 'season',
                label: 'Season',
                note: '',
                rows: [
                    row({insert: 'season:0', key: 'season', sample: '1', required: true}),
                    row({insert: 'season:00', key: 'season', sample: '01', required: true}),
                ],
            },
            {
                key: 'original',
                label: 'Original',
                note: 'Scene names are not stored, so these are always blank.',
                rows: [row({insert: 'Original Title', key: 'originaltitle', sample: 'X.EVOLVE', unfillable: true, blank: 'not stored by Tabularr'})],
            },
        ],
    },
    movie: {
        label: 'Movie',
        categories: [
            {
                key: 'movie',
                label: 'Movie',
                note: '',
                rows: [
                    row({insert: 'Movie Title', key: 'movietitle', sample: "Movie's Title", modifiers: ['wrap', 'truncate']}),
                    row({insert: 'TmdbId', key: 'tmdbid', sample: '123456', modifiers: ['wrap', 'tmdb']}),
                ],
            },
            {
                key: 'edition',
                label: 'Edition',
                note: '',
                rows: [row({insert: 'Edition Tags', key: 'editiontags', sample: 'IMAX', modifiers: ['wrap', 'truncate', 'edition']})],
            },
            {
                key: 'custom_formats',
                label: 'Custom Formats',
                note: '',
                rows: [row({insert: 'Custom Format:FormatName', key: 'customformat', sample: 'AMZN', modifiers: ['wrap', 'name']})],
            },
        ],
    },
};

const fieldGroups = [
    {key: 'video', label: 'Video', options: [
        {value: 'height', label: 'height', column_key: 'video.height'},
        {value: 'language', label: 'language', column_key: 'video.language'},
    ]},
    {key: 'audio', label: 'Audio', options: [
        {value: 'format', label: 'format', column_key: 'audio.format'},
        {
            value: 'extra',
            label: 'extra',
            column_key: 'audio.extra',
            disabled: true,
            disabled_reason: 'This template includes a JSON document.',
        },
    ]},
    {key: 'mediamanager_file', label: 'Media Manager File', available: true, required_connection: 'Media Manager', options: [
        {value: 'size', label: 'Size', column_key: 'mediamanager_file.size'},
    ]},
    {key: 'mediamanager_volume', label: 'Media Manager Season', available: false, required_connection: 'Sonarr or Lidarr', options: [
        {value: 'number', label: 'Number', column_key: 'mediamanager_volume.number'},
    ]},
    {
        key: 'themoviedb_details', label: 'TMDB Details', available: false, required_connection: 'TMDB',
        unavailable_title: 'Set Details to Keep to Detailed in the settings of a TMDB connection to use this source.',
        options: [{value: 'keywords', label: 'Keywords', column_key: 'themoviedb_details.keywords'}],
    },
];

/**
 * @param {Record<string, unknown>} overrides
 * @returns {Record<string, unknown>}
 */
function row(overrides) {
    return {
        insert: '', key: '', sample: '', required: false, unfillable: false,
        blank: 'blank for this file', modifiers: ['wrap'], ...overrides,
    };
}

/** The harness: a builder over a stubbed template and file context. */
function build(overrides = {}) {
    const host = document.createElement('div');
    document.body.append(host);
    const state = {inserted: [], template: overrides.template || ''};
    const builder = createFilenameTokenBuilder(host, {
        scopes,
        fieldGroups,
        getTemplate: () => state.template,
        getContext: () => ('context' in overrides ? overrides.context : {
            values: {seriestitle: 'The Expanse', seriesyear: '2015', season: 3, 'video.height': '1080'},
            scope: 'series',
            filename: 'The.Expanse.S03E04.mkv',
        }),
        onInsert: (raw) => state.inserted.push(raw),
        tip: 'tip' in overrides ? overrides.tip : null,
    });
    return {host, builder, state};
}

/**
 * @param {HTMLElement} host
 * @param {string} key
 */
function openCategory(host, key) {
    const tab = [...host.querySelectorAll('.br-builder-categories .chip')].find((node) => node.dataset.category === key);
    tab.click();
}

/**
 * @param {HTMLElement} host
 * @param {string} insert
 */
function clickRow(host, insert) {
    const node = [...host.querySelectorAll('.br-builder-row')].find((item) => item.dataset.insert === insert);
    node.click();
    return node;
}

/**
 * @param {HTMLElement} host
 * @param {string} label
 */
function clickRadio(host, label) {
    const node = [...host.querySelectorAll('[data-mod]')].find((item) => item.textContent === label);
    node.click();
}

/**
 * @param {HTMLElement} host
 * @returns {string}
 */
function insertText(host) {
    return host.querySelector('.br-builder-result-insert').textContent;
}

beforeEach(() => {
    document.body.textContent = '';
});

describe('collapsed state', () => {
    it('shows only the category strip until a category is clicked', () => {
        const {host} = build();
        expect(host.querySelector('.br-builder-panel').hidden).toBe(true);
        expect([...host.querySelectorAll('.br-builder-categories .chip')].map((node) => node.textContent))
            .toEqual(['Series', 'Season', 'Original', 'Library Fields']);

        openCategory(host, 'series');
        expect(host.querySelector('.br-builder-panel').hidden).toBe(false);
        expect(host.querySelectorAll('.br-builder-row')).toHaveLength(2);
    });

    it('closes again when the open category is clicked a second time', () => {
        const {host} = build();
        openCategory(host, 'series');
        openCategory(host, 'series');
        expect(host.querySelector('.br-builder-panel').hidden).toBe(true);
    });

    it('closes from close() and stays closed when already closed', () => {
        const {host, builder} = build();
        openCategory(host, 'series');
        builder.close();
        expect(host.querySelector('.br-builder-panel').hidden).toBe(true);
        builder.close();
        expect(host.querySelector('.br-builder-panel').hidden).toBe(true);
    });

    it('opens on the first category from the Insert toggle', () => {
        const {host} = build();
        host.querySelector('.br-builder-toggle').click();
        expect(host.querySelector('.br-builder-categories .chip.is-active').textContent).toBe('Series');
    });
});

describe('token rows', () => {
    it('renders the live value beside each token and heads the column with the file', () => {
        const {host} = build();
        openCategory(host, 'series');
        const samples = [...host.querySelectorAll('.br-builder-sample')].map((node) => node.textContent);
        expect(samples).toEqual(['The Expanse', '2015']);
        expect(host.querySelector('.br-builder-head em').textContent).toBe('The.Expanse.S03E04.mkv');
    });

    it('pads a numbered row through the engine rather than printing the raw value', () => {
        const {host} = build();
        openCategory(host, 'season');
        const samples = [...host.querySelectorAll('.br-builder-sample')].map((node) => node.textContent);
        expect(samples).toEqual(['3', '03']);
    });

    it('says why a sample is blank instead of showing nothing', () => {
        const {host} = build({context: {values: {seriestitle: 'The Expanse'}, scope: 'series', filename: 'a.mkv'}});
        openCategory(host, 'series');
        const blank = host.querySelectorAll('.br-builder-row')[1].querySelector('.br-builder-sample');
        expect(blank.textContent).toBe('blank for this file');
        expect(blank.classList.contains('br-builder-sample--blank')).toBe(true);
    });

    it('falls back to the catalog sample when no file context is loaded', () => {
        const {host} = build({context: null});
        openCategory(host, 'series');
        expect(host.querySelector('.br-builder-sample').textContent).toBe("The Series Title's!");
        expect(host.querySelector('.br-builder-head em').textContent).toBe('example values');
    });

    it('keeps a token this app cannot fill in its category, dimmed and tagged', () => {
        const {host} = build();
        openCategory(host, 'original');
        const node = host.querySelector('.br-builder-row');
        expect(node.classList.contains('br-builder-row--blank')).toBe(true);
        expect(node.querySelector('.br-builder-sample').textContent).toBe('not stored by Tabularr');
        expect([...node.querySelectorAll('.br-builder-tags .badge')].map((tag) => tag.textContent)).toEqual(['Always blank']);
    });

    it('tags a token that skips the file when blank without coloring it', () => {
        const {host} = build();
        openCategory(host, 'season');
        const tags = [...host.querySelectorAll('.br-builder-row')[0].querySelectorAll('.br-builder-tags .badge')];
        expect(tags.map((tag) => tag.textContent)).toEqual(['Skips if blank']);
        expect(tags[0].className).toBe('badge badge--sm');
    });

    it('marks the padded row the template actually uses, not its sibling', () => {
        const {host} = build({template: 'S{season:00}'});
        openCategory(host, 'season');
        const rows = [...host.querySelectorAll('.br-builder-row')];
        expect(rows[0].textContent).not.toContain('In template');
        expect(rows[1].textContent).toContain('In template');
    });

    it('marks a text token the template truncates', () => {
        const {host} = build({template: '{Series Title:30}'});
        openCategory(host, 'series');
        expect(host.querySelectorAll('.br-builder-row')[0].textContent).toContain('In template');
        expect(host.querySelectorAll('.br-builder-row')[1].textContent).not.toContain('In template');
    });
});

describe('scope', () => {
    it('swaps the categories for the other set', () => {
        const {host, builder} = build();
        builder.setScope('movie');
        expect([...host.querySelectorAll('.br-builder-categories .chip')].map((node) => node.textContent))
            .toEqual(['Movie', 'Edition', 'Custom Formats', 'Library Fields']);
        expect(host.querySelector('.br-builder-scope-switch .is-active').dataset.scope).toBe('movie');
    });

    it('switches from the strip', () => {
        const {host, builder} = build();
        [...host.querySelectorAll('.br-builder-scope-switch .segmented-control__item')]
            .find((node) => node.dataset.scope === 'movie').click();
        expect(builder.getScope()).toBe('movie');
    });

    it('opens on the first scope the server lists rather than on a kind it names', () => {
        const host = document.createElement('div');
        document.body.append(host);
        const builder = createFilenameTokenBuilder(host, {
            scopes: {movie: scopes.movie, series: scopes.series},
            fieldGroups,
            getTemplate: () => '',
            getContext: () => null,
            onInsert: () => {},
        });
        expect(builder.getScope()).toBe('movie');
    });
});

describe('library fields', () => {
    it('replaces the field comboboxes with a category and a list of sources', () => {
        const {host} = build();
        openCategory(host, 'library_fields');
        expect([...host.querySelectorAll('.br-builder-source')].map((node) => node.textContent))
            .toEqual(['Video', 'Audio', 'Media Manager File']);
        expect([...host.querySelectorAll('.br-builder-row')].map((node) => node.dataset.insert))
            .toEqual(['video.height', 'video.language']);

        [...host.querySelectorAll('.br-builder-source')].find((node) => node.textContent === 'Audio').click();
        expect([...host.querySelectorAll('.br-builder-row')].map((node) => node.dataset.insert))
            .toEqual(['audio.format', 'audio.extra']);
    });

    it('prints the stored value as the sample', () => {
        const {host} = build();
        openCategory(host, 'library_fields');
        expect(host.querySelector('.br-builder-sample').textContent).toBe('1080');
    });

    it('shows unavailable fields but prevents selecting or inserting them', () => {
        const {host, state} = build();
        openCategory(host, 'library_fields');
        [...host.querySelectorAll('.br-builder-source')].find((node) => node.textContent === 'Audio').click();
        const disabled = [...host.querySelectorAll('.br-builder-row')]
            .find((node) => node.dataset.insert === 'audio.extra');

        expect(disabled.disabled).toBe(true);
        expect(disabled.dataset.tooltip).toBe('This template includes a JSON document.');
        expect(disabled.textContent).toContain('Not available');
        expect(disabled.querySelector('.br-builder-sample').textContent)
            .toBe('This template includes a JSON document.');
        disabled.dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
        expect(state.inserted).toEqual([]);
    });
});

describe('library field sources', () => {
    it('lists the sources as the builders do, under their family, with their icons', () => {
        const {host} = build();
        openCategory(host, 'library_fields');
        const list = host.querySelector('.br-builder-groups');
        expect([...list.children].map((node) => (node.classList.contains('menu-heading') ? '# ' : '') + node.textContent))
            .toEqual(['Video', 'Audio', '# Media Manager', 'Media Manager File']);
        expect(list.querySelector('[data-field-group="video"] .br-builder-source-icon')).not.toBeNull();
        expect(host.querySelector('.br-builder-list').classList.contains('br-builder-list--sources')).toBe(true);
    });

    it('leaves out a source with nothing behind it until the template names it', () => {
        const {host, state, builder} = build();
        openCategory(host, 'library_fields');
        expect(host.querySelector('[data-field-group="themoviedb_details"]')).toBeNull();

        state.template = '{Series Title} {themoviedb_details.keywords}';
        builder.refresh();
        const source = host.querySelector('[data-field-group="themoviedb_details"]');
        expect(source.classList.contains('br-builder-source--unavailable')).toBe(true);
        expect(source.dataset.tooltip).toBe('Set Details to Keep to Detailed in the settings of a TMDB connection to use this source.');
        expect(host.querySelector('[data-field-group="mediamanager_volume"]')).toBeNull();

        source.click();
        const row = host.querySelector('.br-builder-row');
        expect(row.dataset.insert).toBe('themoviedb_details.keywords');
        expect(row.disabled).toBe(true);
        expect(row.querySelector('.br-builder-sample').textContent).toBe(source.dataset.tooltip);
    });

    it('says what brings a grayed media manager source', () => {
        const {host} = build({template: '{mediamanager_volume.number}'});
        openCategory(host, 'library_fields');
        expect(host.querySelector('[data-field-group="mediamanager_volume"]').dataset.tooltip)
            .toBe('Add a Sonarr or Lidarr connection to use this source.');
    });

    it('drops the source list while a search runs across every category', () => {
        const {host} = build();
        openCategory(host, 'library_fields');
        const search = host.querySelector('.br-builder-foot .search-field-input');
        search.value = 'keywords';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        expect(host.querySelector('.br-builder-groups').hidden).toBe(true);
        expect(host.querySelector('.br-builder-list').classList.contains('br-builder-list--sources')).toBe(false);
        expect(host.querySelectorAll('.br-builder-row')).toHaveLength(0);
    });
});

describe('search', () => {
    it('matches across every category in the scope', () => {
        const {host} = build();
        openCategory(host, 'series');
        const search = host.querySelector('.br-builder-foot .search-field-input');
        search.value = 'title';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        const headings = [...host.querySelectorAll('.br-builder-grid > .menu-heading--category')];
        expect(headings.map((node) => node.outerHTML)).toEqual(['Series', 'Original'].map(columnCategoryHeadingHtml));
        expect([...host.querySelectorAll('.br-builder-row')].map((node) => node.dataset.insert))
            .toEqual(['Series Title', 'Original Title']);
    });

    it('says so when nothing matches', () => {
        const {host} = build();
        openCategory(host, 'series');
        const search = host.querySelector('.br-builder-foot .search-field-input');
        search.value = 'nothing here';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        expect(host.querySelectorAll('.br-builder-row')).toHaveLength(0);
        expect(host.querySelectorAll('.menu-heading--category')).toHaveLength(0);
        expect(host.querySelector('.br-builder-grid > .empty-state').textContent).toBe('No token matches this search.');
    });
});

describe('modifiers', () => {
    it('wraps inside the braces so a blank value drops the brackets too', () => {
        const {host} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Title');
        expect(insertText(host)).toBe('{Series Title}');

        clickRadio(host, '[ ]');
        expect(insertText(host)).toBe('{[Series Title]}');
        clickRadio(host, '( )');
        expect(insertText(host)).toBe('{(Series Title)}');
        clickRadio(host, '-');
        expect(insertText(host)).toBe('{-Series Title}');
        clickRadio(host, '.');
        expect(insertText(host)).toBe('{.Series Title}');
        clickRadio(host, '␣-␣');
        expect(insertText(host)).toBe('{ - Series Title}');
    });

    it('appends a truncation the engine implements', () => {
        const {host} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Title');
        clickRadio(host, '30');
        expect(insertText(host)).toBe('{Series Title:30}');
        clickRadio(host, '-30');
        expect(insertText(host)).toBe('{Series Title:-30}');
    });

    it('offers truncation only on a text token', () => {
        const {host} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Year');
        expect([...host.querySelectorAll('.br-builder-opt-head')].map((node) => node.textContent))
            .toEqual(['Selected', 'Wrap']);
    });

    it('defaults Edition Tags to the wrapping form the engine parses', () => {
        const {host, builder} = build();
        builder.setScope('movie');
        openCategory(host, 'edition');
        clickRow(host, 'Edition Tags');
        expect(insertText(host)).toBe('{edition-{Edition Tags}}');
        clickRadio(host, 'none');
        expect(insertText(host)).toBe('{Edition Tags}');
    });

    it('offers the tmdb tag on TmdbId alone, in the form the engine parses', () => {
        const {host, builder} = build();
        builder.setScope('movie');
        openCategory(host, 'movie');
        clickRow(host, 'Movie Title');
        expect([...host.querySelectorAll('[data-mod]')].map((node) => node.textContent)).toContain('none');
        expect([...host.querySelectorAll('[data-mod]')].map((node) => node.textContent)).not.toContain('tmdb-{ }');
        clickRow(host, 'TmdbId');
        clickRadio(host, 'tmdb-{ }');
        expect(insertText(host)).toBe('{tmdb-{TmdbId}}');
    });

    it('takes the format name for a named custom format', () => {
        const {host, builder} = build();
        builder.setScope('movie');
        openCategory(host, 'custom_formats');
        clickRow(host, 'Custom Format:FormatName');
        expect(insertText(host)).toBe('{Custom Format:FormatName}');

        const input = host.querySelector('.br-builder-name');
        input.value = 'AMZN';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(insertText(host)).toBe('{Custom Format:AMZN}');
    });

    it('shows what the insert renders to for the first file', () => {
        const {host} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Title');
        clickRadio(host, '[ ]');
        expect(host.querySelector('.br-builder-result-render').textContent).toBe('[The Expanse]');
    });

    it('says the insert renders blank rather than showing an empty line', () => {
        const {host} = build({context: {values: {}, scope: 'series', filename: 'a.mkv'}});
        openCategory(host, 'series');
        clickRow(host, 'Series Title');
        const render = host.querySelector('.br-builder-result-render');
        expect(render.textContent).toBe('blank for this file');
        expect(render.classList.contains('br-builder-result-render--blank')).toBe(true);
    });
});

describe('inserting', () => {
    it('inserts the built text from the button', () => {
        const {host, state} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Title');
        clickRadio(host, '[ ]');
        host.querySelector('.br-builder-insert').click();
        expect(state.inserted).toEqual(['{[Series Title]}']);
    });

    it('inserts a token on a double click', () => {
        const {host, state} = build();
        openCategory(host, 'series');
        clickRow(host, 'Series Year');
        // The click repainted the grid, so the node the browser would hit is a new one.
        [...host.querySelectorAll('.br-builder-row')]
            .find((item) => item.dataset.insert === 'Series Year')
            .dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
        expect(state.inserted).toEqual(['{Series Year}']);
    });
});

describe('the token builder tip', () => {
    it('draws the tip with the X that hides it while the tip shows', () => {
        const {host} = build({tip: {id: 'bulk-rename.tokens', key: 'help.bulk-rename.tokens'}});
        const hint = host.querySelector('.br-builder-hint');

        expect(hint?.textContent).toContain('Click a token to set its options. Double-click inserts it.');
        expect(hint?.getAttribute('data-help-tip')).toBe('bulk-rename.tokens');
        expect(hint?.querySelector('[data-action="tip.hide"]')?.getAttribute('data-notice-key')).toBe('help.bulk-rename.tokens');
    });

    it('leaves the tip out once it was hidden, which the dialog says by naming no tip', () => {
        const {host} = build({tip: null});

        expect(host.querySelector('.br-builder-hint')).toBeNull();
    });
});
