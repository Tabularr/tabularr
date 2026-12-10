/**
 * Tests for the compact connection editor: generated IDs and API-key reveal.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {loadOnce} from './support/load-once.js';

import {installTaskKeys, TASK_KEYS} from './support/task-keys-fixture.js';

const combo = {
    setValue: vi.fn(),
    getValue: vi.fn(() => 'sonarr'),
    setOptions: vi.fn(),
};

const scanCombo = {
    getValue: vi.fn(() => document.querySelector('#connection-scan-requests input')?.value || 'off'),
    setValue: vi.fn(value => { const field = document.querySelector('#connection-scan-requests input'); if (field) field.value = value; }),
    setDisabled: vi.fn(disabled => { const field = document.querySelector('#connection-scan-requests input'); if (field) field.disabled = disabled; }),
};
const detailsCombo = {
    getValue: vi.fn(() => document.querySelector('#connection-details-kept input')?.value || 'standard'),
    setValue: vi.fn(value => { const field = document.querySelector('#connection-details-kept input'); if (field) field.value = value; }),
    setDisabled: vi.fn(disabled => { const field = document.querySelector('#connection-details-kept input'); if (field) field.disabled = disabled; }),
};
const createComboBox = vi.fn(() => combo);

// A mapping row's local half is the real combobox, so its list and its posted value are tested.
vi.mock('app/combobox', async () => {
    const actual = await vi.importActual('app/combobox');
    return {
        createComboBox: (config) => (config?.name === 'local[]' ? actual.createComboBox(config) : createComboBox(config)),
        getCombobox: vi.fn(id => ({'connection-scan-requests': scanCombo, 'connection-details-kept': detailsCombo})[id] || combo),
        getComboboxFromElement: actual.getComboboxFromElement,
    };
});

// Mimics confirm.js's real task handling just enough for the delete flow: run
// submit(requestId, state) and resolve `confirmed` from its result, instead of
// an always-true default. A dialog that always confirms would hide the case this
// flow exists for. The server refusing the delete. Real confirm.js behavior
// (busy state, error slot, focus) is covered by tests/js/confirm.test.js.
vi.mock('app/confirm', () => ({
    confirmDialog: vi.fn(() => Promise.resolve(true)),
    confirmAsk: vi.fn((opts) => {
        const state = {checkboxChecked: false, inputValue: ''};
        if (opts && opts.task) {
            return Promise.resolve(opts.task.submit('test-request-id', state)).then((result) => ({
                confirmed: !result || result.ok !== false,
                ...state,
            }));
        }
        return Promise.resolve({confirmed: true, ...state});
    }),
}));

/**
 * The actions this module registers, by name. The test runs one directly, because the
 * delegated listener lives in main.js and would pile up across the module resets.
 *
 * @type {Map<string, (element: HTMLElement, event: Event) => void>}
 */
const registeredActions = new Map();

vi.mock('app/actions', () => ({
    registerActions: vi.fn((map) => {
        Object.entries(map).forEach(([name, handler]) => registeredActions.set(name, handler));
    }),
}));

const closeModalMock = vi.fn((modal) => {
    if (modal instanceof HTMLElement) {
        modal.hidden = true;
    }
});

vi.mock('app/settings-editor-core', async (importOriginal) => ({
    // The real folder answer, because tests read the card text it writes.
    showFolderState: (/** @type {typeof import('app/settings-editor-core')} */ (await importOriginal())).showFolderState,
    closeModal: closeModalMock,
    // The shared settle, reduced to what this module relies on: a successful save is
    // reported, and closes the dialog unless the caller keeps it open.
    settleModalFormRequest: vi.fn((event, formId, modalId, messageId, keepOpen = false) => {
        const saved = event.detail?.successful === true;
        if (saved && !keepOpen) {
            closeModalMock(document.getElementById(modalId));
        }
        return saved;
    }),
    openModal: vi.fn((modal) => {
        modal.style.removeProperty('display');
        modal.hidden = false;
    }),
    wireModalBackdropClose: vi.fn(),
    // Real behavior (not a stub): tests assert on the status line's DOM state
    // that settings-connections now delegates to the shared helper.
    setModalMessageEl: vi.fn((el, message, state) => {
        if (!(el instanceof HTMLElement)) {
            return;
        }
        el.textContent = message;
        el.className = state === 'success' ? 'inline-status inline-status--success' : (state === 'pending' ? 'inline-status' : 'inline-status inline-status--error');
    }),
}));

/**
 * The kind picker as `partials/kind-picker.php` renders it for the connection dialog: one
 * card per kind, then each kind's services as tiles. Plex has a logo and Unmanic has
 * initials, as their markup does.
 */
const KINDS = {
    mediamanager: {title: 'Add Media Manager', label: 'Media manager', services: {sonarr: 'Sonarr', radarr: 'Radarr', lidarr: 'Lidarr'}},
    mediaserver: {title: 'Add Media Server', label: 'Media server', services: {plex: 'Plex', jellyfin: 'Jellyfin', emby: 'Emby'}},
    processing: {title: 'Add Encoder', label: 'Encoder', services: {tdarr: 'Tdarr', unmanic: 'Unmanic', fileflows: 'FileFlows'}},
    metadataprovider: {title: 'Add Metadata Provider', label: 'Metadata provider', services: {themoviedb: 'TMDB'}},
};

function kindPickerHtml() {
    const cards = Object.keys(KINDS).map(kind => `<button type="button" class="kind-card" data-kind="${kind}">${kind}</button>`).join('');
    const pages = Object.entries(KINDS).map(([kind, spec]) => `
        <div class="kind-picker__page" data-kind-picker-page="${kind}" data-kind-title="${spec.title}" data-kind-label="${spec.label}" hidden>
            ${Object.entries(spec.services).map(([value, label]) => `
                <button type="button" class="service-tile" data-service="${value}" data-service-label="${label}">
                    ${value === 'unmanic' ? '<span class="kind-picker-logo kind-picker-logo--initials">Un</span>' : `<span class="logo kind-picker-logo" data-logo="${value}" aria-hidden="true"></span>`}
                    ${label}
                </button>`).join('')}
        </div>`).join('');
    return `<div class="kind-picker" id="connection-kind-picker" data-kind-picker hidden>
        <div class="kind-picker__page" data-kind-picker-page="">${cards}</div>${pages}
    </div>`;
}

/** @param {string} type the connection type whose kind holds it */
function kindOf(type) {
    return Object.keys(KINDS).find(kind => type in KINDS[kind].services);
}

/**
 * Chooses a service the way clicks do: Back to the kinds while Back shows, then the kind's
 * card, then the service's tile.
 *
 * @param {string} type
 */
function chooseType(type) {
    const back = document.getElementById('connection-back');
    for (let i = 0; i < 2 && !back.hidden; i++) {
        back.click();
    }
    document.querySelector(`.kind-card[data-kind="${kindOf(type)}"]`).click();
    document.querySelector(`.service-tile[data-service="${type}"]`).click();
}

/** @type {typeof import('app/settings-connections')} */
let mod;
/** @type {typeof import('app/confirm')} */
let confirmMock;

/**
 * What `/settings/connections/path-mappings` reports as already stored, and what
 * `/settings/connections/path-mappings/folders` reports as discoverable. Both are
 * per-test: reassign before `initConnectionsPage()` runs to set up a scenario.
 */
/** @type {Array<{remote: string, local: string}>} */
let pathMappingsFixture;
/** @type {*} */
let foldersFixture;

/** What the server answers when the Delete Connection dialog asks what a delete takes. */
function deletionAnswer() {
    return Promise.resolve(new Response(JSON.stringify({
        ok: true,
        service: 'Sonarr',
        deleted: ['Its address, port, API key, and web URL', 'The details Sonarr supplied for 1,234 series'],
        stays_after_deletion: 'Sonarr itself is not changed. Your files stay.',
        cleared: ['The details Sonarr supplied for 1,234 series'],
        stays_after_clear: 'The connection stays.',
        details: '1,234 series',
    }), {status: 200, headers: {'Content-Type': 'application/json'}}));
}

/** The window listeners of the module under test, which each reset of the modules would leave behind. */
const windowListeners = [];

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(async () => {
    await import('app/confirm');
    await import('app/settings-connections');
});

