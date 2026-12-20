/**
 * Tests for table-layout.js: selectors, pinning, the table's width, and the column widths the
 * canvas grid draws at.
 *
 * Mirrors: web/assets/js/app/table-layout.js
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {readFileSync, readdirSync} from 'node:fs';
import path from 'node:path';
import {
    applySoftMinimumWidths,
    applyPinnedColumnOffsets,
    escapeAttributeSelector,
    fitAllColumnsToContent,
    fitColumnToResidentRows,
    fitColumnsAtOpen,
    initMediaTableHeaderInteractions,
    keepTableScroll,
    restoreTableScroll,
    updateTableWidth,
} from 'app/table-layout';
import {appState} from 'app/state';
import {getMediaGrid} from 'app/media-grid';

vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: vi.fn(() => null)}));

describe('keeping the vertical position across a fetch', () => {
    const shell = () => document.querySelector('[data-table-scroll]');

    beforeEach(() => {
        document.body.innerHTML = '<div id="media-table-wrapper"><div data-table-scroll></div></div>';
        appState._tablePerfRequestSeq = 4;
    });

    it('restores it on the swap of the fetch it was kept for, once', () => {
        shell().scrollTop = 500;
        keepTableScroll();
        appState._tablePerfRequestSeq = 5;
        shell().scrollTop = 0;
        restoreTableScroll();
        expect(shell().scrollTop).toBe(500);
        shell().scrollTop = 0;
        restoreTableScroll();
        expect(shell().scrollTop).toBe(0);
    });

    it('gives it up when another fetch came between', () => {
        shell().scrollTop = 500;
        keepTableScroll();
        appState._tablePerfRequestSeq = 6;
        shell().scrollTop = 0;
        restoreTableScroll();
        expect(shell().scrollTop).toBe(0);
    });
});

describe('column widths before a catalog fetch', () => {
    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('restores a missing width from the rendered column default', () => {
        appState.columnMetadata = [];
        document.body.innerHTML = '<div id="media-table-wrapper"><table class="media-table"><colgroup><col data-column-key="file.filename" data-default-width="210px"></colgroup></table></div>';
        applySoftMinimumWidths();
        expect(document.querySelector('col').style.width).toBe('210px');
        document.querySelector('col').style.width = '100px';
        applySoftMinimumWidths();
        expect(document.querySelector('col').style.width).toBe('100px');
    });

    it('follows a drag below the rendered default and keeps the hard floor', () => {
        vi.useFakeTimers();
        appState.columnMetadata = [];
        appState.temporaryColumnWidths = {};
        document.body.innerHTML = '<div id="media-table-wrapper"><table class="media-table" data-header-interactions-bound="0"><colgroup><col data-column-key="file.filename" data-default-width="210px" style="width:210px"></colgroup><thead><tr><th data-column-key="file.filename"><span class="media-table-resize-handle"></span></th></tr></thead></table></div>';
        const header = document.querySelector('th');
        vi.spyOn(header, 'getBoundingClientRect').mockReturnValue({width: 210});
        initMediaTableHeaderInteractions();
        document.querySelector('.media-table-resize-handle').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, clientX: 210, button: 0}));
        document.dispatchEvent(new MouseEvent('mousemove', {clientX: 150}));
        vi.advanceTimersByTime(1);
        expect(appState.temporaryColumnWidths['file.filename']).toBe('150px');
        document.dispatchEvent(new MouseEvent('mousemove', {clientX: -200}));
        vi.advanceTimersByTime(1);
        expect(appState.temporaryColumnWidths['file.filename']).toBe('25px');
        document.dispatchEvent(new MouseEvent('mouseup'));
    });
});

describe('escapeAttributeSelector()', () => {
    it('returns empty string for empty input', () => {
        expect(escapeAttributeSelector('')).toBe('');
    });

    it('passes through normal strings', () => {
        expect(escapeAttributeSelector('file.filename')).toBe('file.filename');
    });

    it('escapes backslashes', () => {
        expect(escapeAttributeSelector('path\\to')).toBe('path\\\\to');
    });

    it('escapes double quotes', () => {
        expect(escapeAttributeSelector('say "hello"')).toBe('say \\"hello\\"');
    });

    it('escapes both backslashes and quotes', () => {
        const result = escapeAttributeSelector('C:\\"quoted"\\path');
        expect(result).toBe('C:\\\\\\"quoted\\"\\\\path');
    });

    it('handles null gracefully', () => {
        expect(escapeAttributeSelector(null)).toBe('');
    });

    it('handles undefined gracefully', () => {
        expect(escapeAttributeSelector(undefined)).toBe('');
    });
});

describe('applyPinnedColumnOffsets()', () => {
    /** @param {string[]} pinnedKeys */
    function buildTable(pinnedKeys) {
        document.body.innerHTML = `
            <div id="media-table-wrapper">
                <table class="media-table">
                    <thead>
                        <tr>
                            <th data-col-type="select"></th>
                            <th data-column-key="colA" data-pinned="${pinnedKeys.includes('colA') ? '1' : '0'}"></th>
                            <th data-column-key="colB" data-pinned="${pinnedKeys.includes('colB') ? '1' : '0'}"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="media-row" id="rowA">
                            <td data-column-key="colA"></td>
                            <td data-column-key="colB"></td>
                        </tr>
                        <tr class="media-row" id="rowB">
                            <td data-column-key="colA"></td>
                            <td data-column-key="colB"></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        `;
    }

    /** @param {string} rowId @param {string} columnKey */
    function cell(rowId, columnKey) {
        return document.querySelector(`#${rowId} [data-column-key="${columnKey}"]`);
    }

    beforeEach(() => {
        // _lastPinnedKeys persists on the shared appState fixture across tests.
        delete window.appState._lastPinnedKeys;
    });

    it('applies pinned styling to every cell of a pinned column', () => {
        buildTable(['colA']);
        applyPinnedColumnOffsets();

        expect(cell('rowA', 'colA').classList.contains('is-pinned-col')).toBe(true);
        expect(cell('rowB', 'colA').classList.contains('is-pinned-col')).toBe(true);
        expect(cell('rowA', 'colB').classList.contains('is-pinned-col')).toBe(false);
        expect(cell('rowB', 'colB').classList.contains('is-pinned-col')).toBe(false);
    });

    // The table options menu's Pinned Columns. The server also stops emitting data-pinned
    // when it is off, so in a real page there would be no pinned set to find; this covers the
    // header scan the early return saves.
    it('does nothing when pinned columns are turned off', () => {
        buildTable(['colA']);
        document.getElementById('media-table-wrapper').setAttribute('data-pinned-columns', '0');

        applyPinnedColumnOffsets();

        expect(cell('rowA', 'colA').classList.contains('is-pinned-col')).toBe(false);
        expect(cell('rowB', 'colA').classList.contains('is-pinned-col')).toBe(false);
        expect(cell('rowA', 'colA').style.left).toBe('');
    });

    it('sweeps both columns when the pinned column set changes', () => {
        buildTable(['colA']);
        applyPinnedColumnOffsets();

        document.querySelector('th[data-column-key="colA"]').setAttribute('data-pinned', '0');
        document.querySelector('th[data-column-key="colB"]').setAttribute('data-pinned', '1');
        applyPinnedColumnOffsets();

        expect(cell('rowA', 'colA').classList.contains('is-pinned-col')).toBe(false);
        expect(cell('rowA', 'colB').classList.contains('is-pinned-col')).toBe(true);
        expect(cell('rowB', 'colB').classList.contains('is-pinned-col')).toBe(true);
    });

    it('marks the select header when the first data column is pinned', () => {
        buildTable(['colA']);
        applyPinnedColumnOffsets();

        expect(document.querySelector('th[data-col-type="select"]').classList.contains('is-before-pinned')).toBe(true);
    });

    it('leaves the select header unmarked when only a later column is pinned', () => {
        buildTable(['colB']);
        applyPinnedColumnOffsets();

        expect(document.querySelector('th[data-col-type="select"]').classList.contains('is-before-pinned')).toBe(false);
    });

    it('unmarks the select header when the first data column is unpinned', () => {
        buildTable(['colA']);
        applyPinnedColumnOffsets();

        document.querySelector('th[data-column-key="colA"]').removeAttribute('data-pinned');
        document.querySelector('th[data-column-key="colB"]').setAttribute('data-pinned', '1');
        applyPinnedColumnOffsets();

        expect(document.querySelector('th[data-col-type="select"]').classList.contains('is-before-pinned')).toBe(false);
    });

    // An Auto column narrowed by the window is a fraction of a pixel wide, which offsetWidth
    // rounds, so a next pinned column placed from it left a seam or an overlap.
    it('places a pinned column at the drawn width of those before it, fractions kept', () => {
        buildTable(['colA', 'colB']);
        const header = (/** @type {string} */ selector) => /** @type {HTMLElement} */ (document.querySelector(selector));
        for (const [selector, width] of [['th[data-col-type="select"]', 32], ['th[data-column-key="colA"]', 322.5]]) {
            const th = header(selector);
            Object.defineProperty(th, 'offsetWidth', {configurable: true, value: Math.round(width)});
            th.getBoundingClientRect = () => new DOMRect(0, 0, width, 30);
        }

        applyPinnedColumnOffsets();

        expect(header('th[data-column-key="colA"]').style.left).toBe('32px');
        expect(header('th[data-column-key="colB"]').style.left).toBe('354.5px');
    });

    it('is a no-op when no columns are pinned', () => {
        buildTable([]);
        expect(() => applyPinnedColumnOffsets()).not.toThrow();
        expect(cell('rowA', 'colA').classList.contains('is-pinned-col')).toBe(false);
        expect(cell('rowB', 'colA').classList.contains('is-pinned-col')).toBe(false);
    });
});

