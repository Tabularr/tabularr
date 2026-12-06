/**
 * The guided setup's page: a step's unsaved changes show on its rail entry and the foot,
 * leaving asks first, a first run's commit saves then moves on, Save writes the step, and
 * Start Scan queues the first scan before it moves on.
 *
 * Mirrors: web/assets/js/app/setup.js
 */

import {readFileSync} from 'node:fs';

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const confirmDialog = vi.fn();
const postForm = vi.fn();
const toastError = vi.fn();
const toastSuccess = vi.fn();
/** The handlers the module registered for the live connection opening, which it does once as it loads. */
const streamOpenHandlers = vi.hoisted(() => []);

vi.mock('app/confirm', () => ({confirmDialog: (...args) => confirmDialog(...args)}));
vi.mock('app/csrf', () => ({postForm: (...args) => postForm(...args)}));
vi.mock('app/mercure-stream', () => ({onMercureOpen: (handler) => {
    streamOpenHandlers.push(handler);
    return () => {};
}}));
vi.mock('app/toast', () => ({toast: {error: (...args) => toastError(...args), success: (...args) => toastSuccess(...args)}}));

import {installActionDelegation} from 'app/actions';
import {isolate} from 'app/core';
import {initSetupPage, raiseTopbarRefresh, setupHasUnsavedChanges, TOPBAR_PAGES_EVENT} from 'app/setup';
import {SETUP_STREAM_OPEN_EVENT} from 'app/setup-events';

installActionDelegation();

const realLocation = window.location;

/** jsdom refuses real navigation, so window.location is replaced with a recording stub. */
function stubLocation() {
    const assign = vi.fn();
    Object.defineProperty(window, 'location', {
        configurable: true,
        writable: true,
        value: {assign, replace: assign, reload: vi.fn(), href: 'http://localhost/setup/welcome'},
    });
    return assign;
}

/** @param {{firstRun: boolean, proposed?: boolean, unset?: boolean}} options */
function renderWelcome({firstRun, proposed = false, unset = false}) {
    const foot = firstRun
        ? '<button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/connections?run=first">Start Setup</button>'
        : '<span class="setup-unsaved" data-setup-unsaved hidden>Unsaved changes</span>'
            + '<a id="next" href="/setup/connections" data-setup-leave>Next</a>'
            + `<button type="button" id="save" data-action="setup.save" data-next-url="/setup/security"${unset ? ' data-setup-unset' : ''} disabled>Save</button>`;
    document.body.innerHTML = `
        <div class="setup-page" data-setup-page>
            <nav class="setup-rail">
                <a class="setup-rail__step is-done is-active" href="/setup/welcome" data-setup-leave>
                    <span class="setup-rail__state">Theme: Light</span>
                </a>
                <a id="rail-summary" class="setup-rail__step" href="/setup" data-setup-leave>Summary</a>
            </nav>
            <form data-setup-form data-save-url="/settings/general/save"${proposed ? ' data-setup-baseline=""' : ''}>
                <input type="radio" id="light" name="general.theme" value="light" checked data-action-change="setup.preview-theme">
                <input type="radio" id="dark" name="general.theme" value="dark" data-action-change="setup.preview-theme">
                <p><a id="general-link" href="/settings/general#appearance">Settings → General</a> keeps it too.</p>
            </form>
            <div class="setup-page__foot">${foot}</div>
        </div>`;
    initSetupPage();
}

/** @param {string} id */
function pick(id) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById(id));
    input.checked = true;
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/** The status lines a settings page's save answers with, both with a 200. */
const SAVED = '<div class="inline-status inline-status--success inline-status--fade">Settings saved.</div>';
const REFUSED = '<div class="inline-status inline-status--error">Could not write the setting.</div>';

/** @param {string} body */
const answer = (body) => ({ok: true, text: async () => body});

