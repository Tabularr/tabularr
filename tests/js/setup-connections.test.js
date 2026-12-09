/**
 * The setup's Connections step: a found app connects in its own row through the Connections
 * page's Test and save, a found Plex signs in through the dialog, and the apps are drawn again
 * once anything saves.
 *
 * Mirrors: web/assets/js/app/setup-connections.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

/** @type {Array<{url: string, form: *, json?: *}>} */
let requests = [];
/** @type {Array<*>} */
let answers = [];
const postForm = vi.fn();
const openConnectionDialog = vi.fn();
const openConnectionDialogFor = vi.fn(() => true);
const startSignInFor = vi.fn();
const toastError = vi.fn();

vi.mock('app/json-request', () => ({
    requestJson: vi.fn((url, options) => {
        requests.push(options?.json ? {url, form: options?.form, json: options.json} : {url, form: options?.form});
        const data = answers.shift() ?? {ok: true};
        if (data === 'sign-in page') {
            return Promise.resolve({ok: false, data: null, message: 'Tabularr’s server answered without saying what went wrong. Try again, and if it fails again, look on the Settings → Events page for the reason.', status: 200});
        }
        return Promise.resolve({ok: data.ok !== false, data, message: data.error || '', status: 200});
    }),
}));
vi.mock('app/toast', () => ({toast: {error: (...args) => toastError(...args)}}));
vi.mock('app/csrf', () => ({postForm: (...args) => postForm(...args)}));
vi.mock('app/connection-autofill', () => ({startSignInFor: (...args) => startSignInFor(...args)}));
vi.mock('app/settings-connections', () => ({
    connectionIdFromName: (name) => String(name).toLowerCase().replace(/[^a-z0-9]+/g, '_'),
    initConnectionDialog: vi.fn(),
    openConnectionDialog: (...args) => openConnectionDialog(...args),
    openConnectionDialogFor: (...args) => openConnectionDialogFor(...args),
}));

import {installActionDelegation} from 'app/actions';
import {requestJson} from 'app/json-request';
import {initSetupConnections, parseAddress, toggleOtherApps} from 'app/setup-connections';

installActionDelegation();

const flush = () => new Promise(resolve => setTimeout(resolve, 0));

/** @param {string} body */
function render(body) {
    document.body.innerHTML = `
        <div data-setup-connections data-provider-types="thetvdb themoviedb">
            <div id="setup-apps">${body}</div>
        </div>
        <form id="connection-form"></form>`;
    initSetupConnections();
}

const SONARR = `
    <form data-setup-found data-type="sonarr" data-name="Sonarr" data-ssl="0" data-server-id="">
        <div class="setup-conn__fields">
            <input name="address" value="127.0.0.1:8989"><input name="api_key" value="abc">
            <button type="submit" id="connect">Connect</button>
            <div data-setup-found-status></div>
        </div>
    </form>`;

const JELLYFIN = `
    <form data-setup-found data-type="jellyfin" data-name="Jellyfin" data-ssl="0" data-server-id="" data-connect-with="login">
        <div class="setup-conn__fields">
            <input name="address" value="127.0.0.1:8096">
            <span data-setup-sign-in-field><input name="username" value="admin"></span>
            <span data-setup-sign-in-field><input name="password" value="secret"></span>
            <button type="submit" id="connect" data-setup-connect="sign-in">Connect</button>
            <button type="button" id="quick-connect" data-action="setup.quick-connect">Use Quick Connect</button>
            <div class="shared-builder-divider"><span>OR</span></div>
            <span data-setup-key-field><input name="api_key" value=""></span>
            <button type="submit" id="connect-key" data-setup-connect="key">Connect</button>
            <div data-setup-found-status></div>
        </div>
    </form>`;

const PLEX = `
    <form id="plex" data-setup-found data-type="plex" data-name="Plex" data-ssl="0" data-server-id="machine-2" data-connect-with="account">
        <div class="setup-conn__fields">
            <input id="address" name="address" value="127.0.0.1:32400">
            <span data-setup-sign-in-field><button type="button" data-action="setup.account-sign-in">Sign In with Plex</button></span>
            <div class="shared-builder-divider"><span>OR</span></div>
            <span data-setup-key-field><input name="api_key" value=""></span>
            <button type="submit" id="connect" data-setup-connect="key">Connect</button>
            <div data-setup-found-status></div>
        </div>
    </form>`;

