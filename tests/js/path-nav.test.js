/**
 * Tests for path-nav.js. The path bar: allow-list, navigation stack, breadcrumb
 * rendering, filter chips, dropdown panels and the client-side tree collapse.
 *
 * Mirrors: web/assets/js/app/path-nav.js
 *
 * The module keeps three pieces of state at module scope. The back/forward stack,
 * its cursor, and the library allow-list. So every test re-imports the module after
 * `vi.resetModules()`. A shared instance let one test's stack decide the next test's
 * button states, which is exactly the kind of green-for-the-wrong-reason this file is
 * meant to rule out.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The collaborators below all reach for the table, the filter form or the network. They
// have their own suites; here they are recorded, not exercised, so an assertion about
// "did the path bar submit the filters?" is about path-nav and nothing else.
vi.mock('app/filters', async (importOriginal) => ({
    .../** @type {object} */ (await importOriginal()),
    submitFilters: vi.fn(),
    clearAllFiltersAndSubmit: vi.fn(),
}));
vi.mock('app/presets', () => ({
    dispatchLibraryPanelRefresh: vi.fn(),
    fetchTable: vi.fn(),
    // The real helper's rule: equal, or one nested under the other.
    pathsShareRoot: vi.fn((/** @type {string} */ a, /** @type {string} */ b) => a === b || a.startsWith(b + '/') || b.startsWith(a + '/')),
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
}));
vi.mock('app/posters-view', () => ({postersPlace: vi.fn(() => null), returnToPostersPlace: vi.fn(), keepPostersPlace: vi.fn(), restorePostersPlace: vi.fn()}));
vi.mock('app/detail-panel', () => ({
    clearDetailSelectionForTableReload: vi.fn(),
}));
// Only the three writers are stubbed here: `filter-chips` reads the temporary filter back
// out of the same module to build its chips, and a wholesale replacement would leave that
// read undefined. A mock shaped like the importing module rather than the imported one.
vi.mock('app/temp-filter', async (importOriginal) => ({
    .../** @type {object} */ (await importOriginal()),
    setTempFilterRules: vi.fn(),
    clearTempFilter: vi.fn(),
    editTempFilter: vi.fn(),
}));
vi.mock('app/media-table-scan', async (importOriginal) => ({
    .../** @type {object} */ (await importOriginal()),
    installScanFallbackPoll: vi.fn(),
    isLibraryScanActive: vi.fn(() => Promise.resolve(false)),
    askConnectionsToRescan: vi.fn(() => Promise.resolve(true)),
    confirmScanAction: vi.fn(() => Promise.resolve(true)),
}));

/** @type {typeof import('app/path-nav')} */
let nav;
/** @type {{submitFilters: import('vitest').Mock}} */
let filters;
/** @type {*} */
let postersView;
/** @type {{fetchTable: import('vitest').Mock, renderFilterPresetSelect: import('vitest').Mock, renderLibraryPresetSelect: import('vitest').Mock, updateLibraryScopeWarning: import('vitest').Mock}} */
let presets;
/** @type {{clearDetailSelectionForTableReload: import('vitest').Mock}} */
let detailPanel;
/** @type {{setTempFilterRules: import('vitest').Mock}} */
let tempFilter;
/** @type {import('vitest').Mock} */
let fetchMock;

/**
 * initPathNavBar() registers delegated listeners on `document` and `document.body`, and
 * jsdom keeps one of each for the whole file. Fifty boots would therefore leave fifty live
 * copies of the click dispatcher attached, every one of them acting on the current DOM.
 * The first symptom was one button click producing 52 htmx.ajax() calls. Recording what
 * each test attaches and detaching it afterwards keeps a test's assertions about its own
 * boot rather than about every boot before it.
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

/**
 * The nav-bar markup the server renders, trimmed to what these tests touch.
 * @param {string} [libraryPaths]
 * @param {string} [pathServers] each library path's media server types, as JSON
 */
function navBarHtml(libraryPaths = '[]', pathServers = '{}') {
    return `
        <div id="path-nav-bar" data-library-paths='${libraryPaths}' data-library-path-sources='${pathServers}'>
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
                <div id="path-nav-recent-paths-panel" hidden></div>
            </div>
            <div id="path-nav-favorites-wrap">
                <button id="path-nav-favorites-btn" data-path-list-trigger="favorites" data-path-list-source="#path-nav-input" data-favorite-paths="[]" type="button" aria-expanded="false"><i class="fa-regular fa-star"></i></button>
                <div id="path-nav-favorites-panel" hidden></div>
            </div>
            <div id="path-nav-task-results-wrap">
                <button id="path-nav-task-results-btn" type="button" aria-expanded="false"></button>
                <div id="path-nav-task-results-panel" hidden></div>
            </div>
            </div><div id="path-nav-subfolder-panel" hidden></div>
            <div id="jump-list-form-wrap"></div>
        </div>
        <input type="hidden" id="filter-path" value="">
        <input type="hidden" id="filter-title-id" value="">
        <input type="hidden" id="filter-q" value="">
        <input type="hidden" id="filter-preset-id" value="">
        <input type="hidden" id="filter-library-ids" value="">
        <input type="hidden" id="preset-id" value="">
        <input type="hidden" id="task-result-job-id" value="">
        <input type="text" id="top-search" value="">
        <div id="media-table-wrapper"></div>
    `;
}

/** @param {string} [libraryPaths] */
function bootNavBar(libraryPaths = '[]') {
    document.body.innerHTML = navBarHtml(libraryPaths);
    nav.initPathNavBar();
}

/** @param {string} value */
function setInputPath(value) {
    /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value = value;
}

beforeEach(async () => {
    window.appState.csrfToken = 'test-csrf';
    window.mediaUiBootstrap.csrfToken = 'test-csrf';
    vi.resetModules();
    vi.clearAllMocks();
    document.body.innerHTML = '';
    trackGlobalListeners();

    fetchMock = vi.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, data: {} }),
    }));
    vi.stubGlobal('fetch', fetchMock);
    window.htmx = { ajax: vi.fn(), on: vi.fn() };
    // control-registry snapshots window.mediaUiBootstrap at import time, so the descriptor
    // has to be in place before path-nav is imported. Copied from the server's own
    // MediaControlRegistry entry, without it writeControlValue() is a silent no-op and
    // the task-results chip can never appear.
    window.mediaUiBootstrap.controlRegistry = [{
        key: 'task_results',
        domId: 'task-result-job-id',
        queryParam: 'task_result_job_id',
        settingKey: null,
        scope: 'ephemeral',
        gate: null,
        multiValue: false,
        inShareableUrl: true,
        default: '',
    }, {
        key: 'title',
        domId: 'filter-title-id',
        queryParam: 'title_id',
        settingKey: null,
        scope: 'ephemeral',
        gate: null,
        multiValue: false,
        inShareableUrl: true,
        default: '',
    }, {
        key: 'additional_files',
        domId: 'additional-files',
        queryParam: 'additional_files',
        settingKey: null,
        scope: 'ephemeral',
        gate: null,
        multiValue: false,
        inShareableUrl: true,
        default: '',
    }];
    window.appState.showFilterChipsInPathBar = true;
    window.appState.filterPresets = [];

    const {initJumpLists} = await import('app/jump-list');
    const {initPathLists} = await import('app/path-lists');
    initJumpLists();
    initPathLists();
    nav = await import('app/path-nav');
    filters = /** @type {*} */ (await import('app/filters'));
    postersView = /** @type {*} */ (await import('app/posters-view'));
    presets = /** @type {*} */ (await import('app/presets'));
    detailPanel = /** @type {*} */ (await import('app/detail-panel'));
    tempFilter = /** @type {*} */ (await import('app/temp-filter'));
});

afterEach(() => {
    releaseGlobalListeners();
    vi.unstubAllGlobals();
    window.mediaUiBootstrap.controlRegistry = [];
    delete window.htmx;
});

// The scan menu

