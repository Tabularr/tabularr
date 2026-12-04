/**
 * Tests for detail-panel.js. ResolveScopeTitleId, deriveParentPathFromFilePath
 * and normalizeAutoScanPath.
 *
 * Mirrors: web/assets/js/app/detail-panel.js
 */

import { describe, it, expect, afterEach, beforeAll, vi } from 'vitest';
import {
    resolveScopeTitleId,
    deriveParentPathFromFilePath,
    normalizeAutoScanPath,
    isAbortError,
    processDetailHtmxMounts,
    loadTitleInDetailShell,
    closeDetailPanel,
    reloadDetailPanel,
    openDetailForFile,
    nextBackdropImage,
} from 'app/detail-panel';
import { appState } from 'app/state';
import {installActionDelegation} from 'app/actions';

/** @type {any} */
let grid = null;

vi.mock('app/media-grid', () => ({getMediaGrid: () => grid, onMediaGrid: () => () => {}}));

// Every install adds another document listener, so the file installs the delegation once.
beforeAll(() => installActionDelegation());

describe('cast photo fallback', () => {
    it('asks again for a photo the server was busy for, before it reveals the initials', () => {
        vi.useFakeTimers();
        document.body.innerHTML = `<div class="detail-cast-photo">
            <span class="detail-cast-initials">AL</span>
            <img src="/people/8/photo" alt="" data-action-error="detail-panel.cast-photo-fallback">
        </div>`;
        const photo = document.querySelector('img');
        photo.dispatchEvent(new Event('error'));
        expect(photo.hidden).toBe(false);
        expect(photo.classList.contains('is-picture-waiting')).toBe(true);
        vi.runOnlyPendingTimers();
        expect(photo.getAttribute('src')).toBe('/people/8/photo?retry=1');
        photo.dispatchEvent(new Event('error'));
        vi.runOnlyPendingTimers();
        expect(photo.getAttribute('src')).toBe('/people/8/photo?retry=2');
        photo.dispatchEvent(new Event('error'));
        expect(photo.hidden).toBe(true);
        vi.useRealTimers();
    });

    it('reveals initials when a photo error occurs in a newly inserted panel', () => {
        document.body.innerHTML = `<div class="detail-cast-photo">
            <span class="detail-cast-initials">AL</span>
            <img src="/people/8/photo" alt="" data-action-error="detail-panel.cast-photo-fallback">
        </div>`;
        const photo = document.querySelector('img');
        expect(photo.hidden).toBe(false);
        failFully(photo);
        expect(photo.hidden).toBe(true);
        expect(document.querySelector('.detail-cast-initials').textContent).toBe('AL');
    });
});

describe('header artwork fallback', () => {
    /**
     * @param {Array<{url: string, look: string}>} next
     * @returns {{backdrop: HTMLElement, probe: HTMLImageElement}}
     */
    function mountBackdrop(next) {
        document.body.innerHTML = `<div class="media-detail__backdrop" style="background-image:url(/media/9/artwork?type=banner)">
            <img src="/media/9/artwork?type=banner" data-action-error="detail-panel.header-fallback" hidden alt="">
        </div>`;
        const probe = /** @type {HTMLImageElement} */ (document.querySelector('img'));
        probe.dataset.backdropNext = JSON.stringify(next);
        return {backdrop: /** @type {HTMLElement} */ (document.querySelector('.media-detail__backdrop')), probe};
    }

    it('walks every image in turn, blurring a poster and leaving the placeholder sharp', () => {
        const {backdrop, probe} = mountBackdrop([
            {url: '/media/9/artwork?type=fanart', look: 'art'},
            {url: '/media/9/artwork?type=poster', look: 'poster'},
            {url: '/assets/img/title-header-placeholder.jpg', look: 'placeholder'},
        ]);

        failFully(probe);
        expect(backdrop.style.backgroundImage).toContain('type=fanart');
        expect(backdrop.dataset.backdrop).toBeUndefined();
        expect(probe.getAttribute('src')).toContain('type=fanart');

        failFully(probe);
        expect(backdrop.style.backgroundImage).toContain('type=poster');
        expect(backdrop.dataset.backdrop).toBe('poster');

        failFully(probe);
        expect(backdrop.style.backgroundImage).toContain('title-header-placeholder.jpg');
        expect(backdrop.dataset.backdrop).toBe('placeholder');
    });

    it('moves the backdrop to a try only once the probe has loaded it', () => {
        vi.useFakeTimers();
        try {
            const {backdrop, probe} = mountBackdrop([]);

            probe.dispatchEvent(new Event('error'));
            vi.runOnlyPendingTimers();
            expect(probe.getAttribute('src')).toBe('/media/9/artwork?type=banner&retry=1');
            expect(backdrop.style.backgroundImage).not.toContain('retry=1');

            probe.dispatchEvent(new Event('load'));
            expect(backdrop.style.backgroundImage).toContain('retry=1');
        } finally {
            vi.useRealTimers();
        }
    });

    it('clears the backdrop once the last image fails', () => {
        const {backdrop, probe} = mountBackdrop([{url: '/media/9/artwork?type=poster', look: 'poster'}]);

        failFully(probe);
        failFully(probe);

        expect(backdrop.style.backgroundImage).toBe('');
        expect(backdrop.dataset.backdrop).toBeUndefined();
        expect(document.querySelector('img')).toBeNull();
    });

    it('reads an unreadable list as empty', () => {
        const {probe} = mountBackdrop([]);
        probe.dataset.backdropNext = '{not json';

        expect(nextBackdropImage(probe)).toBeNull();
    });
});

