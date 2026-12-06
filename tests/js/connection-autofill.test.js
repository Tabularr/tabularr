/**
 * Tests for the connection dialog's autofill: the finder, the key's location and the sign-ins.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

/** @type {Map<string, Function>} */
const registeredActions = new Map();

vi.mock('app/actions', () => ({
    registerActions: vi.fn((map) => {
        Object.entries(map).forEach(([name, handler]) => registeredActions.set(name, handler));
    }),
}));

/** @type {Array<{url: string, body: *}>} */
let requests = [];
/** Whether each request outlives the page. @type {boolean[]} */
let keptAlive = [];
/** @type {Array<*>} */
let answers = [];

vi.mock('app/json-request', () => ({
    requestJson: vi.fn((url, options) => {
        requests.push({url, body: options?.json});
        keptAlive.push(options?.keepalive === true);
        const data = answers.shift() ?? {ok: true};
        return Promise.resolve({ok: data.ok !== false, data, message: data.error || '', status: 200});
    }),
}));

/** Whether the page runs in the desktop window, and what the shell's browser opener does. */
let inShell = false;
/** @type {import('vitest').Mock} */
let openInBrowser = vi.fn(() => Promise.resolve());

vi.mock('app/desktop-shell', () => ({
    isDesktopShell: () => inShell,
    openInBrowser: (url) => openInBrowser(url),
}));

const DATA = {
    keyLocations: {
        sonarr: {steps: 'Settings → General → Security → API Key', page: '/settings/general', on_service: true},
        themoviedb: {steps: 'Settings → API', page: 'https://www.themoviedb.org/settings/api', on_service: false},
        jellyfin: {steps: 'Dashboard → API Keys', page: '/web/#/dashboard/keys', on_service: true, creates: true},
        bazarr: {steps: 'Settings → Application → General → Security → API Key', page: '/settings/general', on_service: true, earlier_steps: 'Settings → General → Security → API Key', earlier_versions: 'before 1.6.1'},
    },
    signIns: {
        plex: {label: 'Sign In with Plex', returns_here: true, needs_address: false, site: 'plex.tv'},
        jellyfin: {label: 'Use Quick Connect', returns_here: false, needs_address: true},
    },
    loginTypes: ['jellyfin', 'emby'],
    signInHelp: {plex: 'Plex help.', jellyfin: 'Jellyfin help.', emby: 'Emby help.'},
    signInHelpInBrowser: {plex: 'Plex help in the desktop window.'},
};

function render() {
    document.body.innerHTML = `
        <section id="connection-finder" hidden>
            <form id="connection-finder-form"><input id="connection-finder-host"><button type="submit">Search</button></form>
            <p id="connection-finder-status"></p>
            <div id="connection-finder-results"></div>
        </section>
        <form id="connection-form">
            <input id="connection-address"><input id="connection-port"><input id="connection-ssl" type="checkbox">
            <input id="connection-base-url"><input id="connection-web-url">
            <div id="connection-sign-in-row" hidden><p data-connection-sign-in-help></p><p data-connection-sign-in-replaces hidden></p><div id="connection-sign-in-first"></div></div>
            <div id="connection-sign-in-row-after" hidden><p data-connection-sign-in-help></p><p data-connection-sign-in-replaces hidden></p><div id="connection-sign-in-after"></div></div>
            <div id="connection-sign-in-or" hidden><span>OR</span></div>
            <div id="connection-api-key-row"></div>
            <div id="connection-after-key"></div>
            <input id="connection-api-key-grant" value="">
            <p id="connection-api-key-location" hidden><span id="connection-api-key-location-text"></span><a id="connection-api-key-location-link" hidden></a></p>
            <div id="connection-key-slot"><div id="connection-sign-in" hidden>
                <div id="connection-sign-in-password" hidden><input id="connection-sign-in-username"><input id="connection-sign-in-secret" type="password"></div>
                <button type="button" id="connection-sign-in-password-submit" hidden>Sign In</button>
                <button type="button" id="connection-sign-in-start"></button>
                <button type="button" id="connection-sign-in-continue" hidden>Continue</button>
                <p id="connection-sign-in-code" hidden><code id="connection-sign-in-code-value"></code><a id="connection-sign-in-approve"></a></p>
                <p id="connection-sign-in-status" hidden></p>
                <div id="connection-sign-in-servers" hidden></div>
            </div></div>
        </form>
        <script type="application/json" id="connection-autofill-data">${JSON.stringify(DATA)}</script>`;
}

/** @param {string} id @returns {*} */
const el = (id) => document.getElementById(id);

const flush = () => new Promise(resolve => setTimeout(resolve, 0));

