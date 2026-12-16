/**
 * Tests for settings-libraries.js. Combobox wiring, path-level kebab,
 * and library-level scan/purge actions.
 *
 * Mirrors: web/assets/js/app/settings-libraries.js
 *
 * All imports are dynamic (inside beforeEach) so DOM fixtures exist before
 * the module-under-test evaluates its top-level `elements` object.
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import {loadOnce} from './support/load-once.js';

// Persistent mocks (hoisted, registered before any import)

const mockComboInstances = new Map();

vi.mock('app/combobox', () => {
    return {
        createComboBox: vi.fn((cfg) => {
            const id = cfg.registryId || 'mock-combo';
            const api = {
                getValue: vi.fn(() => ''),
                setValue: vi.fn(),
                setOptions: vi.fn(),
                setDisabled: vi.fn(),
                destroy: vi.fn(),
                focus: vi.fn(),
                subscribe: vi.fn(() => () => {}),
                getElement: vi.fn(() => cfg.container),
                open: vi.fn(),
                close: vi.fn(),
                toggle: vi.fn(),
                _cfg: cfg,
                _onChange: cfg.onChange,
            };
            mockComboInstances.set(id, api);
            return api;
        }),
        getCombobox: vi.fn((id) => {
            return mockComboInstances.get(id) || null;
        }),
        getComboboxFromElement: vi.fn(() => null),
        initComboboxAuto: vi.fn(),
    };
});

vi.mock('app/settings-editor-core', async (importOriginal) => {
    const actual = /** @type {typeof import('app/settings-editor-core')} */ (await importOriginal());
    return {
        // The real folder answer, because tests read the card text it writes.
        showFolderState: actual.showFolderState,
        closeModal: vi.fn((modal) => {
            modal.style.removeProperty('display');
            modal.hidden = true;
        }),
        openModal: vi.fn((modal) => {
            modal.style.removeProperty('display');
            modal.hidden = false;
        }),
        normalizeConnectionFromServer: vi.fn((c) => c),
        wireModalBackdropClose: vi.fn(),
        setModalMessageEl: vi.fn((el, message, state) => {
            if (!(el instanceof HTMLElement)) {
                return;
            }
            el.textContent = message;
            el.className = state === 'success' ? 'inline-status inline-status--success' : (state === 'pending' ? 'inline-status' : 'inline-status inline-status--error');
        }),
    };
});

vi.mock('app/toast', () => {
    return {
        toast: {
            success: vi.fn(),
            error: vi.fn(),
            info: vi.fn(),
            warning: vi.fn(),
        },
    };
});

vi.mock('app/confirm', () => {
    return {
        confirmDialog: vi.fn(() => Promise.resolve(true)),
        // Mimics confirm.js's real task handling just enough for
        // settings-libraries.js's purge flow to be exercised: when a `task`
        // is supplied, run its submit(requestId) and resolve `confirmed`
        // from the result, instead of the always-true default. Real
        // confirm.js behavior (busy state, Mercure wait, error slot) is
        // covered separately by tests/js/confirm.test.js.
        // Mimics confirm.js's real task handling just enough for the purge and
        // delete flows: run submit(requestId, state) and resolve `confirmed`
        // from the result. `state.checkboxChecked` mirrors the checkbox's
        // DECLARED initial state. Tests that need "the user checked it" override
        // confirmAsk for that call (see checkTheEscalation below). Getting this
        // wrong would silently make every delete look like a purge.
        confirmAsk: vi.fn((opts) => {
            const state = {
                checkboxChecked: Boolean(opts && opts.checkbox && opts.checkbox.checked),
                inputValue: '',
            };
            if (opts && opts.task) {
                return Promise.resolve(opts.task.submit('test-request-id', state)).then((result) => ({
                    confirmed: !result || result.ok !== false,
                    checkboxChecked: state.checkboxChecked,
                    inputValue: '',
                }));
            }
            return Promise.resolve({ confirmed: true, ...state });
        }),
    };
});

// All imports are dynamic. No top-level imports of modules under test.

/** @type {typeof import('app/settings-libraries')} */
let mod;
/** @type {typeof import('app/combobox')} */
let comboMock;
/** @type {typeof import('app/confirm')} */
let confirmMock;
/** @type {typeof import('app/toast')} */
let toastMock;
/** @type {HTMLElement} */
let container;

// Setup / teardown

/**
 * The repeating timers the modules under test start, such as a launched scan's fallback poll. Each
 * test imports the modules again, so a timer an earlier test started would tick into a later test,
 * which a loaded machine runs slowly enough for a 5 second poll to reach.
 * @type {number[]}
 */
const startedIntervals = [];

/** Builds the Libraries page and loads its modules afresh, with the globals they read as they load. */
async function loadLibrariesPage() {
    vi.clearAllMocks();
    const setIntervalOf = window.setInterval.bind(window);
    vi.spyOn(window, 'setInterval').mockImplementation((...args) => {
        const id = setIntervalOf(...args);
        startedIntervals.push(id);
        return id;
    });
    mockComboInstances.clear();
    window.mediaUiBootstrap.connectionsSettingsUrl = '/settings/connections';

    window.htmx = {
        process: vi.fn(),
        trigger: vi.fn(),
    };
    window.__settingsBootstrap = {
        // Ids and names are what the media-server picker renders and posts, so the
        // fixture carries the same shape the bootstrap payload does.
        connections: ["sonarr", "plex", "jellyfin", "emby"].map((type) => ({
            id: type,
            name: type,
            type,
            enabled: true,
            // The view augments every connection with the media type its product owns and
            // with whether its type is a media server, both from the type's descriptor.
            expected_media_type: type === "sonarr" ? "series" : null,
            media_server: type !== "sonarr",
        })),
        // Stated, not derived from `connections` above. The module reads this key as the
        // server's answer to "what can this install reach"; leaving it out is how a real
        // page would say "nothing", which the last case in this block relies on.
        enabledProviders: ["servarr", "plex", "jellyfin", "emby", "mediainfo"],
        // The unfiltered list: the four reachable ones plus two the app cannot reach.
        // `connections` is what may be OFFERED; this is what may be NAMED.
        allConnections: [
            ...["sonarr", "plex", "jellyfin", "emby"].map((type) => ({
                id: type, name: type, type, enabled: true,
                expected_media_type: type === "sonarr" ? "series" : null,
                media_server: type !== "sonarr",
            })),
            {id: "sonarr_off", name: "Sonarr Off", type: "sonarr", enabled: false, expected_media_type: "series", media_server: false},
            {id: "plex_off", name: "Plex Off", type: "plex", enabled: false, expected_media_type: null, media_server: true},
        ],
    };

    container = document.createElement('div');
    container.className = 'settings-page';
    container.innerHTML = `
        <div id="library-modal" class="modal-backdrop" hidden>
            <div class="modal-content">
                <div class="modal-header"><h2 id="library-modal-title">Add Library</h2></div>
                <form id="library-form" class="modal-body"><input id="library-edit-index" value=""><input id="library-name" value=""><input id="library-description" value="">${['last_used', 'flat', 'folder', 'tree', 'posters'].map((view) => `<input type="radio" name="default_view" value="${view}"${view === 'last_used' ? ' checked' : ''}>`).join('')}</form>
                <div class="modal-footer">
                    <div id="library-modal-message" class="modal-message" hidden></div>
                    <button id="cancel-library-modal" type="button">Cancel</button>
                </div>
            </div>
        </div>
        <div id="path-modal" class="modal-backdrop" hidden>
            <div class="modal-content">
                <div class="modal-header"><h2 id="path-modal-title">Add Path</h2></div>
                <div class="modal-body"><input id="path-library-id" value=""><input id="path-orig" value=""><input id="path-allow-unreachable" value=""><input id="path-input" value=""><div id="path-input-status"></div><div id="path-media-type-combo"></div><p id="path-media-type-help"></p><input id="path-connection-id" name="connection_id" value=""><div id="path-connection-options"></div><div id="path-media-servers" class="path-media-servers"></div><p id="path-media-servers-status" hidden></p><div id="path-title-depth-label">Title Folders</div><p id="path-title-depth-help"></p><div id="path-title-depth-options"></div><code id="path-title-depth-preview"></code><input id="path-inotify-enabled" type="checkbox" checked><p id="path-watch-folders" hidden></p><div id="path-inotify-detail" hidden><div id="path-inotify-share-note" hidden></div></div></div>
                <div class="modal-footer modal-footer--split">
                    <button id="path-modal-back" type="button" hidden>Back</button>
                    <div id="path-modal-message" class="modal-message" hidden></div>
                    <button id="cancel-path-modal" type="button">Cancel</button>
                    <button id="save-path-btn" class="btn btn--secondary" type="submit" form="path-form"><i id="path-modal-spinner"></i> Save</button>
                    <button id="save-scan-path-btn" class="btn btn--primary" type="submit" form="path-form" name="scan_after_save" value="1">Save and Scan</button>
                </div>
            </div>
        </div>
        <button id="close-library-modal">x</button>
        <button id="close-path-modal">x</button>
        <button id="add-library-btn">Add Library</button>
        <button id="settings-save-btn" type="submit" disabled>Save Changes</button>
        <a href="/settings/connections" id="test-connections-link">add one under Connections</a>
        <div id="library-list">
            <article class="library-detail" data-library-key="lib1">
                <header class="library-detail-header">
                    <span class="library-detail-name" data-lib-id="lib1" data-lib-name="Movies" data-lib-desc="Movie collection" data-lib-default-view="flat">Movies</span>
                    <div class="library-detail-actions">
                        <button class="btn add-path-btn">Add Path</button>
                        <script type="application/json" id="confirm-lines">{"purge":["A purged line"],"remove":["A removed line"]}</script><div id="lib-dropdown-1" class="lib-scan-combo" data-lib-id="1" data-lib-combo='{"icon":"fa-solid fa-bars","closeOnSelect":true,"checkmark":false,"options":[{"value":"edit","label":"Edit","icon":"fa-solid fa-pen","separator":true},{"value":"scan","label":"Scan","icon":"fa-solid fa-arrows-rotate"},{"value":"scan-and-update","label":"Scan & Update","icon":"fa-solid fa-bolt","separator":true},{"value":"force-mediainfo","label":"Re-read MediaInfo","icon":"fa-solid fa-file-lines"},{"value":"force-servarr","label":"Media Managers","icon":"fa-solid fa-database"},{"value":"force-plex","label":"Plex","icon":"fa-solid fa-photo-film"},{"value":"force-jellyfin","label":"Jellyfin","icon":"fa-solid fa-photo-film"},{"value":"force-emby","label":"Emby","icon":"fa-solid fa-photo-film"},{"value":"reread-names","label":"Re-read Names","icon":"fa-solid fa-spell-check","separator":true},{"value":"purge","label":"Purge Scanned Data","icon":"fa-solid fa-eraser"},{"value":"delete","label":"Delete Library","icon":"fa-solid fa-trash-can"}]}'></div>
                    </div>
                </header>
                <ul class="library-detail-body library-paths-list">
                    <li class="library-path-row" data-media-type="movie"
                        data-path-library-index="0"
                        data-path-library-key="lib1"
                        data-path-index="0"
                        data-path-path="/media/Movies"
                        data-path-media-type="movie"
                        data-path-connection-id=""
                        data-path-title-depth="1"
                        data-path-inotify-enabled="0">
                        <span class="library-path-type">Movie</span>
                        <code class="library-path-code"><span class="library-path-text">/media/Movies</span></code>
                        <span class="library-path-meta"></span>
                        <div id="path-dropdown-0-0" class="path-actions-combo" data-path-id="10" data-path-lib-id="1" data-path-combo='{"icon":"fa-solid fa-ellipsis-vertical","closeOnSelect":true,"checkmark":false,"options":[{"value":"edit","label":"Edit","icon":"fa-solid fa-pen","separator":true},{"value":"scan","label":"Scan","icon":"fa-solid fa-arrows-rotate"},{"value":"scan-and-update","label":"Scan & Update","icon":"fa-solid fa-bolt","separator":true},{"value":"force-mediainfo","label":"Re-read MediaInfo","icon":"fa-solid fa-file-lines"},{"value":"force-servarr","label":"Media Managers","icon":"fa-solid fa-database"},{"value":"force-plex","label":"Plex","icon":"fa-solid fa-photo-film"},{"value":"force-jellyfin","label":"Jellyfin","icon":"fa-solid fa-photo-film"},{"value":"force-emby","label":"Emby","icon":"fa-solid fa-photo-film"},{"value":"reread-names","label":"Re-read Names","icon":"fa-solid fa-spell-check","separator":true},{"value":"purge","label":"Purge Scanned Data","icon":"fa-solid fa-eraser"},{"value":"delete","label":"Delete Path","icon":"fa-solid fa-trash-can"}]}'></div>
                    </li>
                </ul>
            </article>
        </div>
    `;
    document.body.appendChild(container);

    // Scan/purge endpoints answer JSON; the delete endpoints answer 200 + the
    // re-rendered #library-list partial as text (or 4xx + a JSON error body).
    globalThis.fetch = vi.fn(() =>
        Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true }),
            text: () => Promise.resolve('<article class="library-detail">swapped</article>'),
        })
    );

    // Dynamic imports AFTER DOM is ready
    comboMock = await import('app/combobox');
    confirmMock = await import('app/confirm');
    toastMock = await import('app/toast');
    mod = await import('app/settings-libraries');
    const depth = comboMock.createComboBox({
        container: document.getElementById('path-title-depth-options'),
        registryId: 'path-title-depth-options',
    });
    let depthValue = '1';
    depth.getValue.mockImplementation(() => depthValue);
    depth.setValue.mockImplementation((value) => { depthValue = String(value); });
}

/** Takes the page and what its modules and a test left behind away again. */
function unloadLibrariesPage() {
    startedIntervals.splice(0).forEach((id) => window.clearInterval(id));
    document.body.removeChild(container);
    container = null;
    delete window.htmx;
    delete window.__settingsBootstrap;
    delete window.mediaUiBootstrap.connectionsSettingsUrl;
    vi.restoreAllMocks();
    vi.resetModules();
}

// The first test would load these modules cold inside its time limit. See support/load-once.
// It loads them as each test does, because a mocked module, which vi.resetModules() keeps,
// is built on the globals of the first load.
await loadOnce(loadLibrariesPage);
unloadLibrariesPage();

beforeEach(loadLibrariesPage);

afterEach(unloadLibrariesPage);

// Helpers

/** @returns {import('vitest').Mock} */
function createCombo() { return comboMock.createComboBox; }

/**
 * The combobox onChange callbacks are `void handle…()`. They discard the
 * promise, so `await onChange(...)` only yields a single microtask. Anything
 * that lands after the fetch resolves (the list swap) needs a real flush.
 */
function flush() { return new Promise((resolve) => setTimeout(resolve, 0)); }
/**
 * Get the onChange callback from the last path-actions-combo createComboBox call.
 */
function getPathOnChange() {
    const pathCalls = createCombo().mock.calls.filter(
        (call) => call[0].container.classList.contains('path-actions-combo')
    );
    if (pathCalls.length === 0) return null;
    return pathCalls[pathCalls.length - 1][0].onChange;
}

/**
 * Get the onChange callback from the last lib-scan-combo createComboBox call.
 */
function getLibOnChange() {
    const libCalls = createCombo().mock.calls.filter(
        (call) => call[0].container.classList.contains('lib-scan-combo')
    );
    if (libCalls.length === 0) return null;
    return libCalls[libCalls.length - 1][0].onChange;
}

// Path-level combo initialization

