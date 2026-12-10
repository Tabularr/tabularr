/**
 * Tests for the path-nav tags jump list, the search box the tags and recent panels
 * share, and the new-tab behavior every jump list now has.
 *
 * Mirrors: web/assets/js/app/path-nav.js (tags half) and the
 * `applyTempFilterFromUrl` seam in web/assets/js/app/temp-filter.js.
 *
 * Unlike path-nav.test.js, `app/temp-filter` runs for real here. These tests ask what
 * a tag click leaves in the control inputs, which path, which preset, which library,
 * and a stubbed writer would answer that by construction. Only the table fetch is
 * mocked, so nothing reaches the network.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {loadOnce} from './support/load-once.js';

vi.mock('app/filters', async (importOriginal) => ({
    .../** @type {object} */ (await importOriginal()),
    submitFilters: vi.fn(),
    clearAllFiltersAndSubmit: vi.fn(),
}));
vi.mock('app/presets', () => ({
    dispatchLibraryPanelRefresh: vi.fn(),
    fetchTable: vi.fn(),
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
}));
vi.mock('app/detail-panel', () => ({
    clearDetailSelectionForTableReload: vi.fn(),
}));
vi.mock('app/media-table-scan', async (importOriginal) => ({
    .../** @type {object} */ (await importOriginal()),
    installScanFallbackPoll: vi.fn(),
    isLibraryScanActive: vi.fn(() => false),
    mediaServerUpdateConfirm: vi.fn((server) => (server.incrementalWalk ? 'Re-read ' + server.label + '?' : '')),
}));

/** @type {typeof import('app/path-nav')} */
let nav;
/** @type {{submitFilters: import('vitest').Mock}} */
let filters;

/** The descriptors a tag click reads and writes, and the tab state a panel request sends. */
const CONTROL_REGISTRY = [
    {key: 'path', domId: 'filter-path', queryParam: 'path', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: ''},
    {key: 'q', domId: 'filter-q', queryParam: 'q', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: ''},
    {key: 'filter_preset', domId: 'filter-preset-id', queryParam: 'filter_preset_id', settingKey: null, scope: 'persistent', gate: null, multiValue: false, inShareableUrl: false, default: '__none__'},
    {key: 'library', domId: 'filter-library-ids', queryParam: 'library_ids', settingKey: null, scope: 'persistent', gate: null, multiValue: true, inShareableUrl: false, default: '__all__'},
    {key: 'task_results', domId: 'task-result-job-id', queryParam: 'task_result_job_id', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: ''},
    {key: 'temp_filters', domId: 'filter-temp-filters', queryParam: 'temp_filters', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: ''},
    {key: 'work_folder', domId: 'filter-work-folder-id', queryParam: 'work_folder_id', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: ''},
    {key: 'page', domId: 'filter-page', queryParam: 'page', settingKey: null, scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: '1'},
];

/**
 * initPathNavBar() and initTempFilter() both attach delegated listeners to `document`,
 * which jsdom keeps for the life of the file. Tracked and detached per test, so one
 * boot's dispatcher cannot act on the next test's DOM.
 * @type {Array<[EventTarget, string, EventListenerOrEventListenerObject, *]>}
 */
let attachedListeners = [];

function trackGlobalListeners() {
    attachedListeners = [];
    for (const target of [document, document.body]) {
        Object.defineProperty(target, 'addEventListener', {
            configurable: true,
            writable: true,
            value: function (/** @type {string} */ type, /** @type {*} */ fn, /** @type {*} */ opts) {
                attachedListeners.push([target, type, fn, opts]);
                return EventTarget.prototype.addEventListener.call(target, type, fn, opts);
            },
        });
    }
}

function releaseGlobalListeners() {
    for (const [target, type, fn, opts] of attachedListeners) {
        EventTarget.prototype.removeEventListener.call(target, type, fn, opts);
    }
    attachedListeners = [];
    delete (/** @type {*} */ (document).addEventListener);
    delete (/** @type {*} */ (document.body).addEventListener);
}

