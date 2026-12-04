import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

// vi.mock is hoisted, so these replace the real modules before temp-filter imports them.
// control-registry freezes its descriptor list at module load from window.mediaUiBootstrap,
// and filters pulls in most of the Media Table graph. Neither is what we're testing here.
vi.mock('app/filters', () => ({
    beginJump: vi.fn(),
    clearTaskResultsFilter: vi.fn(),
    submitFilters: vi.fn(),
}));

vi.mock('app/presets', () => ({
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
}));

vi.mock('app/control-registry', () => {
    const descriptors = {
        temp_filters: {key: 'temp_filters', domId: 'filter-temp-filters', multiValue: false, default: ''},
        filter_preset: {key: 'filter_preset', domId: 'filter-preset-id', multiValue: false, default: '__none__'},
        library: {key: 'library', domId: 'filter-library-ids', multiValue: true, default: '__all__'},
    };

    return {
        getDescriptor: (key) => descriptors[key],
        readControlValue: (d) => document.getElementById(d.domId)?.value ?? '',
        writeControlValue: (d, value) => {
            const el = document.getElementById(d.domId);
            if (!el) {
                return;
            }
            // Mirror the real registry: "All Libraries" is stored as an EMPTY input,
            // not as the literal sentinel. A stub that wrote "__all__" through would
            // let a caller that never clears the library scope pass this suite.
            el.value = (d.key === 'library' && value === '__all__') ? '' : value;
        },
    };
});

import {
    applySearchHintFilter,
    applyTempFilterFromUrl,
    clearTempFilter,
    describeTempFilterRule,
    getTempFilterRules,
    initTempFilter,
    setTempFilterRules,
} from 'app/temp-filter';
import {beginJump, clearTaskResultsFilter, submitFilters} from 'app/filters';
import {renderFilterPresetSelect, renderLibraryPresetSelect} from 'app/presets';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

function buildDom() {
    document.body.innerHTML = `
        <input type="hidden" id="filter-temp-filters" value="">
        <input type="hidden" id="filter-preset-id" value="__none__">
        <input type="hidden" id="preset-id" value="__none__">
        <input type="hidden" id="filter-library-ids" value="">
        <input type="hidden" id="filter-path" value="">
        <input type="text" id="path-nav-input" value="">
        <input type="hidden" id="filter-q" value="">
        <input type="search" id="top-search" value="">
        <a id="chip-link" data-temp-filter
           href="/media?filter_preset_id=__none__&temp_filters=${encodeURIComponent(JSON.stringify([AV1_RULE]))}">AV1</a>
    `;
}

/** Put the browser inside a folder with a text search running. */
function scopeToFolderAndSearch() {
    document.getElementById('filter-path').value = '/media/Music/Chick Corea/Friends (1991)';
    document.getElementById('path-nav-input').value = '/media/Music/Chick Corea/Friends (1991)';
    document.getElementById('filter-q').value = 'friends';
    document.getElementById('top-search').value = 'friends';
}

/** @returns {HTMLInputElement} */
const input = () => document.getElementById('filter-temp-filters');