describe('Path-level combobox initialization', () => {
    it('creates a combobox for each .path-actions-combo element', () => {
        mod.initLibrariesPage();

        expect(createCombo()).toHaveBeenCalled();

        const pathCalls = createCombo().mock.calls.filter(
            (call) => call[0].container.classList.contains('path-actions-combo')
        );
        expect(pathCalls.length).toBe(1);

        const pathCfg = pathCalls[0][0];
        expect(pathCfg.options.length).toBe(11);
        expect(pathCfg.options[0].value).toBe('edit');
        expect(pathCfg.options[8].value).toBe('reread-names');
        expect(pathCfg.options[9].value).toBe('purge');
        expect(pathCfg.options[10].value).toBe('delete');
        expect(pathCfg.icon).toBe('fa-solid fa-ellipsis-vertical');
        expect(pathCfg.closeOnSelect).toBe(true);
    });

    it('creates a combobox for each .lib-scan-combo element', () => {
        mod.initLibrariesPage();

        const libCalls = createCombo().mock.calls.filter(
            (call) => call[0].container.classList.contains('lib-scan-combo')
        );
        expect(libCalls.length).toBe(1);

        const libCfg = libCalls[0][0];
        expect(libCfg.options.length).toBe(11);
        expect(libCfg.options[0].value).toBe('edit');
        expect(libCfg.options[8].value).toBe('reread-names');
        expect(libCfg.options[9].value).toBe('purge');
        expect(libCfg.options[10].value).toBe('delete');
    });

    // Both menus are an icon with no placeholder, so without a name a screen reader
    // announces an unnamed field.
    it('names each icon-only menu after the path or library it acts on', () => {
        mod.initLibrariesPage();

        const nameFor = (cls) => createCombo().mock.calls
            .find((call) => call[0].container.classList.contains(cls))[0].ariaLabel;

        expect(nameFor('path-actions-combo')).toBe('Actions for /media/Movies');
        expect(nameFor('lib-scan-combo')).toBe('More actions for Movies');
    });

    it('falls back to a bare name when the row carries none', () => {
        document.querySelector('.library-path-row').dataset.pathPath = '';
        document.querySelector('.library-detail-name').remove();
        mod.initLibrariesPage();

        const nameFor = (cls) => createCombo().mock.calls
            .find((call) => call[0].container.classList.contains(cls))[0].ariaLabel;

        expect(nameFor('path-actions-combo')).toBe('Actions');
        expect(nameFor('lib-scan-combo')).toBe('More actions');
    });

    // The whole point of the redesign: one action set, so a user learns the menu
    // once. If these drift, one level silently loses an action (or gains a dead
    // option with no handler case).
    it('offers the identical action set at library and path level', () => {
        mod.initLibrariesPage();

        const valuesFor = (cls) => createCombo().mock.calls
            .filter((call) => call[0].container.classList.contains(cls))[0][0]
            .options.map((o) => o.value);

        expect(valuesFor('lib-scan-combo')).toEqual(valuesFor('path-actions-combo'));
    });

    /**
     * The menu is filtered by what the SERVER says is reachable, not by what the
     * connection rows look like. `connections` below still lists a Plex, a Jellyfin and
     * an Emby, all `enabled: true`. The shape that used to be enough to offer their
     * Force Update entries even when the scan planner had already discounted them for a
     * missing address or credential.
     */
    it('hides provider actions the server did not report as available', async () => {
        // Re-imported rather than mutated in place: the module reads the bootstrap once,
        // at import, exactly as it does on a real page load where the inline bootstrap
        // script runs before the module is fetched.
        window.__settingsBootstrap.enabledProviders = ["servarr", "mediainfo"];
        vi.resetModules();
        const freshMod = await import('app/settings-libraries');

        freshMod.initLibrariesPage();

        const values = createCombo().mock.calls
            .filter((call) => call[0].container.classList.contains('lib-scan-combo'))[0][0]
            .options.map((option) => option.value);

        expect(values).toEqual([
            'edit', 'scan', 'scan-and-update', 'force-mediainfo', 'force-servarr', 'reread-names', 'purge', 'delete',
        ]);
    });

    it('uses the canonical service artwork for the reads of one source', () => {
        mod.initLibrariesPage();

        const options = createCombo().mock.calls
            .find((call) => call[0].container.classList.contains('lib-scan-combo'))[0]
            .options;
        const iconFor = (value) => options.find((option) => option.value === value).icon;

        expect(iconFor('force-servarr')).toEqual({logo: 'servarr', title: 'Media manager metadata'});
        expect(iconFor('force-plex')).toEqual({logo: 'plex', title: 'Plex metadata'});
        expect(iconFor('force-jellyfin')).toEqual({logo: 'jellyfin', title: 'Jellyfin metadata'});
        expect(iconFor('force-emby')).toEqual({logo: 'emby', title: 'Emby metadata'});
    });
});

// Path-level edit action opens the Path modal

describe('Path-level "edit" action', () => {
    it('opens the path modal keyed by library config key + original path (not indices)', () => {
        mod.initLibrariesPage();

        const onChange = getPathOnChange();
        expect(onChange).not.toBeNull();
        onChange('edit');

        const pathModal = document.getElementById('path-modal');
        expect(pathModal.hidden).toBe(false);

        const title = document.getElementById('path-modal-title');
        expect(title.textContent).toBe('Edit Library Path');

        const pathInput = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        expect(pathInput.value).toBe('/media/Movies');

        // The server keys on the library's config key + the original path string.
        const libraryId = /** @type {HTMLInputElement} */ (document.getElementById('path-library-id'));
        expect(libraryId.value).toBe('lib1');

        const origPath = /** @type {HTMLInputElement} */ (document.getElementById('path-orig'));
        expect(origPath.value).toBe('/media/Movies');
    });
});

// Move to Library

describe('Path-level "move-to-library" action', () => {
    it('offers each other library once, read from the library heads', () => {
        document.getElementById('library-list').insertAdjacentHTML('beforeend',
            '<span class="library-detail-name" data-lib-id="films" data-lib-name="Films"></span>'
            + '<span class="library-detail-name" data-lib-id="films" data-lib-name="Films"></span>'
            + '<span class="library-detail-name" data-lib-id="uhd" data-lib-name="4K Movies"></span>');

        expect(mod.moveTargetOptions('lib1')).toEqual([
            {value: 'films', label: 'Films'},
            {value: 'uhd', label: '4K Movies'},
        ]);
        expect(mod.moveTargetOptions('films').map((option) => option.value)).toEqual(['lib1', 'uhd']);
    });

    it('opens no dialog when there is no other library', () => {
        document.body.insertAdjacentHTML('beforeend', '<div id="move-path-modal" hidden></div>');
        mod.initLibrariesPage();

        getPathOnChange()('move-to-library');

        expect(document.getElementById('move-path-modal').hidden).toBe(true);
        document.getElementById('move-path-modal').remove();
    });
});

// Path modal: media-server cards
//
// A path stores the list of servers that serve it, and an empty list is None. The dialog
// draws one checkbox card per server, the cards the media manager uses, and posts the
// checked ones as `media_servers[]`.

/**
 * The per-server checkboxes.
 * @returns {HTMLInputElement[]}
 */
function mediaServerBoxes() {
    return Array.from(
        document.querySelectorAll('#path-media-servers input[name="media_servers[]"]')
    );
}

/** The ids a submit would actually post: checked AND not disabled. */
function postedMediaServerIds() {
    return mediaServerBoxes()
        .filter((box) => box.checked && !box.disabled)
        .map((box) => box.value);
}

describe('Path modal — media-server cards', () => {
    it('draws one card per server with none checked for a path that names none', () => {
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const boxes = mediaServerBoxes();
        expect(boxes.map((box) => box.value)).toEqual(['plex', 'jellyfin', 'emby']);
        expect(boxes.every((box) => !box.checked && !box.disabled && box.type === 'checkbox')).toBe(true);
        expect(boxes.every((box) => box.closest('label').classList.contains('choice-card'))).toBe(true);
        expect(postedMediaServerIds()).toEqual([]);
        // The three-way control and its hidden flag are gone.
        expect(document.querySelector('#path-media-servers input[name="media_servers_mode"]')).toBeNull();
        expect(document.querySelector('#path-media-servers .segmented-control')).toBeNull();
        expect(document.querySelector('input[name="media_servers_disabled"]')).toBeNull();
    });

    it('checks the servers a path names and posts them', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'plex,emby';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(postedMediaServerIds()).toEqual(['plex', 'emby']);
        const plex = document.querySelector('#path-media-servers input[value="plex"]');
        expect(plex.getAttribute('aria-label')).toBe('plex');
        expect(plex.closest('label').querySelector('.logo').dataset.logo).toBe('plex');
        expect(plex.closest('label').querySelector('.choice-card__title').textContent).toBe('plex');
    });

    /** Unchecking the last server leaves an empty post, which the server stores as None. */
    it('posts nothing once the last server is unchecked', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'jellyfin';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const jellyfin = /** @type {HTMLInputElement} */ (document.querySelector('#path-media-servers input[value="jellyfin"]'));
        jellyfin.checked = false;
        jellyfin.dispatchEvent(new Event('change', {bubbles: true}));

        expect(postedMediaServerIds()).toEqual([]);
        expect(mediaServerBoxes().every((box) => !box.checked)).toBe(true);
    });

    it('says no compatible manager is available in a field note with a reference link', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaType = 'movie';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const note = document.querySelector('#path-connection-options .path-connection-empty');
        expect(note.classList.contains('field-help')).toBe(true);
        expect(note.textContent).toBe('No compatible media manager is available. Manage connections');
        expect(note.querySelector('a').classList.contains('reference-link')).toBe(true);
    });

    it('posts the library manager selected from the radio choices', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaType = 'series';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const sonarr = /** @type {HTMLInputElement} */ (
            document.querySelector('#path-connection-options input[value="sonarr"]')
        );
        sonarr.checked = true;
        sonarr.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('path-connection-id').value).toBe('sonarr');
        expect(sonarr.closest('label').classList.contains('choice-card')).toBe(true);
        expect(sonarr.getAttribute('aria-label')).toBe('sonarr');
        expect(sonarr.closest('label').querySelector('.logo').dataset.logo).toBe('sonarr');
        expect(sonarr.closest('label').querySelector('.choice-card__title').textContent).toBe('sonarr');
    });

    /** An unreachable stored manager stays visible, selected and un-pickable. */
    it('names a Servarr manager whose connection is no longer reachable, without offering it', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathConnectionId = 'sonarr_off';
        // Matching media types, so the only thing deciding what is offered here is
        // reachability. The fixture path is a movie path by default.
        row.dataset.pathMediaType = 'series';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const hidden = /** @type {HTMLInputElement} */ (document.getElementById('path-connection-id'));
        const stale = /** @type {HTMLInputElement} */ (
            document.querySelector('#path-connection-options input[value="sonarr_off"]')
        );
        expect(hidden.value).toBe('sonarr_off');
        expect(stale.checked).toBe(true);
        expect(stale.disabled).toBe(true);
        expect(stale.closest('label').textContent).toContain('Unavailable');
        expect(stale.closest('label').querySelector('.choice-card__body').textContent).toBe('Sonarr OffUnavailable');
        expect(stale.closest('label').querySelector('.logo').dataset.logo).toBe('sonarr');
        // The reachable Sonarr is still a normal choice; the unreachable one is not.
        expect(Array.from(document.querySelectorAll('#path-connection-options input:not(:disabled)'))
            .map((input) => input.value))
            .toEqual(['', 'sonarr']);
    });

    /**
     * ...and it survives the media-type dropdown being touched.
     *
     * That handler re-decides whether the current binding still suits the new type, and it
     * resolved the id against the OFFERABLE connections, where an unreachable one is
     * absent by design. Absent read as "no longer compatible", so it passed "" to
     * refreshPathConnectionOptions() and the binding was gone: a user who opened a path to
     * change its type lost its manager without being told. Resolved against
     * `allConnections`, the type test is the only thing that can clear it.
     */
    it('keeps an unreachable manager when the media type changes but still fits', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathConnectionId = 'sonarr_off';
        row.dataset.pathMediaType = 'series';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        // What the media-type combobox's hidden input dispatches on selection. "series"
        // is what the stored Sonarr expects, so nothing about the type says to drop it.
        const hidden = document.createElement('input');
        hidden.name = 'media_type';
        hidden.value = 'series';
        document.getElementById('path-media-type-combo').appendChild(hidden);
        hidden.dispatchEvent(new Event('change', {bubbles: true}));

        const manager = /** @type {HTMLInputElement} */ (document.getElementById('path-connection-id'));
        const stale = /** @type {HTMLInputElement} */ (
            document.querySelector('#path-connection-options input[value="sonarr_off"]')
        );
        expect(manager.value).toBe('sonarr_off');
        expect(stale.checked).toBe(true);
        expect(stale.disabled).toBe(true);
    });

    /** A manager that holds series makes an Unknown path a series path, which the save requires. */
    it('sets Media Type to the kind of the manager picked while it is Unknown', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaType = 'unknown';

        mod.initLibrariesPage();
        getPathOnChange()('edit');
        // The page builds this one from its markup, which the mock does not, so the test registers it.
        const typeCombo = comboMock.createComboBox({registryId: 'path-media-type-combo', container: document.getElementById('path-media-type-combo')});
        typeCombo.setValue.mockClear();

        const sonarr = /** @type {HTMLInputElement} */ (document.querySelector('#path-connection-options input[value="sonarr"]'));
        sonarr.checked = true;
        sonarr.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('path-connection-id').value).toBe('sonarr');
        expect(typeCombo.setValue).toHaveBeenCalledWith('series');
    });

    /** A type the person chose stays theirs. */
    it('leaves a chosen Media Type alone when a manager is picked', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaType = 'series';

        mod.initLibrariesPage();
        getPathOnChange()('edit');
        // The page builds this one from its markup, which the mock does not, so the test registers it.
        const typeCombo = comboMock.createComboBox({registryId: 'path-media-type-combo', container: document.getElementById('path-media-type-combo')});
        typeCombo.getValue.mockReturnValue('series');
        typeCombo.setValue.mockClear();

        const sonarr = /** @type {HTMLInputElement} */ (document.querySelector('#path-connection-options input[value="sonarr"]'));
        sonarr.checked = true;
        sonarr.dispatchEvent(new Event('change', {bubbles: true}));

        expect(typeCombo.setValue).not.toHaveBeenCalled();
    });

    /** The type test still bites: a series-only manager cannot survive a switch to music. */
    it('clears an unreachable manager the new media type rules out', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathConnectionId = 'sonarr_off';
        row.dataset.pathMediaType = 'series';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        const hidden = document.createElement('input');
        hidden.name = 'media_type';
        hidden.value = 'music';
        document.getElementById('path-media-type-combo').appendChild(hidden);
        hidden.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('path-connection-id').value).toBe('');
        expect(document.querySelector('#path-connection-options input[value="sonarr_off"]')).toBeNull();
    });

    /**
     * A stored server survives the connection behind it going away.
     *
     * The dialog posts exactly the boxes it draws, so omitting a server the app can no
     * longer reach would delete that id from the path the next time anyone saved this
     * dialog. The card stays, checked and checkable, and says it is unavailable.
     */
    it('keeps a checked server whose connection is no longer reachable', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'plex,plex_off';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(postedMediaServerIds()).toEqual(['plex', 'plex_off']);
        const stale = /** @type {HTMLInputElement} */ (document.querySelector('#path-media-servers input[value="plex_off"]'));
        expect(stale.closest('label').classList.contains('is-unavailable')).toBe(true);
        expect(stale.closest('label').querySelector('.choice-card__meta').textContent).toBe('Unavailable');
        expect(stale.getAttribute('aria-label')).toBe('Plex Off, unavailable');
    });

    /** A server that is merely unreachable and NOT already picked is not offered at all. */
    it('does not offer an unreachable server the path has not picked', () => {
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(mediaServerBoxes().map((box) => box.value)).toEqual(['plex', 'jellyfin', 'emby']);
    });

    /**
     * The role comes from the bootstrap, which reads the type's descriptor, so a media server
     * type this script has never heard of is offered and the type string decides nothing.
     */
    it('offers exactly the connections the bootstrap marks as media servers', async () => {
        const extra = [
            {id: 'other_server', name: 'other_server', type: 'otherserver', enabled: true, expected_media_type: null, media_server: true},
            {id: 'plex_unmarked', name: 'plex_unmarked', type: 'plex', enabled: true, expected_media_type: null, media_server: false},
        ];
        window.__settingsBootstrap.connections.push(...extra);
        window.__settingsBootstrap.allConnections.push(...extra);
        // Re-imported, because the module reads the bootstrap once, at import.
        vi.resetModules();
        const freshMod = await import('app/settings-libraries');
        freshMod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(mediaServerBoxes().map((box) => box.value)).toEqual(['plex', 'jellyfin', 'emby', 'other_server']);
    });

    it('says no media server is available when none is configured', async () => {
        window.__settingsBootstrap.connections = window.__settingsBootstrap.connections.filter((conn) => !conn.media_server);
        vi.resetModules();
        const freshMod = await import('app/settings-libraries');
        freshMod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(mediaServerBoxes()).toEqual([]);
        expect(document.querySelector('#path-media-servers .path-connection-empty').textContent)
            .toBe('No media server connection is available. Manage connections');
    });
});

// Path modal: the folder check suggests which media servers to check
//
// The PHP end is tests/Unit/Web/Services/MediaServerFolderCheckTest.php, which pins the
// state strings these cases answer with.

