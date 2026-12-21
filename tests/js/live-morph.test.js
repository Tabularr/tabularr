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

    it('leaves the answer of a control that swaps nothing to HTMX, so the region keeps its rows', () => {
        const region = document.createElement('div');
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');
        region.setAttribute('hx-swap', 'innerHTML');
        region.innerHTML = '<table><tr><td><button hx-swap="none">Restore</button></td></tr></table>';
        const button = region.querySelector('button');

        const detail = beforeSwap(region, {serverResponse: '{"ok":true}', requestConfig: {elt: button}});

        expect(region.querySelector('button')).toBe(button);
        expect(detail.serverResponse).toBe('{"ok":true}');
        expect(detail.liveMorphed).toBeUndefined();
    });

    it('leaves a response whose out-of-band part has no element to patch to HTMX', () => {
        const region = document.createElement('div');
        region.setAttribute(LIVE_MORPH_ATTRIBUTE, '');

        const detail = beforeSwap(region, {serverResponse: '<p>new</p><div id="toast" hx-swap-oob="true"></div>'});

        expect(detail.swapOverride).toBeUndefined();
        expect(region.innerHTML).toBe('');
    });
});

describe('patchLiveRegion() with hx-swap-oob parts', () => {
    /** The Title Tags page's app cards and the header line their answer carries out of band. */
    function page() {
        document.body.innerHTML = '<p id="ttag-header-sub" class="settings-header-sub">2 apps</p>'
            + '<div id="ctx-dialog-anchor"><div class="modal">Open dialog</div></div>'
            + '<div id="ttag-apps" data-live-morph hx-swap="outerHTML">'
            + '<article id="app-1"><button id="run-1">Run</button><p>Idle</p></article>'
            + '<article id="app-2"><button id="run-2">Run</button><p>Idle</p></article></div>';
        return /** @type {HTMLElement} */ (document.getElementById('ttag-apps'));
    }

    it('patches the region in place and each out-of-band part into its own target', () => {
        const region = page();
        const header = document.getElementById('ttag-header-sub');
        const anchor = document.getElementById('ctx-dialog-anchor');
        const run = document.getElementById('run-2');
        run.focus();

        const patched = patchLiveRegion(region, '<div id="ttag-apps" hx-swap="outerHTML">'
            + '<article id="app-1"><button id="run-1">Run</button><p>Idle</p></article>'
            + '<article id="app-2"><button id="run-2">Run</button><p>Syncing</p></article></div>'
            + '<p id="ttag-header-sub" class="settings-header-sub" hx-swap-oob="true">2 apps, 1 syncing</p>'
            + '<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>');

        expect(patched).toBe(true);
        expect(document.getElementById('ttag-apps')).toBe(region);
        expect(document.getElementById('run-2')).toBe(run);
        expect(document.activeElement).toBe(run);
        expect(region.querySelector('#app-2 p').textContent).toBe('Syncing');
        expect(document.getElementById('ttag-header-sub')).toBe(header);
        expect(header.textContent).toBe('2 apps, 1 syncing');
        expect(header.hasAttribute('hx-swap-oob')).toBe(false);
        expect(document.getElementById('ctx-dialog-anchor')).toBe(anchor);
        expect(anchor.innerHTML).toBe('');
        expect(document.querySelectorAll('#ttag-header-sub')).toHaveLength(1);
    });

    it('replaces an out-of-band target whose tag the answer changed, as HTMX would', () => {
        document.body.innerHTML = '<span id="topbar-health" hidden></span>'
            + '<section id="health" data-live-morph hx-swap="outerHTML"><p>All clear</p></section>';
        const region = /** @type {HTMLElement} */ (document.getElementById('health'));
        const paragraph = region.firstChild;

        const patched = patchLiveRegion(region, '<section id="health" hx-swap="outerHTML"><p>1 problem</p></section>'
            + '<a id="topbar-health" href="/settings/status#health" hx-swap-oob="true">1</a>');

        expect(patched).toBe(true);
        expect(region.firstChild).toBe(paragraph);
        const badge = document.getElementById('topbar-health');
        expect(badge?.tagName).toBe('A');
        expect(badge?.hasAttribute('hx-swap-oob')).toBe(false);
        expect(document.querySelectorAll('#topbar-health')).toHaveLength(1);
    });

    it('reads a region drawn with its own out-of-band mark as the region itself', () => {
        const region = page();
        const first = document.getElementById('app-1');

        expect(patchLiveRegion(region, '<div id="ttag-apps" hx-swap-oob="true" hx-swap="outerHTML">'
            + '<article id="app-1"><button id="run-1">Run</button><p>Idle</p></article></div>')).toBe(true);
        expect(document.getElementById('ttag-apps')).toBe(region);
        expect(region.hasAttribute('hx-swap-oob')).toBe(false);
        expect(document.getElementById('app-1')).toBe(first);
        expect(document.getElementById('app-2')).toBeNull();
    });

    it('leaves an out-of-band part with a swap style it does not patch to HTMX', () => {
        const region = page();

        expect(patchLiveRegion(region, '<p>new</p><ul id="ttag-header-sub" hx-swap-oob="beforeend"><li>x</li></ul>')).toBe(false);
        expect(region.querySelector('#app-1')).not.toBeNull();
    });
});

