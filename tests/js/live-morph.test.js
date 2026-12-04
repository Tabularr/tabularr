/**
 * Tests for live-morph.js, which patches a task-driven live region in place instead of
 * replacing it, so a refresh redraws only what changed.
 *
 * Mirrors: web/assets/js/app/live-morph.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {LIVE_MORPH_ATTRIBUTE, onLiveMorphBeforeSwap, patchLiveRegion} from 'app/live-morph';

/** The Schedules list as the server renders it, with `name` in the second row's Last Run. */
function scheduleList(lastRun) {
    const row = (id, name, last) => `<tr class="sched-row" data-sched-id="${id}"><td>${name}</td><td>${last}</td>`
        + `<td><div id="sched-dropdown-${id}" class="sched-actions-combo" data-sched-combo='{"options":[]}'></div></td></tr>`;
    return '<section id="user-schedules"><span id="scheduler-status" title="Heartbeat 3 s ago">Scheduler running</span>'
        + '<table><tbody>' + row(1, 'Nightly scan', 'never') + row(2, 'Weekly cleanup', lastRun) + '</tbody></table></section>';
}

/** Builds the kebab the way app/settings-schedules does after a swap. */
function buildKebabs(region) {
    region.querySelectorAll('[data-sched-combo]:not(.combo-initialized)').forEach((element) => {
        element.classList.add('combo-initialized');
        element.innerHTML = '<div class="combobox"><input class="combobox-input"></div>';
    });
}

/** Counts the elements a patch removes and adds under `root`. */
function watch(root) {
    const counts = {removed: 0, added: 0, texts: 0};
    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type === 'characterData') {
                counts.texts++;
            }
            mutation.removedNodes.forEach((node) => { if (node.nodeType === 1) { counts.removed += 1 + node.querySelectorAll('*').length; } });
            mutation.addedNodes.forEach((node) => { if (node.nodeType === 1) { counts.added += 1 + node.querySelectorAll('*').length; } });
        }
    });
    observer.observe(root, {childList: true, subtree: true, characterData: true});
    return {counts, done: () => { observer.takeRecords(); observer.disconnect(); }};
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('patchLiveRegion() on the Schedules list', () => {
    it('removes and adds no element when a task ends and no schedule row changed', async () => {
        const region = document.createElement('div');
        region.id = 'schedules-list';
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');
        region.innerHTML = scheduleList('never');
        document.body.appendChild(region);
        buildKebabs(region);
        const kebab = region.querySelector('#sched-dropdown-2');
        const seen = watch(region);

        expect(patchLiveRegion(region, scheduleList('never'))).toBe(true);
        await Promise.resolve();
        seen.done();

        expect(seen.counts).toEqual({removed: 0, added: 0, texts: 0});
        expect(region.querySelector('#sched-dropdown-2')).toBe(kebab);
        expect(kebab.querySelector('.combobox')).not.toBeNull();
    });

    it('changes only the text of the cell that changed and keeps every kebab', async () => {
        const region = document.createElement('div');
        region.id = 'schedules-list';
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');
        region.innerHTML = scheduleList('never');
        document.body.appendChild(region);
        buildKebabs(region);
        const rows = Array.from(region.querySelectorAll('tr'));
        const kebabs = Array.from(region.querySelectorAll('[data-sched-combo]'));
        const seen = watch(region);

        patchLiveRegion(region, scheduleList('2026-11-26 19:30'));
        await Promise.resolve();
        seen.done();

        expect(seen.counts).toEqual({removed: 0, added: 0, texts: 1});
        expect(Array.from(region.querySelectorAll('tr'))).toEqual(rows);
        expect(Array.from(region.querySelectorAll('[data-sched-combo]'))).toEqual(kebabs);
        expect(region.querySelectorAll('tr')[1].textContent).toContain('2026-11-26 19:30');
    });

    it('replaces a kebab whose configuration changed, so it is built again', () => {
        const region = document.createElement('div');
        region.id = 'schedules-list';
        region.innerHTML = scheduleList('never');
        buildKebabs(region);
        const kebab = region.querySelector('#sched-dropdown-2');

        patchLiveRegion(region, scheduleList('never').replace(`id="sched-dropdown-2" class="sched-actions-combo" data-sched-combo='{"options":[]}'`, `id="sched-dropdown-2" class="sched-actions-combo" data-sched-combo='{"options":[1]}'`));

        const now = region.querySelector('#sched-dropdown-2');
        expect(now).not.toBe(kebab);
        expect(now.classList.contains('combo-initialized')).toBe(false);
        expect(region.querySelector('#sched-dropdown-1').classList.contains('combo-initialized')).toBe(true);
    });
});