describe('Path modal — media-server folder check', () => {
    const FOLDERS_URL = '/settings/libraries/media-server-folders';

    /** Every request the dialog made to the folder check, as the path it posted. */
    function folderRequests() {
        return globalThis.fetch.mock.calls
            .filter((call) => call[0] === FOLDERS_URL)
            .map((call) => call[1].body.get('path'));
    }

    /** @returns {{promise: Promise<unknown>, resolve: (value: unknown) => void}} */
    function deferred() {
        let resolve = () => {};
        const promise = new Promise((done) => { resolve = done; });
        return {promise, resolve};
    }

    function answer(servers) {
        return {ok: true, json: () => Promise.resolve({ok: true, servers})};
    }

    /** Answers each folder request in turn from the queue, and every other request as before. */
    function answerFolderChecksWith(...responses) {
        const queue = [...responses];
        const fallback = globalThis.fetch.getMockImplementation();
        globalThis.fetch.mockImplementation((url, init) => {
            if (url === FOLDERS_URL) {
                return Promise.resolve(queue.shift());
            }
            return fallback(url, init);
        });
    }

    /** Types `path` and lets validate-path answer, as htmx does, with or without a folder. */
    function typePath(path, folderExists = true) {
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        input.value = path;
        input.dispatchEvent(new Event('input', {bubbles: true}));
        const status = document.getElementById('path-input-status');
        status.innerHTML = folderExists
            ? '<span class="dir-status--ok" data-folder-exists>Folder exists</span>'
            : '<span class="dir-status--error">That folder does not exist.</span>';
        // htmx 2 fires afterSwap on the status line with that line as `elt`, which the dialog
        // must not mistake for the input's request, then afterRequest on the input.
        status.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {elt: status}}));
        input.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: input, successful: true}}));
    }

    function meta(id) {
        const box = document.querySelector(`#path-media-servers input[value="${id}"]`);
        const el = /** @type {HTMLElement} */ (box.closest('label').querySelector('[data-folder-state]'));
        return el.hidden ? '' : el.textContent;
    }

    const VIDEOS = [
        {id: 'plex', state: 'holds', reason: ''},
        {id: 'jellyfin', state: 'holds part', reason: ''},
        {id: 'emby', state: 'holds none', reason: ''},
    ];

    it('checks the servers that hold a new path and says what each holds', async () => {
        const pending = deferred();
        answerFolderChecksWith(pending.promise);
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        typePath('/media/Videos');
        const status = document.getElementById('path-media-servers-status');
        expect(status.hidden).toBe(false);
        expect(status.textContent).toBe("Looking for this folder in each server's libraries");

        pending.resolve(answer(VIDEOS));
        await flush();

        expect(folderRequests()).toEqual(['/media/Videos']);
        expect(status.hidden).toBe(true);
        expect(postedMediaServerIds()).toEqual(['plex', 'jellyfin']);
        expect(['plex', 'jellyfin', 'emby'].map(meta))
            .toEqual(['Found', 'Partly found', 'Not found']);
    });

    it('asks about the path again through the field when Check Again is clicked', () => {
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();
        const input = document.getElementById('path-input');
        const status = document.getElementById('path-input-status');
        status.innerHTML = '<span class="dir-status--warn">No answer from this folder after 3 s.</span>'
            + '<button type="button" class="btn btn--sm" data-path-recheck><i></i> Check Again</button>';

        /** @type {HTMLElement} */ (status.querySelector('[data-path-recheck] i')).click();

        expect(window.htmx.trigger).toHaveBeenCalledWith(input, 'path-recheck');
    });

    it('asks nothing until validate-path finds the folder', async () => {
        answerFolderChecksWith(answer(VIDEOS));
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        typePath('/media/Missing', false);
        await flush();

        expect(folderRequests()).toEqual([]);
        expect(postedMediaServerIds()).toEqual([]);
    });

    it('shows the answer for a saved path and keeps its check marks', async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'emby';
        answerFolderChecksWith(answer(VIDEOS));
        mod.initLibrariesPage();

        getPathOnChange()('edit');
        await flush();

        expect(folderRequests()).toEqual(['/media/Movies']);
        expect(postedMediaServerIds()).toEqual(['emby']);
        expect(meta('plex')).toBe('Found');
        expect(meta('emby')).toBe('Not found');
    });

    it('checks again once a saved path is changed, and restores its check marks when changed back', async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'emby';
        answerFolderChecksWith(answer(VIDEOS), answer(VIDEOS), answer(VIDEOS));
        mod.initLibrariesPage();
        getPathOnChange()('edit');
        await flush();

        typePath('/media/Videos');
        await flush();
        expect(postedMediaServerIds()).toEqual(['plex', 'jellyfin']);

        // The saved folder need not exist here for its check marks to come back.
        typePath('/media/Movies', false);
        await flush();
        expect(folderRequests()).toEqual(['/media/Movies', '/media/Videos']);
        expect(postedMediaServerIds()).toEqual(['emby']);
    });

    it('saves the stored check marks when the files under a changed path are re-pointed', async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'emby';
        document.getElementById('path-modal').insertAdjacentHTML('beforeend', '<form id="path-form"><input id="path-location-choice" value=""></form>');
        document.body.insertAdjacentHTML('beforeend', '<div id="media-location-modal" hidden><form id="media-location-form"><input id="media-location-old"><input id="media-location-new"></form>'
            + '<div id="media-location-preview"></div><button id="run-media-location-btn" disabled></button></div>');
        answerFolderChecksWith(answer(VIDEOS), answer(VIDEOS));
        const folderFetch = globalThis.fetch.getMockImplementation();
        globalThis.fetch.mockImplementation((url, init) => url === '/settings/libraries/media-location/files-left-behind'
            ? Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, files: 5, old_path: '/media/Movies', new_path: '/media/Videos'})})
            : folderFetch(url, init));
        const {confirmAsk} = await import('app/confirm');
        vi.mocked(confirmAsk).mockResolvedValueOnce({confirmed: true, choice: 'ok', checkboxChecked: false, toggles: {}, inputValue: ''});
        mod.initLibrariesPage();
        getPathOnChange()('edit');
        await flush();
        typePath('/media/Videos');
        await flush();
        expect(postedMediaServerIds()).toEqual(['plex', 'jellyfin']);

        const issueRequest = vi.fn(() => postedMediaServerIds());
        const form = document.getElementById('path-form');
        form.dispatchEvent(new CustomEvent('htmx:confirm', {bubbles: true, cancelable: true, detail: {elt: form, issueRequest}}));
        await vi.waitFor(() => expect(issueRequest).toHaveBeenCalledWith(true));

        // The servers were asked about the typed path, which they learn only once the move
        // adds its mapping, so the save of the stored path keeps the stored servers.
        expect(issueRequest.mock.results[0].value).toEqual(['emby']);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-location-choice')).value).toBe('move');
    });

    it('never checks a server that cannot be reached, and lets the user check it', async () => {
        answerFolderChecksWith(answer([
            {id: 'plex', state: 'unknown', reason: 'Plex could not be reached.'},
            {id: 'jellyfin', state: 'holds', reason: ''},
            {id: 'emby', state: 'holds none', reason: ''},
        ]));
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        typePath('/media/Videos');
        await flush();

        const plex = /** @type {HTMLInputElement} */ (document.querySelector('#path-media-servers input[value="plex"]'));
        expect(plex.checked).toBe(false);
        expect(plex.disabled).toBe(false);
        expect(meta('plex')).toBe('Not reachable');
        expect(plex.closest('label').querySelector('[data-folder-state]').dataset.tooltip).toBe('Plex could not be reached.');
        expect(postedMediaServerIds()).toEqual(['jellyfin']);

        plex.checked = true;
        expect(postedMediaServerIds()).toEqual(['plex', 'jellyfin']);
    });

    it('keeps the check mark of a server that cannot be reached when a saved path changes', async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaServers = 'plex';
        answerFolderChecksWith(answer(VIDEOS), answer([
            {id: 'plex', state: 'unknown', reason: 'Plex could not be reached.'},
            {id: 'jellyfin', state: 'holds', reason: ''},
            {id: 'emby', state: 'holds none', reason: ''},
        ]));
        mod.initLibrariesPage();
        getPathOnChange()('edit');
        await flush();

        typePath('/media/Videos');
        await flush();

        expect(postedMediaServerIds()).toEqual(['plex', 'jellyfin']);
    });

    it('drops an answer that arrives after the path changed again', async () => {
        const first = deferred();
        const second = deferred();
        answerFolderChecksWith(first.promise, second.promise);
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        typePath('/media/Videos');
        typePath('/media/Music');
        second.resolve(answer([
            {id: 'plex', state: 'holds none', reason: ''},
            {id: 'jellyfin', state: 'holds', reason: ''},
            {id: 'emby', state: 'holds', reason: ''},
        ]));
        await flush();
        first.resolve(answer(VIDEOS));
        await flush();

        expect(folderRequests()).toEqual(['/media/Videos', '/media/Music']);
        expect(postedMediaServerIds()).toEqual(['jellyfin', 'emby']);
        expect(meta('plex')).toBe('Not found');
    });

    it('drops an answer for a path the user is still typing', async () => {
        const pending = deferred();
        answerFolderChecksWith(pending.promise);
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        typePath('/media/Videos');
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        input.value = '/media/Videos/Mo';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        pending.resolve(answer(VIDEOS));
        await flush();

        expect(postedMediaServerIds()).toEqual([]);
        expect(['plex', 'jellyfin', 'emby'].map(meta)).toEqual(['', '', '']);
        expect(document.getElementById('path-media-servers-status').hidden).toBe(true);
    });
});

// Path modal: monitoring caveats stay collapsed until the box is checked

describe('Path modal — monitoring', () => {
    it('keeps the note closed for a path that is not on a share, on a host that can watch', () => {
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(document.getElementById('path-inotify-detail').hidden).toBe(true);
    });

    it('opens the share note when validate-path marks a network share, and closes it when the mark goes', () => {
        mod.initLibrariesPage();
        getPathOnChange()('edit');
        const status = document.getElementById('path-input-status');
        const input = document.getElementById('path-input');

        status.innerHTML = '<span class="dir-status--ok">Folder exists</span><span data-network-share hidden></span>';
        input.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: input}}));
        expect(document.getElementById('path-inotify-detail').hidden).toBe(false);
        expect(document.getElementById('path-inotify-share-note').hidden).toBe(false);

        status.innerHTML = '<span class="dir-status--ok">Folder exists</span>';
        input.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: input}}));
        expect(document.getElementById('path-inotify-detail').hidden).toBe(true);
    });

    it('keeps the note open on a host that cannot watch', () => {
        document.getElementById('path-inotify-detail').insertAdjacentHTML('afterbegin', '<div data-host-cannot-watch></div>');
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(document.getElementById('path-inotify-detail').hidden).toBe(false);
        expect(document.getElementById('path-inotify-share-note').hidden).toBe(true);
    });

    it('starts checked for a new path, whatever the last dialog left', () => {
        mod.initLibrariesPage();
        const box = /** @type {HTMLInputElement} */ (document.getElementById('path-inotify-enabled'));

        box.checked = false;
        document.querySelector('.add-path-btn').click();

        expect(box.checked).toBe(true);
    });

    it('keeps the choice of a saved path', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathInotifyEnabled = '0';

        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-inotify-enabled')).checked).toBe(false);
    });

    it("shows an edited path's folder count from the last fill, and none for a new path", () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathWatchFolders = '12,345 folders';
        mod.initLibrariesPage();
        const line = document.getElementById('path-watch-folders');

        getPathOnChange()('edit');
        expect(line.hidden).toBe(false);
        expect(line.textContent).toBe('12,345 folders at the last count, one inotify watch each.');

        document.querySelector('.add-path-btn').click();
        expect(line.hidden).toBe(true);
    });
});

// Library-level edit action opens the Library modal

describe('Library-level "edit" action', () => {
    it('opens the library modal populated from the card name element', () => {
        mod.initLibrariesPage();

        const onChange = getLibOnChange();
        expect(onChange).not.toBeNull();
        onChange('edit');

        const libModal = document.getElementById('library-modal');
        expect(libModal.hidden).toBe(false);

        expect(document.getElementById('library-modal-title').textContent).toBe('Edit Library');

        // Config key, not the numeric data-lib-id on the combobox container.
        const editIndex = /** @type {HTMLInputElement} */ (document.getElementById('library-edit-index'));
        expect(editIndex.value).toBe('lib1');

        const nameInput = /** @type {HTMLInputElement} */ (document.getElementById('library-name'));
        expect(nameInput.value).toBe('Movies');
    });

    it("checks the library's Default View, and Add Library starts on Last Used", () => {
        mod.initLibrariesPage();
        const checked = () => /** @type {HTMLInputElement | null} */ (document.querySelector('#library-form input[name="default_view"]:checked'))?.value;

        getLibOnChange()('edit');
        expect(checked()).toBe('flat');

        document.getElementById('add-library-btn').click();
        expect(document.getElementById('library-modal-title').textContent).toBe('Add Library');
        expect(checked()).toBe('last_used');
    });
});

describe('Library save selection', () => {
    it('opens the saved library after the list swap and ignores unrelated or failed requests', () => {
        mod.initLibrariesPage();

        const list = document.getElementById('library-list');
        list.innerHTML = `
            <button class="settings-master-item" data-library-key="">All Libraries</button>
            <button class="settings-master-item" data-library-key="lib1">Movies</button>
            <button class="settings-master-item" data-library-key="new_lib">New library</button>
            <div class="library-detail-stack library-detail-stack--all">
                <div class="settings-detail" data-library-key="lib1"></div>
                <div class="settings-detail" data-library-key="new_lib">
                    <button class="add-path-btn">Add path</button>
                </div>
            </div>
        `;
        list.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));

        const form = document.getElementById('library-form');
        const name = /** @type {HTMLInputElement} */ (document.getElementById('library-name'));
        const xhr = {getResponseHeader: (header) => (header === 'X-Library-Key' ? 'new_lib' : null)};
        const saved = (elt, successful) => form.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {elt, successful, xhr},
        }));

        saved(name, true);
        saved(form, false);
        expect(list.querySelector('[data-library-key=""].settings-master-item').getAttribute('aria-selected')).toBe('true');

        saved(form, true);
        list.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(list.querySelector('[data-library-key="new_lib"].settings-master-item').getAttribute('aria-selected')).toBe('true');
        expect(list.querySelector('[data-library-key="new_lib"].settings-detail').hidden).toBe(false);
        expect(list.querySelector('[data-library-key="lib1"].settings-detail').hidden).toBe(true);
        expect(list.querySelector('.library-detail-stack').classList.contains('library-detail-stack--all')).toBe(false);
    });
});

describe('All Libraries', () => {
    function render() {
        mod.initLibrariesPage();
        const list = document.getElementById('library-list');
        list.innerHTML = `
            <input type="search" data-library-filter>
            <button class="settings-master-item" data-library-key="" data-library-name="">All Libraries</button>
            <button class="settings-master-item" data-library-key="lib1" data-library-name="Movies">Movies</button>
            <button class="settings-master-item" data-library-key="lib2" data-library-name="Music">Music</button>
            <div class="library-detail-stack library-detail-stack--all">
                <div class="settings-detail" data-library-key="lib1" data-library-name="Movies"></div>
                <div class="settings-detail" data-library-key="lib2" data-library-name="Music">
                    <button class="library-detail-open" data-library-select="lib2">Music</button>
                </div>
            </div>
        `;
        list.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        return list;
    }

    const detail = (list, key) => list.querySelector('.settings-detail[data-library-key="' + key + '"]');
    const item = (list, key) => list.querySelector('.settings-master-item[data-library-key="' + key + '"]');

    it('shows every library after a swap and narrows them with the filter', () => {
        const list = render();
        expect(item(list, '').getAttribute('aria-selected')).toBe('true');
        expect(detail(list, 'lib1').hidden).toBe(false);
        expect(detail(list, 'lib2').hidden).toBe(false);

        const filter = list.querySelector('[data-library-filter]');
        filter.value = 'mus';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(detail(list, 'lib1').hidden).toBe(true);
        expect(detail(list, 'lib2').hidden).toBe(false);
        expect(item(list, 'lib1').hidden).toBe(true);
        expect(item(list, '').hidden).toBe(false);
    });

    /** The one table keeps a row group per library, so the parts of the open one are the only ones shown. */
    it('shows every part of the open library and hides the paths card with nothing in it', () => {
        mod.initLibrariesPage();
        const list = document.getElementById('library-list');
        list.innerHTML = `
            <input type="search" data-library-filter>
            <button class="settings-master-item" data-library-key="" data-library-name="">All Libraries</button>
            <button class="settings-master-item" data-library-key="lib1" data-library-name="Movies">Movies</button>
            <button class="settings-master-item" data-library-key="lib2" data-library-name="Music">Music</button>
            <div class="library-detail-stack library-detail-stack--all">
                <article class="library-detail" data-library-key="lib1" data-library-name="Movies"></article>
                <article class="library-detail" data-library-key="lib2" data-library-name="Music"></article>
                <div class="card library-paths"><table>
                    <tbody data-library-key="lib1" data-library-name="Movies"><tr><td>a</td></tr></tbody>
                    <tbody data-library-key="lib2" data-library-name="Music"><tr><td>b</td></tr></tbody>
                </table></div>
                <div class="library-detail-danger" data-library-key="lib1"></div>
                <div class="library-detail-danger" data-library-key="lib2"></div>
            </div>
        `;
        list.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        const hidden = () => [...list.querySelectorAll('.library-detail-stack [data-library-key]')].filter((part) => part.hidden).map((part) => part.tagName + ' ' + part.dataset.libraryKey);

        item(list, 'lib2').click();
        expect(hidden()).toEqual(['ARTICLE lib1', 'TBODY lib1', 'DIV lib1']);
        expect(list.querySelector('.library-paths').hidden).toBe(false);
        expect(list.querySelector('table').classList.contains('data-table--grouped')).toBe(false);

        item(list, '').click();
        expect(list.querySelector('table').classList.contains('data-table--grouped')).toBe(true);
        const filter = list.querySelector('[data-library-filter]');
        filter.value = 'zzz';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(list.querySelector('.library-paths').hidden).toBe(true);
    });

    it('opens Change Location for all libraries when the scan menu asks', () => {
        document.getElementById('media-location-modal')?.remove();
        document.body.insertAdjacentHTML('beforeend', '<div id="media-location-modal" hidden><h2 id="media-location-modal-title"></h2><form id="media-location-form"><input id="media-location-old" data-suggested="/media"><input id="media-location-new" value="/old">'
            + '<input id="media-location-library" value="7"></form><div id="media-location-preview"></div><button id="run-media-location-btn" disabled></button></div>');
        mod.initLibrariesPage();

        document.body.dispatchEvent(new CustomEvent('change-media-location'));

        expect(document.getElementById('media-location-modal-title').textContent).toBe('Change Location for All Libraries');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('media-location-old')).value).toBe('/media');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('media-location-library')).value).toBe('0');
    });

    it('opens a library from its name and comes back to every library', () => {
        const list = render();
        list.querySelector('.library-detail-open').click();
        expect(item(list, 'lib2').getAttribute('aria-selected')).toBe('true');
        expect(detail(list, 'lib1').hidden).toBe(true);
        expect(list.querySelector('.library-detail-stack').classList.contains('library-detail-stack--all')).toBe(false);

        item(list, '').click();
        expect(detail(list, 'lib1').hidden).toBe(false);
        expect(list.querySelector('.library-detail-stack').classList.contains('library-detail-stack--all')).toBe(true);
    });
});

// Add-path opens a blank Path modal keyed by the library

describe('Add-path action', () => {
    it('opens a blank path modal with the library config key and no original path', () => {
        mod.initLibrariesPage();

        const addBtn = /** @type {HTMLElement} */ (document.querySelector('.add-path-btn'));
        expect(addBtn).not.toBeNull();
        addBtn.click();

        const pathModal = document.getElementById('path-modal');
        expect(pathModal.hidden).toBe(false);

        const title = document.getElementById('path-modal-title');
        expect(title.textContent).toBe('Add Library Path');

        // Library config key comes from the card's .library-detail-name[data-lib-id].
        const libraryId = /** @type {HTMLInputElement} */ (document.getElementById('path-library-id'));
        expect(libraryId.value).toBe('lib1');

        // No original path → the server treats it as a new path.
        const origPath = /** @type {HTMLInputElement} */ (document.getElementById('path-orig'));
        expect(origPath.value).toBe('');
    });
});

