/**
 * Tests for selection-summary.js. The debounced, server-verified selection
 * count shared by the selection band, context menus, and task picker.
 *
 * Contracts locked in here:
 * - snapshot is an immediate local upper bound until the server dedup lands;
 * - one shared fetch per settled selection (debounced), cached by exact key;
 * - a response for a since-changed selection is discarded (seq guard);
 * - selectAllMatching counts at once and fetches only the size;
 * - an empty selection never fetches.
 *
 * Mirrors: web/assets/js/app/selection-summary.js
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

// selection-summary only needs the filter params; mock presets so its deep
// import chain (comboboxes, builders, bootstrap) stays out of this test.
vi.mock('app/presets', () => ({
    collectFilterParams: vi.fn(() => new URLSearchParams()),
}));

import {
    getSelectionSummarySnapshot,
    refreshSelectionSummary,
    rereadSelectionSummary,
    resetSelectionSummaryCache,
    whenSelectionCounted,
} from 'app/selection-summary';
import { appState } from 'app/state';
import { collectFilterParams } from 'app/presets';

const DEBOUNCE_MS = 150;

/** @param {{files?: number, folders?: number, ok?: boolean}} body */
function summaryResponse(body) {
    return Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, files: 0, folders: 0, ...body }),
    });
}

describe('selection-summary', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let fetchMock;

    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock = vi.fn(() => summaryResponse({ files: 1 }));
        vi.stubGlobal('fetch', fetchMock);
        appState.selectedRowIds.clear();
        appState.selectedFolderPaths.clear();
        appState.selectedFileIdToPath.clear();
        appState.selectAllMatching = false;
        resetSelectionSummaryCache();
        vi.mocked(collectFilterParams).mockImplementation(() => new URLSearchParams());
    });

    afterEach(() => {
        resetSelectionSummaryCache();
        vi.unstubAllGlobals();
        vi.useRealTimers();
        appState.selectedRowIds.clear();
        appState.selectedFolderPaths.clear();
        appState.selectedFileIdToPath.clear();
        appState.selectAllMatching = false;
    });

    it('snapshot is a local, non-accurate upper bound before any fetch', () => {
        appState.selectedRowIds.add(1);
        appState.selectedRowIds.add(2);

        const snap = getSelectionSummarySnapshot();
        expect(snap.files).toBe(2);
        expect(snap.folders).toBe(0);
        expect(snap.accurate).toBe(false);
    });

    it('selectAllMatching counts at once and fetches only the size', async () => {
        appState.selectAllMatching = true;
        appState.selectedRowIds.add(1);
        appState.selectedRowIds.add(2);
        appState.selectedRowIds.add(3);

        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 3, folders: 0, accurate: true, detailed: false });

        fetchMock.mockImplementation(() => summaryResponse({ files: 3, size: '4.20 GB' }));
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 3, detailed: true, size: '4.20 GB' });
    });

    it('keeps the size the server answers with the count', async () => {
        appState.selectedRowIds.add(1);
        appState.selectedRowIds.add(2);
        fetchMock.mockImplementation(() => summaryResponse({ files: 2, size: '3.10 GB' }));

        expect(getSelectionSummarySnapshot()).toMatchObject({ detailed: false, size: '' });
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();

        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 2, accurate: true, detailed: true, size: '3.10 GB' });
        resetSelectionSummaryCache();
        expect(getSelectionSummarySnapshot()).toMatchObject({ detailed: false, size: '' });
    });

    it('empty selection never fetches', async () => {
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('caches the server-deduped count and flips the snapshot to accurate', async () => {
        appState.selectedRowIds.add(1);
        appState.selectedRowIds.add(2);
        fetchMock.mockImplementation(() => summaryResponse({ files: 1, folders: 0 }));

        const onUpdate = vi.fn();
        refreshSelectionSummary(onUpdate);
        await vi.advanceTimersByTimeAsync(DEBOUNCE_MS + 10);

        expect(onUpdate).toHaveBeenCalledTimes(1);
        // Server said the two ids dedupe to one file (e.g. folder overlap).
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 1, folders: 0, accurate: true });
    });

    it('tells a waiting surface once, when the count arrives, and forgets it when the selection is cleared', async () => {
        appState.selectedRowIds.add(1);
        appState.selectedFolderPaths.add('/library/Show');
        fetchMock.mockImplementation(() => summaryResponse({ files: 9, folders: 1 }));
        const waiting = vi.fn();
        const cleared = vi.fn();

        refreshSelectionSummary(() => {});
        whenSelectionCounted(waiting);
        await vi.runAllTimersAsync();
        expect(waiting).toHaveBeenCalledTimes(1);
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 9, accurate: true });

        whenSelectionCounted(cleared);
        resetSelectionSummaryCache();
        appState.selectedRowIds.add(2);
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(cleared).not.toHaveBeenCalled();
        expect(waiting).toHaveBeenCalledTimes(1);
    });

    it('debounces a burst of refreshes into a single fetch', async () => {
        appState.selectedRowIds.add(1);
        for (let i = 0; i < 25; i++) {
            refreshSelectionSummary(() => {});
        }
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('does not re-fetch when the cache already matches the exact selection', async () => {
        appState.selectedRowIds.add(1);
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('rechecks the same selection when filters change', async () => {
        appState.selectedFolderPaths.add('/library/season');
        fetchMock.mockImplementationOnce(() => summaryResponse({ files: 13, folders: 1 }))
            .mockImplementationOnce(() => summaryResponse({ files: 2, folders: 1 }));
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(getSelectionSummarySnapshot().files).toBe(13);

        vi.mocked(collectFilterParams).mockImplementation(() => new URLSearchParams('q=S01E01'));
        expect(getSelectionSummarySnapshot().accurate).toBe(false);
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 2, folders: 1, accurate: true });
    });

    it('discards a late response for a since-changed selection (seq guard)', async () => {
        appState.selectedRowIds.add(1);

        // First request: response is deferred so we can land it late.
        /** @type {(value: *) => void} */
        let resolveFirst = () => {};
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => {
            resolveFirst = resolve;
        }));
        const staleUpdate = vi.fn();
        refreshSelectionSummary(staleUpdate);
        await vi.advanceTimersByTimeAsync(DEBOUNCE_MS + 10); // fetch #1 in flight

        // Selection changes; a newer refresh supersedes the in-flight one.
        appState.selectedRowIds.add(2);
        fetchMock.mockImplementationOnce(() => summaryResponse({ files: 2 }));
        const freshUpdate = vi.fn();
        refreshSelectionSummary(freshUpdate);
        await vi.advanceTimersByTimeAsync(DEBOUNCE_MS + 10);
        expect(freshUpdate).toHaveBeenCalledTimes(1);

        // The stale response lands afterwards. It must not clobber the cache.
        resolveFirst({ ok: true, json: () => Promise.resolve({ ok: true, files: 99, folders: 0 }) });
        await vi.runAllTimersAsync();

        expect(staleUpdate).not.toHaveBeenCalled();
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 2, folders: 0, accurate: true });
    });

    it('a count that fails ends the wait, so no readout says it counts for good', async () => {
        appState.selectedFolderPaths.add('/library/season');
        fetchMock.mockImplementationOnce(() => Promise.resolve({
            ok: false,
            status: 500,
            json: () => Promise.resolve({ ok: false, error: 'The database is busy.' }),
        }));
        const update = vi.fn();
        const waiting = vi.fn();
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        whenSelectionCounted(waiting);
        refreshSelectionSummary(update);
        await vi.runAllTimersAsync();

        expect(update).toHaveBeenCalledTimes(1);
        expect(waiting).toHaveBeenCalledTimes(1);
        expect(getSelectionSummarySnapshot()).toMatchObject({ folders: 1, accurate: false, failed: true });
    });

    it('asks again for a selection whose count failed, and forgets the failure once it is counted', async () => {
        appState.selectedFolderPaths.add('/library/season');
        fetchMock.mockImplementationOnce(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: false, error: 'The database is busy.' }),
        })).mockImplementationOnce(() => summaryResponse({ files: 13, folders: 1 }));
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(getSelectionSummarySnapshot().failed).toBe(true);

        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 13, accurate: true, failed: false });
    });

    /** A live update of a checked file asks the same request again, and the cache takes its answer. */
    it('reads a counted selection again with the request the selection makes', async () => {
        appState.selectedRowIds.add(1);
        appState.selectedRowIds.add(2);
        fetchMock.mockImplementation(() => summaryResponse({ files: 2, size: '1.19 GB' }));
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        fetchMock.mockImplementation(() => summaryResponse({ files: 2, size: '1.84 GB' }));

        await expect(rereadSelectionSummary()).resolves.toBe(true);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1][0]).toBe(fetchMock.mock.calls[0][0]);
        expect(fetchMock.mock.calls[1][1].body).toBe(fetchMock.mock.calls[0][1].body);
        expect(getSelectionSummarySnapshot()).toMatchObject({ files: 2, detailed: true, size: '1.84 GB' });
    });

    it('reads nothing for a selection not counted yet, and keeps the cache when the answer fails or comes late', async () => {
        appState.selectedRowIds.add(1);
        await expect(rereadSelectionSummary()).resolves.toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();

        fetchMock.mockImplementation(() => summaryResponse({ files: 1, size: '700 MB' }));
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        fetchMock.mockImplementationOnce(() => Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: false, error: 'busy' }) }));
        await expect(rereadSelectionSummary()).resolves.toBe(false);
        expect(getSelectionSummarySnapshot().size).toBe('700 MB');

        let answer = () => {};
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve({ ok: true, json: () => Promise.resolve({ ok: true, files: 1, size: '9 GB' }) });
        }));
        const late = rereadSelectionSummary();
        appState.selectedRowIds.add(2);
        answer();
        await expect(late).resolves.toBe(false);
        appState.selectedRowIds.delete(2);
        expect(getSelectionSummarySnapshot().size).toBe('700 MB');
    });

    it('resetSelectionSummaryCache clears cached numbers and cancels the pending fetch', async () => {
        appState.selectedRowIds.add(1);
        refreshSelectionSummary(() => {});
        resetSelectionSummaryCache(); // before the debounce fires
        await vi.runAllTimersAsync();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(getSelectionSummarySnapshot().accurate).toBe(false);
    });
});
