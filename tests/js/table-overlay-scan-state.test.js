/**
 * The empty-table overlay while a library scan is running.
 *
 * The bug this pins: a first scan over an empty library produces no rows until its
 * file walk ends, and for that whole time the overlay said "Scan not started.". Over a
 * running scan, with a link offering to start another one.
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

const submitFilters = vi.fn();
vi.mock('app/filters', () => ({
    submitFilters: (...args) => submitFilters(...args),
    clearAllFiltersAndSubmit: vi.fn(),
}));

import {fetchTableIfRowsArrivedUnderEmptyOverlay, fetchTableIfScanningOverlayShown, refreshEmptyOverlayIfShown, showEmptyOverlay} from 'app/table-layout';
import {appState} from 'app/state';

/**
 * @param {boolean} active
 * @param {{jobId?: number, skipped?: number}} [lastCompleted] The last scan that ran to
 * completion, as the server-rendered button carries it. Omitted means none ever has.
 */
function renderScanButton(active, lastCompleted = {}) {
    document.getElementById('scan-libraries-btn-wrap').innerHTML =
        `<button id="scan-libraries-btn" data-scan-active="${active ? '1' : '0'}"` +
        ` data-scan-last-completed-id="${lastCompleted.jobId ?? 0}"` +
        ` data-scan-last-completed-skipped="${lastCompleted.skipped ?? 0}"></button>`;
}

const overlayText = () => document.querySelector('.media-table-overlay-inner').textContent;

beforeEach(() => {
    window.mediaUiBootstrap.librarySettingsUrl = '/settings/libraries';
    window.mediaUiBootstrap.dashboardUrl = '/tasks';
});

afterEach(() => {
    delete window.mediaUiBootstrap.librarySettingsUrl;
    delete window.mediaUiBootstrap.dashboardUrl;
});