function navBarHtml() {
    return `
        <div id="path-nav-bar" data-library-paths='[]'>
            <div id="path-nav-input-wrap">
                <input id="path-nav-input" value="">
                <div id="path-nav-crumbs" hidden></div>
            </div>
            <button id="path-nav-back" type="button"></button>
            <button id="path-nav-forward" type="button"></button>
            <button id="path-nav-up" type="button"></button>
            <button id="path-nav-clear-all" type="button" hidden>
                <span id="path-nav-clear-all-label"></span>
            </button>
            <div class="path-nav-actions"><div id="path-nav-recent-paths-wrap">
                <button id="path-nav-recent-paths-btn" type="button" aria-expanded="false"></button>
                <div id="path-nav-recent-paths-panel" class="path-nav-dropdown" hidden></div>
            </div>
            <div id="path-nav-favorites-wrap">
                <button id="path-nav-favorites-btn" type="button" aria-expanded="false"><i class="fa-regular fa-star"></i></button>
                <div id="path-nav-favorites-panel" class="path-nav-dropdown" hidden></div>
            </div>
            <div id="path-nav-tags-wrap">
                <button id="path-nav-tags-btn" type="button" aria-expanded="false"></button>
                <div id="path-nav-tags-panel" class="path-nav-dropdown" hidden></div>
            </div>
            <div id="path-nav-task-results-wrap">
                <button id="path-nav-task-results-btn" type="button" aria-expanded="false"></button>
                <div id="path-nav-task-results-panel" class="path-nav-dropdown" hidden></div>
            </div>
            </div><div id="path-nav-subfolder-panel" hidden></div>
            <div id="jump-list-form-wrap"></div>
        </div>
        <input type="hidden" id="filter-path" value="">
        <input type="hidden" id="filter-q" value="">
        <input type="hidden" id="filter-preset-id" value="">
        <input type="hidden" id="filter-library-ids" value="">
        <input type="hidden" id="filter-temp-filters" value="">
        <input type="hidden" id="preset-id" value="">
        <input type="hidden" id="task-result-job-id" value="">
        <input type="hidden" id="filter-work-folder-id" value="">
        <input type="hidden" id="filter-page" value="1">
        <input type="text" id="top-search" value="">
        <div id="media-table-wrapper"></div>
    `;
}

function bootNavBar() {
    document.body.innerHTML = navBarHtml();
    nav.initPathNavBar();
}

/** The `temp_filters` payload a tag row's href carries. */
function tagRules(tagKey) {
    return JSON.stringify([{
        source: 'title',
        field: 'title_tags',
        operator: 'has_any',
        values: [tagKey],
        connector: 'and',
        enabled: true,
    }]);
}

/**
 * The tags panel as the server renders it, trimmed to the attributes the client reads.
 *
 * @param {Array<{key: string, pinned?: boolean}>} tags
 * @param {string} [href] the destination every row points at, defaulting to the clean one
 */
function renderTagsPanel(tags, href) {
    const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-tags-panel'));
    const rows = tags.map((tag) => `
        <div class="menu-row path-nav-tag-row" data-pinned="${tag.pinned ? '1' : '0'}"
             data-jump-list-search-text="${tag.key}">
            <a class="menu-item path-nav-tag-item"
               href="${href ?? `/media?temp_filters=${encodeURIComponent(tagRules(tag.key))}&filter_preset_id=__none__&library_ids=__all__`}"
               data-jump-list-link data-action="path-nav-tag-go" data-tag-key="${tag.key}">${tag.key}</a>
            <button type="button" data-action="path-nav-toggle-tag-pin" data-tag-key="${tag.key}"></button>
        </div>
    `).join('');
    panel.innerHTML = `
        <div data-jump-list><input id="path-nav-tags-search" data-jump-list-search>
        <div class="jump-list-body" id="path-nav-tags-body" data-jump-list-body>
            ${rows}
            <div data-jump-list-no-match hidden>No tags match.</div>
        </div></div>
    `;
    panel.hidden = false;
    return panel;
}

/** @returns {HTMLInputElement} */
function input(id) {
    return /** @type {HTMLInputElement} */ (document.getElementById(id));
}