describe('Path dialog — where it opens', () => {
    /**
     * Gives the dialog's body a scroll position jsdom keeps, scrolled down as a person left it before
     * Cancel. A write while the dialog is hidden changes nothing, as in a browser, which ignores a
     * scroll position written to an element that is not displayed.
     */
    function scrolledDown() {
        const body = /** @type {HTMLElement} */ (document.querySelector('#path-modal .modal-body'));
        let top = 640;
        Object.defineProperty(body, 'scrollTop', {
            configurable: true,
            get: () => top,
            set: (value) => {
                if (!document.getElementById('path-modal').hidden) {
                    top = value;
                }
            },
        });
    }

    const top = () => document.querySelector('#path-modal .modal-body').scrollTop;

    it('opens Add Path at the top after a scroll and a Cancel', () => {
        mod.initLibrariesPage();
        scrolledDown();

        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect(top()).toBe(0);
    });

    it('opens Edit at the top after a scroll and a Cancel', async () => {
        mod.initLibrariesPage();
        scrolledDown();

        await getPathOnChange()('edit');

        expect(document.getElementById('path-orig').value).not.toBe('');
        expect(top()).toBe(0);
    });

    it('opens Metadata Settings and Title Folder Exceptions at the top of their own section', async () => {
        addExceptionsMarkup();
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <span id="path-metadata-summary">Follows the defaults</span><button type="button" id="path-metadata-edit">Edit Metadata</button>
            <section id="path-metadata-panel" hidden><code id="path-metadata-path"></code><div id="path-metadata-fields"></div></section>`);
        mod.initLibrariesPage();

        for (const [action, panel] of [['metadata-settings', 'path-metadata-panel'], ['title-folder-exceptions', 'path-title-exceptions-panel']]) {
            scrolledDown();
            await getPathOnChange()(action);

            expect([document.getElementById('path-form').hidden, document.getElementById(panel).hidden]).toEqual([true, false]);
            expect(top()).toBe(0);
        }
    });

    it('opens the panel a button in the dialog opens at its top, though the rows were scrolled down to the button', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
        scrolledDown();

        /** @type {HTMLElement} */ (document.getElementById('path-title-exceptions-edit')).click();

        expect(document.getElementById('path-title-exceptions-panel').hidden).toBe(false);
        expect(top()).toBe(0);
    });
});

describe('Metadata choices of a path', () => {
    /** Adds the metadata row, its panel, and the form's own fields. */
    function addMetadataMarkup() {
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <form id="path-form">${['metadata_source', 'episode_order', 'provider_language', 'certification_country', 'read_nfo'].map((key) => `<input type="hidden" name="${key}" value="">`).join('')}
                <span id="path-metadata-summary">Follows the defaults</span><button type="button" id="path-metadata-edit">Edit Metadata</button></form>
            <section id="path-metadata-panel" hidden><code id="path-metadata-path"></code><div id="path-metadata-fields"></div></section>`);
    }

    const value = (key) => document.querySelector(`#path-form input[name="${key}"]`).value;

    it('fills the fields from the edited path and leaves a new path at the defaults', async () => {
        addMetadataMarkup();
        mod.initLibrariesPage();
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMetadata = '{"metadata_source":"themoviedb","episode_order":"","provider_language":"ja-JP","certification_country":"","read_nfo":"1"}';
        row.dataset.pathMetadataSummary = 'First Source: TMDB';
        await getPathOnChange()('edit');
        expect(['metadata_source', 'episode_order', 'provider_language', 'read_nfo'].map(value)).toEqual(['themoviedb', '', 'ja-JP', '1']);
        expect(document.getElementById('path-metadata-summary').textContent).toBe('First Source: TMDB');

        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
        expect(['metadata_source', 'provider_language', 'read_nfo'].map(value)).toEqual(['', '', '']);
        expect(document.getElementById('path-metadata-summary').textContent).toBe('Follows the defaults');
    });

    it('starts a new path from the NFO reading new paths take, and an edited path from its own', async () => {
        addMetadataMarkup();
        const modal = document.getElementById('path-modal');
        modal.dataset.newPathMetadata = '{"read_nfo":"1"}';
        modal.dataset.newPathSummary = 'Reads NFO files';
        mod.initLibrariesPage();

        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
        expect(value('read_nfo')).toBe('1');
        expect(document.getElementById('path-metadata-summary').textContent).toBe('Reads NFO files');

        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMetadata = '{"read_nfo":""}';
        row.dataset.pathMetadataSummary = '';
        await getPathOnChange()('edit');
        expect(value('read_nfo')).toBe('');
    });

    it('starts a new path from the New Library Paths setting the page was drawn with', () => {
        addMetadataMarkup();
        const modal = /** @type {HTMLElement} */ (document.getElementById('path-modal'));
        modal.dataset.newPathMetadata = JSON.stringify({read_nfo: '1'});
        modal.dataset.newPathSummary = 'Reads NFO files';
        mod.initLibrariesPage();

        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
        expect(value('read_nfo')).toBe('1');
        expect(document.getElementById('path-metadata-summary').textContent).toBe('Reads NFO files');
    });

    it('opens the fields in place of the rows, and Done asks again what the row says', () => {
        addMetadataMarkup();
        mod.initLibrariesPage();
        /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
        document.getElementById('path-metadata-edit').click();
        expect([document.getElementById('path-form').hidden, document.getElementById('path-metadata-panel').hidden, document.getElementById('path-modal-back').hidden]).toEqual([true, false, false]);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('path-metadata-fields'), 'path-metadata-load');

        document.getElementById('path-modal-back').click();
        expect([document.getElementById('path-form').hidden, document.getElementById('path-metadata-panel').hidden]).toEqual([false, true]);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('path-metadata-summary'), 'path-metadata-summary');
    });

    it('copies a touched field into the form and asks what a save would change', () => {
        addMetadataMarkup();
        mod.initLibrariesPage();
        document.getElementById('path-metadata-fields').innerHTML = `<div id="path-metadata-form">
            <div data-path-metadata="provider_language"><input type="hidden" name="choice_language" value="ja-JP"></div>
            <input type="checkbox" data-path-metadata="read_nfo" value="1" checked></div><div id="path-metadata-changes"></div>`;
        const [language, nfo] = document.querySelectorAll('#path-metadata-form input');
        language.dispatchEvent(new Event('change', {bubbles: true}));
        nfo.dispatchEvent(new Event('change', {bubbles: true}));
        expect([value('provider_language'), value('read_nfo')]).toEqual(['ja-JP', '1']);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('path-metadata-changes'), 'path-metadata-changed');

        /** @type {HTMLInputElement} */ (nfo).checked = false;
        nfo.dispatchEvent(new Event('change', {bubbles: true}));
        expect(value('read_nfo')).toBe('');
    });

    it('reads a broken dataset as the defaults', () => {
        addMetadataMarkup();
        mod.fillPathMetadata('{', '');
        expect(value('metadata_source')).toBe('');
    });
});

// Delete action (moved out of the edit modals into the menus)

describe('Delete action', () => {
    it('POSTs the library config key — not the numeric id — to the delete endpoint', async () => {
        mod.initLibrariesPage();

        const onChange = getLibOnChange();
        expect(onChange).not.toBeNull();

        await onChange('delete');

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/settings/libraries/delete');
        expect(fetchCall[1].method).toBe('POST');
        // The combobox container carries data-lib-id="1" (the DB id); the
        // endpoint keys on the config key from .library-detail-name.
        expect(fetchCall[1].body.get('_prev_id')).toBe('lib1');
    });

    it('POSTs the library key + original path string for a path delete', async () => {
        mod.initLibrariesPage();

        const onChange = getPathOnChange();
        expect(onChange).not.toBeNull();

        await onChange('delete');

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/settings/libraries/path/delete');

        const formData = fetchCall[1].body;
        expect(formData.get('library_config_key')).toBe('lib1');
        expect(formData.get('orig_path')).toBe('/media/Movies');
        // Row ids are a render detail. The server must not be keyed on them.
        expect(formData.get('path_id')).toBeNull();
    });

    /**
     * Both delete endpoints validate CSRF, so a bare FormData here is a delete button
     * that answers 403 and looks broken. This posts through postForm() for exactly that
     * reason. Assert the token really rides along rather than trusting the call site.
     */
    it('carries the CSRF token on both delete endpoints', async () => {
        mod.initLibrariesPage();
        await getLibOnChange()('delete');

        const [, libInit] = globalThis.fetch.mock.calls[0];
        expect(libInit.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(libInit.body.get('_csrf')).toBe('test-csrf');
        expect(libInit.credentials).toBe('same-origin');

        globalThis.fetch.mockClear();

        mod.initLibrariesPage();
        await getPathOnChange()('delete');

        const [, pathInit] = globalThis.fetch.mock.calls[0];
        expect(pathInit.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(pathInit.body.get('_csrf')).toBe('test-csrf');
    });

    /**
     * Simulate the user checking "Also permanently delete all scanned data" and
     * acknowledging it, for the next confirmAsk call only.
     */
    function checkTheEscalation() {
        confirmMock.confirmAsk.mockImplementationOnce((opts) => {
            const state = { checkboxChecked: true, inputValue: '' };
            return Promise.resolve(opts.task.submit('test-request-id', state)).then((result) => ({
                confirmed: !result || result.ok !== false,
                ...state,
            }));
        });
    }

    it('does NOT send purge when the user leaves the option untouched', async () => {
        mod.initLibrariesPage();

        await getLibOnChange()('delete');

        expect(globalThis.fetch.mock.calls[0][1].body.get('purge')).toBeNull();
    });

    it('sends purge=1 when the user opts into destroying the scanned data', async () => {
        checkTheEscalation();
        mod.initLibrariesPage();

        await getLibOnChange()('delete');

        const body = globalThis.fetch.mock.calls[0][1].body;
        expect(body.get('purge')).toBe('1');
        expect(body.get('_prev_id')).toBe('lib1');
    });

    it('follows the purge job a delete with its purge queues', async () => {
        checkTheEscalation();
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, text: () => Promise.resolve('{"ok":true,"data":{"job_id":91}}')}));
        mod.initLibrariesPage();

        await getLibOnChange()('delete');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.task.followJob).toBe(true);
        expect(await askArgs.task.submit('req', {checkboxChecked: true})).toEqual({ok: true, jobId: '91'});
    });

    it('sends purge=1 for a path delete too', async () => {
        checkTheEscalation();
        mod.initLibrariesPage();

        await getPathOnChange()('delete');

        const body = globalThis.fetch.mock.calls[0][1].body;
        expect(body.get('purge')).toBe('1');
        expect(body.get('orig_path')).toBe('/media/Movies');
    });

    it('escalates rather than hiding the purge behind a bare checkbox', async () => {
        mod.initLibrariesPage();

        await getLibOnChange()('delete');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const escalate = askArgs.checkbox.escalate;
        // The heavy warning must ride along with the option, not be left to the
        // user to infer, and it must gate OK behind an explicit acknowledgment.
        expect(escalate).toBeTruthy();
        expect(escalate.acknowledge.required).toBe(true);
        expect(escalate.okLabel).toBe('Delete & Purge');
        expect(escalate.list).toEqual(['A purged line']);
        expect(askArgs.list).toEqual(['A removed line']);
    });

    it('warns about the same losses the standalone Purge action lists', async () => {
        mod.initLibrariesPage();

        await getLibOnChange()('delete');
        const deleteList = confirmMock.confirmAsk.mock.calls[0][0].checkbox.escalate.list;

        confirmMock.confirmAsk.mockClear();
        await getLibOnChange()('purge');
        const purgeList = confirmMock.confirmAsk.mock.calls[0][0].list;

        expect(deleteList).toEqual(purgeList);
        expect(purgeList).toEqual(['A purged line']);
    });

    it('asks for confirmation without forcing purge-grade friction on a plain delete', async () => {
        mod.initLibrariesPage();

        await getPathOnChange()('delete');

        expect(confirmMock.confirmAsk).toHaveBeenCalledTimes(1);
        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.variant).toBe('warning');
        expect(askArgs.okVariant).toBe('warning');
        expect(askArgs.okLabel).toBe('Delete');
        // Purge destroys scanned data and demands an acknowledgment. A delete
        // that keeps the data must NOT copy that friction. The opt-in checkbox
        // is an offer, so it is never itself required, and unchecked it adds
        // nothing to confirm.
        expect(askArgs.checkbox.required).toBeFalsy();
        expect(askArgs.checkbox.escalate.okVariant).toBe('danger');
    });

    it('does not POST when the user cancels', async () => {
        confirmMock.confirmAsk.mockResolvedValueOnce({ confirmed: false, checkboxChecked: false, inputValue: '' });

        mod.initLibrariesPage();

        await getLibOnChange()('delete');

        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('swaps the returned list partial into #library-list on success', async () => {
        mod.initLibrariesPage();

        await getLibOnChange()('delete');
        await flush();

        expect(document.getElementById('library-list').innerHTML).toContain('swapped');
        expect(window.htmx.process).toHaveBeenCalled();
    });

    it('reports the server error and leaves the list untouched on failure', async () => {
        globalThis.fetch = vi.fn(() =>
            Promise.resolve({
                ok: false,
                text: () => Promise.resolve('{"ok":false,"error":"Unknown library."}'),
            })
        );

        mod.initLibrariesPage();
        const before = document.getElementById('library-list').innerHTML;

        await getLibOnChange()('delete');
        await flush();

        // The mocked confirmAsk mirrors confirm.js: ok:false → not confirmed.
        const result = await confirmMock.confirmAsk.mock.results[0].value;
        expect(result.confirmed).toBe(false);
        expect(document.getElementById('library-list').innerHTML).toBe(before);
    });
});

// Purge action uses confirmAsk (required checkbox) then POSTs

describe('"Re-read Names" action', () => {
    /** The endpoint answers counts and a sentence, the way the controller does. */
    function answerWith(payload) {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve(payload),
            text: () => Promise.resolve(''),
        }));
    }

    it('POSTs the library scope and reports the server sentence', async () => {
        answerWith({ok: true, message: 'Read 14 unparsed names again and linked 8 to an episode.', data: {examined: 14, linked: 8}});
        mod.initLibrariesPage();

        await getLibOnChange()('reread-names');
        await flush();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/reread-names');
        expect(fetchCall[1].method).toBe('POST');
        expect(fetchCall[1].body.get('library_id')).toBe('1');
        expect(fetchCall[1].body.get('path_id')).toBeNull();
        expect(toastMock.toast.success).toHaveBeenCalledWith('Read 14 unparsed names again and linked 8 to an episode.');
    });

    it('narrows to one path without widening to the library', async () => {
        answerWith({ok: true, message: 'Every file under this path had already been read.', data: {examined: 0, linked: 0}});
        mod.initLibrariesPage();

        await getPathOnChange()('reread-names');
        await flush();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/reread-names');
        expect(fetchCall[1].body.get('library_id')).toBe('1');
        expect(fetchCall[1].body.get('path_id')).toBe('10');
    });

    it('asks for no confirmation, because nothing is destroyed', async () => {
        answerWith({ok: true, message: 'ok', data: {}});
        mod.initLibrariesPage();

        await getPathOnChange()('reread-names');
        await flush();

        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
        expect(confirmMock.confirmAsk).not.toHaveBeenCalled();
    });

    it('surfaces a refusal as an error toast rather than a success', async () => {
        answerWith({ok: false, error: 'Path not found.'});
        mod.initLibrariesPage();

        await getLibOnChange()('reread-names');
        await flush();

        expect(toastMock.toast.error).toHaveBeenCalledWith('Path not found.');
        expect(toastMock.toast.success).not.toHaveBeenCalled();
    });
});

describe('First scan notice', () => {
    /** Counts the `libraries-changed` events the page announces while `act` runs. */
    const announced = async (act) => {
        let count = 0;
        const listener = () => {
            count += 1;
        };
        document.body.addEventListener('libraries-changed', listener);
        await act();
        document.body.removeEventListener('libraries-changed', listener);
        return count;
    };

    it('is asked for again when a save swaps the whole library list', async () => {
        mod.initLibrariesPage();
        const list = document.getElementById('library-list');

        expect(await announced(() => list.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true})))).toBe(1);
    });

    it('is left alone when a swap lands inside the list', async () => {
        mod.initLibrariesPage();
        const inside = document.createElement('div');
        document.getElementById('library-list').append(inside);

        expect(await announced(() => inside.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true})))).toBe(0);
    });

    it('is asked for again after a delete swaps the list by hand', async () => {
        mod.initLibrariesPage();

        expect(await announced(async () => {
            await getLibOnChange()('delete');
            await flush();
        })).toBe(1);
    });

    it('is asked for again after a purge, which leaves the library unscanned', async () => {
        mod.initLibrariesPage();

        expect(await announced(async () => {
            await getLibOnChange()('purge');
            await flush();
        })).toBe(1);
    });
});