describe('onLiveMorphBeforeSwap() on an answer for another target', () => {
    /** The Title Tags page with its dialog anchor, its app cards, and a header line no region owns. */
    function page() {
        document.body.innerHTML = '<p id="ttag-header-sub">0 tags</p>'
            + '<div id="ctx-dialog-anchor"></div>'
            + '<div id="ttag-apps" data-live-morph hx-swap="outerHTML">'
            + '<article id="ttag-app-1"><button id="mode-1">Review</button><p>Sync off</p></article>'
            + '<article id="ttag-app-2"><button id="mode-2">Review</button><p>Sync off</p></article></div>';
    }

    /** @param {string} id @param {string} serverResponse */
    function beforeSwap(id, serverResponse) {
        const detail = {target: document.getElementById(id), serverResponse, shouldSwap: true, isError: false};
        onLiveMorphBeforeSwap(new CustomEvent('htmx:beforeSwap', {detail}));
        return detail;
    }

    it('patches an out-of-band part aimed at a live region and leaves the rest to HTMX', () => {
        page();
        const cards = document.getElementById('ttag-apps');
        const mode = document.getElementById('mode-1');

        const detail = beforeSwap('ctx-dialog-anchor', '<div class="modal">Radarr sync settings</div>'
            + '<div id="ttag-apps" hx-swap-oob="true" data-live-morph hx-swap="outerHTML">'
            + '<article id="ttag-app-1"><button id="mode-1">Review</button><p>Choosing</p></article>'
            + '<article id="ttag-app-2"><button id="mode-2">Review</button><p>Sync off</p></article></div>'
            + '<p id="ttag-header-sub" hx-swap-oob="true">0 tags, 1 app looks</p>');

        expect(document.getElementById('ttag-apps')).toBe(cards);
        expect(document.getElementById('mode-1')).toBe(mode);
        expect(mode.nextElementSibling?.textContent).toBe('Choosing');
        expect(cards.hasAttribute('hx-swap-oob')).toBe(false);
        expect(cards.hasAttribute(LIVE_MORPH_ATTRIBUTE)).toBe(true);
        expect(detail.serverResponse).toContain('Radarr sync settings');
        expect(detail.serverResponse).not.toContain('ttag-apps');
        expect(detail.serverResponse).toContain('id="ttag-header-sub"');
        expect(detail.swapOverride).toBeUndefined();
    });

    it('leaves an answer with no part aimed at a live region untouched', () => {
        page();
        const response = '<div class="modal">Sonarr</div><p id="ttag-header-sub" hx-swap-oob="true">1 tag</p>';

        expect(beforeSwap('ctx-dialog-anchor', response).serverResponse).toBe(response);
    });
});