beforeEach(() => {
    requests = [];
    answers = [];
    postForm.mockReset();
    openConnectionDialog.mockReset();
    openConnectionDialogFor.mockClear();
    startSignInFor.mockReset();
    toastError.mockReset();
});

describe('parseAddress', () => {
    it('reads a host and a port, and refuses anything else', () => {
        expect(parseAddress(' 127.0.0.1:8989 ')).toEqual({address: '127.0.0.1', port: 8989});
        expect(parseAddress('nas.lan:7878')).toEqual({address: 'nas.lan', port: 7878});
        expect(parseAddress('[::1]:32400')).toEqual({address: '[::1]', port: 32400});
        expect(parseAddress('nas.lan')).toBeNull();
        expect(parseAddress('http://nas.lan:8989')).toBeNull();
        expect(parseAddress('nas.lan:70000')).toBeNull();
    });
});

describe('a found app', () => {
    it('tests, then saves, then draws the apps again', async () => {
        render(SONARR);
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        document.getElementById('connect').click();
        await flush();
        await flush();

        expect(requests[0].url).toBe('/settings/connections/test');
        expect(requests[0].form).toMatchObject({type: 'sonarr', name: 'Sonarr', id: 'sonarr', address: '127.0.0.1', port: '8989', api_key: 'abc'});
        expect(postForm).toHaveBeenCalledWith('/settings/connections/upsert', expect.objectContaining({type: 'sonarr', api_key: 'abc'}));
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it('saves nothing when the test fails, and says why', async () => {
        render(SONARR);
        answers.push({ok: false, error: 'Sonarr refused the API key.'});

        document.getElementById('connect').click();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(document.querySelector('[data-setup-found-status]').textContent).toBe('Sonarr refused the API key.');
    });

    it('signs Jellyfin in first and saves with the grant, or takes a pasted key instead', async () => {
        render(JELLYFIN);
        answers.push({ok: true, servers: [{grant: 'g-1'}]});
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        document.getElementById('connect').click();
        await flush();
        await flush();

        expect(requests[0]).toEqual({url: '/settings/connections/sign-in/password', form: undefined, json: {type: 'jellyfin', address: '127.0.0.1', port: '8096', ssl: '0', base_url: '', username: 'admin', password: 'secret'}});
        expect(requests[1].form).toMatchObject({api_key_grant: 'g-1'});
        expect(requests[1].form.api_key).toBeUndefined();
        expect(requests[1].form.password).toBeUndefined();
        expect(document.querySelector('[name="password"]').value).toBe('');

        expect(requests.some(request => request.url.endsWith('/cancel'))).toBe(false);
    });

    it("shows a Jellyfin row's sign-in and its key at once, and connects with the one whose Connect is pressed", async () => {
        render(JELLYFIN);
        expect([...document.querySelectorAll('[data-setup-sign-in-field], [data-setup-key-field]')].every(field => !field.hidden)).toBe(true);
        document.querySelector('[name="api_key"]').value = 'pasted-key';
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        document.getElementById('connect-key').click();
        await flush();
        await flush();

        expect(requests.map(request => request.url)).toEqual(['/settings/connections/test']);
        expect(requests[0].form).toMatchObject({type: 'jellyfin', api_key: 'pasted-key'});
        expect(requests[0].form.api_key_grant).toBeUndefined();
        expect(document.querySelector('[name="password"]').value).toBe('');
    });

    it('connects a Jellyfin row with its key on Enter in the key, and asks for a key that is blank', async () => {
        render(JELLYFIN);
        const key = /** @type {HTMLInputElement} */ (document.querySelector('[name="api_key"]'));
        // A browser answers Enter with a submit from the form's first Connect, the sign-in's.
        const enter = () => {
            key.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
            key.form.requestSubmit(document.getElementById('connect'));
        };
        enter();
        await flush();

        expect(requests).toEqual([]);
        expect(document.querySelector('[data-setup-found-status]').textContent).toBe('Enter the API key.');

        key.value = 'pasted-key';
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});
        enter();
        await flush();
        expect(requests[0]).toMatchObject({url: '/settings/connections/test', form: {api_key: 'pasted-key'}});
    });

    it('keeps a refused sign-in in the row, empties its password, and tests nothing', async () => {
        render(JELLYFIN);
        answers.push({ok: false, error: 'Jellyfin did not accept this username and password.'});

        document.getElementById('connect').click();
        await flush();

        expect(requests.map(request => request.url)).toEqual(['/settings/connections/sign-in/password']);
        expect(document.querySelector('[data-setup-found-status]').textContent).toBe('Jellyfin did not accept this username and password.');
        expect(document.querySelector('[name="password"]').value).toBe('');
        expect(postForm).not.toHaveBeenCalled();
    });

    it('connects a Plex row with a pasted key, and starts Plex\'s sign-in on Enter in its address', async () => {
        render(PLEX);
        document.getElementById('address').dispatchEvent(new Event('submit', {bubbles: true}));
        document.getElementById('plex').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        expect(startSignInFor).toHaveBeenCalledWith('machine-2');
        expect(requests).toEqual([]);

        document.querySelector('[name="api_key"]').value = 'plex-token';
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});
        document.getElementById('connect').click();
        await flush();
        await flush();

        expect(requests[0]).toMatchObject({url: '/settings/connections/test', form: {type: 'plex', api_key: 'plex-token'}});
        expect(postForm).toHaveBeenCalledWith('/settings/connections/upsert', expect.objectContaining({type: 'plex', api_key: 'plex-token'}));
    });

    it('opens a found Jellyfin on its address and starts Quick Connect there', () => {
        render(JELLYFIN);

        document.getElementById('quick-connect').click();

        expect(openConnectionDialogFor).toHaveBeenCalledWith('jellyfin', {address: '127.0.0.1', port: 8096, ssl: false});
        expect(startSignInFor).toHaveBeenCalledWith('');
        expect(requests).toEqual([]);
    });

    it('releases the sign-in when the test fails, so the server keeps no session', async () => {
        render(JELLYFIN);
        answers.push({ok: true, servers: [{grant: 'g-2'}]}, {ok: false, error: 'Jellyfin did not answer.'});

        document.getElementById('connect').click();
        await flush();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(requests[2]).toEqual({url: '/settings/connections/sign-in/cancel', form: undefined, json: {grants: ['g-2']}});
        expect(document.querySelector('[data-setup-found-status]').textContent).toBe('Jellyfin did not answer.');
    });
});

