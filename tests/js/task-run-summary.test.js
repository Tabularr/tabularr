/**
 * Tests for task-run-summary.js: the line under Run Task's options that says what will run.
 *
 * Mirrors: web/assets/js/app/task-run-summary.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {optionValueText, runSummaryHtml} from 'app/task-run-summary';
import {clearValueCatalogCache, prefetchValueCatalogs} from 'app/value-catalogs';

const def = {
    key: '47b73511',
    label: 'Cover <Subtitles>',
    default_options: {
        opacity: 100, margin: 6, color: '#111111', fix: true, languages: ['en'], delay: 200,
        skip_processed: false, check_file_use: false, include_extensions: [], required_title_tag_mode: 'any',
        ask_connections_to_rescan: false, update_version_tag: false,
    },
    options_schema: [
        {key: 'opacity', type: 'number', label: 'Box Opacity', unit: '%'},
        {key: 'margin', type: 'number', label: 'Bottom Margin', unit: '% of height'},
        {key: 'color', type: 'text', label: 'Box Color'},
        {key: 'fix', type: 'checkbox', label: 'Fix Subtitles First'},
        {key: 'languages', type: 'tag-input', label: 'Languages'},
        {key: 'delay', type: 'number', label: 'Box Lead Time', unit: 'ms'},
        {key: 'dry_run', type: 'checkbox', label: 'Dry Run', group: 'master', section: 'mode'},
        {key: 'skip_processed', type: 'checkbox', label: 'Skip Processed Files', group: 'master', section: 'selection'},
        {key: 'check_file_use', type: 'checkbox', label: 'Skip Files in Use', group: 'master', section: 'selection'},
        {key: 'include_extensions', type: 'tag-input', label: 'Required Extensions', group: 'master', section: 'filters'},
        {key: 'required_title_tag_mode', type: 'select', label: 'Matching', options: ['any', 'all'], group: 'master', section: 'filters', depends_on: 'include_extensions'},
        {key: 'ask_connections_to_rescan', type: 'checkbox', label: 'Ask Connections to Rescan', group: 'master', section: 'side_effects'},
        {key: 'update_version_tag', type: 'checkbox', label: 'Update Filename Version Tag', group: 'master', section: 'side_effects'},
    ],
};

/** The line as text. @param {Record<string, unknown>} [changes] @param {Record<string, unknown>} [run] */
function line(changes = {}, run = {}) {
    const host = document.createElement('div');
    host.innerHTML = runSummaryHtml(def, {target: '214 files in 2 folders', values: {...def.default_options, dry_run: false, ...changes}, dry: false, ...run});
    expect(host.querySelector('subtitles')).toBeNull();
    return host.textContent;
}

describe('the summary line', () => {
    it('names the task and its files, and says when nothing is changed', () => {
        expect(line()).toBe('Cover <Subtitles> on 214 files in 2 folders. Every task option is at its default.');
        expect(line({}, {target: ''})).toBe('Cover <Subtitles>. Every task option is at its default.');
    });

    it('names the changed task options with their values', () => {
        expect(line({opacity: 85, margin: 4})).toBe('Cover <Subtitles> on 214 files in 2 folders. Box Opacity 85%, Bottom Margin 4% of height.');
    });

    it('spells out three changed options and counts the rest', () => {
        expect(line({opacity: 85, margin: 4, color: '', fix: false, delay: 0}))
            .toContain('Box Opacity 85%, Bottom Margin 4% of height, Box Color blank, and 2 more.');
    });

    it('says what the run skips, how many filters narrow it, and what follows it', () => {
        expect(line({check_file_use: true, include_extensions: ['mkv'], update_version_tag: true})).toBe('Cover <Subtitles> on 214 files in 2 folders. '
            + 'Every task option is at its default. 1 filter narrows the files. Skips files in use. After the run: Update Filename Version Tag.');
        expect(line({skip_processed: true, check_file_use: true, ask_connections_to_rescan: true, update_version_tag: true}))
            .toContain('Skips processed files and files in use. After the run: Ask Connections to Rescan and Update Filename Version Tag.');
    });

    it('says a dry run changes no file and promises nothing after it', () => {
        expect(line({update_version_tag: true}, {dry: true})).toBe('A dry run of Cover <Subtitles> on 214 files in 2 folders, which changes no file. '
            + 'Every task option is at its default.');
    });

    it('says nothing about task options of a task that has none, and counts no option the form lacks', () => {
        const own = {...def, options_schema: def.options_schema.filter((f) => f.group === 'master')};
        expect(runSummaryHtml(own, {target: '1 file', values: {check_file_use: true}, dry: false}))
            .toBe('<strong>Cover &lt;Subtitles&gt;</strong> on 1 file. Skips files in use.');
    });
});