describe('Purge action', () => {
    it('asks for confirmation with a required checkbox before purging a path', async () => {
        mod.initLibrariesPage();

        const onChange = getPathOnChange();
        expect(onChange).not.toBeNull();

        await onChange('purge');

        expect(confirmMock.confirmAsk).toHaveBeenCalledTimes(1);
        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.variant).toBe('danger');
        expect(askArgs.checkbox).toBeTruthy();
        expect(askArgs.checkbox.required).toBe(true);
    });

    it('POSTs path_id to /ui/libraries/purge for path-level purge when confirmed', async () => {
        mod.initLibrariesPage();

        const onChange = getPathOnChange();
        expect(onChange).not.toBeNull();

        await onChange('purge');

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/purge');
        expect(fetchCall[1].method).toBe('POST');

        const formData = fetchCall[1].body;
        expect(formData.get('path_id')).toBe('10');
        expect(formData.get('library_id')).toBeNull();
    });

    it('POSTs library_id to /ui/libraries/purge for library-level purge when confirmed', async () => {
        mod.initLibrariesPage();

        const onChange = getLibOnChange();
        expect(onChange).not.toBeNull();

        await onChange('purge');

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/purge');

        const formData = fetchCall[1].body;
        expect(formData.get('library_id')).toBe('1');
        expect(formData.get('path_id')).toBeNull();
    });

    // A purge cannot be undone, so its question names the library or the path it purges, as
    // the delete question names what it removes.
    it('names the library and the path that a purge or a delete removes', async () => {
        mod.initLibrariesPage();

        await getLibOnChange()('purge');
        await getPathOnChange()('purge');
        await getLibOnChange()('delete');
        await getPathOnChange()('delete');

        const messages = confirmMock.confirmAsk.mock.calls.map((call) => call[0].message.replace(/[⁨⁩]/g, ''));
        expect(confirmMock.confirmAsk.mock.calls[0][0].message).toContain('"⁨Movies⁩"');
        expect(messages[0]).toContain('of the library "Movies"');
        expect(messages[1]).toContain('of the path "/media/Movies"');
        expect(messages[2]).toContain('the library "Movies"');
        expect(messages[3]).toContain('the path "/media/Movies"');
    });

    it('does not POST when the user cancels the confirm dialog', async () => {
        confirmMock.confirmAsk.mockResolvedValueOnce({ confirmed: false, checkboxChecked: false, inputValue: '' });

        mod.initLibrariesPage();

        const onChange = getPathOnChange();
        expect(onChange).not.toBeNull();

        await onChange('purge');

        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    // The request only queues the purge, so an answer lost on the way leaves it unknown
    // whether the job exists, and the reader is sent to the Tasks page.
    it('says that a purge whose answer was lost may not be queued', async () => {
        globalThis.fetch = vi.fn(() => Promise.reject(new Error('network unavailable')));
        mod.initLibrariesPage();

        await getPathOnChange()('purge');

        const result = await confirmMock.confirmAsk.mock.calls[0][0].task.submit('req-lost');
        expect(result).toEqual({
            ok: false,
            error: 'Tabularr did not answer, so the purge may not be queued. The Tasks page shows whether it runs.',
        });
    });

    it('follows the purge job the request queues', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {job_id: 77}})}));
        mod.initLibrariesPage();

        await getLibOnChange()('purge');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.task.followJob).toBe(true);
        expect(await askArgs.task.submit('req')).toEqual({ok: true, jobId: '77'});
    });
});

// Library-level scan/force still routes correctly

describe('Scan and Get Latest actions', () => {
    it.each([
        ['force-plex', '/ui/libraries/force-media-server/plex'],
        ['force-jellyfin', '/ui/libraries/force-media-server/jellyfin'],
        ['force-emby', '/ui/libraries/force-media-server/emby'],
    ])('routes path-level %s without widening its scope', async (action, endpoint) => {
        mod.initLibrariesPage();

        await getPathOnChange()(action);
        await flush();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe(endpoint);
        expect(fetchCall[1].body.get('library_id')).toBe('1');
        expect(fetchCall[1].body.get('path_id')).toBe('10');
    });

    it('POSTs scan-and-update to the correct endpoint', async () => {
        mod.initLibrariesPage();

        const onChange = getLibOnChange();
        expect(onChange).not.toBeNull();

        await onChange('scan-and-update');
        await flush();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/scan-library');
        expect(fetchCall[1].method).toBe('POST');

        const formData = fetchCall[1].body;
        expect(formData.get('library_id')).toBe('1');
        expect(formData.get('scan_gates')).toBe('scan-and-update');
    });

    it('confirms and POSTs deep-scan-and-update as the explicit deep tier', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(true);
        mod.initLibrariesPage();

        await getLibOnChange()('deep-scan-and-update');
        await flush();

        expect(confirmMock.confirmDialog).toHaveBeenCalled();
        const fetchCall = globalThis.fetch.mock.calls[0];
        expect(fetchCall[0]).toBe('/ui/libraries/scan-library');
        expect(fetchCall[1].body.get('scan_gates')).toBe('deep-scan-and-update');
    });

    it('asks why before a path is read by MediaInfo again, and names the cost on the button', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(true);
        mod.initLibrariesPage();

        await getPathOnChange()('force-mediainfo');
        await flush();

        expect(confirmMock.confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            title: 'Re-read MediaInfo',
            message: expect.stringContaining('every file in this path'),
            okLabel: 'Read Every File',
        }));
        expect(globalThis.fetch.mock.calls[0][0]).toBe('/ui/libraries/refresh-mediainfo');
        expect(globalThis.fetch.mock.calls[0][1].body.get('path_id')).toBe('10');
    });

    it('reads nothing when the question is declined', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(false);
        mod.initLibrariesPage();

        await getPathOnChange()('force-mediainfo');
        await flush();

        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it.each(['force-mediainfo', 'force-servarr', 'force-plex'])('does not offer %s for a whole library', async (action) => {
        mod.initLibrariesPage();

        await getLibOnChange()(action);
        await flush();

        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    /**
     * force-plex is an ordinary force pass; force-jellyfin and force-emby also raise
     * ScanGates::fullMediaServerWalk and read every item again (~2 h 39 m for one music
     * library). The labels read as one family, so the confirm is the only thing telling
     * the two costs apart, and a canceled confirm must actually stop the request.
     */
    it.each([['force-jellyfin'], ['force-emby']])(
        'gates %s behind a confirmation the user can decline',
        async (action) => {
            confirmMock.confirmDialog.mockResolvedValueOnce(false);
            mod.initLibrariesPage();

            await getPathOnChange()(action);
        await flush();

            expect(confirmMock.confirmDialog).toHaveBeenCalled();
            expect(globalThis.fetch).not.toHaveBeenCalled();
        },
    );

    it('leaves the ordinary force-plex pass unconfirmed', async () => {
        mod.initLibrariesPage();

        await getPathOnChange()('force-plex');
        await flush();

        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    /**
     * These endpoints validate CSRF. They did not always, and these call sites posted a
     * bare FormData for as long as that was true. So the token is asserted here, on the
     * real menu action, not only on the postForm() helper: a call site that goes back to
     * `fetch()` would keep passing every other test in this file and start returning 403
     * in the browser.
     */
    it.each([
        ['scan-and-update'],
        ['deep-scan-and-update'],
        ['force-plex'],
    ])('sends the CSRF token with the %s action', async (action) => {
        mod.initLibrariesPage();

        await getPathOnChange()(action);
        await flush();

        const [, init] = globalThis.fetch.mock.calls[0];
        expect(init.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(init.body.get('_csrf')).toBe('test-csrf');
    });
});

/**
 * A media server type the catalog adds reaches these menus through
 * `window.mediaUiBootstrap.mediaServers` alone: its item keeps the label the view renders, and
 * its action posts to its own route with the confirm its incremental walk asks for.
 */
describe('a media server the catalog adds', () => {
    const fakeServer = {type: 'fakeserver', label: 'FakeServer', logo: null, incrementalWalk: true};
    /** @type {unknown} */
    let todaysServers;

    /** @param {string} id */
    const withFakeServerItem = (id) => {
        const el = /** @type {HTMLElement} */ (document.getElementById(id));
        const key = el.classList.contains('path-actions-combo') ? 'pathCombo' : 'libCombo';
        const cfg = JSON.parse(String(el.dataset[key]));
        const after = cfg.options.findIndex((option) => option.value === 'force-emby');
        cfg.options.splice(after + 1, 0, {value: 'force-fakeserver', label: 'FakeServer', icon: 'fa-solid fa-photo-film'});
        el.dataset[key] = JSON.stringify(cfg);
    };

    beforeEach(async () => {
        todaysServers = window.mediaUiBootstrap.mediaServers;
        window.mediaUiBootstrap.mediaServers = [...window.mediaUiBootstrap.mediaServers, fakeServer];
        window.__settingsBootstrap.enabledProviders = [...window.__settingsBootstrap.enabledProviders, 'fakeserver'];
        withFakeServerItem('lib-dropdown-1');
        withFakeServerItem('path-dropdown-0-0');
        // The enabled providers are read when the module loads, so it loads again here.
        vi.resetModules();
        comboMock = await import('app/combobox');
        confirmMock = await import('app/confirm');
        toastMock = await import('app/toast');
        mod = await import('app/settings-libraries');
    });

    afterEach(() => {
        window.mediaUiBootstrap.mediaServers = todaysServers;
    });

    it('keeps its item after the shipped servers', () => {
        mod.initLibrariesPage();

        const options = createCombo().mock.calls
            .find((call) => call[0].container.classList.contains('lib-scan-combo'))[0]
            .options;

        expect(options.map((option) => option.value).slice(5, 9))
            .toEqual(['force-plex', 'force-jellyfin', 'force-emby', 'force-fakeserver']);
        expect(options[8]).toEqual({value: 'force-fakeserver', label: 'FakeServer', icon: 'fa-solid fa-photo-film'});
    });

    it('confirms its full walk and posts a path row to its own route without widening its scope', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(true);
        mod.initLibrariesPage();

        await getPathOnChange()('force-fakeserver');
        await flush();

        expect(confirmMock.confirmDialog.mock.calls[0][0].title).toBe('Get Latest from FakeServer');
        expect(confirmMock.confirmDialog.mock.calls[0][0].message).toContain('each FakeServer library that overlaps this path');
        expect(toastMock.toast.success).toHaveBeenCalledWith('Get Latest from FakeServer queued.');

        const [endpoint, init] = globalThis.fetch.mock.calls[0];
        expect(endpoint).toBe('/ui/libraries/force-media-server/fakeserver');
        expect(init.body.get('library_id')).toBe('1');
        expect(init.body.get('path_id')).toBe('10');
    });

    it('posts nothing when its confirm is declined', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(false);
        mod.initLibrariesPage();

        await getPathOnChange()('force-fakeserver');

        expect(globalThis.fetch).not.toHaveBeenCalled();
    });
});

// Path modal: title-folder location wording and preview

describe('title-folder location', () => {
    /** Register the media type combobox the location field reads. */
    function registerMediaTypeCombo(value) {
        const mediaType = comboMock.createComboBox({
            container: document.getElementById('path-media-type-combo'),
            options: [],
            registryId: 'path-media-type-combo',
        });
        mediaType.getValue = vi.fn(() => value);
        return mediaType;
    }

    it.each([
        ['movie', 'Movie folders', '[movie folder] or [movie file]', 'Movie Folders', ' A movie file directly at that location, outside any folder, is a movie of its own.'],
        ['series', 'Series folders', '[series folder]', 'Series Folders', ''],
        ['music', 'Album folders', '[album folder]', 'Album Folders', ''],
        ['unknown', 'Title folders', '[title folder] or [file]', 'Title Folders', ' A file directly at that location, outside any folder, is a title of its own.'],
    ])('names the location for a %s path', (mediaType, noun, slot, label, loose) => {
        registerMediaTypeCombo(mediaType);
        mod.initLibrariesPage();

        document.querySelector('.add-path-btn').click();

        expect(document.getElementById('path-title-depth-label').textContent).toBe(label);
        expect(document.getElementById('path-title-depth-help').textContent)
            .toBe(noun + ' sit at the selected location below this path.' + loose);
        expect(document.getElementById('path-title-depth-preview').textContent)
            .toBe('Path / ' + slot);
    });

    it('re-words the field when the media type changes', () => {
        // Without this, a path switched to Music keeps the generic title wording.
        let mediaTypeValue = 'unknown';
        const mediaType = registerMediaTypeCombo(mediaTypeValue);
        mediaType.getValue = vi.fn(() => mediaTypeValue);

        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();
        expect(document.getElementById('path-title-depth-label').textContent).toBe('Title Folders');

        // What the combobox's hidden input dispatches on selection.
        mediaTypeValue = 'music';
        const hidden = document.createElement('input');
        hidden.name = 'media_type';
        hidden.value = 'music';
        document.getElementById('path-media-type-combo').appendChild(hidden);
        hidden.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('path-title-depth-label').textContent).toBe('Album Folders');
        expect(document.getElementById('path-title-depth-preview').textContent).toBe('Path / [folder] / [album folder]');
    });

    it('shows the chosen location against the path as it changes', () => {
        registerMediaTypeCombo('series');
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();

        const path = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        path.value = '/media/Shows';
        path.dispatchEvent(new Event('input', {bubbles: true}));

        const depth = document.createElement('input');
        depth.name = 'title_depth';
        depth.value = '3';
        document.getElementById('path-title-depth-options').appendChild(depth);
        depth.dispatchEvent(new Event('change', {bubbles: true}));

        expect(comboMock.getCombobox('path-title-depth-options').getValue()).toBe('3');
        expect(document.getElementById('path-title-depth-preview').textContent)
            .toBe('/media/Shows/[folder]/[folder]/[series folder]');
    });

    it('loads a saved folder depth into the shared dropdown', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathTitleDepth = '4';
        registerMediaTypeCombo('series');
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        expect(comboMock.getCombobox('path-title-depth-options').getValue()).toBe('4');
        expect(document.getElementById('path-title-depth-preview').textContent)
            .toBe('/media/Movies/[folder]/[folder]/[folder]/[series folder]');
    });
});

// Path modal: scan-on-save is a per-save decision

describe('Path modal — Save and Save and Scan', () => {
    it('leads with Save and Scan for a new path and with Save for an edit', () => {
        mod.initLibrariesPage();
        const save = document.getElementById('save-path-btn');
        const saveAndScan = document.getElementById('save-scan-path-btn');

        getPathOnChange()('edit');
        expect(save.classList.contains('btn--primary')).toBe(true);
        expect(saveAndScan.classList.contains('btn--secondary')).toBe(true);

        document.querySelector('.add-path-btn').click();
        expect(saveAndScan.classList.contains('btn--primary')).toBe(true);
        expect(save.classList.contains('btn--secondary')).toBe(true);
    });

    it('moves the busy spinner into the commit that was pressed', () => {
        mod.initLibrariesPage();
        document.querySelector('.add-path-btn').click();
        const saveAndScan = document.getElementById('save-scan-path-btn');
        saveAndScan.addEventListener('click', (e) => e.preventDefault());

        saveAndScan.click();

        expect(document.getElementById('path-modal-spinner').parentElement).toBe(saveAndScan);
    });

    it("clears the previous path's existence verdict on open", () => {
        mod.initLibrariesPage();
        const status = document.getElementById('path-input-status');

        status.textContent = 'Folder exists';
        document.querySelector('.add-path-btn').click();

        // Otherwise it vouches for a path that is no longer in the field.
        expect(status.textContent).toBe('');
    });
});

// Path modal: the one-click UNC fix
//
// The PHP end of this contract is tests/Unit/Web/Presenters/PathStatusPresenterTest.php,
// which pins the same attribute name on the markup this reads.

describe('"Use \\server\share" suggestion button', () => {
    const SHARE = '\\192.168.1.4\downloads\Videos\Anime';

    /** Render the status line exactly as PathStatusPresenter::unreachable() does. */
    function offerSuggestion(suggestion = SHARE) {
        document.getElementById('path-input-status').innerHTML =
            '<span class="dir-status--warn">Drive Z: is not visible.</span>' +
            `<button type="button" class="btn btn--sm" data-path-suggestion="${suggestion}">` +
            '<i></i> Use <code>x</code></button>';
        return /** @type {HTMLElement} */ (
            document.querySelector('[data-path-suggestion]')
        );
    }

    it('fills the path field with the suggested share', () => {
        mod.initLibrariesPage();
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        input.value = 'Z:\Videos\Anime';

        offerSuggestion().click();

        expect(input.value).toBe(SHARE);
    });

    /**
     * Setting .value fires nothing on its own, and two separate things watch this field:
     * htmx's own hx-trigger="input changed" existence probe, and the title-folder-depth
     * dropdown. Without the dispatch the field shows a path whose verdict still describes
     * the old one. The user is left looking at a warning about a path they just replaced.
     */
    it('dispatches an input event so the field is re-validated', () => {
        mod.initLibrariesPage();
        const input = document.getElementById('path-input');
        const seen = [];
        input.addEventListener('input', (e) => seen.push(e.bubbles));

        offerSuggestion().click();

        expect(seen).toEqual([true]);
    });

    /** The click target is the inner <i>/<code>, not the button. Delegation must climb. */
    it('works when the click lands on the icon inside the button', () => {
        mod.initLibrariesPage();
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));

        /** @type {HTMLElement} */ (
            offerSuggestion().querySelector('code')
        ).click();

        expect(input.value).toBe(SHARE);
    });

    /**
     * The status line is replaced on every keystroke, so a listener bound to the button
     * itself would stop working after the next swap. Delegation on the modal is what
     * survives it.
     */
    it('still works on a button rendered by a later swap', () => {
        mod.initLibrariesPage();
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));

        offerSuggestion('\\nas\first');
        offerSuggestion('\\nas\second').click();

        expect(input.value).toBe('\\nas\second');
    });

    it('ignores clicks elsewhere in the dialog', () => {
        mod.initLibrariesPage();
        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        input.value = 'Z:\Videos\Anime';

        document.getElementById('path-input-status').click();
        document.getElementById('path-modal-title').click();

        expect(input.value).toBe('Z:\Videos\Anime');
    });
});

// Path modal: "Add anyway"
//
// The framing for the whole feature: an unreachable path gets a warning and a
// way through, not a wall. The server half is
// tests/Unit/Web/Controllers/LibraryControllerEndpointsTest.php.