beforeEach(async () => {
    const addListener = window.addEventListener.bind(window);
    vi.spyOn(window, 'addEventListener').mockImplementation((type, listener, options) => {
        windowListeners.push([type, listener]);
        addListener(type, listener, options);
    });
    pathMappingsFixture = [];
    foldersFixture = {ok: true, remote_folders: [], local_paths: []};
    vi.stubGlobal('fetch', vi.fn((url) => {
        if (String(url).startsWith('/settings/connections/data?')) {
            return deletionAnswer();
        }
        if (url === '/settings/connections/delete') {
            // The delete endpoint answers 200 + the re-rendered #connection-list
            // partial as text (or 4xx + a JSON error body).
            return Promise.resolve({
                ok: true,
                text: () => Promise.resolve(
                    '<article class="connection-row" data-connection-id="radarr_main">'
                    + '<div id="connection-actions-0" class="connection-actions-combo" data-connection-actions=\'{"options":[{"value":"edit","label":"Edit Connection"}]}\'></div>'
                    + '</article>',
                ),
            });
        }
        if (url === '/settings/connections/reveal-key') {
            return Promise.resolve({
                ok: true,
                json: () => Promise.resolve({ok: true, id: 'sonarr_main', api_key: 'stored-key'}),
            });
        }
        if (url === '/settings/connections/path-mappings') {
            return Promise.resolve({
                ok: true,
                // `key`, exactly as ConnectionPathMappingController::data() spells it. The
                // module maps on `connection.key`, so a fixture inventing another name
                // stores every connection under "" and each lookup silently misses.
                // which renders as "Path Mappings: None", the same thing a healthy empty
                // connection renders. Every test downstream then passes without ever
                // reaching the code it names.
                json: () => Promise.resolve({
                    ok: true,
                    connections: [{
                        key: 'sonarr_main',
                        name: 'Sonarr Main',
                        type: 'sonarr',
                        mappings: pathMappingsFixture,
                    }],
                }),
            });
        }
        if (String(url).startsWith('/settings/connections/path-mappings/folders')) {
            return Promise.resolve({ok: true, json: () => Promise.resolve(foldersFixture)});
        }
        return Promise.resolve({ok: true, json: () => Promise.resolve({ok: true})});
    }));

    document.body.innerHTML = `
        <meta name="csrf-token" content="token">
        <button id="add-connection-btn" type="button"></button>
        <div id="connection-list">
            <article class="connection-row" data-connection-id="sonarr_main">
                <span class="connection-row-name" data-conn-id="sonarr_main" data-conn-name="Sonarr Main" data-conn-type="sonarr">Sonarr Main</span>
                <button type="button" data-manage-path-mappings><span data-path-mapping-summary>Path mappings: Loading...</span></button>
                <a class="connection-rank" href="/settings/metadata?setting=metadata.source_precedence#metadata-priority" data-tooltip="Sonarr is #1 in Metadata Priority on Settings → Metadata, where you change the order.">#1</a>
                <div id="connection-actions-0" class="connection-actions-combo" data-connection-actions='{"icon":"fa-solid fa-ellipsis-vertical","options":[{"value":"edit","label":"Edit Connection"},{"value":"path-mappings","label":"Manage path mappings","separator":true},{"value":"delete","label":"Delete Connection","optClass":"menu-item--danger"}]}'></div>
            </article>
            ${scanExampleHtml({
                off: {no: 'Off: the folders bound to it.', some: 'Off: some of the folders bound to it.'},
                app: {no: 'App: the folders bound to it.', some: 'App: some of the folders bound to it.'},
            })}
        </div>
        <div id="connection-modal">
            <div id="connection-modal-mark"><span class="modal-title-icon"><i class="fa-solid fa-plug"></i></span></div>
            <h2 id="connection-modal-title"></h2>
            <p id="connection-modal-subtitle" hidden></p>
            <button id="close-connection-modal" type="button"></button>
            ${kindPickerHtml()}
            <form id="connection-form" data-hx-after-request="connections.settle-form"
                  data-form-id="connection-form" data-modal-id="connection-modal"
                  data-message-id="connection-modal-message">
                <input id="connection-edit-index">
                <input id="connection-id">
                <input type="hidden" id="connection-missing-key" name="_missing_key" value="">
                <input type="hidden" id="connection-type" name="type" value="">
                <input id="connection-name">
                <div id="connection-name-error"></div>
                <p id="connection-name-help">
                    <span data-connection-name-help="new">A second <span data-connection-type-label></span> needs a name, such as <span data-connection-type-label></span> 4K.</span>
                    <span data-connection-name-help="edit" hidden>Renaming keeps the ID.</span>
                </p>
                <div data-network-field><input id="connection-address" required></div>
                <div data-network-field><input id="connection-port" required></div>
                <div id="connection-base-url-row" data-network-field data-base-path-field><input id="connection-base-url"><code data-connection-base-path-example></code></div>
                <div data-network-field><input id="connection-web-url"></div>
                <div id="connection-web-url-status"></div>
                <div id="connection-api-key-row">
                <input id="connection-api-key" type="password">
                <button id="connection-api-key-reveal" type="button" aria-pressed="false">
                    <i class="fa-solid fa-eye"></i>
                </button>
                <input id="connection-api-key-cleared" type="hidden" name="api_key_cleared" value="0">
                <p id="connection-api-key-hint" hidden>
                    <span id="connection-api-key-hint-text"></span>
                    <button id="connection-api-key-clear" type="button"></button>
                </p>
                <p data-api-key-help="build-key" hidden>build key help</p>
                <p data-api-key-help="own-key" hidden>own key help</p>
                </div>
                <label data-network-field><input type="hidden" name="ssl" value="0"><input id="connection-ssl" type="checkbox"></label>
                <input id="connection-enabled" type="checkbox">
                <div id="connection-changes-row" hidden>
                    <label data-connection-change="watch_history" hidden>
                        <input type="hidden" name="allow_watch_history" value="0" disabled>
                        <input type="checkbox" name="allow_watch_history" value="1" disabled>
                    </label>
                </div>
                <div id="connection-scan-requests-row" hidden>
                    <div id="connection-scan-requests"><input type="hidden" name="scan_requests" value="off" disabled></div>
                    <p data-scan-requests-help="media_server">server help</p>
                    <p data-scan-requests-help="media_manager" hidden>manager help</p>
                    <span id="connection-folder-watch-warning" hidden></span>
                </div>
                <div id="connection-details-kept-row" data-details-types="themoviedb thetvdb" hidden>
                    <div id="connection-details-kept"><input type="hidden" name="details_kept" value="standard" disabled></div>
                    <p data-details-help="thetvdb" hidden>TheTVDB help</p>
                    <p data-details-help="themoviedb" hidden>TMDB help</p>
                </div>
            </form>
            <div id="connection-library-paths-step" hidden>
                <p>Folders<span data-library-paths-scans hidden>, and scans</span>.</p>
                <div id="connection-library-paths"></div>
                <p id="connection-library-paths-status" hidden></p>
            </div>
            <button id="connection-back" type="button" hidden>Back</button>
            <div id="connection-modal-message"></div>
            <button id="connection-cancel" type="button" hidden>Cancel</button>
            <button id="test-connection-btn" type="button"></button>
            <button id="save-connection-btn" type="submit" form="connection-form"></button>
            <button id="connection-library-paths-skip" type="button" hidden>Skip</button>
            <button id="connection-library-paths-add" type="button" hidden>Add</button>
        </div>
        <div id="connection-path-mapping-modal">
            <h2 id="connection-path-mapping-title"></h2>
            <button id="close-connection-path-mapping-modal" type="button"></button>
            <form id="connection-path-mapping-form">
                <input name="_csrf" value="token">
                <input id="path-mapping-connection-key" name="connection_key">
                <strong data-path-mapping-service>the other service</strong>
                <div id="path-mapping-discovery-note" hidden></div>
                <div id="path-mapping-suggestion" hidden><span id="path-mapping-suggestion-text"></span></div>
                <span data-path-mapping-remote-heading>Path the other service reports</span>
                <div id="connection-path-mapping-rows"></div>
                <button id="add-connection-path-mapping" type="button"></button>
                <button id="detect-connection-path-mappings" type="button"></button>
                <div id="path-mapping-deferred" hidden></div>
                <div id="path-mapping-report" hidden></div>
                <div id="connection-path-mapping-message"></div>
                <button id="test-connection-path-mappings" type="button"></button>
                <button id="save-connection-path-mapping" type="submit"></button>
            </form>
        </div>`;

    // The page hands each type's facts over in a JSON block after the dialog.
    setDialogData({
        defaultPorts: {sonarr: 8989, radarr: 7878, plex: 32400, tdarr: 8265},
        scanRequestDefaults: {sonarr: 'all', radarr: 'all', lidarr: 'all', plex: 'off', jellyfin: 'off', emby: 'off'},
        changes: {plex: ['watch_history'], jellyfin: ['watch_history'], emby: ['watch_history']},
        mediaServerTypes: ['plex', 'jellyfin', 'emby'],
        basePathExamples: {
            sonarr: 'http://host:8989/sonarr', radarr: 'http://host:7878/radarr', jellyfin: 'http://host:8096/jellyfin', tdarr: 'http://host:8265/tdarr',
        },
        keylessTypes: ['unmanic'],
        fixedUrlTypes: {themoviedb: {label: 'TMDB', needs_own_key: false}},
    });
    vi.resetModules();
    confirmMock = await import('app/confirm');
    mod = await import('app/settings-connections');
    mod.initConnectionsPage();
});

/**
 * The block of folder watching warnings that the list of connections carries, as
 * `partials/settings/connections/scan-example.php` draws it.
 *
 * @param {Record<string, Record<string, string>>} warnings
 * @returns {string}
 */
function scanExampleHtml(warnings) {
    return `<script type="application/json" data-connection-scan-example>${JSON.stringify({warnings})}</script>`;
}

/**
 * The `onChange` the page wired onto the card's action menu. The only way in to
 * the menu-driven actions, since the combobox itself is mocked away.
 *
 * @returns {(value: string) => void}
 */
function actionMenuOnChange() {
    const call = createComboBox.mock.calls.find(
        ([cfg]) => cfg.container?.classList?.contains('connection-actions-combo'),
    );
    return call[0].onChange;
}

afterEach(() => {
    window.addEventListener.mockRestore();
    windowListeners.splice(0).forEach(([type, listener]) => window.removeEventListener(type, listener));
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    registeredActions.clear();
});

/**
 * Writes the dialog's JSON block into <head>, where a test's body rewrite leaves it alone.
 *
 * @param {*} data
 */
function setDialogData(data) {
    document.getElementById('connection-dialog-data')?.remove();
    const block = document.createElement('script');
    block.type = 'application/json';
    block.id = 'connection-dialog-data';
    block.textContent = JSON.stringify(data);
    document.head.appendChild(block);
}

/** @returns {*} the block as the last setDialogData wrote it */
function dialogDataNow() {
    return JSON.parse(document.getElementById('connection-dialog-data')?.textContent || '{}');
}

describe('deleteConnectionMessage()', () => {
    it('keeps a right-to-left name whole inside the question', () => {
        expect(mod.deleteConnectionMessage('סרטים בעברית 4K')).toBe('Delete the connection "⁨סרטים בעברית 4K⁩"?');
    });

    it('asks about this connection when it has no name', () => {
        expect(mod.deleteConnectionMessage('')).toBe('Delete this connection?');
    });
});

describe('connectionIdFromName()', () => {
    it('creates a lowercase underscored ID', () => {
        expect(mod.connectionIdFromName('  Sonarr Main 4K  ')).toBe('sonarr_main_4k');
    });

    it('collapses punctuation and whitespace', () => {
        expect(mod.connectionIdFromName('Plex / Living Room')).toBe('plex_living_room');
    });
});

it('keeps the hidden connection ID in sync with a new display name', () => {
    document.getElementById('add-connection-btn').click();

    const name = /** @type {HTMLInputElement} */ (document.getElementById('connection-name'));
    const id = /** @type {HTMLInputElement} */ (document.getElementById('connection-id'));
    name.value = 'Radarr Main';
    name.dispatchEvent(new Event('input', {bubbles: true}));
    expect(id.value).toBe('radarr_main');

    name.value = 'Radarr Movies';
    name.dispatchEvent(new Event('input', {bubbles: true}));
    expect(id.value).toBe('radarr_movies');
});

it('reveals and hides the API key with accessible button state', () => {
    document.getElementById('add-connection-btn').click();

    const input = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));
    const button = /** @type {HTMLButtonElement} */ (document.getElementById('connection-api-key-reveal'));
    button.click();
    expect(input.type).toBe('text');
    expect(button.getAttribute('aria-pressed')).toBe('true');
    expect(button.getAttribute('aria-label')).toBe('Hide API key');

    button.click();
    expect(input.type).toBe('password');
    expect(button.getAttribute('aria-pressed')).toBe('false');
    expect(button.getAttribute('aria-label')).toBe('Show API key');
});

/**
 * The card carries only whether a key exists, so the dialog has nothing to prefill. An
 * explicit click asks for one key. The page never renders the whole set.
 */
describe('the stored API key field', () => {
    /** @returns {HTMLElement} */
    function card() {
        const name = /** @type {HTMLElement} */ (document.querySelector('.connection-row-name'));
        name.dataset.connHasApiKey = '1';
        name.dataset.connAddress = 'host';
        name.dataset.connPort = '8989';
        name.dataset.connSsl = '0';
        name.dataset.connBaseUrl = '';
        return name;
    }

    it('opens blank and says a key is stored', () => {
        card().click();

        expect(/** @type {HTMLInputElement} */ (document.getElementById('connection-api-key')).value).toBe('');
        expect(document.getElementById('connection-api-key-hint').hidden).toBe(false);
        expect(document.getElementById('connection-api-key-hint-text').textContent)
            .toBe('A key is saved. Leave this blank to keep it.');
    });

    it('loads one stored key when Show is clicked and hides it again', async () => {
        card().click();

        const input = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));
        const button = /** @type {HTMLButtonElement} */ (document.getElementById('connection-api-key-reveal'));
        button.click();

        await vi.waitFor(() => expect(input.value).toBe('stored-key'));
        expect(input.type).toBe('text');
        expect(fetch).toHaveBeenCalledWith(
            '/settings/connections/reveal-key',
            expect.objectContaining({method: 'POST', body: JSON.stringify({id: 'sonarr_main'})}),
        );

        button.click();
        expect(input.type).toBe('password');
        expect(button.getAttribute('aria-label')).toBe('Show API key');
    });

    it('shows a saved key as dots and Saved, and an empty field once the key cannot be kept', () => {
        card().click();

        const input = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));
        expect(input.value).toBe('');
        expect(input.placeholder).toBe('••••••••  Saved');

        document.getElementById('connection-api-key-clear').click();
        expect(input.placeholder).toBe('');
    });

    it('says nothing when the connection has no stored key', () => {
        const name = card();
        name.dataset.connHasApiKey = '0';
        name.click();

        expect(document.getElementById('connection-api-key-hint').hidden).toBe(true);
    });

    it('says a typed key replaces the saved one', () => {
        card().click();

        const input = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));
        input.value = 'typed';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(document.getElementById('connection-api-key-hint-text').textContent)
            .toBe('The key you type replaces the saved one.');
    });

    it('raises the remove flag when Remove is pressed, and lowers it again on typing', () => {
        card().click();

        const cleared = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key-cleared'));
        document.getElementById('connection-api-key-clear').click();
        expect(cleared.value).toBe('1');
        expect(document.getElementById('connection-api-key-hint-text').textContent)
            .toBe('The saved key is removed when you save.');

        const input = /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));
        input.value = 'typed';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(cleared.value).toBe('0');
    });

    /**
     * The server releases a stored key only to a request still pointed at the address it
     * was stored for, so the dialog has to stop promising the key will be kept.
     */
    it('asks for the key again once the address is changed', () => {
        card().click();

        const address = /** @type {HTMLInputElement} */ (document.getElementById('connection-address'));
        address.value = 'somewhere-else';
        address.dispatchEvent(new Event('input', {bubbles: true}));

        expect(document.getElementById('connection-api-key-hint-text').textContent)
            .toBe('This now points at a different address, so enter the key for it.');
        expect(document.getElementById('connection-api-key-clear').hidden).toBe(true);
    });
});

it('posts the edited connection\'s own type', () => {
    const name = /** @type {HTMLElement} */ (document.querySelector('.connection-row-name'));
    name.dataset.connType = 'plex';
    name.click();

    expect(document.getElementById('connection-type').value).toBe('plex');
});

describe('a password manager and the API key field', () => {
    const key = () => /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key'));

    // Chromium, Edge, and Firefox fill no read-only field, and a browser that ignores
    // autocomplete="new-password" filled a saved password into a new connection's key.
    it('keeps the key read-only and empty on every opening until a person focuses it', () => {
        key().value = 'filled-by-a-browser';
        document.getElementById('add-connection-btn').click();

        expect([key().value, key().readOnly]).toEqual(['', true]);

        key().dispatchEvent(new FocusEvent('focusin', {bubbles: true}));
        expect(key().readOnly).toBe(false);

        document.getElementById('add-connection-btn').click();
        expect(key().readOnly).toBe(true);
    });
});