describe('the scan menu', () => {
    // The menu is an icon with no placeholder, so without a name a screen reader
    // announces an unnamed field.
    it('names its icon-only field after the path it scans', () => {
        document.body.innerHTML = navBarHtml() + '<div id="path-nav-scan-btn"></div>';
        nav.initPathNavBar();

        expect(document.querySelector('#path-nav-scan-btn .combobox-input')?.getAttribute('aria-label'))
            .toBe('Scans for this path');
    });

    /** Boots the bar on /media/movies, whose path names every connection, and picks an entry. */
    const pick = async (value) => {
        window.appState.availableProviders = ['servarr', 'plex'];
        document.body.innerHTML = navBarHtml('["/media/movies"]', '{"/media/movies": ["servarr", "plex"]}')
            + '<div id="path-nav-scan-btn"></div>';
        setInputPath('/media/movies');
        nav.initPathNavBar();
        const {getCombobox} = await import('app/combobox');
        getCombobox('path-nav-scan-combo')?.setValue(value);

        return import('app/media-table-scan');
    };

    afterEach(() => {
        window.appState.availableProviders = undefined;
    });

    it('asks the connections that cover the folder, and starts no scan', async () => {
        const scans = await pick('ask-connections-to-rescan');

        await vi.waitFor(() => expect(scans.askConnectionsToRescan).toHaveBeenCalledWith({path: '/media/movies'}));
        expect(fetchMock).not.toHaveBeenCalledWith('/ui/media/scan-path', expect.anything());
    });

    it.each([
        ['scan', 0],
        ['scan-and-update', 0],
        ['deep-scan-and-update', 1],
    ])('posts %s to the scan route, asking first only for the deep one', async (value, asked) => {
        const scans = await pick(value);

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledWith('/ui/media/scan-path', expect.anything()));
        const call = fetchMock.mock.calls.find(([url]) => url === '/ui/media/scan-path');
        const body = call?.[1]?.body;
        expect(body instanceof FormData ? body.get('scan_gates') : new URLSearchParams(String(body)).get('scan_gates')).toBe(value);
        expect(scans.confirmScanAction).toHaveBeenCalledTimes(asked);
    });
});

// The scan menu follows the connections the folder's library path names

describe("the scan menu's entries", () => {
    const pathSources = JSON.stringify({
        '/media/none': [],
        '/media/managed': ['servarr'],
        '/media/all': ['plex', 'jellyfin', 'emby', 'servarr'],
    });

    /**
     * Boots the bar on a folder and returns the scan menu's option values.
     * @param {string} path
     * @returns {Promise<string[]>}
     */
    const menuFor = async (path) => {
        document.body.innerHTML = navBarHtml('["/media/none", "/media/managed", "/media/all"]', pathSources)
            + '<div id="path-nav-scan-btn"></div>';
        setInputPath(path);
        nav.initPathNavBar();
        const {getCombobox} = await import('app/combobox');
        return (getCombobox('path-nav-scan-combo')?.getOptions() ?? []).map((option) => String(option.value));
    };

    beforeEach(() => {
        window.appState.availableProviders = ['servarr', 'plex', 'jellyfin', 'emby'];
    });

    afterEach(() => {
        window.appState.availableProviders = undefined;
    });

    it.each([
        ['/media/all/Heat (1995)', ['scan', 'scan-and-update', 'deep-scan-and-update', 'ask-connections-to-rescan']],
        ['/media/managed/Heat (1995)', ['scan', 'scan-and-update', 'deep-scan-and-update', 'ask-connections-to-rescan']],
        ['/media/none/Heat (1995)', ['scan', 'scan-and-update', 'deep-scan-and-update']],
        ['/elsewhere/Heat (1995)', ['scan', 'scan-and-update', 'deep-scan-and-update']],
    ])('offers what the connections of %s can do', async (path, expected) => {
        expect(await menuFor(path)).toEqual(expected);
    });

    it('leaves out a server the path names when that server is not available', async () => {
        window.appState.availableProviders = ['servarr'];

        expect(await menuFor('/media/all')).toEqual(['scan', 'scan-and-update', 'deep-scan-and-update', 'ask-connections-to-rescan']);
    });

    it('follows the folder as it is typed', async () => {
        expect(await menuFor('/media/all')).toContain('ask-connections-to-rescan');

        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input'));
        input.value = '/media/none/Heat (1995)';
        input.dispatchEvent(new Event('input'));

        const {getCombobox} = await import('app/combobox');
        expect((getCombobox('path-nav-scan-combo')?.getOptions() ?? []).map((option) => String(option.value))).toEqual(['scan', 'scan-and-update', 'deep-scan-and-update']);
    });
});

// pathNavParentPath

describe('pathNavParentPath()', () => {
    it('returns parent of Unix path', () => {
        expect(nav.pathNavParentPath('/home/user/docs')).toBe('/home/user');
    });

    it('returns empty string for root-level path', () => {
        expect(nav.pathNavParentPath('/home')).toBe('');
    });

    it('returns empty string for empty input', () => {
        expect(nav.pathNavParentPath('')).toBe('');
    });

    it('handles Windows paths', () => {
        expect(nav.pathNavParentPath('C:\\Users\\Admin')).toBe('C:/Users');
    });

    it('strips trailing slashes', () => {
        expect(nav.pathNavParentPath('/a/b/')).toBe('/a');
    });

    /** Nothing is above a share's host and share, and `//host` names no folder. */
    it('keeps a share root whole and goes no higher', () => {
        expect(nav.pathNavParentPath('//host/share/Movies')).toBe('//host/share');
        expect(nav.pathNavParentPath('//host/share')).toBe('');
    });
});

// pathNavIsAllowed

describe('pathNavIsAllowed()', () => {
    it('returns true when no library paths are configured', () => {
        expect(nav.pathNavIsAllowed('/any/path')).toBe(true);
    });

    it('returns true for empty path', () => {
        expect(nav.pathNavIsAllowed('')).toBe(true);
    });

    /**
     * The allow-list only exists once initPathNavBar() has read data-library-paths, which
     * is why the guard-clause tests above cannot see the branch that actually refuses
     * anything. Booting the bar is what turns this from a tautology into a test.
     */
    it('refuses a path outside every configured library', () => {
        bootNavBar('["/mnt/movies", "/mnt/tv"]');
        expect(nav.pathNavIsAllowed('/mnt/downloads/x')).toBe(false);
        expect(nav.pathNavIsAllowed('/mnt/moviesnotreally')).toBe(false);
    });

    it('accepts a library root itself and anything beneath it', () => {
        bootNavBar('["/mnt/movies"]');
        expect(nav.pathNavIsAllowed('/mnt/movies')).toBe(true);
        expect(nav.pathNavIsAllowed('/mnt/movies/')).toBe(true);
        expect(nav.pathNavIsAllowed('/mnt/movies/Alien (1979)')).toBe(true);
    });

    it('compares in one separator convention, so a Windows library covers a Windows path', () => {
        bootNavBar('["C:\\\\media\\\\movies"]');
        expect(nav.pathNavIsAllowed('C:\\media\\movies\\Alien')).toBe(true);
        expect(nav.pathNavIsAllowed('C:/media/movies/Alien')).toBe(true);
        expect(nav.pathNavIsAllowed('D:/media/movies')).toBe(false);
    });

    it('falls back to unrestricted when data-library-paths is not JSON', () => {
        bootNavBar('not json at all');
        expect(nav.pathNavIsAllowed('/anywhere')).toBe(true);
    });
});

// Back / forward stack

describe('the check for subfolders', () => {
    /** @returns {string[][]} The folders each check asked about, in order. */
    const checks = () => fetchMock.mock.calls.map((/** @type {*} */ call) => String(call[0])).filter((url) => url.includes('check-subfolders'))
        .map((url) => new URL(url, 'http://localhost').searchParams.getAll('paths[]'));

    beforeEach(() => {
        fetchMock.mockImplementation((/** @type {string} */ url) => Promise.resolve({
            ok: true,
            json: () => Promise.resolve(String(url).includes('check-subfolders')
                ? {ok: true, data: {'/mnt/movies': true, '/mnt/movies/Arrival (2016)': false, '/mnt/movies/Heat (1995)': false}}
                : {ok: true, data: {}}),
        }));
    });

    it('asks once for a click, though the path bar is drawn when the click goes and again when its page arrives', async () => {
        bootNavBar('["/mnt/movies"]');

        nav.pathNavGoTo('/mnt/movies/Arrival (2016)');
        nav.pathNavRenderCrumbs('/mnt/movies/Arrival (2016)');
        await vi.waitFor(() => expect(checks()).toHaveLength(1));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(checks()).toEqual([['/mnt/movies', '/mnt/movies/Arrival (2016)']]);
        const chevron = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="path-nav-open-subfolders"][data-path="/mnt/movies"]'));
        expect(chevron.hidden).toBe(false);
    });

    it('keeps the answer of a library folder while the page is open, and asks again about the folder a person opens', async () => {
        bootNavBar('["/mnt/movies"]');

        nav.pathNavGoTo('/mnt/movies/Arrival (2016)');
        await vi.waitFor(() => expect(checks()).toHaveLength(1));
        nav.pathNavGoTo('/mnt/movies/Heat (1995)');
        await vi.waitFor(() => expect(checks()).toHaveLength(2));
        nav.pathNavGoTo('/mnt/movies');
        await vi.waitFor(() => expect(checks()).toHaveLength(3));
        nav.pathNavRenderCrumbs('/mnt/movies');
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(checks()).toEqual([['/mnt/movies', '/mnt/movies/Arrival (2016)'], ['/mnt/movies/Heat (1995)'], ['/mnt/movies']]);
    });
});

