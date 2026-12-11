/**
 * Tests for condition-rows.js flat-list rendering.
 */

import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {closeColumnPicker} from "app/column-picker";
import {getComboboxFromElement} from "app/combobox";
import {createMediaSuggest, normalizeRule as fbNormalizeRule} from "app/condition-catalog";
import {createConditionRows} from "app/condition-rows";
import {appState} from "app/state";

let conditionRows;

beforeEach(() => {
    const suggest = createMediaSuggest({
        getCatalog: () => appState.filterBuilderCatalog,
        getLookupData: () => appState.filterLookupData,
    });
    conditionRows = createConditionRows({
        containerId: "filter-builder-rows",
        getCatalog: () => appState.filterBuilderCatalog,
        getLookupData: () => appState.filterLookupData,
        getRules: () => appState.filterBuilderRules,
        setRules: (rules) => {
            appState.filterBuilderRules = rules;
        },
        onChange: () => {},
        features: {connector: true, drag: true, fieldComparison: true},
        suggest,
    });
});

const renderFilterBuilderRows = (...args) => conditionRows.render(...args);

describe('field comparison drafts', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {};
        appState.filterBuilderCatalog = [
            {group: 'file', label: 'File', fields: [
                {field: 'file_size', label: 'File size', operators: ['eq', 'gt'], comparison: {domain: 'bytes', kind: 'number', percent: true}},
            ]},
            {group: 'general', label: 'General', fields: [
                {field: 'file_size', label: 'File size', operators: ['eq', 'gt'], comparison: {domain: 'bytes', kind: 'number', percent: true}},
                {field: 'duration', label: 'Duration', operators: ['eq', 'gt'], comparison: {domain: 'seconds', kind: 'number', percent: true}},
            ]},
        ];
    });

    it('keeps a compatible operator and serializes no inactive percentage on first entry', () => {
        const rule = fbNormalizeRule({source: 'file', field: 'file_size', operator: 'gt', values: ['10']});
        appState.filterBuilderRules = [rule];

        conditionRows.onModeChange(rule.id, 'field');

        expect(rule.operator).toBe('gt');
        expect(rule.values).toEqual([]);
        expect(rule.compare_to).toEqual({source: '', field: ''});
        expect(rule).not.toHaveProperty('percent');
    });

    it('restores percentage and literal drafts without leaking either inactive operand', () => {
        const rule = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'percent_below_gte', values: [],
            compare_to: {source: 'general', field: 'file_size'}, percent: '50',
        });
        appState.filterBuilderRules = [rule];

        conditionRows.onOperatorChange(rule.id, 'eq');
        expect(rule).not.toHaveProperty('percent');
        conditionRows.onOperatorChange(rule.id, 'percent_below_gte');
        expect(rule.percent).toBe('50');

        conditionRows.onModeChange(rule.id, 'value');
        expect(rule).not.toHaveProperty('compare_to');
        expect(rule).not.toHaveProperty('percent');
        conditionRows.onModeChange(rule.id, 'field');
        expect(rule.compare_to).toEqual({source: 'general', field: 'file_size'});
        expect(rule.percent).toBe('50');
    });

    it('captures a typed percentage before an operator change rerenders the row', () => {
        const rule = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'percent_below_gte', values: [],
            compare_to: {source: 'general', field: 'file_size'}, percent: '',
        });
        appState.filterBuilderRules = [rule];
        renderFilterBuilderRows();

        const input = document.querySelector('.condition-percent-input');
        input.value = '50';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        conditionRows.onOperatorChange(rule.id, 'eq');
        conditionRows.onOperatorChange(rule.id, 'percent_below_gte');

        expect(rule.percent).toBe('50');
    });

    it('keeps comparison validation out of the dense row', () => {
        const rule = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'percent_below_gte', values: [],
            compare_to: {source: '', field: ''}, percent: '',
        });
        appState.filterBuilderRules = [rule];

        renderFilterBuilderRows();

        expect(document.querySelector('.condition-comparison-cell')).not.toBeNull();
        expect(document.querySelector('.condition-comparison-error')).toBeNull();
    });

    it('clears an incompatible restored operand after the left field changes', () => {
        const rule = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'gt', values: [],
            compare_to: {source: 'general', field: 'file_size'},
        });
        appState.filterBuilderRules = [rule];

        conditionRows.onModeChange(rule.id, 'value');
        conditionRows.onModeChange(rule.id, 'field');
        conditionRows.onSourceChange(rule.id, 'general');
        conditionRows.onFieldChange(rule.id, 'duration');

        expect(rule.compare_to).toEqual({source: '', field: ''});
    });

    it('restores comparison buttons when a new field uses a valueless default operator', () => {
        appState.filterBuilderCatalog[0].fields.push({
            field: 'subtitle_count', label: 'Subtitle count', operators: ['is_not_null', 'eq'],
            comparison: {domain: 'number', kind: 'number'},
        });
        const rule = fbNormalizeRule({source: 'file', field: 'file_size', operator: 'eq', values: ['10']});
        appState.filterBuilderRules = [rule];
        renderFilterBuilderRows();

        conditionRows.onFieldChange(rule.id, 'subtitle_count');

        expect(rule.operator).toBe('is_not_null');
        expect(document.querySelectorAll('.condition-operand-mode button').length).toBe(2);
    });
});
// renderFilterBuilderRows() connectors & OR dividers