describe('Add Again on a connection config.json lost', () => {
    /** @param {string} rowKey */
    function addAgain(rowKey) {
        const row = document.querySelector('.connection-row');
        row.dataset.connectionId = rowKey;
        const name = row.querySelector('.connection-row-name');
        name.outerHTML = '<span data-missing-name data-conn-id="sonarr_main" data-conn-name="Series" data-conn-type="sonarr" data-conn-enabled="0" '
            + 'data-conn-address="10.0.0.7" data-conn-port="8990" data-conn-ssl="1" data-conn-base-url="/sonarr" data-conn-web-url="https://sonarr.test">Series</span>';
        actionMenuOnChange()('add-again');
    }
    const value = (id) => document.getElementById(id).value;

    it('opens the form of its service with what the app knows, and no key', () => {
        addAgain('sonarr_main');

        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Sonarr');
        expect(value('connection-edit-index')).toBe('');
        expect(value('connection-missing-key')).toBe('sonarr_main');
        expect(['connection-id', 'connection-type', 'connection-name', 'connection-address', 'connection-port', 'connection-base-url', 'connection-web-url', 'connection-api-key'].map(value))
            .toEqual(['sonarr_main', 'sonarr', 'Series', '10.0.0.7', '8990', '/sonarr', 'https://sonarr.test', '']);
        expect(document.getElementById('connection-ssl').checked).toBe(true);
        expect(document.getElementById('connection-enabled').checked).toBe(false);
    });

    it('posts an id of its own when another service took its key', () => {
        addAgain('sonarr_main@sonarr');

        expect(value('connection-missing-key')).toBe('sonarr_main@sonarr');
        expect(value('connection-id')).toBe('series');
    });

    it('is forgotten by the next dialog', () => {
        addAgain('sonarr_main');
        document.getElementById('add-connection-btn').click();

        expect(value('connection-missing-key')).toBe('');
    });

    it('is what its name opens nothing for', () => {
        addAgain('sonarr_main');
        document.getElementById('connection-modal-title').textContent = 'untouched';
        document.querySelector('[data-missing-name]').click();

        expect(document.getElementById('connection-modal-title').textContent).toBe('untouched');
    });
});

describe('the kind picker leads a new connection', () => {
    const shown = (id) => !document.getElementById(id).hidden;

    beforeEach(() => {
        document.getElementById('add-connection-btn').click();
    });

    it('opens on the kinds with Cancel and no form', () => {
        expect(shown('connection-kind-picker')).toBe(true);
        expect(shown('connection-form')).toBe(false);
        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Connection');
        expect(shown('connection-modal-subtitle')).toBe(false);
        expect(['connection-cancel', 'connection-back', 'test-connection-btn', 'save-connection-btn'].map(shown))
            .toEqual([true, false, false, false]);
        expect(document.activeElement).toBe(document.querySelector('.kind-card'));
    });

    it('turns a card into its kind\'s services, and Back returns to the card', () => {
        const card = document.querySelector('.kind-card[data-kind="mediaserver"]');
        card.click();

        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Media Server');
        expect(shown('connection-back')).toBe(true);
        expect(shown('connection-cancel')).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('.service-tile[data-service="plex"]'));

        document.getElementById('connection-back').click();

        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Connection');
        expect(shown('connection-back')).toBe(false);
        expect(document.activeElement).toBe(card);
    });

    it('opens the form on a tile, with the type, the name and the service in the header', () => {
        chooseType('plex');

        const name = document.getElementById('connection-name');
        expect(shown('connection-kind-picker')).toBe(false);
        expect(shown('connection-form')).toBe(true);
        expect(document.getElementById('connection-type').value).toBe('plex');
        expect(name.value).toBe('Plex');
        expect(document.getElementById('connection-id').value).toBe('plex');
        expect(document.activeElement).toBe(name);
        expect([name.selectionStart, name.selectionEnd]).toEqual([0, 4]);
        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Plex');
        expect(document.getElementById('connection-modal-subtitle').textContent).toBe('Media server');
        expect(document.querySelector('#connection-modal-mark .logo').dataset.logo).toBe('plex');
        expect(document.querySelector('#connection-modal-mark .kind-picker-logo--head')).not.toBeNull();
        expect(['connection-cancel', 'connection-back', 'test-connection-btn', 'save-connection-btn'].map(shown))
            .toEqual([false, true, true, true]);
        expect([...document.querySelectorAll('[data-connection-type-label]')].map(label => label.textContent)).toEqual(['Plex', 'Plex']);
        expect(document.querySelector('[data-connection-name-help="edit"]').hidden).toBe(true);
    });

    it('copies initials into the header for a service with no logo', () => {
        chooseType('unmanic');

        expect(document.querySelector('#connection-modal-mark').textContent.trim()).toBe('Un');
    });

    it('returns from the form to the chosen tile, and puts the plug back', () => {
        chooseType('jellyfin');
        document.getElementById('connection-back').click();

        expect(shown('connection-form')).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('.service-tile[data-service="jellyfin"]'));
        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Media Server');
        expect(document.querySelector('#connection-modal-mark .modal-title-icon')).not.toBeNull();
    });

    it('replaces a name it wrote on another choice, and never one the user typed', () => {
        chooseType('plex');
        chooseType('emby');
        const name = document.getElementById('connection-name');
        expect(name.value).toBe('Emby');

        name.value = 'Emby Upstairs';
        name.dispatchEvent(new Event('input', {bubbles: true}));
        chooseType('jellyfin');

        expect(name.value).toBe('Emby Upstairs');
        expect(document.getElementById('connection-id').value).toBe('emby_upstairs');
    });

    it('starts the next new connection on the kinds with a blank name', () => {
        chooseType('sonarr');
        document.getElementById('add-connection-btn').click();

        expect(shown('connection-kind-picker')).toBe(true);
        expect(document.getElementById('connection-name').value).toBe('');
        expect(document.getElementById('connection-type').value).toBe('');
    });
});

/**
 * Plex signs in before its address, so opening its edit moves the OR line and the API Key row
 * up under the Account row. The form posts the same values in a new order then, and the
 * dialog's commit gate, which compares the values in order, takes its baseline after that move.
 */
describe('an edit of a service that signs in before its address', () => {
    beforeEach(() => {
        const data = document.createElement('script');
        data.type = 'application/json';
        data.id = 'connection-autofill-data';
        data.textContent = JSON.stringify({signIns: {plex: {needs_address: false}}});
        document.body.append(data);
        const address = /** @type {HTMLInputElement} */ (document.getElementById('connection-address'));
        address.name = 'address';
        /** @type {HTMLInputElement} */ (document.getElementById('connection-api-key')).name = 'api_key';
        address.parentElement.insertAdjacentHTML('beforebegin', '<div id="connection-sign-in-row" hidden><div id="connection-sign-in-first">'
            + '<div id="connection-sign-in"><button id="connection-sign-in-start" type="button"></button></div></div></div>');
        document.getElementById('connection-api-key-row').insertAdjacentHTML('beforebegin', '<div id="connection-sign-in-row-after" hidden>'
            + '<div id="connection-sign-in-after"></div></div><div id="connection-sign-in-or" hidden></div>');
        const card = /** @type {HTMLElement} */ (document.querySelector('.connection-row-name'));
        Object.assign(card.dataset, {connType: 'plex', connName: 'Plex', connAddress: '192.168.1.10', connPort: '32400', connHasApiKey: '1'});
    });

    it('keeps Save disabled while nothing is changed', async () => {
        /** @type {HTMLElement} */ (document.querySelector('.connection-row-name')).click();
        // The gate reads the dialog one tick after the move, which a microtask schedules.
        await new Promise((resolve) => setTimeout(resolve, 20));

        expect(document.getElementById('connection-sign-in-row').nextElementSibling.id).toBe('connection-sign-in-or');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('save-connection-btn')).disabled).toBe(true);
    });
});

describe('an edit opens on the form', () => {
    beforeEach(() => {
        const card = document.querySelector('.connection-row-name');
        card.dataset.connType = 'sonarr';
        card.click();
    });

    it('hides the picker and Back, and names the service and its kind', () => {
        expect(document.getElementById('connection-kind-picker').hidden).toBe(true);
        expect(document.getElementById('connection-form').hidden).toBe(false);
        expect(document.getElementById('connection-back').hidden).toBe(true);
        expect(document.getElementById('connection-cancel').hidden).toBe(true);
        expect(document.getElementById('connection-modal-title').textContent).toBe('Edit Connection');
        expect(document.getElementById('connection-modal-subtitle').textContent).toBe('Sonarr Media manager');
        expect(document.querySelector('#connection-modal-mark .logo').dataset.logo).toBe('sonarr');
    });

    it('keeps the stored name and shows the rename help', () => {
        expect(document.getElementById('connection-name').value).toBe('Sonarr Main');
        expect(document.querySelector('[data-connection-name-help="edit"]').hidden).toBe(false);
        expect(document.querySelector('[data-connection-name-help="new"]').hidden).toBe(true);
    });
});

describe('a name the server refuses', () => {
    /** @param {object} answer the JSON the save answered with */
    function settleRefusal(answer) {
        const form = document.getElementById('connection-form');
        registeredActions.get('connections.settle-form')(form, new CustomEvent('htmx:afterRequest', {
            detail: {successful: false, xhr: {status: 409, responseText: JSON.stringify(answer)}},
        }));
    }

    beforeEach(() => {
        document.getElementById('add-connection-btn').click();
        chooseType('sonarr');
    });

    it('marks the field with the message and says nothing was saved', () => {
        settleRefusal({ok: false, error: 'Another connection is named Sonarr. Choose another name, such as Sonarr 4K.', field: 'name'});

        const name = document.getElementById('connection-name');
        expect(name.classList.contains('is-invalid')).toBe(true);
        expect(name.getAttribute('aria-invalid')).toBe('true');
        expect(document.getElementById('connection-name-error').textContent)
            .toBe('Another connection is named Sonarr. Choose another name, such as Sonarr 4K.');
        expect(document.getElementById('connection-modal-message').textContent).toBe('Nothing was saved.');
        expect(document.activeElement).toBe(name);
        expect(document.getElementById('connection-modal').hidden).toBe(false);
    });

    it('clears the mark, the message and the footer once the user types', () => {
        settleRefusal({ok: false, error: 'Enter a name.', field: 'name'});
        const name = document.getElementById('connection-name');
        name.value = 'Sonarr 4K';
        name.dispatchEvent(new Event('input', {bubbles: true}));

        expect(name.classList.contains('is-invalid')).toBe(false);
        expect(name.hasAttribute('aria-invalid')).toBe(false);
        expect(document.getElementById('connection-name-error').textContent).toBe('');
        expect(document.getElementById('connection-modal-message').textContent).toBe('');
        expect(document.getElementById('connection-id').value).toBe('sonarr_4k');
    });

    it('leaves the field alone for a refusal of another field', () => {
        settleRefusal({ok: false, error: 'Connection ID, address, and port are required.'});

        expect(document.getElementById('connection-name').classList.contains('is-invalid')).toBe(false);
    });
});

it('shows a discoverable path mapping count on the connection card', async () => {
    await vi.waitFor(() => {
        expect(document.querySelector('[data-path-mapping-summary]')?.textContent).toBe('None');
    });
});

it('opens with one row and allows adding unlimited mapping rows', async () => {
    await vi.waitFor(() => {
        expect(document.querySelector('[data-path-mapping-summary]')?.textContent).toBe('None');
    });

    /** @type {HTMLButtonElement} */ (document.querySelector('[data-manage-path-mappings]')).click();
    expect(document.querySelectorAll('.path-mapping-row')).toHaveLength(1);
    expect(/** @type {HTMLButtonElement} */ (document.querySelector('.path-mapping-remove')).disabled).toBe(true);

    const remote = /** @type {HTMLInputElement} */ (document.querySelector('input[name="remote[]"]'));
    remote.value = '/remote/media';
    remote.dispatchEvent(new Event('input', {bubbles: true}));
    expect(/** @type {HTMLButtonElement} */ (document.querySelector('.path-mapping-remove')).disabled).toBe(false);

    document.getElementById('add-connection-path-mapping').click();
    document.getElementById('add-connection-path-mapping').click();
    document.getElementById('add-connection-path-mapping').click();
    expect(document.querySelectorAll('.path-mapping-row')).toHaveLength(4);
});

describe('the action menu name', () => {
    it('names the icon-only menu after the connection it acts on', () => {
        const call = createComboBox.mock.calls.find(
            ([cfg]) => cfg.container?.classList?.contains('connection-actions-combo'),
        );
        expect(call[0].ariaLabel).toBe('Actions for Sonarr Main');
    });

    it('falls back to a bare name when the card carries none', () => {
        document.getElementById('connection-list').innerHTML = `
            <article class="connection-row" data-connection-id="radarr_main">
                <div id="connection-actions-1" class="connection-actions-combo" data-connection-actions='{"options":[{"value":"edit","label":"Edit Connection"}]}'></div>
            </article>`;
        createComboBox.mockClear();
        mod.initConnectionsPage();

        const call = createComboBox.mock.calls.find(
            ([cfg]) => cfg.container?.id === 'connection-actions-1',
        );
        expect(call[0].ariaLabel).toBe('Actions');
    });
});