describe('the back/forward stack', () => {
    it('starts with both buttons disabled and Up refusing an empty path', () => {
        bootNavBar();
        nav.pathNavUpdateStackButtons();

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(true);
        const up = /** @type {HTMLButtonElement} */ (document.getElementById('path-nav-up'));
        expect(up.disabled).toBe(true);
        expect(up.dataset.tooltip).toBe('Already at top level');
    });

    it('goes back from the first folder to the place the page opened on', () => {
        bootNavBar();
        nav.pathNavGoTo('/mnt/movies');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(false);

        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(true);
    });

    it('moves along the stack on a step of the browser\'s own history', () => {
        bootNavBar();
        nav.pathNavGoTo('/mnt/movies');
        /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value = '';
        window.dispatchEvent(new PopStateEvent('popstate'));
        nav.pathNavOnNavigated();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(false);

        /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value = '/mnt/movies';
        window.dispatchEvent(new PopStateEvent('popstate'));
        nav.pathNavOnNavigated();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(true);
    });

    it('returns the Posters view to the place a step left, and Forward and Back keep it', () => {
        bootNavBar();
        const place = {first: 40, offset: 12, focus: 'path:/mnt/movies'};
        postersView.postersPlace.mockReturnValueOnce(place);
        nav.pathNavGoTo('/mnt/movies');
        expect(postersView.postersPlace).toHaveBeenCalledWith('/mnt/movies');
        nav.pathNavBack();
        expect(postersView.returnToPostersPlace).toHaveBeenLastCalledWith(place);
        nav.pathNavForward();
        expect(postersView.returnToPostersPlace).toHaveBeenLastCalledWith(null);
    });

    it('goes into a title whose folder ends like a file name', () => {
        bootNavBar();
        nav.pathNavEnterTitle(7, 'Mr. Robot', '/mnt/tv/Mr.Robot');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/mnt/tv/Mr.Robot');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-title-id')).value).toBe('7');
        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
        nav.pathNavEnterTitle(0, 'None', '/mnt/tv/None');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
    });

    it('enables Back once a second path is pushed, and Forward only after going back', () => {
        bootNavBar();
        nav.pathNavPushStack('/mnt/movies');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(false);

        nav.pathNavPushStack('/mnt/movies/Alien');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(true);

        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/mnt/movies');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(false);

        nav.pathNavForward();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/mnt/movies/Alien');
    });

    it('ignores a repeated push of the path already on top', () => {
        bootNavBar();
        nav.pathNavPushStack('/mnt/movies');
        nav.pathNavPushStack('/mnt/movies');
        // A duplicate entry would need two Back clicks to undo one navigation.
        nav.pathNavBack();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(true);
    });

    /**
     * The abandoned branch has to be dropped, not merely stepped past. Left in the array
     * the cursor still lands on the end, so Forward looks correct, but Back then walks
     * back through a path the user never visited from here.
     */
    it('truncates forward history when a new path is pushed after going back', () => {
        bootNavBar();
        nav.pathNavPushStack('/a');
        nav.pathNavPushStack('/b');
        nav.pathNavBack();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(false);

        nav.pathNavPushStack('/c');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-forward')).disabled).toBe(true);

        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/a');
        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(true);
    });

    it('does nothing at either end of the stack', () => {
        bootNavBar();
        nav.pathNavPushStack('/a');
        nav.pathNavPushStack('/b');

        nav.pathNavBack();
        nav.pathNavBack();
        nav.pathNavBack();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
        nav.pathNavForward();

        nav.pathNavForward();
        nav.pathNavForward();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/b');
    });
});

// pathNavUp

describe('pathNavUp()', () => {
    it('does nothing when the path is already empty', () => {
        bootNavBar();
        nav.pathNavUp();
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    it('walks one level up', () => {
        bootNavBar();
        setInputPath('/mnt/movies/Alien (1979)');
        nav.pathNavUp();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/mnt/movies');
    });

    /**
     * Up out of the shallowest library must land on "all libraries" rather than refusing:
     * the parent is outside the allow-list, and a bare return would be a button that
     * visibly does nothing.
     */
    it('clears the path when the parent is outside every library', () => {
        bootNavBar('["/mnt/movies"]');
        setInputPath('/mnt/movies');
        nav.pathNavUp();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
    });

    it('labels the Up button by what it will actually do', () => {
        bootNavBar('["/mnt/movies"]');
        setInputPath('/mnt/movies');
        nav.pathNavUpdateStackButtons();
        const up = /** @type {HTMLButtonElement} */ (document.getElementById('path-nav-up'));
        expect(up.disabled).toBe(false);
        expect(up.dataset.tooltip).toBe('Clear path and show all libraries');

        setInputPath('/mnt/movies/Alien');
        nav.pathNavUpdateStackButtons();
        expect(up.dataset.tooltip).toBe('Up one level');
    });
});

// pathNavGoTo

describe('pathNavGoTo()', () => {
    it('refuses a typed path outside the libraries, and submits nothing', () => {
        bootNavBar('["/mnt/movies"]');
        nav.pathNavGoTo('/etc');
        expect(filters.submitFilters).not.toHaveBeenCalled();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
    });

    /**
     * Media identity is durable, so a search hit can legitimately live under a library
     * path that has since been removed. `trusted` is what keeps that click from being
     * swallowed by the typed-input guard.
     */
    it('follows a trusted path even when it is outside the libraries', () => {
        bootNavBar('["/mnt/movies"]');
        nav.pathNavGoTo('/mnt/retired/Alien (1979)', true, { trusted: true });
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value)
            .toBe('/mnt/retired/Alien (1979)');
    });

    /**
     * A file path pushed raw, then re-pushed as its parent directory by the after-settle
     * handler, produces two stack entries for one navigation. Two Back clicks to undo
     * one step. The nav input has to end on the directory too.
     */
    it('navigates to the containing directory when handed a file path', () => {
        bootNavBar();
        nav.pathNavGoTo('/mnt/movies/Alien (1979)/alien.mkv');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value)
            .toBe('/mnt/movies/Alien (1979)');
    });

    it('keeps a directory whose name merely contains a dot', () => {
        bootNavBar();
        nav.pathNavGoTo('/mnt/tv/#COMPASS2.0 ANIMATION PROJECT (2025)');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value)
            .toBe('/mnt/tv/#COMPASS2.0 ANIMATION PROJECT (2025)');
    });

    it('records the directory in recent paths', () => {
        bootNavBar();
        nav.pathNavGoTo('/mnt/movies/Alien (1979)/alien.mkv');
        const recentCall = fetchMock.mock.calls.find((c) => String(c[0]).includes('/recent/add'));
        expect(recentCall).toBeDefined();
        expect(JSON.parse(/** @type {*} */ (recentCall)[1].body)).toEqual({ path: '/mnt/movies/Alien (1979)' });
    });

    it('does not record a value that is not a path at all', () => {
        bootNavBar();
        nav.pathNavGoTo('some free text', true, { trusted: true });
        expect(fetchMock.mock.calls.some((c) => String(c[0]).includes('/recent/add'))).toBe(false);
    });

    it('clears the stale title detail only when the path actually changed', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-path')).value = '/mnt/movies';
        nav.pathNavGoTo('/mnt/movies');
        expect(detailPanel.clearDetailSelectionForTableReload).not.toHaveBeenCalled();

        nav.pathNavGoTo('/mnt/tv');
        expect(detailPanel.clearDetailSelectionForTableReload).toHaveBeenCalledTimes(1);
    });

    /** A step clears nothing: the preset, the library and the search all stay. */
    it('is a step, which leaves every filter alone', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('preset-id')).value = 'preset-7';
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '3';
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        /** @type {HTMLInputElement} */ (document.getElementById('top-search')).value = 'alien';
        nav.pathNavGoTo('/mnt/tv');

        expect(/** @type {HTMLInputElement} */ (document.getElementById('preset-id')).value).toBe('preset-7');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value).toBe('3');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value).toBe('alien');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('top-search')).value).toBe('alien');
        expect(tempFilter.setTempFilterRules).not.toHaveBeenCalled();
    });

    /**
     * The blur-suppression flag must only be armed when a blur is actually pending.
     * Set with the input unfocused it leaks into the next focus→blur cycle and blocks
     * crumb rendering on a later outside click.
     */
    it('arms the blur-suppression flag only while the input is focused', () => {
        bootNavBar();
        window.appState._pathNavSkipNextBlur = false;
        nav.pathNavGoTo('/mnt/tv');
        expect(window.appState._pathNavSkipNextBlur).toBe(false);

        /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).focus();
        nav.pathNavGoTo('/mnt/movies');
        expect(window.appState._pathNavSkipNextBlur).toBe(true);
    });
});

// pathNavJumpTo

/**
 * A jump, docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings": it drops the
 * lenses its Keep switches allow, lands on the folder and lets a library that does not hold
 * it give way.
 */
