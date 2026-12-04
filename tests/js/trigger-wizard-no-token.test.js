/**
 * The trigger wizard on an install where no existing token may fire a trigger.
 *
 * Mirrors: web/assets/js/app/trigger-wizard.js
 *
 * The page then renders the create panel open in place of the Token row, because the wizard
 * is offered only tokens holding `triggers:fire`
 * (`TriggersSettingsViewTest::testTheWizardOffersOnlyTokensThatMayFireATrigger`). It is its
 * own file because `app/combobox` keeps one registry per module instance, so a dropdown
 * mounted by a sibling test would still answer here.
 *
 * The fixture is the sibling file's with an empty dropdown, reduced to what these tests read.
 * It has no kind picker, so a new trigger opens on step 1 and the tests set the source.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { initTriggerWizard } from 'app/trigger-wizard';
import { initComboboxAuto, getCombobox } from 'app/combobox';

vi.mock('app/confirm', () => ({
    confirmDialog: vi.fn(() => Promise.resolve(true)),
    confirmAsk: vi.fn(() => Promise.resolve({ confirmed: true })),
}));
vi.mock('app/toast', () => ({
    toast: { error: vi.fn(), success: vi.fn(), warning: vi.fn() },
}));
vi.mock('app/clipboard', () => ({
    copyTextToClipboard: vi.fn(),
}));
vi.mock('app/task-preset-dialog', () => ({
    openTaskPresetDialog: vi.fn(() => Promise.resolve(undefined)),
}));

const CLEAN_SUBTITLE_FILES = '4b48ea81';
const TASKS = [{ value: CLEAN_SUBTITLE_FILES, label: 'Clean Subtitle Files' }];
const PRESETS = [{ value: '', label: 'Task defaults' }];
const SOURCES = [{ value: 'sonarr', label: 'Sonarr', servarrWebhook: true, eventNames: ['On File Import'] }];

/** @param {unknown} config @returns {string} */
function combo(config) {
    return JSON.stringify(config).replace(/"/g, '&quot;');
}

function renderPage() {
    document.body.innerHTML = `
<div class="settings-page" data-hooks-base="/hooks">
  <button id="webhook-setup-open"></button>
  <div id="webhook-setup-modal" class="modal-backdrop" hidden>
    <h2 id="webhook-setup-title"><i></i>Add trigger</h2>
    <button id="webhook-setup-close"></button>
    <div class="wizard-step" data-step="1">
      <span id="wizard-step1-status"></span>
      <input type="hidden" id="wizard-source" value="" data-sources="${combo(SOURCES)}">
      <div id="wizard-task" data-combo="${combo({ options: TASKS, value: '', placeholder: 'Choose…' })}"></div>
      <div id="wizard-preset" data-combo="${combo({ options: PRESETS, value: '' })}"></div>
      <button type="button" id="wizard-preset-new" disabled></button>
      <button type="button" id="wizard-preset-edit" disabled></button>
      <input type="text" id="wizard-name">
    </div>
    <div class="wizard-step" data-step="2" hidden>
      <p id="wizard-no-token-note">None of the existing tokens may fire a trigger.</p>
      <div id="wizard-token-row" hidden>
        <div id="wizard-token-select" data-combo="${combo({ options: [], value: '', placeholder: 'No token yet' })}"></div>
        <span id="wizard-token-status"></span>
        <div class="wizard-create-token-cta">
          <button type="button" id="wizard-create-token-toggle" aria-expanded="true"></button>
        </div>
      </div>
      <div class="wizard-create-token-row" id="wizard-create-token-row">
        <input type="text" id="wizard-new-token-label">
        <button type="button" id="wizard-create-token-btn"></button>
        <span id="wizard-create-status"></span>
        <button type="button" id="wizard-use-existing-token" hidden></button>
        <div id="wizard-path-mappings" class="path-mapping-rows"></div>
        <button id="wizard-add-mapping" type="button"></button>
      </div>
    </div>
    <div class="wizard-step" data-step="3" hidden>
      <p id="wizard-token-error" hidden>This token could not be read</p>
      <div id="wizard-webhook-block">
        <strong id="wizard-app-name">Sonarr</strong><li id="wizard-webhook-events"></li>
        <strong id="wizard-summary-task"></strong><span id="wizard-summary-preset"></span>
        <div class="control-join api-token-reveal"><code id="wizard-url">…</code></div>
        <div class="control-join api-token-reveal">
          <code id="wizard-password">…</code>
          <button type="button" class="js-token-reveal" aria-pressed="false"><i></i></button>
          <button type="button" id="wizard-password-copy"></button>
        </div>
      </div>
      <div id="wizard-bazarr-webhook-block" hidden></div>
      <div id="wizard-custom-webhook-block" hidden></div>
      <div id="wizard-shell-block" hidden></div>
    </div>
    <span id="wizard-save-status"></span>
    <button type="button" id="wizard-back" hidden></button>
    <button type="button" id="wizard-next"></button>
    <button type="button" id="wizard-save" hidden></button>
    <button type="button" id="wizard-done" hidden></button>
  </div>
</div>`;
    initComboboxAuto();
    initTriggerWizard();
}

/** @param {string} id */
function el(id) {
    return /** @type {HTMLElement} */ (document.getElementById(id));
}

/** @param {string} id */
function click(id) {
    el(id).click();
}

/** Let every queued promise and its continuations run. */
async function settle() {
    for (let i = 0; i < 3; i += 1) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

/**
 * Answers the mint and the save, and records every request.
 * @returns {Array<{url: string, body: Record<string, unknown>}>}
 */
function server() {
    /** @type {Array<{url: string, body: Record<string, unknown>}>} */
    const requests = [];
    vi.stubGlobal('fetch', vi.fn((url, init) => {
        const target = String(url);
        requests.push({ url: target, body: JSON.parse(String(init?.body || '{}')) });
        const body = target === '/ui/settings/api-tokens'
            ? { ok: true, data: { model: { id: '9' }, token: 'tbr_minted_here' } }
            : target === '/ui/settings/triggers'
                ? { ok: true, data: { id: 4 } }
                : { ok: false, error: { message: 'Unexpected request.' } };

        return Promise.resolve({ ok: body.ok, status: body.ok ? 200 : 404, json: () => Promise.resolve(body) });
    }));

    return requests;
}

/** Fills step 1 and moves to step 2. */
function toStepTwo() {
    click('webhook-setup-open');
    /** @type {HTMLInputElement} */ (el('wizard-name')).value = 'Imports';
    /** @type {HTMLInputElement} */ (el('wizard-source')).value = 'sonarr';
    getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
    click('wizard-next');
}

beforeEach(() => {
    vi.clearAllMocks();
    renderPage();
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('when no token may fire a trigger', () => {
    /**
     * An empty, disabled dropdown beside the create panel offered a choice that did not exist,
     * so the panel stands alone with no way back to a pick.
     */
    it('opens step 2 on the create panel alone, with no Token row to go back to', () => {
        toStepTwo();

        expect(el('wizard-token-row').hidden).toBe(true);
        expect(el('wizard-create-token-row').hidden).toBe(false);
        expect(el('wizard-use-existing-token').hidden).toBe(true);
        expect(el('wizard-no-token-note').hidden).toBe(false);
    });

    /**
     * Before the Token field was always rendered, a mint here left only a status line, so
     * nothing on screen said which token the trigger would use.
     */
    it('shows a minted token as the Token field choice and closes the create panel', async () => {
        server();
        toStepTwo();
        /** @type {HTMLInputElement} */ (el('wizard-new-token-label')).value = 'Radarr';
        click('wizard-create-token-btn');
        await settle();

        expect(getCombobox('wizard-token-select')?.getValue()).toBe('9');
        expect(/** @type {HTMLInputElement} */ (el('wizard-token-select-input')).disabled).toBe(false);
        expect(/** @type {HTMLInputElement} */ (el('wizard-token-select-input')).value).toBe('Radarr (New)');
        expect(el('wizard-token-status').textContent).toBe('Created "Radarr" and chose it.');
        expect(el('wizard-create-token-row').hidden).toBe(true);
        expect(el('wizard-token-row').hidden).toBe(false);
        expect(el('wizard-no-token-note').hidden).toBe(true);
    });

    /**
     * Step 2 has nothing to pick, so Save must refuse until a token is minted rather than
     * storing a trigger with no token.
     */
    it('refuses to save until a token exists', async () => {
        const requests = server();
        toStepTwo();
        click('wizard-save');
        await settle();

        expect(el('wizard-save-status').textContent).toBe('Create the token first.');
        expect(requests).toHaveLength(0);
        expect(document.querySelector('.wizard-step[data-step="3"]')?.hasAttribute('hidden')).toBe(true);
    });

    it('mints a token that may only fire triggers, and saves the trigger with it', async () => {
        const requests = server();
        toStepTwo();
        /** @type {HTMLInputElement} */ (el('wizard-new-token-label')).value = 'Sonarr';
        click('wizard-create-token-btn');
        await settle();

        expect(requests[0].url).toBe('/ui/settings/api-tokens');
        expect(requests[0].body.scopes).toEqual(['triggers:fire']);

        click('wizard-save');
        await settle();

        expect(requests[1].url).toBe('/ui/settings/triggers');
        expect(requests[1].body.token_id).toBe(9);
        // The mint response carries the plaintext, so step 3 asks for no reveal at all, and asks
        // only whether Sonarr reaches Tabularr.
        expect(requests.map((request) => request.url)).toEqual(['/ui/settings/api-tokens', '/ui/settings/triggers', '/ui/settings/triggers/4/app-webhook/check']);
        expect(el('wizard-password').dataset.secret).toBe('tbr_minted_here');
        expect(el('wizard-token-error').hidden).toBe(true);
    });
});