describe('the table width', () => {
    /**
     * @param {{autoWidth?: number, autoMaximum?: number, fitWidth?: number}} options
     */
    function buildAdaptiveTable({autoWidth = 90, autoMaximum = 220, fitWidth = 90} = {}) {
        document.body.innerHTML = `
            <div id="media-table-wrapper">
                <table class="media-table">
                    <colgroup>
                        <col data-column-key="auto" data-width-mode="auto"
                             data-auto-max-width="${autoMaximum}px" style="width:${autoWidth}px">
                        <col data-column-key="fit" data-width-mode="fit-content" style="width:${fitWidth}px">
                        <col data-column-key="fixed" style="width:90px">
                    </colgroup>
                    <thead>
                        <tr>
                            <th data-col-type="select"></th>
                            <th data-column-key="auto"><span class="media-table-header-label">Auto</span></th>
                            <th data-column-key="fit"><span class="media-table-header-label">Fit</span></th>
                            <th data-column-key="fixed"><span class="media-table-header-label">Fixed</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr id="adaptive-row">
                            <td data-column-key="auto"><div class="vc">Auto value</div></td>
                            <td data-column-key="fit"><div class="vc">Fit value</div></td>
                            <td data-column-key="fixed"><div class="vc">Fixed value</div></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        `;

        return {
            autoCol: document.querySelector('col[data-column-key="auto"]'),
            fitCol: document.querySelector('col[data-column-key="fit"]'),
            fixedCol: document.querySelector('col[data-column-key="fixed"]'),
            row: document.getElementById('adaptive-row'),
            autoValue: document.querySelector('td[data-column-key="auto"] .vc'),
            fitValue: document.querySelector('td[data-column-key="fit"] .vc'),
            fixedValue: document.querySelector('td[data-column-key="fixed"] .vc'),
        };
    }

    beforeEach(() => {
        window.appState.temporaryColumnWidths = {};
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('gives the leftmost Auto column the slack of the container and keeps its base width', () => {
        const table = buildAdaptiveTable();
        Object.defineProperty(table.autoCol.closest('table').parentElement, 'clientWidth', {
            configurable: true,
            value: 600,
        });

        updateTableWidth();

        expect(table.autoCol.dataset.adaptiveBaseWidth).toBe('90');
        expect(table.autoCol.style.width).toBe('420px');
    });

    it('narrows the leftmost Auto column, down to its heading, before the table scrolls sideways', () => {
        const table = buildAdaptiveTable({autoWidth: 300});
        const tableEl = table.autoCol.closest('table');
        const label = tableEl.querySelector('th[data-column-key="auto"] .media-table-header-label');
        label.parentElement.style.padding = '0';
        Object.defineProperty(label, 'scrollWidth', {configurable: true, value: 120});

        // 300 + 90 + 90 is 80 wider than the container, which the Auto column gives back.
        updateTableWidth({containerWidth: 400, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('220px');
        expect(tableEl.style.width).toBe('400px');
        expect(table.autoCol.dataset.adaptiveBaseWidth).toBe('300');

        // Down to its heading it still fits a container of 300.
        updateTableWidth({containerWidth: 300, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('120px');
        expect(tableEl.style.width).toBe('300px');

        // In a narrower container the table scrolls anyway, so the column keeps its width.
        updateTableWidth({containerWidth: 250, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('300px');
        expect(tableEl.style.width).toBe('480px');

        // With room again it takes its whole width back, and the slack.
        updateTableWidth({containerWidth: 600, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('420px');
    });

    it('keeps the room of the padding and a sort arrow in the heading it narrows to', () => {
        const table = buildAdaptiveTable({autoWidth: 300});
        const th = table.autoCol.closest('table').querySelector('th[data-column-key="auto"]');
        th.classList.add('is-sortable', 'is-sorted-asc');
        th.style.paddingLeft = '8px';
        th.style.paddingRight = '8px';
        th.insertAdjacentHTML('beforeend', '<span class="media-table-sort-indicator" style="margin-left:6px"></span>');
        Object.defineProperty(th.querySelector('.media-table-header-label'), 'scrollWidth', {configurable: true, value: 120});
        th.querySelector('.media-table-sort-indicator').getBoundingClientRect = () => ({width: 12, height: 0, top: 0, left: 0, right: 12, bottom: 0, x: 0, y: 0, toJSON() {}});

        updateTableWidth({containerWidth: 334, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('154px');

        updateTableWidth({containerWidth: 333, selectWidth: 0, windowWidth: 1920});
        expect(table.autoCol.style.width).toBe('300px');
    });

    it('never narrows a column whose width the person set', () => {
        const table = buildAdaptiveTable({autoWidth: 300});
        window.appState.temporaryColumnWidths = {auto: '300px'};

        updateTableWidth({containerWidth: 400, selectWidth: 0, windowWidth: 1920});

        expect(table.autoCol.style.width).toBe('300px');
        expect(table.autoCol.closest('table').style.width).toBe('480px');
    });

    it('widens an Auto column to its whole heading, sort arrow included, when the column is sorted', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper">
                <table class="media-table">
                    <colgroup>
                        <col data-column-key="name" data-width-mode="auto" style="width:200px">
                        <col data-column-key="size" data-width-mode="auto" style="width:90px">
                    </colgroup>
                    <thead><tr>
                        <th data-column-key="name" style="padding:0"><span class="media-table-header-label">Name</span></th>
                        <th data-column-key="size" style="padding:0 8px"><span class="media-table-header-label">File Size</span></th>
                    </tr></thead>
                </table>
            </div>`;
        const size = document.querySelector('col[data-column-key="size"]');
        const th = document.querySelector('th[data-column-key="size"]');
        Object.defineProperty(th.querySelector('.media-table-header-label'), 'scrollWidth', {configurable: true, value: 70});
        Object.defineProperty(document.querySelector('th[data-column-key="name"] .media-table-header-label'), 'scrollWidth', {configurable: true, value: 40});

        // Unsorted, the heading needs 86 pixels, which 90 holds.
        updateTableWidth({containerWidth: 290, selectWidth: 0, windowWidth: 1920});
        expect(size.style.width).toBe('90px');

        // Sorted, its arrow needs 18 more, so the column takes 104 and the name gives the room.
        th.classList.add('is-sortable', 'is-sorted-desc');
        th.insertAdjacentHTML('beforeend', '<span class="media-table-sort-indicator" style="margin-left:6px"></span>');
        th.querySelector('.media-table-sort-indicator').getBoundingClientRect = () => ({width: 12, height: 0, top: 0, left: 0, right: 12, bottom: 0, x: 0, y: 0, toJSON() {}});
        updateTableWidth({containerWidth: 290, selectWidth: 0, windowWidth: 1920});
        expect(size.style.width).toBe('104px');
        expect(document.querySelector('col[data-column-key="name"]').style.width).toBe('186px');
        expect(size.dataset.adaptiveBaseWidth).toBe('90');
    });

    it('stops the table the grid\'s end gap short of the container, so the strip after the last column shows', () => {
        const table = buildAdaptiveTable();
        const tableEl = table.autoCol.closest('table');
        tableEl.parentElement.style.setProperty('--media-grid-end-gap', '10px');
        Object.defineProperty(tableEl.parentElement, 'clientWidth', {configurable: true, value: 600});

        updateTableWidth();

        expect(table.autoCol.style.width).toBe('410px');
        expect(tableEl.style.width).toBe('590px');
    });

    it('reports col widths as rendered only where nothing spreads slack across them', () => {
        const table = buildAdaptiveTable();
        const container = table.autoCol.closest('table').parentElement;
        table.autoCol.removeAttribute('data-width-mode');

        Object.defineProperty(container, 'clientWidth', {configurable: true, value: 1000});
        expect(updateTableWidth()).toBe(false);

        Object.defineProperty(container, 'clientWidth', {configurable: true, value: 100});
        expect(updateTableWidth()).toBe(true);

        table.autoCol.setAttribute('data-width-mode', 'auto');
        Object.defineProperty(container, 'clientWidth', {configurable: true, value: 1000});
        expect(updateTableWidth()).toBe(true);
    });

    it('leaves a table with no columns to the stylesheet', () => {
        document.body.innerHTML = '<div id="media-table-wrapper"><div><table class="media-table media-table--posters"><colgroup><col class="col-select"></colgroup></table></div></div>';
        const table = document.querySelector('table');
        Object.defineProperty(table.parentElement, 'clientWidth', {configurable: true, value: 600});
        table.querySelector('col').style.width = '32px';

        expect(updateTableWidth({containerWidth: 600, selectWidth: 32})).toBe(false);
        expect(table.style.width).toBe('');
    });

    it('refreshes table width once a window resize settles', () => {
        vi.useFakeTimers();
        const table = buildAdaptiveTable();
        const tableEl = table.autoCol.closest('table');
        Object.defineProperty(tableEl.parentElement, 'clientWidth', {
            configurable: true,
            value: 600,
        });

        window.dispatchEvent(new Event('resize'));
        vi.advanceTimersByTime(149);
        expect(tableEl.style.width).toBe('');
        vi.advanceTimersByTime(1);
        // 600px container − 270px of columns = 330px slack onto the auto column.
        expect(table.autoCol.style.width).toBe('420px');
        expect(tableEl.style.width).toBe('600px');
    });
});

describe('the Auto columns and the window\'s width', () => {
    /** Track Inventory's fourteen fixed widths after its Filename and Title. */
    const trackInventoryFixed = [80, 80, 100, 80, 80, 100, 110, 100, 130, 120, 150, 140, 100, 110];

    /**
     * Track Inventory at the bases a fit measured: a pinned Auto Filename of 840, a pinned Auto
     * Title of 253, then fourteen fixed columns.
     */
    function mountTrackInventory() {
        appState.temporaryColumnWidths = {};
        document.body.innerHTML = '<div id="media-table-wrapper"><div><table class="media-table"><colgroup>'
            + '<col data-column-key="file.filename" data-width-mode="auto" data-adaptive-base-width="840" style="width:840px">'
            + '<col data-column-key="title.title" data-width-mode="auto" data-adaptive-base-width="253" style="width:253px">'
            + trackInventoryFixed.map((width, index) => `<col data-column-key="fixed.${index}" style="width:${width}px">`).join('')
            + '</colgroup><thead><tr><th data-col-type="select"></th><th data-column-key="file.filename" data-pinned="1"></th>'
            + '<th data-column-key="title.title" data-pinned="1"></th>'
            + trackInventoryFixed.map((width, index) => `<th data-column-key="fixed.${index}"></th>`).join('')
            + '</tr></thead></table></div></div>';
        return document.querySelector('table');
    }

    /**
     * A wide Auto filename, a narrow Auto column, a 150 px Auto column, a Fit Content column, a
     * fixed one, and an Auto column sized by hand.
     */
    function mountMixed() {
        appState.temporaryColumnWidths = {'video.codec': '400px'};
        document.body.innerHTML = '<div id="media-table-wrapper"><div><table class="media-table"><colgroup>'
            + '<col data-column-key="file.filename" data-width-mode="auto" data-adaptive-base-width="600" style="width:600px">'
            + '<col data-column-key="file.file_extension" data-width-mode="auto" data-adaptive-base-width="120" style="width:120px">'
            + '<col data-column-key="file.file_size" data-width-mode="auto" data-adaptive-base-width="150" style="width:150px">'
            + '<col data-column-key="audio.title" data-width-mode="fit-content" style="width:400px">'
            + '<col data-column-key="general.duration" style="width:300px">'
            + '<col data-column-key="video.codec" data-width-mode="auto" style="width:400px">'
            + '</colgroup><thead><tr><th data-col-type="select"></th><th data-column-key="file.filename"></th><th data-column-key="file.file_extension"></th>'
            + '<th data-column-key="file.file_size"></th><th data-column-key="audio.title"></th><th data-column-key="general.duration"></th>'
            + '<th data-column-key="video.codec"></th></tr></thead></table></div></div>';
        return document.querySelector('table');
    }

    const widthOf = (table, key) => parseFloat(table.querySelector(`col[data-column-key="${key}"]`).style.width);
    const fixedTotal = trackInventoryFixed.reduce((sum, width) => sum + width, 0);

    afterEach(() => {
        appState.temporaryColumnWidths = {};
        delete window.appState._lastPinnedKeys;
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('keeps Filename and Title at their bases on an 1808 px window and lets the table scroll sideways', () => {
        const table = mountTrackInventory();
        updateTableWidth({containerWidth: 1759, selectWidth: 32, windowWidth: 1808});
        expect(widthOf(table, 'file.filename')).toBe(840);
        expect(widthOf(table, 'title.title')).toBe(253);
        expect(fixedTotal).toBe(1480);
        expect(table.style.width).toBe(`${32 + 840 + 253 + 1480}px`);
        expect(parseFloat(table.style.width)).toBeGreaterThan(1759);
    });

    it('scales the Auto columns alone at 1440 px', () => {
        const table = mountTrackInventory();
        updateTableWidth({containerWidth: 1391, selectWidth: 32, windowWidth: 1440});
        expect(widthOf(table, 'file.filename')).toBeCloseTo(840 - 690 * 0.75 * 160 / 880, 2);
        expect(widthOf(table, 'title.title')).toBeCloseTo(253 - 103 * 0.75 * 160 / 880, 2);
        trackInventoryFixed.forEach((width, index) => expect(widthOf(table, `fixed.${index}`)).toBe(width));
        expect(table.querySelector('col[data-column-key="file.filename"]').dataset.adaptiveBaseWidth).toBe('840');
    });

    it('scales the Auto columns alone at 720 px, and the pinned offsets follow', () => {
        const table = mountTrackInventory();
        updateTableWidth({containerWidth: 671, selectWidth: 32, windowWidth: 720});
        expect(widthOf(table, 'file.filename')).toBe(322.5);
        expect(widthOf(table, 'title.title')).toBe(175.75);
        trackInventoryFixed.forEach((width, index) => expect(widthOf(table, `fixed.${index}`)).toBe(width));
        expect(table.style.width).toBe(`${32 + 322.5 + 175.75 + 1480}px`);
        applyPinnedColumnOffsets(32);
        expect(table.querySelector('th[data-column-key="title.title"]').style.left).toBe(`${32 + 322.5}px`);
    });

    it('keeps a 150 px Auto column, a Fit Content column, a fixed one, and a hand width at 720 px', () => {
        const table = mountMixed();
        updateTableWidth({containerWidth: 671, selectWidth: 0, windowWidth: 720});
        expect(widthOf(table, 'file.filename')).toBe(262.5);
        expect(widthOf(table, 'file.file_extension')).toBe(120);
        expect(widthOf(table, 'file.file_size')).toBe(150);
        expect(widthOf(table, 'audio.title')).toBe(400);
        expect(widthOf(table, 'general.duration')).toBe(300);
        expect(widthOf(table, 'video.codec')).toBe(400);
    });

    it('gives the leftmost Auto column, at its scaled width, the room the columns leave', () => {
        const table = mountMixed();
        table.querySelector('col[data-column-key="audio.title"]').style.width = '40px';
        table.querySelector('col[data-column-key="general.duration"]').style.width = '30px';
        appState.temporaryColumnWidths = {'video.codec': '40px'};
        table.querySelector('col[data-column-key="video.codec"]').style.width = '40px';
        // 600 scales to 262.5 at 720, so 262.5 + 120 + 150 + 40 + 30 + 40 leaves 1000 − 642.5.
        updateTableWidth({containerWidth: 1000, selectWidth: 0, windowWidth: 720});
        expect(widthOf(table, 'file.filename')).toBe(262.5 + 1000 - 642.5);
        expect(widthOf(table, 'file.file_extension')).toBe(120);
        expect(table.style.width).toBe('1000px');
    });

    it('gives the width back as the window widens', () => {
        const table = mountTrackInventory();
        updateTableWidth({containerWidth: 671, selectWidth: 32, windowWidth: 720});
        updateTableWidth({containerWidth: 1551, selectWidth: 32, windowWidth: 1600});
        expect(widthOf(table, 'file.filename')).toBe(840);
        expect(widthOf(table, 'title.title')).toBe(253);
    });

    it('never narrows an Auto column below the width a fit measured for its cells', () => {
        // Subtitle Format fitted to "VobSub | ASS | VobSub" is 171 wide, and a 1200 px window
        // would scale it to 163.84 and cut the last track.
        const table = mountTrackInventory();
        table.querySelector('col[data-column-key="title.title"]').dataset.fittedWidth = '253';
        updateTableWidth({containerWidth: 1151, selectWidth: 32, windowWidth: 1200});
        expect(widthOf(table, 'title.title')).toBe(253);
        expect(widthOf(table, 'file.filename')).toBeCloseTo(840 - 690 * 0.75 * 400 / 880, 2);

        // Where the columns are a little wider than the container, the leftmost Auto column
        // gives width back only down to the width its cells need.
        const mixed = mountMixed();
        mixed.querySelector('col[data-column-key="file.filename"]').dataset.fittedWidth = '600';
        updateTableWidth({containerWidth: 1900, selectWidth: 0, windowWidth: 1600});
        expect(widthOf(mixed, 'file.filename')).toBe(600);
    });

    it('scales on a window resize without measuring a cell', () => {
        vi.useFakeTimers();
        vi.stubGlobal('innerWidth', 720);
        const table = mountTrackInventory();
        Object.defineProperty(table.parentElement, 'clientWidth', {configurable: true, value: 671});
        const grid = {table, fitWidth: vi.fn(() => 0), columnsChanged: vi.fn()};
        vi.mocked(getMediaGrid).mockReturnValue(/** @type {any} */ (grid));
        window.dispatchEvent(new Event('resize'));
        vi.advanceTimersByTime(150);
        expect(widthOf(table, 'file.filename')).toBe(322.5);
        expect(grid.fitWidth).not.toHaveBeenCalled();
        vi.mocked(getMediaGrid).mockReturnValue(null);
    });
});

describe('column widths on the canvas grid', () => {
    /** A canvas grid's header with two auto columns, and a grid that fits them to 140 and 61. */
    function mountCanvas() {
        appState.temporaryColumnWidths = {};
        document.body.innerHTML = '<div id="media-table-wrapper" data-auto-expand-columns="1"><div class="virtual-table-shell" data-grid="canvas">'
            + '<table class="media-table" data-header-interactions-bound="0"><colgroup><col class="col-select">'
            + '<col data-column-key="file.filename" data-width-mode="auto" data-default-width="460px" style="width:460px">'
            + '<col data-column-key="file.file_size" data-width-mode="auto" data-default-width="90px" style="width:90px"></colgroup>'
            + '<thead><tr><th data-col-type="select"></th><th data-column-key="file.filename"><span class="media-table-header-label">Name</span><span class="media-table-resize-handle"></span></th>'
            + '<th data-column-key="file.file_size"><span class="media-table-header-label">Size</span><span class="media-table-resize-handle"></span></th></tr></thead></table></div></div>';
        const table = document.querySelector('table');
        const fits = {'file.filename': 140, 'file.file_size': 61};
        const grid = {table, fitWidth: vi.fn((key) => fits[key] ?? 0), columnsChanged: vi.fn(), onFolderValues: vi.fn(() => () => {}), onRows: vi.fn(() => () => {}), onReplace: vi.fn(() => () => {})};
        vi.mocked(getMediaGrid).mockReturnValue(/** @type {any} */ (grid));
        return {table, grid};
    }

    beforeEach(() => {
        // A window at full width draws every Auto column at its base.
        vi.stubGlobal('innerWidth', 1600);
    });

    afterEach(() => {
        vi.mocked(getMediaGrid).mockReturnValue(null);
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('fits a column to the rows the grid draws and redraws its columns at once', () => {
        const {table, grid} = mountCanvas();
        expect(fitColumnToResidentRows('file.filename')).toBe(140);
        expect(grid.fitWidth).toHaveBeenCalledWith('file.filename');
        expect(appState.temporaryColumnWidths['file.filename']).toBe('140px');
        expect(table.querySelector('col[data-column-key="file.filename"]').style.width).toBe('140px');
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
    });

    it('fits every column with one redraw', () => {
        const {table, grid} = mountCanvas();
        expect(fitAllColumnsToContent()).toBe(2);
        expect(appState.temporaryColumnWidths).toEqual({'file.filename': '140px', 'file.file_size': '61px'});
        expect(table.querySelector('col[data-column-key="file.file_size"]').style.width).toBe('61px');
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
    });

    it('redraws the grid on each step of a drag', () => {
        vi.useFakeTimers();
        const {grid} = mountCanvas();
        initMediaTableHeaderInteractions();
        const header = document.querySelector('th[data-column-key="file.file_size"]');
        vi.spyOn(header, 'getBoundingClientRect').mockReturnValue(/** @type {any} */ ({width: 90}));
        header.querySelector('.media-table-resize-handle').dispatchEvent(new MouseEvent('mousedown', {bubbles: true, clientX: 300, button: 0}));
        document.dispatchEvent(new MouseEvent('mousemove', {clientX: 340}));
        vi.advanceTimersByTime(1);
        expect(appState.temporaryColumnWidths['file.file_size']).toBe('130px');
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
        document.dispatchEvent(new MouseEvent('mouseup'));
    });

    it('fits nothing when the grid draws another table', () => {
        const {grid} = mountCanvas();
        grid.table = document.createElement('table');
        fitColumnToResidentRows('file.filename');
        expect(grid.fitWidth).not.toHaveBeenCalled();
        expect(grid.columnsChanged).not.toHaveBeenCalled();
    });

    /** The canvas header with a capped Auto column, a Fit Content column and a fixed one. */
    function mountForOpen(autoExpand) {
        const {table, grid} = mountCanvas();
        document.getElementById('media-table-wrapper').dataset.autoExpandColumns = autoExpand ? '1' : '0';
        table.querySelector('col[data-column-key="file.file_size"]').setAttribute('data-auto-max-width', '50');
        table.querySelector('colgroup').insertAdjacentHTML('beforeend', '<col data-column-key="audio.title" data-width-mode="fit-content" style="width:380px"><col data-column-key="video.format" style="width:90px">');
        table.querySelector('thead tr').insertAdjacentHTML('beforeend', '<th data-column-key="audio.title"></th><th data-column-key="video.format"></th>');
        const fits = {'file.filename': 140, 'file.file_size': 61, 'audio.title': 900, 'video.format': 300};
        grid.fitWidth = vi.fn((key) => fits[key] ?? 0);
        return {table, grid};
    }

    const widthOf = (table, key) => table.querySelector(`col[data-column-key="${key}"]`).style.width;

    it('opens at the configured widths while Auto-Expand Columns is off', () => {
        const {table, grid} = mountForOpen(false);
        fitColumnsAtOpen(/** @type {any} */ (grid));
        expect(widthOf(table, 'file.filename')).toBe('460px');
        expect(grid.fitWidth).not.toHaveBeenCalled();
        expect(grid.columnsChanged).not.toHaveBeenCalled();
    });

    it('fits Auto columns up to their maximum and Fit Content columns in full, once, while it is on', () => {
        const {table, grid} = mountForOpen(true);
        fitColumnsAtOpen(/** @type {any} */ (grid));
        expect(widthOf(table, 'file.filename')).toBe('140px');
        expect(widthOf(table, 'file.file_size')).toBe('50px');
        expect(widthOf(table, 'audio.title')).toBe('900px');
        expect(widthOf(table, 'video.format')).toBe('90px');
        expect(appState.temporaryColumnWidths).toEqual({});
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
        expect(performance.getEntriesByName('media-grid-fit-at-open').length).toBeGreaterThan(0);
    });

    it('fits again, as Fit Column to Content measures, once fonts that were loading at open have loaded', async () => {
        const {table, grid} = mountForOpen(true);
        grid.destroyed = false;
        grid.restyle = vi.fn();
        /** @type {() => void} */
        let loaded = () => {};
        const fonts = {status: 'loading', ready: new Promise((resolve) => {
            loaded = resolve;
        })};
        Object.defineProperty(document, 'fonts', {value: fonts, configurable: true});
        try {
            fitColumnsAtOpen(/** @type {any} */ (grid));
            expect(widthOf(table, 'audio.title')).toBe('900px');

            // A mark of the icon font measures narrower in the font it falls back on, so each
            // track's mark of a cell with three tracks lost room at open.
            const loadedFits = {'file.filename': 150, 'file.file_size': 61, 'audio.title': 930, 'video.format': 300};
            grid.fitWidth = vi.fn((key) => loadedFits[key] ?? 0);
            appState.temporaryColumnWidths = {'file.filename': '333px'};
            fonts.status = 'loaded';
            loaded();
            await fonts.ready;
            await Promise.resolve();

            expect(grid.restyle).toHaveBeenCalledTimes(1);
            expect(widthOf(table, 'audio.title')).toBe('930px');
            expect(widthOf(table, 'file.filename')).toBe('140px');
            expect(grid.columnsChanged).toHaveBeenCalledTimes(2);
        } finally {
            delete (/** @type {any} */ (document)).fonts;
        }
    });

    it('widens its columns to every row it holds once a part of a font that loads later has loaded', () => {
        const {table, grid, list} = mountTree(true);
        grid.listMode = false;
        grid.signal = new AbortController().signal;
        const fonts = new EventTarget();
        Object.defineProperty(fonts, 'status', {value: 'loaded'});
        Object.defineProperty(document, 'fonts', {value: fonts, configurable: true});
        try {
            const held = [{kind: 'file', id: 1}];
            grid.heldRows = () => held.values();
            fitColumnsAtOpen(grid);
            list(held);
            expect(widthOf(table, 'audio.title')).toBe('380px');

            // The Cyrillic letters of a name measured in the fallback font until their part of
            // IBM Plex Sans loaded, and the grid measured the cell again.
            grid.columns = [{key: 'file.filename', width: 520}, {key: 'file.file_size', width: 90}, {key: 'audio.title', width: 380}, {key: 'video.format', width: 90}];
            grid.fitWidth = vi.fn((key, rows) => (rows === undefined || rows.length === 0 ? 0 : key === 'audio.title' ? 410 : 0));
            fonts.dispatchEvent(new Event('loadingdone'));
            expect(grid.fitWidth).toHaveBeenCalledWith('audio.title', held);
            expect(widthOf(table, 'audio.title')).toBe('410px');
        } finally {
            delete (/** @type {any} */ (document)).fonts;
        }
    });

    it('keeps a width the session set by hand', () => {
        const {table, grid} = mountForOpen(true);
        appState.temporaryColumnWidths = {'file.filename': '333px'};
        table.querySelector('col[data-column-key="file.filename"]').style.width = '333px';
        fitColumnsAtOpen(/** @type {any} */ (grid));
        expect(widthOf(table, 'file.filename')).toBe('333px');
        expect(grid.fitWidth).not.toHaveBeenCalledWith('file.filename');
    });

    it('leaves a column whose cells the grid holds none of at its width, in every fit', () => {
        const {table, grid} = mountForOpen(true);
        grid.fitWidth = vi.fn((key) => (key === 'file.filename' ? 140 : 0));
        fitColumnsAtOpen(/** @type {any} */ (grid));
        expect(widthOf(table, 'file.filename')).toBe('140px');
        expect(widthOf(table, 'file.file_size')).toBe('90px');
        expect(widthOf(table, 'audio.title')).toBe('380px');
        expect(fitColumnToResidentRows('file.file_size')).toBe(0);
        expect(widthOf(table, 'file.file_size')).toBe('90px');
        expect(fitAllColumnsToContent()).toBe(1);
        expect(appState.temporaryColumnWidths).toEqual({'file.filename': '140px'});
    });

    /** A tree view's grid that opens with folders alone, then lists a folder's files. */
    function mountTree(autoExpand) {
        const {table, grid} = mountForOpen(autoExpand);
        const tree = /** @type {any} */ (grid);
        tree.listMode = true;
        tree.destroyed = false;
        tree.columns = [{key: 'file.filename', width: 460}, {key: 'file.file_size', width: 90}, {key: 'audio.title', width: 380}, {key: 'video.format', width: 90}];
        const fits = {'file.filename': 520, 'file.file_size': 61, 'audio.title': 300, 'video.format': 300};
        tree.fitWidth = vi.fn((key, rows) => (rows ? fits[key] ?? 0 : 0));
        /** @type {((rows: any[]) => void) | null} */
        let listed = null;
        tree.onRows = vi.fn((handler) => {
            listed = handler;
            return () => {};
        });
        return {table, grid: tree, list: (/** @type {any[]} */ rows) => listed?.(rows)};
    }

    it('widens a tree folder\'s columns to its files as they arrive, never narrowing one, while it is on', () => {
        const {table, grid, list} = mountTree(true);
        fitColumnsAtOpen(grid);
        expect(grid.columnsChanged).not.toHaveBeenCalled();

        list([{kind: 'folder', id: '/lib/tv/Show'}]);
        expect(grid.columnsChanged).not.toHaveBeenCalled();

        const files = [{kind: 'file', id: 30}];
        list(files);
        expect(grid.fitWidth).toHaveBeenCalledWith('file.filename', files);
        expect(widthOf(table, 'file.filename')).toBe('520px');
        expect(widthOf(table, 'file.file_size')).toBe('90px');
        expect(widthOf(table, 'audio.title')).toBe('380px');
        expect(widthOf(table, 'video.format')).toBe('90px');
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
        expect(performance.getEntriesByName('media-grid-fit-rows').length).toBeGreaterThan(0);

        document.getElementById('media-table-wrapper').dataset.autoExpandColumns = '0';
        grid.columns[0].width = 100;
        list(files);
        expect(grid.columnsChanged).toHaveBeenCalledTimes(1);
    });

    it('keeps the base of a column the window narrowed when the files of a folder need less', () => {
        const {table, grid, list} = mountTree(true);
        fitColumnsAtOpen(grid);
        const name = table.querySelector('col[data-column-key="file.filename"]');
        name.dataset.adaptiveBaseWidth = '700';
        // The window drew it at 300, and the files need 520.
        grid.columns[0].width = 300;
        list([{kind: 'file', id: 30}]);
        expect(name.dataset.adaptiveBaseWidth).toBe('700');
    });

    it('widens a Folder view\'s columns to the folder values as they arrive, never narrowing one, while it is on', () => {
        const {table, grid} = mountForOpen(true);
        const folders = /** @type {any} */ (grid);
        folders.destroyed = false;
        folders.columns = [{key: 'file.filename', width: 140}, {key: 'file.file_size', width: 50}, {key: 'audio.title', width: 900}, {key: 'video.format', width: 90}];
        /** @type {((rows: any[]) => void) | null} */
        let arrived = null;
        folders.onFolderValues = vi.fn((handler) => {
            arrived = handler;
            return () => {};
        });
        fitColumnsAtOpen(folders);
        expect(widthOf(table, 'file.file_size')).toBe('50px');
        table.querySelector('col[data-column-key="file.file_size"]').setAttribute('data-auto-max-width', '300');
        const rows = [{kind: 'folder', id: '/lib/anime/Show', attrs: {path: '/lib/anime/Show'}}];
        // A folder's size, "1,012.84 MB", is wider than every file's.
        const fits = {'file.filename': 100, 'file.file_size': 131, 'audio.title': 300};
        folders.fitWidth = vi.fn((key, given) => (given ? fits[key] ?? 0 : 0));
        arrived?.(rows);
        expect(folders.fitWidth).toHaveBeenCalledWith('file.file_size', rows);
        expect(widthOf(table, 'file.file_size')).toBe('131px');
        expect(widthOf(table, 'file.filename')).toBe('140px');
        expect(widthOf(table, 'audio.title')).toBe('900px');

        const off = mountForOpen(false);
        /** @type {any} */ (off.grid).onFolderValues = vi.fn();
        fitColumnsAtOpen(/** @type {any} */ (off.grid));
        expect(/** @type {any} */ (off.grid).onFolderValues).not.toHaveBeenCalled();
    });

    it('leaves a tree folder\'s and a paged grid\'s columns alone while it is off', () => {
        const off = mountTree(false);
        fitColumnsAtOpen(off.grid);
        expect(off.grid.onRows).not.toHaveBeenCalled();

        const paged = mountTree(false);
        paged.grid.listMode = false;
        fitColumnsAtOpen(paged.grid);
        expect(paged.grid.onRows).not.toHaveBeenCalled();
    });

    it('widens a paged grid\'s columns to each page that arrives after the first, as Fit Column to Content measures them', () => {
        // Folder view opens on music, whose rows show no subtitle track, and the series the
        // scroll reaches show "VobSub | ASS | VobSub" in Subtitle Format.
        const {table, grid, list} = mountTree(true);
        grid.listMode = false;
        /** @type {any[]} */
        const held = [{kind: 'file', id: 1, need: {'file.filename': 140, 'file.file_size': 40, 'audio.title': 300, 'video.format': 90}}];
        grid.fitWidth = vi.fn((key, rows) => Math.max(0, ...(rows ?? held).map((row) => row.need[key] ?? 0)));
        // The grid reads its columns from the header again, as MediaGrid.columnsChanged() does.
        grid.columnsChanged = vi.fn(() => {
            grid.columns = [...table.querySelectorAll('col[data-column-key]')].map((col) => ({key: col.dataset.columnKey, width: parseFloat(col.style.width)}));
        });
        fitColumnsAtOpen(grid);
        expect(widthOf(table, 'file.file_size')).toBe('40px');
        expect(widthOf(table, 'audio.title')).toBe('300px');

        const page = [{kind: 'file', id: 201, need: {'file.filename': 150, 'file.file_size': 48, 'audio.title': 420, 'video.format': 300}}];
        held.push(...page);
        list(page);
        expect(widthOf(table, 'file.filename')).toBe('150px');
        expect(widthOf(table, 'file.file_size')).toBe('48px');
        expect(widthOf(table, 'audio.title')).toBe('420px');
        expect(widthOf(table, 'video.format')).toBe('90px');

        // The capped File Size column stops at its maximum of 50.
        held.push({kind: 'file', id: 401, need: {'file.file_size': 61}});
        list([held[2]]);
        expect(widthOf(table, 'file.file_size')).toBe('50px');
        expect(fitColumnToResidentRows('audio.title')).toBe(420);
    });

    /** A paged grid whose live updates replace one held row at a time, as row-mutation does. */
    function mountReplacing(autoExpand) {
        const {table, grid} = mountTree(autoExpand);
        grid.listMode = false;
        /** @type {Map<number, any>} */
        const held = new Map([[1, {kind: 'file', id: 1, need: {'file.filename': 140, 'file.file_size': 40, 'audio.title': 300, 'video.format': 90}}]]);
        grid.heldRows = () => held.values();
        grid.fitWidth = vi.fn((key, rows) => Math.max(0, ...[...(rows ?? held.values())].map((row) => row.need[key] ?? 0)));
        grid.columnsChanged = vi.fn(() => {
            grid.columns = [...table.querySelectorAll('col[data-column-key]')].map((col) => ({key: col.dataset.columnKey, width: parseFloat(col.style.width)}));
        });
        /** @type {((row: any) => void) | null} */
        let replacing = null;
        grid.onReplace = vi.fn((handler) => {
            replacing = handler;
            return () => {};
        });
        const replace = (/** @type {any} */ row) => {
            replacing?.(row);
            held.set(row.id, row);
        };
        return {table, grid, replace};
    }

    it('widens its columns to a row a live update replaces, up to an Auto column\'s maximum, while it is on', () => {
        // A file that showed one subtitle track gains two more, and its Subtitle Format cell
        // reads "VobSub | ASS | VobSub" after the update.
        const {table, grid, replace} = mountReplacing(true);
        fitColumnsAtOpen(grid);
        expect(widthOf(table, 'audio.title')).toBe('300px');

        replace({kind: 'file', id: 1, need: {'file.filename': 140, 'file.file_size': 61, 'audio.title': 420, 'video.format': 300}});
        expect(widthOf(table, 'audio.title')).toBe('420px');
        expect(widthOf(table, 'file.file_size')).toBe('50px');
        expect(widthOf(table, 'file.filename')).toBe('140px');
        expect(widthOf(table, 'video.format')).toBe('90px');
        expect(fitColumnToResidentRows('audio.title')).toBe(420);

        // A replaced row that needs less never narrows a column.
        replace({kind: 'file', id: 1, need: {'audio.title': 100}});
        expect(widthOf(table, 'audio.title')).toBe('420px');
    });

    it('leaves the columns alone when a live update replaces a row while it is off', () => {
        const {grid} = mountReplacing(false);
        fitColumnsAtOpen(grid);
        expect(grid.onReplace).not.toHaveBeenCalled();
    });
});

describe('Auto and Fit Content show what Fit Column to Content shows, in every column', () => {
    const presets = path.resolve(import.meta.dirname, '../../web/assets/templates/column');

    /**
     * Every column a shipped column preset shows, and the other columns whose cell can show a
     * value for each track, a mark, a flag, a chip, a list, or a long text.
     */
    const keys = [...new Set([
        ...readdirSync(presets).filter((file) => file.endsWith('.json'))
            .flatMap((file) => JSON.parse(readFileSync(path.join(presets, file), 'utf8')).config.map((column) => column.key)),
        'video.default', 'video.forced', 'video.language_normalized', 'video.title', 'video.misc', 'video.extra',
        'audio.unique_id', 'audio.channel_positions', 'audio.encoded_library', 'audio.misc', 'audio.extra',
        'text.unique_id', 'text.codec_id', 'text.duration', 'text.language', 'text.misc', 'text.extra',
        'title.title_tags', 'title.actors', 'title.directors', 'title.writers', 'title.producers', 'title.metadata_sources',
        'mediamanager_title.tags', 'mediamanager_title.alternate_titles', 'plex_title.labels', 'jellyfin_title.labels',
        'thetvdb_title.other_names', 'thetvdb_details.keywords', 'themoviedb_details.keywords', 'plex_entry.summary',
        'file.file_path', 'file.folder_path', 'title.title_path', 'general.encoded_application', 'video.encoded_library_settings',
    ])];

    /**
     * A table with a pinned Auto Filename and the column under test, and a grid that holds a
     * first page whose cells need 60 pixels in the column, as a library that opens with music
     * shows no subtitle track, and that measures every row it holds, as Fit Column to Content does.
     */
    function mount(key, mode) {
        appState.temporaryColumnWidths = {};
        const width = mode === 'auto' ? 'data-width-mode="auto" data-auto-max-width="600px"' : 'data-width-mode="fit-content"';
        document.body.innerHTML = '<div id="media-table-wrapper" data-auto-expand-columns="1"><div class="virtual-table-shell" data-grid="canvas">'
            + '<table class="media-table"><colgroup><col class="col-select">'
            + '<col data-column-key="file.filename" data-width-mode="auto" style="width:460px">'
            + `<col data-column-key="${key}" ${width} style="width:90px"></colgroup>`
            + '<thead><tr><th data-col-type="select"></th><th data-column-key="file.filename" data-pinned="1"></th>'
            + `<th data-column-key="${key}"></th></tr></thead></table></div></div>`;
        const table = document.querySelector('table');
        /** @type {any[]} */
        const held = [{kind: 'file', id: 1, need: {'file.filename': 300, [key]: 60}}];
        /** @type {((rows: any[]) => void) | null} */
        let arrived = null;
        /** @type {((row: any) => void) | null} */
        let replacing = null;
        const grid = /** @type {any} */ ({
            table,
            listMode: false,
            destroyed: false,
            columns: [],
            fitWidth: (/** @type {string} */ column, /** @type {any[] | undefined} */ rows) => Math.max(0, ...(rows ?? held).map((row) => row.need[column] ?? 0)),
            columnsChanged: () => {
                grid.columns = [...table.querySelectorAll('col[data-column-key]')].map((col) => ({key: col.dataset.columnKey, width: parseFloat(col.style.width)}));
            },
            onRows: (/** @type {(rows: any[]) => void} */ handler) => {
                arrived = handler;
                return () => {};
            },
            onFolderValues: () => () => {},
            onReplace: (/** @type {(row: any) => void} */ handler) => {
                replacing = handler;
                return () => {};
            },
            heldRows: () => held.values(),
        });
        grid.columnsChanged();
        vi.mocked(getMediaGrid).mockReturnValue(grid);
        const page = (/** @type {number} */ need) => {
            const rows = [{kind: 'file', id: held.length + 1, need: {'file.filename': 320, [key]: need}}];
            held.push(...rows);
            arrived?.(rows);
        };
        // A live update puts a fresh copy of the first row in place, as row-mutation does.
        const replace = (/** @type {number} */ need) => {
            const row = {kind: 'file', id: 1, need: {'file.filename': 300, [key]: need}};
            replacing?.(row);
            held[0] = row;
        };
        return {table, grid, page, replace};
    }

    /** The width the grid draws the column at, and the width Fit Column to Content gives it. */
    function compare(table, grid, key) {
        const drawn = parseFloat(table.querySelector(`col[data-column-key="${key}"]`).style.width);
        const fit = Math.max(25, grid.fitWidth(key));
        return {drawn, fit};
    }

    afterEach(() => {
        vi.mocked(getMediaGrid).mockReturnValue(null);
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.temporaryColumnWidths = {};
        document.body.innerHTML = '';
    });

    it('checks every column a shipped column preset shows', () => {
        expect(keys).toContain('text.format');
        expect(keys).toContain('audio.format');
        expect(keys.length).toBeGreaterThan(200);
    });

    // A cell of three subtitle tracks needs 171 pixels, which a window under 1,600 pixels wide
    // scaled down, a long list needs 420, and a file a live update gave more tracks needs 480.
    describe.each(['auto', 'fit-content'])('as %s', (mode) => {
        it.each(keys)('%s at open, after a later page, after the window narrows, and after a live update', (key) => {
            vi.useFakeTimers();
            vi.stubGlobal('innerWidth', 1600);
            const {table, grid, page, replace} = mount(key, mode);
            fitColumnsAtOpen(grid);
            let {drawn, fit} = compare(table, grid, key);
            expect(drawn).toBeGreaterThanOrEqual(fit);

            page(171);
            page(420);
            ({drawn, fit} = compare(table, grid, key));
            expect(drawn).toBeGreaterThanOrEqual(fit);

            vi.stubGlobal('innerWidth', 1200);
            window.dispatchEvent(new Event('resize'));
            vi.advanceTimersByTime(150);
            ({drawn, fit} = compare(table, grid, key));
            expect(drawn).toBeGreaterThanOrEqual(fit);

            replace(480);
            ({drawn, fit} = compare(table, grid, key));
            expect(drawn).toBeGreaterThanOrEqual(fit);
            expect(fitColumnToResidentRows(key)).toBe(fit);
        });
    });
});