describe('a page that is left', () => {
    it('drops the sign-in of a row whose test is still running, once', async () => {
        render(JELLYFIN);
        let answerTest = () => {};
        const {requestJson} = await import('app/json-request');
        vi.mocked(requestJson).mockImplementationOnce(() => Promise.resolve({ok: true, data: {ok: true, servers: [{grant: 'g1'}]}, message: '', status: 200}))
            .mockImplementationOnce(() => new Promise(resolve => {
                answerTest = resolve;
            }));
        document.getElementById('connect').click();
        await flush();

        window.dispatchEvent(new Event('pagehide'));
        window.dispatchEvent(new Event('pagehide'));

        expect(requests).toEqual([{url: '/settings/connections/sign-in/cancel', form: undefined, json: {grants: ['g1']}}]);
        answerTest({ok: false, data: null, message: 'stopped', status: 0});
        await flush();
    });

    it('leaves a row alone once its save is asked for, because the save ends the sign-in itself', async () => {
        render(JELLYFIN);
        answers = [{ok: true, servers: [{grant: 'g2'}]}, {ok: true}];
        postForm.mockReturnValue(new Promise(() => {}));
        document.getElementById('connect').click();
        await flush();
        expect(postForm).toHaveBeenCalled();
        requests = [];

        window.dispatchEvent(new Event('pagehide'));

        expect(requests).toEqual([]);
    });
});

