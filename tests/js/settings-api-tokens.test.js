/**
 * Tests for settings-api-tokens.js. The pure buildCreatePayload() helper.
 *
 * Mirrors: web/assets/js/app/settings-api-tokens.js
 */

import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest';
import { buildCreatePayload, readPathMappingRows, initApiTokensPage } from 'app/settings-api-tokens';
import { toast } from 'app/toast';

vi.mock('app/confirm', () => ({
    confirmDialog: vi.fn(() => Promise.resolve(true)),
    confirmAsk: vi.fn(() => Promise.resolve({ confirmed: true })),
}));
vi.mock('app/toast', () => ({
    toast: { error: vi.fn(), success: vi.fn(), warning: vi.fn() },
}));

/**
 * Build a detached form matching the create-token form's structure.
 * @param {string} label
 * @param {string[]} checkedScopes
 * @param {string[]} uncheckedScopes
 * @returns {HTMLFormElement}
 */
function makeForm(label, checkedScopes, uncheckedScopes) {
    const form = document.createElement('form');

    const labelInput = document.createElement('input');
    labelInput.id = 'api-token-label';
    labelInput.name = 'label';
    labelInput.value = label;
    form.appendChild(labelInput);

    for (const scope of checkedScopes) {
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'scopes';
        cb.value = scope;
        cb.checked = true;
        form.appendChild(cb);
    }
    for (const scope of uncheckedScopes) {
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'scopes';
        cb.value = scope;
        cb.checked = false;
        form.appendChild(cb);
    }

    document.body.appendChild(form);
    return form;
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('buildCreatePayload()', () => {
    it('collects the trimmed label and only checked scopes', () => {
        const form = makeForm('  Sonarr Connect  ', ['tasks:run', 'tasks:read'], ['tasks:manage']);
        const payload = buildCreatePayload(form);
        expect(payload.label).toBe('Sonarr Connect');
        expect(payload.scopes).toEqual(['tasks:run', 'tasks:read']);
    });

    it('returns an empty scope list when nothing is checked', () => {
        const form = makeForm('X', [], ['tasks:run', 'tasks:read']);
        const payload = buildCreatePayload(form);
        expect(payload.scopes).toEqual([]);
    });

    it('returns an empty label when the field is missing', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);
        const payload = buildCreatePayload(form);
        expect(payload.label).toBe('');
        expect(payload.scopes).toEqual([]);
    });

    it('reads the Expires choice from the hidden input the combobox writes', () => {
        const form = makeForm('Sonarr', ['tasks:run'], []);
        const expires = document.createElement('input');
        expires.type = 'hidden';
        expires.name = 'expires';
        expires.value = '  90d  ';
        form.appendChild(expires);

        expect(buildCreatePayload(form).expires).toBe('90d');
    });

    // A form with no Expires field is one rendered before the field existed, or a wizard
    // panel that does not ask. It sends "", which the server reads as the default rather
    // than refusing, so the mint still works and the token simply does not expire.
    it('sends an empty choice when the form has no Expires field', () => {
        const form = makeForm('Sonarr', ['tasks:run'], []);

        expect(buildCreatePayload(form).expires).toBe('');
    });
});

// revoke failure feedback

describe('revoke token failure feedback', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        document.body.innerHTML = `
            <button class="js-api-token-revoke" data-token-id="tok-1" data-token-label="CI token"></button>
        `;
    });

    afterEach(() => {
        delete globalThis.fetch;
        document.body.innerHTML = '';
    });

    it('shows a toast when the server rejects the revoke', async () => {
        // Regression: a failed revoke was swallowed silently. The user
        // confirmed a destructive action, saw nothing, and the token kept
        // working while they believed it was dead.
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: false, error: 'still in use' }),
        }));

        initApiTokensPage();
        document.querySelector('.js-api-token-revoke').click();

        await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());
        expect(toast.error).toHaveBeenCalledWith('still in use');
    });

    it('shows a toast when the revoke request itself fails', async () => {
        globalThis.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        initApiTokensPage();
        document.querySelector('.js-api-token-revoke').click();

        await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());
        expect(String(toast.error.mock.calls[0][0])).toBe('Failed to revoke token.');
    });
});