describe('an address that names a connection', () => {
    const modal = () => document.getElementById('connection-modal');

    afterEach(() => history.replaceState(null, '', '/'));

    it('opens its dialog and drops the query', async () => {
        const {openModal} = await import('app/settings-editor-core');
        openModal.mockClear();
        history.replaceState(null, '', '/settings/connections?edit_connection=sonarr_main&view=all');
        mod.initConnectionsPage();

        expect(openModal).toHaveBeenCalledWith(modal());
        expect(document.getElementById('connection-edit-index').value).toBe('sonarr_main');
        expect(window.location.search).toBe('?view=all');
    });

    it('opens nothing for a connection that is gone or whose data is being cleared', async () => {
        const {openModal} = await import('app/settings-editor-core');
        openModal.mockClear();
        history.replaceState(null, '', '/settings/connections?edit_connection=other');
        mod.initConnectionsPage();
        expect(window.location.search).toBe('');
        document.querySelector('.connection-row').insertAdjacentHTML('beforeend', '<span data-connection-clearing></span>');
        history.replaceState(null, '', '/settings/connections?edit_connection=sonarr_main');
        mod.initConnectionsPage();

        expect(openModal).not.toHaveBeenCalled();
    });
});

describe('Test-connection button', () => {
    /**
     * `/settings/connections/test` validates CSRF, and this caller posts a JSON
     * document rather than a form. So the token has to travel in the header. It also
     * must NOT land in the body: ConnectionTester reads that object as a connection
     * record, and a `_csrf` key in it is a field nobody wrote.
     */
    it('sends the CSRF token in the header and leaves the JSON payload alone', async () => {
        document.getElementById('add-connection-btn').click();
        chooseType('sonarr');
        fetch.mockClear();

        document.getElementById('test-connection-btn').click();
        await Promise.resolve();

        const call = fetch.mock.calls.find(([url]) => url === '/settings/connections/test');
        expect(call).toBeDefined();

        const init = call[1];
        expect(init.method).toBe('POST');
        expect(init.headers['Content-Type']).toBe('application/json');
        // `test-csrf`, not the meta tag's `token`: the harness publishes a bootstrap
        // object, and csrfToken() prefers it. The meta tag is the last-resort floor.
        expect(init.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(init.credentials).toBe('same-origin');

        const payload = JSON.parse(init.body);
        expect(payload.type).toBe('sonarr');
        expect(payload._csrf).toBeUndefined();
    });

    /**
     * A connection that does not answer is named in the sentence the test returns, as the
     * connection monitor names it, so the dialog sends the name it holds. Without it the
     * server could name only the type, "Sonarr did not answer at ...".
     */
    it('sends the display name, so the answer names the connection', async () => {
        document.getElementById('add-connection-btn').click();
        chooseType('sonarr');
        document.getElementById('connection-name').value = 'Sonarr 4K';
        fetch.mockClear();

        document.getElementById('test-connection-btn').click();
        await Promise.resolve();

        const call = fetch.mock.calls.find(([url]) => url === '/settings/connections/test');
        expect(JSON.parse(call[1].body).name).toBe('Sonarr 4K');
    });
});

// Delete action (moved out of the edit modal into the card menu)

describe('Delete action', () => {
    /**
     * The modal button posted `_prev_id` via hx-include; the menu has no form, so
     * the key has to come off the card. Keying on the render position instead
     * would delete the wrong connection the moment the list re-sorts.
     */
    it('POSTs the connection config key to the delete endpoint', async () => {
        fetch.mockClear();

        actionMenuOnChange()('delete');
        await vi.waitFor(() => {
            expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/delete')).toBe(true);
        });

        const [, init] = fetch.mock.calls.find(([url]) => url === '/settings/connections/delete');
        expect(init.method).toBe('POST');
        expect(init.body.get('_prev_id')).toBe('sonarr_main');
    });

    /**
     * `deleteConnection` validates CSRF, so a bare FormData here is a delete that
     * answers 403 and looks broken. That is why it posts through postForm().
     */
    it('carries the CSRF token', async () => {
        fetch.mockClear();

        actionMenuOnChange()('delete');
        await vi.waitFor(() => {
            expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/delete')).toBe(true);
        });

        const [, init] = fetch.mock.calls.find(([url]) => url === '/settings/connections/delete');
        expect(init.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(init.body.get('_csrf')).toBe('test-csrf');
        expect(init.credentials).toBe('same-origin');
    });

    it('swaps in the list the server returns and re-arms its action menus', async () => {
        const onChange = actionMenuOnChange();
        createComboBox.mockClear();
        onChange('delete');

        await vi.waitFor(() => {
            expect(document.querySelector('.connection-row')?.dataset.connectionId).toBe('radarr_main');
        });
        // The swapped-in markup carries fresh, uninitialized menu containers; without
        // the re-arm every remaining card's kebab would be inert.
        await vi.waitFor(() => {
            expect(createComboBox.mock.calls.some(
                ([cfg]) => cfg.container?.classList?.contains('connection-actions-combo'),
            )).toBe(true);
        });
        // ...and the path-mapping summaries are re-fetched for the new cards.
        expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/path-mappings')).toBe(true);
    });

    /**
     * The server refuses a connection still assigned to a library path, and its
     * message names which assignment to undo. The old modal button reported that in
     * a bare alert() after closing; task-backed, it lands in the dialog, and the
     * list must be left exactly as it was.
     */
    it('leaves the list untouched and surfaces the server error when the delete is refused', async () => {
        fetch.mockImplementation((url) => {
            if (String(url).startsWith('/settings/connections/data?')) {
                return deletionAnswer();
            }
            if (url === '/settings/connections/delete') {
                return Promise.resolve({
                    ok: false,
                    text: () => Promise.resolve(JSON.stringify({
                        ok: false,
                        error: 'This connection is still assigned to one or more library paths. Remove those assignments first.',
                    })),
                });
            }
            return Promise.resolve({ok: true, json: () => Promise.resolve({ok: true})});
        });

        actionMenuOnChange()('delete');
        await vi.waitFor(() => {
            expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/delete')).toBe(true);
        });
        await Promise.resolve();
        await Promise.resolve();

        expect(document.querySelector('.connection-row')?.dataset.connectionId).toBe('sonarr_main');

        const submitted = await confirmMock.confirmAsk.mock.calls
            .find(([opts]) => opts.title === 'Delete Connection')[0]
            .task.submit('req', {checkboxChecked: false, inputValue: ''});
        expect(submitted).toEqual({
            ok: false,
            error: 'This connection is still assigned to one or more library paths. Remove those assignments first.',
        });
    });

    it('lists what the server counts as deleted, and says what stays', async () => {
        actionMenuOnChange()('delete');
        await vi.waitFor(() => {
            expect(confirmMock.confirmAsk).toHaveBeenCalled();
        });

        expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/data?id=sonarr_main')).toBe(true);
        const opts = confirmMock.confirmAsk.mock.calls.find(([o]) => o.title === 'Delete Connection')[0];
        expect(opts.message).toBe('Delete the connection "⁨Sonarr Main⁩"?');
        expect(opts.variant).toBe('danger');
        expect(opts.okVariant).toBe('danger');
        expect(opts.okLabel).toBe('Delete');
        expect(opts.detail).toBe('Sonarr itself is not changed. Your files stay.');
        expect(opts.listLabel).toBe('What is deleted:');
        expect(opts.list).toEqual(['Its address, port, API key, and web URL', 'The details Sonarr supplied for 1,234 series']);
    });

    it('asks nothing when the data cannot be counted, and says why', async () => {
        fetch.mockImplementation(() => Promise.resolve(new Response(
            JSON.stringify({ok: false, error: 'This connection no longer exists. Reload the page.'}),
            {status: 404, headers: {'Content-Type': 'application/json'}},
        )));
        const {toast} = await import('app/toast');
        const error = vi.spyOn(toast, 'error').mockImplementation(() => {});

        actionMenuOnChange()('delete');
        await vi.waitFor(() => {
            expect(error).toHaveBeenCalledWith('This connection no longer exists. Reload the page.');
        });

        expect(confirmMock.confirmAsk).not.toHaveBeenCalled();
    });
});

describe('Clear Data action', () => {
    /** @param {Record<string, any>} answers the JSON answer of each posted URL */
    function answerPosts(answers) {
        fetch.mockImplementation((url) => {
            if (String(url).startsWith('/settings/connections/data?')) {
                return deletionAnswer();
            }
            if (url === '/settings/connections/list') {
                return Promise.resolve(new Response('<article class="connection-row" data-connection-id="reloaded"></article>', {status: 200}));
            }
            const [status, body] = answers[url] ?? [200, {ok: true}];
            return Promise.resolve(new Response(JSON.stringify(body), {status, headers: {'Content-Type': 'application/json'}}));
        });
    }

    it('asks in a danger dialog, clears in the dialog, and reads the list again', async () => {
        answerPosts({'/settings/connections/clear-data': [200, {ok: true, message: 'Clear Connection Data is clearing Sonarr Main.'}]});

        actionMenuOnChange()('clear-data');
        await vi.waitFor(() => {
            expect(document.querySelector('.connection-row')?.dataset.connectionId).toBe('reloaded');
        });

        const opts = confirmMock.confirmAsk.mock.calls.find(([o]) => o.title === 'Clear Data')[0];
        expect([opts.variant, opts.okVariant, opts.okLabel]).toEqual(['danger', 'danger', 'Clear Data']);
        expect(opts.message).toBe('Clear the data "Sonarr Main" supplied?');
        expect(opts.list).toEqual(['The details Sonarr supplied for 1,234 series']);
        const [, init] = fetch.mock.calls.find(([url]) => url === '/settings/connections/clear-data');
        expect(init.body.get('id')).toBe('sonarr_main');
    });

    it('clears a missing connection that holds nothing any more, so its row goes', async () => {
        answerPosts({});
        const answer = fetch.getMockImplementation();
        fetch.mockImplementation((url, init) => String(url).startsWith('/settings/connections/data?')
            ? Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, service: 'Sonarr', missing: true, cleared: [], stays_after_clear: 'Sonarr itself is not changed.', details: ''})})
            : answer(url, init));

        actionMenuOnChange()('clear-data');
        await vi.waitFor(() => {
            expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/clear-data')).toBe(true);
        });
        const opts = confirmMock.confirmAsk.mock.calls.find(([o]) => o.title === 'Clear Data')[0];
        expect(opts.detail).toBe('It holds no data anymore.');
        expect(opts.list).toEqual([]);
    });

    it('says in the dialog why a clear is refused', async () => {
        answerPosts({'/settings/connections/clear-data': [409, {ok: false, error: 'Scan & Update is reading Sonarr Main.'}]});

        actionMenuOnChange()('clear-data');
        await vi.waitFor(() => {
            expect(confirmMock.confirmAsk).toHaveBeenCalled();
        });

        const opts = confirmMock.confirmAsk.mock.calls.find(([o]) => o.title === 'Clear Data')[0];
        expect(await opts.task.submit('req', {choice: 'ok'})).toEqual({ok: false, error: 'Scan & Update is reading Sonarr Main.'});
    });

    it('reads the list again when the clear task ends, and not while it runs', async () => {
        installTaskKeys();
        answerPosts({});
        const reads = () => fetch.mock.calls.filter(([url]) => url === '/settings/connections/list').length;

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {task_key: TASK_KEYS.clearConnectionData, status: 'running'}}));
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {task_key: TASK_KEYS.measureFolderSizes, status: 'completed'}}));
        await Promise.resolve();
        expect(reads()).toBe(0);

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {task_key: TASK_KEYS.clearConnectionData, status: 'completed'}}));
        await vi.waitFor(() => {
            expect(reads()).toBe(1);
        });
    });

    it('offers to clear or keep the data of a server that changed', async () => {
        answerPosts({});
        const row = document.querySelector('.connection-row');
        row.insertAdjacentHTML('beforeend', '<button type="button" data-connection-server-changed></button>');

        row.querySelector('[data-connection-server-changed]').click();
        await vi.waitFor(() => {
            expect(confirmMock.confirmAsk).toHaveBeenCalled();
        });

        const opts = confirmMock.confirmAsk.mock.calls[0][0];
        expect(opts.title).toBe('Another Sonarr Server Answers');
        expect([opts.variant, opts.okLabel, opts.altOk.label]).toEqual(['danger', 'Clear Data', 'Keep Data']);
        expect(opts.initialFocus).toBe('cancel');
        expect(opts.detail).toContain('1,234 series');
        await opts.task.submit('req', {choice: 'alt'});
        expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/keep-data')).toBe(true);
    });

    it('says when the app holds nothing from the earlier server', async () => {
        answerPosts({});
        const answer = fetch.getMockImplementation();
        fetch.mockImplementation((url, init) => String(url).startsWith('/settings/connections/data?')
            ? Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, service: 'Plex', deleted: [], stays_after_deletion: '', cleared: [], stays_after_clear: '', details: ''})})
            : answer(url, init));
        const row = document.querySelector('.connection-row');
        row.insertAdjacentHTML('beforeend', '<button type="button" data-connection-server-changed></button>');

        row.querySelector('[data-connection-server-changed]').click();
        await vi.waitFor(() => {
            expect(confirmMock.confirmAsk).toHaveBeenCalled();
        });
        expect(confirmMock.confirmAsk.mock.calls[0][0].detail).toBe('Tabularr holds no titles from the earlier server.');
        expect(confirmMock.confirmAsk.mock.calls[0][0].cancelLabel).toBe('Decide Later');
    });
});