/** Loads the modules under test afresh, with the globals they read as they load. */
async function loadNavModules() {
    vi.resetModules();
    vi.clearAllMocks();
    document.body.innerHTML = '';
    trackGlobalListeners();

    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, data: {}})})));
    window.htmx = {ajax: vi.fn(), on: vi.fn()};
    window.mediaUiBootstrap.controlRegistry = CONTROL_REGISTRY;
    window.appState.showFilterChipsInPathBar = true;
    window.appState.filterPresets = [];
    window.appState.tagsAllLibraries = true;
    window.appState.jumpKeepsFilterPreset = true;
    window.appState.jumpKeepsSearch = false;
    window.appState.jumpKeepsTempFilter = false;

    const {initJumpLists} = await import('app/jump-list');
    initJumpLists();
    const {initPathLists} = await import('app/path-lists');
    initPathLists();
    nav = await import('app/path-nav');
    filters = /** @type {*} */ (await import('app/filters'));
    const tempFilter = await import('app/temp-filter');
    tempFilter.initTempFilter();
}

/** Takes off what loading the modules and a test left behind. */
function unloadNavModules() {
    releaseGlobalListeners();
    vi.unstubAllGlobals();
    window.mediaUiBootstrap.controlRegistry = [];
    delete window.htmx;
}

// The first test would load these modules cold inside its time limit. See support/load-once.
// It loads them as each test does, because a mocked module, which vi.resetModules() keeps,
// is built on the globals of the first load.
await loadOnce(loadNavModules);
unloadNavModules();

beforeEach(loadNavModules);

afterEach(unloadNavModules);

// Opening the panel

describe('the tags panel', () => {
    it('asks htmx for the partial, carrying the tab state', () => {
        bootNavBar();
        input('filter-path').value = '/mnt/tv';
        input('filter-library-ids').value = '3';
        input('filter-preset-id').value = 'p1';
        input('filter-q').value = 'blade';

        document.getElementById('path-nav-tags-btn')?.click();

        const url = /** @type {*} */ (window.htmx.ajax).mock.calls[0][1];
        expect(url).toContain('/partials/path-nav/tags?');
        const params = new URL(url, 'http://x').searchParams;
        expect(params.get('tab_path')).toBe('/mnt/tv');
        expect(params.get('tab_library_ids')).toBe('3');
        expect(params.get('tab_filter_preset_id')).toBe('p1');
        expect(params.get('tab_q')).toBe('blade');
    });

    it('names every library rather than sending a blank one', () => {
        bootNavBar();
        input('filter-library-ids').value = '';

        document.getElementById('path-nav-tags-btn')?.click();

        const url = /** @type {*} */ (window.htmx.ajax).mock.calls[0][1];
        expect(new URL(url, 'http://x').searchParams.get('tab_library_ids')).toBe('__all__');
    });

    it('closes the other three panels when it opens', () => {
        bootNavBar();
        document.getElementById('path-nav-favorites-btn')?.click();
        document.getElementById('path-nav-tags-btn')?.click();

        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel')).hidden).toBe(true);
        expect(document.getElementById('path-nav-tags-panel').hidden).toBe(false);
    });

    it('is closed by pathNavCloseAllDropdowns like every other panel', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-tags-panel'));
        panel.hidden = false;
        nav.pathNavCloseAllDropdowns();

        expect(panel.hidden).toBe(true);
        expect(document.getElementById('path-nav-tags-btn')?.getAttribute('aria-expanded')).toBe('false');
    });
});

// Clicking a tag