let hooks;
let module;

beforeEach(async () => {
    vi.resetModules();
    registeredActions.clear();
    requests = [];
    keptAlive = [];
    answers = [];
    inShell = false;
    openInBrowser = vi.fn(() => Promise.resolve());
    render();
    hooks = {
        chooseService: vi.fn(() => true),
        fillTarget: vi.fn(target => {
            el('connection-address').value = target.address;
            el('connection-port').value = String(target.port);
            el('connection-ssl').checked = target.ssl;
        }),
        formData: () => ({
            type: 'x',
            address: el('connection-address').value,
            port: el('connection-port').value,
            ssl: el('connection-ssl').checked,
            base_url: el('connection-base-url').value,
            web_url: el('connection-web-url').value,
        }),
        serviceLabel: (type) => ({sonarr: 'Sonarr', bazarr: 'Bazarr', plex: 'Plex', jellyfin: 'Jellyfin', emby: 'Emby', themoviedb: 'TMDB'})[type] || '',
        serviceLogo: () => null,
        grantChanged: vi.fn(),
    };
    module = await import('app/connection-autofill');
    module.initConnectionAutofill(hooks);
});

afterEach(() => {
    // Each test loads the module anew, so the one that goes drops what it held.
    window.dispatchEvent(new Event('pagehide'));
    vi.unstubAllGlobals();
});

describe('the finder', () => {
    it('asks this computer once when it first shows, and fills the form from a found service', async () => {
        answers.push({ok: true, services: [{type: 'sonarr', label: 'Sonarr', address: '127.0.0.1', port: 8989, ssl: false, name: '', version: '', added: ''}]});

        module.showFinder(true);
        await flush();
        module.showFinder(false);
        module.showFinder(true);

        expect(requests).toEqual([{url: '/settings/connections/detect', body: {host: ''}}]);
        const found = el('connection-finder-results').querySelector('button');
        expect(found.textContent).toContain('127.0.0.1:8989');
        found.click();
        expect(hooks.chooseService).toHaveBeenCalledWith('sonarr');
        expect(hooks.fillTarget).toHaveBeenCalledWith({address: '127.0.0.1', port: 8989, ssl: false});
    });

    it('searches the host the user typed and says when nothing answered', async () => {
        answers.push({ok: true, services: []}, {ok: true, services: []});
        module.showFinder(true);
        el('connection-finder-host').value = ' nas.lan ';
        el('connection-finder-form').dispatchEvent(new Event('submit', {cancelable: true}));
        await flush();

        expect(requests[1]).toEqual({url: '/settings/connections/detect', body: {host: 'nas.lan'}});
        expect(el('connection-finder-status').textContent).toContain('No service answered on nas.lan');
    });
});

describe('where the key is', () => {
    it('links to the page on the address entered', () => {
        el('connection-address').value = 'nas.lan';
        el('connection-port').value = '8989';
        module.applyAutofillType('sonarr');

        expect(el('connection-api-key-location').hidden).toBe(false);
        expect(el('connection-api-key-location-text').textContent).toBe('Sonarr shows its key under Settings → General → Security → API Key.');
        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('http://nas.lan:8989/settings/general');
        expect(el('connection-api-key-location-link').textContent).toBe('Open in Sonarr');
    });

    it('names the path of an earlier version that shows the key elsewhere', () => {
        el('connection-address').value = 'nas.lan';
        el('connection-port').value = '6767';
        module.applyAutofillType('bazarr');

        expect(el('connection-api-key-location-text').textContent).toBe('Bazarr shows its key under Settings → Application → General → Security → API Key, and Bazarr before 1.6.1 under Settings → General → Security → API Key.');
        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('http://nas.lan:6767/settings/general');
    });

    it('says a media server makes its key, and links to that page on the server', () => {
        el('connection-address').value = 'media.lan';
        el('connection-port').value = '8096';
        module.applyAutofillType('jellyfin');

        expect(el('connection-api-key-location-text').textContent).toBe('Create a key in Jellyfin under Dashboard → API Keys.');
        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('http://media.lan:8096/web/#/dashboard/keys');
        expect(el('connection-sign-in').hidden).toBe(false);
    });

    it('links a service on the app\'s own computer at the host the browser reached the app by', () => {
        el('connection-address').value = '127.0.0.1';
        el('connection-port').value = '8989';
        module.applyAutofillType('sonarr');

        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('http://' + window.location.hostname + ':8989/settings/general');
    });

    it('prefers the Web URL and hides the link while there is no address', () => {
        module.applyAutofillType('sonarr');
        expect(el('connection-api-key-location-link').hidden).toBe(true);

        el('connection-web-url').value = 'https://sonarr.example.com/';
        el('connection-web-url').dispatchEvent(new Event('input'));
        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('https://sonarr.example.com/settings/general');
    });

    it('links to a provider\'s own site', () => {
        module.applyAutofillType('themoviedb');

        expect(el('connection-api-key-location-link').getAttribute('href')).toBe('https://www.themoviedb.org/settings/api');
        expect(el('connection-api-key-location-link').textContent).toBe('Visit themoviedb.org');
    });

    it('says nothing for a type with no location', () => {
        module.applyAutofillType('tdarr');

        expect(el('connection-api-key-location').hidden).toBe(true);
        expect(el('connection-sign-in').hidden).toBe(true);
    });
});