describe('a found app whose save does not happen', () => {
    const line = () => document.querySelector('[data-setup-found-status]').textContent;
    const connect = async () => {
        document.getElementById('connect').click();
        await flush();
        await flush();
    };

    it('names no connection it edits, so it never writes over one of the same name', async () => {
        render(SONARR);
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        await connect();

        expect(requests[0].form._prev_id).toBe('');
        expect(postForm.mock.calls[0][1]._prev_id).toBe('');
    });

    it('draws the rows again when another connection took its name', async () => {
        render(SONARR);
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        postForm.mockResolvedValue({ok: false, text: () => Promise.resolve(JSON.stringify({ok: false, error: 'Another connection is named Sonarr.', field: 'name'}))});

        await connect();

        expect(toastError).toHaveBeenCalledWith('Another connection is named Sonarr.');
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it('says why another refusal came, and keeps the row as it is', async () => {
        render(SONARR);
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        postForm.mockResolvedValue({ok: false, text: () => Promise.resolve('{"ok":false,"error":"The file could not be written."}')});

        await connect();

        expect([line(), refresh.mock.calls.length]).toEqual(['The file could not be written.', 0]);
    });

    it('says the browser is signed out, and releases the sign-in', async () => {
        render(JELLYFIN);
        answers.push({ok: true, servers: [{grant: 'g-3'}]}, {ok: true});
        postForm.mockResolvedValue({ok: true, redirected: true, text: () => Promise.resolve('<html>')});

        await connect();
        await flush();

        expect(line()).toContain('this browser is signed out');
        expect(requests.at(-1)).toEqual({url: '/settings/connections/sign-in/cancel', form: undefined, json: {grants: ['g-3']}});

        render(SONARR);
        answers.push('sign-in page');
        await connect();
        expect(line()).toContain('this browser is signed out');
    });

    it('says so when the save never reached the server', async () => {
        render(SONARR);
        postForm.mockRejectedValue(new TypeError('Failed to fetch'));

        await connect();

        expect(line()).toBe('The connection was not saved.');
        expect(document.getElementById('connect').disabled).toBe(false);
    });
});

describe('the dialog', () => {
    it('opens a found Plex on its address and starts the sign-in for that server', () => {
        render(`<form data-setup-found data-type="plex" data-name="Plex" data-ssl="0" data-server-id="machine-2">
            <input name="address" value="127.0.0.1:32400">
            <button type="button" id="sign-in" data-action="setup.account-sign-in">Sign In with Plex</button>
            <div data-setup-found-status></div></form>`);

        document.getElementById('sign-in').click();

        expect(openConnectionDialogFor).toHaveBeenCalledWith('plex', {address: '127.0.0.1', port: 32400, ssl: false});
        expect(startSignInFor).toHaveBeenCalledWith('machine-2');
    });

    it('opens the kind picker for Add Connection, and a service form for a typed button', () => {
        render('<button type="button" id="add" data-action="setup.add-connection">Add</button><button type="button" id="tmdb" data-action="setup.add-connection" data-type="themoviedb">Add TMDB</button>');

        document.getElementById('add').click();
        document.getElementById('tmdb').click();

        expect(openConnectionDialog).toHaveBeenCalledWith(null);
        expect(openConnectionDialogFor).toHaveBeenCalledWith('themoviedb', null);
    });

    it('draws the apps again after the dialog saves', () => {
        render('');
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        const form = document.getElementById('connection-form');

        form.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {requestConfig: {path: '/settings/connections/upsert'}}}));
        form.dispatchEvent(new CustomEvent('htmx:afterRequest', {detail: {requestConfig: {path: '/settings/connections/upsert'}, successful: true}}));
        form.dispatchEvent(new CustomEvent('htmx:afterRequest', {detail: {requestConfig: {path: '/settings/connections/upsert'}, successful: false}}));

        expect(refresh).toHaveBeenCalledTimes(1);
    });
});