describe('renderFilterBuilderRows() track cell', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {};
        appState.filterBuilderCatalog = [
            {group: 'audio', label: 'Audio', multi_track: true, fields: [{field: 'language', label: 'Language', operators: ['eq']}]},
            {group: 'file', label: 'File', multi_track: false, fields: [{field: 'filename', label: 'Filename', operators: ['eq']}]},
        ];
    });

    it('gives a track source a track list, and its slot to the operator elsewhere', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({source: 'audio', field: 'language', operator: 'eq', values: ['ja'], track: 1}),
            fbNormalizeRule({source: 'file', field: 'filename', operator: 'eq', values: ['a']}),
        ];
        renderFilterBuilderRows();

        const [audioRow, fileRow] = document.querySelectorAll('.condition-row');
        expect(audioRow.querySelector('[data-role="track-combo"]')).not.toBeNull();
        expect(fileRow.querySelector('[data-role="track-combo"]')).toBeNull();

        const wide = (row) => row.querySelector('[data-role="operator-combo"]').classList.contains('condition-operator-combobox--wide');
        expect([wide(audioRow), wide(fileRow)]).toEqual([false, true]);
        const roles = [...audioRow.children].map((cell) => cell.dataset.role).filter(Boolean);
        expect(roles.slice(0, 3)).toEqual(['column', 'track-combo', 'operator-combo']);
    });

    it('stores the chosen position on the rule and clears it for any track', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language', operator: 'eq', values: ['ja']});
        appState.filterBuilderRules = [rule];
        renderFilterBuilderRows();

        conditionRows.onTrackChange(rule.id, 'last');
        expect(appState.filterBuilderRules[0].track).toBe('last');
        conditionRows.onTrackChange(rule.id, '');
        expect(appState.filterBuilderRules[0]).not.toHaveProperty('track');
    });

    it('offers Same in the Track list and stores it on the rule', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language', operator: 'eq', values: ['ja']});
        appState.filterBuilderRules = [rule];
        renderFilterBuilderRows();

        expect(trackOptionValues(document.querySelector('[data-role="track-combo"]'))).toContain('same');
        conditionRows.onTrackChange(rule.id, 'same');
        expect(appState.filterBuilderRules[0].track).toBe('same');
    });

    it('offers No Track in the Track list and stores it on the rule', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language', operator: 'eq', values: ['en']});
        appState.filterBuilderRules = [rule];
        renderFilterBuilderRows();

        expect(trackOptionValues(document.querySelector('[data-role="track-combo"]'))).toContain('none');
        conditionRows.onTrackChange(rule.id, 'none');
        expect(appState.filterBuilderRules[0].track).toBe('none');
    });
});