describe('the setup page', () => {
    let assign;

    beforeEach(() => {
        assign = stubLocation();
        confirmDialog.mockReset();
        postForm.mockReset();
        toastError.mockReset();
        document.documentElement.setAttribute('data-theme', 'light');
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('marks the step unsaved on its rail entry and the foot until the pick goes back', () => {
        renderWelcome({firstRun: false});
        const entry = document.querySelector('.setup-rail__step.is-active');

        pick('dark');

        expect(setupHasUnsavedChanges()).toBe(true);
        expect(entry.classList.contains('is-unsaved')).toBe(true);
        expect(entry.querySelector('.setup-rail__state').textContent).toBe('Unsaved changes');
        expect(document.querySelector('[data-setup-unsaved]').hidden).toBe(false);
        expect(document.getElementById('save').disabled).toBe(false);

        pick('light');

        expect(setupHasUnsavedChanges()).toBe(false);
        expect(entry.classList.contains('is-unsaved')).toBe(false);
        expect(entry.querySelector('.setup-rail__state').textContent).toBe('Theme: Light');
        expect(document.getElementById('save').disabled).toBe(true);
    });

    it('shows a picked theme on the whole page at once', () => {
        renderWelcome({firstRun: false});

        pick('dark');

        expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
    });

    it('moves between steps without asking or saving while nothing changed', async () => {
        renderWelcome({firstRun: false});

        const click = new MouseEvent('click', {bubbles: true, cancelable: true});
        document.getElementById('next').dispatchEvent(click);
        await flush();

        expect(click.defaultPrevented).toBe(false);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(postForm).not.toHaveBeenCalled();
    });

    it('saves through the settings page save on Save, then moves on to the next step that is not set up', async () => {
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue(answer(SAVED));

        document.getElementById('save').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        const [url, fields] = postForm.mock.calls[0];
        expect(url).toBe('/settings/general/save');
        expect(fields.get('general.theme')).toBe('dark');
        expect(assign).toHaveBeenCalledWith('/setup/security');
        expect(setupHasUnsavedChanges()).toBe(false);
    });

    it('offers Save on a step that is not set up while nothing changed, and Save marks it and moves on', async () => {
        renderWelcome({firstRun: false, unset: true});
        const save = /** @type {HTMLButtonElement} */ (document.getElementById('save'));

        expect(save.disabled).toBe(false);
        expect(document.querySelector('[data-setup-unsaved]').hidden).toBe(true);
        pick('dark');
        pick('light');
        expect(save.disabled).toBe(false);

        /** @type {HTMLElement} */ (document.querySelector('[data-setup-page]')).dataset.setupStep = 'welcome';
        postForm.mockResolvedValue({ok: true, json: async () => ({ok: true})});
        save.click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(postForm.mock.calls[0][0]).toBe('/setup/welcome/saved');
        expect(assign).toHaveBeenCalledWith('/setup/security');
    });

    it('keeps Save off on a step that is set up while nothing changed', () => {
        renderWelcome({firstRun: false});

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('save')).disabled).toBe(true);
    });

    it('shows on the next page what the save queued, once', async () => {
        const message = 'TMDB is added, and Get Latest from TMDB is queued to fetch every movie and series.';
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue({...answer(SAVED), headers: new Headers({'HX-Trigger': JSON.stringify({'connection-saved': {message}})})});

        document.getElementById('save').click();
        await flush();
        expect(toastSuccess).not.toHaveBeenCalled();

        renderWelcome({firstRun: false});
        renderWelcome({firstRun: false});
        expect(toastSuccess.mock.calls).toEqual([[message, {placement: 'stack'}]]);
    });

    it('keeps the change and says so when the save is refused', async () => {
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue({ok: false});

        document.getElementById('save').click();
        await flush();

        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledTimes(1);
        expect(setupHasUnsavedChanges()).toBe(true);
        expect(document.getElementById('save').disabled).toBe(false);
    });

    it('shows the reason a refused save names', async () => {
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue({ok: false, json: async () => ({ok: false, error: 'Choose the folder for Music.'})});

        document.getElementById('save').click();
        await flush();

        expect(toastError).toHaveBeenCalledWith('Choose the folder for Music.');
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('takes fields drawn again as saved, and keeps the other changes of their form', () => {
        document.body.innerHTML = `
            <div data-setup-page data-first-run="0">
                <form data-setup-form data-save-url="/setup/connections/save">
                    <div id="row"></div>
                    <input type="hidden" name="provider[thetvdb]" value="0"><input type="checkbox" id="tvdb" name="provider[thetvdb]" value="1" checked>
                    <input id="language" name="language" value="en">
                </form>
            </div>`;
        initSetupPage();
        const form = document.querySelector('form');
        const drawTmdb = () => {
            document.getElementById('row').innerHTML = '<input type="hidden" name="provider[themoviedb]" value="0"><input type="checkbox" name="provider[themoviedb]" value="1" checked>';
            form.dispatchEvent(new CustomEvent('setup-fields-drawn', {bubbles: true, detail: {names: ['provider[themoviedb]']}}));
        };

        drawTmdb();
        expect(setupHasUnsavedChanges()).toBe(false);

        document.getElementById('tvdb').click();
        expect(setupHasUnsavedChanges()).toBe(true);
        drawTmdb();
        expect(setupHasUnsavedChanges()).toBe(true);
        document.getElementById('tvdb').click();
        expect(setupHasUnsavedChanges()).toBe(false);

        type('language', 'fr');
        drawTmdb();
        expect(setupHasUnsavedChanges()).toBe(true);
        type('language', 'en');
        expect(setupHasUnsavedChanges()).toBe(false);
        document.querySelector('[name="provider[themoviedb]"][type="checkbox"]').click();
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('counts proposals as unsaved when the step names what the settings hold', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <form data-setup-form data-save-url="/setup/libraries/create" data-setup-baseline="">
                    <input type="checkbox" name="library[]" value="{}" checked>
                </form>
                <button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/security?run=first">Add 1 Library</button>
            </div>`;
        initSetupPage();
        postForm.mockResolvedValue(answer('{"ok":true,"created":1}'));

        expect(setupHasUnsavedChanges()).toBe(true);

        document.getElementById('commit').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(postForm.mock.calls[0][0]).toBe('/setup/libraries/create');
        expect(assign).toHaveBeenCalledWith('/setup/security?run=first');
    });

    it('posts a commit once however often it is pressed, and takes another press after a refusal', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <form data-setup-form data-save-url="/setup/libraries/create" data-setup-baseline="">
                    <input type="checkbox" name="library[]" value="{}" checked>
                </form>
                <button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/security?run=first">Add 1 Library</button>
            </div>`;
        initSetupPage();
        const commit = /** @type {HTMLButtonElement} */ (document.getElementById('commit'));
        postForm.mockRejectedValueOnce(new TypeError('Failed to fetch'));

        commit.click();
        commit.click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(commit.disabled).toBe(false);

        postForm.mockResolvedValue(answer('{"ok":true,"created":1}'));
        commit.click();
        commit.click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(2);
        expect(commit.disabled).toBe(true);
        expect(assign).toHaveBeenCalledTimes(1);
    });

    it('commits a first run step: moves on alone when nothing changed', async () => {
        renderWelcome({firstRun: true});

        document.getElementById('commit').click();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(assign).toHaveBeenCalledWith('/setup/connections?run=first');
    });

    it('commits a first run step whose defaults are not stored yet: saves them unchanged', async () => {
        renderWelcome({firstRun: true});
        document.querySelector('form[data-setup-form]').setAttribute('data-setup-commit-always', '');
        postForm.mockResolvedValue(answer('{"ok":true}'));

        document.getElementById('commit').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/setup/connections?run=first');
    });

    it('commits a first run step: saves the change, then moves on', async () => {
        renderWelcome({firstRun: true});
        pick('dark');
        postForm.mockResolvedValue(answer(SAVED));

        document.getElementById('commit').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/setup/connections?run=first');
    });

    it('keeps the change and says why when the save answers with its error line', async () => {
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue(answer(REFUSED));

        document.getElementById('save').click();
        await flush();

        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledWith('Could not write the setting.');
        expect(setupHasUnsavedChanges()).toBe(true);
        expect(document.getElementById('save').disabled).toBe(false);
    });

    it('stays on a first run step whose save answers with its error line', async () => {
        renderWelcome({firstRun: true});
        pick('dark');
        postForm.mockResolvedValue(answer(REFUSED));

        document.getElementById('commit').click();
        await flush();

        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledWith('Could not write the setting.');
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('lets a link open in another tab without asking, since the step stays', async () => {
        renderWelcome({firstRun: false});
        pick('dark');

        const click = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});
        document.getElementById('rail-summary').dispatchEvent(click);
        await flush();

        expect(click.defaultPrevented).toBe(false);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    /** Renders First Scan's foot, which has no form. */
    function renderFirstScan() {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <div class="setup-page__foot">
                    <a id="later" href="/setup?run=first" data-setup-leave>Later</a>
                    <button type="button" id="start" data-action="setup.start-scan" data-start-url="/setup/first-scan/start" data-next-url="/setup?run=first">Start Scan</button>
                </div>
            </div>`;
        initSetupPage();
    }

    it('queues the first scan on Start Scan, then moves on to the Summary', async () => {
        renderFirstScan();
        postForm.mockResolvedValue({ok: true, status: 200});

        document.getElementById('start').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(postForm.mock.calls[0][0]).toBe('/setup/first-scan/start');
        expect(assign).toHaveBeenCalledWith('/setup?run=first');
    });

    it('moves on when a scan of those libraries already runs', async () => {
        renderFirstScan();
        postForm.mockResolvedValue({ok: false, status: 409});

        document.getElementById('start').click();
        await flush();

        expect(assign).toHaveBeenCalledWith('/setup?run=first');
        expect(toastError).not.toHaveBeenCalled();
    });

    it('stays and says so when the scan did not start', async () => {
        renderFirstScan();
        postForm.mockResolvedValue({ok: false, status: 500});

        document.getElementById('start').click();
        await flush();

        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledTimes(1);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('start')).disabled).toBe(false);
    });

    /** Renders First Scan with its Detailed MediaInfo choice, which posts to the Scanning page's save. */
    function renderFirstScanWithChoice() {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <form data-setup-form data-save-url="/settings/scanning/save">
                    <input type="radio" id="auto" name="scan.detailed_mediainfo" value="auto" checked>
                    <input type="radio" id="never" name="scan.detailed_mediainfo" value="never">
                    <input type="radio" id="during" name="scan.detailed_mediainfo" value="scan">
                </form>
                <div class="setup-page__foot">
                    <button type="button" id="start" data-action="setup.start-scan" data-start-url="/setup/first-scan/start" data-next-url="/setup?run=first">Start Scan</button>
                </div>
            </div>`;
        initSetupPage();
    }

    it('saves the Detailed MediaInfo choice before it queues the first scan', async () => {
        renderFirstScanWithChoice();
        pick('during');
        postForm.mockResolvedValueOnce(answer(SAVED)).mockResolvedValueOnce({ok: true, status: 200});

        document.getElementById('start').click();
        await flush();

        expect(postForm.mock.calls.map((call) => call[0])).toEqual(['/settings/scanning/save', '/setup/first-scan/start']);
        expect(postForm.mock.calls[0][1].get('scan.detailed_mediainfo')).toBe('scan');
        expect(assign).toHaveBeenCalledWith('/setup?run=first');
    });

    it('starts no scan when the Detailed MediaInfo choice is refused', async () => {
        renderFirstScanWithChoice();
        pick('never');
        postForm.mockResolvedValueOnce(answer(REFUSED));

        document.getElementById('start').click();
        await flush();

        expect(postForm.mock.calls.map((call) => call[0])).toEqual(['/settings/scanning/save']);
        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledWith('Could not write the setting.');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('start')).disabled).toBe(false);
    });

    it('posts no save when the Detailed MediaInfo choice is as the settings hold it', async () => {
        renderFirstScanWithChoice();
        postForm.mockResolvedValue({ok: true, status: 200});

        document.getElementById('start').click();
        await flush();

        expect(postForm.mock.calls.map((call) => call[0])).toEqual(['/setup/first-scan/start']);
    });

    it('starts unsaved when the step shows values the settings do not hold yet', () => {
        renderWelcome({firstRun: false, proposed: true});

        expect(setupHasUnsavedChanges()).toBe(true);
        expect(document.querySelector('[data-setup-unsaved]').hidden).toBe(false);
        expect(document.getElementById('save').disabled).toBe(false);
    });

    it('commits a first run step that proposes values by saving them', async () => {
        renderWelcome({firstRun: true, proposed: true});
        postForm.mockResolvedValue(answer(SAVED));

        document.getElementById('commit').click();
        await flush();

        expect(postForm).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/setup/connections?run=first');
    });

    it('names the reason a save that answers JSON gives for its refusal', async () => {
        renderWelcome({firstRun: false});
        pick('dark');
        postForm.mockResolvedValue({ok: false, json: async () => ({ok: false, error: 'Sonarr refused the webhook.'})});

        document.getElementById('save').click();
        await flush();
        await flush();

        expect(toastError).toHaveBeenCalledWith('Sonarr refused the webhook.');
        expect(assign).not.toHaveBeenCalled();
    });
});

/** A Safety-shaped step: a choice, a tool list that only starts work, a gated form, and a folder. */
function renderSafety({firstRun}) {
    const foot = firstRun
        ? '<button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/automation?run=first">Save and Continue</button>'
        : '<span class="setup-unsaved" data-setup-unsaved hidden>Unsaved changes</span>'
            + '<button type="button" id="save" data-action="setup.save" disabled>Save</button>';
    document.body.innerHTML = `
        <div class="setup-page" data-setup-page>
            <nav class="setup-rail">
                <a class="setup-rail__step is-done is-active" href="/setup/safety" data-setup-leave>
                    <span class="setup-rail__state">Read Only</span>
                </a>
            </nav>
            <form data-setup-form data-save-url="/settings/general/save">
                <input type="radio" id="read-only" name="library_read_only" value="1" checked>
                <input type="radio" id="read-write" name="library_read_only" value="0">
                <p id="scan-line" data-setup-when="library_read_only=0" hidden>Read and Write also sets Scan Requests.</p>
            </form>
            <form id="plex" data-setup-form data-setup-pending data-setup-when="library_read_only=0" data-save-url="/setup/safety/scan-requests" hidden>
                <input type="hidden" name="id" value="plex">
            </form>
            <form data-setup-form data-setup-pending data-setup-each="package" data-save-url="/partials/settings/install-tool">
                <label id="mediainfo-row"><input type="checkbox" id="mediainfo" name="package" value="mediainfo"${firstRun ? ' checked' : ''}></label>
                <label id="ffmpeg-row"><input type="checkbox" id="ffmpeg" name="package" value="ffmpeg" checked disabled></label>
                <label id="mkv-row"><input type="checkbox" id="mkvtoolnix" name="package" value="mkvtoolnix" data-setup-checks-when="library_read_only=0"></label>
            </form>
            <form data-setup-form data-save-url="/settings/trash/save">
                <div id="trash-row" data-setup-muted-when="library_read_only=1"><input type="text" id="trash" name="trash_dir" value=""></div>
            </form>
            <div class="setup-page__foot">${foot}</div>
        </div>`;
    initSetupPage();
}

/** A Security-shaped step: fields a card and the password field set, and a username that posts when it changed. */
function renderSecurity({plainHttp = false} = {}) {
    document.body.innerHTML = `
        <div class="setup-page" data-setup-page>
            <nav class="setup-rail"><a class="setup-rail__step is-active" href="/setup/security" data-setup-leave><span class="setup-rail__state">In progress</span></a></nav>
            <form data-setup-form data-save-url="/settings/security/save"${plainHttp ? ' data-setup-plain-http' : ''}>
                <input type="hidden" name="authentication_method" value="" disabled>
                <input type="hidden" name="authentication_required" value="" disabled>
                <input type="hidden" name="network_access" value="" disabled>
                <input type="hidden" name="listen_scope" value="" disabled>
                <input type="text" id="username" name="username" value="owner" data-setup-when-changed>
                <input type="password" id="password" name="password" data-setup-sets='{"authentication_method":"forms","authentication_required":"enabled"}'>
                <input type="radio" id="this-computer" name="who_can_connect" value="this_computer" checked data-setup-sets='{"listen_scope":"this_computer","network_access":"local_only"}'>
                <input type="radio" id="anywhere" name="who_can_connect" value="anywhere" data-setup-sets='{"listen_scope":"network","network_access":"anywhere"}'>
                <section id="plain-http" data-setup-when="network_access=anywhere" hidden>Plain HTTP</section>
            </form>
            <div class="setup-page__foot"><button type="button" id="save" data-action="setup.save" disabled>Save</button></div>
        </div>`;
    initSetupPage();
}

/**
 * @param {string} body
 * @param {number} [status]
 */
const reply = (body, status = 200) => ({
    ok: status < 400,
    status,
    text: () => Promise.resolve(body),
    json: () => Promise.resolve().then(() => JSON.parse(body)),
});

/**
 * @param {string} id
 * @param {string} value
 */
function type(id, value) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById(id));
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
}

/** @returns {Record<string, string>} */
function hiddenFields() {
    return Object.fromEntries([...document.querySelectorAll('input[type="hidden"]')]
        .filter((input) => input.closest('form[hidden]') === null && !input.disabled)
        .map((input) => [input.name, input.value]));
}

/** @returns {string[][]} Each post as its address and its fields. */
function posts() {
    return postForm.mock.calls.map(([url, fields]) => [url, [...fields.entries()].map(([key, value]) => `${key}=${value}`).join('&')]);
}

describe('the rail number of an unsaved step', () => {
    /**
     * The winning value of a property on an element, by specificity and then by order.
     *
     * @param {Element} element
     * @param {string} property
     * @returns {string | undefined}
     */
    function cascaded(element, property) {
        const css = readFileSync('web/assets/css/app/setup.css', 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        let best = {weight: -1, value: undefined};
        for (const [, selectors, body] of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
            const value = body.split(';').map((line) => line.trim()).find((line) => line.startsWith(`${property}:`))?.slice(property.length + 1).trim();
            for (const selector of value === undefined ? [] : selectors.split(',')) {
                const weight = (selector.match(/\./g) ?? []).length;
                if (element.matches(selector.trim()) && weight >= best.weight) {
                    best = {weight, value};
                }
            }
        }
        return best.value;
    }

    it('is drawn in a color of its own on every state of the step', () => {
        for (const states of ['is-active is-unsaved', 'is-done is-active is-unsaved']) {
            document.body.innerHTML = `<a class="setup-rail__step ${states}"><span class="setup-rail__num">3</span></a>`;
            const number = document.querySelector('.setup-rail__num');

            expect(cascaded(number, 'background')).toBe('transparent');
            expect(cascaded(number, 'color')).toBe('var(--modified-text)');
            expect(cascaded(number, 'border-color')).toBe('var(--modified)');
        }
        document.body.innerHTML = '';
    });
});

describe('a step that saves through several settings pages', () => {
    let assign;

    beforeEach(() => {
        assign = stubLocation();
        postForm.mockReset();
        toastError.mockReset();
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('posts no key of the card the page loaded with, and no username nobody changed', async () => {
        renderSecurity();
        postForm.mockResolvedValue(reply(''));

        type('password', 'a-new-password');
        document.getElementById('save').click();
        await flush();

        expect(posts()).toEqual([['/settings/security/save', 'authentication_method=forms&authentication_required=enabled&password=a-new-password&who_can_connect=this_computer']]);
    });

    it('posts the keys of the card the page loaded with once another card was saved', async () => {
        renderSecurity();
        document.querySelector('form').insertAdjacentHTML('afterend', '<form data-setup-form data-save-url="/settings/trash/save"><input id="trash" name="trash_dir" value=""></form>');
        initSetupPage();
        postForm.mockImplementation((url) => Promise.resolve(url === '/settings/trash/save' ? reply('', 500) : reply('')));
        pick('anywhere');
        type('trash', '/missing');
        document.getElementById('save').click();
        await flush();
        await flush();
        expect(hiddenFields()).toEqual({});
        postForm.mockClear();

        pick('this-computer');
        expect(hiddenFields()).toEqual({network_access: 'local_only', listen_scope: 'this_computer'});
        document.getElementById('save').click();
        await flush();

        expect(posts()[0]).toEqual(['/settings/security/save', 'network_access=local_only&listen_scope=this_computer&password=&who_can_connect=this_computer']);
    });

    it('posts a username that changed, and the keys of a card that was picked', async () => {
        renderSecurity();
        postForm.mockResolvedValue(reply(''));

        type('username', 'someone');
        pick('anywhere');
        document.getElementById('save').click();
        await flush();

        expect(posts()).toEqual([['/settings/security/save', 'network_access=anywhere&listen_scope=network&username=someone&password=&who_can_connect=anywhere']]);
    });

    it('asks before a save moves to Anywhere over plain HTTP, and a declined dialog posts nothing', async () => {
        renderSecurity({plainHttp: true});
        postForm.mockResolvedValue(reply(''));
        confirmDialog.mockReset();
        confirmDialog.mockResolvedValue(false);

        pick('anywhere');
        document.getElementById('save').click();
        await flush();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(confirmDialog.mock.calls[0][0].title).toBe('Allow Anywhere over plain HTTP?');
        expect(posts()).toEqual([]);
        expect(setupHasUnsavedChanges()).toBe(true);

        confirmDialog.mockResolvedValue(true);
        document.getElementById('save').click();
        await flush();

        expect(posts()).toEqual([['/settings/security/save', 'network_access=anywhere&listen_scope=network&password=&who_can_connect=anywhere&accept_plain_http=1']]);
        expect(document.querySelector('form').hasAttribute('data-setup-plain-http')).toBe(false);
    });

    it('asks nothing for Anywhere over HTTPS', async () => {
        renderSecurity();
        postForm.mockResolvedValue(reply(''));
        confirmDialog.mockReset();

        pick('anywhere');
        document.getElementById('save').click();
        await flush();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(posts()[0][1]).not.toContain('accept_plain_http');
    });

    it('writes the stored keys a picked card and a typed password stand for, and posts none once both go back', () => {
        renderSecurity();
        expect(setupHasUnsavedChanges()).toBe(false);

        pick('anywhere');
        type('password', 'a-new-password');

        expect(hiddenFields()).toEqual({
            authentication_method: 'forms',
            authentication_required: 'enabled',
            network_access: 'anywhere',
            listen_scope: 'network',
        });
        expect(document.getElementById('plain-http').hidden).toBe(false);
        expect(setupHasUnsavedChanges()).toBe(true);

        pick('this-computer');
        type('password', '');

        expect(hiddenFields()).toEqual({});
        expect(document.getElementById('plain-http').hidden).toBe(true);
        expect(setupHasUnsavedChanges()).toBe(false);
    });

    it('counts a checked download as work to save from the start of a first run', () => {
        renderSafety({firstRun: true});

        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('shows, dims and ticks by the Library Access choice', () => {
        renderSafety({firstRun: true});
        expect(document.getElementById('trash-row').classList.contains('is-unavailable')).toBe(true);
        expect(document.getElementById('scan-line').hidden).toBe(true);

        pick('read-write');

        expect(document.getElementById('trash-row').classList.contains('is-unavailable')).toBe(false);
        expect(document.getElementById('scan-line').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('mkvtoolnix')).checked).toBe(true);

        pick('read-only');

        expect(/** @type {HTMLInputElement} */ (document.getElementById('mkvtoolnix')).checked).toBe(false);
    });

    it('saves the settings first, then the gated server and one download per checked tool, then moves on', async () => {
        renderSafety({firstRun: true});
        pick('read-write');
        postForm.mockResolvedValue(reply('<div class="inline-status inline-status--success">Settings saved.</div>'));

        document.getElementById('commit').click();
        await flush();
        await flush();

        expect(posts()).toEqual([
            ['/settings/general/save', 'library_read_only=0'],
            ['/setup/safety/scan-requests', 'id=plex'],
            ['/partials/settings/install-tool', 'package=mediainfo'],
            ['/partials/settings/install-tool', 'package=mkvtoolnix'],
        ]);
        expect(assign).toHaveBeenCalledWith('/setup/automation?run=first');
    });

    it('leaves a gated form out while its condition does not hold', async () => {
        renderSafety({firstRun: false});
        type('trash', 'C:/Trash');
        postForm.mockResolvedValue(reply(''));

        document.getElementById('save').click();
        await flush();
        await flush();

        expect(posts()).toEqual([['/settings/trash/save', 'trash_dir=C:/Trash']]);
        expect(assign).toHaveBeenCalledWith('http://localhost/setup/welcome');
    });

    it('stops at a refusal the save answers as a status line, and says it', async () => {
        renderSafety({firstRun: false});
        type('trash', 'C:/Missing');
        pick('read-write');
        postForm.mockImplementation((url) => Promise.resolve(url === '/settings/trash/save'
            ? reply('<div class="inline-status inline-status--error"><i></i><span class="inline-status__text">Directory does not exist: C:/Missing</span></div>')
            : reply('<div class="inline-status inline-status--success">Settings saved.</div>')));

        document.getElementById('save').click();
        await flush();
        await flush();

        expect(posts().map(([url]) => url)).toEqual(['/settings/general/save', '/settings/trash/save']);
        expect(toastError).toHaveBeenCalledWith('Directory does not exist: C:/Missing');
        expect(assign).not.toHaveBeenCalled();
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('says the reason a step save gives in its JSON answer', async () => {
        renderSafety({firstRun: false});
        pick('read-write');
        postForm.mockImplementation((url) => Promise.resolve(url === '/setup/safety/scan-requests'
            ? reply(JSON.stringify({ok: false, error: 'Could not write config.json.'}), 400)
            : reply('')));

        document.getElementById('save').click();
        await flush();
        await flush();

        expect(toastError).toHaveBeenCalledWith('Could not write config.json.');
        expect(assign).not.toHaveBeenCalled();
    });

    it('posts only what is left when a save that stopped at a refusal is tried again', async () => {
        renderSafety({firstRun: true});
        pick('read-write');
        let refused = true;
        postForm.mockImplementation((url, fields) => Promise.resolve(refused && fields.get('package') === 'mkvtoolnix'
            ? reply('<div class="callout" data-database-action-state="error"><span>The download did not start.</span></div>')
            : reply('')));

        document.getElementById('commit').click();
        await flush();
        await flush();
        expect(posts().map(([, fields]) => fields)).toEqual(['library_read_only=0', 'id=plex', 'package=mediainfo', 'package=mkvtoolnix']);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('mediainfo')).checked).toBe(true);
        expect(setupHasUnsavedChanges()).toBe(true);

        postForm.mockClear();
        refused = false;
        document.getElementById('commit').click();
        await flush();
        await flush();

        expect(posts()).toEqual([['/partials/settings/install-tool', 'package=mkvtoolnix']]);
        expect(assign).toHaveBeenCalledWith('/setup/automation?run=first');
    });

    it('leaves a refused download out of the retry once it is unchecked', async () => {
        renderSafety({firstRun: true});
        pick('read-write');
        postForm.mockImplementation((url, fields) => Promise.resolve(fields.get('package') === 'mkvtoolnix' ? reply('', 500) : reply('')));
        document.getElementById('commit').click();
        await flush();
        await flush();
        postForm.mockClear();

        const box = /** @type {HTMLInputElement} */ (document.getElementById('mkvtoolnix'));
        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        pick('read-only');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('mediainfo')).checked).toBe(true);
        pick('read-write');
        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        document.getElementById('commit').click();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(assign).toHaveBeenCalledWith('/setup/automation?run=first');
    });

    it('commits a form that always saves once, when another form refused', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <form data-setup-form data-setup-commit-always data-save-url="/setup/connections/save"><input name="language" value="en"></form>
                <form data-setup-form data-save-url="/settings/trash/save"><input id="trash" name="trash_dir" value=""></form>
                <button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/libraries?run=first">Save and Continue</button>
            </div>`;
        initSetupPage();
        type('trash', '/missing');
        postForm.mockImplementation((url) => Promise.resolve(url === '/settings/trash/save' ? reply('', 500) : reply('')));
        document.getElementById('commit').click();
        await flush();
        await flush();
        postForm.mockClear();

        document.getElementById('commit').click();
        await flush();
        await flush();

        expect(posts()).toEqual([['/settings/trash/save', 'trash_dir=/missing']]);
    });

    it('reads a refused download as a refusal', async () => {
        renderSafety({firstRun: true});
        postForm.mockResolvedValue(reply('<div class="callout" data-database-action-state="error"><span>Tabularr installs these tools only on Windows.</span></div>'));

        document.getElementById('commit').click();
        await flush();

        expect(toastError).toHaveBeenCalledWith('Tabularr installs these tools only on Windows.');
        expect(assign).not.toHaveBeenCalled();
    });
});

describe('a save the server answers with the sign-in page', () => {
    beforeEach(() => {
        stubLocation();
        postForm.mockReset();
        toastError.mockReset();
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('reads a redirect as a refusal, so a signed-out browser does not move on', async () => {
        renderSafety({firstRun: true});
        postForm.mockResolvedValue({ok: true, status: 200, redirected: true, text: () => Promise.resolve('<form action="/login"></form>')});

        document.getElementById('commit').click();
        await flush();

        expect(toastError).toHaveBeenCalledWith('The step was not saved, because this browser is signed out. Sign in, then save it again.');
        expect(window.location.assign).not.toHaveBeenCalled();
    });
});

/**
 * A step left by any way but its commit: a link in the step rail, the foot's Back, a link in
 * the step's text, Skip, or the browser's Back button.
 */
describe('leaving a step', () => {
    let assign;

    /** @param {{firstRun: boolean, commitAlways?: boolean}} options */
    function renderConnections({firstRun, commitAlways = false}) {
        const foot = firstRun
            ? '<a id="skip" href="/setup/libraries?run=first" data-setup-skip>Skip</a>'
                + '<button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/libraries?run=first">Save and Continue</button>'
            : '<span class="setup-unsaved" data-setup-unsaved hidden>Unsaved changes</span>'
                + '<a id="next" href="/setup/libraries" data-setup-leave>Next</a>'
                + '<button type="button" id="save" data-action="setup.save" disabled>Save</button>';
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page data-setup-step="connections" data-setup-label="Connections">
                <nav class="setup-rail">
                    <a class="setup-rail__step is-active" href="/setup/connections" data-setup-leave><span class="setup-rail__state">Not set up</span></a>
                    <a id="rail-libraries" class="setup-rail__step" href="/setup/libraries" data-setup-leave>Libraries</a>
                </nav>
                <form data-setup-form data-save-url="/setup/connections/save"${commitAlways ? ' data-setup-commit-always' : ''}>
                    <input type="radio" id="english" name="language" value="en" checked>
                    <input type="radio" id="german" name="language" value="de">
                    <p><a id="text-link" href="/settings/connections">Settings → Connections</a> keeps them too.</p>
                </form>
                <div class="setup-page__foot"><a id="back" href="/setup/welcome" data-setup-leave>Back</a>${foot}</div>
            </div>`;
        initSetupPage();
    }

    /** @param {string} id */
    function click(id) {
        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        document.getElementById(id).dispatchEvent(event);
        return event;
    }

    const settle = async () => {
        for (let i = 0; i < 5; i++) {
            await flush();
        }
    };

    /** @returns {string[]} The addresses posted to, in order. */
    const postedTo = () => postForm.mock.calls.map(([url]) => url);

    beforeEach(() => {
        assign = stubLocation();
        confirmDialog.mockReset();
        postForm.mockReset();
        toastError.mockReset();
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('saves a step left through the rail, marks it set up, then follows the link', async () => {
        renderConnections({firstRun: false});
        pick('german');
        postForm.mockResolvedValue(answer(SAVED));

        const event = click('rail-libraries');
        await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        expect(postForm.mock.calls[0][1].get('language')).toBe('de');
        expect(assign).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/libraries$/));
    });

    it('leaves a first run step through the rail without storing its defaults or marking it while nothing changed', async () => {
        renderConnections({firstRun: true, commitAlways: true});
        postForm.mockResolvedValue(answer('{"ok":true}'));

        click('rail-libraries');
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(postForm).not.toHaveBeenCalled();
    });

    it('stores what the person changed on a first run step left through the rail, and leaves the step unmarked while its defaults are not stored', async () => {
        renderConnections({firstRun: true, commitAlways: true});
        pick('german');
        postForm.mockResolvedValue(answer('{"ok":true}'));

        click('rail-libraries');
        await settle();

        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        expect(postForm.mock.calls[0][1].get('language')).toBe('de');
    });

    it('saves the step the same way before Back and before a link in the step text', async () => {
        for (const id of ['back', 'text-link']) {
            postForm.mockReset();
            assign.mockReset();
            renderConnections({firstRun: false});
            pick('german');
            postForm.mockResolvedValue(answer(SAVED));

            click(id);
            await settle();

            expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
            expect(assign).toHaveBeenCalledTimes(1);
        }
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it('moves on without saving or asking when a step opened again has nothing to save', async () => {
        renderConnections({firstRun: false});

        const event = click('rail-libraries');
        await settle();

        expect(event.defaultPrevented).toBe(false);
        expect(postForm).not.toHaveBeenCalled();
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it('asks only when the save is refused, names the step and the reason, and stays on the step', async () => {
        renderConnections({firstRun: false});
        pick('german');
        postForm.mockResolvedValue(answer(REFUSED));
        confirmDialog.mockResolvedValue(false);

        click('rail-libraries');
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        const question = confirmDialog.mock.calls[0][0];
        expect(question.title).toBe('Discard the changes to the Connections step?');
        expect(question.message).toContain('Connections');
        expect(question.detail).toBe('Could not write the setting.');
        expect(question.okLabel).toBe('Discard Changes');
        expect(question.cancelLabel).toBe('Stay on This Step');
        expect(toastError).not.toHaveBeenCalled();
        expect(postedTo()).toEqual(['/setup/connections/save']);
        expect(assign).not.toHaveBeenCalled();
        expect(setupHasUnsavedChanges()).toBe(true);
    });

    it('leaves without saving on Discard Changes after a refusal', async () => {
        renderConnections({firstRun: false});
        pick('german');
        postForm.mockResolvedValue(answer(REFUSED));
        confirmDialog.mockResolvedValue(true);

        click('back');
        await settle();

        expect(postedTo()).toEqual(['/setup/connections/save']);
        expect(assign).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/welcome$/));
    });

    it('leaves on Skip without saving, and asks first with the step named when it has changes', async () => {
        renderConnections({firstRun: true});
        click('skip');
        await settle();
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(postForm).not.toHaveBeenCalled();

        renderConnections({firstRun: true});
        pick('german');
        confirmDialog.mockResolvedValue(false);
        const event = click('skip');
        await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            title: 'Discard the changes to the Connections step?',
            okLabel: 'Discard Changes',
            cancelLabel: 'Stay on This Step',
        }));
        expect(postForm).not.toHaveBeenCalled();
        expect(assign).not.toHaveBeenCalled();
    });

    it('leaves a first run step that Skip left unsaved when it is opened again and left with nothing changed', async () => {
        sessionStorage.clear();
        renderConnections({firstRun: true, commitAlways: true});
        click('skip');
        await settle();

        renderConnections({firstRun: true, commitAlways: true});
        const event = click('rail-libraries');
        await settle();

        expect(postForm).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);

        renderConnections({firstRun: true, commitAlways: true});
        pick('german');
        postForm.mockResolvedValue(answer('{"ok":true}'));
        click('rail-libraries');
        await settle();

        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        sessionStorage.clear();
    });

    it('stores nothing on a later way out of a first run step that its commit saved, while nothing changed', async () => {
        renderConnections({firstRun: true, commitAlways: true});
        postForm.mockResolvedValue(answer('{"ok":true}'));
        document.getElementById('commit').click();
        await settle();
        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        postForm.mockClear();

        renderConnections({firstRun: true, commitAlways: true});
        click('rail-libraries');
        await settle();

        expect(postForm).not.toHaveBeenCalled();
    });

    it('saves the step before a link outside it, such as one in the top bar, leaves', async () => {
        renderConnections({firstRun: false});
        const header = document.createElement('header');
        header.innerHTML = '<a id="topbar-settings" href="/settings/status">Settings</a>';
        document.body.prepend(header);
        pick('german');
        postForm.mockResolvedValue(answer(SAVED));

        const event = click('topbar-settings');
        await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        expect(assign).toHaveBeenCalledWith(expect.stringMatching(/\/settings\/status$/));
    });

    it('leaves a link that another handler already took, such as a menu opened by a link, to that handler', async () => {
        renderConnections({firstRun: false});
        const header = document.createElement('header');
        header.innerHTML = '<a id="topbar-menu" href="/settings/status">Menu</a>';
        document.body.prepend(header);
        header.querySelector('a').addEventListener('click', (event) => event.preventDefault());
        pick('german');
        postForm.mockResolvedValue(answer(SAVED));

        click('topbar-menu');
        await settle();

        expect(postForm).not.toHaveBeenCalled();
        expect(assign).not.toHaveBeenCalled();
    });

    it('takes one leave at a time, so a second click while the step saves posts nothing more', async () => {
        renderConnections({firstRun: false});
        pick('german');
        /** @type {(value: unknown) => void} */
        let release = () => {};
        postForm.mockImplementationOnce(() => new Promise((resolve) => {
            release = resolve;
        }));
        postForm.mockResolvedValue(answer(SAVED));

        click('rail-libraries');
        const second = click('back');
        release(answer(SAVED));
        await settle();

        expect(second.defaultPrevented).toBe(true);
        expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/libraries$/));
    });

    describe("through the browser's Back button", () => {
        let back;
        let push;

        /** The browser's Back from the guard entry to the step's own entry. */
        function returnToStep() {
            window.dispatchEvent(new PopStateEvent('popstate', {state: null}));
        }

        beforeEach(() => {
            history.replaceState(null, '');
            // The step was opened from another page, so the browser's Back has somewhere to go.
            Object.defineProperty(window, 'navigation', {configurable: true, value: {canGoBack: true}});
            back = vi.spyOn(history, 'back').mockImplementation(() => {});
            push = vi.spyOn(history, 'pushState');
        });

        afterEach(() => {
            vi.restoreAllMocks();
            delete window.navigation;
            history.replaceState(null, '');
        });

        it('adds one guard entry to the history of a step with a form, and none to First Scan', () => {
            renderConnections({firstRun: false});
            expect(push).toHaveBeenCalledTimes(1);
            expect(history.state).toEqual({setupGuard: true});

            push.mockClear();
            history.replaceState(null, '');
            document.body.innerHTML = '<div class="setup-page" data-setup-page data-setup-step="first-scan" data-setup-label="First Scan"></div>';
            initSetupPage();
            expect(push).not.toHaveBeenCalled();
        });

        it('saves and marks the step, then goes back on', async () => {
            renderConnections({firstRun: false});
            pick('german');
            postForm.mockResolvedValue(answer(SAVED));

            returnToStep();
            await settle();

            expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
            expect(back).toHaveBeenCalledTimes(1);
        });

        it('asks when the save is refused, and on Stay on This Step keeps the step and its guard', async () => {
            renderConnections({firstRun: false});
            pick('german');
            postForm.mockResolvedValue(answer(REFUSED));
            confirmDialog.mockResolvedValue(false);
            push.mockClear();

            returnToStep();
            await settle();

            expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({title: 'Discard the changes to the Connections step?'}));
            expect(back).not.toHaveBeenCalled();
            expect(push).toHaveBeenCalledWith({setupGuard: true}, '');
        });

        it('goes back at once when a step opened again has nothing to save', async () => {
            renderConnections({firstRun: false});

            returnToStep();
            await settle();

            expect(postForm).not.toHaveBeenCalled();
            expect(back).toHaveBeenCalledTimes(1);
        });

        it('leaves by a link in place of the guard entry, so Back on the next page returns in one press', async () => {
            const replace = vi.fn();
            window.location.replace = replace;
            renderConnections({firstRun: false});

            const event = click('rail-libraries');
            await settle();

            expect(event.defaultPrevented).toBe(true);
            expect(replace).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/libraries$/));
        });

        it('takes up the guard entry it loaded on after a Reload or a Back from another page, so Back saves and goes back on', async () => {
            history.replaceState({setupGuard: true}, '');
            renderConnections({firstRun: false});
            expect(push).not.toHaveBeenCalled();
            pick('german');
            postForm.mockResolvedValue(answer(SAVED));

            returnToStep();
            await settle();

            expect(postedTo()).toEqual(['/setup/connections/save', '/setup/connections/saved']);
            expect(back).toHaveBeenCalledTimes(1);
        });

        it('leaves by a link in place of a guard entry it loaded on', async () => {
            const replace = vi.fn();
            window.location.replace = replace;
            history.replaceState({setupGuard: true}, '');
            renderConnections({firstRun: false});

            click('rail-libraries');
            await settle();

            expect(replace).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/libraries$/));
        });

        it('adds no guard on the first entry of a tab, where Back has nowhere to go', () => {
            Object.defineProperty(window, 'navigation', {configurable: true, value: {canGoBack: false}});
            renderConnections({firstRun: false});
            expect(push).not.toHaveBeenCalled();
        });

        it('reloads a saved step from its own entry, so the reloaded step adds a fresh guard', async () => {
            renderConnections({firstRun: false});
            pick('german');
            postForm.mockResolvedValue(answer(SAVED));

            document.getElementById('save').click();
            await settle();
            expect(back).toHaveBeenCalledTimes(1);

            returnToStep();
            expect(window.location.reload).toHaveBeenCalledTimes(1);
        });
    });
});