describe('a metadata provider the dialog saved', () => {
    const PROVIDERS = `
        <form data-setup-form>
            <div class="setup-row" id="setup-provider-themoviedb"><button type="button" id="add-tmdb" data-action="setup.add-connection" data-type="themoviedb">Add TMDB</button></div>
            <div class="setup-row" id="setup-provider-thetvdb"><input type="checkbox" name="provider[thetvdb]" value="1"></div>
        </form>`;
    const DRAWN = '<div class="setup-row" id="setup-provider-themoviedb"><input type="hidden" name="provider[themoviedb]" value="0"><input type="checkbox" id="tmdb" name="provider[themoviedb]" value="1" checked></div>';

    /** Saves a connection of `type` in the dialog, and answers once the row was drawn. */
    const saveInDialog = async (type) => {
        const form = document.getElementById('connection-form');
        form.innerHTML = `<input name="type" value="${type}">`;
        form.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {requestConfig: {path: '/settings/connections/upsert'}}}));
        form.dispatchEvent(new CustomEvent('htmx:afterRequest', {detail: {requestConfig: {path: '/settings/connections/upsert'}, successful: true}}));
        await flush();
    };

    const ajax = vi.fn((method, url, {target}) => {
        target.outerHTML = DRAWN;
        return Promise.resolve();
    });
    const reload = vi.fn();
    const realLocation = window.location;

    beforeEach(() => {
        ajax.mockClear();
        reload.mockReset();
        window.htmx = {ajax};
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: {pathname: '/setup/connections', search: '?first_run=1', reload},
        });
        render(SONARR);
        document.querySelector('[data-setup-connections]').insertAdjacentHTML('beforeend', PROVIDERS);
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        delete window.htmx;
    });

    it('draws its own row again, and keeps what is typed in the found rows', async () => {
        const key = document.querySelector('form[data-setup-found] [name="api_key"]');
        key.value = 'typed-key';
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        const drawn = vi.fn();
        document.addEventListener('setup-fields-drawn', (event) => drawn(event.detail.names), {once: true});

        await saveInDialog('themoviedb');

        expect(reload).not.toHaveBeenCalled();
        expect(ajax).toHaveBeenCalledWith('GET', '/setup/connections?first_run=1', expect.objectContaining({select: '#setup-provider-themoviedb', swap: 'outerHTML'}));
        expect(document.getElementById('tmdb')).not.toBeNull();
        expect(document.querySelector('form[data-setup-found] [name="api_key"]')).toBe(key);
        expect(key.value).toBe('typed-key');
        expect(refresh).not.toHaveBeenCalled();
        expect(drawn).toHaveBeenCalledWith(['provider[themoviedb]']);
    });

    it('moves the focus from the row that was replaced to its switch, and from nowhere else', async () => {
        document.getElementById('add-tmdb').focus();
        await saveInDialog('themoviedb');
        expect(document.activeElement).toBe(document.getElementById('tmdb'));

        const key = document.querySelector('form[data-setup-found] [name="api_key"]');
        key.focus();
        await saveInDialog('themoviedb');
        expect(document.activeElement).toBe(key);
    });

    it('keeps the step and says so when the row could not be drawn', async () => {
        ajax.mockImplementationOnce(() => Promise.reject(new Error('refused')));
        ajax.mockImplementationOnce(() => Promise.resolve());
        const drawn = vi.fn();
        document.addEventListener('setup-fields-drawn', drawn);

        await saveInDialog('themoviedb');
        await saveInDialog('themoviedb');

        document.removeEventListener('setup-fields-drawn', drawn);
        expect(toastError).toHaveBeenCalledTimes(2);
        expect(drawn).not.toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();
    });

    it('loads the page again when the answer held no such row', async () => {
        ajax.mockImplementationOnce((method, url, {target}) => {
            target.remove();
            return Promise.resolve();
        });

        await saveInDialog('themoviedb');

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('asks for nothing where the step draws no such row', async () => {
        document.getElementById('setup-provider-themoviedb').remove();
        await saveInDialog('themoviedb');
        expect(ajax).not.toHaveBeenCalled();
    });
});