describe('patchLiveRegion() on the sidebar task activity', () => {
    /** The card the sidebar's refresh answers with, the whole region again. */
    const card = (line, shown = true) => `<div class="sidebar-scan-activity" id="sidebar-scan-activity" hx-get="/partials/scan-activity" hx-trigger="refresh" hx-swap="outerHTML" ${LIVE_MORPH_ATTRIBUTE}${shown ? '' : ' style="display:none"'}>`
        + (shown ? `<div class="sidebar-scan-activity-header"><span>Task Activity</span></div><div class="sidebar-task" data-job-id="9"><span class="sidebar-task-status">RUNNING</span><div class="sidebar-scan-line"><strong>Log:</strong> ${line}</div></div>` : '')
        + '</div>';

    it('changes one text node for a progress tick, not the card', async () => {
        document.body.innerHTML = card('Reading MediaInfo 10 of 30 files');
        const region = /** @type {HTMLElement} */ (document.getElementById('sidebar-scan-activity'));
        const task = region.querySelector('.sidebar-task');
        const seen = watch(region);

        expect(patchLiveRegion(region, card('Reading MediaInfo 11 of 30 files'))).toBe(true);
        await Promise.resolve();
        seen.done();

        expect(document.getElementById('sidebar-scan-activity')).toBe(region);
        expect(region.querySelector('.sidebar-task')).toBe(task);
        expect(seen.counts).toEqual({removed: 0, added: 0, texts: 1});
        expect(region.textContent).toContain('11 of 30');
    });

    it('hides the region and drops the card when the last task ends', () => {
        document.body.innerHTML = card('Reading MediaInfo 30 of 30 files');
        const region = /** @type {HTMLElement} */ (document.getElementById('sidebar-scan-activity'));

        patchLiveRegion(region, card('', false));

        expect(document.getElementById('sidebar-scan-activity')).toBe(region);
        expect(region.getAttribute('style')).toBe('display:none');
        expect(region.querySelector('.sidebar-task')).toBeNull();
        expect(region.hasAttribute(LIVE_MORPH_ATTRIBUTE)).toBe(true);
    });
});

describe('patchLiveRegion() on the Tasks history', () => {
    /** The whole dashboard the history region's refresh answers with. */
    const dashboard = (rows, chips) => '<div id="task-activity-content"><div id="td-active-results"><p>active</p></div>'
        + `<div id="td-filter-chips"><span>${chips}</span></div>`
        + `<div id="td-history-results" hx-select="#td-history-results" hx-select-oob="#td-filter-chips" ${LIVE_MORPH_ATTRIBUTE}><table><tbody>`
        + rows.map((id) => `<tr id="td-history-job-${id}"><td>Job ${id}</td></tr>`).join('')
        + '</tbody></table></div></div>';

    it('picks the region with hx-select, keeps the rows it had, and adds the new run', async () => {
        document.body.innerHTML = dashboard([2, 1], 'All 2');
        const region = /** @type {HTMLElement} */ (document.getElementById('td-history-results'));
        const old = Array.from(region.querySelectorAll('tr'));
        const chips = document.getElementById('td-filter-chips');
        const seen = watch(document.body);

        expect(patchLiveRegion(region, dashboard([3, 2, 1], 'All 3'), '#td-history-results')).toBe(true);
        await Promise.resolve();
        seen.done();

        expect(document.getElementById('td-history-results')).toBe(region);
        expect(region.querySelector('#td-history-job-2')).toBe(old[0]);
        expect(region.querySelector('#td-history-job-1')).toBe(old[1]);
        expect(region.querySelector('#td-history-job-3')).not.toBeNull();
        expect(document.getElementById('td-filter-chips')).toBe(chips);
        expect(chips.textContent).toBe('All 3');
        expect(document.querySelectorAll('#td-active-results')).toHaveLength(1);
        expect(seen.counts).toEqual({removed: 0, added: 2, texts: 1});
    });

    it('leaves the swap to HTMX when an out-of-band part has no element to patch', () => {
        document.body.innerHTML = dashboard([1], 'All 1');
        document.getElementById('td-filter-chips').remove();
        const region = /** @type {HTMLElement} */ (document.getElementById('td-history-results'));

        expect(patchLiveRegion(region, dashboard([2, 1], 'All 2'), '#td-history-results')).toBe(false);
        expect(region.querySelector('#td-history-job-2')).toBeNull();
    });
});

describe('onLiveMorphBeforeSwap()', () => {
    /** @param {Element} target @param {object} extra */
    function beforeSwap(target, extra = {}) {
        const detail = {target, serverResponse: '<p>new</p>', shouldSwap: true, isError: false, ...extra};
        onLiveMorphBeforeSwap(new CustomEvent('htmx:beforeSwap', {detail}));
        return detail;
    }

    it('patches an opted-in region and tells HTMX to swap nothing', () => {
        const region = document.createElement('div');
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');
        region.innerHTML = '<p>old</p>';
        const paragraph = region.firstChild;

        const detail = beforeSwap(region);

        expect(region.firstChild).toBe(paragraph);
        expect(region.innerHTML).toBe('<p>new</p>');
        expect(detail).toMatchObject({serverResponse: '', swapOverride: 'none', liveMorphed: true});
    });

    it('leaves a region that did not opt in, an error, and a refused swap to HTMX', () => {
        const plain = document.createElement('div');
        const region = document.createElement('div');
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');

        expect(beforeSwap(plain).serverResponse).toBe('<p>new</p>');
        expect(beforeSwap(region, {isError: true}).serverResponse).toBe('<p>new</p>');
        expect(beforeSwap(region, {shouldSwap: false}).serverResponse).toBe('<p>new</p>');
        expect(region.innerHTML).toBe('');
    });

    it('leaves a response with out-of-band parts to HTMX', () => {
        const region = document.createElement('div');
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');

        const detail = beforeSwap(region, {serverResponse: '<p>new</p><div id="toast" hx-swap-oob="true"></div>'});

        expect(detail.swapOverride).toBeUndefined();
        expect(region.innerHTML).toBe('');
    });
});