// the token card holds a mask and an id, never a token

/**
 * The Security page used to write every bearer token into a `data-secret` attribute so
 * the Show button had something to show. Escaped, correct-looking, and the whole set in
 * reach of anything running on that page. Show and Copy now ask the server for one token.
 */
describe('revealing a token on demand', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        document.body.innerHTML = `
            <meta name="csrf-token" content="token">
            <div class="control-join api-token-reveal" data-token-id="7">
                <code class="control control--mono control--static api-token-code" data-mask="tbr_abc••••">tbr_abc••••</code>
                <button class="btn btn--icon control-join__end js-token-reveal" aria-pressed="false"><i></i></button>
                <button class="btn btn--icon control-join__end js-token-copy"><i></i></button>
            </div>
        `;
    });

    afterEach(() => {
        delete globalThis.fetch;
        document.body.innerHTML = '';
    });

    it('holds no token in the page until Show is pressed', () => {
        expect(document.body.innerHTML).not.toContain('tbr_abcdef123456');
    });

    it('fetches the one token the card names and shows it', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { id: 7, token: 'tbr_abcdef123456' } }),
        }));

        initApiTokensPage();
        document.querySelector('.js-token-reveal').click();

        await vi.waitFor(() => {
            expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abcdef123456');
        });
        expect(globalThis.fetch).toHaveBeenCalledWith(
            '/ui/settings/api-tokens/7/reveal',
            expect.objectContaining({ method: 'POST' }),
        );
    });

    /**
     * The button flips at the click, not when the token lands. A button that still reads
     * "Show token" after it was pressed reads as broken, and the next press asks again
     * instead of hiding.
     */
    it('flips the button before the token arrives', async () => {
        let settle = () => {};
        globalThis.fetch = vi.fn(() => new Promise((resolve) => {
            settle = () => resolve({
                ok: true,
                json: () => Promise.resolve({ ok: true, data: { id: 7, token: 'tbr_abcdef123456' } }),
            });
        }));

        initApiTokensPage();
        const button = document.querySelector('.js-token-reveal');
        button.click();

        expect(button.getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abc••••');

        settle();
        await vi.waitFor(() => {
            expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abcdef123456');
        });
    });

    /**
     * A press while the previous request is still out decides the outcome, and the answer
     * it overtook is dropped rather than repainting the box a moment later.
     */
    it('lets a second press win over a request still in flight', async () => {
        let settle = () => {};
        globalThis.fetch = vi.fn(() => new Promise((resolve) => {
            settle = () => resolve({
                ok: true,
                json: () => Promise.resolve({ ok: true, data: { id: 7, token: 'tbr_abcdef123456' } }),
            });
        }));

        initApiTokensPage();
        const button = document.querySelector('.js-token-reveal');
        button.click();
        button.click();

        expect(button.getAttribute('aria-pressed')).toBe('false');

        settle();
        await new Promise((r) => setTimeout(r, 0));
        expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abc••••');
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it('goes back to the mask without asking again', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { id: 7, token: 'tbr_abcdef123456' } }),
        }));

        initApiTokensPage();
        const button = document.querySelector('.js-token-reveal');
        button.click();
        await vi.waitFor(() => expect(button.getAttribute('aria-pressed')).toBe('true'));

        button.click();
        expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abc••••');
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it('leaves the mask in place when the server refuses', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: false,
            json: () => Promise.resolve({ ok: false, error: 'No such token.' }),
        }));

        initApiTokensPage();
        document.querySelector('.js-token-reveal').click();

        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());
        expect(document.querySelector('.api-token-code').textContent).toBe('tbr_abc••••');
    });

    it('fetches before copying, rather than copying an attribute', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { id: 7, token: 'tbr_abcdef123456' } }),
        }));
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        // clipboard.js takes the Clipboard API only in a secure context, and jsdom is not
        // one. Without this the copy falls through to execCommand and proves nothing about
        // what reached the clipboard.
        Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true });

        initApiTokensPage();
        document.querySelector('.js-token-copy').click();

        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('tbr_abcdef123456'));
    });
});