describe('the rows drawn again', () => {
    const row = (type, name, port, value = '') => `
        <form data-setup-found data-type="${type}" data-name="${name}" data-ssl="0" data-server-id="">
            <div class="setup-conn__fields">
                <input name="address" value="127.0.0.1:${port}"><input type="password" name="api_key" value="${value}">
                <button type="submit">Connect</button>
                <div data-setup-found-status></div>
            </div>
        </form>`;
    const BOTH = row('sonarr', 'Sonarr', 8989) + row('radarr', 'Radarr', 7878);
    const form = (type) => document.querySelector(`form[data-type="${type}"]`);
    const key = (type) => form(type).elements.namedItem('api_key');
    const line = (type) => form(type).querySelector('[data-setup-found-status]').textContent;
    const connect = (type) => form(type).querySelector('button[type="submit"]').click();

    /** Draws the apps again as htmx does, and answers whether it swapped. */
    const draw = (html) => {
        const apps = document.getElementById('setup-apps');
        const detail = {shouldSwap: true};
        apps.dispatchEvent(new CustomEvent('htmx:beforeSwap', {bubbles: true, detail}));
        if (detail.shouldSwap) {
            apps.innerHTML = html;
            apps.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        }
        return detail.shouldSwap;
    };

    /** Counts the drawings asked for. */
    const watch = () => {
        const refresh = vi.fn();
        document.getElementById('setup-apps').addEventListener('setup-apps-refresh', refresh);
        return refresh;
    };

    const settle = async () => {
        for (let i = 0; i < 4; i++) {
            await flush();
        }
    };

    it('keep what was typed, the focus, and the caret, in the page alone', () => {
        render(BOTH);
        key('sonarr').value = 'typed-key-sonarr';
        key('radarr').value = 'typed-key-radarr';
        form('radarr').elements.namedItem('address').value = 'nas.lan:7878';
        key('radarr').focus();
        key('radarr').setSelectionRange(2, 5);

        expect(draw(row('radarr', 'Radarr', 7878) + row('sonarr', 'Sonarr', 8989))).toBe(true);

        expect([key('sonarr').value, key('radarr').value]).toEqual(['typed-key-sonarr', 'typed-key-radarr']);
        expect(form('radarr').elements.namedItem('address').value).toBe('nas.lan:7878');
        expect(document.activeElement).toBe(key('radarr'));
        expect([key('radarr').selectionStart, key('radarr').selectionEnd]).toEqual([2, 5]);
        expect(document.body.innerHTML).not.toContain('typed-key');
        expect(JSON.stringify({...localStorage, ...sessionStorage})).not.toContain('typed-key');
        expect(requests).toEqual([]);
        expect(postForm).not.toHaveBeenCalled();
    });

    it('give a row nothing that another row or another address held', () => {
        render(row('sonarr', 'Sonarr', 8989));
        key('sonarr').value = 'typed-key';

        draw(row('radarr', 'Radarr', 7878) + row('sonarr', 'Sonarr', 8990));

        expect([key('radarr').value, key('sonarr').value]).toEqual(['', '']);
    });

    it("keep a Jellyfin row's pasted key and its username", () => {
        render(JELLYFIN);
        document.querySelector('input[name="api_key"]').value = 'pasted';
        document.querySelector('input[name="username"]').value = 'owner';

        draw(JELLYFIN);

        expect(document.querySelector('[data-setup-key-field]').hidden).toBe(false);
        expect(document.querySelector('[data-setup-sign-in-field]').hidden).toBe(false);
        expect(document.querySelector('input[name="api_key"]').value).toBe('pasted');
        expect(document.querySelector('input[name="username"]').value).toBe('owner');
    });

    it('wait for a Connect in flight, whose refusal they then keep', async () => {
        render(BOTH);
        const refresh = watch();
        key('sonarr').value = 'good';
        key('radarr').value = 'wrong';
        let refuse = () => {};
        requestJson.mockImplementationOnce(() => Promise.resolve({ok: true, data: {ok: true}, message: '', status: 200}));
        requestJson.mockImplementationOnce(() => new Promise(resolve => {
            refuse = () => resolve({ok: false, data: {ok: false, error: 'Radarr refused the API key.'}, message: '', status: 400});
        }));
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        connect('sonarr');
        connect('radarr');
        await settle();

        expect(refresh).not.toHaveBeenCalled();
        expect(form('sonarr').querySelector('button').disabled).toBe(true);

        refuse();
        await settle();

        expect(refresh).toHaveBeenCalledTimes(1);
        draw(row('radarr', 'Radarr', 7878));
        expect([key('radarr').value, line('radarr')]).toEqual(['wrong', 'Radarr refused the API key.']);
    });

    it('drop an answer that lands while a row connects, and ask again after', async () => {
        render(BOTH);
        const refresh = watch();
        let refuse = () => {};
        requestJson.mockImplementationOnce(() => new Promise(resolve => {
            refuse = () => resolve({ok: false, data: {ok: false, error: 'Radarr refused the API key.'}, message: '', status: 400});
        }));

        connect('radarr');
        await settle();
        expect(draw(BOTH)).toBe(false);

        refuse();
        await settle();

        expect(refresh).toHaveBeenCalledTimes(1);
        expect(line('radarr')).toBe('Radarr refused the API key.');
    });

    it('give a connected row its button back when they could not be drawn', async () => {
        render(row('sonarr', 'Sonarr', 8989));
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});
        connect('sonarr');
        await settle();
        expect(form('sonarr').querySelector('button').disabled).toBe(true);

        document.getElementById('setup-apps').dispatchEvent(new CustomEvent('htmx:responseError', {bubbles: true}));

        expect(form('sonarr').querySelector('button').disabled).toBe(false);
    });

    it('carry no key of the row that connected to an app drawn in its place', async () => {
        render(row('sonarr', 'Sonarr', 8989));
        key('sonarr').value = 'typed-key';
        postForm.mockResolvedValue({ok: true, text: () => Promise.resolve('')});

        connect('sonarr');
        await settle();
        draw(row('sonarr', 'Sonarr 2', 8989));

        expect(key('sonarr').value).toBe('');
    });
});