describe("the First Scan step's figures", () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('say the count failed when the estimate is not answered', () => {
        for (const name of ['htmx:responseError', 'htmx:sendError', 'htmx:timeout']) {
            document.body.innerHTML = `
                <div class="setup-page" data-setup-page data-setup-step="first-scan" data-setup-label="First Scan">
                    <div class="setup-tiles" data-setup-estimate hx-get="/setup/first-scan/estimate" aria-busy="true">
                        <div class="stat-tile"><span class="stat-tile__value"><span class="spinner spinner--lg"></span></span></div>
                    </div>
                </div>`;
            initSetupPage();

            document.querySelector('[data-setup-estimate]').dispatchEvent(new CustomEvent(name, {bubbles: true}));

            const failed = document.querySelector('[data-setup-estimate]');
            expect(failed.querySelector('.spinner')).toBeNull();
            expect(failed.getAttribute('aria-busy')).toBeNull();
            expect(failed.textContent).toContain('could not count');
            expect(failed.querySelector('.empty-state--error')).not.toBeNull();
        }
    });
});

describe('a form that posts only the fields that changed', () => {
    beforeEach(() => {
        stubLocation();
        postForm.mockReset();
        postForm.mockResolvedValue(reply(''));
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    /** The Connections step's choices for every connection: Scan Requests shared, one switch shared on, one differing. */
    function renderEvery() {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <nav class="setup-rail"><a class="setup-rail__step is-active" href="/setup/connections" data-setup-leave><span class="setup-rail__state">Done</span></a></nav>
                <form data-setup-form data-setup-changed-only data-save-url="/setup/connections/every-connection">
                    <input type="radio" id="scan-off" name="scan_requests" value="off">
                    <input type="radio" id="scan-app" name="scan_requests" value="app" checked>
                    <input type="radio" id="scan-all" name="scan_requests" value="all">
                    <input type="hidden" name="allow[watch_history]" value="0"><input type="checkbox" id="watch" name="allow[watch_history]" value="1" checked>
                    <input type="hidden" name="allow[metadata_locks]" value=""><input type="checkbox" id="locks" name="allow[metadata_locks]" value="1">
                </form>
                <div class="setup-page__foot"><button type="button" id="save" data-action="setup.save" disabled>Save</button></div>
            </div>`;
        initSetupPage();
    }

    it('posts the touched choice alone, so a value set elsewhere since the page opened stays', async () => {
        renderEvery();

        pick('scan-all');
        document.getElementById('save').click();
        await flush();

        expect(posts()).toEqual([['/setup/connections/every-connection', 'scan_requests=all']]);
    });

    it('posts a switch whose connections differ once it is touched, and nothing for a choice moved back', async () => {
        renderEvery();
        const locks = /** @type {HTMLInputElement} */ (document.getElementById('locks'));
        /** @type {HTMLInputElement} */ (document.querySelector('input[name="allow[metadata_locks]"][type="hidden"]')).value = '0';
        locks.dispatchEvent(new Event('change', {bubbles: true}));
        pick('scan-off');
        pick('scan-app');

        document.getElementById('save').click();
        await flush();

        expect(posts()).toEqual([['/setup/connections/every-connection', 'allow[metadata_locks]=0']]);
    });
});

describe('a form that names the fields it posts only when they changed', () => {
    beforeEach(() => {
        stubLocation();
        postForm.mockReset();
        postForm.mockResolvedValue(reply(''));
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('posts the other fields as they are, and a named field only once it changed', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <nav class="setup-rail"><a class="setup-rail__step is-active" href="/setup/connections" data-setup-leave><span class="setup-rail__state">Done</span></a></nav>
                <form data-setup-form data-setup-changed-only="metadata.required_series_providers library.new_paths_read_nfo" data-save-url="/setup/connections/save">
                    <input type="hidden" name="provider[tmdb]" value="0"><input type="checkbox" id="tmdb" name="provider[tmdb]" value="1" checked>
                    <input type="radio" id="series-tvdb" name="metadata.required_series_providers" value="tvdb" checked>
                    <input type="radio" id="series-both" name="metadata.required_series_providers" value="both">
                    <input type="hidden" name="library.new_paths_read_nfo" value="0"><input type="checkbox" id="nfo" name="library.new_paths_read_nfo" value="1">
                </form>
                <div class="setup-page__foot"><button type="button" id="save" data-action="setup.save" disabled>Save</button></div>
            </div>`;
        initSetupPage();

        const tmdb = /** @type {HTMLInputElement} */ (document.getElementById('tmdb'));
        tmdb.checked = false;
        tmdb.dispatchEvent(new Event('change', {bubbles: true}));
        document.getElementById('save').click();
        await flush();
        expect(posts()).toEqual([['/setup/connections/save', 'provider[tmdb]=0']]);

        postForm.mockClear();
        pick('series-both');
        document.getElementById('save').click();
        await flush();
        expect(posts()).toEqual([['/setup/connections/save', 'provider[tmdb]=0&metadata.required_series_providers=both']]);
    });

    it('asks before Standard deletes the details a connection keeps, and a declined question posts nothing', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <nav class="setup-rail"><a class="setup-rail__step is-active" href="/setup/connections" data-setup-leave><span class="setup-rail__state">Done</span></a></nav>
                <form data-setup-form data-setup-changed-only="details_kept[themoviedb]" data-save-url="/setup/connections/save">
                    <div class="segmented-control" data-setup-details-drop="Saving deletes the 12,400 rows of keywords that TMDB keeps.">
                        <input type="radio" id="tmdb-standard" name="details_kept[themoviedb]" value="standard">
                        <input type="radio" id="tmdb-detailed" name="details_kept[themoviedb]" value="detailed" checked>
                    </div>
                </form>
                <div class="setup-page__foot"><button type="button" id="save" data-action="setup.save" disabled>Save</button></div>
            </div>`;
        initSetupPage();
        confirmDialog.mockReset();
        confirmDialog.mockResolvedValue(false);

        pick('tmdb-standard');
        document.getElementById('save').click();
        await flush();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(confirmDialog.mock.calls[0][0]).toMatchObject({title: 'Keep Standard Details', message: 'Saving deletes the 12,400 rows of keywords that TMDB keeps.', okLabel: 'Save and Delete Details'});
        expect(posts()).toEqual([]);

        confirmDialog.mockResolvedValue(true);
        document.getElementById('save').click();
        await flush();
        expect(posts()).toEqual([['/setup/connections/save', 'details_kept[themoviedb]=standard']]);
    });
});

describe('a value the step proposes', () => {
    let assign;

    /**
     * An Automation step whose Tabularr Address was empty, so it shows the browser's address,
     * with a trigger checked on a first run that is not set up.
     *
     * @param {{firstRun: boolean}} options
     */
    function renderAutomation({firstRun}) {
        const foot = firstRun
            ? '<button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/first-scan?run=first">Save and Continue</button>'
            : '<span class="setup-unsaved" data-setup-unsaved hidden>Unsaved changes</span>'
                + '<button type="button" id="save" data-action="setup.save" disabled>Save</button>';
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page data-setup-step="automation" data-setup-label="Automation">
                <nav class="setup-rail">
                    <a class="setup-rail__step is-active" href="/setup/automation" data-setup-leave><span class="setup-rail__state">Not set up</span></a>
                    <a id="rail-safety" class="setup-rail__step" href="/setup/safety" data-setup-leave>Safety</a>
                </nav>
                <form data-setup-form data-save-url="/setup/automation/save" data-setup-baseline="">
                    <input type="radio" id="scan-daily" name="library_scan" value="daily" checked>
                    <input type="radio" id="scan-off" name="library_scan" value="off">
                    <input type="url" id="address" name="app_address" value="http://127.0.0.1:9079" data-setup-proposal>
                    <input type="checkbox" id="sonarr" name="trigger[]" value="sonarr" checked data-setup-proposal>
                </form>
                <div class="setup-page__foot">${foot}</div>
            </div>`;
        initSetupPage();
    }

    /** A Libraries step whose list of suggestions has landed, the first one checked on a first run. */
    function renderLibraries() {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page data-setup-step="libraries" data-setup-label="Libraries">
                <nav class="setup-rail">
                    <a class="setup-rail__step is-active" href="/setup/libraries" data-setup-leave><span class="setup-rail__state">Not set up</span></a>
                    <a id="rail-security" class="setup-rail__step" href="/setup/security" data-setup-leave>Security</a>
                </nav>
                <form data-setup-form data-save-url="/setup/libraries/create" data-setup-baseline=""></form>
                <div class="setup-page__foot"><button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/security?run=first">Next</button></div>
            </div>`;
        initSetupPage();
        document.querySelector('form').innerHTML = `
            <div class="setup-lib" data-setup-library data-setup-proposal-row>
                <input type="checkbox" id="tv" name="library[]" value="tv" checked data-setup-proposal>
                <input type="text" name="map[tv]" value="">
            </div>
            <div class="setup-lib" data-setup-library data-setup-proposal-row>
                <input type="checkbox" id="films" name="library[]" value="films" data-setup-proposal>
            </div>`;
        document.querySelector('form').dispatchEvent(new Event('change', {bubbles: true}));
    }

    /** @param {string} id */
    function click(id) {
        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        document.getElementById(id).dispatchEvent(event);
        return event;
    }

    /** @param {string} id */
    function tick(id) {
        const box = /** @type {HTMLInputElement} */ (document.getElementById(id));
        box.checked = !box.checked;
        box.dispatchEvent(new Event('change', {bubbles: true}));
    }

    const settle = async () => {
        for (let i = 0; i < 5; i++) {
            await flush();
        }
    };

    const postedTo = () => postForm.mock.calls.map(([url]) => url);

    beforeEach(() => {
        assign = stubLocation();
        confirmDialog.mockReset();
        postForm.mockReset();
        postForm.mockResolvedValue(answer('{"ok":true}'));
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    it('is not stored when the person leaves the step without changing anything', async () => {
        for (const firstRun of [false, true]) {
            postForm.mockClear();
            renderAutomation({firstRun});
            expect(setupHasUnsavedChanges()).toBe(true);

            click('rail-safety');
            await settle();

            expect(postForm).not.toHaveBeenCalled();
            expect(confirmDialog).not.toHaveBeenCalled();
        }
    });

    it('is left out of the post when the person changed something else, so a value saved since the step opened stays, and leaves the step unmarked', async () => {
        renderAutomation({firstRun: false});
        pick('scan-off');

        click('rail-safety');
        await settle();

        expect(postedTo()).toEqual(['/setup/automation/save']);
        const fields = postForm.mock.calls[0][1];
        expect(fields.get('library_scan')).toBe('off');
        expect(fields.has('app_address')).toBe(false);
        expect(fields.getAll('trigger[]')).toEqual([]);
        expect(assign).toHaveBeenCalledWith(expect.stringMatching(/\/setup\/safety$/));
    });

    it('is stored once the person changes it, and a box checked off and on again is still a proposal', async () => {
        renderAutomation({firstRun: false});
        const address = /** @type {HTMLInputElement} */ (document.getElementById('address'));
        address.value = 'http://192.168.1.10:7676';
        address.dispatchEvent(new Event('input', {bubbles: true}));
        tick('sonarr');
        tick('sonarr');

        click('rail-safety');
        await settle();

        expect(postedTo()).toEqual(['/setup/automation/save']);
        expect(postForm.mock.calls[0][1].get('app_address')).toBe('http://192.168.1.10:7676');
        expect(postForm.mock.calls[0][1].getAll('trigger[]')).toEqual([]);
    });

    it('is stored by Save and by a first run commit', async () => {
        renderAutomation({firstRun: false});
        document.getElementById('save').click();
        await settle();
        expect(postedTo()).toEqual(['/setup/automation/save', '/setup/automation/saved']);
        expect(postForm.mock.calls[0][1].get('app_address')).toBe('http://127.0.0.1:9079');
        expect(postForm.mock.calls[0][1].getAll('trigger[]')).toEqual(['sonarr']);

        postForm.mockClear();
        renderAutomation({firstRun: true});
        document.getElementById('commit').click();
        await settle();
        expect(postedTo()).toEqual(['/setup/automation/save', '/setup/automation/saved']);
        expect(postForm.mock.calls[0][1].get('app_address')).toBe('http://127.0.0.1:9079');
    });

    it('asks nothing when the window closes while only proposals are unsaved', () => {
        renderAutomation({firstRun: false});
        const closing = new Event('beforeunload', {cancelable: true});
        window.dispatchEvent(closing);
        expect(closing.defaultPrevented).toBe(false);
    });

    it('leaves a checked suggestion and its folder box out of a way out, and posts a library the person checked', async () => {
        renderLibraries();
        expect(setupHasUnsavedChanges()).toBe(true);

        click('rail-security');
        await settle();
        expect(postForm).not.toHaveBeenCalled();

        renderLibraries();
        tick('films');
        click('rail-security');
        await settle();

        expect(postedTo()).toEqual(['/setup/libraries/create']);
        const fields = postForm.mock.calls[0][1];
        expect(fields.getAll('library[]')).toEqual(['films']);
        expect(fields.has('map[tv]')).toBe(false);
    });

    it('posts a checked suggestion whose folder box the person filled in, though its check was not touched', async () => {
        renderLibraries();
        const folder = /** @type {HTMLInputElement} */ (document.querySelector('input[name="map[tv]"]'));
        folder.value = '/mnt/tv';
        folder.dispatchEvent(new Event('input', {bubbles: true}));

        click('rail-security');
        await settle();

        // The step holds no proposal after that, so it is marked set up as well.
        expect(postedTo()).toEqual(['/setup/libraries/create', '/setup/libraries/saved']);
        const fields = postForm.mock.calls[0][1];
        expect(fields.getAll('library[]')).toEqual(['tv']);
        expect(fields.get('map[tv]')).toBe('/mnt/tv');
    });

    it('leaves a checked suggestion out again once its folder box holds what the page drew', async () => {
        renderLibraries();
        const folder = /** @type {HTMLInputElement} */ (document.querySelector('input[name="map[tv]"]'));
        folder.value = '/mnt/tv';
        folder.dispatchEvent(new Event('input', {bubbles: true}));
        folder.value = '';
        folder.dispatchEvent(new Event('input', {bubbles: true}));

        click('rail-security');
        await settle();

        expect(postForm).not.toHaveBeenCalled();
    });

    it('stays a proposal when a choice of the person checks it for them', async () => {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page data-setup-step="safety" data-setup-label="Safety">
                <nav class="setup-rail"><a id="rail-automation" class="setup-rail__step" href="/setup/automation" data-setup-leave>Automation</a></nav>
                <form data-setup-form data-save-url="/settings/general/save">
                    <input type="radio" id="read-only" name="library_read_only" value="1" checked>
                    <input type="radio" id="read-write" name="library_read_only" value="0">
                </form>
                <form data-setup-form data-setup-pending data-setup-each="package" data-save-url="/partials/settings/install-tool">
                    <input type="checkbox" id="mkvtoolnix" name="package" value="mkvtoolnix" data-setup-checks-when="library_read_only=0" data-setup-proposal>
                </form>
                <div class="setup-page__foot"><button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/automation?run=first">Next</button></div>
            </div>`;
        initSetupPage();
        pick('read-write');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('mkvtoolnix')).checked).toBe(true);

        click('rail-automation');
        await settle();

        // The download was checked for the person, so it waits for Save, and the step is not marked while it waits.
        expect(postedTo()).toEqual(['/settings/general/save']);
    });
});