describe('pathNavJumpTo()', () => {
    /** @param {string} id */
    const valueOf = (id) => /** @type {HTMLInputElement} */ (document.getElementById(id)).value;
    /** @param {string} id @param {string} value */
    const set = (id, value) => {
        /** @type {HTMLInputElement} */ (document.getElementById(id)).value = value;
    };

    beforeEach(() => {
        window.appState.jumpKeepsFilterPreset = true;
        window.appState.jumpKeepsSearch = false;
        window.appState.filterLookupData = {libraries: [
            {id: 3, root_paths: ['/mnt/tv']},
            {id: 4, root_paths: ['/mnt/movies']},
        ]};
    });

    afterEach(() => {
        window.appState.jumpKeepsSearch = false;
        window.appState.filterLookupData = {libraries: [], mediamanager_tags: [], mediamanager_custom_formats: []};
    });

    it('drops the search, keeps the preset by default, then lands on the path', () => {
        bootNavBar('["/mnt/tv", "/mnt/movies"]');
        set('preset-id', 'preset-7');
        set('filter-library-ids', '3');
        set('filter-q', 'dark');
        set('top-search', 'dark');

        nav.pathNavJumpTo('/mnt/tv/Show');

        expect(valueOf('preset-id')).toBe('preset-7');
        expect(valueOf('filter-library-ids')).toBe('3');
        expect(valueOf('filter-q')).toBe('');
        expect(valueOf('top-search')).toBe('');
        expect(valueOf('path-nav-input')).toBe('/mnt/tv/Show');
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });

    it('keeps the search with Keep Search on', () => {
        window.appState.jumpKeepsSearch = true;
        bootNavBar('["/mnt/tv"]');
        set('filter-q', 'dark');
        set('top-search', 'dark');

        nav.pathNavJumpTo('/mnt/tv/Show');

        expect(valueOf('top-search')).toBe('dark');
    });

    it('selects All libraries for a path outside the chosen library', () => {
        bootNavBar('["/mnt/tv", "/mnt/movies"]');
        set('filter-library-ids', '3');

        nav.pathNavJumpTo('/mnt/movies/Heat');

        expect(valueOf('filter-library-ids')).toBe('');
        expect(valueOf('path-nav-input')).toBe('/mnt/movies/Heat');
    });

    it('changes nothing for a typed path the allow-list refuses', () => {
        bootNavBar('["/mnt/tv"]');
        set('filter-q', 'dark');
        set('filter-library-ids', '3');

        nav.pathNavJumpTo('/etc');

        expect(valueOf('filter-q')).toBe('dark');
        expect(valueOf('filter-library-ids')).toBe('3');
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });

    /** The title answers the typed query, so it goes even when a jump keeps the search. */
    it('clears the typed query for a title even with Keep Search on', () => {
        window.appState.jumpKeepsSearch = true;
        bootNavBar('["/mnt/tv"]');
        set('filter-q', 'batman');
        set('top-search', 'batman');

        nav.pathNavJumpTo('/mnt/retired/Batman (1989)', 'title', {trusted: true});

        expect(valueOf('filter-q')).toBe('');
        expect(valueOf('top-search')).toBe('');
        expect(valueOf('path-nav-input')).toBe('/mnt/retired/Batman (1989)');
    });

    it('is what Enter on a changed typed path runs, and a repeat of the same path is a step', () => {
        bootNavBar('["/mnt/tv", "/mnt/movies"]');
        set('filter-library-ids', '3');
        set('filter-q', 'dark');
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-nav-input'));
        input.value = '/mnt/tv';
        input.dispatchEvent(new FocusEvent('focus'));
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter'}));
        expect(valueOf('filter-q')).toBe('dark');

        input.dispatchEvent(new FocusEvent('focus'));
        input.value = '/mnt/movies';
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter'}));
        expect(valueOf('filter-q')).toBe('');
        expect(valueOf('filter-library-ids')).toBe('');
    });
});

// pathNavOpenTitle

/**
 * Opening a title, docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings": a jump
 * that drops the lenses the Opening a Title switches allow, and makes the title the place with
 * its folder as the path. The title and the path share one place.
 */