describe('Quick Connect', () => {
    it('shows the code, waits for approval, then carries the grant', async () => {
        el('connection-address').value = '10.0.0.5';
        el('connection-port').value = '8096';
        module.applyAutofillType('jellyfin');
        expect(el('connection-sign-in-start').textContent).toBe('Use Quick Connect');
        expect(el('connection-sign-in-row').hidden).toBe(true);
        expect(el('connection-sign-in-row-after').hidden).toBe(false);
        expect(el('connection-sign-in').parentElement.id).toBe('connection-sign-in-after');

        answers.push({ok: true, sign_in: 'si-1', code: '123456', approve_url: 'http://127.0.0.1:8096/web/#/quickconnect', returns_here: false});
        registeredActions.get('connections.sign-in-start')();
        await flush();
        expect(el('connection-sign-in-code').hidden).toBe(false);
        expect(el('connection-sign-in-code-value').textContent).toBe('123456');
        expect(el('connection-sign-in-approve').getAttribute('href')).toBe('http://' + window.location.hostname + ':8096/web/#/quickconnect');

        answers.push({ok: true, pending: true, message: 'Jellyfin has not approved the code yet.'});
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        expect(el('connection-sign-in-status').textContent).toBe('Jellyfin has not approved the code yet.');
        expect(el('connection-api-key-grant').value).toBe('');

        answers.push({ok: true, pending: false, servers: [{name: '', owned: true, grant: 'g-1', key_at_save: true, addresses: [{address: '10.0.0.5', port: 8096, ssl: false, local: true}]}]});
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        expect(requests.map(request => request.url)).toEqual([
            '/settings/connections/sign-in/start', '/settings/connections/sign-in/finish', '/settings/connections/sign-in/finish',
        ]);
        expect(requests[1].body).toEqual({sign_in: 'si-1'});
        expect(el('connection-api-key-grant').value).toBe('g-1');
        expect(hooks.grantChanged).toHaveBeenCalled();
        expect(el('connection-sign-in-status').textContent).toBe('Jellyfin accepted the sign-in. When you save the connection, Tabularr creates an API key named Tabularr, so leave API Key blank.');
        expect(hooks.fillTarget).not.toHaveBeenCalled();

        el('connection-address').value = 'elsewhere.lan';
        el('connection-address').dispatchEvent(new Event('input'));
        expect(el('connection-sign-in-status').textContent).toContain('belongs to another address');
        el('connection-address').value = '10.0.0.5';
        el('connection-address').dispatchEvent(new Event('input'));
        expect(el('connection-sign-in-status').textContent).toBe('Jellyfin accepted the sign-in. When you save the connection, Tabularr creates an API key named Tabularr, so leave API Key blank.');
    });
});