describe('empty-table overlay — scan in progress', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="filter-temp-filters" value="">
            <input type="hidden" id="filter-path" value="">
            <input type="hidden" id="filter-q" value="">
            <input type="hidden" id="filter-library-ids" value="">
            <input type="hidden" id="filter-preset-id" value="__none__">
            <input type="hidden" id="task-result-job-id" value="">
            <div id="library-preset-combo" data-combo='{"options":[{"value":"__all__","label":"All"},{"value":"movies","label":"Movies"}]}'></div>
            <span id="scan-libraries-btn-wrap"></span>
            <div id="media-table-overlay"><div class="media-table-overlay-inner"></div></div>
        `;
        appState.conditionLabels = [];
        appState.filterPresets = [];
        appState._pendingScanPath = null;
        appState._pendingScanError = null;
        submitFilters.mockClear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('says the scan is running instead of "Scan not started."', () => {
        renderScanButton(true);

        showEmptyOverlay();

        expect(overlayText()).toContain('Scanning');
        expect(overlayText()).not.toContain('Scan not started.');
        // No "start a scan" link either. There is already one running.
        expect(document.querySelector('.media-table-overlay-scan-link')).toBeNull();
    });

    it('names a folder that is not on disk whole, a backslash in its name included', () => {
        appState._pendingScanError = {path: '/media/AC\\DC', message: 'No such folder.'};

        showEmptyOverlay();

        expect(overlayText()).toContain('"AC\\DC"');
    });

    it('still offers a scan when none is running', () => {
        renderScanButton(false);

        showEmptyOverlay();

        expect(overlayText()).toContain('Scan not started.');
        expect(document.querySelector('.media-table-overlay-scan-link')).not.toBeNull();
    });

    it('picks up a scan that starts after the overlay is already showing', () => {
        renderScanButton(false);
        showEmptyOverlay();
        expect(overlayText()).toContain('Scan not started.');

        // What the scan-button wrapper's swap does: new state, then a re-read.
        renderScanButton(true);
        refreshEmptyOverlayIfShown();

        expect(overlayText()).toContain('Scanning');
    });

    it('fetches the table when the scan it was watching finishes', () => {
        renderScanButton(true);
        showEmptyOverlay();

        renderScanButton(false);
        refreshEmptyOverlayIfShown();

        // Rows exist now; re-rendering "Scan not started." over them would be a lie.
        expect(submitFilters).toHaveBeenCalledTimes(1);
        expect(overlayText()).toContain('Scanning');
    });

    it('fetches the table once when a scanned row arrives under the overlay', () => {
        renderScanButton(true);
        showEmptyOverlay();
        document.getElementById('media-table-overlay').classList.add('is-visible');

        // The overlay covers the table, so a row inserted under it would stay hidden
        // until the scan ends. The fetch brings it in and swaps the overlay away.
        expect(fetchTableIfScanningOverlayShown()).toBe(true);
        expect(submitFilters).toHaveBeenCalledTimes(1);

        // The rest of the burst takes the ordinary row-mutation path.
        expect(fetchTableIfScanningOverlayShown()).toBe(false);
        expect(submitFilters).toHaveBeenCalledTimes(1);
    });

    it('does not fetch for a row when the overlay is not the scanning one', () => {
        renderScanButton(false);
        showEmptyOverlay();
        document.getElementById('media-table-overlay').classList.add('is-visible');

        expect(fetchTableIfScanningOverlayShown()).toBe(false);
        expect(submitFilters).not.toHaveBeenCalled();
    });

    it('fetches the table when rows arrive under an empty state that is not the scanning one', () => {
        // On a lab guest the table was filtered to a library the scan had not reached, so it
        // said that no files match. The library's files then arrived and were drawn behind
        // that message, which only a table swap takes down.
        renderScanButton(false);
        showEmptyOverlay();
        document.getElementById('media-table-overlay').classList.add('is-visible');

        expect(fetchTableIfRowsArrivedUnderEmptyOverlay(0)).toBe(false);
        expect(submitFilters).not.toHaveBeenCalled();

        expect(fetchTableIfRowsArrivedUnderEmptyOverlay(3)).toBe(true);
        expect(submitFilters).toHaveBeenCalledTimes(1);
    });

    it('fetches nothing for arriving rows while no empty state shows', () => {
        const overlay = document.getElementById('media-table-overlay');
        expect(fetchTableIfRowsArrivedUnderEmptyOverlay(3)).toBe(false);

        overlay.classList.add('is-visible');
        overlay.dataset.overlayMode = 'loading';
        expect(fetchTableIfRowsArrivedUnderEmptyOverlay(3)).toBe(false);
        expect(submitFilters).not.toHaveBeenCalled();
    });

    it('leaves a loading overlay alone', () => {
        renderScanButton(true);
        const overlay = document.getElementById('media-table-overlay');
        overlay.classList.add('is-visible');
        overlay.dataset.overlayMode = 'loading';
        overlay.querySelector('.media-table-overlay-inner').textContent = 'Loading…';

        refreshEmptyOverlayIfShown();

        expect(overlayText()).toBe('Loading…');
    });
});

/**
 * The empty-table overlay AFTER a scan has finished.
 *
 * The bug this pins is the second half of the 2026-08-16 VM install: the scan ran,
 * walked 942 files, indexed none of them because no configured library owned their
 * paths, and the table went back to "Scan not started.", the one sentence that was
 * certainly untrue, with a link offering to run the scan that had just run.
 */
describe('empty-table overlay — a scan already completed', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="filter-temp-filters" value="">
            <input type="hidden" id="filter-path" value="">
            <input type="hidden" id="filter-q" value="">
            <input type="hidden" id="filter-library-ids" value="">
            <input type="hidden" id="filter-preset-id" value="__none__">
            <input type="hidden" id="task-result-job-id" value="">
            <div id="library-preset-combo" data-combo='{"options":[{"value":"__all__","label":"All"},{"value":"movies","label":"Movies"}]}'></div>
            <span id="scan-libraries-btn-wrap"></span>
            <div id="media-table-overlay"><div class="media-table-overlay-inner"></div></div>
        `;
        appState.conditionLabels = [];
        appState.filterPresets = [];
        appState._pendingScanPath = null;
        appState._pendingScanError = null;
        submitFilters.mockClear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('does not claim the scan never started', () => {
        renderScanButton(false, {jobId: 41, skipped: 0});

        showEmptyOverlay();

        expect(overlayText()).not.toContain('Scan not started.');
        expect(overlayText()).toContain('Scan finished, but no files were indexed.');
        // …and it must not offer to start the scan that just ran.
        expect(document.querySelector('.media-table-overlay-scan-link')).toBeNull();
    });

    it('names the cause when the scan refused files no library owned', () => {
        renderScanButton(false, {jobId: 42, skipped: 942});

        showEmptyOverlay();

        expect(overlayText()).toContain('No configured library path owns');
        // The actionable destination is the library paths, not the task log: the count
        // says what happened, the paths are what the user has to change.
        const link = document.querySelector('.media-table-overlay-link');
        expect(link.getAttribute('href')).toBe('/settings/libraries');
    });

    it('says the library is simply empty when nothing was refused', () => {
        renderScanButton(false, {jobId: 43, skipped: 0});

        showEmptyOverlay();

        expect(overlayText()).toContain('found nothing to index');
        expect(overlayText()).not.toContain('No configured library path owns');
        expect(document.querySelector('.media-table-overlay-link').getAttribute('href'))
            .toBe('/tasks?job=43');
    });

    it('still says "Scan not started." when no scan has ever completed', () => {
        renderScanButton(false, {jobId: 0, skipped: 0});

        showEmptyOverlay();

        expect(overlayText()).toContain('Scan not started.');
        expect(document.querySelector('.media-table-overlay-scan-link')).not.toBeNull();
    });

    it('a running scan outranks a completed one', () => {
        renderScanButton(true, {jobId: 44, skipped: 12});

        showEmptyOverlay();

        // Live state first: what happened last time is history the moment a scan is live.
        expect(overlayText()).toContain('Scanning');
        expect(overlayText()).not.toContain('Scan finished');
    });

    /**
     * Start First Scan pressed over "Scan not started.", where the page learns of the scan only
     * once it has finished, because its pushes went out before the page's stream opened or the
     * hub's pushes do not reach the page. The scan filled the library, so the table is fetched
     * rather than "Scan finished, but no files were indexed." painted over the rows.
     */
    it('fetches the table when it learns of a finished scan it never saw running', () => {
        renderScanButton(false);
        showEmptyOverlay();
        expect(overlayText()).toContain('Scan not started.');

        renderScanButton(false, {jobId: 46, skipped: 0});
        refreshEmptyOverlayIfShown();

        expect(submitFilters).toHaveBeenCalledTimes(1);
        expect(overlayText()).not.toContain('Scan finished, but no files were indexed.');

        // A fetch that comes back still empty draws the finished message, and the next
        // re-read of the same button fetches nothing more.
        showEmptyOverlay();
        expect(overlayText()).toContain('Scan finished, but no files were indexed.');
        refreshEmptyOverlayIfShown();
        expect(submitFilters).toHaveBeenCalledTimes(1);
    });

    it('fetches the table when a later scan finishes over an earlier finished one', () => {
        renderScanButton(false, {jobId: 46, skipped: 0});
        showEmptyOverlay();

        renderScanButton(false, {jobId: 47, skipped: 0});
        refreshEmptyOverlayIfShown();

        expect(submitFilters).toHaveBeenCalledTimes(1);
    });

    it('reaches the finished message through the refetch, not over the running one', () => {
        renderScanButton(true);
        showEmptyOverlay();
        expect(overlayText()).toContain('Scanning');

        // What the scan-button wrapper's swap does when the run ends: the button now
        // carries the completed job, and the overlay re-reads it.
        renderScanButton(false, {jobId: 45, skipped: 942});
        refreshEmptyOverlayIfShown();

        // It re-FETCHES and leaves the overlay alone. Rows may exist now, and painting
        // any empty state over them would be a lie. The fetch is what decides.
        expect(submitFilters).toHaveBeenCalledTimes(1);
        expect(overlayText()).toContain('Scanning');

        // …and when that fetch comes back still empty, this is the message it gets.
        // not the "Scan not started." the VM install was left staring at.
        showEmptyOverlay();
        expect(overlayText()).toContain('No configured library path owns');
    });
});