describe('pathNavOpenTitle()', () => {
    /** @param {string} id */
    const valueOf = (id) => /** @type {HTMLInputElement} */ (document.getElementById(id)).value;
    /** @param {string} id @param {string} value */
    const set = (id, value) => {
        /** @type {HTMLInputElement} */ (document.getElementById(id)).value = value;
    };
    const titleControl = () => /** @type {HTMLInputElement} */ (document.getElementById('filter-title-id'));

    afterEach(() => {
        window.appState.titleKeepsFilterPreset = false;
        window.appState.jumpKeepsFilterPreset = true;
        window.appState.jumpKeepsSearch = false;
        window.appState._pendingFileHighlight = null;
    });

    it('drops the preset and the search by default, then makes the title the place', () => {
        window.appState.jumpKeepsSearch = true;
        bootNavBar('["/mnt/tv"]');
        set('preset-id', 'preset-7');
        set('filter-q', 'wire');
        set('top-search', 'wire');

        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');

        expect(valueOf('preset-id')).toBe('__none__');
        expect(valueOf('filter-q')).toBe('');
        expect(valueOf('top-search')).toBe('');
        expect(titleControl().value).toBe('42');
        expect(titleControl().dataset.titleName).toBe('The Wire');
        expect(titleControl().dataset.titlePath).toBe('/mnt/tv/The Wire (2002)');
        expect(valueOf('path-nav-input')).toBe('/mnt/tv/The Wire (2002)');
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });

    it('keeps the preset with its own Keep Filter Preset on, whatever the folder switch says', () => {
        window.appState.jumpKeepsFilterPreset = false;
        window.appState.titleKeepsFilterPreset = true;
        bootNavBar('["/mnt/tv"]');
        set('preset-id', 'preset-7');

        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');

        expect(valueOf('preset-id')).toBe('preset-7');
    });

    it('opens a title outside the allow-list, because its folder comes from the database', () => {
        bootNavBar('["/mnt/tv"]');

        nav.pathNavOpenTitle(42, 'Heat', '/mnt/retired/Heat (1995)');

        expect(titleControl().value).toBe('42');
        expect(valueOf('path-nav-input')).toBe('/mnt/retired/Heat (1995)');
    });

    it('asks for an episode to be selected inside the title', () => {
        bootNavBar('["/mnt/tv"]');

        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)', {fileId: 900, filePath: '/mnt/tv/The Wire (2002)/Season 01/E01.mkv'});

        expect(window.appState._pendingFileHighlight).toEqual({
            filename: 'E01.mkv',
            fullPath: '/mnt/tv/The Wire (2002)/Season 01/E01.mkv',
            dirPath: '/mnt/tv/The Wire (2002)',
            fileId: 900,
        });
    });

    it('asks by its id alone for a file whose path a page cannot hold', () => {
        bootNavBar('["/mnt/tv"]');

        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)', {fileId: 900, filePath: ''});

        expect(window.appState._pendingFileHighlight).toEqual({
            filename: '', fullPath: '', dirPath: '/mnt/tv/The Wire (2002)', fileId: 900,
        });
    });

    it('asks for no file when the hit names none', () => {
        bootNavBar('["/mnt/tv"]');

        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)', {fileId: 0, filePath: ''});

        expect(window.appState._pendingFileHighlight).toBeNull();
    });

    it('stays the place for its own folder and gives way to any other', () => {
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');

        nav.pathNavGoTo('/mnt/tv/The Wire (2002)');
        expect(titleControl().value).toBe('42');

        nav.pathNavGoTo('/mnt/tv/The Wire (2002)/Season 01');
        expect(titleControl().value).toBe('');
        expect(titleControl().dataset.titleName).toBe('');
    });

    it('comes back with Back from a folder inside it, and leaves again with Forward', () => {
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');
        nav.pathNavGoTo('/mnt/tv/The Wire (2002)/Season 01');

        nav.pathNavBack();
        expect(titleControl().value).toBe('42');
        expect(valueOf('path-nav-input')).toBe('/mnt/tv/The Wire (2002)');

        nav.pathNavForward();
        expect(titleControl().value).toBe('');
    });

    it('goes with the path when the path is cleared', () => {
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');

        nav.pathNavClearPath();

        expect(titleControl().value).toBe('');
    });

    it('names the title on its folder crumb with the title icon', () => {
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Wire', '/mnt/tv/The Wire (2002)');

        nav.pathNavRenderCrumbs('/mnt/tv/The Wire (2002)');

        const crumb = /** @type {HTMLElement} */ (document.querySelector('[data-title-crumb]'));
        expect(crumb.dataset.chipPath).toBe('/mnt/tv/The Wire (2002)');
        expect(crumb.textContent?.trim()).toBe('The Wire');
        expect(crumb.querySelector('i.fa-film')).not.toBeNull();
        expect(document.querySelectorAll('[data-title-crumb]')).toHaveLength(1);
    });

    it('names a title whose name another title has by the folder the server gives, and keeps it through Back', async () => {
        const {setTitlePlace} = await import('app/title-place');
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Office (US)', '/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        // The label the table's answer brings, as app/global-events follows it.
        setTitlePlace(42, 'The Office (US)', '/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)', 'The Office (US) (2005) (Spanish)');
        const crumbText = () => /** @type {HTMLElement} */ (document.querySelector('[data-title-crumb]')).textContent?.trim();

        nav.pathNavRenderCrumbs('/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        expect(crumbText()).toBe('The Office (US) (2005) (Spanish)');

        nav.pathNavGoTo('/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)/Season 01');
        nav.pathNavBack();
        nav.pathNavRenderCrumbs('/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        expect(titleControl().dataset.titleLabel).toBe('The Office (US) (2005) (Spanish)');
        expect(crumbText()).toBe('The Office (US) (2005) (Spanish)');

        nav.pathNavOpenTitle(43, 'The Wire', '/mnt/tv/The Wire (2002)');
        nav.pathNavOpenTitle(42, 'The Office (US)', '/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        nav.pathNavRenderCrumbs('/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        expect(crumbText()).toBe('The Office (US) (2005) (Spanish)', 'A title opened again names itself as it did before.');
    });

    it('starts a title the tab has not opened with no label, so its crumb names the title until the server says', async () => {
        const {setTitlePlace} = await import('app/title-place');
        bootNavBar('["/mnt/tv"]');
        nav.pathNavOpenTitle(42, 'The Office (US)', '/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        setTitlePlace(42, 'The Office (US)', '/mnt/tv/FOREIGN/The Office (US) (2005) (Spanish)', 'The Office (US) (2005) (Spanish)');

        nav.pathNavOpenTitle(43, 'The Wire', '/mnt/tv/The Wire (2002)');
        nav.pathNavRenderCrumbs('/mnt/tv/The Wire (2002)');

        expect(titleControl().dataset.titleLabel).toBe('');
        expect(document.querySelector('[data-title-crumb]')?.textContent?.trim()).toBe('The Wire');
    });

    it('does nothing without a title id or a folder', () => {
        bootNavBar('["/mnt/tv"]');

        nav.pathNavOpenTitle(0, 'The Wire', '/mnt/tv/The Wire (2002)');
        nav.pathNavOpenTitle(42, 'The Wire', '');

        expect(titleControl().value).toBe('');
        expect(filters.submitFilters).not.toHaveBeenCalled();
    });
});

// Breadcrumb chips

describe('pathNavBuildChips()', () => {
    it('returns nothing for an empty path', () => {
        expect(nav.pathNavBuildChips('')).toEqual([]);
        expect(nav.pathNavBuildChips(null)).toEqual([]);
    });

    it('shows the whole root in the first chip when no library matches', () => {
        bootNavBar();
        expect(nav.pathNavBuildChips('/mnt/movies/Alien')).toEqual([
            { path: '/mnt', label: '/mnt' },
            { path: '/mnt/movies', label: 'movies' },
            { path: '/mnt/movies/Alien', label: 'Alien' },
        ]);
    });

    /**
     * The library root collapses into one chip, so a deep library path does not spend
     * three chips on directories the user can never navigate above.
     */
    it('collapses a matching library root into a single chip', () => {
        bootNavBar('["/mnt/movies"]');
        expect(nav.pathNavBuildChips('/mnt/movies/Alien (1979)/extras')).toEqual([
            { path: '/mnt/movies', label: '/mnt/movies' },
            { path: '/mnt/movies/Alien (1979)', label: 'Alien (1979)' },
            { path: '/mnt/movies/Alien (1979)/extras', label: 'extras' },
        ]);
    });

    it('picks the deepest matching library when one nests inside another', () => {
        bootNavBar('["/mnt", "/mnt/movies"]');
        expect(nav.pathNavBuildChips('/mnt/movies/Alien')[0]).toEqual({
            path: '/mnt/movies',
            label: '/mnt/movies',
        });
    });

    /** A drive keeps its letter as its root, so each chip opens a folder that exists. */
    it('normalizes backslashes and a trailing slash, and keeps the drive as the root', () => {
        bootNavBar();
        expect(nav.pathNavBuildChips('C:\\media\\movies\\')).toEqual([
            { path: 'C:', label: 'C:' },
            { path: 'C:/media', label: 'media' },
            { path: 'C:/media/movies', label: 'movies' },
        ]);
    });

    /**
     * A share keeps its host and share as its root, with both leading slashes, because
     * `/host/share` names no folder.
     */
    it('keeps the host and share of a share path as the root, in either spelling', () => {
        bootNavBar();
        const chips = [
            { path: '//host/share', label: '//host/share' },
            { path: '//host/share/Movies', label: 'Movies' },
            { path: '//host/share/Movies/Some Film', label: 'Some Film' },
        ];
        expect(nav.pathNavBuildChips('//host/share/Movies/Some Film')).toEqual(chips);
        expect(nav.pathNavBuildChips('\\\\host\\share\\Movies\\Some Film')).toEqual(chips);
    });

    it('collapses a library on a share into a single chip', () => {
        bootNavBar('["//host/share/Movies"]');
        expect(nav.pathNavBuildChips('//host/share/Movies/Some Film')).toEqual([
            { path: '//host/share/Movies', label: '//host/share/Movies' },
            { path: '//host/share/Movies/Some Film', label: 'Some Film' },
        ]);
    });
});

describe('pathNavRenderCrumbs()', () => {
    it('renders one chip per segment plus a clear-path control, and enters crumb mode', () => {
        bootNavBar('["/mnt/movies"]');
        nav.pathNavRenderCrumbs('/mnt/movies/Alien');

        const crumbs = /** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs'));
        expect(crumbs.hidden).toBe(false);
        expect(document.getElementById('path-nav-input-wrap')?.classList.contains('is-crumb-mode')).toBe(true);
        expect(crumbs.querySelectorAll('.path-nav-chip').length).toBe(2);
        expect(crumbs.querySelectorAll('[data-action="path-nav-clear-path"]').length).toBe(1);
        expect(crumbs.querySelector('[data-action="path-nav-go"]')?.getAttribute('data-path')).toBe('/mnt/movies');
    });

    it('marks a group is-clearing while the pointer or the keyboard focus is on its clear button', () => {
        bootNavBar('["/mnt/movies"]');
        nav.pathNavRenderCrumbs('/mnt/movies/Alien');
        document.body.insertAdjacentHTML('beforeend', '<div class="path-nav-chip path-nav-chip--filter"><span class="path-nav-chip-label"></span>'
            + '<button type="button" class="path-nav-chip-clear-filter"><i></i></button></div>');
        const group = /** @type {HTMLElement} */ (document.querySelector('.path-nav-path-filter'));
        const clearPath = /** @type {HTMLElement} */ (group.querySelector('.path-nav-clear-path'));
        const chip = /** @type {HTMLElement} */ (document.querySelector('.path-nav-chip--filter'));
        const clearFilter = /** @type {HTMLElement} */ (chip.querySelector('.path-nav-chip-clear-filter'));
        const icon = /** @type {HTMLElement} */ (clearFilter.querySelector('i'));

        clearPath.dispatchEvent(new PointerEvent('pointerover', {bubbles: true}));
        expect(group.classList.contains('is-clearing')).toBe(true);
        clearPath.dispatchEvent(new PointerEvent('pointerout', {bubbles: true, relatedTarget: group}));
        expect(group.classList.contains('is-clearing')).toBe(false);

        icon.dispatchEvent(new PointerEvent('pointerover', {bubbles: true, relatedTarget: chip}));
        expect(chip.classList.contains('is-clearing')).toBe(true);
        clearFilter.dispatchEvent(new PointerEvent('pointerout', {bubbles: true, relatedTarget: icon}));
        expect(chip.classList.contains('is-clearing')).toBe(true);
        icon.dispatchEvent(new PointerEvent('pointerout', {bubbles: true, relatedTarget: document.body}));
        expect(chip.classList.contains('is-clearing')).toBe(false);

        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Tab', bubbles: true}));
        clearPath.focus();
        expect(clearPath.matches(':focus-visible')).toBe(true);
        expect(group.classList.contains('is-clearing')).toBe(true);
        clearPath.blur();
        expect(group.classList.contains('is-clearing')).toBe(false);
    });

    /**
     * Leaving the last render in place kept a cleared chip one pathNavEnterCrumbMode()
     * away from reappearing, so the row is emptied as well as hidden.
     */
    it('empties the row, not just hides it, when nothing is active', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML).not.toBe('');

        nav.pathNavRenderCrumbs('');
        const crumbs = /** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs'));
        expect(crumbs.innerHTML).toBe('');
        expect(crumbs.hidden).toBe(true);
        expect(document.getElementById('path-nav-input-wrap')?.classList.contains('is-crumb-mode')).toBe(false);
    });

    it('escapes a chip label so a quote in a folder name cannot break out of the attribute', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/A "Quoted" & <Odd> Name');
        const chips = document.querySelectorAll('.path-nav-chip[data-chip-path]');
        const chip = chips[chips.length - 1];
        expect(chip?.getAttribute('data-chip-path')).toBe('/mnt/A "Quoted" & <Odd> Name');
        expect(chip?.querySelector('.path-nav-chip-label')?.textContent).toBe('A "Quoted" & <Odd> Name');
    });

    it('renders the search, preset and library filter chips beside the path', () => {
        window.appState.filterPresets = [{ id: 'p1', name: 'Missing subs' }];
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        /** @type {HTMLInputElement} */ (document.getElementById('filter-preset-id')).value = 'p1';
        nav.pathNavRenderCrumbs('');

        const html = /** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML;
        expect(html).toContain('Search: ');
        expect(html).toContain('alien');
        expect(html).toContain('Missing subs');
    });

    /**
     * `show_filter_chips` off hides the chips that duplicate a visible control. A chip with
     * no control anywhere, the task-results view, has to ignore the setting, or the
     * filter is active with nothing on screen saying so and no way to clear it.
     */
    it('keeps an alwaysShow chip when the show-filter-chips setting is off', () => {
        window.appState.showFilterChipsInPathBar = false;
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        const jobInput = /** @type {HTMLInputElement} */ (document.getElementById('task-result-job-id'));
        jobInput.value = '42';
        jobInput.dataset.taskLabel = 'Subtitle fix';
        nav.pathNavRenderCrumbs('');

        const html = /** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML;
        expect(html).toContain('Subtitle fix #42');
        expect(html).not.toContain('Search: ');
    });

    it('reveals the subfolder chevron only for chips the server says have children', async () => {
        fetchMock.mockImplementation(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { '/mnt': true, '/mnt/movies': false } }),
        }));
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        await vi.waitFor(() => {
            const shown = document.querySelectorAll('[data-action="path-nav-open-subfolders"]:not([hidden])');
            expect(shown.length).toBe(1);
            expect(/** @type {HTMLElement} */ (shown[0]).dataset.path).toBe('/mnt');
        });
    });

    it('leaves every chevron hidden when the subfolder probe fails', async () => {
        fetchMock.mockImplementation(() => Promise.resolve({ ok: false, json: () => Promise.resolve({}) }));
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        await Promise.resolve();
        await Promise.resolve();
        expect(document.querySelectorAll('[data-action="path-nav-open-subfolders"]:not([hidden])').length).toBe(0);
    });
});