describe('patchLiveRegion() and the focus', () => {
    /** @param {string[]} keys */
    const list = (keys) => '<ul id="groups">' + keys.map((key) => `<li id="group-${key}"><span>${key}</span><button class="kebab" id="kebab-${key}" aria-label="Actions for ${key}">Actions</button></li>`).join('') + '</ul>';

    it('moves the focus to the next row when a patch takes the row that held it', () => {
        document.body.innerHTML = `<nav id="nav" data-live-morph>${list(['a', 'b', 'c'])}</nav>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('nav'));
        document.getElementById('kebab-b')?.focus();

        patchLiveRegion(region, list(['a', 'c']));

        expect(document.activeElement?.id).toBe('kebab-c');
    });

    it('moves the focus to the previous row when the row that held it was the last', () => {
        document.body.innerHTML = `<nav id="nav" data-live-morph>${list(['a', 'b'])}</nav>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('nav'));
        document.getElementById('kebab-b')?.focus();

        patchLiveRegion(region, list(['a']));

        expect(document.activeElement?.id).toBe('kebab-a');
    });

    it('leaves the focus alone when the control that holds it stays', () => {
        document.body.innerHTML = `<nav id="nav" data-live-morph>${list(['a', 'b'])}</nav>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('nav'));
        const kept = document.getElementById('kebab-b');
        kept?.focus();

        patchLiveRegion(region, list(['b']));

        expect(document.activeElement).toBe(kept);
    });

    it('moves the focus to the region\'s first control when the control that held it sat in no list', () => {
        // The Title Tags pane after Delete Group: Edit Group leaves, and the view it draws holds a search box.
        document.body.innerHTML = '<main><section id="ttag-pane" data-live-morph hx-swap="outerHTML"><header><h2>Studios</h2>'
            + '<button id="edit-group">Edit Group</button></header><input id="find-group" type="search"></section></main>';
        const region = /** @type {HTMLElement} */ (document.getElementById('ttag-pane'));
        document.getElementById('edit-group')?.focus();

        patchLiveRegion(region, '<section id="ttag-pane" hx-swap="outerHTML"><header><h2>Ungrouped</h2></header>'
            + '<input id="find-ungrouped" type="search"></section>');

        expect(document.activeElement?.id).toBe('find-ungrouped');
    });
});

describe('patchLiveRegion() and HTMX', () => {
    /** A list of rows as Staged Files draws them, each with a request inside, newest first. */
    const rows = (ids) => '<div class="list">' + ids.map((id) => `<div id="row-${id}" class="row${id === ids[0] ? ' row--lead' : ''}">`
        + `<span>${id}</span><button hx-get="/compare/${id}">Compare</button></div>`).join('') + '</div>';

    afterEach(() => {
        delete window.htmx;
    });

    it('has HTMX read only what the patch added or changed, not every row again', () => {
        /** @type {Element[]} */
        const processed = [];
        window.htmx = {process: (element) => processed.push(element)};
        document.body.innerHTML = `<div id="staged" data-live-morph>${rows([3, 2, 1])}</div>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('staged'));

        expect(patchLiveRegion(region, rows([4, 3, 2]))).toBe(true);

        // Row 4 is new, and row 3 lost the lead class row 4 took, so HTMX reads those two and no other.
        expect(processed.map((element) => element.id).sort()).toEqual(['row-3', 'row-4']);
        expect(region.querySelectorAll('.row').length).toBe(3);
    });

    it('has HTMX read nothing when the answer is the same', () => {
        /** @type {Element[]} */
        const processed = [];
        window.htmx = {process: (element) => processed.push(element)};
        document.body.innerHTML = `<div id="staged" data-live-morph>${rows([3, 2, 1])}</div>`;

        patchLiveRegion(/** @type {HTMLElement} */ (document.getElementById('staged')), rows([3, 2, 1]));

        expect(processed).toEqual([]);
    });

    it('has HTMX read a button whose request changed, and an element that took a kebab\'s place', () => {
        /** @type {Element[]} */
        const processed = [];
        window.htmx = {process: (element) => processed.push(element)};
        document.body.innerHTML = '<div id="r" data-live-morph><button id="go" hx-get="/a">Go</button><div id="k" data-combo=\'{"a":1}\'><input></div></div>';

        patchLiveRegion(/** @type {HTMLElement} */ (document.getElementById('r')), '<button id="go" hx-get="/b">Go</button><div id="k" data-combo=\'{"a":2}\'></div>');

        expect(processed.map((element) => element.id).sort()).toEqual(['go', 'k']);
        expect(processed.every((element) => element.isConnected)).toBe(true);
    });
});

describe('patchLiveRegion() with an answer that draws only the rows that changed', () => {
    /** A stand-in for a row the answer leaves as it is, with the lead class it decides. */
    const same = (id, lead = false) => `<div id="row-${id}" class="row${lead ? ' row--lead' : ''}" data-morph-same="row--lead"></div>`;
    const full = (id, lead = false) => `<div id="row-${id}" class="row${lead ? ' row--lead' : ''}"><span>${id}</span><button hx-get="/compare/${id}">Compare</button></div>`;

    afterEach(() => {
        delete window.htmx;
    });

    it('puts the new row first and leaves every other row as it was, with only the lead class moved', async () => {
        /** @type {Element[]} */
        const processed = [];
        window.htmx = {process: (element) => processed.push(element)};
        document.body.innerHTML = `<div id="staged" data-live-morph><div class="list">${full(3, true)}${full(2)}${full(1)}</div></div>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('staged'));
        const before = Array.from(region.querySelectorAll('.row'));
        const changes = watch(region);
        let incomplete = 0;
        region.addEventListener('live-morph-incomplete', () => incomplete++);

        expect(patchLiveRegion(region, `<div class="list">${full(4, true)}${same(3)}${same(2)}</div>`)).toBe(true);
        await Promise.resolve();
        changes.done();

        expect(Array.from(region.querySelectorAll('.row')).map((row) => row.id)).toEqual(['row-4', 'row-3', 'row-2']);
        expect(region.querySelector('#row-3')).toBe(before[0]);
        expect(region.querySelector('#row-3')?.className).toBe('row');
        expect(region.querySelector('#row-3 span')?.textContent).toBe('3');
        // Row 4 came in whole, and row 1 left whole; no other element came or went.
        expect(changes.counts).toEqual({removed: 3, added: 3, texts: 0});
        expect(processed.map((element) => element.id)).toEqual(['row-4']);
        expect(incomplete).toBe(0);
    });

    it('asks the region to read all of itself when the answer stands in for a row it does not hold', () => {
        document.body.innerHTML = `<div id="staged" data-live-morph><div class="list">${full(3, true)}</div></div>`;
        const region = /** @type {HTMLElement} */ (document.getElementById('staged'));
        let incomplete = 0;
        region.addEventListener('live-morph-incomplete', () => incomplete++);

        patchLiveRegion(region, `<div class="list">${same(3, true)}${same(2)}</div>`);

        expect(incomplete).toBe(1);
        expect(region.querySelectorAll('[data-morph-same]').length).toBe(0);
    });
});