describe('connection library rescan', () => {
    it.each([
        ['sonarr', 'series'],
        ['radarr', 'movies'],
        ['fakemusic', 'music'],
        ['fakemanager', 'titles'],
    ])('uses the server noun for %s and submits only the connection ID', async (type, noun) => {
        const nameElement = document.querySelector('.connection-row-name');
        nameElement.dataset.connType = type;
        nameElement.dataset.connRescanNoun = noun;
        nameElement.dataset.connName = 'Lab';

        actionMenuOnChange()('rescan');

        await vi.waitFor(() => {
            expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/rescan')).toBe(true);
        });
        const [dialog] = confirmMock.confirmAsk.mock.calls.find(([opts]) => opts.title.startsWith('Rescan All '));
        expect(dialog.title).toBe('Rescan All ' + noun);
        expect(dialog.message).toBe('Ask Lab to rescan all ' + noun + '?');
        const [, request] = fetch.mock.calls.find(([url]) => url === '/settings/connections/rescan');
        expect([...request.body.entries()].filter(([key]) => key !== '_csrf')).toEqual([['id', 'sonarr_main']]);
    });
});

describe('connection-list re-render refresh', () => {
    it('reloads path mappings exactly once per swap (afterSwap + afterSettle must not double-fetch)', async () => {
        // Regression: refreshConnectionList was bound to BOTH htmx:afterSwap
        // and htmx:afterSettle, so every re-render of #connection-list issued
        // two identical forced /settings/connections/path-mappings fetches
        // (force bypasses the in-flight dedupe by design).
        await Promise.resolve(); // let the init-time loads settle
        fetch.mockClear();

        const listEl = document.getElementById('connection-list');
        // htmx fires afterSwap first, then afterSettle, for the same swap.
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: listEl}}));
        document.body.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true, detail: {target: listEl}}));
        await Promise.resolve();

        const mappingCalls = fetch.mock.calls.filter(([url]) => url === '/settings/connections/path-mappings');
        expect(mappingCalls).toHaveLength(1);
    });
});

describe('what the app may change in the service', () => {
    const row = () => document.getElementById('connection-changes-row');
    const boxes = () => [...document.querySelectorAll('[data-connection-change] input')];

    it('offers a new media server its boxes unchecked', () => {
        document.getElementById('add-connection-btn').click();
        chooseType('plex');

        expect(row().hidden).toBe(false);
        expect(boxes().map(box => box.disabled)).toEqual([false, false]);
        expect(boxes()[1].checked).toBe(false);
    });

    it('checks on a new media server the permissions setup saved for every connection, and checks none of them on an edit', () => {
        const before = dialogDataNow();
        setDialogData({...before, startingChanges: ['watch_history']});
        try {
            document.getElementById('add-connection-btn').click();
            chooseType('plex');
            expect(boxes()[1].checked).toBe(true);

            const name = document.querySelector('.connection-row-name');
            name.dataset.connType = 'plex';
            name.dataset.connAllowedChanges = '';
            name.click();
            expect(boxes()[1].checked, 'an edit shows what the connection holds').toBe(false);
            delete name.dataset.connAllowedChanges;
        } finally {
            setDialogData(before);
        }
    });

    it('offers a service that takes no change nothing, and posts nothing for it', () => {
        document.getElementById('add-connection-btn').click();
        chooseType('plex');
        chooseType('sonarr');

        expect(row().hidden).toBe(true);
        expect(boxes().map(box => box.disabled)).toEqual([true, true]);
    });

    it('offers Details to Keep for TMDB alone, as Standard for a new connection and as stored for an edit', () => {
        const detailsRow = document.getElementById('connection-details-kept-row');
        const field = () => document.querySelector('#connection-details-kept input');
        document.getElementById('add-connection-btn').click();
        chooseType('themoviedb');
        expect(detailsRow.hidden).toBe(false);
        expect(field().disabled).toBe(false);
        expect(field().value).toBe('standard');

        chooseType('sonarr');
        expect(detailsRow.hidden).toBe(true);
        expect(field().disabled).toBe(true);

        const name = document.querySelector('.connection-row-name');
        name.dataset.connType = 'themoviedb';
        name.dataset.connDetailsKept = 'detailed';
        name.click();
        expect(detailsRow.hidden).toBe(false);
        expect(field().value).toBe('detailed');
        delete name.dataset.connDetailsKept;
    });

    it("says what the chosen provider keeps, because TMDB and TheTVDB keep different lists", () => {
        const shown = () => [...document.querySelectorAll('[data-details-help]')].filter(help => !help.hidden).map(help => help.textContent);
        document.getElementById('add-connection-btn').click();
        chooseType('themoviedb');
        expect(shown()).toEqual(['TMDB help']);

        chooseType('sonarr');
        expect(shown()).toEqual([]);

        const name = document.querySelector('.connection-row-name');
        name.dataset.connType = 'thetvdb';
        name.click();
        expect(shown()).toEqual(['TheTVDB help']);
    });

    it('checks what the connection permits, and only for that connection', () => {
        const name = document.querySelector('.connection-row-name');
        name.dataset.connType = 'plex';
        name.dataset.connAllowedChanges = 'watch_history';
        name.click();
        expect(boxes()[1].checked).toBe(true);

        delete name.dataset.connAllowedChanges;
        name.click();
        expect(boxes()[1].checked).toBe(false);
    });
});

describe('the connection type decides the port', () => {
    beforeEach(() => {
        document.getElementById('add-connection-btn').click();
    });

    it('opens a new connection with no type and no port', () => {
        expect(document.getElementById('connection-port').value).toBe('');
        expect(document.getElementById('connection-port').placeholder).toBe('');
    });

    it('fills the port in once a type is chosen', () => {
        chooseType('plex');

        expect(document.getElementById('connection-port').value).toBe('32400');
        expect(document.getElementById('connection-port').placeholder).toBe('');
        expect(document.getElementById('connection-scan-requests-row').hidden).toBe(false);
        expect(document.querySelector('#connection-scan-requests input').disabled).toBe(false);
        expect(document.querySelector('#connection-scan-requests input').value).toBe('off');
    });

    it.each(['sonarr', 'radarr', 'lidarr'])('opens a new %s connection with All Changes', (type) => {
        chooseType(type);
        expect(document.getElementById('connection-scan-requests-row').hidden).toBe(false);
        expect(document.querySelector('#connection-scan-requests input').disabled).toBe(false);
        expect(document.querySelector('#connection-scan-requests input').value).toBe('all');
    });

    it('hides the API key field for a type with no keys, and shows it again for one that takes a key', () => {
        const row = document.getElementById('connection-api-key-row');
        const field = document.getElementById('connection-api-key');
        chooseType('unmanic');
        expect(row.hidden).toBe(true);
        expect(field.disabled).toBe(true);
        chooseType('tdarr');
        expect(row.hidden).toBe(false);
        expect(field.disabled).toBe(false);
    });

    it('sends no key to the connection test for a type with no keys', async () => {
        document.getElementById('connection-api-key').value = 'left-from-sonarr';
        chooseType('unmanic');
        fetch.mockClear();

        document.getElementById('test-connection-btn').click();
        await Promise.resolve();

        const call = fetch.mock.calls.find(([url]) => url === '/settings/connections/test');
        expect(JSON.parse(call[1].body).api_key).toBe('');
    });

    it('shows the help text the dialog rendered for the chosen role', () => {
        const visibleHelp = () => [...document.querySelectorAll('[data-scan-requests-help]')]
            .filter(help => !help.hidden).map(help => help.textContent);
        chooseType('sonarr');
        expect(visibleHelp()).toEqual(['manager help']);
        chooseType('jellyfin');
        expect(visibleHelp()).toEqual(['server help']);
    });

    it('opens a media-server connection with Scan Requests off', () => {
        chooseType('plex');
        expect(document.querySelector('#connection-scan-requests input').value).toBe('off');
        expect(scanCombo.setValue).toHaveBeenCalledWith('off', true);
    });

    it('takes the new type default when the type changes on a connection being added', () => {
        chooseType('plex');
        chooseType('sonarr');
        expect(document.querySelector('#connection-scan-requests input').value).toBe('all');
        chooseType('emby');
        expect(document.querySelector('#connection-scan-requests input').value).toBe('off');
    });

    it('hides and disables scan requests for Tdarr', () => {
        chooseType('sonarr');
        chooseType('tdarr');
        expect(document.getElementById('connection-scan-requests-row').hidden).toBe(true);
        expect(document.querySelector('#connection-scan-requests input').disabled).toBe(true);
    });

    it('replaces a port it filled in itself when the type changes again', () => {
        chooseType('plex');
        chooseType('radarr');

        expect(document.getElementById('connection-port').value).toBe('7878');
    });

    /**
     * The whole reason the old unconditional 8989 was wrong: a number the user typed is
     * theirs. Overwriting it on a later type change is the same fault, just later.
     */
    it('never replaces a port the user typed', () => {
        chooseType('plex');
        const port = document.getElementById('connection-port');
        port.value = '9999';
        port.dispatchEvent(new Event('input', {bubbles: true}));

        chooseType('radarr');

        expect(port.value).toBe('9999');
        expect(port.placeholder).toBe('');
    });

    it('keeps the stored port when an existing connection is edited', () => {
        const card = document.querySelector('.connection-row-name');
        card.dataset.connPort = '8123';
        card.dataset.connType = 'sonarr';
        card.click();

        expect(document.getElementById('connection-port').value).toBe('8123');
    });

    it('hides and disables the address fields for a fixed internet API and names the connection', () => {
        chooseType('themoviedb');

        const fields = [...document.querySelectorAll('[data-network-field]')];
        expect(fields.every(field => field.hidden)).toBe(true);
        expect([...document.querySelectorAll('[data-network-field] input')].every(input => input.disabled)).toBe(true);
        expect(document.getElementById('connection-name').value).toBe('TMDB');
        expect(document.getElementById('connection-id').value).toBe('tmdb');
        const visibleHelp = [...document.querySelectorAll('[data-api-key-help]')].filter(help => !help.hidden).map(help => help.textContent);
        expect(visibleHelp).toEqual(['build key help']);
        // The field itself says the key is optional, for a reader who skips the help line.
        expect(document.getElementById('connection-api-key').placeholder).toBe("Optional, uses this build's key when blank");
    });

    it('asks for a key of its own when this build carries none', () => {
        setDialogData({...dialogDataNow(), fixedUrlTypes: {themoviedb: {label: 'TMDB', needs_own_key: true}}});
        chooseType('themoviedb');

        const visibleHelp = [...document.querySelectorAll('[data-api-key-help]')].filter(help => !help.hidden).map(help => help.textContent);
        expect(visibleHelp).toEqual(['own key help']);
        expect(document.getElementById('connection-api-key').placeholder).toBe('');
    });

    it('shows the address fields again for a service on the network', () => {
        chooseType('themoviedb');
        chooseType('sonarr');

        expect([...document.querySelectorAll('[data-network-field]')].some(field => field.hidden)).toBe(false);
        expect(document.getElementById('connection-address').disabled).toBe(false);
        expect([...document.querySelectorAll('[data-api-key-help]')].every(help => help.hidden)).toBe(true);
        expect(document.getElementById('connection-api-key').placeholder).toBe('');
    });

    it('keeps a name the user typed when a fixed internet API is chosen', () => {
        const name = document.getElementById('connection-name');
        name.value = 'Movie database';
        chooseType('themoviedb');

        expect(name.value).toBe('Movie database');
    });

    it.each(['sonarr', 'radarr', 'lidarr'])('keeps every stored %s choice when editing', (type) => {
        const card = document.querySelector('.connection-row-name');
        card.dataset.connType = type;
        for (const choice of ['off', 'app', 'all']) {
            card.dataset.connScanRequests = choice;
            card.click();
            expect(document.querySelector('#connection-scan-requests input').value).toBe(choice);
        }
    });

});