// Filter chips and the clear-all button

describe('pathNavFilterChips()', () => {
    it('is empty when nothing is filtered', () => {
        bootNavBar();
        expect(nav.pathNavFilterChips()).toEqual([]);
    });

    it('names the preset when it is known and falls back when it is not', () => {
        window.appState.filterPresets = [{ id: '7', name: 'Missing subs' }];
        bootNavBar();
        const presetInput = /** @type {HTMLInputElement} */ (document.getElementById('filter-preset-id'));

        presetInput.value = '7';
        expect(nav.pathNavFilterChips()[0]).toEqual({
            key: 'Filter Preset: ',
            value: 'Missing subs',
            clearAction: 'path-nav-clear-preset',
        });

        presetInput.value = '999';
        expect(nav.pathNavFilterChips()[0].value).toBe('Filter active');
    });

    it('ignores the __none__ preset sentinel', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-preset-id')).value = '__none__';
        expect(nav.pathNavFilterChips()).toEqual([]);
    });

    it('resolves a single library id to its name through the combobox options', () => {
        bootNavBar();
        document.body.insertAdjacentHTML('beforeend',
            `<div id="library-preset-combo" data-combo='${JSON.stringify({
                options: [{ value: '__all__', label: 'All' }, { value: '3', label: 'Movies' }],
            })}'></div>`);
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '3';

        expect(nav.pathNavFilterChips()[0]).toEqual({
            key: 'Library: ',
            value: 'Movies',
            clearAction: 'path-nav-clear-library',
        });
    });

    it('falls back to the raw id when the combobox JSON is unusable', () => {
        bootNavBar();
        document.body.insertAdjacentHTML('beforeend', '<div id="library-preset-combo" data-combo="{oops"></div>');
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '3';
        expect(nav.pathNavFilterChips()[0].value).toBe('#3');
    });

    it('counts instead of naming when several libraries are selected', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '3,4';
        expect(nav.pathNavFilterChips()[0]).toEqual({
            key: 'Libraries: ',
            value: '2 selected',
            clearAction: 'path-nav-clear-library',
        });
    });

    it('ignores the __all__ library sentinel', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '__all__';
        expect(nav.pathNavFilterChips()).toEqual([]);
    });
});

describe('the clear-all button', () => {
    /**
     * The count is what answers "clear all *what?*", with the chips hidden the button
     * used to sit beside an empty field naming nothing.
     */
    it('counts the path as one of the filters it will clear', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        nav.pathNavRenderCrumbs('/mnt/movies');

        const btn = /** @type {HTMLElement} */ (document.getElementById('path-nav-clear-all'));
        expect(btn.hidden).toBe(false);
        expect(document.getElementById('path-nav-clear-all-label')?.textContent).toBe('Clear Filters (2)');
        expect(btn.getAttribute('data-tooltip')).toBe('Clear all 2 filters');
    });

    it('drops the count when there is only one thing to clear', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        expect(document.getElementById('path-nav-clear-all-label')?.textContent).toBe('Clear Filters');
        expect(document.getElementById('path-nav-clear-all')?.getAttribute('data-tooltip')).toBe('Clear the active filter');
    });

    it('hides itself when nothing is active', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('');
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-clear-all')).hidden).toBe(true);
    });
});

// Dropdown panels

describe('the dropdown panels', () => {
    it('opens one panel and closes any other that was open', () => {
        bootNavBar();
        nav.pathNavToggleDropdown('path-nav-recent-paths-panel', 'path-nav-recent-paths-btn', () => {});
        nav.pathNavToggleDropdown('path-nav-favorites-panel', 'path-nav-favorites-btn', () => {});

        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-recent-paths-panel')).hidden).toBe(true);
        expect(document.getElementById('path-nav-recent-paths-btn')?.getAttribute('aria-expanded')).toBe('false');
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel')).hidden).toBe(false);
    });

    it('toggles a panel shut on a second click and does not reload it', () => {
        bootNavBar();
        const load = vi.fn();
        nav.pathNavToggleDropdown('path-nav-favorites-panel', 'path-nav-favorites-btn', load);
        nav.pathNavToggleDropdown('path-nav-favorites-panel', 'path-nav-favorites-btn', load);

        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel')).hidden).toBe(true);
        expect(load).toHaveBeenCalledTimes(1);
    });

    it('does nothing when the panel is not on the page', () => {
        bootNavBar();
        const load = vi.fn();
        nav.pathNavToggleDropdown('no-such-panel', 'path-nav-favorites-btn', load);
        expect(load).not.toHaveBeenCalled();
    });

    it('closes every panel and drops the favorites form-open class', () => {
        bootNavBar();
        const favPanel = /** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel'));
        favPanel.hidden = false;
        favPanel.classList.add('path-nav-favorites-panel--form-open');
        nav.pathNavCloseAllDropdowns();

        expect(favPanel.hidden).toBe(true);
        expect(favPanel.classList.contains('path-nav-favorites-panel--form-open')).toBe(false);
    });

    it('asks for the shared list partials in navigate mode', () => {
        bootNavBar();
        setInputPath('/mnt/movies/A B');
        nav.pathNavLoadAndShowFavorites();
        nav.pathNavLoadAndShowRecentPaths();
        document.getElementById('path-nav-task-results-btn')?.click();

        const urls = /** @type {*} */ (window.htmx.ajax).mock.calls.map((/** @type {*} */ c) => c[1]);
        expect(urls[0]).toBe('/partials/path-lists/favorites?mode=navigate');
        expect(urls[1]).toBe('/partials/path-lists/recent?mode=navigate');
        expect(urls[2]).toBe('/partials/task-results-list');
    });

    it('keeps recent and favorite menus working after HTMX replaces their buttons', () => {
        bootNavBar();
        document.getElementById('path-nav-recent-paths-btn').outerHTML =
            '<button id="path-nav-recent-paths-btn" type="button" aria-expanded="false"></button>';
        document.getElementById('path-nav-favorites-btn').outerHTML =
            '<button id="path-nav-favorites-btn" type="button" aria-expanded="false"></button>';

        document.getElementById('path-nav-recent-paths-btn').click();
        expect(document.getElementById('path-nav-recent-paths-panel').hidden).toBe(false);
        expect(document.getElementById('path-nav-recent-paths-btn').getAttribute('aria-expanded')).toBe('true');

        document.getElementById('path-nav-favorites-btn').click();
        expect(document.getElementById('path-nav-favorites-panel').hidden).toBe(false);
        expect(document.getElementById('path-nav-favorites-btn').getAttribute('aria-expanded')).toBe('true');
        expect(window.htmx.ajax).toHaveBeenCalledTimes(2);
    });

    it('keeps Favorites open when a Recent star opens its form in one request', () => {
        bootNavBar();
        document.getElementById('path-nav-recent-paths-btn').click();
        const recent = document.getElementById('path-nav-recent-paths-panel');
        recent.innerHTML = '<div data-path-list="recent"><button data-path-list-action="favorite" data-path="/mnt/tv"></button></div>';
        window.htmx.ajax.mockClear();
        recent.querySelector('button').click();
        expect(document.getElementById('path-nav-favorites-panel').hidden).toBe(false);
        expect(recent.hidden).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax.mock.calls[0][1]).toBe('/partials/path-lists/favorites?mode=navigate&form=add&path=%2Fmnt%2Ftv');
    });

    it('cancels the favorite form on the first Escape and closes the dropdown on the second', () => {
        bootNavBar();
        document.getElementById('path-nav-favorites-btn').click();
        const panel = document.getElementById('path-nav-favorites-panel');
        panel.innerHTML = '<div data-path-list="favorites" data-path-list-favorites="[]"><div data-path-list-form><input data-path-list-field="path"></div></div>';
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(panel.classList.contains('path-nav-favorites-panel--form-open')).toBe(true);
        panel.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(panel.hidden).toBe(false);
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toBe('/partials/path-lists/favorites?mode=navigate');
        panel.innerHTML = '<div data-path-list="favorites" data-path-list-favorites="[]"></div>';
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(panel.classList.contains('path-nav-favorites-panel--form-open')).toBe(false);
        panel.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(panel.hidden).toBe(true);
    });
});