describe('a save that changed a feature switch', () => {
    /** @param {Record<string, string>} headers */
    const answer = (headers) => new Response('{"ok":true}', {headers});

    it('raises the top bar event in this tab when the answer names it, so the bar follows without Mercure', () => {
        let seen = 0;
        const record = () => { seen += 1; };
        document.body.addEventListener(TOPBAR_PAGES_EVENT, record);
        try {
            raiseTopbarRefresh(answer({'HX-Trigger': 'topbar-pages-changed'}));
            raiseTopbarRefresh(answer({'HX-Trigger': 'provider-matches-changed, topbar-pages-changed'}));
            raiseTopbarRefresh(answer({}));
            raiseTopbarRefresh(answer({'HX-Trigger': '{"connection-saved":{"message":"Queued."}}'}));
        } finally {
            document.body.removeEventListener(TOPBAR_PAGES_EVENT, record);
        }

        expect(seen).toBe(2);
    });
});

describe('a scan that ended before the live connection of the page opened', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('raises the event the rail, the Summary, and the First Scan buttons read the scan again on, each time the connection opens', () => {
        renderWelcome({firstRun: true});
        initSetupPage();
        initSetupPage();
        let raised = 0;
        const record = () => raised++;
        document.body.addEventListener(SETUP_STREAM_OPEN_EVENT, record);

        expect(SETUP_STREAM_OPEN_EVENT).toBe('setup-stream-open');
        expect(streamOpenHandlers).toHaveLength(1);
        streamOpenHandlers[0]();
        streamOpenHandlers[0]();
        document.body.removeEventListener(SETUP_STREAM_OPEN_EVENT, record);

        expect(raised).toBe(2);
    });

    it('raises nothing on a page that is not Setup', () => {
        document.body.innerHTML = '<main>Media</main>';
        let raised = 0;
        const record = () => raised++;
        document.body.addEventListener(SETUP_STREAM_OPEN_EVENT, record);

        streamOpenHandlers[0]();
        document.body.removeEventListener(SETUP_STREAM_OPEN_EVENT, record);

        expect(raised).toBe(0);
    });
});