describe('detail HTMX mounts', () => {
    it('processes only explicitly marked controls, not the detail SSE root', () => {
        document.body.innerHTML = `
            <section id="media-detail-panel" hx-ext="sse">
                <span data-detail-htmx-mount hx-get="/partials/title/42/details" hx-trigger="mouseenter once"></span>
            </section>`;
        const previousHtmx = window.htmx;
        window.htmx = {process: vi.fn()};

        try {
            const panel = document.getElementById('media-detail-panel');
            processDetailHtmxMounts(panel);

            expect(window.htmx.process).toHaveBeenCalledTimes(1);
            expect(window.htmx.process).toHaveBeenCalledWith(
                panel.querySelector('[data-detail-htmx-mount]'),
            );
            expect(window.htmx.process).not.toHaveBeenCalledWith(panel);
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });
});

describe('inline title tag lane', () => {
    it('is fitted when the panel is inserted, which fires no HTMX swap', () => {
        document.body.innerHTML = `
            <section id="media-detail-panel">
                <div id="title-tags-42" class="title-tag-lane" data-title-tag-fit>
                    <a class="title-tag-chip" data-width="100">A</a>
                    <a class="title-tag-chip" data-width="100">B</a>
                    <span class="title-tag-chip title-tag-overflow" data-title-tag-overflow hidden data-width="40">
                        <span class="title-tag-chip-label">+0</span>
                        <span data-title-tag-hover-panel hidden><span class="title-tag-tooltip-chips"></span></span>
                    </span>
                </div>
            </section>`;
        const lane = document.getElementById('title-tags-42');
        Object.defineProperty(lane, 'clientWidth', {configurable: true, value: 150});
        const rect = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function () {
            return /** @type {DOMRect} */ ({width: Number(this.dataset.width) || 0});
        });

        try {
            processDetailHtmxMounts(document.getElementById('media-detail-panel'));

            const [first, second] = lane.querySelectorAll('a.title-tag-chip');
            expect([first.hidden, second.hidden]).toEqual([false, true]);
            expect(lane.querySelector('[data-title-tag-overflow]').hidden).toBe(false);
        } finally {
            rect.mockRestore();
            document.body.innerHTML = '';
        }
    });
});

describe('back to the library', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        appState.selectedRowIds.clear();
    });

    it("closes the detail from the band's button", () => {
        document.body.innerHTML = `
            <section id="media-detail-panel"><button type="button" data-action="detail-panel.back">Back</button></section>
            <section id="library-stats-panel"></section>
        `;

        document.querySelector('[data-action="detail-panel.back"]').click();

        expect(document.getElementById('media-detail-panel').innerHTML).toBe('');
    });

    it('closes the detail on Escape while it shows, and only then', () => {
        document.body.innerHTML = '<section id="media-detail-panel"><p>Detail</p></section>';
        const escape = () => window.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));

        document.dispatchEvent(new CustomEvent('media-panel:layout', {detail: {layout: 'idle'}}));
        escape();
        expect(document.getElementById('media-detail-panel').innerHTML).toBe('<p>Detail</p>');

        document.dispatchEvent(new CustomEvent('media-panel:layout', {detail: {layout: 'details'}}));
        escape();
        expect(document.getElementById('media-detail-panel').innerHTML).toBe('');
    });

    it('unchecks the one checked file it shows, or the panel would show it again', () => {
        document.body.innerHTML = '<section id="media-detail-panel"><p>Detail</p></section>';
        appState.selectedRowIds.add(7);

        document.dispatchEvent(new CustomEvent('media-panel:layout', {detail: {layout: 'details'}}));
        window.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));

        expect(appState.selectedRowIds.size).toBe(0);
    });
});