describe('clicking a tag', () => {
    /**
     * Open Tags in All Libraries makes a jump to every library first, which drops the
     * folder, the library, the search and, with Keep Filter Preset off, the preset. The
     * server built the href with the same answer, so it names No Preset.
     */
    it('applies the rule from the href after a jump to every library', () => {
        window.appState.jumpKeepsFilterPreset = false;
        bootNavBar();
        input('filter-work-folder-id').value = '8';
        input('path-nav-input').value = '/mnt/tv';
        input('filter-path').value = '/mnt/tv';
        input('filter-q').value = 'blade';
        input('filter-preset-id').value = 'p1';
        input('filter-library-ids').value = '3';
        const panel = renderTagsPanel([{key: 'anime'}]);

        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]')).click();

        expect(JSON.parse(input('filter-temp-filters').value)[0].values).toEqual(['anime']);
        expect(input('path-nav-input').value).toBe('');
        expect(input('filter-path').value).toBe('');
        expect(input('filter-q').value).toBe('');
        expect(input('filter-preset-id').value).toBe('__none__');
        expect(input('filter-library-ids').value).toBe('');
        // The work folder is a place, and a jump to every library replaces it.
        expect(input('filter-work-folder-id').value).toBe('');
        expect(filters.submitFilters).toHaveBeenCalled();
    });

    /** With Keep Filter Preset on the jump keeps the preset, and the href names it. */
    it('keeps the preset through the jump to every library', () => {
        bootNavBar();
        input('preset-id').value = 'p1';
        input('filter-preset-id').value = 'p1';
        input('filter-library-ids').value = '3';
        const href = `/media?temp_filters=${encodeURIComponent(tagRules('anime'))}&filter_preset_id=p1&library_ids=__all__`;
        const panel = renderTagsPanel([{key: 'anime'}], href);

        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]')).click();

        expect(input('filter-preset-id').value).toBe('p1');
        expect(input('filter-library-ids').value).toBe('');
    });

    /**
     * The setting off means "the tag inside the view I already have". A tag is a lens,
     * which never clears a place or another lens, so the folder, the library, the preset,
     * the search and the task results survive. The href says so too, which is what makes
     * a new tab match the left click.
     */
    it('keeps every place and lens when the setting is off', () => {
        window.appState.tagsAllLibraries = false;
        bootNavBar();
        input('path-nav-input').value = '/mnt/tv';
        input('filter-path').value = '/mnt/tv';
        input('filter-preset-id').value = 'p1';
        input('filter-library-ids').value = '3';
        input('filter-q').value = 'blade';
        input('top-search').value = 'blade';
        input('task-result-job-id').value = '42';
        const scopedHref = `/media?temp_filters=${encodeURIComponent(tagRules('anime'))}&path=%2Fmnt%2Ftv&library_ids=3&filter_preset_id=p1`;
        const panel = renderTagsPanel([{key: 'anime'}], scopedHref);

        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]')).click();

        expect(input('path-nav-input').value).toBe('/mnt/tv');
        expect(input('filter-path').value).toBe('/mnt/tv');
        expect(input('filter-preset-id').value).toBe('p1');
        expect(input('filter-library-ids').value).toBe('3');
        expect(input('filter-q').value).toBe('blade');
        expect(input('task-result-job-id').value).toBe('42');
        expect(JSON.parse(input('filter-temp-filters').value)[0].values).toEqual(['anime']);
    });

    /** A jump to every library leaves the results view, a place the jump replaces. */
    it('leaves the task-results view', () => {
        bootNavBar();
        input('task-result-job-id').value = '42';
        input('task-result-job-id').dataset.taskLabel = 'Subtitle fix';
        const panel = renderTagsPanel([{key: 'anime'}]);

        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]')).click();

        expect(input('task-result-job-id').value).toBe('');
        expect(input('task-result-job-id').dataset.taskLabel).toBe('');
    });

    it('closes the panel', () => {
        bootNavBar();
        const panel = renderTagsPanel([{key: 'anime'}]);
        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]')).click();

        expect(panel.hidden).toBe(true);
    });

    /**
     * A modified click is the browser's: the row is an anchor whose href is the same
     * destination, so a new tab must be left to open it rather than applied in place.
     */
    it('leaves a ctrl-click to the browser', () => {
        bootNavBar();
        const panel = renderTagsPanel([{key: 'anime'}]);
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]'));

        const event = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(input('filter-temp-filters').value).toBe('');
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    it('leaves a meta-click and a shift-click to the browser too', () => {
        bootNavBar();
        const panel = renderTagsPanel([{key: 'anime'}]);
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]'));

        for (const modifier of ['metaKey', 'shiftKey', 'altKey']) {
            const event = new MouseEvent('click', {bubbles: true, cancelable: true, [modifier]: true});
            link.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    it('prevents the plain click from following the href', () => {
        bootNavBar();
        const panel = renderTagsPanel([{key: 'anime'}]);
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]'));

        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });
});

// The thumbtack