describe('the choices for every connection', () => {
    /** The section as the server draws it, with Plex on and Jellyfin off. */
    const EVERY = (scanChecked = '') => `
        <form data-setup-form data-setup-every-connection data-save-url="/setup/connections/every-connection">
            <div class="setup-row" data-setup-every-row>
                <span data-setup-differs><strong>Differs by connection.</strong> <span data-setup-differs-text>Plex has Off, and Sonarr has All Changes.</span></span>
                ${['off', 'app', 'all'].map(value => `<input type="radio" name="scan_requests" value="${value}"${scanChecked === value ? ' checked' : ''}>`).join('')}
            </div>
            <div class="setup-row" data-setup-every-row>
                <span data-setup-differs><strong>Differs by connection.</strong> <span data-setup-differs-text>It is on for Plex, and off for Jellyfin.</span></span>
                <label class="switch"><input type="hidden" name="allow[watch_history]" value=""><input type="checkbox" role="switch" name="allow[watch_history]" value="1"></label>
            </div>
        </form>`;
    const every = () => document.querySelector('form[data-setup-every-connection]');
    const posted = () => [...new FormData(every()).entries()].map(([name, value]) => `${name}=${value}`);
    const draw = (html) => {
        const apps = document.getElementById('setup-apps');
        apps.dispatchEvent(new CustomEvent('htmx:beforeSwap', {bubbles: true, detail: {shouldSwap: true}}));
        apps.innerHTML = html;
        apps.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
    };
    const change = (input) => input.dispatchEvent(new Event('change', {bubbles: true}));

    it('tells the step its fields were drawn, so they count as what the settings hold', () => {
        render('');
        const drawn = vi.fn();
        document.querySelector('[data-setup-connections]').addEventListener('setup-fields-drawn', drawn);

        draw(EVERY());

        expect(drawn).toHaveBeenCalledTimes(1);
        expect(drawn.mock.calls[0][0].target).toBe(every());
        expect(drawn.mock.calls[0][0].detail.names).toEqual(['scan_requests', 'allow[watch_history]']);
    });

    it('turns a touched switch whose connections differ into one value for every connection', () => {
        render(EVERY());
        expect(posted()).toEqual(['allow[watch_history]=']);
        const toggle = every().querySelector('input[type="checkbox"]');

        toggle.checked = true;
        change(toggle);
        toggle.checked = false;
        change(toggle);

        expect(posted()).toEqual(['allow[watch_history]=0']);
        const note = toggle.closest('[data-setup-every-row]').querySelector('[data-setup-differs]');
        expect(note.textContent).toBe('Saving the step sets every connection to this choice.');
    });

    it('keeps a touched choice when the apps are drawn again', () => {
        render(EVERY());
        const all = every().querySelector('input[value="all"]');
        all.checked = true;
        change(all);

        draw(EVERY());

        expect(every().querySelector('input[value="all"]').checked).toBe(true);
        expect(every().querySelectorAll('[data-setup-differs]')[0].textContent).toBe('Saving the step sets every connection to this choice.');
        expect(posted()).toEqual(['scan_requests=all', 'allow[watch_history]=']);
    });

    /**
     * A switch turned on with Plex alone, then Jellyfin and Emby added under Your Apps before the
     * step is saved. The new drawing names all three, each still off, and the switch stays on, so
     * the step's save sets the three servers.
     */
    it('keeps a switch turned on when Jellyfin and Emby are added before the save', () => {
        const permission = (appliesTo) => `
            <form data-setup-form data-setup-every-connection data-setup-changed-only data-save-url="/setup/connections/every-connection">
                <div class="setup-row" data-setup-every-row>
                    <span class="setup-row__desc">It applies to ${appliesTo}.</span>
                    <label class="switch"><input type="hidden" name="allow[episode_orders]" value="0"><input type="checkbox" role="switch" name="allow[episode_orders]" value="1"></label>
                </div>
            </form>`;
        render(permission('Plex'));
        const toggle = every().querySelector('input[type="checkbox"]');
        toggle.checked = true;
        change(toggle);

        draw(permission('Plex, Jellyfin, and Emby'));

        expect(every().querySelector('.setup-row__desc').textContent).toBe('It applies to Plex, Jellyfin, and Emby.');
        expect(every().querySelector('input[type="checkbox"]').checked).toBe(true);
        expect(every().querySelector('[data-setup-every-row]').hasAttribute('data-setup-touched')).toBe(true);
        expect(posted()).toEqual(['allow[episode_orders]=0', 'allow[episode_orders]=1']);
    });
});