describe('renderFilterBuilderRows() connectors', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderCatalog = [];
    });

    it('mounts a connector combobox on every row except the last', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'file', field: 'x', operator: 'eq', values: ['a'] }),
            fbNormalizeRule({ source: 'file', field: 'y', operator: 'eq', values: ['b'] }),
        ];
        renderFilterBuilderRows();

        expect(document.querySelectorAll('.condition-row').length).toBe(2);
        // Last row omits the connector container.
        expect(document.querySelectorAll('[data-role="connector-combo"]').length).toBe(1);
    });

    it('inserts one OR divider and bumps group-index when a connector is "or"', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'file', field: 'x', operator: 'eq', values: ['a'], connector: 'or' }),
            fbNormalizeRule({ source: 'file', field: 'y', operator: 'eq', values: ['b'] }),
        ];
        renderFilterBuilderRows();

        expect(document.querySelectorAll('.condition-or-divider').length).toBe(1);
        const rows = document.querySelectorAll('.condition-row');
        expect(rows[0].dataset.groupIndex).toBe('0');
        expect(rows[1].dataset.groupIndex).toBe('1');
    });

    it('draws no divider and keeps one group when all rules are AND', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'file', field: 'x', operator: 'eq', values: ['a'] }),
            fbNormalizeRule({ source: 'file', field: 'y', operator: 'eq', values: ['b'] }),
        ];
        renderFilterBuilderRows();

        expect(document.querySelectorAll('.condition-or-divider').length).toBe(0);
        const rows = document.querySelectorAll('.condition-row');
        expect(rows[0].dataset.groupIndex).toBe('0');
        expect(rows[1].dataset.groupIndex).toBe('0');
    });
});

describe('a rule and its column', () => {
    const rowOf = (index) => document.querySelectorAll('.condition-row')[index];
    const pickColumn = async (index, key) => {
        rowOf(index).querySelector('[data-action="open-column"]').click();
        document.querySelector(`[data-columns-source="${key.split('.')[0]}"]`).click();
        document.querySelector(`[data-columns-field="${key}"]`).click();
        await settle();
    };
    const settle = () => new Promise((resolve) => setTimeout(resolve));

    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState._fieldPopulationFetching = new Set(['audio', 'file', 'general']);
        appState.fieldPopulation = {};
        const bytes = {comparison: {domain: 'bytes', kind: 'number', percent: true}};
        appState.filterBuilderCatalog = [
            {group: 'audio', label: 'Audio', multi_track: true, fields: [{field: 'language', label: 'Language', operators: ['eq']}, {field: 'title', label: 'Title', operators: ['contains']}]},
            {group: 'file', label: 'File', fields: [{field: 'file_size', label: 'File Size', operators: ['gt', 'eq'], ...bytes}]},
            {group: 'general', label: 'General', fields: [{field: 'file_size', label: 'Size', operators: ['gt'], ...bytes}]},
        ];
        appState.filterBuilderRules = ['a', 'b'].map((id) => fbNormalizeRule({id, source: 'audio', field: 'language', operator: 'eq', values: ['ja'], track: 2}));
        renderFilterBuilderRows();
    });

    afterEach(closeColumnPicker);

    it('names its column in one cell and offers one column without boxes', () => {
        expect(rowOf(0).querySelector('.columns-picker-trigger').textContent).toBe('Audio › Language');
        rowOf(0).querySelector('[data-action="open-column"]').click();
        expect(document.querySelector('.columns-picker input[type="checkbox"]')).toBeNull();
        expect(document.querySelector('[data-columns-field="audio.language"]').getAttribute('aria-current')).toBe('true');
    });

    /**
     * A rule dialog leaves the Column cell about 130 pixels, where develop 528e928e9 cut the name
     * in the middle, as "V... HDR Format" and "S... ...ormalized". The cell wraps the whole name
     * onto a second line rather than cut it, so it reads without its tooltip.
     */
    it('wraps the whole column name in its cell rather than cut it', () => {
        expect(rowOf(0).querySelector('[data-role="column"] .columns-picker-trigger').classList.contains('columns-picker-trigger--wrap')).toBe(true);
        const css = readFileSync('web/assets/css/app/columns-picker.css', 'utf8');
        expect(css).toMatch(/\.columns-picker-trigger--wrap \{[^}]*height: auto;/);
        expect(css).toMatch(/\.columns-picker-trigger--wrap \.columns-picker-trigger-label \{[^}]*white-space: normal;/);
        expect(css).toMatch(/\.columns-picker-trigger--wrap \.columns-picker-trigger-source,\s*\.columns-picker-trigger--wrap \.columns-picker-trigger-field \{[^}]*overflow: visible;[^}]*white-space: normal;[^}]*direction: ltr;/);
    });

    it('starts over on a column of another source and redraws its own row alone', async () => {
        const other = rowOf(1);
        await pickColumn(0, 'file.file_size');
        expect(appState.filterBuilderRules[0]).toMatchObject({source: 'file', field: 'file_size', operator: 'gt', values: []});
        expect(appState.filterBuilderRules[0]).not.toHaveProperty('track');
        expect(rowOf(1)).toBe(other);
        expect(document.activeElement).toBe(rowOf(0).querySelector('[data-action="open-column"]'));
    });

    it('keeps the track on another column of its source, and everything on its own column', async () => {
        await pickColumn(0, 'audio.language');
        expect(appState.filterBuilderRules[0]).toMatchObject({operator: 'eq', values: ['ja'], track: 2});
        await pickColumn(0, 'audio.title');
        expect(appState.filterBuilderRules[0]).toMatchObject({source: 'audio', field: 'title', operator: 'contains', track: 2});
    });

    it('compares with a compatible column from the same picker', async () => {
        await pickColumn(0, 'file.file_size');
        rowOf(0).querySelector('[data-action="field-mode"]').click();
        await settle();
        rowOf(0).querySelector('[data-action="open-comparison"]').click();
        expect([...document.querySelectorAll('[data-columns-source]')].map((source) => source.dataset.columnsSource)).toEqual(['general']);
        document.querySelector('[data-columns-field="general.file_size"]').click();
        expect(appState.filterBuilderRules[0].compare_to).toEqual({source: 'general', field: 'file_size'});
        expect(rowOf(0).querySelector('.condition-reference').textContent).toBe('General › Size');
    });

    it('builds a combobox on its first use', () => {
        const cell = rowOf(0).querySelector('[data-role="connector-combo"]');
        expect(getComboboxFromElement(cell)).toBeNull();
        cell.querySelector('.combobox-input').click();
        expect(getComboboxFromElement(cell)).not.toBeNull();
        cell.querySelector('.combobox-option[data-value="or"]').click();
        expect(appState.filterBuilderRules[0].connector).toBe('or');
    });

    it('keeps its rows when a rule is added, joined another way, or removed', async () => {
        const [first, second] = [rowOf(0), rowOf(1)];
        conditionRows.onConnectorChange('a', 'or');
        await settle();
        expect(rowOf(0)).toBe(first);
        expect(document.querySelectorAll('.condition-or-divider')).toHaveLength(1);
        expect(second.dataset.groupIndex).toBe('1');
        expect(second.classList.contains('shared-builder-row--group-alt')).toBe(true);

        conditionRows.addRule('b');
        expect(rowOf(1)).toBe(second);
        expect(second.querySelector('[data-role="connector-combo"]')).not.toBeNull();
        expect(rowOf(2).querySelector('[data-role="connector-combo"]')).toBeNull();

        conditionRows.removeRule('a');
        expect(rowOf(0)).toBe(second);
        expect(second.dataset.groupIndex).toBe('0');
        expect(document.querySelector('.condition-or-divider')).toBeNull();
        expect(document.getElementById('filter-builder-rows').classList.contains('shared-builder-rows--grouped')).toBe(false);
    });
});