// create-token modal: mapping rows are not cumulative

describe('create-token modal path-mapping rows', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        document.body.innerHTML = `
            <button id="api-token-create-open"></button>
            <div id="api-token-create-modal" hidden>
                <form id="api-token-create-form">
                    <input type="text" id="api-token-label">
                    <div id="api-token-path-mappings"></div>
                </form>
                <span id="api-token-create-status"></span>
                <button id="api-token-add-mapping"></button>
                <button id="api-token-create-close"></button>
            </div>
        `;
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('adds a row with both halves of a mapping', () => {
        initApiTokensPage();
        document.getElementById('api-token-add-mapping').click();

        const rows = document.querySelectorAll('#api-token-path-mappings .path-mapping-row');
        expect(rows.length).toBe(1);
        expect(rows[0].querySelector('input[name="path_map_remote[]"]')).not.toBeNull();
        expect(rows[0].querySelector('input[name="path_map_local[]"]')).not.toBeNull();
    });

    it('clears the rows when the modal is reopened', () => {
        // form.reset() blanks values but leaves JS-appended nodes in place, so the
        // rows accumulated on every reopen.
        initApiTokensPage();
        document.getElementById('api-token-add-mapping').click();
        document.getElementById('api-token-add-mapping').click();
        expect(document.querySelectorAll('#api-token-path-mappings .path-mapping-row').length).toBe(2);

        document.getElementById('api-token-create-open').click();

        expect(document.querySelectorAll('#api-token-path-mappings .path-mapping-row').length).toBe(0);
    });
});

// readPathMappingRows()

describe('readPathMappingRows()', () => {
    /**
     * @param {Array<[string, string]>} pairs
     * @returns {HTMLElement}
     */
    function makeRows(pairs) {
        const root = document.createElement('div');
        for (const [remote, local] of pairs) {
            const row = document.createElement('div');
            row.innerHTML = `
                <input name="path_map_remote[]" value="${remote}">
                <input name="path_map_local[]" value="${local}">
            `;
            root.appendChild(row);
        }
        return root;
    }

    it('reads every complete row in order', () => {
        const rows = readPathMappingRows(makeRows([
            ['/data/media', '/srv/library/media'],
            ['/data/music', '/media/music'],
        ]));

        expect(rows).toEqual([
            { remote: '/data/media', local: '/srv/library/media' },
            { remote: '/data/music', local: '/media/music' },
        ]);
    });

    it('drops a half-filled row rather than sending it', () => {
        // Half a rule translates nothing, and the server rejects it with a 400.
        // dropping it here keeps an untouched blank row from failing the create.
        expect(readPathMappingRows(makeRows([['/data/media', '']]))).toEqual([]);
        expect(readPathMappingRows(makeRows([['', '/srv/library']]))).toEqual([]);
    });

    it('trims the values it reads', () => {
        expect(readPathMappingRows(makeRows([['  /data/media  ', '  /media  ']])))
            .toEqual([{ remote: '/data/media', local: '/media' }]);
    });
});