describe('"Add anyway" override', () => {
    const PATH = 'Z:\Videos\Anime';

    function offerOverride(path = PATH) {
        document.getElementById('path-input-status').innerHTML =
            '<span class="dir-status--warn">Drive Z: is not visible.</span>' +
            `<button type="button" data-path-allow-unreachable="${path}">Add anyway</button>`;
        return /** @type {HTMLElement} */ (
            document.querySelector('[data-path-allow-unreachable]')
        );
    }

    const field = () => /** @type {HTMLInputElement} */ (
        document.getElementById('path-allow-unreachable')
    );

    it('acknowledges the path and submits through the real Save button', async () => {
        mod.initLibrariesPage();
        const saved = vi.fn();
        document.getElementById('save-path-btn').addEventListener('click', saved);

        offerOverride().click();
        await Promise.resolve();
        await Promise.resolve();

        // The PATH, not a flag. The server drops it once the field moves on.
        expect(field().value).toBe(PATH);
        expect(saved).toHaveBeenCalledTimes(1);
    });

    it('does nothing when the confirmation is declined', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(false);
        mod.initLibrariesPage();
        const saved = vi.fn();
        document.getElementById('save-path-btn').addEventListener('click', saved);

        offerOverride().click();
        await Promise.resolve();
        await Promise.resolve();

        expect(field().value).toBe('');
        expect(saved).not.toHaveBeenCalled();
    });

    /**
     * Editing the path withdraws the acknowledgment: it was given for the path the user
     * was warned about, not for whatever the field says now. The server enforces this too
     * by comparing the two, so this is the second of two locks on the same door.
     */
    it('is withdrawn when the path is edited afterwards', async () => {
        mod.initLibrariesPage();
        offerOverride().click();
        await Promise.resolve();
        await Promise.resolve();
        expect(field().value).toBe(PATH);

        const input = /** @type {HTMLInputElement} */ (document.getElementById('path-input'));
        input.value = 'Z:\Videos\Something-Else';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(field().value).toBe('');
    });

    /** It is a decision about one save. A dialog reopened must not carry the last one. */
    it('does not survive reopening the dialog', async () => {
        mod.initLibrariesPage();
        offerOverride().click();
        await Promise.resolve();
        await Promise.resolve();
        expect(field().value).toBe(PATH);

        document.querySelector('.add-path-btn').click();

        expect(field().value).toBe('');
    });
});

describe('leaving for Connections with unsaved work', () => {
    function connectionsLink() {
        return /** @type {HTMLAnchorElement} */ (document.getElementById('test-connections-link'));
    }

    function clickConnections() {
        const event = new MouseEvent('click', {bubbles: true, cancelable: true, button: 0});
        connectionsLink().dispatchEvent(event);
        return event;
    }

    it('does not warn when the form is clean and no dialog is open', () => {
        mod.initLibrariesPage();
        expect(mod.librariesPageHasUnsavedWork()).toBe(false);
        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
    });

    it('warns when the path dialog is open, so the draft is not silently discarded', async () => {
        confirmMock.confirmDialog.mockResolvedValue(false);
        mod.initLibrariesPage();
        document.getElementById('path-modal').hidden = false;

        expect(mod.librariesPageHasUnsavedWork()).toBe(true);
        expect(clickConnections().defaultPrevented).toBe(true);
        expect(confirmMock.confirmDialog).toHaveBeenCalled();
        await Promise.resolve();
    });

    it('warns when the scan-settings form has unsaved edits', async () => {
        confirmMock.confirmDialog.mockResolvedValue(false);
        mod.initLibrariesPage();
        document.getElementById('settings-save-btn').disabled = false;

        expect(mod.librariesPageHasUnsavedWork()).toBe(true);
        expect(clickConnections().defaultPrevented).toBe(true);
        expect(confirmMock.confirmDialog).toHaveBeenCalled();
        await Promise.resolve();
    });
});

// The warning dot the reachability callout drives

describe('the warning dot in the master list', () => {
    /**
     * The list as it stands once the reachability callout has answered into it: one path
     * the probe found unopenable, and one it never checked.
     */
    function paintList() {
        document.getElementById('library-list').innerHTML = `
            <div class="library-reachability">
                <div class="callout">
                    <details><summary>Show the Paths</summary>
                        <ul class="library-reachability-list"><li><code>/media/Movies</code></li></ul>
                    </details>
                    <details><summary>Show the Unchecked Paths</summary>
                        <ul class="library-reachability-list library-reachability-list--unchecked">
                            <li><code>/media/Music</code></li>
                        </ul>
                    </details>
                </div>
            </div>
            <button class="settings-master-item" data-library-key="lib1" data-library-name="Movies">
                <span class="settings-master-dot" hidden></span>
            </button>
            <button class="settings-master-item" data-library-key="lib2" data-library-name="Music">
                <span class="settings-master-dot" hidden></span>
            </button>
            <article class="settings-detail" data-library-key="lib1">
                <div class="library-path-row" data-path-library-key="lib1" data-path-path="/media/Movies"></div>
            </article>
            <article class="settings-detail" data-library-key="lib2">
                <div class="library-path-row" data-path-library-key="lib2" data-path-path="/media/Music"></div>
            </article>`;
    }

    function dotOf(key) {
        return document.querySelector('.settings-master-item[data-library-key="' + key + '"] .settings-master-dot');
    }

    function settle() {
        document.getElementById('library-list').dispatchEvent(
            new CustomEvent('htmx:afterSwap', {bubbles: true}),
        );
    }

    it('marks the library whose path the probe found unopenable', () => {
        mod.initLibrariesPage();
        paintList();

        settle();

        expect(dotOf('lib1').hidden).toBe(false);
    });

    /** A Windows path is shown with backslashes, so the row is matched by the stored form the code element carries. */
    it('marks the library by the stored form of a path shown with backslashes', () => {
        mod.initLibrariesPage();
        paintList();
        document.querySelector('.library-reachability-list:not(.library-reachability-list--unchecked)').innerHTML =
            '<li><code data-stored-path="//nas/media">\\\\nas\\media</code></li>';
        document.querySelector('.library-path-row[data-path-library-key="lib1"]').dataset.pathPath = '//nas/media';

        settle();

        expect(dotOf('lib1').hidden).toBe(false);
    });

    /** An unchecked path was never observed to be unopenable, so it accuses no library. */
    it('leaves the library whose path was not checked unmarked', () => {
        mod.initLibrariesPage();
        paintList();

        settle();

        expect(dotOf('lib2').hidden).toBe(true);
    });
});

// The owed refreshes callout

describe('Run on the owed refreshes callout', () => {
    /**
     * @param {Record<string, string>} data
     * @returns {HTMLButtonElement}
     */
    function runButton(data) {
        const button = document.createElement('button');
        Object.assign(button.dataset, data);
        return button;
    }

    it('asks the header menu question for a heavy group and runs once across every library', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(true);

        await mod.runOwedRefresh(runButton({
            preset: 'scan-and-update', label: 'Scan & Update', libraryIds: '1,2', allLibraries: '1', confirmPreset: 'scan-and-update',
        }));

        expect(confirmMock.confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            message: expect.stringContaining('every title in every library'),
        }));
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(globalThis.fetch.mock.calls[0][0]).toBe('/ui/libraries/scan-all');
        expect(globalThis.fetch.mock.calls[0][1].body.get('scan_gates')).toBe('scan-and-update');
    });

    it('starts nothing when the question is declined', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(false);

        await mod.runOwedRefresh(runButton({
            preset: 'scan-and-update', libraryIds: '1', allLibraries: '1', confirmPreset: 'scan-and-update',
        }));

        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('names only the owed libraries when a heavy group is not owed by all of them', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(true).mockResolvedValueOnce(true);

        await mod.runOwedRefresh(runButton({
            preset: 'scan-and-update', libraryIds: '3,5', allLibraries: '0', confirmPreset: 'scan-and-update',
        }));
        await mod.runOwedRefresh(runButton({
            preset: 'deep-scan-and-update', libraryIds: '7', allLibraries: '0', confirmPreset: 'deep-scan-and-update',
        }));

        const messages = confirmMock.confirmDialog.mock.calls.map((call) => call[0].message);
        expect(messages[0]).toContain('every title in these 2 libraries');
        expect(messages[1]).toContain('holds about this library against every source');
        expect(messages.join(' ')).not.toContain('every library');
    });

    it('runs a light group once across the owed libraries without asking', async () => {
        await mod.runOwedRefresh(runButton({preset: 'scan-and-update', libraryIds: '3,5', allLibraries: '0'}));

        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
        expect(globalThis.fetch.mock.calls.map((call) => [call[0], call[1].body.get('library_ids'), call[1].body.get('scan_gates')])).toEqual([
            ['/ui/libraries/scan-library', '3,5', 'scan-and-update'],
        ]);
    });

    it('reads names again per library and reloads the callout, since that is no scan', async () => {
        const changed = vi.fn();
        document.body.addEventListener('owed-refreshes-changed', changed);

        await mod.runOwedRefresh(runButton({preset: 'reread-names', libraryIds: '4', allLibraries: '0'}));

        expect(globalThis.fetch.mock.calls[0][0]).toBe('/ui/libraries/reread-names');
        expect(globalThis.fetch.mock.calls[0][1].body.get('library_id')).toBe('4');
        expect(changed).toHaveBeenCalledTimes(1);
        document.body.removeEventListener('owed-refreshes-changed', changed);
    });

    it.each([
        {allLibraries: '0', expectedIds: ['3', '5']},
        {allLibraries: '1', expectedIds: [null]},
    ])('reads names again in each requested scope when allLibraries is $allLibraries', async ({allLibraries, expectedIds}) => {
        await mod.runOwedRefresh(runButton({preset: 'reread-names', libraryIds: '3,5', allLibraries}));

        expect(globalThis.fetch.mock.calls.map((call) => [call[0], call[1].body.get('library_id')])).toEqual(
            expectedIds.map((id) => ['/ui/libraries/reread-names', id]),
        );
    });
});

// Path modal: Title Folder Exceptions
//
// The dialog keeps the working exceptions, posts the ones that differ from the path's own
// Title Folders setting as JSON, and swaps its rows for the folder list while that is open.

/** Adds the exceptions row and the folder list panel to the fixture's path modal. */
function addExceptionsMarkup() {
    const body = document.querySelector('#path-modal .modal-body');
    body.insertAdjacentHTML('beforeend', `
        <form id="path-form"><input type="hidden" name="title_depth" id="depth-change-source" value="1"></form>
        <span id="path-title-exceptions-label">Title Folder Exceptions</span>
        <p id="path-title-exceptions-help"></p>
        <input type="hidden" id="path-title-folder-exceptions" name="title_folder_exceptions" value="[]">
        <span id="path-title-exceptions-count">None</span>
        <span id="path-title-exceptions-folders"></span>
        <button type="button" id="path-title-exceptions-edit">Edit Exceptions</button>
        <section id="path-title-exceptions-panel" hidden>
            <code id="path-title-exceptions-path"></code>
            <button type="button" id="path-modal-back">Back</button>
            <div id="path-title-exceptions-query">
                <input type="hidden" name="path" value="">
                <input type="hidden" name="title_depth" value="1">
                <input type="hidden" name="title_folder_exceptions" value="[]">
                <input type="hidden" name="view" value="changed">
                <button type="button" aria-pressed="true" data-path-title-exceptions-view="changed">Changed and suggested</button>
                <button type="button" aria-pressed="false" data-path-title-exceptions-view="all">All</button>
                <div id="path-title-exceptions-search" hidden><input type="search" name="q"></div>
            </div>
            <div id="path-title-exceptions-list"></div>
        </section>
    `);
}

/**
 * Opens the fixture's path for editing with these stored exceptions.
 *
 * @param {Array<{folder: string, title_depth: number}>} exceptions
 */
function openPathWithExceptions(exceptions) {
    addExceptionsMarkup();
    document.querySelector('.library-path-row').setAttribute('data-path-title-folder-exceptions', JSON.stringify(exceptions));
    mod.initLibrariesPage();
    getPathOnChange()('edit');
}

/** @returns {Array<{folder: string, title_depth: number}>} what a save posts */
function postedExceptions() {
    return JSON.parse(/** @type {HTMLInputElement} */ (document.getElementById('path-title-folder-exceptions')).value);
}

/**
 * Changes the dialog's Title Folders setting the way its combobox does.
 *
 * @param {string} value
 */
function changePathDepth(value) {
    comboMock.getCombobox('path-title-depth-options').setValue(value);
    const source = /** @type {HTMLInputElement} */ (document.getElementById('depth-change-source'));
    source.value = value;
    source.dispatchEvent(new Event('change', {bubbles: true}));
}

describe('Title folder exceptions — values', () => {
    it('reads a stored list and skips what is not an entry', () => {
        expect([...mod.parseTitleExceptions('[{"folder":"Kids","title_depth":1},{"folder":"Bad","title_depth":"2"},{"title_depth":1}]')]).toEqual([['Kids', 1]]);
        expect(mod.parseTitleExceptions('not json').size).toBe(0);
        expect(mod.parseTitleExceptions('{"folder":"Kids"}').size).toBe(0);
    });

    it('posts only what differs from the path setting, in name order', () => {
        const exceptions = new Map([['Show 10', 0], ['Kids', 0], ['Show 2', 0], ['Same', 1]]);

        expect(mod.effectiveTitleExceptions(exceptions, 2).map((entry) => entry.folder)).toEqual(['Kids', 'Show 2', 'Show 10']);
    });

    it.each([
        [0, 'Path / Kids'],
        [1, 'Path / Kids / [series folder]'],
        [3, 'Path / Kids / [folder] / [folder] / [series folder]'],
    ])('lays out depth %i as %s', (depth, layout) => {
        expect(mod.buildExceptionLayout('Kids', depth, '[series folder]')).toBe(layout);
    });

    /** A folder of several films set to Directly Under Folder reads each film inside it as a movie. */
    it('lays out a movie exception with the loose file beside the folder', () => {
        expect(mod.buildExceptionLayout('Trilogy', 1, mod.titleSlot(mod.depthWording('movie'))))
            .toBe('Path / Trilogy / [movie folder] or [movie file]');
    });
});

describe('Title Folders — the loose file', () => {
    /** A scan reads a file at the title place of a movie path as a movie of its own, so the preview shows it. */
    it.each([
        ['movie', 1, '/media/Movies/[movie folder] or [movie file]'],
        ['unknown', 1, '/media/Movies/[title folder] or [file]'],
        ['', 1, '/media/Movies/[title folder] or [file]'],
        ['movie', 2, '/media/Movies/[folder]/[movie folder] or [movie file]'],
        ['series', 1, '/media/Movies/[series folder]'],
        ['music', 2, '/media/Movies/[folder]/[album folder]'],
    ])('a %s path at depth %i previews %s', (type, depth, preview) => {
        expect(mod.buildDepthPreview('/media/Movies', depth, mod.titleSlot(mod.depthWording(type)))).toBe(preview);
    });

    /** With Show Paths As set to Client Paths, the layout names the typed server path as the person's own computer does. */
    it('names the path as Show Paths As says', () => {
        document.body.dataset.pathDisplay = 'client';
        document.body.dataset.clientMounts = JSON.stringify({'Q:': 'S:/Windows/Temp/t509/media'});
        try {
            expect(mod.buildDepthPreview('S:\\Windows\\Temp\\t509\\media\\No Such Folder', 1, mod.titleSlot(mod.depthWording('series'))))
                .toBe('Q:\\No Such Folder\\[series folder]');
            expect(mod.buildDepthPreview('/srv/other', 1, mod.titleSlot(mod.depthWording('series'))))
                .toBe('/srv/other/[series folder]');
        } finally {
            delete document.body.dataset.pathDisplay;
            delete document.body.dataset.clientMounts;
        }
    });

    it('says under Title Folders that a loose file is a title of its own', () => {
        expect(mod.depthHelp(mod.depthWording('movie'))).toBe(
            'Movie folders sit at the selected location below this path.'
            + ' A movie file directly at that location, outside any folder, is a movie of its own.');
        expect(mod.depthHelp(mod.depthWording('unknown'))).toBe(
            'Title folders sit at the selected location below this path.'
            + ' A file directly at that location, outside any folder, is a title of its own.');
        expect(mod.depthHelp(mod.depthWording('series'))).toBe('Series folders sit at the selected location below this path.');
    });
});

describe('Path modal — Media Type', () => {
    /** A new path asks for its type, so nobody adds a movie folder as Other by mistake. */
    it('opens a new path with no media type chosen', () => {
        mod.initLibrariesPage();
        // The page builds this one from its markup, which the mock does not, so the test registers it.
        const typeCombo = comboMock.createComboBox({registryId: 'path-media-type-combo', container: document.getElementById('path-media-type-combo')});

        document.querySelector('.add-path-btn').click();

        expect(typeCombo.setValue).toHaveBeenCalledWith('', true);
        expect(document.getElementById('path-media-type-help').textContent).toBe(mod.mediaTypeHelp(''));
    });

    it('keeps the type of a saved path, and reads a saved path with none as Other', () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        mod.initLibrariesPage();
        const typeCombo = comboMock.createComboBox({registryId: 'path-media-type-combo', container: document.getElementById('path-media-type-combo')});

        getPathOnChange()('edit');
        expect(typeCombo.setValue).toHaveBeenLastCalledWith('movie', true);

        row.dataset.pathMediaType = '';
        getPathOnChange()('edit');
        expect(typeCombo.setValue).toHaveBeenLastCalledWith('unknown', true);
        expect(document.getElementById('path-media-type-help').textContent).toBe(mod.mediaTypeHelp('unknown'));
    });

    it('says what an Other path does and what it leaves out', () => {
        expect(mod.mediaTypeHelp('unknown')).toBe(
            'Other is for media that is not movies, series, or music, as Other Videos is in Plex.'
            + ' Tabularr makes a title of each folder and of each file directly in the path, reads MediaInfo,'
            + ' and runs the tasks that work on files, but matches no title on TMDB or TVDB,'
            + ' reads no episodes or tracks, and takes no media manager.');
        expect(mod.mediaTypeHelp('')).toBe('Choose what the path holds, because the media type decides how Tabularr reads its titles and which services it asks about them.');
        expect(mod.mediaTypeHelp('movie')).toBe(mod.mediaTypeHelp(''));
    });
});

