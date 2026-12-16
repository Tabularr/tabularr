import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {collectFilterParams} from "app/presets";
import {getSelectionPayload} from "app/selection-model";
import {appState} from "app/state";

/**
 * The server-verified selection count, shared by every surface that shows a selection
 * readout, such as the selection band, the right-click menus and the task picker.
 *
 * A file both selected on its own and covered by a selected ancestor folder counts once, and
 * only the server can deduplicate that, because a folder is selected as a path rather than
 * expanded into ids on the client. This module therefore debounces one shared request to
 * POST /ui/media/selection/summary and caches the answer against the selection it was
 * computed for. A consumer that will not wait for a round trip, such as a context menu or
 * the task picker, reads the cache, which is warm because the selection band refreshes on
 * every selection change.
 *
 * The answer also carries the files' size on disk, which the selection band shows.
 */

/** @type {string | null} */
let _cacheKey = null;
/** @type {number | null} */
let _cachedFiles = null;
let _cachedFolders = 0;
let _cachedSize = "";
/** @type {string | null} The selection whose last count failed, so its readouts stop waiting. */
let _failedKey = null;
/** @type {number | null} */
let _debounceTimer = null;
let _requestSeq = 0;

/** @type {Set<() => void>} The surfaces waiting for the next count, see whenSelectionCounted(). */
const _countedListeners = new Set();

const DEBOUNCE_MS = 150;

/** Returns the filter parameters shared by selection summary and trash requests. */
function selectionFilterParams() {
    const params = collectFilterParams();
    params.delete("sort");
    params.delete("dir");
    return params;
}

/**
 * The cache key of a selection under the filters. Every matching file stands for itself, so
 * its key skips sorting a list that can hold hundreds of thousands of ids.
 *
 * @param {{files: number[], folders: string[]}} payload
 * @returns {string}
 */
function computeSelectionKey(payload, params) {
    if (appState.selectAllMatching) {
        return "all|" + params.toString();
    }
    const files = [...payload.files].sort((a, b) => a - b);
    const folders = [...payload.folders].sort();
    return JSON.stringify(files) + "|" + JSON.stringify(folders) + "|" + params.toString();
}

/**
 * Best currently-known numbers, with no network call. `accurate` is true
 * when this reflects the server-computed dedup for the *exact* current
 * selection; otherwise it's a fast local upper-bound approximation
 * (selectedRowIds.size, which can overcount a file also covered by a
 * selected folder) shown immediately while the debounced fetch resolves.
 *
 * `detailed` says the size is the current selection's too. Every matching file selected has
 * an exact count at once, and its size arrives with the fetch. `failed` says the last count of
 * this selection failed, so a readout says so rather than wait for a count that is not coming.
 *
 * @returns {{files: number, folders: number, accurate: boolean, failed: boolean, detailed: boolean, size: string, key: string}}
 */
function getSelectionSummarySnapshot() {
    const payload = getSelectionPayload();
    const key = computeSelectionKey(payload, selectionFilterParams());
    const cached = key === _cacheKey && _cachedFiles !== null;
    const details = cached
        ? {failed: false, detailed: true, size: _cachedSize, key}
        : {failed: key === _failedKey, detailed: false, size: "", key};

    if (appState.selectAllMatching) {
        // Every matching file is selected, and selectedRowIds holds the whole filtered id
        // set from the eager fetch, so its size is exact.
        return {files: appState.selectedRowIds.size, folders: payload.folders.length, accurate: true, ...details};
    }
    if (cached) {
        return {files: /** @type {number} */ (_cachedFiles), folders: _cachedFolders, accurate: true, ...details};
    }

    return {files: payload.files.length, folders: payload.folders.length, accurate: false, ...details};
}

/**
 * Debounced fetch of the accurate deduped file count for the current
 * selection, with its size. No-ops for an empty selection, or when
 * the cache already matches this exact selection. Calls
 * `onUpdate()` once a fresh result lands for the selection that was current
 * when the request was fired, and also when the count failed, so a readout that waits for it
 * says that it failed. A response for a selection that has changed since is discarded, and a
 * selection whose count failed is asked about again at its next refresh.
 * @param {() => void} onUpdate
 */
