/**
 * The rules that keep the path-nav bar from rearranging itself under the pointer.
 *
 * Three of them, all learned from the same complaint. "I have to hunt for the button I was
 * about to click":
 *
 * 1. Every conditional control renders INSIDE the crumb row or the field. The two button
 * clusters hold only permanent controls, so they never change width.
 * 2. Every filter chip reads the same way: an inert body, and an X that is the only thing
 * that clears it. A chip body used to delete a filter on any click while an identical
 * breadcrumb chip navigated.
 * 3. A filter whose chip is its only indicator (`alwaysShow`) survives
 * `path_nav.show_filter_chips` being off.
 *
 * Mirrors: web/assets/js/app/path-nav.js, web/assets/js/app/filter-chips.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/filters', () => ({
    clearAllFiltersAndSubmit: vi.fn(),
    submitFilters: vi.fn(),
}));

vi.mock('app/presets', () => ({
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
        readControlValue: (d) => document.getElementById(d.domId)?.value ?? '',
        writeControlValue: (d, value) => {
            const el = document.getElementById(d.domId);
            if (el) {
                el.value = value;
            }
        },
    };
});

import {pathNavFilterChips, pathNavRenderCrumbs} from 'app/path-nav';
import {buildFilterChipHtml} from 'app/filter-chips';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

/** @returns {string} */
const crumbsHtml = () => document.getElementById('path-nav-crumbs').innerHTML;

describe('path-nav chip consistency', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="filter-temp-filters" value="">
            <input type="hidden" id="filter-q" value="">
            <input type="hidden" id="filter-library-ids" value="">
            <input type="hidden" id="filter-preset-id" value="__none__">
            <input type="hidden" id="filter-path" value="">
            <input type="hidden" id="task-result-job-id" value="">
            <input id="top-search" value="">
            <input id="path-nav-input" value="">
            <button id="path-nav-clear-all" hidden><span id="path-nav-clear-all-label"></span></button>
            <div id="path-nav-crumbs"></div>
        `;
        appState.filterBuilderCatalog = [
            {group: 'video', label: 'Video', fields: [{key: 'video.format', field: 'format', label: 'Format'}]},
        ];
        appState.filterPresets = [];
        appState.showFilterChipsInPathBar = true;
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    describe('a chip body is inert', () => {
        it('puts no clear action on the chip wrapper — only on its X', () => {
            // The wrapper used to be a <button data-action="…clear…">, so a click anywhere on
            // the chip text destroyed the filter.
            const html = buildFilterChipHtml({key: 'Search: ', value: 'dune', clearAction: 'path-nav-clear-search'});
            document.getElementById('path-nav-crumbs').innerHTML = html;

            const chip = document.querySelector('.path-nav-chip--filter');
            expect(chip.tagName).toBe('DIV');
            expect(chip.dataset.action).toBeUndefined();
            expect(chip.querySelector('.path-nav-chip-clear-filter').dataset.action)
                .toBe('path-nav-clear-search');
        });

        it('renders an editable chip the same way, pencil plus X', () => {
            document.getElementById('path-nav-crumbs').innerHTML = buildFilterChipHtml({
                key: 'Video · Format: ', value: 'AV1',
                clearAction: 'path-nav-clear-temp-filter',
                editAction: 'path-nav-edit-temp-filter',
            });

            const chip = document.querySelector('.path-nav-chip--filter');
            expect(chip.dataset.action).toBeUndefined();
            expect(chip.classList.contains('path-nav-chip--filter-editable')).toBe(true);
            expect(chip.querySelector('.path-nav-chip-edit-filter').dataset.action)
                .toBe('path-nav-edit-temp-filter');
        });

        it('keeps the full text in the title of the label — the actions overlay the value tail on hover', () => {
            document.getElementById('path-nav-crumbs').innerHTML = buildFilterChipHtml(
                {key: 'Search: ', value: 'a very long search string', clearAction: 'path-nav-clear-search'},
            );

            expect(document.querySelector('.path-nav-chip--filter .path-nav-chip-label').getAttribute('title'))
                .toBe('Search: a very long search string');
        });
    });

    describe('breadcrumbs are keyboard-reachable', () => {
        it('renders crumb labels as buttons, not spans', () => {
            // As <span data-action="path-nav-go"> the breadcrumb could not be reached by Tab
            // at all, and the text input it sits on top of is display:none in crumb mode.
            pathNavRenderCrumbs('/media/movies/kids');

            const labels = document.querySelectorAll('.path-nav-path-filter .path-nav-chip-label');
            expect(labels.length).toBeGreaterThan(0);
            labels.forEach((label) => {
                expect(label.tagName).toBe('BUTTON');
                expect(label.dataset.action).toBe('path-nav-go');
            });
        });
    });

    describe('the task-results view is an ordinary filter chip', () => {
        it('reports itself among the filter chips', () => {
            document.getElementById('task-result-job-id').value = '42';

            expect(pathNavFilterChips()).toContainEqual(
                expect.objectContaining({key: 'Results: ', value: 'Job #42'}),
            );
        });

        it('uses the job name once one is known', () => {
            const control = document.getElementById('task-result-job-id');
            control.value = '42';
            control.dataset.taskLabel = 'Fix Subtitle Files';

            expect(pathNavFilterChips()).toContainEqual(
                expect.objectContaining({value: 'Fix Subtitle Files #42'}),
            );
        });

        it('renders into the crumb row rather than the button cluster', () => {
            document.getElementById('task-result-job-id').value = '42';

            pathNavRenderCrumbs('');

            expect(crumbsHtml()).toContain('Job #42');
            expect(crumbsHtml()).toContain('path-nav-clear-task-results');
        });

        it('survives path_nav.show_filter_chips being off', () => {
            // Nothing else on screen says the table is scoped to one job's output, so hiding
            // this chip would stand the user in front of a filtered table with no explanation.
            appState.showFilterChipsInPathBar = false;
            document.getElementById('task-result-job-id').value = '42';

            pathNavRenderCrumbs('');

            expect(crumbsHtml()).toContain('Job #42');
        });

        it('counts toward the global reset', () => {
            document.getElementById('task-result-job-id').value = '42';

            pathNavRenderCrumbs('/media/movies');

            expect(document.getElementById('path-nav-clear-all').hidden).toBe(false);
            expect(document.getElementById('path-nav-clear-all-label').textContent).toBe('Clear Filters (2)');
        });

        it('disappears from the chips once the view is left', () => {
            document.getElementById('task-result-job-id').value = '';

            expect(pathNavFilterChips()).toEqual([]);
        });
    });

    describe('the path group holds its own X', () => {
        it('keeps the path X out of the filter chips and gives every chip one of its own', () => {
            document.getElementById('filter-q').value = 'dune';
            document.getElementById('filter-temp-filters').value = JSON.stringify([AV1_RULE]);

            pathNavRenderCrumbs('/media/movies');

            const pathGroup = document.querySelector('.path-nav-path-filter');
            expect(pathGroup.querySelectorAll('[data-action="path-nav-clear-path"]')).toHaveLength(1);
            document.querySelectorAll('.path-nav-chip--filter').forEach((chip) => {
                expect(chip.querySelectorAll('.path-nav-chip-clear-filter')).toHaveLength(1);
            });
        });
    });
});