describe('a token change redraws the list in place', () => {
    const realLocation = window.location;
    /** @type {import('vitest').Mock} */
    let reload;

    /**
     * The API Tokens section as the Security page renders it, one card per token.
     *
     * @param {Array<{id: number, label: string, active: boolean}>} tokens
     */
    function section(tokens) {
        const card = (t) => `<div id="api-token-${t.id}" class="api-token-item${t.active ? '' : ' api-token-row--hidden'}"${t.active ? '' : ' hidden'}>`
            + `<span class="api-token-label">${t.label}</span>`
            + (t.active ? `<button type="button" class="js-api-token-revoke" data-token-id="${t.id}" data-token-label="${t.label}">Revoke</button>` : '')
            + '</div>';
        const revoked = tokens.filter((t) => !t.active).length;
        return '<section class="settings-section" id="api-tokens" data-settings-form-exclude>'
            + '<button type="button" id="api-token-create-open">New Token</button>'
            + `<div class="api-token-list" id="api-token-table">${tokens.map(card).join('')}</div>`
            + (revoked > 0 ? '<div class="api-token-revoked-toggle"><button type="button" id="api-token-show-revoked" aria-expanded="false">'
                + '<i class="api-token-revoked-toggle-icon"></i><span class="api-token-revoked-toggle-label">Show Revoked and Expired Tokens</span></button></div>' : '')
            + '</section>';
    }

    function page(tokens) {
        return '<div id="page-top">Security</div>' + section(tokens)
            + '<div id="api-token-create-modal" hidden><form id="api-token-create-form"><input id="api-token-label" value="">'
            + '<span id="api-token-create-status"></span><button type="submit">Create</button></form></div>';
    }

    /**
     * Answers the create and revoke posts, and the page render the list is drawn from.
     *
     * @param {string} rendered the page the server renders after the change
     */
    function serve(rendered) {
        globalThis.fetch = vi.fn((url) => {
            if (String(url).startsWith('/settings/security')) {
                return Promise.resolve({ok: true, status: 200, text: () => Promise.resolve('<!doctype html><html><body>' + rendered + '</body></html>')});
            }
            return Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {model: {id: 3}, token: 'tbr_new'}})});
        });
    }

    beforeEach(() => {
        vi.clearAllMocks();
        reload = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: {reload, pathname: '/settings/security', search: '', origin: 'http://localhost', href: 'http://localhost/settings/security'},
        });
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        delete globalThis.fetch;
    });

    it('draws the new card without reloading, and keeps the cards that were there', async () => {
        document.body.innerHTML = page([{id: 1, label: 'Sonarr', active: true}]);
        const kept = document.getElementById('api-token-1');
        serve(section([{id: 1, label: 'Sonarr', active: true}, {id: 3, label: 'Radarr', active: true}]));
        initApiTokensPage();

        /** @type {HTMLInputElement} */ (document.getElementById('api-token-label')).value = 'Radarr';
        document.getElementById('api-token-create-form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));

        await vi.waitFor(() => expect(document.getElementById('api-token-3')).not.toBeNull());
        expect(reload).not.toHaveBeenCalled();
        expect(document.getElementById('api-token-1')).toBe(kept);
        expect(document.getElementById('api-token-create-modal').hidden).toBe(true);
    });

    it('moves a revoked card out of the list in place, and keeps the revoked list open', async () => {
        document.body.innerHTML = page([{id: 1, label: 'Sonarr', active: true}, {id: 2, label: 'Radarr', active: true}, {id: 4, label: 'Old', active: false}]);
        const kept = document.getElementById('api-token-2');
        serve(section([{id: 2, label: 'Radarr', active: true}, {id: 1, label: 'Sonarr', active: false}, {id: 4, label: 'Old', active: false}]));
        initApiTokensPage();
        document.getElementById('api-token-show-revoked').click();

        /** @type {HTMLElement} */ (document.querySelector('#api-token-1 .js-api-token-revoke')).click();

        await vi.waitFor(() => expect(document.querySelector('#api-token-1 .js-api-token-revoke')).toBeNull());
        expect(reload).not.toHaveBeenCalled();
        expect(document.getElementById('api-token-2')).toBe(kept);
        expect(document.getElementById('api-token-show-revoked').getAttribute('aria-expanded')).toBe('true');
        expect(document.getElementById('api-token-1').hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('#api-token-2 .js-api-token-revoke'));
    });

    it('wires the buttons of a card the redraw brought', async () => {
        document.body.innerHTML = page([{id: 1, label: 'Sonarr', active: true}]);
        serve(section([{id: 1, label: 'Sonarr', active: true}, {id: 3, label: 'Radarr', active: true}]));
        initApiTokensPage();
        /** @type {HTMLInputElement} */ (document.getElementById('api-token-label')).value = 'Radarr';
        document.getElementById('api-token-create-form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(document.getElementById('api-token-3')).not.toBeNull());

        /** @type {HTMLElement} */ (document.querySelector('#api-token-3 .js-api-token-revoke')).click();

        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledWith('/ui/settings/api-tokens/3/revoke', expect.anything()));
    });
});