describe('the Account rows', () => {
    it('show Plex\'s sign-in under Display Name, and a password sign-in above the key', () => {
        module.applyAutofillType('plex');
        expect([el('connection-sign-in-row').hidden, el('connection-sign-in-row-after').hidden]).toEqual([false, true]);
        expect(el('connection-sign-in').parentElement.id).toBe('connection-sign-in-first');
        expect([el('connection-sign-in-password').hidden, el('connection-sign-in-password-submit').hidden, el('connection-sign-in-start').hidden]).toEqual([true, true, false]);
        expect(el('connection-sign-in-row').querySelector('[data-connection-sign-in-help]').textContent).toBe('Plex help.');

        module.applyAutofillType('emby');
        expect([el('connection-sign-in-row').hidden, el('connection-sign-in-row-after').hidden]).toEqual([true, false]);
        expect(el('connection-sign-in').parentElement.id).toBe('connection-sign-in-after');
        expect([el('connection-sign-in-password').hidden, el('connection-sign-in-password-submit').hidden, el('connection-sign-in-start').hidden]).toEqual([false, false, true]);
        expect(el('connection-sign-in-password-submit').textContent).toBe('Sign In');
        expect(el('connection-sign-in-row-after').querySelector('[data-connection-sign-in-help]').textContent).toBe('Emby help.');

        module.applyAutofillType('jellyfin');
        expect([el('connection-sign-in-password').hidden, el('connection-sign-in-start').hidden]).toEqual([false, false]);

        module.applyAutofillType('sonarr');
        expect([el('connection-sign-in-row').hidden, el('connection-sign-in-row-after').hidden, el('connection-sign-in').hidden]).toEqual([true, true, true]);
    });

    /**
     * In the desktop window plex.tv opens in the web browser, whose page says only that the
     * sign-in succeeded, so the Account row says before the click to come back to this window.
     */
    it('say in the desktop window that the sign-in page opens in the web browser', () => {
        inShell = true;
        module.applyAutofillType('plex');
        expect(el('connection-sign-in-row').querySelector('[data-connection-sign-in-help]').textContent).toBe('Plex help in the desktop window.');

        module.applyAutofillType('emby');
        expect(el('connection-sign-in-row-after').querySelector('[data-connection-sign-in-help]').textContent).toBe('Emby help.');
    });

    it('put the key right under the sign-in, with the OR line between them, and back in its place for a type that signs in nowhere', () => {
        const order = () => [...el('connection-form').children].map(child => child.id).filter(id => /sign-in-row|sign-in-or|api-key-row|after-key/.test(id));

        module.applyAutofillType('plex');
        expect(order()).toEqual(['connection-sign-in-row', 'connection-sign-in-or', 'connection-api-key-row', 'connection-sign-in-row-after', 'connection-after-key']);
        expect(el('connection-sign-in-or').hidden).toBe(false);

        module.applyAutofillType('emby');
        expect(order()).toEqual(['connection-sign-in-row', 'connection-sign-in-row-after', 'connection-sign-in-or', 'connection-api-key-row', 'connection-after-key']);
        expect(el('connection-sign-in-or').hidden).toBe(false);

        module.applyAutofillType('plex');
        module.applyAutofillType('sonarr');
        expect(order()).toEqual(['connection-sign-in-row', 'connection-sign-in-row-after', 'connection-sign-in-or', 'connection-api-key-row', 'connection-after-key']);
        expect(el('connection-sign-in-or').hidden).toBe(true);
    });
});

describe('the key an earlier sign-in created', () => {
    const replaces = (row) => el(row).querySelector('[data-connection-sign-in-replaces]').hidden;

    it('is said to be deleted by a new sign-in, before it, only while a connection whose key a sign-in created is edited', () => {
        module.setKeyFromSignIn(true);
        module.applyAutofillType('emby');
        expect(replaces('connection-sign-in-row-after')).toBe(false);

        module.applyAutofillType('jellyfin');
        expect(replaces('connection-sign-in-row-after')).toBe(false);

        // Plex keeps the server's own token, which a new sign-in does not delete.
        module.applyAutofillType('plex');
        expect([replaces('connection-sign-in-row'), replaces('connection-sign-in-row-after')]).toEqual([true, true]);

        module.applyAutofillType('sonarr');
        expect([replaces('connection-sign-in-row'), replaces('connection-sign-in-row-after')]).toEqual([true, true]);

        module.setKeyFromSignIn(false);
        module.applyAutofillType('emby');
        expect(replaces('connection-sign-in-row-after')).toBe(true);
    });

    it('is forgotten when the dialog opens again', () => {
        module.setKeyFromSignIn(true);
        module.resetAutofill();
        module.applyAutofillType('emby');

        expect(replaces('connection-sign-in-row-after')).toBe(true);
    });
});

