/**
 * The "No files match your filters." overlay's chip list.
 *
 * The overlay is where a user lands when a filter has hidden everything, so it must account
 * for every filter that could be responsible, including a temporary filter, whose chip is
 * the only place it is visible at all.
 *
 * Mirrors: web/assets/js/app/table-layout.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/presets', () => ({
    dispatchLibraryPanelRefresh: vi.fn(),
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
    setMediaTableLoading: vi.fn(),
    fetchTable: vi.fn(),
}));

vi.mock('app/control-registry', () => {
    const descriptors = {
        temp_filters: {key: 'temp_filters', domId: 'filter-temp-filters', multiValue: false, default: ''},
        task_results: {key: 'task_results', domId: 'task-result-job-id', multiValue: false, default: ''},
    };
    return {
        getDescriptor: (key) => descriptors[key],
        parkShownColumnPreset: () => undefined,
        showsTitles: () => false,
        readControlValue: (d) => document.getElementById(d.domId)?.value ?? '',
        writeControlValue: (d, value) => {
            const el = document.getElementById(d.domId);
            if (el) {
                el.value = value;
            }
        },
    };
});

import {clearAllFiltersAndSubmit} from 'app/filters';
import {collectActiveFilters, setMediaTableLoading, showEmptyOverlay} from 'app/table-layout';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

/** @returns {HTMLInputElement} */
const tempInput = () => document.getElementById('filter-temp-filters');