describe('the pin control', () => {
    it('posts the toggle and does not apply the filter it sits on', () => {
        bootNavBar();
        input('filter-path').value = '/mnt/tv';
        const panel = renderTagsPanel([{key: 'anime'}]);

        /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-toggle-tag-pin"]')).click();

        const call = /** @type {*} */ (window.htmx.ajax).mock.calls.at(-1);
        expect(call[0]).toBe('POST');
        expect(call[1]).toBe('/partials/path-nav/tags/pin');
        expect(call[2].values.tag_key).toBe('anime');
        expect(call[2].values.tab_path).toBe('/mnt/tv');
        expect(call[2].target).toBe('#path-nav-tags-panel');
        expect(input('filter-temp-filters').value).toBe('');
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    it('does nothing without a tag key', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-tags-panel'));
        panel.innerHTML = '<button data-action="path-nav-toggle-tag-pin" data-tag-key=""></button>';
        /** @type {HTMLElement} */ (panel.firstElementChild).click();

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

// The tags button tint

describe('the tags button', () => {
    it('is tinted while the table shows one title tag and nothing else', () => {
        bootNavBar();
        input('filter-temp-filters').value = tagRules('anime');
        nav.pathNavUpdateTagsBtn();

        expect(document.getElementById('path-nav-tags-btn')?.classList.contains('path-nav-btn--is-tag-scoped')).toBe(true);
    });

    it('is not tinted when the temporary filter carries something else as well', () => {
        bootNavBar();
        const rules = JSON.parse(tagRules('anime'));
        rules.push({source: 'video', field: 'format', operator: 'eq', values: ['AV1'], connector: 'and', enabled: true});
        input('filter-temp-filters').value = JSON.stringify(rules);
        nav.pathNavUpdateTagsBtn();

        expect(document.getElementById('path-nav-tags-btn')?.classList.contains('path-nav-btn--is-tag-scoped')).toBe(false);
    });

    it('is not tinted for a temporary filter that is not a tag rule', () => {
        bootNavBar();
        input('filter-temp-filters').value = JSON.stringify([
            {source: 'video', field: 'format', operator: 'eq', values: ['AV1'], connector: 'and', enabled: true},
        ]);
        nav.pathNavUpdateTagsBtn();

        expect(document.getElementById('path-nav-tags-btn')?.classList.contains('path-nav-btn--is-tag-scoped')).toBe(false);
    });

    it('loses the tint when the temporary filter is cleared', () => {
        bootNavBar();
        input('filter-temp-filters').value = tagRules('anime');
        nav.pathNavUpdateTagsBtn();
        input('filter-temp-filters').value = '';
        nav.pathNavUpdateTagsBtn();

        expect(document.getElementById('path-nav-tags-btn')?.classList.contains('path-nav-btn--is-tag-scoped')).toBe(false);
    });
});

// The shared search box

describe('the jump-list search box', () => {
    function typeSearch(value) {
        const box = input('path-nav-tags-search');
        box.value = value;
        box.dispatchEvent(new Event('input', {bubbles: true}));
        return box;
    }

    it('hides the rows that do not match label or key', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}, {key: 'animation'}]);

        typeSearch('anim');

        const rows = Array.from(document.querySelectorAll('#path-nav-tags-body [data-jump-list-search-text]'));
        expect(rows.filter((row) => !(/** @type {HTMLElement} */ (row).hidden)).map((row) => /** @type {HTMLElement} */ (row).dataset.jumpListSearchText))
            .toEqual(['anime', 'animation']);
    });

    it('matches case-insensitively', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}]);

        typeSearch('ANIME');

        const visible = Array.from(document.querySelectorAll('#path-nav-tags-body [data-jump-list-search-text]'))
            .filter((row) => !(/** @type {HTMLElement} */ (row).hidden));
        expect(visible).toHaveLength(1);
    });

    it('shows its own empty state only when a search matched nothing', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}]);
        const noMatch = /** @type {HTMLElement} */ (document.querySelector('[data-jump-list-no-match]'));

        expect(noMatch.hidden).toBe(true);
        typeSearch('zzz');
        expect(noMatch.hidden).toBe(false);
        typeSearch('');
        expect(noMatch.hidden).toBe(true);
    });

    /**
     * The gap is the only sectioning the panel has, so it moves with the filter: a
     * search that leaves no pinned row visible must leave no gap either.
     */
    it('moves the pinned-group gap to the first visible unpinned row', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime', pinned: true}, {key: 'kids'}, {key: 'retro'}]);
        typeSearch('');

        const rows = /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll('[data-jump-list-search-text]')));
        expect(rows[1].classList.contains('path-nav-tag-row--group-start')).toBe(true);

        typeSearch('kids');
        expect(rows[1].classList.contains('path-nav-tag-row--group-start')).toBe(false);
    });

    it('focuses the box after the panel swaps in', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}]);
        document.getElementById('path-nav-tags-panel').dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));

        expect(document.activeElement?.id).toBe('path-nav-tags-search');
    });

    it('moves into the list with ArrowDown and back out with ArrowUp', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}]);
        const box = input('path-nav-tags-search');
        box.focus();

        box.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.tagKey).toBe('anime');

        document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.tagKey).toBe('kids');

        document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        expect(document.activeElement?.id).toBe('path-nav-tags-search');
    });

    /**
     * The thumbtack is a sibling of the row link, not a child of it, so a focused
     * one is not an `a[data-action]`. Resolved from the link alone the current row is
     * unknown, and every arrow press from a thumbtack jumps back to the top of the
     * list instead of moving one row.
     */
    it('moves relative to the row a focused thumbtack sits in', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}, {key: 'retro'}]);
        const pins = /** @type {HTMLElement[]} */ (
            Array.from(document.querySelectorAll('[data-action="path-nav-toggle-tag-pin"]'))
        );

        pins[1].focus();
        pins[1].dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.tagKey).toBe('retro');

        pins[1].focus();
        pins[1].dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true}));
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.tagKey).toBe('anime');
    });

    it('skips rows a search has hidden', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}]);
        const box = typeSearch('kids');
        box.focus();

        box.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.tagKey).toBe('kids');
    });

    it('activates the top visible row on Enter in the box', () => {
        bootNavBar();
        renderTagsPanel([{key: 'anime'}, {key: 'kids'}]);
        const box = typeSearch('kids');
        box.focus();

        box.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));

        expect(JSON.parse(input('filter-temp-filters').value)[0].values).toEqual(['kids']);
    });
});