describe('a username and password', () => {
    const typeIn = (username, password) => {
        el('connection-sign-in-username').value = username;
        el('connection-sign-in-secret').value = password;
    };
    const signedIn = (grant) => ({ok: true, pending: false, servers: [{name: '', owned: true, id: '', grant, key_at_save: true, addresses: [{address: '10.0.0.5', port: 8097, ssl: false, local: true}]}]});

    beforeEach(() => {
        el('connection-address').value = '10.0.0.5';
        el('connection-port').value = '8097';
        module.applyAutofillType('emby');
    });

    it('signs in, carries the grant, and empties the password', async () => {
        typeIn(' admin ', 'secret');
        answers.push(signedIn('g-1'));

        registeredActions.get('connections.sign-in-password')();
        await flush();

        expect(requests).toEqual([{url: '/settings/connections/sign-in/password', body: {type: 'x', address: '10.0.0.5', port: '8097', ssl: false, base_url: '', username: 'admin', password: 'secret'}}]);
        expect(el('connection-api-key-grant').value).toBe('g-1');
        expect(el('connection-sign-in-secret').value).toBe('');
        expect(el('connection-sign-in-status').textContent).toBe('Emby accepted the sign-in. When you save the connection, Tabularr creates an API key named Tabularr, so leave API Key blank.');
    });

    it('says why a sign-in was refused, empties the password, and carries no grant', async () => {
        typeIn('admin', 'wrong');
        answers.push({ok: false, error: 'Emby did not accept this username and password.'});

        registeredActions.get('connections.sign-in-password')();
        await flush();

        expect(el('connection-sign-in-status').textContent).toBe('Emby did not accept this username and password.');
        expect([el('connection-api-key-grant').value, el('connection-sign-in-secret').value]).toEqual(['', '']);
    });

    it('asks for the address and the username before it sends anything', async () => {
        el('connection-address').value = '';
        typeIn('admin', 'secret');
        registeredActions.get('connections.sign-in-password')();
        expect(el('connection-sign-in-status').textContent).toBe('Enter the address of the Emby server above first.');

        el('connection-address').value = '10.0.0.5';
        typeIn(' ', 'secret');
        registeredActions.get('connections.sign-in-password')();
        expect(el('connection-sign-in-status').textContent).toBe('Enter the username of an administrator of Emby.');
        expect(requests).toEqual([]);
    });

    it('drops the sign-in a second one replaces, so its session ends on the server', async () => {
        typeIn('admin', 'secret');
        answers.push(signedIn('g-1'));
        registeredActions.get('connections.sign-in-password')();
        await flush();

        typeIn('admin', 'secret');
        answers.push({ok: true}, signedIn('g-2'));
        registeredActions.get('connections.sign-in-password')();
        await flush();

        expect(requests[1]).toEqual({url: '/settings/connections/sign-in/cancel', body: {sign_in: '', grants: ['g-1']}});
        expect(el('connection-api-key-grant').value).toBe('g-2');
    });

    it('drops a sign-in whose answer comes after the dialog moved on', async () => {
        typeIn('admin', 'secret');
        answers.push(signedIn('g-late'));
        registeredActions.get('connections.sign-in-password')();
        module.resetAutofill();
        await flush();

        expect(requests.at(-1)).toEqual({url: '/settings/connections/sign-in/cancel', body: {sign_in: '', grants: ['g-late']}});
        expect(keptAlive.at(-1)).toBe(true);
        expect(el('connection-api-key-grant').value).toBe('');
    });

    it('empties the username and the password when the dialog moves to another server type', () => {
        typeIn('admin', 'secret');

        module.applyAutofillType('jellyfin');

        expect([el('connection-sign-in-username').value, el('connection-sign-in-secret').value]).toEqual(['', '']);
    });

    it('signs in on Enter in the password, and never submits the form', async () => {
        const submitted = vi.fn(event => event.preventDefault());
        el('connection-form').addEventListener('submit', submitted);
        typeIn('admin', 'secret');
        answers.push(signedIn('g-1'));

        const enter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        el('connection-sign-in-secret').dispatchEvent(enter);
        await flush();

        expect(enter.defaultPrevented).toBe(true);
        expect(submitted).not.toHaveBeenCalled();
        expect(requests[0].url).toBe('/settings/connections/sign-in/password');
    });
});