describe('empty-table overlay filter chips', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="filter-temp-filters" value="">
            <input type="hidden" id="filter-path" value="">
            <input type="hidden" id="filter-q" value="">
            <input type="hidden" id="filter-library-ids" value="">
            <input type="hidden" id="filter-work-folder-id" value="">
            <input type="hidden" id="filter-preset-id" value="__none__">
            <input type="hidden" id="preset-id" value="__none__">
            <input type="hidden" id="task-result-job-id" value="">
            <input type="hidden" id="filter-sort" value="filename">
            <input type="hidden" id="filter-column-preset-id" value="wide">
            <input type="hidden" id="style-preset-ids" value="compact">
            <input id="top-search" value="">
            <input id="path-nav-input" value="">
            <div id="media-table-overlay"><div class="media-table-overlay-inner"></div></div>
        `;
        appState.conditionLabels = [
            {group: 'video', label: 'Video', fields: [{key: 'video.format', field: 'format', label: 'Format'}]},
        ];
        appState.filterPresets = [];
        appState._pendingScanPath = null;
        appState._pendingScanError = null;
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    describe('collectActiveFilters()', () => {
        it('reports nothing when no filter is active', () => {
            expect(collectActiveFilters()).toEqual([]);
        });

        it('includes an active temporary filter', () => {
            tempInput().value = JSON.stringify([AV1_RULE]);

            expect(collectActiveFilters()).toEqual([
                expect.objectContaining({key: 'Video · Format: ', value: 'AV1'}),
            ]);
        });

        it('splits key and value for the other filters too, so every chip reads alike', () => {
            document.getElementById('filter-q').value = 'dune';

            expect(collectActiveFilters()).toEqual([
                expect.objectContaining({key: 'Search: ', value: 'dune'}),
            ]);
        });

        it('includes the task-results view — it can empty the table on its own', () => {
            document.getElementById('task-result-job-id').value = '42';

            expect(collectActiveFilters()).toEqual([
                expect.objectContaining({key: 'Results: ', value: 'Job #42'}),
            ]);
        });
    });

    it('keeps an aggregate comparison message through the duplicate HTMX loading call', () => {
        vi.useFakeTimers();

        setMediaTableLoading(true, 'Calculating comparisons…', 1000);
        setMediaTableLoading(true);
        vi.advanceTimersByTime(999);
        expect(document.getElementById('media-table-overlay').classList.contains('is-visible')).toBe(false);
        vi.advanceTimersByTime(1);

        const overlay = document.getElementById('media-table-overlay');
        expect(overlay.classList.contains('is-visible')).toBe(true);
        expect(overlay.textContent).toContain('Calculating comparisons…');

        setMediaTableLoading(false);
        vi.useRealTimers();
    });

    describe('showEmptyOverlay()', () => {
        /** Builds the result context that the server swaps with the table. */
        function renderResults(count, word = 'untracked') {
            document.getElementById('task-result-job-id').value = '42';
            const wrapper = document.createElement('div');
            wrapper.id = 'media-table-wrapper';
            const context = document.createElement('aside');
            context.className = 'task-result-context';
            context.dataset.resultFinder = '1';
            context.dataset.resultMatchCount = String(count);
            context.dataset.resultMatchWord = word;
            wrapper.append(context);
            document.body.append(wrapper);
        }

        it.each([
            [0, 'untracked', 'This run found no untracked files.'],
            [12, 'untracked', 'None of the 12 untracked files are still in the library.'],
            [1234, 'abnormal', 'None of the 1,234 abnormal files are still in the library.'],
            [1, 'untracked', 'The untracked file is no longer in the library.'],
            [0, 'found', 'This run found no files.'],
            [12, 'found', 'None of the 12 files this run found are still in the library.'],
            [1, 'found', 'The file this run found is no longer in the library.'],
            [0, 'AAC SBR audio', 'This run found no AAC SBR audio files.'],
        ])('describes an empty run with %i matches and the word %s', (count, word, message) => {
            renderResults(count, word);

            showEmptyOverlay();

            expect(document.querySelector('.empty-state__title').textContent).toBe(message);
            expect(document.querySelector('.media-table-overlay-clear-link')).toBeNull();
            expect(document.querySelector('[data-action="path-nav-clear-task-results"]')).not.toBeNull();
        });

        it.each(['filter-q', 'filter-path', 'filter-library-ids', 'filter-preset-id', 'filter-temp-filters', 'filter-work-folder-id'])(
            'keeps the filtered-empty message and reset link with %s beyond the run', (inputId) => {
                renderResults(12);
                document.getElementById(inputId).value = inputId === 'filter-temp-filters' ? JSON.stringify([AV1_RULE]) : '12';

                showEmptyOverlay();

                expect(document.querySelector('.empty-state__title').textContent).toBe('No files match your filters.');
                expect(document.querySelector('.media-table-overlay-clear-link').textContent).toBe('Clear All Filters');
            },
        );

        it('keeps the no-findings message and a working reset link with an additional search', () => {
            renderResults(0);
            document.getElementById('filter-q').value = 'dune';

            showEmptyOverlay();

            expect(document.querySelector('.empty-state__title').textContent).toBe('This run found no untracked files.');
            document.querySelector('.media-table-overlay-clear-link').click();
            expect(document.getElementById('filter-q').value).toBe('');
            expect(document.getElementById('task-result-job-id').value).toBe('');
        });

        it('escapes the result word when inserting the sentence into the overlay', () => {
            const word = '<img src=x onerror=alert(1)>';
            renderResults(0, word);

            showEmptyOverlay();

            expect(document.querySelector('.empty-state__title').textContent).toBe(`This run found no ${word} files.`);
            expect(document.querySelector('.empty-state__title img')).toBeNull();
        });

        it('does not interpret a non-finder match counter as its findings', () => {
            renderResults(0);
            document.querySelector('.task-result-context').dataset.resultFinder = '0';

            showEmptyOverlay();

            expect(document.querySelector('.empty-state__title').textContent).toBe('No files match your filters.');
            expect(document.querySelector('.media-table-overlay-clear-link')).toBeNull();
        });

        it('shows the "no files match" state for a temporary filter alone', () => {
            // Without this the overlay claimed no filters were active and offered a scan,
            // while a temporary filter was the thing hiding every row.
            tempInput().value = JSON.stringify([AV1_RULE]);

            showEmptyOverlay();

            const inner = document.querySelector('.media-table-overlay-inner');
            expect(inner.textContent).toContain('No files match your filters.');
            expect(inner.querySelector('.path-nav-chip-filter-val').textContent).toBe('AV1');
        });

        it('renders the temporary filter chip with a working clear action', () => {
            tempInput().value = JSON.stringify([AV1_RULE]);

            showEmptyOverlay();

            const clear = document.querySelector('.media-table-overlay-inner .path-nav-chip-clear-filter');
            expect(clear.dataset.action).toBe('path-nav-clear-temp-filter');
        });
    });

    describe('files in other libraries', () => {
        /**
         * Draws the empty table the server sends for the Anime library, with the count of the
         * same filters over all libraries it writes on the table, or none.
         * @param {string|null} allLibraryMatches
         */
        function renderEmptyTable(allLibraryMatches) {
            const combo = document.createElement('div');
            combo.id = 'library-preset-combo';
            combo.setAttribute('data-combo', JSON.stringify({options: [
                {value: '__all__', label: 'All Libraries'}, {value: '1', label: 'Anime'}, {value: '2', label: 'Documentaries'},
            ]}));
            const wrapper = document.createElement('div');
            wrapper.id = 'media-table-wrapper';
            const shell = document.createElement('div');
            shell.className = 'virtual-table-shell';
            shell.dataset.totalRows = '0';
            if (allLibraryMatches !== null) {
                shell.dataset.allLibraryMatches = allLibraryMatches;
            }
            wrapper.append(shell);
            document.body.append(combo, wrapper);
            document.getElementById('filter-library-ids').value = '1';
            document.getElementById('filter-preset-id').value = 'lq';
            appState.filterPresets = [{id: 'lq', name: 'High Bitrate in LQ', rules: []}];
        }

        const overlayTitle = () => document.querySelector('#media-table-overlay .empty-state__title')?.textContent;
        const overlayHint = () => document.querySelector('#media-table-overlay .empty-state__hint')?.textContent;

        it('says no file was found in this library, counts the files the filters match in other libraries under it, and puts its two buttons on one row', () => {
            renderEmptyTable('5773');
            appState.filterPresets = [{id: 'lq', name: 'High Bitrate in LQ', rules: [{field: 'file_extension', operator: 'eq', values: ['mkv'], enabled: true}]}];

            showEmptyOverlay();

            expect(overlayTitle()).toBe('No files found in this library.');
            expect(overlayHint()).toBe('5,773 files in other libraries match these filters.');
            const row = document.querySelector('#media-table-overlay .empty-state__actions');
            expect([...(row?.children ?? [])].map((button) => button.textContent)).toEqual(['Show All Libraries', 'Clear All Filters']);
            expect(row?.querySelector('button.media-table-overlay-link[data-action="path-nav-clear-library"]')).not.toBeNull();
        });

        it('says these libraries when several are chosen, and one file in another library', () => {
            renderEmptyTable('1');
            document.getElementById('filter-library-ids').value = '1,2';

            showEmptyOverlay();

            expect(overlayTitle()).toBe('No files found in these libraries.');
            expect(overlayHint()).toBe('1 file in another library matches these filters.');
        });

        it('stays as it is when all libraries match nothing too, or when the table carries no count', () => {
            renderEmptyTable('0');
            showEmptyOverlay();
            expect(overlayTitle()).toBe('No files match your filters.');
            expect(document.querySelector('#media-table-overlay [data-action="path-nav-clear-library"].media-table-overlay-link')).toBeNull();

            document.querySelector('#media-table-wrapper .virtual-table-shell').removeAttribute('data-all-library-matches');
            showEmptyOverlay();
            expect(overlayTitle()).toBe('No files match your filters.');
        });
    });

    describe('clearAllFiltersAndSubmit()', () => {
        it('clears the temporary filter too, so "Clear All Filters" is not a lie', () => {
            // The overlay lists the temporary filter among the chips right above this link.
            tempInput().value = JSON.stringify([AV1_RULE]);

            clearAllFiltersAndSubmit();

            expect(tempInput().value).toBe('');
            expect(collectActiveFilters()).toEqual([]);
        });

        it('clears every content filter and preserves presentation controls', () => {
            document.getElementById('filter-library-ids').value = '12';
            document.getElementById('filter-path').value = '/media/movies';
            document.getElementById('path-nav-input').value = '/media/movies';
            document.getElementById('filter-q').value = 'dune';
            document.getElementById('top-search').value = 'dune';
            document.getElementById('filter-preset-id').value = 'recent';
            document.getElementById('preset-id').value = 'recent';
            tempInput().value = JSON.stringify([AV1_RULE]);
            document.getElementById('task-result-job-id').value = '42';
            document.getElementById('task-result-job-id').dataset.taskLabel = 'Fix Subtitle Files';

            clearAllFiltersAndSubmit();

            expect(document.getElementById('filter-library-ids').value).toBe('');
            expect(document.getElementById('filter-path').value).toBe('');
            expect(document.getElementById('filter-q').value).toBe('');
            expect(document.getElementById('filter-preset-id').value).toBe('__none__');
            expect(tempInput().value).toBe('');
            expect(document.getElementById('task-result-job-id').value).toBe('');
            // The job name rides on the control, not on the chip element; left behind it
            // would label the NEXT results view opened straight from a URL.
            expect(document.getElementById('task-result-job-id').dataset.taskLabel).toBe('');
            expect(document.getElementById('filter-sort').value).toBe('filename');
            expect(document.getElementById('filter-column-preset-id').value).toBe('wide');
            expect(document.getElementById('style-preset-ids').value).toBe('compact');
        });
    });
});