it('shows the monitoring warning while editing and hides it when All Changes is chosen', () => {
    const card = document.querySelector('.connection-row-name');
    card.dataset.connType = 'plex';
    card.dataset.connScanRequests = 'app';
    card.dataset.connWatchesFolders = 'some';
    card.click();
    const select = document.querySelector('#connection-scan-requests input');
    const warning = document.getElementById('connection-folder-watch-warning');
    expect(select.value).toBe('app');
    expect(warning.hidden).toBe(false);
    expect(warning.textContent).toBe('App: some of the folders bound to it.');
    select.value = 'all';
    select.dispatchEvent(new Event('change', {bubbles: true}));
    expect(warning.hidden).toBe(true);
    select.value = 'off';
    select.dispatchEvent(new Event('change', {bubbles: true}));
    expect(warning.hidden).toBe(false);
    expect(warning.textContent).toBe('Off: some of the folders bound to it.');
});

it('takes the warning from the list of connections as a save drew it again', () => {
    // A save answers with the list again, whose warnings name the media managers connected now.
    document.querySelector('script[data-connection-scan-example]').outerHTML = scanExampleHtml({
        off: {no: 'Off now.', some: 'Off now, some.'},
        app: {no: 'App now.', some: 'Files added or moved outside Tabularr, such as files that Radarr imports, stay unknown.'},
    });
    const card = document.querySelector('.connection-row-name');
    card.dataset.connType = 'plex';
    card.dataset.connScanRequests = 'app';
    card.dataset.connWatchesFolders = 'some';
    card.click();
    const warning = document.getElementById('connection-folder-watch-warning');
    expect(warning.hidden).toBe(false);
    expect(warning.textContent).toBe('Files added or moved outside Tabularr, such as files that Radarr imports, stay unknown.');
});

describe('testing the connection before it is saved', () => {
    /**
     * htmx fires `htmx:confirm` before issuing a request and hands over an
     * `issueRequest()` to resume with. That is the hook the save gate uses.
     */
    function fireSaveConfirm() {
        const issueRequest = vi.fn();
        const form = document.getElementById('connection-form');
        const event = new CustomEvent('htmx:confirm', {
            bubbles: true,
            cancelable: true,
            detail: {path: '/settings/connections/upsert', issueRequest},
        });
        form.dispatchEvent(event);
        return {event, issueRequest};
    }

    beforeEach(() => {
        combo.getValue.mockReturnValue('sonarr');
        document.getElementById('add-connection-btn').click();
        document.getElementById('connection-address').value = 'localhost';
        document.getElementById('connection-port').value = '8989';
    });

    it('holds the save back and issues it when the test passes', async () => {
        fetch.mockImplementation(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true, message: 'Sonarr reachable.'}),
        }));

        const {event, issueRequest} = fireSaveConfirm();
        expect(event.defaultPrevented).toBe(true);

        await vi.waitFor(() => expect(issueRequest).toHaveBeenCalled());
    });

    it('stops the save on a failed test and says the next click will store it anyway', async () => {
        fetch.mockImplementation(() => Promise.resolve({
            ok: false, json: () => Promise.resolve({ok: false, error: 'Sonarr unreachable.'}),
        }));

        const {issueRequest} = fireSaveConfirm();
        await vi.waitFor(() => {
            expect(document.getElementById('connection-modal-message').textContent).toContain('Save again');
        });

        expect(issueRequest).not.toHaveBeenCalled();
        expect(document.getElementById('connection-modal-message').textContent).toContain('Sonarr unreachable.');
    });

    /**
     * The override. A service that is simply not running yet is still a connection worth
     * storing, so the refusal happens once. The second click goes through untouched.
     */
    it('lets a second save through once the failure has been reported', async () => {
        fetch.mockImplementation(() => Promise.resolve({
            ok: false, json: () => Promise.resolve({ok: false, error: 'Sonarr unreachable.'}),
        }));

        fireSaveConfirm();
        await vi.waitFor(() => {
            expect(document.getElementById('connection-modal-message').textContent).toContain('Save again');
        });

        const second = fireSaveConfirm();
        expect(second.event.defaultPrevented).toBe(false);
    });

    /**
     * Turning Details to Keep from Detailed to Standard deletes what the connection kept, so the
     * save asks first with the count the server gives, and a No saves nothing.
     */
    it('asks before a save turns Detailed off, and saves nothing on a No', async () => {
        const urls = [];
        fetch.mockImplementation((url) => {
            urls.push(String(url));
            return Promise.resolve({
                ok: true,
                json: () => Promise.resolve(String(url).includes('details-rows')
                    ? {ok: true, rows: 1200, message: 'Saving deletes the 1,200 rows of keywords that TMDB keeps.'}
                    : {ok: true, message: 'TMDB reachable.'}),
            });
        });
        const name = document.querySelector('.connection-row-name');
        name.dataset.connType = 'themoviedb';
        name.dataset.connDetailsKept = 'detailed';
        name.click();
        document.querySelector('#connection-details-kept input').value = 'standard';
        confirmMock.confirmAsk.mockImplementationOnce(() => Promise.resolve({confirmed: false, checkboxChecked: false, inputValue: ''}));

        const declined = fireSaveConfirm();
        expect(declined.event.defaultPrevented).toBe(true);
        await vi.waitFor(() => expect(confirmMock.confirmAsk).toHaveBeenCalled());
        const [dialog] = confirmMock.confirmAsk.mock.calls.at(-1);
        expect(dialog.title).toBe('Keep Standard Details');
        expect(dialog.message).toBe('Saving deletes the 1,200 rows of keywords that TMDB keeps.');
        expect(urls.some((url) => url.includes('/settings/connections/details-rows?id='))).toBe(true);
        await Promise.resolve();
        expect(declined.issueRequest).not.toHaveBeenCalled();

        const accepted = fireSaveConfirm();
        await vi.waitFor(() => expect(accepted.issueRequest).toHaveBeenCalled());
        delete name.dataset.connDetailsKept;
    });

    it('saves a connection that stays Detailed without asking', async () => {
        fetch.mockImplementation(() => Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, message: 'TMDB reachable.'})}));
        const name = document.querySelector('.connection-row-name');
        name.dataset.connType = 'themoviedb';
        name.dataset.connDetailsKept = 'detailed';
        name.click();
        const asked = confirmMock.confirmAsk.mock.calls.length;

        const {issueRequest} = fireSaveConfirm();
        await vi.waitFor(() => expect(issueRequest).toHaveBeenCalled());
        expect(confirmMock.confirmAsk.mock.calls.length).toBe(asked);
        delete name.dataset.connDetailsKept;
    });

    /**
     * plex.tv refuses a second save once the first used the sign-in's grant, so Save stays
     * disabled until the first save answers, a click in between sends nothing, and a save that
     * fails gives the button back.
     */
    it('keeps Save disabled while a save waits, and enables it again when that save fails', async () => {
        fetch.mockImplementation(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true, message: 'Sonarr reachable.'}),
        }));
        const save = /** @type {HTMLButtonElement} */ (document.getElementById('save-connection-btn'));
        const form = document.getElementById('connection-form');
        const answer = (successful) => form.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {requestConfig: {path: '/settings/connections/upsert'}, successful, xhr: {status: successful ? 200 : 400, responseText: '{"ok":false,"error":"Refused."}'}},
        }));

        const first = fireSaveConfirm();
        await vi.waitFor(() => expect(first.issueRequest).toHaveBeenCalled());
        expect(save.disabled).toBe(true);

        const second = fireSaveConfirm();
        expect(second.event.defaultPrevented).toBe(true);
        await Promise.resolve();
        expect(second.issueRequest).not.toHaveBeenCalled();
        expect(save.disabled).toBe(true);

        answer(false);
        expect(save.disabled).toBe(false);

        const third = fireSaveConfirm();
        await vi.waitFor(() => expect(third.issueRequest).toHaveBeenCalled());
        expect(save.disabled).toBe(true);
        answer(true);
        expect(save.disabled).toBe(false);

        const halted = fireSaveConfirm();
        await vi.waitFor(() => expect(halted.issueRequest).toHaveBeenCalled());
        form.dispatchEvent(new CustomEvent('htmx:validation:halted', {bubbles: true, detail: {errors: []}}));
        expect(save.disabled).toBe(false);
    });

    /**
     * The dialog's commit gate reads the dialog again one tick after every click inside it, and
     * a save under way is not the gate's to enable.
     */
    it('keeps Save disabled while a save waits, after the dialog reads its fields again', async () => {
        let answerTest = () => {};
        fetch.mockImplementation(() => new Promise((resolve) => {
            answerTest = () => resolve({ok: false, json: () => Promise.resolve({ok: false, error: 'Sonarr unreachable.'})});
        }));
        const save = /** @type {HTMLButtonElement} */ (document.getElementById('save-connection-btn'));
        const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

        fireSaveConfirm();
        document.getElementById('connection-address').click();
        await tick();
        expect(save.disabled).toBe(true);

        answerTest();
        await vi.waitFor(() => {
            expect(document.getElementById('connection-modal-message').textContent).toContain('Save again');
        });
        expect(save.disabled).toBe(false);
        expect(save.hasAttribute('aria-busy')).toBe(false);
    });

    /** Editing any detail makes it a different claim, so the test runs again. */
    it('tests again when the details change after a failure', async () => {
        fetch.mockImplementation(() => Promise.resolve({
            ok: false, json: () => Promise.resolve({ok: false, error: 'Sonarr unreachable.'}),
        }));

        fireSaveConfirm();
        await vi.waitFor(() => {
            expect(document.getElementById('connection-modal-message').textContent).toContain('Save again');
        });

        document.getElementById('connection-address').value = 'nas.local';
        const second = fireSaveConfirm();

        expect(second.event.defaultPrevented).toBe(true);
    });

    it('ignores requests from other controls inside the same form', () => {
        const form = document.getElementById('connection-form');
        const event = new CustomEvent('htmx:confirm', {
            bubbles: true, cancelable: true,
            detail: {path: '/settings/connections/validate-web-url', issueRequest: vi.fn()},
        });
        form.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
    });
});

describe('path mappings name the service on both sides', () => {
    it('replaces "the other service" with the connection name', () => {
        document.querySelector('[data-manage-path-mappings]').click();

        expect(document.querySelector('[data-path-mapping-service]').textContent).toBe('Sonarr Main');
        expect(document.querySelector('[data-path-mapping-remote-heading]').textContent)
            .toBe('Path Sonarr Main reports');
    });

});

/**
 * Opening the dialog shows the stored rules and nothing else. A row filled in from the
 * service's folders looks exactly like a stored one, so suggestions wait for Detect mappings,
 * and the note says they are not saved.
 */
describe('path mappings are detected on request', () => {
    it('asks the service nothing and suggests nothing when the dialog opens', async () => {
        foldersFixture = {ok: true, remote_folders: ['/srv/library/media/Videos/Anime'], local_paths: ['Z:/Videos/Anime']};
        const fetchMock = /** @type {*} */ (globalThis.fetch);
        document.querySelector('[data-manage-path-mappings]').click();
        await Promise.resolve();

        expect(fetchMock.mock.calls.some((call) => String(call[0]).startsWith('/settings/connections/path-mappings/folders')))
            .toBe(false);
        expect(document.querySelectorAll('.path-mapping-row[data-mapping-seeded="1"]').length).toBe(0);
        expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(true);
    });

    it('marks a detected rule as a suggestion and says it is not saved', async () => {
        foldersFixture = {ok: true, remote_folders: ['/srv/library/media/Videos/Anime'], local_paths: ['Z:/Videos/Anime']};
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('detect-connection-path-mappings').click();

        await vi.waitFor(() => {
            expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(false);
        });
        const seeded = document.querySelectorAll('.path-mapping-row[data-mapping-seeded="1"]');
        expect(seeded.length).toBe(1);
        expect(seeded[0].querySelector('input[name="local[]"]').value).toBe('Z:');
        const note = document.getElementById('path-mapping-discovery-note').textContent;
        expect(note).toContain('The suggested rule below is not saved yet.');
        expect(note).not.toContain('already cover');
    });

    it('says none of the folders matches when nothing here looks like them', async () => {
        foldersFixture = {ok: true, remote_folders: ['/srv/a', '/srv/b'], local_paths: ['Z:/Videos/Anime']};
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('detect-connection-path-mappings').click();

        await vi.waitFor(() => {
            expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(false);
        });
        expect(document.getElementById('path-mapping-discovery-note').textContent)
            .toContain('none of them matches a library path here');
    });
});

/**
 * The local half leads the row.
 *
 * Storage is unchanged. `remote[]` and `local[]` still post in row order and still pair
 * by index. So the only thing that could break this is the DOM order, which is exactly
 * what the swap changed and exactly what nothing else asserts.
 */
/**
 * The local half lists the library folders in Tabularr's own menu, where a datalist drew the
 * browser's, and still takes a path typed by hand.
 */