describe("a save that starts each app's webhook job", () => {
    let assign;

    beforeEach(() => {
        assign = stubLocation();
        postForm.mockReset();
        toastError.mockReset();
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        document.body.innerHTML = '';
    });

    function render() {
        document.body.innerHTML = `
            <div class="setup-page" data-setup-page>
                <form data-setup-form data-save-url="/setup/automation/save" data-setup-commit-always>
                    <input type="checkbox" name="trigger[]" value="radarr" checked>
                    <div id="results" data-setup-webhook-results data-setup-webhook-state="none"></div>
                </form>
                <a id="skip" href="/setup/features?run=first" data-setup-skip>Skip</a>
                <button type="button" id="commit" data-action="setup.commit" data-next-url="/setup/features?run=first">Save and Continue</button>
            </div>`;
        initSetupPage();
        postForm.mockResolvedValue({...answer('{"ok":true}'), headers: new Headers({'X-Tabularr-Webhook-Jobs': '2'})});
    }

    /** Draws the results block again as htmx does after a job ended, with the attributes given. */
    function draw(attributes) {
        document.getElementById('results').outerHTML = `<div id="results" data-setup-webhook-results ${attributes}></div>`;
        document.getElementById('results').dispatchEvent(new Event('htmx:afterSettle', {bubbles: true}));
    }

    const commit = () => /** @type {HTMLButtonElement} */ (document.getElementById('commit'));

    it('waits with the button busy and naming the apps, then moves on by itself once every job succeeded', async () => {
        render();
        const redraws = vi.fn();
        document.body.addEventListener('setup-webhooks-updated', redraws);

        commit().click();
        await flush();

        expect(redraws).toHaveBeenCalledTimes(1);
        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Radarr&quot;,&quot;Sonarr&quot;]" data-setup-webhook-seconds="170"');
        expect(commit().disabled).toBe(true);
        expect(commit().getAttribute('aria-busy')).toBe('true');
        expect(commit().textContent.trim()).toBe(`Waiting for ${isolate('Radarr')} and ${isolate('Sonarr')}`);
        expect(assign).not.toHaveBeenCalled();

        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Sonarr&quot;]" data-setup-webhook-seconds="120"');
        expect(commit().textContent.trim()).toBe(`Waiting for ${isolate('Sonarr')}`);

        draw('data-setup-webhook-state="done"');
        await flush();

        expect(assign).toHaveBeenCalledWith('/setup/features?run=first');
        expect(toastError).not.toHaveBeenCalled();
    });

    it('cuts a long waiting label inside the button and keeps the whole text in its tooltip', async () => {
        render();
        const long = `<b>Sōn"arr</b> & 'x' שלום עולם ${'with a very long name '.repeat(13)}`.trim();

        commit().click();
        await flush();
        draw(`data-setup-webhook-state="running" data-setup-webhook-waits="${JSON.stringify([long]).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;')}" data-setup-webhook-seconds="170"`);

        const text = `Waiting for ${isolate(long)}`;
        expect(commit().classList.contains('btn--cut')).toBe(true);
        expect(commit().querySelector('.btn__cut')?.textContent).toBe(text);
        expect(commit().title).toBe(text);
        expect(commit().querySelector('b')).toBeNull();

        draw('data-setup-webhook-state="failed" data-setup-webhook-failed="Sonarr did not save the webhook."');
        await flush();

        expect(commit().textContent).toBe('Save and Continue');
        expect(commit().classList.contains('btn--cut')).toBe(false);
        expect(commit().hasAttribute('title')).toBe(false);
    });

    it('stays when a job failed, names the app and why, and has the button ready again', async () => {
        render();

        commit().click();
        await flush();
        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Radarr&quot;,&quot;Sonarr&quot;]" data-setup-webhook-seconds="170"');
        draw('data-setup-webhook-state="failed" data-setup-webhook-failed="Sonarr did not save the webhook, because it answered 401 Unauthorized."');
        await flush();

        expect(assign).not.toHaveBeenCalled();
        expect(toastError).toHaveBeenCalledWith('Sonarr did not save the webhook, because it answered 401 Unauthorized.');
        expect(commit().disabled).toBe(false);
        expect(commit().hasAttribute('aria-busy')).toBe(false);
        expect(commit().textContent).toBe('Save and Continue');
    });

    /**
     * The step stayed because a job failed, and the form it saved counts as saved, so the next
     * press posts it again, which runs the failed app's job again, rather than moving on with
     * that app's webhook missing.
     */
    it('runs the jobs again on the next press after a failed one, rather than moving on', async () => {
        render();
        const saves = () => postForm.mock.calls.filter((call) => call[0] === '/setup/automation/save').length;

        commit().click();
        await flush();
        draw('data-setup-webhook-state="failed" data-setup-webhook-failed="Tabularr could not ask Lidarr to list its connections, because it did not answer."');
        await flush();
        expect(saves()).toBe(1);

        commit().click();
        await flush();

        expect(saves()).toBe(2);
        expect(assign).not.toHaveBeenCalled();
        draw('data-setup-webhook-state="done"');
        await flush();
        expect(assign).toHaveBeenCalledWith('/setup/features?run=first');
    });

    it('reads the results once more when the job limit the block names passes with no word from a job', async () => {
        render();
        const redraws = vi.fn();
        document.body.addEventListener('setup-webhooks-updated', redraws);

        commit().click();
        await flush();
        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Radarr&quot;]" data-setup-webhook-seconds="1"');
        await new Promise((resolve) => setTimeout(resolve, 1100));

        expect(redraws).toHaveBeenCalledTimes(2);
        draw('data-setup-webhook-state="failed" data-setup-webhook-failed="Tabularr stopped waiting for Radarr."');
        await flush();

        expect(toastError).toHaveBeenCalledWith('Tabularr stopped waiting for Radarr.');
        expect(commit().disabled).toBe(false);
    });

    /**
     * htmx draws the block again by replacing it, and an update that arrives while the block's
     * request runs waits on the block that request replaces, so it is lost. Jobs that end at the
     * same moment send their updates together, and the last of them would then never show.
     */
    it('draws the block once more when a job ended while the block was being drawn', async () => {
        render();
        const redraws = vi.fn();
        document.body.addEventListener('setup-webhooks-updated', redraws);

        commit().click();
        await flush();
        expect(redraws).toHaveBeenCalledTimes(1);
        document.getElementById('results').dispatchEvent(new Event('htmx:beforeRequest', {bubbles: true}));
        document.body.dispatchEvent(new CustomEvent('setup-webhooks-updated', {bubbles: true}));
        expect(redraws).toHaveBeenCalledTimes(2);
        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Radarr&quot;]" data-setup-webhook-seconds="170"');

        expect(redraws).toHaveBeenCalledTimes(3);
        draw('data-setup-webhook-state="done"');
        await flush();

        expect(redraws).toHaveBeenCalledTimes(3);
        expect(assign).toHaveBeenCalledWith('/setup/features?run=first');
    });

    it('lets Skip leave while the jobs run', async () => {
        render();

        commit().click();
        await flush();
        draw('data-setup-webhook-state="running" data-setup-webhook-waits="[&quot;Radarr&quot;]" data-setup-webhook-seconds="170"');
        const press = new MouseEvent('click', {bubbles: true, cancelable: true, button: 0});
        document.getElementById('skip').dispatchEvent(press);
        await flush();

        expect(press.defaultPrevented ? assign.mock.calls.at(-1)?.[0] : 'not stopped').toMatch(/features|not stopped/);
        expect(confirmDialog).not.toHaveBeenCalled();
    });
});