// renderFilterBuilderRows() hidden (superseded) fields

describe('renderFilterBuilderRows() hidden fields', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        // A non-empty catalog reaches the tier-2 population fetch, which needs its state.
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {};
        // Mirrors MediaTableMetadata::filterBuilderCatalog(): the superseded title-grain
        // people fields ship with hidden: true; their replacements do not.
        appState.filterBuilderCatalog = [{
            group: 'title',
            label: 'Title',
            fields: [
                { key: 'title.title', field: 'title', label: 'Title', operators: ['eq'] },
                { key: 'title.actors', field: 'actors', label: 'Actors', operators: ['eq'], hidden: true },
            ],
        }];
    });

    const fieldValues = () => {
        closeColumnPicker();
        document.querySelector('[data-action="open-column"]').click();
        return [...document.querySelectorAll('[data-columns-field]')].map((choice) => choice.dataset.columnsField);
    };

    it('keeps a hidden field out of the field menu', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'title', field: 'title', operator: 'eq', values: ['x'] }),
        ];
        renderFilterBuilderRows();

        expect(fieldValues()).toContain('title.title');
        expect(fieldValues()).not.toContain('title.actors');
    });

    it('offers a hidden field when the rule already selects it, so an old preset still reads', () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'title', field: 'actors', operator: 'eq', values: ['Bruce'] }),
        ];
        renderFilterBuilderRows();

        expect(fieldValues()).toContain('title.actors');
    });
});