describe('the local half of a mapping row', () => {
    it('lists the folders the server names and posts a typed path, tidied', async () => {
        foldersFixture = {ok: true, remote_folders: [], local_paths: ['Z:', 'Z:/Videos']};
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('detect-connection-path-mappings').click();
        const row = document.querySelector('.path-mapping-row');
        const field = row.querySelector('.path-mapping-local .combobox-input');
        expect(document.querySelector('datalist')).toBeNull();
        expect(field.hasAttribute('list')).toBe(false);

        await vi.waitFor(() => {
            field.focus();
            field.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
            expect([...row.querySelectorAll('.combobox-option')].map((option) => option.textContent.trim())).toEqual(['Z:', 'Z:/Videos']);
        });

        field.value = ['Y:', 'Shows', ''].join(String.fromCharCode(92));
        field.dispatchEvent(new Event('input', {bubbles: true}));
        field.dispatchEvent(new FocusEvent('blur'));
        field.dispatchEvent(new FocusEvent('focusout', {bubbles: true}));
        expect(row.querySelector('input[name="local[]"]').value).toBe('Y:/Shows');
        expect(row.querySelector('.path-mapping-remove').disabled).toBe(false);
    });
});

describe('the local half of a mapping row with nothing to suggest', () => {
    it('says so in its open list, rather than open an empty strip', () => {
        document.querySelector('[data-manage-path-mappings]').click();
        const row = document.querySelector('.path-mapping-row');
        const field = row.querySelector('.path-mapping-local .combobox-input');

        field.focus();
        field.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));

        expect(row.querySelector('.combobox-option')).toBeNull();
        expect(row.querySelector('.combobox-menu__empty')?.textContent).toBe('Tabularr has no folder to suggest yet, so type the folder it uses.');
    });
});

describe('mapping rows put the local path first', () => {
    it('renders local, then the reported path, then remove', () => {
        document.querySelector('[data-manage-path-mappings]').click();

        const inputs = [...document.querySelectorAll('.path-mapping-row input[name]')];
        expect(inputs.map((input) => input.name)).toEqual(['local[]', 'remote[]']);
    });

    it('keeps remote[] and local[] paired by index across several rows', () => {
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('add-connection-path-mapping').click();

        const locals = [...document.querySelectorAll('input[name="local[]"]')];
        const remotes = [...document.querySelectorAll('input[name="remote[]"]')];
        locals[0].value = 'Z:';
        remotes[0].value = '/media/one';
        locals[1].value = 'V:';
        remotes[1].value = '/media/two';

        const posted = new FormData(document.getElementById('connection-path-mapping-form'));
        expect(posted.getAll('local[]')).toEqual(['Z:', 'V:']);
        expect(posted.getAll('remote[]')).toEqual(['/media/one', '/media/two']);
    });
});

/**
 * A seeded rule has to be a rule that WORKS.
 *
 * `PathMapper` does prefix replacement, so a seeded pair is only correct when both halves
 * are trimmed by the same shared tail. Pairing the full reported folder with the trimmed
 * local mount reads perfectly well in the dialog and translates every file to a path that
 * names nothing. No error, no match, and the remote half rendered read-only as though the
 * service had vouched for the whole pairing.
 */
describe('seeding a mapping from a reported folder', () => {
    /** @param {*} folders */
    async function openWithDiscovery(folders) {
        foldersFixture = {ok: true, ...folders};
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('detect-connection-path-mappings').click();
        await vi.waitFor(() => {
            expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(false);
        });
    }

    /** @returns {Array<{local: string, remote: string}>} */
    function renderedRows() {
        return [...document.querySelectorAll('.path-mapping-row')].map((row) => ({
            local: row.querySelector('input[name="local[]"]').value,
            remote: row.querySelector('input[name="remote[]"]').value,
        }));
    }

    it('trims the shared tail off BOTH halves, so the rule translates to a real path', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Videos/Anime'],
            local_paths: ['Z:/Videos/Anime'],
        });

        expect(renderedRows()).toEqual([{local: 'Z:', remote: '/srv/library/media'}]);

        // The property that matters, stated the way PathMapper reads it: the rule has to
        // carry a file under the reported folder to where that file actually is.
        const {local, remote} = renderedRows()[0];
        const file = '/srv/library/media/Videos/Anime/Show/e.mkv';
        expect(file.replace(remote, local)).toBe('Z:/Videos/Anime/Show/e.mkv');
    });

    it('keeps the root when the local half is POSIX-rooted', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Videos/Anime'],
            local_paths: ['/mnt/media/Videos/Anime'],
        });

        // Splitting an absolute path without accounting for its leading "" segment is off
        // by one, which silently produced no suggestion at all on every Linux install.
        expect(renderedRows()).toEqual([{local: '/mnt', remote: '/srv/library'}]);
    });

    it('keeps both slashes of a UNC root', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Videos/German'],
            local_paths: ['//RaiDrive-Administrator/share/Videos/German'],
        });

        // A leading "//" is a UNC root, not a doubled separator: counting it as two empty
        // segments trims two too many and leaves "/". A rule pointing at the filesystem
        // root of whatever machine reads it.
        expect(renderedRows()).toEqual([
            {local: '//RaiDrive-Administrator/share', remote: '/srv/library/media'},
        ]);
    });

    it('matches the longest shared tail, even where a segment name repeats across it', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Videos/German'],
            local_paths: ['//RaiDrive-Administrator/media/Videos/German'],
        });

        // Four segments match here, not two: the local "media" lines up with the third
        // remote "media". A shallower mount would also translate correctly, but the
        // deepest match is the one that states the mount rather than a folder under it.
        const {local, remote} = renderedRows()[0];
        expect(local).toBe('//RaiDrive-Administrator');
        expect('/srv/library/media/Videos/German/x.mkv'.replace(remote, local))
            .toBe('//RaiDrive-Administrator/media/Videos/German/x.mkv');
    });

    it('pairs the two in full when the local path IS the shared tail', async () => {
        // The ordinary Docker case: /movies here against /data/movies there. Trimming
        // would leave nothing on the left to state a rule with.
        await openWithDiscovery({remote_folders: ['/data/movies'], local_paths: ['/movies']});

        expect(renderedRows()).toEqual([{local: '/movies', remote: '/data/movies'}]);
    });

    it('seeds ONE row for many folders under a mount it has already suggested', async () => {
        await openWithDiscovery({
            remote_folders: [
                '/srv/library/media/Videos/Anime',
                '/srv/library/media/Videos/Movies',
                '/srv/library/media/Videos/Series',
            ],
            local_paths: ['Z:/Videos/Anime', 'Z:/Videos/Movies', 'Z:/Videos/Series'],
        });

        expect(renderedRows()).toEqual([{local: 'Z:', remote: '/srv/library/media'}]);
    });

    it('leaves a trimmed mount editable, and locks only a verbatim reported folder', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Videos/Anime'],
            local_paths: ['Z:/Videos/Anime'],
        });

        // "/srv/library/media" is this app's inference from a shared tail, not a string
        // the service handed over. So it must not wear the read-only "reported" styling.
        expect(document.querySelector('input[name="remote[]"]').readOnly).toBe(false);
    });

    it('seeds nothing when both sides already name the folder identically', async () => {
        // A production Sonarr: this app's library paths ARE the paths the service
        // reports. A rule saying "/srv/library/media/Series/KIDS is
        // /srv/library/media/Series/KIDS" translates nothing, and nineteen of them is a
        // dialog full of rows that do no work.
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Series/KIDS', '/srv/library/media/Series/ANIME'],
            local_paths: ['/srv/library/media/Series/KIDS', '/srv/library/media/Series/ANIME'],
        });

        expect(renderedRows().filter((row) => row.remote !== '')).toEqual([]);
        expect(document.getElementById('path-mapping-deferred').hidden).toBe(true);
        expect(document.getElementById('path-mapping-discovery-note').textContent)
            .toContain('No mapping is needed');
        expect(document.querySelector('#path-mapping-discovery-note strong')?.textContent)
            .toBe('No mapping is needed.');
    });

    it('does not credit rules that do not exist when only some folders line up', async () => {
        // A production Sonarr: 18 folders named identically, 1 nothing here matches.
        // No rule was configured or seeded, so "your rules below already cover them" is a
        // claim about an empty dialog, and it contradicts the deferred line under it.
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Series/KIDS', '/srv/library/media/Books/Audio'],
            local_paths: ['/srv/library/media/Series/KIDS'],
        });

        const note = document.getElementById('path-mapping-discovery-note').textContent;
        expect(note).toContain('already reads 1 of them under the same names');
        expect(note).not.toContain('your rules below');
        expect(document.getElementById('path-mapping-deferred').hidden).toBe(false);
    });

    it('defers a folder nothing here looks like, rather than inventing a pairing', async () => {
        await openWithDiscovery({
            remote_folders: ['/srv/library/media/Books/Audio'],
            local_paths: ['Z:/Videos/Anime'],
        });

        expect(document.getElementById('path-mapping-deferred').hidden).toBe(false);
        expect(renderedRows().every((row) => row.remote === '')).toBe(true);
    });

    it('counts only the rows still missing a local half', async () => {
        // The rule goes in through the row, which is what classification reads. Setting the
        // stored-rules fixture here is too late, because the page loaded them at init, and
        // the old version of this test passed on a note that credited rules that did not exist.
        foldersFixture = {ok: true, remote_folders: ['/srv/library/media'], local_paths: ['Z:/Videos/Anime']};
        document.querySelector('[data-manage-path-mappings]').click();
        const row = document.querySelector('.path-mapping-row');
        row.querySelector('input[name="local[]"]').value = 'Z:';
        row.querySelector('input[name="remote[]"]').value = '/srv/library/media';
        document.getElementById('detect-connection-path-mappings').click();
        await vi.waitFor(() => {
            expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(false);
        });

        // The rule already covers the reported folder; nothing needs pairing, and saying
        // "1 needs a local path below" under a filled-in dialog is simply wrong.
        expect(document.getElementById('path-mapping-discovery-note').textContent)
            .toContain('already cover');
    });

    it('says so when the folders request fails, instead of rendering nothing', async () => {
        foldersFixture = {ok: false, error: 'Connection not found.'};
        document.querySelector('[data-manage-path-mappings]').click();
        document.getElementById('detect-connection-path-mappings').click();

        await vi.waitFor(() => {
            expect(document.getElementById('path-mapping-discovery-note').hidden).toBe(false);
        });
        // A failed request and a service with genuinely no folders are different things
        // to be told; an empty note renders as neither.
        expect(document.getElementById('path-mapping-discovery-note').textContent)
            .toContain('Connection not found.');
    });
});

/**
 * "Test Mappings". The three verdicts.
 *
 * The report used to have one source of evidence and so two answers, and the middle case
 * (a rule that translates correctly to a folder nothing here indexes) had to borrow the
 * vocabulary of the failing one: a Sonarr whose nineteen series folders all resolve
 * perfectly read "0 of 19 folders resolve to files here (0 files in total)". These fix
 * each group's wording in place, because the wording IS the feature.
 */