describe('crumb mode', () => {
    it('focuses and selects the input when switching to edit mode', () => {
        bootNavBar();
        nav.pathNavEnterCrumbMode();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-subfolder-panel'));
        panel.hidden = false;

        nav.pathNavEnterEditMode();
        expect(document.getElementById('path-nav-input-wrap')?.classList.contains('is-crumb-mode')).toBe(false);
        expect(panel.hidden).toBe(true);
        expect(document.activeElement?.id).toBe('path-nav-input');
    });

    it('does nothing when the bar is not on the page', () => {
        document.body.innerHTML = '';
        expect(() => {
            nav.pathNavEnterCrumbMode();
            nav.pathNavExitCrumbMode();
            nav.pathNavCloseSubfolderPanel();
        }).not.toThrow();
    });
});

describe('pathNavClearPath()', () => {
    it('clears only the path and resubmits', () => {
        bootNavBar();
        setInputPath('/mnt/movies');
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        nav.pathNavClearPath();

        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value).toBe('alien');
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });
});

describe('pathNavOnNavigated()', () => {
    it('pushes the settled path, refreshes the star and re-renders the crumbs', () => {
        bootNavBar();
        setInputPath('/mnt/movies/Alien');
        nav.pathNavOnNavigated();

        expect(document.querySelectorAll('.path-nav-chip[data-chip-path]').length).toBe(3);
        setInputPath('/mnt/movies');
        nav.pathNavOnNavigated();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('path-nav-back')).disabled).toBe(false);
    });

    it('still refreshes the crumb row when the path settled empty', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        nav.pathNavOnNavigated();
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML).toContain('alien');
    });
});

// Task-results view

describe('the Also Show mode chip', () => {
    /** The control and the table shell that says a filter narrows the rows on screen. */
    function bootWithContext(context, narrows = true) {
        bootNavBar();
        document.body.insertAdjacentHTML('beforeend', `<input type="hidden" id="additional-files" value="${context}">`
            + `<div id="media-table-wrapper"><div class="virtual-table-shell"${narrows ? ' data-filter-narrows="1"' : ''}></div></div>`);
    }

    it('names the mode last among the filter chips', () => {
        bootWithContext('title');
        expect(nav.pathNavFilterChips().at(-1)).toEqual({
            key: 'Also Show: ',
            value: 'Files for the Same Title',
            clearAction: 'path-nav-clear-additional-files',
            alwaysShow: true,
        });
    });

    it('is absent in Matching files and while no filter narrows the table', () => {
        bootWithContext('');
        expect(nav.pathNavFilterChips()).toEqual([]);
        bootWithContext('folder', false);
        expect(nav.pathNavFilterChips()).toEqual([]);
    });

    it('returns to Matching files from its clear button and reloads the table', () => {
        bootWithContext('folder');
        nav.pathNavRenderCrumbs('');

        const clear = /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-additional-files"]'));
        expect(clear).not.toBeNull();
        clear.click();

        expect(/** @type {HTMLInputElement} */ (document.getElementById('additional-files')).value).toBe('');
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML)
            .not.toContain('Files in the Same Folder');
    });
});

describe('the task-results view', () => {
    it('opens a run with no findings through a native result link in place', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a href="/media?task_result_job_id=42" data-action="task-results-open" data-job-id="42" data-label="Find files">Nothing found</a>';
        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        panel.firstElementChild?.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('task-result-job-id')).value).toBe('42');
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it.each(['ctrlKey', 'metaKey', 'shiftKey', 'altKey'])('leaves %s result navigation to the browser', (modifier) => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a href="/media?task_result_job_id=42" data-action="task-results-open" data-job-id="42">Nothing found</a>';
        const event = new MouseEvent('click', {bubbles: true, cancelable: true, [modifier]: true});
        panel.firstElementChild?.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });

    it('leaves middle-click result navigation to the browser', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<a href="/media?task_result_job_id=42" data-action="task-results-open" data-job-id="42">Nothing found</a>';
        const event = new MouseEvent('auxclick', {bubbles: true, cancelable: true, button: 1});
        panel.firstElementChild?.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });

    /**
     * The job's display name is not part of the control's value, so it rides along on the
     * element as data-task-label, without it a chip restored from the URL can only say
     * "Job #42".
     */
    it('records the job label on the control and reloads the table', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<button data-action="task-results-open" data-job-id="42" data-label="  Subtitle fix  "></button>';
        /** @type {HTMLElement} */ (panel.firstElementChild).click();

        const control = /** @type {HTMLInputElement} */ (document.getElementById('task-result-job-id'));
        expect(control.dataset.taskLabel).toBe('Subtitle fix');
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML)
            .toContain('Subtitle fix #42');
    });

    it('drops the label and the chip when the view is left through the chip X', () => {
        bootNavBar();
        const control = /** @type {HTMLInputElement} */ (document.getElementById('task-result-job-id'));
        control.value = '42';
        control.dataset.taskLabel = 'Subtitle fix';
        nav.pathNavRenderCrumbs('');

        const clear = /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-task-results"]'));
        expect(clear).not.toBeNull();
        clear.click();

        expect(control.dataset.taskLabel).toBe('');
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML)
            .not.toContain('Subtitle fix');
    });

    it('ignores a results item with no job id', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-task-results-panel'));
        panel.innerHTML = '<button data-action="task-results-open" data-job-id="0"></button>';
        /** @type {HTMLElement} */ (panel.firstElementChild).click();
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });
});

// pathNavFetch