// drag-and-drop reorder via the handle
//
// Positive coverage for the row-reorder drag. Only the drag handle is
// draggable="true" and the handlers are delegated on the container; this
// dispatches dragstart on the handle then dragover/drop on a target row.

describe('renderFilterBuilderRows() handle drag reorder', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderCatalog = [];
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'file', field: 'x', operator: 'eq', values: ['a'] }),
            fbNormalizeRule({ source: 'file', field: 'y', operator: 'eq', values: ['b'] }),
            fbNormalizeRule({ source: 'file', field: 'z', operator: 'eq', values: ['c'] }),
        ];
    });

    /** @param {string} type @param {{target?: Element, dataTransfer?: unknown}} [opts] */
    function dragEvent(type, opts = {}) {
        const event = new Event(type, {bubbles: true, cancelable: true});
        if (opts.target) {
            Object.defineProperty(event, 'target', {value: opts.target});
        }
        Object.defineProperty(event, 'dataTransfer', {value: opts.dataTransfer ?? null});
        return event;
    }

    it('moves a row dragged by its handle onto a later row', () => {
        renderFilterBuilderRows();
        const rows = () => [...document.querySelectorAll('#filter-builder-rows .condition-row')];
        expect(rows().length).toBe(3);

        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        expect(handle0.getAttribute('draggable')).toBe('true');
        expect(rows()[0].getAttribute('draggable')).toBe(null);

        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
        handle0.dispatchEvent(dragEvent('dragstart', {target: handle0, dataTransfer: transfer}));
        expect(rows()[0].classList.contains('is-dragging')).toBe(true);

        rows()[2].dispatchEvent(dragEvent('dragover', {target: rows()[2], dataTransfer: transfer}));
        expect(rows()[2].classList.contains('is-drag-over-after')).toBe(true);
        rows()[2].dispatchEvent(dragEvent('drop', {target: rows()[2], dataTransfer: transfer}));

        expect(appState.filterBuilderRules.map((r) => r.field)).toEqual(['y', 'z', 'x']);
        expect(rows().map((row) => row.querySelector('.shared-builder-row-num').textContent)).toEqual(['1', '2', '3']);
        // After the re-render no row carries the dragging/drag-over classes.
        expect(document.querySelector('#filter-builder-rows .is-dragging')).toBeNull();
        expect(document.querySelector('#filter-builder-rows .is-drag-over-after')).toBeNull();
    });

    it('sets transfer data on dragstart so Firefox starts the drag', () => {
        // Firefox refuses to begin a drag when dragstart sets no transfer data.
        // Without this the handle drag does nothing at all there, which reads
        // exactly like the bug the handle rewrite was meant to fix.
        renderFilterBuilderRows();
        const rows = [...document.querySelectorAll('#filter-builder-rows .condition-row')];
        const handle1 = /** @type {HTMLElement} */ (rows[1].querySelector('.shared-builder-drag-handle'));
        /** @type {[string, string][]} */
        const set = [];
        const transfer = {effectAllowed: '', dropEffect: '', setData(type, value) { set.push([type, value]); }};

        handle1.dispatchEvent(dragEvent('dragstart', {target: handle1, dataTransfer: transfer}));

        expect(transfer.effectAllowed).toBe('move');
        expect(set).toEqual([['text/plain', '1']]);
        expect(rows[1].classList.contains('is-dragging')).toBe(true);
    });

    it('does not reorder when dragend fires without a drop on a row', () => {
        renderFilterBuilderRows();
        const rows = () => [...document.querySelectorAll('#filter-builder-rows .condition-row')];
        const before = appState.filterBuilderRules.map((r) => r.field);
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};

        handle0.dispatchEvent(dragEvent('dragstart', {target: handle0, dataTransfer: transfer}));
        handle0.dispatchEvent(dragEvent('dragend', {target: handle0}));

        expect(appState.filterBuilderRules.map((r) => r.field)).toEqual(before);
        expect(document.querySelector('#filter-builder-rows .is-dragging')).toBeNull();
    });
});

/**
 * The option values a mounted Track combobox lists, read from its menu after opening it.
 *
 * @param {Element} container
 * @returns {string[]}
 */
function trackOptionValues(container) {
    const input = container.querySelector('input');
    input.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
    input.click();
    input.focus();
    return Array.from(document.querySelectorAll('.combobox-option')).map((option) => option.dataset.value);
}