describe('temp-filter', () => {
    beforeEach(() => {
        buildDom();
        appState.conditionLabels = [
            {
                group: 'video',
                label: 'Video',
                multi_track: true,
                fields: [{key: 'video.format', field: 'format', label: 'Format'}],
            },
            {
                group: 'audio',
                label: 'Audio',
                multi_track: true,
                fields: [{key: 'audio.language_normalized', field: 'language_normalized', label: 'Language Normalized'}],
            },
            {
                group: 'file',
                label: 'File',
                fields: [{key: 'file.filename', field: 'filename', label: 'Filename'}],
            },
        ];
        appState.currentFilterPresetId = '__none__';
        window.mediaUiBootstrap = {currentFilterPresetId: '__none__'};
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        delete window.mediaUiBootstrap;
    });

    // get / set round-trip

    describe('getTempFilterRules()', () => {
        it('returns an empty list when there is no temporary filter', () => {
            expect(getTempFilterRules()).toEqual([]);
        });

        it('reads the rules back out of the hidden input', () => {
            input().value = JSON.stringify([AV1_RULE]);

            expect(getTempFilterRules()).toEqual([AV1_RULE]);
        });

        it('returns an empty list for malformed JSON rather than throwing', () => {
            // A hand-edited URL must never break the toolbar.
            input().value = '[{"source":';

            expect(getTempFilterRules()).toEqual([]);
        });

        it('returns an empty list when the JSON is not an array', () => {
            input().value = '{"source":"video"}';

            expect(getTempFilterRules()).toEqual([]);
        });
    });

    describe('setTempFilterRules()', () => {
        it('writes the rules and re-fetches the table', () => {
            setTempFilterRules([AV1_RULE]);

            expect(JSON.parse(input().value)).toEqual([AV1_RULE]);
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('replaces rather than appends', () => {
            setTempFilterRules([AV1_RULE]);
            const second = {source: 'audio', field: 'language_normalized', operator: 'eq', values: ['en']};
            setTempFilterRules([second]);

            expect(JSON.parse(input().value)).toEqual([second]);
        });

        it('writes an empty string (not "[]") when cleared, so the param is elided', () => {
            // collectRequestParams skips a control whose value === "". "[]" would be sent.
            setTempFilterRules([AV1_RULE]);
            setTempFilterRules([]);

            expect(input().value).toBe('');
        });

        it('can update the DOM without re-fetching', () => {
            setTempFilterRules([AV1_RULE], {silent: true});

            expect(input().value).not.toBe('');
            expect(submitFilters).not.toHaveBeenCalled();
        });
    });

    describe('clearTempFilter()', () => {
        it('empties the input and re-fetches', () => {
            setTempFilterRules([AV1_RULE]);
            vi.clearAllMocks();

            clearTempFilter();

            expect(input().value).toBe('');
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });
    });

    // Label rendering

    describe('describeTempFilterRule()', () => {
        it('splits group/field into the key and the value into the accent slot', () => {
            // The value slot is what the chip colors, so it holds only the thing the user
            // recognizes. Never the field name or the operator.
            expect(describeTempFilterRule(AV1_RULE)).toEqual({key: 'Video · Format: ', value: 'AV1'});
        });

        it('drops "=" to a plain colon so the chip reads as prose, not builder syntax', () => {
            expect(describeTempFilterRule(AV1_RULE).key).toBe('Video · Format: ');
        });

        it('keeps a non-equality operator in the key', () => {
            expect(describeTempFilterRule({source: 'video', field: 'format', operator: 'neq', values: ['AV1']}))
                .toEqual({key: 'Video · Format ≠ ', value: 'AV1'});
        });

        it('renders a no-value operator as the value, so it is still the colored part', () => {
            expect(describeTempFilterRule({source: 'audio', field: 'language_normalized', operator: 'is_null', values: []}))
                .toEqual({key: 'Audio · Language Normalized ', value: 'is empty'});
        });

        it('names the rule track between the source and the field', () => {
            expect(describeTempFilterRule({...AV1_RULE, track: 2}).key).toBe('Video · Track 2 · Format: ');
            expect(describeTempFilterRule({...AV1_RULE, track: 'last'}).key).toBe('Video · Last track · Format: ');
            expect(describeTempFilterRule({...AV1_RULE, track: 'same'}).key).toBe('Video · Same track · Format: ');
        });

        it('leaves out a track on a source without tracks, as the server does', () => {
            expect(describeTempFilterRule({source: 'file', field: 'filename', operator: 'eq', values: ['x'], track: 2}).key)
                .toBe('File · Filename: ');
        });

        it('joins multiple values', () => {
            expect(describeTempFilterRule({source: 'video', field: 'format', operator: 'eq', values: ['AV1', 'HEVC']}))
                .toEqual({key: 'Video · Format: ', value: 'AV1, HEVC'});
        });

        it("labels a recorded value from the run in view, its Result states in the run's words", () => {
            appState.conditionLabels.push({group: 'task_result', label: 'Task run values', multi_track: false, fields: []});
            const group = {group: 'task_result', label: 'Task run values', fields: [
                {field: 'match', label: 'Result', value_labels: {match: 'Abnormal', related: 'Season peer'}},
                {field: 'deviation_pct', label: 'Size Deviation %'},
            ]};
            document.body.insertAdjacentHTML('beforeend', `<aside data-task-result-fields='${JSON.stringify(group)}'></aside>`);

            expect(describeTempFilterRule({source: 'task_result', field: 'match', operator: 'eq', values: ['match', 'related']}))
                .toEqual({key: 'Task run values · Result: ', value: 'Abnormal, Season peer'});
            expect(describeTempFilterRule({source: 'task_result', field: 'deviation_pct', operator: 'gt', values: ['50']}))
                .toEqual({key: 'Task run values · Size Deviation % > ', value: '50'});
        });

        it("names a recorded value's group outside a results view, where the run supplies no labels", () => {
            appState.conditionLabels.push({group: 'task_result', label: 'Task run values', multi_track: false, fields: []});

            expect(describeTempFilterRule({source: 'task_result', field: 'deviation_pct', operator: 'gt', values: ['50']}))
                .toEqual({key: 'Task run values · deviation_pct > ', value: '50'});
        });

        it('names each id of a field of ids, and says when its row is gone', () => {
            appState.conditionLabels.push({group: 'ids', label: 'Ids', multi_track: false, fields: [
                {field: 'library_id', label: 'Library', lookup_type: 'libraries', gone_label: 'Removed Library'},
                {field: 'title_tags', label: 'Tags', lookup_type: 'title_tags', gone_label: 'Removed Tag'},
            ]});
            appState.filterLookupData = {
                libraries: [{id: 1, name: 'Movies'}, {id: 2, name: '3'}],
                title_tags: [{id: 'kids', name: 'For Kids'}],
                archived_title_tags: [{id: 'old', name: 'Old Tag'}],
            };
            const chip = (field, operator, values) => describeTempFilterRule({source: 'ids', field, operator, values});

            expect(chip('library_id', 'eq', ['1', '2'])).toEqual({key: 'Ids · Library: ', value: 'Movies, 3'});
            expect(chip('library_id', 'neq', ['9'])).toEqual({key: 'Ids · Library ≠ ', value: 'Removed Library'});
            expect(chip('library_id', 'eq', ['Kept name']).value).toBe('Kept name');
            expect(chip('title_tags', 'has_any', ['kids', 'old', 'gone']))
                .toEqual({key: 'Ids · Tags has any of ', value: 'For Kids, Old Tag, Removed Tag'});

            appState.filterLookupData = {};
            expect(chip('library_id', 'eq', ['1']).value).toBe('1');
        });

        it('falls back to the raw field name when the catalog has no entry', () => {
            expect(describeTempFilterRule({source: 'nope', field: 'mystery', operator: 'eq', values: ['x']}))
                .toEqual({key: 'mystery: ', value: 'x'});
        });

        it('returns an empty value for a rule with no source/field', () => {
            // tempFilterChips() drops these. An unreadable rule must not render a blank chip.
            expect(describeTempFilterRule({operator: 'eq', values: ['x']}).value).toBe('');
        });

        it('falls back to the raw operator for prototype-key operators from a hand-edited URL', () => {
            // Regression: the glyph lookup used to be a bare OPERATOR_GLYPHS[operator],
            // so operator "constructor" read Object.prototype.constructor and the chip
            // key stringified "function Object() { [native code] }".
            const desc = describeTempFilterRule({
                source: 'video', field: 'format', operator: 'constructor', values: ['AV1'],
            });
            expect(desc.key).toBe('Video · Format constructor ');
            expect(desc.key).not.toContain('function');
        });
    });

    // Search-dropdown hits

    describe('applySearchHintFilter()', () => {
        const ARTIST_RULE = {source: 'title', field: 'artist', operator: 'eq', values: ['Eric Clapton & Friends']};

        it('jumps to every library before the hint, so it is not ANDed with where the user was', () => {
            // The reported bug: search "friends" inside an album folder, pick the artist
            // hit, and the artist rule intersected the folder. "Showing 0 file(s)" with
            // both a path chip and a filter chip lit. beginJump() owns what goes, and
            // filters.test.js pins that set.
            scopeToFolderAndSearch();

            applySearchHintFilter([ARTIST_RULE], {allLibraries: true});

            expect(beginJump).toHaveBeenCalledExactlyOnceWith('all_libraries');
            expect(vi.mocked(beginJump).mock.invocationCallOrder[0])
                .toBeLessThan(vi.mocked(submitFilters).mock.invocationCallOrder[0]);
            // The pick replaces the typed text that found it.
            expect(document.getElementById('top-search').value).toBe('');
            expect(JSON.parse(input().value)).toEqual([ARTIST_RULE]);
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('keeps the folder, preset and library with Search Only Current Library and Folder on', () => {
            scopeToFolderAndSearch();
            document.getElementById('filter-preset-id').value = '7';
            document.getElementById('preset-id').value = '7';
            document.getElementById('filter-library-ids').value = '12';

            applySearchHintFilter([ARTIST_RULE], {allLibraries: false});

            expect(beginJump).not.toHaveBeenCalled();
            expect(JSON.parse(input().value)).toEqual([ARTIST_RULE]);
            expect(document.getElementById('filter-path').value).not.toBe('');
            expect(document.getElementById('preset-id').value).toBe('7');
            expect(document.getElementById('filter-library-ids').value).toBe('12');
            // The pick replaces the typed text that found it.
            expect(document.getElementById('top-search').value).toBe('');
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('does nothing for an empty rule list rather than clearing the view', () => {
            scopeToFolderAndSearch();

            applySearchHintFilter([], {allLibraries: true});

            expect(document.getElementById('filter-path').value).not.toBe('');
            expect(submitFilters).not.toHaveBeenCalled();
        });
    });

    // [data-temp-filter] links

    describe('data-temp-filter links', () => {
        beforeEach(() => {
            initTempFilter();
        });

        it('applies the filter from the link href and prevents navigation', () => {
            const link = document.getElementById('chip-link');
            const event = new MouseEvent('click', {bubbles: true, cancelable: true});

            link.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(true);
            expect(JSON.parse(input().value)).toEqual([AV1_RULE]);
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('applies the link filter_preset_id to every home of the preset value', () => {
            // The four must agree or the reset is undone: submitFilters() copies #preset-id
            // over #filter-preset-id before every fetch, and parseBootstrap() re-reads
            // mediaUiBootstrap into appState on the table swap this click triggers.
            document.getElementById('filter-preset-id').value = '7';
            document.getElementById('preset-id').value = '7';
            appState.currentFilterPresetId = '7';
            window.mediaUiBootstrap.currentFilterPresetId = '7';

            document.getElementById('chip-link').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(document.getElementById('filter-preset-id').value).toBe('__none__');
            expect(document.getElementById('preset-id').value).toBe('__none__');
            expect(appState.currentFilterPresetId).toBe('__none__');
            expect(window.mediaUiBootstrap.currentFilterPresetId).toBe('__none__');
            expect(renderFilterPresetSelect).toHaveBeenCalledTimes(1);
        });

        it('applies the link library scope to the input and the combobox', () => {
            document.body.insertAdjacentHTML('beforeend', `<a id="scoped-link" data-temp-filter
                href="/media?filter_preset_id=__none__&library_ids=12&temp_filters=${encodeURIComponent(JSON.stringify([AV1_RULE]))}">mkv</a>`);

            document.getElementById('scoped-link').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(document.getElementById('filter-library-ids').value).toBe('12');
            expect(renderLibraryPresetSelect).toHaveBeenCalledTimes(1);
        });

        it('lets a ctrl-click through so the link opens in a new tab', () => {
            const event = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});

            document.getElementById('chip-link').dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
            expect(submitFilters).not.toHaveBeenCalled();
        });

        it('ignores clicks on links without a temp_filters param', () => {
            document.body.insertAdjacentHTML('beforeend', '<a id="plain" data-temp-filter href="/media">plain</a>');
            const event = new MouseEvent('click', {bubbles: true, cancelable: true});

            document.getElementById('plain').dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
        });

        it('clears the folder and the text search, so the count matches the number clicked', () => {
            // The tooltip's number is library-wide. Leaving the current folder (or a
            // running text search) in place ANDs it with the rules and lands on a
            // smaller count, or none at all, for a row that advertised a total.
            scopeToFolderAndSearch();

            document.getElementById('chip-link').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(document.getElementById('filter-path').value).toBe('');
            expect(document.getElementById('path-nav-input').value).toBe('');
            expect(document.getElementById('filter-q').value).toBe('');
            expect(document.getElementById('top-search').value).toBe('');
        });

        it('leaves the task results view, as a new tab from the link does', () => {
            // A left click must land where a middle click would, and a new tab never restores
            // the results view, so a stats count clicked inside a task's results shows the count.
            document.getElementById('chip-link').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(clearTaskResultsFilter).toHaveBeenCalledTimes(1);
            expect(vi.mocked(clearTaskResultsFilter).mock.invocationCallOrder[0])
                .toBeLessThan(vi.mocked(submitFilters).mock.invocationCallOrder[0]);
        });

        it('lets the browser follow the link from a work folder view, which only a page load leaves', () => {
            document.body.insertAdjacentHTML('beforeend', '<input type="hidden" id="filter-work-folder-id" value="13">');
            const event = new MouseEvent('click', {bubbles: true, cancelable: true});

            document.getElementById('chip-link').dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
            expect(input().value).toBe('');
            expect(submitFilters).not.toHaveBeenCalled();
        });

        it('keeps every place for the tags list, a lens that replaces the temporary filter alone', () => {
            scopeToFolderAndSearch();
            document.body.insertAdjacentHTML('beforeend', '<input type="hidden" id="filter-work-folder-id" value="13">');

            applyTempFilterFromUrl(document.getElementById('chip-link').href, {lensOnly: true});

            expect(clearTaskResultsFilter).not.toHaveBeenCalled();
            expect(document.getElementById('filter-path').value).not.toBe('');
            expect(document.getElementById('filter-q').value).toBe('friends');
            expect(JSON.parse(input().value)).toEqual([AV1_RULE]);
        });

        it('binds only once, so a repeated init cannot apply a click twice', () => {
            // Page-init re-entry (or a second test) must not stack listeners on document.
            initTempFilter();
            initTempFilter();

            document.getElementById('chip-link').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(submitFilters).toHaveBeenCalledTimes(1);
        });
    });
});