describe('an option value in the line', () => {
    it.each([
        [{type: 'checkbox'}, true, 'on'],
        [{type: 'checkbox'}, false, 'off'],
        [{type: 'number', unit: 'ms'}, 120, '120 ms'],
        [{type: 'number', unit: 'seconds'}, 1, '1 second'],
        [{type: 'number', unit: 'seconds'}, 2, '2 seconds'],
        [{type: 'number'}, 0, '0'],
        [{type: 'number', unit: 'seconds', zero_label: 'No Limit'}, 0, 'No Limit'],
        [{type: 'number', unit: 'seconds', zero_label: 'No Limit'}, 90, '90 seconds'],
        [{type: 'number', unit: 'ms'}, null, 'blank'],
        [{type: 'select', options: [{value: 'a', label: 'Automatic'}]}, 'a', 'Automatic'],
        [{type: 'select', options: ['safe', 'fast']}, 'fast', 'fast'],
        [{type: 'tag-input'}, [], 'none'],
        [{type: 'tag-input'}, ['en', 'ja'], 'en, ja'],
        [{type: 'ordered-list'}, ['en', 'ja', 'de', 'fr', 'it'], 'en, ja, de, and 2 more'],
        [{type: 'text'}, ' ', 'blank'],
        [{type: 'text'}, 'x'.repeat(50), 'x'.repeat(39) + '…'],
    ])('%j as %j reads %j', (field, value, text) => {
        expect(optionValueText(field, value)).toBe(text);
    });
});

describe('the summary line of an option of row ids', () => {
    const one = {key: 'library_id', type: 'number', reference: 'library', label: 'Library'};
    const list = {key: 'connection_ids', type: 'tag-input', suggest: 'connection', label: 'Connections'};

    beforeEach(async () => {
        vi.stubGlobal('fetch', vi.fn(async () => ({ok: true, json: async () => ({catalogs: {
            library: {entries: [{value: '4', label: 'Movies'}], library: null, hideValues: true, gone: 'Removed Library'},
            connection: {entries: [{value: '1', label: 'Sonarr'}, {value: '2', label: 'Radarr', offered: false}], library: null, hideValues: true, gone: 'Removed Connection'},
        }})})));
        await prefetchValueCatalogs(['library', 'connection']);
    });

    afterEach(() => {
        clearValueCatalogCache();
        vi.unstubAllGlobals();
    });

    it('shows no id while the names load, because an id can be the name of another row', () => {
        clearValueCatalogCache();
        expect(optionValueText(one, 4)).toBe('…');
        expect(optionValueText(list, ['1'])).toBe('…');
    });

    it('names each row', () => {
        expect(optionValueText(one, 4)).toBe('Movies');
        expect(optionValueText(one, 9)).toBe('Removed Library');
        expect(optionValueText(one, 0)).toBe('none');
        expect(optionValueText(list, ['1', '2', '3'])).toBe('Sonarr, Radarr, Removed Connection');
        expect(optionValueText({key: 'limit', type: 'number'}, 4)).toBe('4');
    });
});