// Escape inside an open panel

/**
 * The panel autofocuses a search box, so Escape is pressed inside the panel and
 * nowhere near the path input. Left to bubble it reaches global-events.js, whose
 * document handler closes the detail panel and blurs to BODY: the panel in front
 * stays open and something behind it disappears. The competing handler each case
 * registers is that one, standing in.
 */
describe('Escape inside a jump list', () => {
    /** @type {import('vitest').Mock} */
    let globalEscape;

    beforeEach(() => {
        globalEscape = vi.fn();
        document.addEventListener('keydown', globalEscape, true);
        document.addEventListener('keydown', globalEscape);
    });

    afterEach(() => {
        document.removeEventListener('keydown', globalEscape, true);
        document.removeEventListener('keydown', globalEscape);
    });

    /** Opens the tags list through its button, which is what puts it on the Escape stack. */
    function openTagsPanel() {
        /** @type {HTMLElement} */ (document.getElementById('path-nav-tags-btn')).click();
        return renderTagsPanel([{key: 'anime'}]);
    }

    it('closes the panel, restores focus to its button, and stops there', () => {
        bootNavBar();
        const panel = openTagsPanel();
        const button = /** @type {HTMLElement} */ (document.getElementById('path-nav-tags-btn'));
        expect(button.getAttribute('aria-expanded')).toBe('true');
        const box = input('path-nav-tags-search');
        box.focus();

        const event = new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true});
        box.dispatchEvent(event);

        expect(panel.hidden).toBe(true);
        expect(button.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement?.id).toBe('path-nav-tags-btn');
        expect(event.defaultPrevented).toBe(true);
        expect(globalEscape).not.toHaveBeenCalled();
    });

    it('works from a row as well as from the search box', () => {
        bootNavBar();
        const panel = openTagsPanel();
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-action="path-nav-tag-go"]'));
        link.focus();

        link.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));

        expect(panel.hidden).toBe(true);
        expect(globalEscape).not.toHaveBeenCalled();
    });

    /** A closed panel owns nothing, so the page behind keeps its own Escape. */
    it('leaves Escape alone when no panel is open', () => {
        bootNavBar();
        const panel = renderTagsPanel([{key: 'anime'}]);
        panel.hidden = true;

        input('path-nav-input').dispatchEvent(
            new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}),
        );

        expect(globalEscape).toHaveBeenCalled();
    });
});

// New tabs on the other three lists

