/**
 * The empty-table overlay's fresh-install branch, the welcome a new install opens on.
 *
 * It says "No libraries yet.", draws the magnifier robot from its own pool, and offers Get
 * Started, which opens the setup on Welcome. Three things this pins:
 *
 * 1. The illustration comes from the server's pool rather than a static asset, so a missing
 * file never ships a broken image on the first page a new user sees.
 * 2. Get Started wears no `media-table-overlay-scan-link`, the class the delegated click
 * handler uses to launch a scan, so it navigates rather than firing a scan that a fresh
 * install can only refuse.
 * 3. The block is lifted a control height above the center, and leaves that lift behind for
 * the overlay's other states.
 *
 * Mirrors: web/assets/js/app/table-layout.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/presets', () => ({
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
    setMediaTableLoading: vi.fn(),
    fetchTable: vi.fn(),
}));

vi.mock('app/filters', () => ({
    submitFilters: vi.fn(),
    clearAllFiltersAndSubmit: vi.fn(),
}));

import {showEmptyOverlay} from 'app/table-layout';
import {appState} from 'app/state';

/** The robot the server publishes for the fresh-install welcome. */
const NO_LIBRARIES_POOL = ['/assets/img/robot/search-drive-magnifier.svg'];

/**
 * Renders the library combobox with or without real library options.
 * `hasConfiguredLibraries()` reads exactly this.
 * @param {boolean} configured
 */
function renderLibraryCombo(configured) {
    const options = configured
        ? [{value: '__all__', label: 'All'}, {value: 'movies', label: 'Movies'}]
        : [{value: '__all__', label: 'All'}];
    document.getElementById('library-preset-combo')
        .setAttribute('data-combo', JSON.stringify({options}));
}

const overlayInner = () => document.querySelector('.media-table-overlay-inner');

describe('empty-table overlay — fresh install, no libraries', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="filter-temp-filters" value="">
            <input type="hidden" id="filter-path" value="">
            <input type="hidden" id="filter-q" value="">
            <input type="hidden" id="filter-library-ids" value="">
            <input type="hidden" id="filter-preset-id" value="__none__">
            <input type="hidden" id="task-result-job-id" value="">
            <div id="library-preset-combo" data-combo='{"options":[]}'></div>
            <span id="scan-libraries-btn-wrap"><button id="scan-libraries-btn" data-scan-active="0"></button></span>
            <div id="media-table-overlay"><div class="media-table-overlay-inner"></div></div>
        `;
        appState.conditionLabels = [];
        appState.filterPresets = [];
        appState._pendingScanPath = null;
        appState._pendingScanError = null;
        window.mediaUiBootstrap.illustrations = {media_no_libraries: NO_LIBRARIES_POOL};
        window.mediaUiBootstrap.setupWelcomeUrl = '/setup/welcome';
        window.htmx = {trigger: vi.fn()};
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.mediaUiBootstrap.illustrations = {};
        delete window.mediaUiBootstrap.setupWelcomeUrl;
        delete window.htmx;
    });

    it('uses and escapes the URL supplied by the PHP bootstrap', () => {
        renderLibraryCombo(false);
        window.mediaUiBootstrap.setupWelcomeUrl = '/setup/welcome?from=empty&label="setup"';
        showEmptyOverlay();

        expect(overlayInner().querySelector('a').getAttribute('href')).toBe(window.mediaUiBootstrap.setupWelcomeUrl);
        expect(overlayInner().querySelector('a').attributes.length).toBe(2);
    });

    it('says what is missing and what Setup does, and draws the magnifier robot', () => {
        renderLibraryCombo(false);
        showEmptyOverlay();

        expect(overlayInner().querySelector('.empty-state__title').textContent).toBe('No libraries yet.');
        expect(overlayInner().querySelector('.empty-state__hint').textContent)
            .toBe('Setup connects your apps, finds your libraries, and runs the first scan.');
        const img = overlayInner().querySelector('.empty-state__art > img.empty-state__illustration');
        expect(img.getAttribute('src')).toBe(NO_LIBRARIES_POOL[0]);
    });

    it('renders no <img> at all when the pool is empty, rather than a broken one', () => {
        window.mediaUiBootstrap.illustrations = {};
        renderLibraryCombo(false);

        showEmptyOverlay();

        expect(overlayInner().querySelector('img')).toBeNull();
        expect(overlayInner().textContent).toContain('No libraries yet.');
    });

    it('sends Get Started to the setup on Welcome and starts no scan', () => {
        renderLibraryCombo(false);
        showEmptyOverlay();

        const link = overlayInner().querySelector('a');
        expect(link.textContent.trim()).toBe('Get Started');
        expect(link.getAttribute('href')).toBe('/setup/welcome');
        // The behavior hook must NOT be on this link, or a click fires a scan.
        expect(link.classList.contains('media-table-overlay-scan-link')).toBe(false);
        expect(link.classList.contains('btn')).toBe(true);
        expect(link.classList.contains('btn--primary')).toBe(true);

        const event = new window.MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('lifts the welcome above the center and drops the lift for the next state', () => {
        renderLibraryCombo(false);
        showEmptyOverlay();
        expect(overlayInner().classList.contains('is-lifted')).toBe(true);

        renderLibraryCombo(true);
        showEmptyOverlay();
        expect(overlayInner().classList.contains('is-lifted')).toBe(false);
    });

    it('still launches a scan from "Start a library scan" when libraries exist', () => {
        renderLibraryCombo(true);
        showEmptyOverlay();

        const link = overlayInner().querySelector('a.media-table-overlay-scan-link');
        expect(link.textContent).toBe('Start a library scan');
        expect(link.classList.contains('media-table-overlay-link')).toBe(true);

        const event = new window.MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        expect(window.htmx.trigger.mock.calls[0][0].id).toBe('scan-libraries-btn');
    });
});