describe('Sign In with Plex', () => {
    it('opens the window on the click, sends it to Plex, and finishes when the return page broadcasts', async () => {
        const popup = {location: {href: ''}, close: vi.fn()};
        vi.stubGlobal('open', vi.fn(() => popup));
        module.applyAutofillType('plex');

        answers.push({ok: true, sign_in: 'si-2', code: '', approve_url: 'https://app.plex.tv/auth#?code=x', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        expect(window.open).toHaveBeenCalledTimes(1);
        await flush();
        expect(popup.location.href).toBe('https://app.plex.tv/auth#?code=x');
        expect(requests[0].body.return_url).toBe(window.location.origin + '/settings/connections/sign-in/return');

        answers.push({ok: true, pending: false, servers: [
            {name: 'Shared', owned: false, grant: 'g-shared', addresses: [{address: '203.0.113.9', port: 32400, ssl: true, local: false}]},
            {name: 'Home', owned: true, grant: 'g-home', addresses: [
                {address: '192-168-1-10.abc.plex.direct', port: 32400, ssl: true, local: true},
                {address: '192.168.1.10', port: 32400, ssl: false, local: true},
            ]},
        ]});
        const sender = new BroadcastChannel('connection-sign-in');
        sender.postMessage({returned: true});
        sender.close();
        await new Promise(resolve => setTimeout(resolve, 20));

        expect(requests[1]).toEqual({url: '/settings/connections/sign-in/finish', body: {sign_in: 'si-2'}});
        expect(hooks.fillTarget).toHaveBeenLastCalledWith({address: '192-168-1-10.abc.plex.direct', port: 32400, ssl: true, local: true});
        expect(el('connection-api-key-grant').value).toBe('g-home');
        expect(el('connection-sign-in-row').hidden).toBe(false);
        expect(el('connection-sign-in').parentElement.id).toBe('connection-sign-in-first');
        const groups = el('connection-sign-in-servers').querySelectorAll('.connection-sign-in__server');
        expect([...groups].map(group => group.querySelector('.connection-sign-in__server-name').textContent)).toEqual(['Shared', 'Home']);
        const buttons = el('connection-sign-in-servers').querySelectorAll('button');
        expect(buttons).toHaveLength(3);
        expect(buttons[1].getAttribute('aria-pressed')).toBe('true');

        buttons[2].click();
        expect(hooks.fillTarget).toHaveBeenLastCalledWith({address: '192.168.1.10', port: 32400, ssl: false, local: true});
        expect(buttons[2].getAttribute('aria-pressed')).toBe('true');

        buttons[0].click();
        expect(el('connection-api-key-grant').value).toBe('g-shared');
        expect(el('connection-sign-in-status').textContent).toBe('Plex supplied the key for Shared. Leave API Key blank to use it.');
    });

    it("picks the server found on this computer among the account's servers", async () => {
        const popup = {location: {href: ''}, close: vi.fn()};
        vi.stubGlobal('open', vi.fn(() => popup));
        module.applyAutofillType('plex');

        answers.push({ok: true, sign_in: 'si-3', code: '', approve_url: 'https://app.plex.tv/auth#?code=y', returns_here: true});
        module.startSignInFor('machine-2');
        expect(window.open).toHaveBeenCalledTimes(1);
        await flush();

        answers.push({ok: true, pending: false, servers: [
            {name: 'Cabin', owned: true, id: 'machine-1', grant: 'g-cabin', addresses: [{address: '10.0.0.4', port: 32400, ssl: false, local: true}]},
            {name: 'Home', owned: true, id: 'machine-2', grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
        ]});
        registeredActions.get('connections.sign-in-finish')();
        await flush();

        expect(el('connection-api-key-grant').value).toBe('g-home');
        expect(hooks.fillTarget).toHaveBeenLastCalledWith({address: '192.168.1.10', port: 32400, ssl: false, local: true});
    });

    it('still looks for that server when a blocked window makes the user press the button again', async () => {
        vi.stubGlobal('open', vi.fn(() => null));
        module.applyAutofillType('plex');
        answers.push({ok: true, sign_in: 's-1', code: '', approve_url: 'https://app.plex.tv/auth'});
        module.startSignInFor('machine-2');
        await flush();

        vi.stubGlobal('open', vi.fn(() => ({location: {href: ''}, close: vi.fn()})));
        // The first sign-in is canceled before the second starts.
        answers.push({ok: true}, {ok: true, sign_in: 's-2', code: '', approve_url: 'https://app.plex.tv/auth'});
        registeredActions.get('connections.sign-in-start')();
        await flush();
        answers.push({ok: true, pending: false, servers: [
            {name: 'Cabin', owned: true, id: 'machine-1', grant: 'g-cabin', addresses: [{address: '10.0.0.4', port: 32400, ssl: false, local: true}]},
            {name: 'Home', owned: true, id: 'machine-2', grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
        ]});
        registeredActions.get('connections.sign-in-finish')();
        await flush();

        expect(el('connection-api-key-grant').value).toBe('g-home');

        answers.push({ok: true});
        module.resetAutofill();
        module.applyAutofillType('plex');
        answers.push({ok: true, sign_in: 's-3', code: '', approve_url: 'https://app.plex.tv/auth'});
        registeredActions.get('connections.sign-in-start')();
        await flush();
        answers.push({ok: true, pending: false, servers: [
            {name: 'Cabin', owned: true, id: 'machine-1', grant: 'g-cabin', addresses: [{address: '10.0.0.4', port: 32400, ssl: false, local: true}]},
            {name: 'Home', owned: true, id: 'machine-2', grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
        ]});
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        expect(el('connection-api-key-grant').value).toBe('g-cabin');
    });

    /**
     * The desktop window opens no window of its own for a page of another site, so a blank
     * window opened on the click comes back as null there. The window asks the shell to open
     * the sign-in page in the person's web browser once the server answers, says where it opened,
     * and finishes the sign-in when the person comes back to the window.
     */
    it('opens the sign-in page in the web browser in the desktop window, and finishes on the way back', async () => {
        inShell = true;
        vi.stubGlobal('open', vi.fn(() => null));
        module.applyAutofillType('plex');

        answers.push({ok: true, sign_in: 'si-5', code: '', approve_url: 'https://app.plex.tv/auth#?code=d', returns_here: true});
        let statusBeforeTheBrowser = '';
        openInBrowser = vi.fn(() => {
            statusBeforeTheBrowser = el('connection-sign-in-status').textContent;
            return Promise.resolve();
        });
        registeredActions.get('connections.sign-in-start')();
        await flush();

        expect(window.open).not.toHaveBeenCalled();
        // The web browser holds no Tabularr session, so plex.tv is given no page to send it back to.
        expect(requests[0].body.return_url).toBe('');
        expect(openInBrowser).toHaveBeenCalledWith('https://app.plex.tv/auth#?code=d');
        expect(statusBeforeTheBrowser).toBe('plex.tv opens in your web browser. Once plex.tv says that you signed in, come back to this window.');
        expect(el('connection-sign-in-status').textContent).toBe('plex.tv opened in your web browser. Sign in there, and once plex.tv says that you signed in, come back to this window, where the sign-in finishes. If it does not, select Continue.');
        expect(el('connection-sign-in-continue').hidden).toBe(false);

        answers.push({ok: true, pending: true, message: 'Plex has not confirmed the sign-in yet. Finish signing in on the Plex page, then select Continue.'});
        window.dispatchEvent(new Event('focus'));
        await flush();
        expect(requests[1]).toEqual({url: '/settings/connections/sign-in/finish', body: {sign_in: 'si-5'}});
        expect(el('connection-sign-in-continue').hidden).toBe(false);

        answers.push({ok: true, pending: false, servers: [
            {name: 'Home', owned: true, grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
        ]});
        window.dispatchEvent(new Event('focus'));
        await flush();

        expect(requests[2]).toEqual({url: '/settings/connections/sign-in/finish', body: {sign_in: 'si-5'}});
        expect(el('connection-api-key-grant').value).toBe('g-home');
        expect(el('connection-sign-in-continue').hidden).toBe(true);

        window.dispatchEvent(new Event('focus'));
        await flush();
        expect(requests).toHaveLength(3);
    });

    /**
     * The window can get the focus twice in a row, and a second question while the first is
     * asked would find the sign-in closed once Plex confirmed it, and drop the grant it answered.
     */
    it('asks once when the window gets the focus twice while the sign-in is checked', async () => {
        inShell = true;
        vi.stubGlobal('open', vi.fn(() => null));
        module.applyAutofillType('plex');
        answers.push({ok: true, sign_in: 'si-8', code: '', approve_url: 'https://app.plex.tv/auth#?code=g', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        await flush();

        answers.push({ok: true, pending: false, servers: [
            {name: 'Home', owned: true, grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
        ]});
        window.dispatchEvent(new Event('focus'));
        window.dispatchEvent(new Event('focus'));
        await flush();

        expect(requests.filter(request => request.url === '/settings/connections/sign-in/finish')).toHaveLength(1);
        expect(el('connection-api-key-grant').value).toBe('g-home');
    });

    it('opens the sign-in page through a link when the desktop window is older than its command', async () => {
        inShell = true;
        openInBrowser = vi.fn(() => Promise.reject(new Error('Command open_in_browser not found')));
        vi.stubGlobal('open', vi.fn(() => null));
        module.applyAutofillType('plex');

        answers.push({ok: true, sign_in: 'si-6', code: '', approve_url: 'https://app.plex.tv/auth#?code=e', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        await flush();
        await flush();

        expect(window.open).toHaveBeenCalledWith('https://app.plex.tv/auth#?code=e', '_blank', 'noopener');
        expect(el('connection-sign-in-status').textContent).toMatch(/^plex\.tv opened in your web browser\./);
    });

    it('asks nothing on the way back to a browser tab, where the return page says when to finish', async () => {
        vi.stubGlobal('open', vi.fn(() => ({location: {href: ''}, close: vi.fn()})));
        module.applyAutofillType('plex');
        answers.push({ok: true, sign_in: 'si-7', code: '', approve_url: 'https://app.plex.tv/auth#?code=f', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        await flush();

        window.dispatchEvent(new Event('focus'));
        await flush();

        expect(openInBrowser).not.toHaveBeenCalled();
        expect(requests).toHaveLength(1);
    });

    it('closes the window and says why when the sign-in cannot start', async () => {
        const popup = {location: {href: ''}, close: vi.fn()};
        vi.stubGlobal('open', vi.fn(() => popup));
        module.applyAutofillType('plex');

        answers.push({ok: false, error: 'plex.tv could not be reached.'});
        registeredActions.get('connections.sign-in-start')();
        await flush();

        expect(popup.close).toHaveBeenCalled();
        expect(el('connection-sign-in-status').textContent).toBe('plex.tv could not be reached.');
    });

    it('tells the server to drop a waiting sign-in, then a finished one\'s grants, when the dialog is canceled', async () => {
        vi.stubGlobal('open', vi.fn(() => ({location: {href: ''}, close: vi.fn()})));
        module.applyAutofillType('plex');
        answers.push({ok: true, sign_in: 'si-3', code: '', approve_url: 'https://app.plex.tv/auth#?code=y', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        await flush();

        module.discardSignIn();
        expect(requests[1]).toEqual({url: '/settings/connections/sign-in/cancel', body: {sign_in: 'si-3', grants: []}});

        answers.push({ok: true, sign_in: 'si-4', code: '', approve_url: 'https://app.plex.tv/auth#?code=z', returns_here: true});
        registeredActions.get('connections.sign-in-start')();
        await flush();
        answers.push({ok: true, pending: false, servers: [
            {name: 'Home', owned: true, grant: 'g-home', addresses: [{address: '192.168.1.10', port: 32400, ssl: false, local: true}]},
            {name: 'Shared', owned: false, grant: 'g-shared', addresses: [{address: '203.0.113.9', port: 32400, ssl: true, local: false}]},
        ]});
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        expect(el('connection-api-key-grant').value).toBe('g-home');

        module.discardSignIn();
        expect(requests.at(-1)).toEqual({url: '/settings/connections/sign-in/cancel', body: {sign_in: '', grants: ['g-home', 'g-shared']}});
        expect(el('connection-api-key-grant').value).toBe('');

        const sent = requests.length;
        module.discardSignIn();
        expect(requests).toHaveLength(sent);
    });

    it('drops a waiting sign-in, then a finished one, when the page is left', async () => {
        module.applyAutofillType('jellyfin');
        answers = [{ok: true, sign_in: 'id-1', code: '123456', approve_url: '', returns_here: false}];
        registeredActions.get('connections.sign-in-start')();
        await flush();
        requests = [];
        window.dispatchEvent(new Event('pagehide'));
        expect(requests).toEqual([{url: '/settings/connections/sign-in/cancel', body: {sign_in: 'id-1', grants: []}}]);
        expect(keptAlive.at(-1)).toBe(true);

        answers = [
            {ok: true, sign_in: 'id-2', code: '123456', approve_url: '', returns_here: false},
            {ok: true, pending: false, servers: [{name: '', owned: true, id: '', grant: 'grant-2', key_at_save: true, addresses: [{address: 'h', port: 8096, ssl: false, local: true}]}]},
        ];
        registeredActions.get('connections.sign-in-start')();
        await flush();
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        requests = [];
        window.dispatchEvent(new Event('pagehide'));
        expect(requests).toEqual([{url: '/settings/connections/sign-in/cancel', body: {sign_in: '', grants: ['grant-2']}}]);
        expect(keptAlive.at(-1)).toBe(true);
        expect(el('connection-api-key-grant').value).toBe('');
        requests = [];
        window.dispatchEvent(new Event('pagehide'));
        expect(requests).toEqual([]);
    });

    it('tells the server to drop a sign-in whose Continue failed, because its answer may be the part that got lost', async () => {
        module.applyAutofillType('jellyfin');
        answers = [
            {ok: true, sign_in: 'id-1', code: '123456', approve_url: '', returns_here: false},
            {ok: false, error: 'Jellyfin could not be reached.'},
        ];
        registeredActions.get('connections.sign-in-start')();
        await flush();
        registeredActions.get('connections.sign-in-finish')();
        await flush();
        expect(requests.at(-1)).toEqual({url: '/settings/connections/sign-in/cancel', body: {sign_in: 'id-1', grants: []}});
        expect(el('connection-sign-in-status').textContent).toBe('Jellyfin could not be reached.');
    });

    it('drops the sign-in when the dialog opens again', async () => {
        module.applyAutofillType('plex');
        el('connection-api-key-grant').value = 'g-old';

        module.resetAutofill();

        expect(el('connection-api-key-grant').value).toBe('');
        expect(module.currentGrant()).toBe('');
    });
});