describe('Title folder exceptions — the dialog row', () => {
    it('opens with the stored exceptions posted and summarized', () => {
        openPathWithExceptions([{folder: 'Kids', title_depth: 1}, {folder: 'Collections', title_depth: 2}]);

        expect(postedExceptions()).toEqual([{folder: 'Collections', title_depth: 2}, {folder: 'Kids', title_depth: 1}]);
        expect(document.getElementById('path-title-exceptions-count').textContent).toBe('2 folders read differently');
        expect([...document.querySelectorAll('#path-title-exceptions-folders .badge')].map((el) => el.textContent)).toEqual(['Collections', 'Kids']);
    });

    it('says None for a path without exceptions', () => {
        openPathWithExceptions([]);

        expect(document.getElementById('path-title-exceptions-count').textContent).toBe('None');
        expect(postedExceptions()).toEqual([]);
    });

    it('leaves out an exception the path setting now gives, and keeps it for a change back', () => {
        openPathWithExceptions([{folder: 'Kids', title_depth: 1}]);

        changePathDepth('2');
        expect(postedExceptions()).toEqual([]);
        expect(document.getElementById('path-title-exceptions-count').textContent).toBe('None');

        changePathDepth('1');
        expect(postedExceptions()).toEqual([{folder: 'Kids', title_depth: 1}]);
    });

    it('names the row after the media type, as Title Folders is', () => {
        const mediaType = comboMock.createComboBox({container: document.getElementById('path-media-type-combo'), registryId: 'path-media-type-combo'});
        mediaType.getValue.mockImplementation(() => 'series');
        openPathWithExceptions([]);

        expect(document.getElementById('path-title-exceptions-label').textContent).toBe('Series Folder Exceptions');
        expect(document.getElementById('path-title-exceptions-help').textContent)
            .toBe('The listed folders keep their series folders at their own location instead of at Series Folders.');
    });
});

describe('Title folder exceptions — the health item link', () => {
    afterEach(() => {
        history.replaceState(null, '', '/');
    });

    it('opens the named path on its folder list and drops the query', () => {
        addExceptionsMarkup();
        history.replaceState(null, '', '/settings/libraries?title_folders=%2Fmedia%2FMovies%2F&setting=x');

        mod.initLibrariesPage();

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-input')).value).toBe('/media/Movies');
        expect([document.getElementById('path-form').hidden, document.getElementById('path-title-exceptions-panel').hidden]).toEqual([true, false]);
        expect(window.location.search).toBe('?setting=x');
    });

    it('opens the saved path and says why its scan was refused', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        expect(document.getElementById('path-modal').hidden).toBe(true);

        document.body.dispatchEvent(new CustomEvent('library-path-scan-refused', {detail: {path: '/media/Movies', message: 'The path is saved, but its scan was not queued.'}}));

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-orig')).value).toBe('/media/Movies');
        expect(document.getElementById('path-modal-message').textContent).toBe('The path is saved, but its scan was not queued.');
    });

    it('says which read a path save queued', async () => {
        const {toast} = await import('app/toast');
        const success = vi.spyOn(toast, 'success').mockImplementation(() => {});
        addExceptionsMarkup();
        mod.initLibrariesPage();

        document.getElementById('path-form').dispatchEvent(new CustomEvent('connection-saved', {bubbles: true, detail: {message: 'The path is saved, and a read is queued.'}}));

        expect(success.mock.calls).toEqual([['The path is saved, and a read is queued.', {placement: 'stack'}]]);
        success.mockRestore();
    });

    it('opens nothing for a path that is not configured', () => {
        addExceptionsMarkup();
        history.replaceState(null, '', '/settings/libraries?title_folders=%2Fmedia%2FOther');

        mod.initLibrariesPage();

        expect(document.getElementById('path-modal').hidden).toBe(true);
        expect(window.location.search).toBe('');
    });
});

describe('Title folder exceptions — the folder list', () => {
    it('takes the place of the rows and loads the Changed view for the typed path', () => {
        openPathWithExceptions([{folder: 'Kids', title_depth: 1}]);

        document.getElementById('path-title-exceptions-edit').click();

        const query = document.getElementById('path-title-exceptions-query');
        expect([document.getElementById('path-form').hidden, document.getElementById('path-title-exceptions-panel').hidden]).toEqual([true, false]);
        expect(document.getElementById('path-title-exceptions-path').textContent).toBe('/media/Movies');
        expect(['path', 'title_depth', 'view', 'title_folder_exceptions'].map((name) => query.querySelector(`input[name="${name}"]`).value))
            .toEqual(['/media/Movies', '1', 'changed', '[{"folder":"Kids","title_depth":1}]']);
        expect(window.htmx.trigger).toHaveBeenCalledWith(query, 'path-title-exceptions-load');

        document.getElementById('path-modal-back').click();
        expect([document.getElementById('path-form').hidden, document.getElementById('path-title-exceptions-panel').hidden]).toEqual([false, true]);
    });

    it('shows the search with the All view', () => {
        openPathWithExceptions([]);
        document.getElementById('path-title-exceptions-edit').click();

        document.querySelector('[data-path-title-exceptions-view="all"]').click();

        expect(document.querySelector('#path-title-exceptions-query input[name="view"]').value).toBe('all');
        expect(document.getElementById('path-title-exceptions-search').hidden).toBe(false);
        expect(document.querySelector('[data-path-title-exceptions-view="all"]').getAttribute('aria-pressed')).toBe('true');
    });

    it('records a row choice, draws its layout, and drops it again at the path default', () => {
        openPathWithExceptions([]);
        const list = document.getElementById('path-title-exceptions-list');
        list.innerHTML = '<table><tr data-folder="Kids"><td><code data-path-title-exceptions-layout hidden></code></td>'
            + '<td><input name="folder_title_depth" value="0"></td></tr></table>';
        const row = list.querySelector('tr');
        const input = /** @type {HTMLInputElement} */ (row.querySelector('input'));

        input.value = '1';
        input.dispatchEvent(new Event('change', {bubbles: true}));

        expect(postedExceptions()).toEqual([{folder: 'Kids', title_depth: 1}]);
        expect(row.classList.contains('is-changed')).toBe(true);
        expect(row.querySelector('code').hidden).toBe(false);
        expect(row.querySelector('code').textContent).toBe('Path / Kids / [title folder] or [file]');

        input.value = '0';
        input.dispatchEvent(new Event('change', {bubbles: true}));

        expect(postedExceptions()).toEqual([]);
        expect(row.classList.contains('is-changed')).toBe(false);
        expect(row.querySelector('code').hidden).toBe(true);
    });

    it('hides a suggestion once the row holds the suggested option, and shows it again after', () => {
        openPathWithExceptions([]);
        const list = document.getElementById('path-title-exceptions-list');
        list.innerHTML = '<table><tr data-folder="Kids" data-suggested-depth="1"><td><code data-path-title-exceptions-layout hidden></code>'
            + '<span class="badge" data-path-title-exceptions-suggestion>Suggested: directly under folder</span></td>'
            + '<td><input name="folder_title_depth" value="0"></td></tr></table>';
        const row = list.querySelector('tr');
        const input = /** @type {HTMLInputElement} */ (row.querySelector('input'));
        const suggestion = /** @type {HTMLElement} */ (row.querySelector('[data-path-title-exceptions-suggestion]'));

        input.value = '1';
        input.dispatchEvent(new Event('change', {bubbles: true}));
        expect(suggestion.hidden).toBe(true);

        input.value = '2';
        input.dispatchEvent(new Event('change', {bubbles: true}));
        expect(suggestion.hidden).toBe(false);
    });
});

/**
 * Changes the dialog's Media Type the way its combobox does, through the hidden input's change.
 *
 * @param {string} value
 */
function changeMediaType(value) {
    const host = /** @type {HTMLElement} */ (document.getElementById('path-media-type-combo'));
    let input = /** @type {HTMLInputElement|null} */ (host.querySelector('input[name="media_type"]'));
    if (!input) {
        input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'media_type';
        host.appendChild(input);
    }
    let combo = comboMock.getCombobox('path-media-type-combo');
    if (!combo) {
        combo = comboMock.createComboBox({container: host, registryId: 'path-media-type-combo'});
        let typeValue = 'unknown';
        combo.getValue.mockImplementation(() => typeValue);
        combo.setValue.mockImplementation((next) => { typeValue = String(next); });
    }
    combo.setValue(value, true);
    input.value = value;
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

/** @returns {string} the dialog's Title Folders value */
function pathDepth() {
    return String(comboMock.getCombobox('path-title-depth-options').getValue());
}

/** Opens the Add Library Path dialog from the library card. */
function addPath() {
    /** @type {HTMLElement} */ (document.querySelector('.add-path-btn')).click();
}

describe('Title folders — the default for a new path', () => {
    it('opens a new path on Directly Under Path', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        changePathDepth('3');
        addPath();

        expect(pathDepth()).toBe('1');
    });

    it('reads album folders one folder down once Music is chosen, as Lidarr keeps them', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        addPath();

        changeMediaType('music');

        expect(pathDepth()).toBe('2');
        expect(document.getElementById('path-title-depth-preview').textContent).toBe('Path / [folder] / [album folder]');
    });

    it('returns to Directly Under Path when the type changes back before a depth is chosen', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        addPath();

        changeMediaType('music');
        changeMediaType('series');
        expect(pathDepth()).toBe('1');

        changeMediaType('music');
        changeMediaType('unknown');
        expect(pathDepth()).toBe('1');
    });

    it.each(['1', '3'])('keeps depth %s once the user has chosen it', (chosen) => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        addPath();

        changePathDepth(chosen);
        changeMediaType('music');
        expect(pathDepth()).toBe(chosen);

        changeMediaType('movie');
        expect(pathDepth()).toBe(chosen);
    });

    it('keeps a chosen depth after Music picked the default', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        addPath();

        changeMediaType('music');
        changePathDepth('2');
        changeMediaType('series');

        expect(pathDepth()).toBe('2');
    });

    it('offers the default again in the next new path', () => {
        addExceptionsMarkup();
        mod.initLibrariesPage();
        addPath();
        changePathDepth('3');

        addPath();
        changeMediaType('music');

        expect(pathDepth()).toBe('2');
    });

    it('never changes the stored depth of an edited path', () => {
        addExceptionsMarkup();
        const row = /** @type {HTMLElement} */ (document.querySelector('.library-path-row'));
        row.dataset.pathMediaType = 'series';
        mod.initLibrariesPage();
        getPathOnChange()('edit');

        changeMediaType('music');
        expect(pathDepth()).toBe('1');

        row.dataset.pathMediaType = 'music';
        row.dataset.pathTitleDepth = '3';
        getPathOnChange()('edit');
        changeMediaType('movie');
        expect(pathDepth()).toBe('3');
    });
});

describe('Title folders — the health item link', () => {
    afterEach(() => {
        history.replaceState(null, '', '/');
    });

    it('opens the named path on its Title Folders field and drops the query', () => {
        addExceptionsMarkup();
        history.replaceState(null, '', '/settings/libraries?title_depth=%2Fmedia%2FMovies');

        mod.initLibrariesPage();

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-input')).value).toBe('/media/Movies');
        expect(document.getElementById('path-title-exceptions-panel').hidden).toBe(true);
        expect(comboMock.getCombobox('path-title-depth-options').focus).toHaveBeenCalled();
        expect(window.location.search).toBe('');
    });
});