describe('the other jump lists', () => {
    it.each(['recent-paths', 'favorites'])('clears the task scope before a %s path fetch', (list) => {
        bootNavBar();
        input('task-result-job-id').value = '42';
        input('task-result-job-id').dataset.taskLabel = 'Old task';
        input('filter-temp-filters').value = tagRules('anime');
        input('filter-work-folder-id').value = '8';
        const panel = /** @type {HTMLElement} */ (document.getElementById(`path-nav-${list}-panel`));
        panel.innerHTML = '<div data-path-list="' + (list === 'recent-paths' ? 'recent' : 'favorites') + '"><div data-path="/mnt/tv"><a data-path-list-choose href="/media?path=%2Fmnt%2Ftv"></a></div></div>';
        filters.submitFilters.mockImplementationOnce(() => {
            expect(input('task-result-job-id').value).toBe('');
            expect(input('task-result-job-id').dataset.taskLabel).toBe('');
            expect(input('filter-temp-filters').value).toBe('');
            expect(input('filter-work-folder-id').value).toBe('');
        });

        /** @type {HTMLElement} */ (panel.querySelector('[data-path-list-choose]') || panel.firstElementChild).click();

        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
        expect(input('path-nav-input').value).toBe('/mnt/tv');
    });

    /**
     * Opening a task's results is a jump whose results replace the folder and the library.
     * With Keep Filter Preset off it drops the preset too, so nothing intersects the results.
     */
    it('opens task results without intersecting any previous content scope', async () => {
        window.appState.jumpKeepsFilterPreset = false;
        bootNavBar();
        input('path-nav-input').value = '/mnt/tv';
        input('filter-path').value = '/mnt/tv';
        input('top-search').value = 'old search';
        input('filter-q').value = 'old search';
        input('preset-id').value = 'old-preset';
        input('filter-preset-id').value = 'old-preset';
        input('filter-library-ids').value = '3';
        input('filter-temp-filters').value = tagRules('anime');
        input('filter-work-folder-id').value = '8';
        input('filter-page').value = '4';
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a data-action="task-results-open" data-job-id="42" href="/media?task_result_job_id=42"></a>';
        const {fetchTable} = await import('app/presets');
        /** @type {import('vitest').Mock} */ (fetchTable).mockImplementationOnce(() => {
            for (const id of ['path-nav-input', 'filter-path', 'top-search', 'filter-q', 'filter-library-ids', 'filter-temp-filters', 'filter-work-folder-id']) {
                expect(input(id).value).toBe('');
            }
            expect(input('preset-id').value).toBe('__none__');
            expect(input('filter-preset-id').value).toBe('__none__');
            expect(input('task-result-job-id').value).toBe('42');
            expect(input('filter-page').value).toBe('1');
        });

        /** @type {HTMLElement} */ (panel.firstElementChild).click();

        expect(fetchTable).toHaveBeenCalledTimes(1);
    });

    it('leaves a ctrl-click on a recent or favorite path to the browser', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-recent-paths-panel'));
        panel.innerHTML = '<div data-path-list="recent"><div data-path="/mnt/tv"><a data-path-list-choose href="/media?path=%2Fmnt%2Ftv"></a></div></div>';
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-path-list-choose]'));

        const event = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    it('handles a plain click on a path row in place', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-recent-paths-panel'));
        panel.innerHTML = '<div data-path-list="recent"><div data-path="/mnt/tv"><a data-path-list-choose href="/media?path=%2Fmnt%2Ftv"></a></div></div>';
        const link = /** @type {HTMLElement} */ (panel.querySelector('[data-path-list-choose]'));

        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(input('path-nav-input').value).toBe('/mnt/tv');
        expect(filters.submitFilters).toHaveBeenCalled();
    });

    it('leaves a ctrl-click on a task-results row to the browser', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a data-action="task-results-open" data-job-id="42" data-label="Fix" href="/media?task_result_job_id=42"></a>';
        const link = /** @type {HTMLElement} */ (panel.firstElementChild);

        const event = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(input('task-result-job-id').value).toBe('');
    });

    it('handles a plain click on a task-results row in place', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a data-action="task-results-open" data-job-id="42" data-label="Fix" href="/media?task_result_job_id=42"></a>';
        const link = /** @type {HTMLElement} */ (panel.firstElementChild);

        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(input('task-result-job-id').value).toBe('42');
    });
});