describe('the mapping report separates "not indexed" from "not there"', () => {
    /** @param {*} payload */
    function reportWith(payload) {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ok: true, ...payload}),
        })));
        document.getElementById('path-mapping-connection-key').value = 'sonarr_main';
        document.getElementById('test-connection-path-mappings').click();

        return vi.waitFor(() => {
            const lines = [...document.querySelectorAll('.path-mapping-report-line')];
            expect(lines.length).toBeGreaterThan(0);
            return lines;
        });
    }

    it('states that rules reach every reported folder when none of them is indexed', async () => {
        const lines = await reportWith({
            rules: [{remote: '/srv/library/media', local: 'Z:', files: 0, on_disk: true, unreachable: '', matches_a_reported_folder: true}],
            roots: [
                {remote: '/srv/library/media/Series/ANIME', files: 0, on_disk: true, candidates: []},
                {remote: '/srv/library/media/Series/KIDS', files: 0, on_disk: true, candidates: []},
            ],
            roots_available: true,
            roots_error: '',
            total_matched: 0,
        });

        const text = lines.map((line) => line.textContent).join(' | ');
        expect(text).toContain('Your rules reach all 2 reported folders on this machine');
        // The old report's two tells, both of them a measurement of nothing.
        expect(text).not.toContain('0 of 2');
        expect(text).not.toContain('0 files');
        expect(lines.some((line) => line.classList.contains('path-mapping-report-line--warn'))).toBe(false);
    });

    it('counts the three groups separately and never prints a zero group', async () => {
        const lines = await reportWith({
            rules: [],
            roots: [
                {remote: '/media/movies', files: 942, on_disk: true, candidates: []},
                {remote: '/media/anime', files: 0, on_disk: true, candidates: []},
                {remote: '/media/gone', files: 0, on_disk: false, candidates: []},
            ],
            roots_available: true,
            roots_error: '',
            total_matched: 942,
        });

        const text = lines.map((line) => line.textContent).join(' | ');
        expect(text).toContain('3 folders reported: 1 with indexed files (942 files)');
        expect(text).toContain('1 your rules reach on disk but nothing here indexes');
        expect(text).toContain('1 this machine does not have');
        expect(text).toContain('Not on this machine, which is expected for folders you never intend to index:');
        expect([...document.querySelectorAll('.path-mapping-report-paths li')].map((item) => item.textContent))
            .toEqual(['/media/gone']);
    });

    it('lists every missing folder on its own line rather than in a sentence', async () => {
        const roots = Array.from({length: 9}, (_, i) => ({remote: '/media/Videos/Lang' + i, files: 0, on_disk: false, candidates: []}));
        await reportWith({rules: [], roots, roots_available: true, roots_error: '', total_matched: 0});

        const items = [...document.querySelectorAll('.path-mapping-report-paths li code')].map((code) => code.textContent);
        expect(items).toEqual(roots.map((root) => root.remote));
        expect(document.getElementById('path-mapping-report').textContent).not.toContain('more');
    });

    it('warns only for a rule that reaches neither the index nor the disk, and says why', async () => {
        const lines = await reportWith({
            rules: [
                {remote: '/media', local: 'Z:', files: 0, on_disk: true, unreachable: '', matches_a_reported_folder: true},
                {remote: '/media', local: 'Q:/Typo', files: 0, on_disk: false, unreachable: 'Drive Q: is not visible to Tabularr at all.', matches_a_reported_folder: true},
            ],
            roots: [],
            roots_available: true,
            roots_error: '',
            total_matched: 0,
        });

        expect(lines[0].textContent).toBe('Z: ↔ /media. No indexed files, but that folder exists on this machine');
        expect(lines[0].classList.contains('path-mapping-report-line--warn')).toBe(false);
        expect(lines[1].textContent).toContain('This machine has no folder there');
        expect(lines[1].textContent).toContain('Drive Q: is not visible');
        expect(lines[1].classList.contains('path-mapping-report-line--warn')).toBe(true);
    });

    it('names the right-hand path when a rule matches no reported folder', async () => {
        const lines = await reportWith({
            rules: [{remote: '/wrong', local: 'Z:', files: 942, on_disk: true, unreachable: '', matches_a_reported_folder: false}],
            roots: [{remote: '/media', files: 0, on_disk: false, candidates: []}],
            roots_available: true,
            roots_error: '',
            total_matched: 0,
        });

        expect(lines[0].textContent).toContain('No folder this connection reports starts with the right-hand path');
        expect(lines[0].classList.contains('path-mapping-report-line--warn')).toBe(true);
    });
});


it('hides Base URL Path for Plex and gives every other service its own example', () => {
    const card = document.querySelector('.connection-row-name');
    const row = document.getElementById('connection-base-url-row');
    const field = /** @type {HTMLInputElement} */ (document.getElementById('connection-base-url'));
    const example = document.querySelector('[data-connection-base-path-example]');

    card.dataset.connType = 'plex';
    card.click();
    expect(row.hidden).toBe(true);
    expect(field.disabled).toBe(true);
    expect(example.textContent).toBe('');

    card.dataset.connType = 'sonarr';
    card.click();
    expect(row.hidden).toBe(false);
    expect(field.disabled).toBe(false);
    expect(example.textContent).toBe('http://host:8989/sonarr');

    card.dataset.connType = 'jellyfin';
    card.click();
    expect(example.textContent).toBe('http://host:8096/jellyfin');
});

/**
 * A new media server joins no library path by itself, so its save turns the dialog to a
 * Library paths step that checks the paths its folders hold.
 */
describe('the Library Paths step of a new media server', () => {
    /** @type {*} */
    let libraryPathsAnswer;
    /** @type {{ok: boolean, text: string}} */
    let addAnswer;

    beforeEach(() => {
        libraryPathsAnswer = {
            ok: true,
            id: 'plex_new',
            paths: [
                {path: '/media/Videos', state: 'holds part', reason: '', library: 'Films'},
                {path: '/media/Movies', state: 'holds', reason: '', library: 'Films'},
                {path: '/media/Music', state: 'holds none', reason: '', library: 'Music'},
            ],
        };
        addAnswer = {ok: true, text: '<article class="connection-row" data-connection-id="plex_new"></article>'};
        const base = fetch.getMockImplementation();
        fetch.mockImplementation((url, init) => {
            if (url === '/settings/connections/library-paths') {
                return Promise.resolve({ok: true, json: () => Promise.resolve(libraryPathsAnswer)});
            }
            if (url === '/settings/connections/library-paths/add') {
                return Promise.resolve({ok: addAnswer.ok, text: () => Promise.resolve(addAnswer.text), headers: new Headers(addAnswer.headers || {})});
            }
            return base(url, init);
        });
        document.getElementById('add-connection-btn').click();
    });

    /**
     * Settles the dialog's save as htmx does: the upsert's `HX-Trigger` first, when it names
     * the step, then the form's `htmx:afterRequest`.
     *
     * @param {string} stepKey the id the trigger names, or "" when the save names none
     */
    function settleSave(stepKey) {
        const form = /** @type {HTMLElement} */ (document.getElementById('connection-form'));
        if (stepKey !== '') {
            form.dispatchEvent(new CustomEvent('connection-library-paths', {bubbles: true, detail: {id: stepKey}}));
        }
        const event = new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {successful: true, requestConfig: {path: '/settings/connections/upsert'}, elt: form},
        });
        registeredActions.get('connections.settle-form')(form, event);
    }

    /** @returns {HTMLInputElement[]} */
    function boxes() {
        return Array.from(document.querySelectorAll('#connection-library-paths input[name="paths[]"]'));
    }

    /** @returns {Array<[string, boolean, string, string]>} each card's path, checked state, meta and library */
    function cards() {
        return boxes().map((box) => {
            const card = /** @type {HTMLElement} */ (box.closest('.choice-card'));
            return [
                card.querySelector('.choice-card__title').textContent,
                box.checked,
                card.querySelector('.choice-card__meta').textContent,
                card.querySelector('.choice-card__desc').textContent,
            ];
        });
    }

    it('turns the dialog to the step and checks the paths the server holds or holds part of', async () => {
        settleSave('plex_new');

        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        expect(document.getElementById('connection-modal').hidden).toBe(false);
        expect(document.getElementById('connection-modal-title').textContent).toBe('Which of your libraries does this server also have?');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-library-paths-scans]')).hidden).toBe(true);
        expect(document.getElementById('connection-library-paths-status').hidden).toBe(true);
        expect(document.getElementById('connection-form').hidden).toBe(true);
        expect(document.getElementById('save-connection-btn').hidden).toBe(true);
        expect(document.getElementById('connection-library-paths-step').hidden).toBe(false);
        expect(document.getElementById('connection-library-paths-add').hidden).toBe(false);
        expect(cards()).toEqual([
            ['/media/Videos', true, 'Partly found', 'Films'],
            ['/media/Movies', true, 'Found', 'Films'],
            ['/media/Music', false, 'Not found', 'Music'],
        ]);
        const asked = fetch.mock.calls.find(([url]) => url === '/settings/connections/library-paths');
        expect(asked[1].body.get('id')).toBe('plex_new');
    });

    it('says what a save started, from the event the answer carries', async () => {
        const {toast} = await import('app/toast');
        const success = vi.spyOn(toast, 'success').mockImplementation(() => {});
        document.getElementById('connection-form').dispatchEvent(new CustomEvent('connection-saved', {detail: {message: 'TMDB is added.'}}));

        expect(success).toHaveBeenCalledWith('TMDB is added.', {placement: 'stack'});
        success.mockRestore();
    });

    it('says what Add started', async () => {
        const {toast} = await import('app/toast');
        const success = vi.spyOn(toast, 'success').mockImplementation(() => {});
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        addAnswer.headers = {'HX-Trigger': JSON.stringify({'connection-saved': {message: 'Plex is added.'}})};

        document.getElementById('connection-library-paths-add').click();

        await vi.waitFor(() => expect(success).toHaveBeenCalledWith('Plex is added.', {placement: 'stack'}));
        success.mockRestore();
    });

    it('closes the dialog on a save that names no step, as an edit or another role does', () => {
        settleSave('');

        expect(closeModalMock).toHaveBeenCalledWith(document.getElementById('connection-modal'));
        expect(document.getElementById('connection-library-paths-step').hidden).toBe(true);
        expect(fetch.mock.calls.some(([url]) => String(url).startsWith('/settings/connections/library-paths'))).toBe(false);
    });

    it('lists every path of a server that cannot be reached with nothing checked, and says why', async () => {
        libraryPathsAnswer.paths = libraryPathsAnswer.paths.map((entry) => ({...entry, state: 'unknown', reason: 'Plex could not be reached.'}));

        settleSave('plex_new');

        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        expect(boxes().every((box) => !box.checked)).toBe(true);
        expect(document.querySelector('[data-folder-state="unknown"]').dataset.tooltip).toBe('Plex could not be reached.');
        expect(document.getElementById('connection-library-paths-status').textContent)
            .toBe('This server did not answer, so no folder is checked.');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('connection-library-paths-add')).disabled).toBe(true);
    });

    it('says a server that has none of the folders usually sees them under another path', async () => {
        libraryPathsAnswer.paths = libraryPathsAnswer.paths.map((entry) => ({...entry, state: 'holds none'}));

        settleSave('plex_new');

        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        expect(boxes().every((box) => !box.checked)).toBe(true);
        expect(document.getElementById('connection-library-paths-status').textContent)
            .toBe("This server has none of these folders, usually because it sees them under another path, such as /data/movies inside Docker. Map that path with Manage Path Mappings in the connection's menu.");
    });

    it('says the server is asked to scan only while Scan Requests is on', async () => {
        document.querySelector('#connection-scan-requests input[name="scan_requests"]').value = 'app';

        settleSave('plex_new');

        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-library-paths-scans]')).hidden).toBe(false);
    });

    it('offers Add Only while a path is checked', async () => {
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        const add = /** @type {HTMLButtonElement} */ (document.getElementById('connection-library-paths-add'));
        expect(add.disabled).toBe(false);

        boxes().forEach((box) => {
            box.checked = false;
            box.dispatchEvent(new Event('change', {bubbles: true}));
        });

        expect(add.disabled).toBe(true);
    });

    it('Add posts exactly the checked paths, swaps in the list and closes the dialog', async () => {
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));
        boxes()[0].checked = false;
        boxes()[2].checked = true;

        document.getElementById('connection-library-paths-add').click();

        await vi.waitFor(() => expect(closeModalMock).toHaveBeenCalled());
        const call = fetch.mock.calls.find(([url]) => url === '/settings/connections/library-paths/add');
        expect(call[1].body.get('id')).toBe('plex_new');
        expect(call[1].body.getAll('paths[]')).toEqual(['/media/Movies', '/media/Music']);
        expect(document.querySelector('#connection-list .connection-row').dataset.connectionId).toBe('plex_new');
    });

    it('keeps the step open with the server sentence when Add is refused', async () => {
        addAnswer = {ok: false, text: JSON.stringify({ok: false, error: 'This library path is no longer configured: /media/Music.'})};
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));

        document.getElementById('connection-library-paths-add').click();

        await vi.waitFor(() => expect(document.getElementById('connection-modal-message').textContent)
            .toBe('This library path is no longer configured: /media/Music.'));
        expect(closeModalMock).not.toHaveBeenCalled();
        expect(document.querySelector('#connection-list .connection-row').dataset.connectionId).toBe('sonarr_main');
    });

    it('Skip closes the dialog and posts nothing', async () => {
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));

        document.getElementById('connection-library-paths-skip').click();

        expect(closeModalMock).toHaveBeenCalledWith(document.getElementById('connection-modal'));
        expect(fetch.mock.calls.some(([url]) => url === '/settings/connections/library-paths/add')).toBe(false);
    });

    it('opens on the kinds again the next time a connection is added', async () => {
        settleSave('plex_new');
        await vi.waitFor(() => expect(boxes()).toHaveLength(3));

        document.getElementById('add-connection-btn').click();

        expect(document.getElementById('connection-modal-title').textContent).toBe('Add Connection');
        expect(document.getElementById('connection-kind-picker').hidden).toBe(false);
        expect(document.getElementById('connection-form').hidden).toBe(true);
        expect(document.getElementById('save-connection-btn').hidden).toBe(true);
        expect(document.getElementById('connection-library-paths-step').hidden).toBe(true);
        expect(document.getElementById('connection-library-paths-skip').hidden).toBe(true);
        expect(boxes()).toHaveLength(0);
    });

    it('closes the dialog when there is no library path to offer', async () => {
        libraryPathsAnswer.paths = [];

        settleSave('plex_new');

        await vi.waitFor(() => expect(closeModalMock).toHaveBeenCalledWith(document.getElementById('connection-modal')));
    });
});