function refreshSelectionSummary(onUpdate) {
    const payload = getSelectionPayload();
    if (payload.files.length === 0 && payload.folders.length === 0) {
        return;
    }
    const params = selectionFilterParams();
    const key = computeSelectionKey(payload, params);
    if (key === _cacheKey) {
        return;
    }

    if (_debounceTimer !== null) {
        window.clearTimeout(_debounceTimer);
    }
    const seq = ++_requestSeq;
    _debounceTimer = window.setTimeout(() => {
        _debounceTimer = null;
        void (async () => {
            const resp = await requestJson("/ui/media/selection/summary?" + params.toString(), {json: {files: payload.files, folders: payload.folders}});
            try {
                if (!resp.ok) {
                    throw new Error(resp.message);
                }
                const data = resp.data;
                if (!data?.ok) {
                    throw new Error(extractErrorMessage(data, "Unknown error"));
                }
                if (seq !== _requestSeq || key !== computeSelectionKey(getSelectionPayload(), selectionFilterParams())) {
                    return; // selection changed again since this request was fired.
                }
                _cacheKey = key;
                _failedKey = null;
                _cachedFiles = Number(data.files) || 0;
                _cachedFolders = Number(data.folders) || 0;
                _cachedSize = String(data.size || "");
            } catch (err) {
                console.warn("[selectionSummary] fetch failed:", err);
                if (seq !== _requestSeq) {
                    return;
                }
                _failedKey = key;
            }
            onUpdate();
            const waiting = [..._countedListeners];
            _countedListeners.clear();
            for (const listener of waiting) {
                listener();
            }
        })();
    }, DEBOUNCE_MS);
}

/**
 * Asks the server again for the count and size of the current selection, whose answer a live
 * update made old, as after a sync changed the size of a checked file. It sends the request
 * refreshSelectionSummary() sends, without its wait, and only for a selection whose answer is in
 * the cache, because a selection still being counted gets a fresh answer anyway. It resolves to
 * whether the cache took a new answer: one that failed, or that came for a selection that changed
 * meanwhile, leaves the cache as it was.
 *
 * @returns {Promise<boolean>}
 */
async function rereadSelectionSummary() {
    const payload = getSelectionPayload();
    const params = selectionFilterParams();
    const key = computeSelectionKey(payload, params);
    if (key !== _cacheKey || (payload.files.length === 0 && payload.folders.length === 0)) {
        return false;
    }
    const resp = await requestJson("/ui/media/selection/summary?" + params.toString(), {json: {files: payload.files, folders: payload.folders}});
    const data = resp.ok ? resp.data : null;
    if (!data?.ok || key !== _cacheKey || key !== computeSelectionKey(getSelectionPayload(), selectionFilterParams())) {
        return false;
    }
    _cachedFiles = Number(data.files) || 0;
    _cachedFolders = Number(data.folders) || 0;
    _cachedSize = String(data.size || "");
    return true;
}

/**
 * Runs `listener` once, when the server's count of the current selection next arrives or fails.
 *
 * A surface that read a snapshot that was not yet `accurate`, such as a menu opened right
 * after a click changed the selection, shows no count and says it here. It asks for no count of
 * its own, because the selection band already asked for one on the change, and a second
 * request would replace the band's. A listener is dropped when the selection is cleared.
 *
 * @param {() => void} listener
 */
function whenSelectionCounted(listener) {
    _countedListeners.add(listener);
}

/** Clears the cache. It is called when the selection is cleared. */
function resetSelectionSummaryCache() {
    _countedListeners.clear();
    _cacheKey = null;
    _cachedFiles = null;
    _cachedFolders = 0;
    _cachedSize = "";
    _failedKey = null;
    _requestSeq++;
    if (_debounceTimer !== null) {
        window.clearTimeout(_debounceTimer);
        _debounceTimer = null;
    }
}

export {getSelectionSummarySnapshot, refreshSelectionSummary, rereadSelectionSummary, resetSelectionSummaryCache, selectionFilterParams, whenSelectionCounted};