describe('the comparison of settings between the apps', () => {
    const MATCH = `
        <div id="setup-match" class="setup-match">
            <button type="button" data-action="setup.match-other-apps" aria-expanded="false"
                    data-label-more="Show Plex and Radarr Too" data-label-fewer="Show Only Your Apps">Show Plex and Radarr Too</button>
            <div class="setup-match__app" data-setup-match-other hidden>Plex</div>
            <div class="setup-match__app">Sonarr</div>
            <div class="setup-match__app" data-setup-match-other hidden>Radarr</div>
            <div class="setup-match__app">Tabularr</div>
        </div>
        <div class="setup-match__app" data-setup-match-other hidden>outside</div>`;
    const hidden = () => [...document.querySelectorAll('.setup-match__app')].map(line => line.hidden);

    it('shows the lines of the other apps in every card, and hides them again', () => {
        render(MATCH);
        const button = document.querySelector('[data-action="setup.match-other-apps"]');

        button.click();
        expect(hidden()).toEqual([false, false, false, false, true]);
        expect(button.getAttribute('aria-expanded')).toBe('true');
        expect(button.textContent).toBe('Show Only Your Apps');

        button.click();
        expect(hidden()).toEqual([true, false, true, false, true]);
        expect(button.getAttribute('aria-expanded')).toBe('false');
        expect(button.textContent).toBe('Show Plex and Radarr Too');
    });

    it('works on a button the page drew after the step started', () => {
        render('');
        document.getElementById('setup-apps').innerHTML = MATCH;

        toggleOtherApps(document.querySelector('[data-action="setup.match-other-apps"]'));

        expect(hidden()).toEqual([false, false, false, false, true]);
    });
});

describe('the folder watching warning of the choices for every connection', () => {
    const WARNINGS = {off: 'New and moved files stay unknown to Plex until its next scan.', app: 'Files added or moved outside Tabularr stay unknown to Plex until its next scan.'};
    const EVERY = `
        <form data-setup-form data-setup-every-connection data-setup-changed-only data-save-url="/setup/connections/every-connection">
            <div class="setup-row" data-setup-every-row>
                <p data-setup-scan-warning data-setup-scan-warnings='${JSON.stringify(WARNINGS)}'>${WARNINGS.app}</p>
                ${['off', 'app', 'all'].map(value => `<input type="radio" name="scan_requests" value="${value}"${value === 'app' ? ' checked' : ''}>`).join('')}
            </div>
        </form>`;
    const warning = () => /** @type {HTMLElement} */ (document.querySelector('[data-setup-scan-warning]'));
    const choose = (value) => {
        const input = /** @type {HTMLInputElement} */ (document.querySelector(`input[name="scan_requests"][value="${value}"]`));
        input.checked = true;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    };

    it('follows the chosen Scan Requests, as a connection\'s own dialog does', () => {
        render(EVERY);

        choose('all');
        expect(warning().hidden).toBe(true);
        expect(warning().textContent).toBe('');

        choose('off');
        expect(warning().hidden).toBe(false);
        expect(warning().textContent).toBe(WARNINGS.off);
    });
});
