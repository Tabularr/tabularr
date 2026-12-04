/**
 * The temporary filter as a path-nav breadcrumb chip.
 *
 * It used to be a bespoke element parked to the right of the path-nav buttons, which put
 * filters in two different places. It is now an ordinary filter chip beside the search,
 * preset and library chips, with a pencil, because unlike those it can be edited.
 *
 * Mirrors: web/assets/js/app/path-nav.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/filters', () => ({
    beginJump: vi.fn(),
    reconcilePlaces: vi.fn(),
    clearTaskResultsFilter: vi.fn(),
    clearAllFiltersAndSubmit: vi.fn(),
    submitFilters: vi.fn(),
}));

vi.mock('app/control-registry', () => {
    const descriptors = {
        temp_filters: {key: 'temp_filters', domId: 'filter-temp-filters', multiValue: false, default: ''},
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

import {pathNavClearPath, pathNavFilterChips, pathNavGoTo, pathNavJumpTo, pathNavRenderCrumbs} from 'app/path-nav';
import {beginJump, submitFilters} from 'app/filters';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

/** @returns {HTMLInputElement} */
const tempInput = () => document.getElementById('filter-temp-filters');

describe('temp filter as a path-nav chip', () => {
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
        appState.conditionLabels = [
            {group: 'video', label: 'Video', fields: [{key: 'video.format', field: 'format', label: 'Format'}]},
        ];
        appState.filterPresets = [];
        appState.showFilterChipsInPathBar = true;
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('appears among the path-nav filter chips', () => {
        tempInput().value = JSON.stringify([AV1_RULE]);

        expect(pathNavFilterChips()).toEqual([
            expect.objectContaining({key: 'Video · Format: ', value: 'AV1'}),
        ]);
    });

    it('is the only editable chip — the others have no pencil', () => {
        tempInput().value = JSON.stringify([AV1_RULE]);
        document.getElementById('filter-q').value = 'dune';

        const chips = pathNavFilterChips();

        expect(chips.filter((c) => c.editAction !== undefined)).toHaveLength(1);
        expect(chips.find((c) => c.value === 'dune').editAction).toBeUndefined();
    });

    it('sorts after the search/preset/library chips', () => {
        tempInput().value = JSON.stringify([AV1_RULE]);
        document.getElementById('filter-q').value = 'dune';

        expect(pathNavFilterChips().map((c) => c.value)).toEqual(['dune', 'AV1']);
    });

    describe('rendered into the crumb bar', () => {
        /** @returns {string} */
        const crumbsHtml = () => document.getElementById('path-nav-crumbs').innerHTML;

        it('renders with a pencil and an X', () => {
            tempInput().value = JSON.stringify([AV1_RULE]);

            pathNavRenderCrumbs('');

            expect(crumbsHtml()).toContain('path-nav-chip-edit-filter');
            expect(crumbsHtml()).toContain('path-nav-chip-clear-filter');
        });

        it('survives path_nav.show_filter_chips being off', () => {
            // The other chips are a convenience. Each of those filters is also visible in its
            // own control. The temporary filter has no control anywhere, so hiding its chip
            // would strand an active filter with no indicator and no way to clear it.
            appState.showFilterChipsInPathBar = false;
            tempInput().value = JSON.stringify([AV1_RULE]);

            pathNavRenderCrumbs('');

            expect(crumbsHtml()).toContain('AV1');
        });

        it('still hides the ordinary chips when the setting is off', () => {
            appState.showFilterChipsInPathBar = false;
            document.getElementById('filter-q').value = 'dune';

            pathNavRenderCrumbs('');

            expect(crumbsHtml()).not.toContain('dune');
        });

        it('groups the path and its X separately from the other filter chips', () => {
            document.getElementById('filter-q').value = 'dune';

            pathNavRenderCrumbs('/media/movies');

            const pathGroup = document.querySelector('.path-nav-path-filter');
            expect(pathGroup).not.toBeNull();
            expect(pathGroup.querySelector('[data-action="path-nav-clear-path"]')).not.toBeNull();
            expect(pathGroup.textContent).toContain('movies');
            expect(pathGroup.textContent).not.toContain('dune');
            expect(document.querySelector('.path-nav-chip--filter').textContent).toContain('dune');
        });

        it('shows the global reset for any active filter and hides it at the neutral state', () => {
            const clearAll = document.getElementById('path-nav-clear-all');

            pathNavRenderCrumbs('');
            expect(clearAll.hidden).toBe(true);

            document.getElementById('filter-q').value = 'dune';
            pathNavRenderCrumbs('');
            expect(clearAll.hidden).toBe(false);
        });

        it('counts the filters it will clear, path included', () => {
            // The count is what makes the button self-explanatory when the chips are not on
            // screen, with path_nav.show_filter_chips off it named nothing at all.
            const label = () => document.getElementById('path-nav-clear-all-label').textContent;

            document.getElementById('filter-q').value = 'dune';
            pathNavRenderCrumbs('');
            expect(label()).toBe('Clear Filters');

            pathNavRenderCrumbs('/media/movies');
            expect(label()).toBe('Clear Filters (2)');

            tempInput().value = JSON.stringify([AV1_RULE]);
            pathNavRenderCrumbs('/media/movies');
            expect(label()).toBe('Clear Filters (3)');
        });

        it('still offers the reset when the chips are hidden by the setting', () => {
            appState.showFilterChipsInPathBar = false;
            document.getElementById('filter-q').value = 'dune';

            pathNavRenderCrumbs('');

            expect(document.getElementById('path-nav-clear-all').hidden).toBe(false);
        });

        it('is handed to the jump on a title, so it cannot AND with the new path', () => {
            // Reported as "mixing searches is additive": pick an artist from the search
            // dropdown (a temporary filter), then pick an album. The album's folder
            // arrived with the artist rule still attached and the table came back empty.
            // A title is a jump, and beginJump() drops the temporary filter unless Keep
            // Temporary Filter is on.
            tempInput().value = JSON.stringify([AV1_RULE]);

            pathNavJumpTo('/media/Music/Chick Corea/Friends (1991)', 'title', {trusted: true});

            expect(beginJump).toHaveBeenCalledWith('title');
            expect(vi.mocked(beginJump).mock.invocationCallOrder[0])
                .toBeLessThan(vi.mocked(submitFilters).mock.invocationCallOrder[0]);
            // The navigation's own fetch is the one that carries the drop.
            expect(submitFilters).toHaveBeenCalledOnce();
        });

        it('keeps the temporary filter on a step', () => {
            // A breadcrumb, Up and Back are steps, and a step clears nothing. The
            // temporary filter included.
            tempInput().value = JSON.stringify([AV1_RULE]);

            pathNavGoTo('/media/Music/Chick Corea/Friends (1991)', false);

            expect(JSON.parse(tempInput().value)).toEqual([AV1_RULE]);
            expect(beginJump).not.toHaveBeenCalled();
        });

        it('clears only the path while retaining the search filter', () => {
            document.getElementById('filter-q').value = 'dune';
            document.getElementById('top-search').value = 'dune';
            document.getElementById('filter-path').value = '/media/movies';
            document.getElementById('path-nav-input').value = '/media/movies';

            pathNavClearPath();

            expect(document.getElementById('path-nav-input').value).toBe('');
            expect(document.getElementById('filter-q').value).toBe('dune');
            expect(document.getElementById('top-search').value).toBe('dune');
            expect(submitFilters).toHaveBeenCalledOnce();
        });
    });
});