describe('reloadDetailPanel()', () => {
    afterEach(() => {
        closeDetailPanel();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('fetches the open title again in place and keeps focus where it is', async () => {
        document.body.innerHTML = '<section id="media-detail-panel" tabindex="-1"></section><button type="button" id="elsewhere">Save</button>';
        const fetchMock = vi.fn(async () => ({ok: true, text: async () => '<p class="first">First</p>'}));
        vi.stubGlobal('fetch', fetchMock);
        loadTitleInDetailShell(42);
        const panel = document.getElementById('media-detail-panel');
        await vi.waitFor(() => expect(panel.querySelector('.first')).not.toBeNull());
        panel.hidden = false;
        document.getElementById('elsewhere').focus();
        fetchMock.mockImplementation(async () => ({ok: true, text: async () => '<p class="second">Second</p>'}));

        reloadDetailPanel();

        await vi.waitFor(() => expect(panel.querySelector('.second')).not.toBeNull());
        expect(fetchMock).toHaveBeenLastCalledWith('/title/42/detail', expect.objectContaining({method: 'GET'}));
        expect(document.activeElement?.id).toBe('elsewhere');
    });

    it('gives focus back to the control in the panel that had it', async () => {
        document.body.innerHTML = '<section id="media-detail-panel"></section>';
        const panelHtml = '<input id="title-tag-menu-42-input">';
        vi.stubGlobal('fetch', vi.fn(async () => ({ok: true, text: async () => panelHtml})));
        loadTitleInDetailShell(42);
        const panel = document.getElementById('media-detail-panel');
        await vi.waitFor(() => expect(panel.querySelector('input')).not.toBeNull());
        panel.hidden = false;
        const before = document.getElementById('title-tag-menu-42-input');
        before.focus();

        reloadDetailPanel();

        await vi.waitFor(() => expect(document.getElementById('title-tag-menu-42-input')).not.toBe(before));
        expect(document.activeElement?.id).toBe('title-tag-menu-42-input');
    });

    it('loads a title for a folder of it, and loads again for another folder of the same title', async () => {
        document.body.innerHTML = '<section id="media-detail-panel"></section>';
        const fetchMock = vi.fn(async () => ({ok: true, text: async () => '<p class="loaded">Loaded</p>'}));
        vi.stubGlobal('fetch', fetchMock);
        loadTitleInDetailShell(42, '/tv/Show/Season 01');
        const panel = document.getElementById('media-detail-panel');
        await vi.waitFor(() => expect(panel.querySelector('.loaded')).not.toBeNull());
        panel.hidden = false;

        loadTitleInDetailShell(42, '/tv/Show/Season 01');
        loadTitleInDetailShell(42, '/tv/Show/Season 02');

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock).toHaveBeenNthCalledWith(1, '/title/42/detail?folder=%2Ftv%2FShow%2FSeason%2001', expect.objectContaining({method: 'GET'}));
        expect(fetchMock).toHaveBeenNthCalledWith(2, '/title/42/detail?folder=%2Ftv%2FShow%2FSeason%2002', expect.objectContaining({method: 'GET'}));
    });

    it('does nothing once the panel has closed', () => {
        document.body.innerHTML = '<section id="media-detail-panel"></section>';
        const fetchMock = vi.fn(() => new Promise(() => {}));
        vi.stubGlobal('fetch', fetchMock);
        loadTitleInDetailShell(42);
        closeDetailPanel();
        fetchMock.mockClear();

        reloadDetailPanel();

        expect(fetchMock).not.toHaveBeenCalled();
    });
});

describe('openDetailForFile()', () => {
    afterEach(() => {
        closeDetailPanel();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    function mount() {
        document.body.innerHTML = `<section id="media-detail-panel"></section>
            <div id="media-table-wrapper"></div>`;
    }

    it('loads a file the table does not show by its id, and keeps the title it belongs to', async () => {
        mount();
        const fetchMock = vi.fn(async () => ({ok: true, text: async () => '<p class="file">File</p>'}));
        vi.stubGlobal('fetch', fetchMock);
        loadTitleInDetailShell(12);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));

        openDetailForFile(31);

        const panel = document.getElementById('media-detail-panel');
        await vi.waitFor(() => expect(panel.querySelector('.file')).not.toBeNull());
        expect(fetchMock).toHaveBeenLastCalledWith('/media/31/detail', expect.objectContaining({method: 'GET'}));
        expect(appState.activeDetailRowId).toBe(31);
        expect(appState.activeDetailTitleId).toBe(12);

        panel.hidden = false;
        openDetailForFile(31);
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    /** The frame kept the open sheet's height, empty, under the error line. */
    it('closes the sheet when the file cannot load', async () => {
        document.body.innerHTML = `<section id="media-panel-shell" data-sheet="open"><section id="media-detail-panel">
            <section class="media-detail"><div class="media-detail__sheet"></div></section></section></section>`;
        vi.stubGlobal('fetch', vi.fn(async () => ({ok: false, status: 500, text: async () => ''})));

        openDetailForFile(31);

        const panel = document.getElementById('media-detail-panel');
        await vi.waitFor(() => expect(panel.textContent).toContain('Failed to load media panel.'));
        expect(document.getElementById('media-panel-shell').dataset.sheet).toBe('closed');
    });

    it('answers a show-file event that asks to reveal, and leaves a selected file the grid does not hold alone', () => {
        mount();
        const fetchMock = vi.fn(() => new Promise(() => {}));
        vi.stubGlobal('fetch', fetchMock);

        document.dispatchEvent(new CustomEvent('media-panel:show-file', {detail: {fileId: 9}}));
        expect(fetchMock).not.toHaveBeenCalled();

        document.dispatchEvent(new CustomEvent('media-panel:show-file', {detail: {fileId: 9, reveal: true}}));
        expect(fetchMock).toHaveBeenCalledWith('/media/9/detail', expect.objectContaining({method: 'GET'}));
    });

    it('shows the one selected file the grid holds', () => {
        mount();
        grid = {indexOfId: (/** @type {number} */ id) => (id === 5 ? 0 : -1)};
        const fetchMock = vi.fn(() => new Promise(() => {}));
        vi.stubGlobal('fetch', fetchMock);

        document.dispatchEvent(new CustomEvent('media-panel:show-file', {detail: {fileId: 5}}));

        expect(fetchMock).toHaveBeenCalledWith('/media/5/detail', expect.objectContaining({method: 'GET'}));
        expect(appState.activeDetailRowId).toBe(5);
        grid = null;
    });
});

// isAbortError

describe('isAbortError()', () => {
    it('returns true for DOMException with name "AbortError"', () => {
        const err = new DOMException('The operation was aborted.', 'AbortError');
        expect(isAbortError(err)).toBe(true);
    });

    it('returns false for regular Error', () => {
        expect(isAbortError(new Error('something failed'))).toBe(false);
    });

    it('returns false for null', () => {
        expect(isAbortError(null)).toBe(false);
    });

    it('returns false for undefined', () => {
        expect(isAbortError(undefined)).toBe(false);
    });

    it('returns false for a string', () => {
        expect(isAbortError('AbortError')).toBe(false);
    });

    it('returns true for plain object with name "AbortError"', () => {
        // isAbortError checks error.name === "AbortError", which matches
        // any object with that name property.
        expect(isAbortError({ name: 'AbortError' })).toBe(true);
    });

    it('returns true for AbortController abort reason', () => {
        const controller = new AbortController();
        controller.abort();
        // The abort reason is an AbortError DOMException
        try {
            controller.signal.throwIfAborted();
            expect(true).toBe(false); // Should not reach
        } catch (e) {
            expect(isAbortError(e)).toBe(true);
        }
    });
});

// resolveScopeTitleId

describe('resolveScopeTitleId()', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let fetchMock;

    /** @param {Record<string, number>} titles title ids by their folder */
    function serve(titles) {
        fetchMock = vi.fn((url) => {
            const path = new URL(String(url), 'http://local').searchParams.get('path') || '';
            const id = titles[path] ?? 0;
            return Promise.resolve(new Response(JSON.stringify({ok: true, path_exists: true, data: id > 0 ? [{id}] : []}), {status: 200}));
        });
        vi.stubGlobal('fetch', fetchMock);
    }

    /** @returns {string[]} the paths asked for, in order */
    function askedPaths() {
        return fetchMock.mock.calls.map((call) => new URL(String(call[0]), 'http://local').searchParams.get('path') || '');
    }

    beforeEach(() => appState.titleByPathCache.clear());
    afterEach(() => {
        appState.titleByPathCache.clear();
        vi.unstubAllGlobals();
    });

    it('finds the title of the folder the path filter names', async () => {
        serve({'/media/tv/Show': 12});

        expect(await resolveScopeTitleId('/media/tv/Show/')).toBe(12);
    });

    it('finds the title a season folder sits under', async () => {
        serve({'/media/tv/Show': 12});

        expect(await resolveScopeTitleId('/media/tv/Show/Season 01')).toBe(12);
        expect(askedPaths()).toEqual(['/media/tv/Show/Season 01', '/media/tv/Show', '/media/tv', '/media']);
    });

    it('finds nothing for a library folder above the titles', async () => {
        serve({'/media/tv/Show': 12});

        expect(await resolveScopeTitleId('/media/tv')).toBeNull();
    });

    it('asks nothing without a path filter', async () => {
        serve({});

        expect(await resolveScopeTitleId('')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
    });
});

// deriveParentPathFromFilePath

describe('deriveParentPathFromFilePath()', () => {
    it('returns parent of Unix file path', () => {
        expect(deriveParentPathFromFilePath('/home/user/file.txt')).toBe('/home/user');
    });

    it('returns empty for root-level file', () => {
        expect(deriveParentPathFromFilePath('/file.txt')).toBe('');
    });

    it('handles Windows paths', () => {
        expect(deriveParentPathFromFilePath('C:\\data\\file.mkv')).toBe('C:/data');
    });

    it('returns empty for empty input', () => {
        expect(deriveParentPathFromFilePath('')).toBe('');
    });

    it('returns empty for filename only', () => {
        expect(deriveParentPathFromFilePath('file.txt')).toBe('');
    });
});

// normalizeAutoScanPath

describe('normalizeAutoScanPath()', () => {
    it('converts backslashes to forward slashes', () => {
        expect(normalizeAutoScanPath('C:\\data\\movies')).toBe('C:/data/movies');
    });

    it('strips trailing slashes', () => {
        expect(normalizeAutoScanPath('/home/user/')).toBe('/home/user');
    });

    it('trims whitespace', () => {
        expect(normalizeAutoScanPath('  /path  ')).toBe('/path');
    });
});

// queueAutoScanForPath debounce vs per-path queue
//
// Regression: the debounce timer is global ("last path wins") but the
// _queuedPathScans dedup set is per-path. Queuing path B within the 450ms
// debounce canceled path A's pending POST while A stayed marked as queued.
// so A could never be auto-scanned again for the life of the page.

import { queueAutoScanForPath } from 'app/detail-panel';

/**
 * Fails an image as a picture that is not there: the panel asks again twice, and the third
 * error falls back.
 *
 * @param {Element} image
 */
function failFully(image) {
    vi.useFakeTimers();
    try {
        for (let attempt = 0; attempt < 3; attempt++) {
            image.dispatchEvent(new Event('error'));
            vi.runOnlyPendingTimers();
        }
    } finally {
        vi.useRealTimers();
    }
}

describe('queueAutoScanForPath()', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let fetchMock;

    /** @returns {string[]} the path= values POSTed, in order */
    function postedPaths() {
        return fetchMock.mock.calls
            .filter((call) => String(call[0]).includes('/ui/media/scan-path'))
            .map((call) => String(call[1].body.get('path')));
    }

    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { job_id: 1 } }),
        }));
        vi.stubGlobal('fetch', fetchMock);
        window.appState._pendingScanPath = null;
        window.appState._pendingScanError = null;
    });

    afterEach(async () => {
        // Drain any pending debounce so state doesn't leak between tests.
        await vi.runAllTimersAsync();
        vi.unstubAllGlobals();
        vi.useRealTimers();
        window.appState._pendingScanPath = null;
        window.appState._pendingScanError = null;
    });

    it('a path superseded before its debounce fired can be auto-scanned later', async () => {
        // Path A queued, then B arrives inside the 450ms debounce window.
        // B cancels A's pending POST (global last-wins timer, by design).
        queueAutoScanForPath('/media/library-a');
        await vi.advanceTimersByTimeAsync(200);
        queueAutoScanForPath('/media/library-b');
        await vi.runAllTimersAsync();

        expect(postedPaths()).toEqual(['/media/library-b']);

        // The user navigates back to A. It must be scannable again, not
        // permanently blocked by a stale "already queued" marker.
        queueAutoScanForPath('/media/library-a');
        await vi.runAllTimersAsync();

        expect(postedPaths()).toEqual(['/media/library-b', '/media/library-a']);
    });

    it('re-queuing the same path within the debounce does not double-post', async () => {
        queueAutoScanForPath('/media/library-c');
        await vi.advanceTimersByTimeAsync(100);
        queueAutoScanForPath('/media/library-c');
        await vi.runAllTimersAsync();

        expect(postedPaths()).toEqual(['/media/library-c']);
    });
});