describe('pathNavFetch()', () => {
    it('prefers the state token over stale meta and bootstrap tokens', async () => {
        window.appState.csrfToken = 'state-only-token';
        document.head.insertAdjacentHTML('beforeend', '<meta name="csrf-token" content="stale-token">');
        try {
            await nav.pathNavFetch('/api/x', 'POST', {path: '/mnt'});
            expect(fetchMock.mock.calls[0][1].headers['X-CSRF-Token']).toBe('state-only-token');
        } finally {
            document.head.querySelector('meta[name="csrf-token"]').remove();
        }
    });

    it('sends the CSRF token from the meta tag and parses the JSON body', async () => {
        window.appState.csrfToken = '';
        window.mediaUiBootstrap.csrfToken = '';
        document.body.innerHTML = '';
        document.head.insertAdjacentHTML('beforeend', '<meta name="csrf-token" content="meta-token">');
        fetchMock.mockResolvedValue({ ok: true, json: () => Promise.resolve({ ok: true, data: { a: 1 } }) });

        const out = await nav.pathNavFetch('/api/x', 'POST', { path: '/mnt' });
        expect(out).toEqual({ ok: true, data: { a: 1 } });

        const [, opts] = fetchMock.mock.calls[0];
        expect(opts.headers['X-CSRF-Token']).toBe('meta-token');
        expect(opts.headers['Content-Type']).toBe('application/json');
        expect(opts.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(opts.credentials).toBe('same-origin');
        expect(opts.body).toBe(JSON.stringify({ path: '/mnt' }));
        document.head.querySelector('meta[name="csrf-token"]')?.remove();
    });

    it('falls back to the app state token and sends no JSON body on a GET', async () => {
        await nav.pathNavFetch('/api/x');
        const [, opts] = fetchMock.mock.calls[0];
        expect(opts.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(opts.headers['Content-Type']).toBeUndefined();
        expect(opts.body).toBeUndefined();
        expect(opts.method).toBe('GET');
    });

    it('returns null on a non-OK response rather than throwing at the caller', async () => {
        fetchMock.mockResolvedValue({ ok: false, json: () => Promise.resolve({}) });
        expect(await nav.pathNavFetch('/api/x')).toBeNull();
    });

    it('returns null when the network itself fails', async () => {
        fetchMock.mockRejectedValue(new Error('offline'));
        expect(await nav.pathNavFetch('/api/x')).toBeNull();
    });
});


describe('the delegated click dispatcher', () => {
    /** @param {string} html @param {string} [into] */
    function clickAction(html, into = 'path-nav-favorites-panel') {
        const host = /** @type {HTMLElement} */ (document.getElementById(into));
        host.innerHTML = html;
        const el = /** @type {HTMLElement} */ (host.querySelector('[data-path-list-choose]') || host.firstElementChild);
        el.click();
        return el;
    }

    /** The htmx.ajax calls this test's boot produced, as [method, url, opts] triples. */
    function ajaxCalls() {
        return /** @type {*} */ (window.htmx.ajax).mock.calls;
    }

    it('closes an open dropdown when the click lands outside its wrapper', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel'));
        document.getElementById('path-nav-favorites-btn')?.click();
        expect(panel.hidden).toBe(false);
        expect(document.getElementById('path-nav-favorites-btn')?.getAttribute('aria-expanded')).toBe('true');

        document.getElementById('media-table-wrapper')?.click();
        expect(panel.hidden).toBe(true);
        expect(document.getElementById('path-nav-favorites-btn')?.getAttribute('aria-expanded')).toBe('false');
    });

    it('leaves a dropdown open when the click is inside its own wrapper', () => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-favorites-panel'));
        panel.hidden = false;
        panel.click();
        expect(panel.hidden).toBe(false);
    });

    /**
     * A drag that selects text in a panel and releases past its edge fires its click on an
     * ancestor outside the wrapper, and that release is not an outside click.
     */
    it.each(['favorites', 'recent-paths', 'task-results'])('leaves the %s panel open after a drag released outside it', (name) => {
        bootNavBar();
        const panel = /** @type {HTMLElement} */ (document.getElementById(`path-nav-${name}-panel`));
        document.getElementById(`path-nav-${name}-btn`)?.click();
        expect(panel.hidden).toBe(false);
        panel.innerHTML = '<input value="/mnt/movies">';
        const input = /** @type {HTMLElement} */ (panel.querySelector('input'));

        input.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        document.body.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(panel.hidden).toBe(false);

        const outside = /** @type {HTMLElement} */ (document.getElementById('media-table-wrapper'));
        outside.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        outside.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(panel.hidden).toBe(true);
    });

    it('closes the subfolder panel on an outside click but not on the chevron', () => {
        bootNavBar();
        const sub = /** @type {HTMLElement} */ (document.getElementById('path-nav-subfolder-panel'));
        sub.hidden = false;
        sub.dataset.openPath = '/mnt';

        // A click on another chip's chevron is not an "outside" click: the panel stays
        // open and moves to that chip, rather than closing and needing a second click.
        const chevron = clickAction(
            '<button data-action="path-nav-open-subfolders" data-path="/mnt/movies"></button>',
            'media-table-wrapper',
        );
        expect(sub.hidden).toBe(false);
        expect(sub.dataset.openPath).toBe('/mnt/movies');

        chevron.remove();
        document.getElementById('media-table-wrapper')?.click();
        expect(sub.hidden).toBe(true);
        expect(sub.dataset.openPath).toBe('');
    });

    /**
     * A recent or favorite path is a jump: the library stays for a path inside it and gives
     * way for one outside it, and the search goes.
     */
    it('jumps to a stored path, keeping a library that holds it', () => {
        window.appState.filterLookupData = {libraries: [{id: 3, root_paths: ['/mnt/movies']}]};
        bootNavBar();

        const library = /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids'));
        const query = /** @type {HTMLInputElement} */ (document.getElementById('filter-q'));
        library.value = '3';
        query.value = 'dark';

        clickAction('<div data-path-list="recent"><div data-path="/mnt/movies"><button data-path-list-choose></button></div></div>', 'path-nav-recent-paths-panel');
        expect(library.value).toBe('3');
        expect(query.value).toBe('');

        clickAction('<div data-path-list="favorites"><div data-path="/mnt/tv"><button data-path-list-choose></button></div></div>', 'path-nav-favorites-panel');
        expect(library.value).toBe('');
        window.appState.filterLookupData = {libraries: [], mediamanager_tags: [], mediamanager_custom_formats: []};
    });

    it('follows a breadcrumb chip without touching the other filters', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-go"]')).click();

        expect(tempFilter.setTempFilterRules).not.toHaveBeenCalled();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('/mnt');
    });

    it('opens the subfolder panel under the chevron and loads it, then toggles it shut', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        const chevron = /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-open-subfolders"]'));
        chevron.hidden = false;
        chevron.click();

        const sub = /** @type {HTMLElement} */ (document.getElementById('path-nav-subfolder-panel'));
        expect(sub.hidden).toBe(false);
        expect(sub.dataset.openPath).toBe('/mnt');
        expect(sub.innerHTML).toContain('Loading');
        expect(ajaxCalls().some((/** @type {*} */ c) => c[1] === '/partials/path-nav/subfolders?path=%2Fmnt')).toBe(true);

        chevron.click();
        expect(sub.hidden).toBe(true);
        expect(sub.dataset.openPath).toBe('');
    });

    it('pins an open list inside the window and unpins it when it closes', () => {
        bootNavBar();
        const button = /** @type {HTMLElement} */ (document.getElementById('path-nav-recent-paths-btn'));
        const panel = /** @type {HTMLElement} */ (document.getElementById('path-nav-recent-paths-panel'));
        button.getBoundingClientRect = () => new DOMRect(575, 250, 28, 28);
        Object.defineProperty(panel, 'offsetWidth', {configurable: true, value: 704});
        Object.defineProperty(panel, 'scrollHeight', {configurable: true, value: 900});
        vi.stubGlobal('innerWidth', 720);
        vi.stubGlobal('innerHeight', 580);

        button.click();
        expect(panel.style.position).toBe('fixed');
        expect(panel.style.left).toBe('8px');
        expect(Number.parseInt(panel.style.top, 10) + Number.parseInt(panel.style.maxHeight, 10)).toBeLessThanOrEqual(572);

        button.click();
        expect(panel.hidden).toBe(true);
        expect(panel.style.position).toBe('');
    });

    it('pins the folder list to its chevron inside the window', () => {
        bootNavBar();
        nav.pathNavRenderCrumbs('/mnt/movies');
        const chevron = /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-open-subfolders"]'));
        const sub = /** @type {HTMLElement} */ (document.getElementById('path-nav-subfolder-panel'));
        chevron.getBoundingClientRect = () => new DOMRect(650, 250, 20, 20);
        Object.defineProperty(sub, 'offsetWidth', {configurable: true, value: 320});
        Object.defineProperty(sub, 'scrollHeight', {configurable: true, value: 900});
        vi.stubGlobal('innerWidth', 720);
        vi.stubGlobal('innerHeight', 1200);

        chevron.click();
        expect(sub.style.left).toBe('392px');
        expect(sub.style.maxHeight).toBe('320px');

        chevron.click();
        expect(sub.style.position).toBe('');
    });

    it('clears the search chip and resubmits', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value = 'alien';
        /** @type {HTMLInputElement} */ (document.getElementById('top-search')).value = 'alien';
        nav.pathNavRenderCrumbs('');

        /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-search"]')).click();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-q')).value).toBe('');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('top-search')).value).toBe('');
        expect(/** @type {HTMLElement} */ (document.getElementById('path-nav-crumbs')).innerHTML).not.toContain('alien');
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });

    it('clears the preset chip back to every file', () => {
        window.appState.filterPresets = [{ id: '7', name: 'Missing subs' }];
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-preset-id')).value = '7';
        nav.pathNavRenderCrumbs('');

        /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-preset"]')).click();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('preset-id')).value).toBe('__none__');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-preset-id')).value).toBe('__none__');
        expect(presets.renderFilterPresetSelect).toHaveBeenCalled();
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });

    it('clears the library chip and re-warns about the scope', () => {
        bootNavBar();
        /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = '3';
        nav.pathNavRenderCrumbs('');

        /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-library"]')).click();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value).toBe('');
        expect(presets.renderLibraryPresetSelect).toHaveBeenCalled();
        expect(presets.updateLibraryScopeWarning).toHaveBeenCalled();
        expect(filters.submitFilters).toHaveBeenCalledTimes(1);
    });

    it('clears the whole path from the breadcrumb X', () => {
        bootNavBar();
        setInputPath('/mnt/movies');
        nav.pathNavRenderCrumbs('/mnt/movies');
        /** @type {HTMLElement} */ (document.querySelector('[data-action="path-nav-clear-path"]')).click();
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-nav-input')).value).toBe('');
    });

});
