/**
 * The shared filter-chip renderer. One markup authority for the path-nav breadcrumb bar and
 * the empty-table overlay, which previously hand-rolled the same chip separately.
 *
 * Mirrors: web/assets/js/app/filter-chips.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/filters', () => ({
    submitFilters: vi.fn(),
}));

vi.mock('app/presets', () => ({
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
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

import {
    buildFilterChipHtml,
    ADDITIONAL_FILES_CLEAR_ACTION,
    additionalFilesChips,
    TEMP_FILTER_CLEAR_ACTION,
    TEMP_FILTER_EDIT_ACTION,
    tempFilterChips,
} from 'app/filter-chips';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

/** Render the chip HTML into a container so it can be queried as real DOM. */
function render(chip) {
    const host = document.createElement('div');
    host.innerHTML = buildFilterChipHtml(chip);
    return host.firstElementChild;
}

describe('filter-chips', () => {
    beforeEach(() => {
        document.body.innerHTML = '<input type="hidden" id="filter-temp-filters" value="">';
        appState.conditionLabels = [
            {group: 'video', label: 'Video', fields: [{key: 'video.format', field: 'format', label: 'Format'}]},
        ];
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    describe('buildFilterChipHtml()', () => {
        it('renders a plain chip with an inert body and the clear action on its X', () => {
            // The wrapper used to BE the clear button, so a click anywhere on the chip text
            // deleted the filter, while a breadcrumb chip with the same accent hover
            // navigated instead. One affordance, two meanings, one of them destructive.
            const el = render({key: 'Library: ', value: 'Movies', clearAction: 'path-nav-clear-library'});

            expect(el.tagName).toBe('DIV');
            expect(el.dataset.action).toBeUndefined();
            expect(el.querySelector('.path-nav-chip-clear-filter').dataset.action).toBe('path-nav-clear-library');
        });

        it('marks every chip label inert, not just the editable one', () => {
            const el = render({key: 'Library: ', value: 'Movies', clearAction: 'c'});

            expect(el.querySelector('.path-nav-chip-label').classList.contains('path-nav-chip-label--no-nav')).toBe(true);
        });

        it('carries the full text in the title of the label, since the actions overlay the value tail', () => {
            const el = render({key: 'Library: ', value: 'Movies', clearAction: 'c'});

            expect(el.querySelector('.path-nav-chip-label').getAttribute('title')).toBe('Library: Movies');
        });

        it('splits key and value so only the value takes the accent color', () => {
            const el = render({key: 'Video · Format: ', value: 'VP9', clearAction: 'x'});

            expect(el.querySelector('.path-nav-chip-filter-key').textContent).toBe('Video · Format: ');
            expect(el.querySelector('.path-nav-chip-filter-val').textContent).toBe('VP9');
        });

        it('omits the key span entirely when there is no key', () => {
            const el = render({key: '', value: 'Filter active', clearAction: 'x'});

            expect(el.querySelector('.path-nav-chip-filter-key')).toBeNull();
            expect(el.querySelector('.path-nav-chip-filter-val').textContent).toBe('Filter active');
        });

        it('gives an editable chip a second button rather than a second meaning', () => {
            const el = render({key: 'k', value: 'v', clearAction: 'clear-it', editAction: 'edit-it'});

            expect(el.tagName).toBe('DIV');
            expect(el.querySelectorAll('button')).toHaveLength(2);
            expect(el.classList.contains('path-nav-chip--filter-editable')).toBe(true);
        });

        it('gives the editable chip separately actionable pencil and X buttons', () => {
            const el = render({key: 'k', value: 'v', clearAction: 'clear-it', editAction: 'edit-it'});

            expect(el.querySelector('.path-nav-chip-edit-filter').dataset.action).toBe('edit-it');
            expect(el.querySelector('.path-nav-chip-clear-filter').dataset.action).toBe('clear-it');
        });

        it('marks the editable chip label inert — the buttons own the clicks', () => {
            const el = render({key: 'k', value: 'v', clearAction: 'c', editAction: 'e'});

            expect(el.querySelector('.path-nav-chip-label').classList.contains('path-nav-chip-label--no-nav')).toBe(true);
        });

        it('escapes markup in the value so a crafted filter cannot inject HTML', () => {
            const el = render({key: 'k', value: '<img src=x onerror=alert(1)>', clearAction: 'c'});

            expect(el.querySelector('img')).toBeNull();
            expect(el.querySelector('.path-nav-chip-filter-val').textContent).toBe('<img src=x onerror=alert(1)>');
        });

        it('escapes quotes in an action so it cannot break out of the attribute', () => {
            const el = render({key: 'k', value: 'v', clearAction: 'a" onclick="evil()'});

            expect(el.getAttribute('onclick')).toBeNull();
        });
    });

    describe('additionalFilesChips()', () => {
        function context(value, narrows) {
            document.body.innerHTML = `<input type="hidden" id="additional-files" value="${value}">`
                + `<div id="media-table-wrapper"><div class="virtual-table-shell"${narrows ? ' data-filter-narrows="1"' : ''}></div></div>`;
        }

        it.each([
            ['folder', 'Files in the Same Folder'],
            ['title', 'Files for the Same Title'],
        ])('names %s while a filter narrows the table', (value, name) => {
            context(value, true);
            expect(additionalFilesChips()).toEqual([
                {key: 'Also Show: ', value: name, clearAction: ADDITIONAL_FILES_CLEAR_ACTION, alwaysShow: true},
            ]);
        });

        it('is empty in Matching files, for an unknown mode and with no filter', () => {
            context('', true);
            expect(additionalFilesChips()).toEqual([]);
            context('season', true);
            expect(additionalFilesChips()).toEqual([]);
            context('title', false);
            expect(additionalFilesChips()).toEqual([]);
        });
    });

    describe('tempFilterChips()', () => {
        it('returns nothing when no temporary filter is active', () => {
            expect(tempFilterChips()).toEqual([]);
        });

        it('builds one editable chip per rule', () => {
            document.getElementById('filter-temp-filters').value = JSON.stringify([AV1_RULE]);

            expect(tempFilterChips()).toEqual([{
                key: 'Video · Format: ',
                value: 'AV1',
                clearAction: TEMP_FILTER_CLEAR_ACTION,
                editAction: TEMP_FILTER_EDIT_ACTION,
                // A temporary filter has no control anywhere else, so its chip outranks
                // path_nav.show_filter_chips rather than leaving the filter invisible.
                alwaysShow: true,
            }]);
        });

        it('splits a multi-rule temporary filter into separate chips', () => {
            // The `und` language link sends two rules; one run-on chip would be unreadable.
            document.getElementById('filter-temp-filters').value = JSON.stringify([AV1_RULE, AV1_RULE]);

            expect(tempFilterChips()).toHaveLength(2);
        });

        it('drops an unreadable rule rather than rendering a blank chip', () => {
            document.getElementById('filter-temp-filters').value = JSON.stringify([{operator: 'eq', values: ['x']}]);

            expect(tempFilterChips()).toEqual([]);
        });
    });
});