describe('Select Multiple and the dialog for several paths', () => {
    /**
     * Adds the paths card of the real list, two libraries with two paths and one path, and the parts
     * of the path dialog the several-path mode reads.
     */
    function addSelectionMarkup() {
        const row = (key, index, path, inotify, readOnly, metadata) => `
            <tr class="library-path-row" data-path-library-key="${key}" data-path-index="${index}" data-path-path="${path}"
                data-path-media-type="series" data-path-inotify-enabled="${inotify}" data-path-read-only="${readOnly}"
                data-path-metadata='${JSON.stringify(metadata)}' data-path-metadata-summary="Follows the defaults">
                <td class="data-table__select library-col-select" hidden><input type="checkbox" data-path-select aria-label="Select ${path}"></td><td>${path}</td>
            </tr>`;
        document.getElementById('library-list').insertAdjacentHTML('beforeend', `
            <div class="card library-paths">
                <div class="card__head"><button type="button" data-paths-select-toggle aria-pressed="false">Select Multiple</button></div>
                <table class="library-paths-table">
                    <thead><tr><th class="library-col-select"><input type="checkbox" data-paths-select-all></th><th>Path</th></tr></thead>
                    <tbody data-library-key="tv" data-library-name="TV">
                        <tr class="data-table__group"><th><input type="checkbox" data-library-paths-select></th></tr>
                        ${row('tv', 0, '/media/tv/a', '1', '0', {metadata_source: 'themoviedb', provider_language: 'ja-JP', read_nfo: '1'})}
                        ${row('tv', 1, '/media/tv/b', '0', '0', {metadata_source: '', provider_language: 'ja-JP', read_nfo: ''})}
                    </tbody>
                    <tbody data-library-key="films" data-library-name="Films">
                        <tr class="data-table__group"><th><input type="checkbox" data-library-paths-select></th></tr>
                        ${row('films', 0, '/media/films', '0', '1', {metadata_source: '', provider_language: '', read_nfo: ''})}
                    </tbody>
                </table>
                <div class="bulk-bar" data-paths-bulk hidden><strong data-paths-select-count></strong>
                    <button type="button" data-paths-select-clear>Clear</button><button type="button" class="btn btn--primary" data-paths-edit>Edit</button></div>
            </div>`);
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <form id="path-form">
                <input type="hidden" id="path-targets" name="targets" value="" disabled><input type="hidden" id="path-bulk-changed" name="bulk_changed" value="" disabled>
                <div class="modal-form-row" data-path-several-only hidden><ul id="path-several-list"></ul></div>
                <div class="modal-form-row" id="one-only-row" data-path-one-only><input id="path-one-only-input" name="path" required></div>
                ${['metadata_source', 'episode_order', 'provider_language', 'certification_country', 'use_original_title', 'read_nfo'].map((key) => `<input type="hidden" name="${key}" value="">`).join('')}
                <span id="path-metadata-summary">Follows the defaults</span><button type="button" id="path-metadata-edit">Edit Metadata</button>
                <div id="path-access-combo"></div><p id="path-access-differs" hidden></p>
                <p id="path-inotify-differs" hidden></p>
            </form>
            <section id="path-metadata-panel" hidden><span id="path-metadata-path-label">Path: </span><code id="path-metadata-path"></code><span id="path-metadata-paths" hidden></span><div id="path-metadata-fields"></div></section>
            <section id="path-title-exceptions-panel" hidden><code id="path-title-exceptions-path"></code><div id="path-title-exceptions-search"><input name="q"></div><div id="path-title-exceptions-list"></div></section>`);
        const inotify = document.getElementById('path-inotify-enabled');
        document.getElementById('path-form').appendChild(inotify);
        comboMock.createComboBox({container: document.getElementById('path-access-combo'), registryId: 'path-access-combo'});
    }

    const box = (path) => /** @type {HTMLInputElement} */ (document.querySelector(`.library-path-row[data-path-path="${path}"] [data-path-select]`));
    const checkInput = (input, checked = true) => {
        input.checked = checked;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    };
    const card = () => /** @type {HTMLElement} */ (document.querySelector('.library-paths'));
    const bar = () => /** @type {HTMLElement} */ (document.querySelector('[data-paths-bulk]'));
    const value = (key) => /** @type {HTMLInputElement} */ (document.querySelector(`#path-form input[name="${key}"]`)).value;
    const changed = () => /** @type {HTMLInputElement} */ (document.getElementById('path-bulk-changed')).value.split(',').filter(Boolean).sort();
    const openSelected = (...paths) => {
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-toggle]')).click();
        paths.forEach((path) => checkInput(box(path)));
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-edit]')).click();
    };

    it('shows the checkboxes while Select Multiple is on, and turning it off clears them', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        const toggle = /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-toggle]'));

        const cell = /** @type {HTMLElement} */ (box('/media/tv/a').closest('td'));
        expect(cell.hidden).toBe(true);
        toggle.click();
        expect(card().classList.contains('library-paths--selecting')).toBe(true);
        expect(toggle.getAttribute('aria-pressed')).toBe('true');
        expect(cell.hidden).toBe(false);
        expect(bar().hidden).toBe(true);

        checkInput(box('/media/tv/a'));
        checkInput(box('/media/films'));
        expect(bar().hidden).toBe(false);
        expect(document.querySelector('[data-paths-select-count]').textContent).toBe('2 paths selected');

        toggle.click();
        expect(card().classList.contains('library-paths--selecting')).toBe(false);
        expect(cell.hidden).toBe(true);
        expect([box('/media/tv/a').checked, box('/media/films').checked, bar().hidden]).toEqual([false, false, true]);
    });

    it('selects every path of a library from its row, and every path shown from the head', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-toggle]')).click();
        const tvBox = /** @type {HTMLInputElement} */ (document.querySelector('tbody[data-library-key="tv"] [data-library-paths-select]'));

        checkInput(tvBox);
        expect([box('/media/tv/a').checked, box('/media/tv/b').checked, box('/media/films').checked]).toEqual([true, true, false]);
        expect(document.querySelector('[data-paths-select-count]').textContent).toBe('2 paths selected');

        checkInput(box('/media/tv/b'), false);
        expect([tvBox.checked, tvBox.indeterminate]).toEqual([false, true]);
        expect(document.querySelector('[data-paths-select-count]').textContent).toBe('1 path selected');

        const all = /** @type {HTMLInputElement} */ (document.querySelector('[data-paths-select-all]'));
        expect(all.indeterminate).toBe(true);
        checkInput(all);
        expect([box('/media/tv/a').checked, box('/media/tv/b').checked, box('/media/films').checked]).toEqual([true, true, true]);
        expect([tvBox.checked, tvBox.indeterminate]).toEqual([true, false]);

        /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-clear]')).click();
        expect([box('/media/tv/a').checked, all.checked, all.indeterminate, bar().hidden]).toEqual([false, false, false, true]);
    });

    it('opens the dialog for the selected paths with what they share and what differs by path', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/tv/b');

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect(document.getElementById('path-modal-title').textContent).toBe('Edit 2 Library Paths');
        expect(document.getElementById('one-only-row').hidden).toBe(true);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-one-only-input')).disabled).toBe(true);
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-path-several-only]')).hidden).toBe(false);
        expect([...document.querySelectorAll('#path-several-list li')].map((item) => item.textContent)).toEqual(['/media/tv/a', '/media/tv/b']);

        const targets = /** @type {HTMLInputElement} */ (document.getElementById('path-targets'));
        expect(targets.disabled).toBe(false);
        expect(JSON.parse(targets.value)).toEqual([{library: 'tv', path: '/media/tv/a'}, {library: 'tv', path: '/media/tv/b'}]);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-bulk-changed')).disabled).toBe(false);
        expect(changed()).toEqual([]);

        // A value both paths share is the field's value, and one that differs is left empty.
        expect([value('provider_language'), value('metadata_source'), value('read_nfo')]).toEqual(['ja-JP', '', '']);

        // Monitoring differs, so the box shows neither state and the line says so.
        const inotify = /** @type {HTMLInputElement} */ (document.getElementById('path-inotify-enabled'));
        expect(inotify.indeterminate).toBe(true);
        const line = document.getElementById('path-inotify-differs');
        expect([line.hidden, line.textContent]).toEqual([false, 'Differs by path: 1 of the 2 selected paths is monitored. Checking or clearing the box sets every selected path the same.']);

        // Access is the same, so it shows the shared value and no line.
        expect(comboMock.getCombobox('path-access-combo').setOptions).toHaveBeenLastCalledWith([
            {value: '0', label: 'Read and Write'},
            {value: '1', label: 'Read Only'},
        ], '0');
        expect(document.getElementById('path-access-differs').hidden).toBe(true);

        // Save and Scan is for one path.
        expect(document.getElementById('save-scan-path-btn').hidden).toBe(true);
    });

    it('posts only the fields the person changed, and taking back Differs by path drops the field again', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/b', '/media/films');

        // Access differs, so the picker offers Differs by path and opens on it.
        const access = comboMock.getCombobox('path-access-combo');
        expect(access.setOptions).toHaveBeenLastCalledWith([
            {value: 'differs-by-path', label: 'Differs by Path'},
            {value: '0', label: 'Read and Write'},
            {value: '1', label: 'Read Only'},
        ], 'differs-by-path');
        expect(document.getElementById('path-access-differs').textContent).toBe('Differs by path: 1 of the 2 selected paths is read only. Choosing an access sets every selected path the same.');

        const accessInput = document.createElement('input');
        accessInput.name = 'read_only';
        accessInput.value = '1';
        document.getElementById('path-access-combo').appendChild(accessInput);
        accessInput.dispatchEvent(new Event('change', {bubbles: true}));
        checkInput(/** @type {HTMLInputElement} */ (document.getElementById('path-inotify-enabled')));
        expect(changed()).toEqual(['inotify_enabled', 'read_only']);

        document.getElementById('path-metadata-fields').innerHTML = `<div id="path-metadata-form">
            <div data-path-metadata="metadata_source"><input type="hidden" name="choice_first_source" value="sonarr"></div></div>`;
        const source = /** @type {HTMLInputElement} */ (document.querySelector('#path-metadata-form input'));
        source.dispatchEvent(new Event('change', {bubbles: true}));
        expect(changed()).toEqual(['inotify_enabled', 'metadata_source', 'read_only']);
        expect(value('metadata_source')).toBe('sonarr');

        source.value = 'differs-by-path';
        source.dispatchEvent(new Event('change', {bubbles: true}));
        expect(changed()).toEqual(['inotify_enabled', 'read_only']);
        expect(value('metadata_source')).toBe('');

        accessInput.value = 'differs-by-path';
        accessInput.dispatchEvent(new Event('change', {bubbles: true}));
        expect(changed()).toEqual(['inotify_enabled']);
    });

    it('opens the own dialog of a path that is selected alone, with every setting', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/films');
        expect(document.getElementById('path-modal-title').textContent).toBe('Edit Library Path');
        expect(document.getElementById('one-only-row').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-targets')).disabled).toBe(true);
    });

    it('heads the metadata fields with the count of selected paths instead of an empty path', async () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/tv/b');
        /** @type {HTMLElement} */ (document.getElementById('path-metadata-edit')).click();

        const label = document.getElementById('path-metadata-path-label');
        const code = document.getElementById('path-metadata-path');
        const several = document.getElementById('path-metadata-paths');
        expect([label.textContent, code.hidden, several.hidden, several.textContent]).toEqual(['Paths: ', true, false, '2 selected paths']);

        await getPathOnChange()('metadata-settings');
        expect([label.textContent, code.hidden, several.hidden, code.textContent]).toEqual(['Path: ', false, true, '/media/Movies']);
    });

    it('names the metadata panel in the title of the dialog for several paths, and Back puts the dialog title back', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/tv/b');
        const title = () => document.getElementById('path-modal-title').textContent;
        expect(title()).toBe('Edit 2 Library Paths');

        /** @type {HTMLElement} */ (document.getElementById('path-metadata-edit')).click();
        expect(title()).toBe('Metadata Settings');
        /** @type {HTMLElement} */ (document.getElementById('path-modal-back')).click();
        expect(title()).toBe('Edit 2 Library Paths');
    });

    it('asks for the summary of the newly selected paths, not of the ones edited before', () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/tv/b');
        /** @type {HTMLElement} */ (document.getElementById('path-metadata-edit')).click();
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-toggle]')).click();

        const asked = [];
        window.htmx.trigger.mockImplementation((element, event) => {
            if (event === 'path-metadata-summary') {
                asked.push(/** @type {HTMLInputElement} */ (document.getElementById('path-targets')).value);
            }
        });
        openSelected('/media/tv/a', '/media/films');
        window.htmx.trigger.mockReset();

        expect(asked.map((posted) => JSON.parse(posted).map((target) => target.path))).toEqual([['/media/tv/a', '/media/films']]);
    });

    it('gives one path its own dialog again after the several-path one', async () => {
        addSelectionMarkup();
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/tv/b');

        await getPathOnChange()('edit');
        expect(document.getElementById('path-modal-title').textContent).toBe('Edit Library Path');
        expect(document.getElementById('one-only-row').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-one-only-input')).disabled).toBe(false);
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-path-several-only]')).hidden).toBe(true);
        expect([/** @type {HTMLInputElement} */ (document.getElementById('path-targets')).disabled, /** @type {HTMLInputElement} */ (document.getElementById('path-bulk-changed')).disabled]).toEqual([true, true]);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('path-inotify-enabled')).indeterminate).toBe(false);
        expect(document.getElementById('path-inotify-differs').hidden).toBe(true);
        expect(document.getElementById('save-scan-path-btn').hidden).toBe(false);
        expect(comboMock.getCombobox('path-access-combo').setOptions).toHaveBeenLastCalledWith([
            {value: '0', label: 'Read and Write'},
            {value: '1', label: 'Read Only'},
        ], '0');
    });

    it('drops the selected paths that the library filter hides, so Edit never changes a path out of view', () => {
        addSelectionMarkup();
        const list = /** @type {HTMLElement} */ (document.getElementById('library-list'));
        const stack = document.createElement('div');
        stack.className = 'library-detail-stack library-detail-stack--all';
        stack.appendChild(card());
        list.append(stack);
        list.insertAdjacentHTML('afterbegin', `
            <input type="search" data-library-filter>
            <button class="settings-master-item" data-library-key="" data-library-name="">All Libraries</button>
            <button class="settings-master-item" data-library-key="tv" data-library-name="TV">TV</button>
            <button class="settings-master-item" data-library-key="films" data-library-name="Films">Films</button>`);
        mod.initLibrariesPage();
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-select-toggle]')).click();
        checkInput(box('/media/films'));
        checkInput(box('/media/tv/a'));

        const filter = /** @type {HTMLInputElement} */ (list.querySelector('[data-library-filter]'));
        filter.value = 'TV';
        filter.dispatchEvent(new Event('input', {bubbles: true}));

        expect([box('/media/films').checked, box('/media/tv/a').checked]).toEqual([false, true]);
        expect(document.querySelector('[data-paths-select-count]').textContent).toBe('1 path selected');
        const all = /** @type {HTMLInputElement} */ (document.querySelector('[data-paths-select-all]'));
        expect([all.checked, all.indeterminate]).toEqual([false, true]);

        filter.value = '';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        checkInput(box('/media/tv/b'));
        /** @type {HTMLElement} */ (document.querySelector('[data-paths-edit]')).click();
        expect(JSON.parse(/** @type {HTMLInputElement} */ (document.getElementById('path-targets')).value))
            .toEqual([{library: 'tv', path: '/media/tv/a'}, {library: 'tv', path: '/media/tv/b'}]);
    });

    it('keeps the warning that this server cannot watch folders in the dialog for several paths', () => {
        addSelectionMarkup();
        document.getElementById('path-inotify-detail').insertAdjacentHTML('afterbegin', '<div data-host-cannot-watch></div>');
        document.getElementById('path-inotify-share-note').hidden = false;
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/films');

        expect(document.getElementById('path-inotify-detail').hidden).toBe(false);
        expect(document.getElementById('path-inotify-share-note').hidden).toBe(true);
    });

    it('hides the monitoring note in the dialog for several paths when this server can watch folders', () => {
        addSelectionMarkup();
        document.getElementById('path-inotify-detail').hidden = false;
        document.getElementById('path-inotify-share-note').hidden = false;
        mod.initLibrariesPage();
        openSelected('/media/tv/a', '/media/films');

        expect(document.getElementById('path-inotify-detail').hidden).toBe(true);
    });
});

describe('The path menu opens a section of the dialog', () => {
    it('opens Metadata Settings at the metadata fields', async () => {
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <form id="path-form"><span id="path-metadata-summary"></span><button type="button" id="path-metadata-edit">Edit Metadata</button></form>
            <section id="path-metadata-panel" hidden><code id="path-metadata-path"></code><div id="path-metadata-fields"></div></section>`);
        mod.initLibrariesPage();

        await getPathOnChange()('metadata-settings');

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect([document.getElementById('path-form').hidden, document.getElementById('path-metadata-panel').hidden]).toEqual([true, false]);
        expect(document.getElementById('path-metadata-path').textContent).toBe('/media/Movies');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('path-metadata-fields'), 'path-metadata-load');
    });

    it('opens Title Folder Exceptions at the folder list', async () => {
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <form id="path-form"><button type="button" id="path-title-exceptions-edit">Edit Exceptions</button></form>
            <section id="path-title-exceptions-panel" hidden><code id="path-title-exceptions-path"></code>
                <div id="path-title-exceptions-query"><input name="path"><input name="title_depth"><input name="title_folder_exceptions"><input name="view" value="changed"></div><div id="path-title-exceptions-search"><input name="q"></div><div id="path-title-exceptions-list"></div></section>`);
        mod.initLibrariesPage();

        await getPathOnChange()('title-folder-exceptions');

        expect(document.getElementById('path-modal').hidden).toBe(false);
        expect([document.getElementById('path-form').hidden, document.getElementById('path-title-exceptions-panel').hidden]).toEqual([true, false]);
        expect(document.getElementById('path-title-exceptions-path').textContent).toBe('/media/Movies');
    });

    it('names each panel in the title of the dialog, one name however it opens, and Back puts the dialog title back', async () => {
        document.querySelector('#path-modal .modal-body').insertAdjacentHTML('beforeend', `
            <form id="path-form"><button type="button" id="path-metadata-edit">Edit Metadata</button><button type="button" id="path-title-exceptions-edit">Edit Exceptions</button></form>
            <section id="path-metadata-panel" hidden><code id="path-metadata-path"></code><div id="path-metadata-fields"></div></section>
            <section id="path-title-exceptions-panel" hidden><code id="path-title-exceptions-path"></code>
                <div id="path-title-exceptions-query"><input name="path"><input name="title_depth"><input name="title_folder_exceptions"><input name="view" value="changed"></div><div id="path-title-exceptions-search"><input name="q"></div><div id="path-title-exceptions-list"></div></section>`);
        mod.initLibrariesPage();
        const title = () => document.getElementById('path-modal-title').textContent;
        const back = () => /** @type {HTMLElement} */ (document.getElementById('path-modal-back')).click();

        await getPathOnChange()('metadata-settings');
        expect(title()).toBe('Metadata Settings');
        back();
        expect(title()).toBe('Edit Library Path');

        /** @type {HTMLElement} */ (document.getElementById('path-metadata-edit')).click();
        expect(title()).toBe('Metadata Settings');
        back();
        /** @type {HTMLElement} */ (document.getElementById('path-title-exceptions-edit')).click();
        expect(title()).toBe('Title Folder Exceptions');
        back();
        expect(title()).toBe('Edit Library Path');

        // A dialog closed while a panel shows opens next time with its own title.
        await getPathOnChange()('title-folder-exceptions');
        expect(title()).toBe('Title Folder Exceptions');
        /** @type {HTMLElement} */ (document.getElementById('cancel-path-modal')).click();
        await getPathOnChange()('edit');
        expect(title()).toBe('Edit Library Path');
    });
});

describe('the list patched in place after a delete', () => {
    /**
     * The master and detail as master-detail.php renders it, with All Libraries open and the
     * checkbox column hidden, for two libraries of one path each, or without the first's path.
     *
     * @param {boolean} withMoviesPath
     */
    function listHtml(withMoviesPath) {
        const tab = (key, name) => `<button type="button" id="library-tab-${key}" class="settings-master-item" role="tab" aria-selected="false" data-library-key="${key}" data-library-name="${name}">${name}</button>`;
        const row = (key, id, path) => `<tr id="library-path-${id}" class="library-path-row" data-path-library-key="${key}" data-path-path="${path}" data-path-index="0" data-path-library-index="0">`
            + `<td class="library-col-select" hidden><input type="checkbox" data-path-select aria-label="Select ${path}"></td>`
            + `<td>${path}</td><td><div id="path-dropdown-${id}" class="path-actions-combo" data-script-filled data-path-id="${id}" data-path-lib-id="${id}" data-path-combo='{"options":[{"value":"delete","label":"Delete Path"}]}'></div></td></tr>`;
        const group = (key, name, rows) => `<tbody id="library-paths-${key}" data-library-key="${key}" data-library-name="${name}">${rows}</tbody>`;
        return `<div class="settings-master-detail"><div class="settings-master" role="tablist">`
            + `<input type="search" data-library-filter aria-label="Filter libraries">`
            + `<button type="button" id="library-tab-all" class="settings-master-item is-active" role="tab" aria-selected="true" data-library-key="" data-library-name="">All Libraries</button>`
            + tab('movies', 'Movies') + tab('shows', 'Shows') + `</div>`
            + `<div class="library-detail-stack library-detail-stack--all">`
            + `<article id="library-detail-movies" class="library-detail library-detail-single" data-library-key="movies" data-library-name="Movies"><span class="library-detail-name" data-lib-id="movies" data-lib-name="Movies">Movies</span></article>`
            + `<article id="library-detail-shows" class="library-detail library-detail-single" data-library-key="shows" data-library-name="Shows"><span class="library-detail-name" data-lib-id="shows" data-lib-name="Shows">Shows</span></article>`
            + `<div class="card library-paths"><button type="button" data-paths-select-toggle aria-pressed="false">Select Multiple</button><table class="data-table">`
            + group('movies', 'Movies', withMoviesPath ? row('movies', 10, '/media/Movies') : '')
            + group('shows', 'Shows', row('shows', 20, '/media/Shows'))
            + `</table></div></div></div>`;
    }

    it('keeps the open library, the filter, Select Multiple, the checked path, and the focus', async () => {
        const list = /** @type {HTMLElement} */ (document.getElementById('library-list'));
        list.setAttribute('data-live-morph', '');
        list.innerHTML = listHtml(true);
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, text: () => Promise.resolve(listHtml(false))}));
        mod.initLibrariesPage();

        const shows = /** @type {HTMLElement} */ (document.getElementById('library-tab-shows'));
        shows.click();
        const filter = /** @type {HTMLInputElement} */ (list.querySelector('[data-library-filter]'));
        filter.value = 'o';
        /** @type {HTMLElement} */ (list.querySelector('[data-paths-select-toggle]')).click();
        const box = /** @type {HTMLInputElement} */ (document.querySelector('#library-path-20 [data-path-select]'));
        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        shows.focus();

        const moviesCombo = createCombo().mock.calls.find((call) => call[0].container.id === 'path-dropdown-10');
        await moviesCombo[0].onChange('delete');
        await flush();

        expect(document.getElementById('library-path-10')).toBeNull();
        expect(document.getElementById('library-tab-shows')).toBe(shows);
        expect(shows.classList.contains('is-active')).toBe(true);
        expect(shows.getAttribute('aria-selected')).toBe('true');
        expect(document.getElementById('library-detail-shows')?.hidden).toBe(false);
        expect(document.getElementById('library-detail-movies')?.hidden).toBe(true);
        expect(document.activeElement).toBe(shows);
        expect(list.querySelector('[data-library-filter]')).toBe(filter);
        expect(filter.value).toBe('o');
        expect(document.querySelector('#library-path-20 [data-path-select]')).toBe(box);
        expect(box.checked).toBe(true);
        expect(/** @type {HTMLElement} */ (box.closest('td')).hidden).toBe(false);
    });
});
