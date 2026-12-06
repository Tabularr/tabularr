/**
 * The trigger wizard, driven the way a person drives it.
 *
 * Mirrors: web/assets/js/app/trigger-wizard.js
 *
 * The builders file tests the URL and command builders. This one picks the source on the
 * kind picker, clicks Next and Save, and reads what is saved and what step 3 shows, because the builders
 * were right while the step showed the wrong block and handed over a placeholder as a
 * credential.
 *
 * The fixture is a copy of `src/Web/Views/partials/settings/triggers/wizard-modal.php`,
 * reduced to the elements this module addresses.
 * `TriggersSettingsViewTest::testTheWizardMarkupCarriesEveryElementTheModuleAddresses()`
 * asserts the real view still has every one of them, so a renamed id fails there rather
 * than leaving this file testing a page that no longer exists.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { appAddLines, appCheckLines, initTriggerWizard, openTriggerWizard } from 'app/trigger-wizard';
import { initComboboxAuto, getCombobox } from 'app/combobox';
import { copyTextToClipboard } from 'app/clipboard';
import { openTaskPresetDialog } from 'app/task-preset-dialog';
import { confirmDialog } from 'app/confirm';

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

/** Clean Subtitle Files and Edit Tracks, by their keys and handles. */
const CLEAN_SUBTITLE_FILES = '4b48ea81';
const EDIT_TRACKS = 'e1d17ac5';
const LIBRARY_SCAN = '5ca9a1b2';
const TASKS = [
    { value: CLEAN_SUBTITLE_FILES, label: 'Clean Subtitle Files', name: 'clean-subtitle-files' },
    { value: EDIT_TRACKS, label: 'Edit Tracks', name: 'edit-tracks' },
    { value: LIBRARY_SCAN, label: 'Library Scan', name: 'library-scan' },
];
const PRESETS = [
    { value: '', label: 'Task defaults' },
    { value: '4', label: 'Aggressive', name: 'aggressive', taskKey: CLEAN_SUBTITLE_FILES },
    { value: '5', label: 'Keep English', name: 'keep-english', taskKey: EDIT_TRACKS },
    { value: '6', label: 'Drop commentary', name: 'drop-commentary', taskKey: EDIT_TRACKS },
];
const SOURCES = [
    { value: 'sonarr', label: 'Sonarr', servarrWebhook: true, eventNames: ['On File Import', 'On File Upgrade'], renameEvent: 'On Rename', missingFileEvent: 'On Episode File Delete' },
    { value: 'radarr', label: 'Radarr', servarrWebhook: true, eventNames: ['On File Import', 'On File Upgrade'], renameEvent: 'On Rename', missingFileEvent: 'On Movie File Delete' },
    { value: 'melody', label: 'Melody Music', servarrWebhook: true, eventNames: ['On Music Ready', 'On Music Upgrade', 'On Music Rename'] },
    { value: 'bazarr', label: 'Bazarr' },
    { value: 'custom-webhook', label: 'Custom webhook' },
    { value: 'custom-command', label: 'Custom command' },
];

/**
 * A source's tile, as `partials/kind-picker.php` renders it.
 * @param {string} value
 * @param {string} label
 */
function tile(value, label) {
    return '<button type="button" class="service-tile" data-service="' + value + '" data-service-label="' + label + '">'
        + '<span class="kind-picker-logo">' + label.slice(0, 2) + '</span>' + label + '</button>';
}

/** The kind picker: media managers, Bazarr alone under subtitles, and the custom sources. */
const PICKER = `
    <div id="wizard-kind-picker" data-kind-picker hidden>
      <div data-kind-picker-page="">
        <button type="button" class="kind-card" data-kind="mediamanager"></button>
        <button type="button" class="kind-card" data-kind="subtitles"></button>
        <button type="button" class="kind-card" data-kind="custom"></button>
      </div>
      <div data-kind-picker-page="mediamanager" data-kind-title="Add Media Manager Trigger" data-kind-label="Media manager" hidden>
        ${tile('sonarr', 'Sonarr')}${tile('radarr', 'Radarr')}${tile('melody', 'Melody Music')}
      </div>
      <div data-kind-picker-page="subtitles" data-kind-title="Add Subtitles Trigger" data-kind-label="Subtitles" hidden>
        ${tile('bazarr', 'Bazarr')}
      </div>
      <div data-kind-picker-page="custom" data-kind-title="Add Custom Trigger" data-kind-label="Custom source" hidden>
        ${tile('custom-webhook', 'Custom Webhook')}${tile('custom-command', 'Custom Command')}
      </div>
    </div>`;

/** The id the server gives a new trigger. */
const SAVED_ID = 9;
const SAVED_UID = '4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87';

/** @param {unknown} config @returns {string} */
function combo(config) {
    return JSON.stringify(config).replace(/"/g, '&quot;');
}

/** @param {string} id @param {string} placeholder */
function revealBox(id, placeholder) {
    return '<div class="control-join api-token-reveal">'
        + '<code id="' + id + '" class="control control--mono control--static api-token-code">' + placeholder + '</code>'
        + '<button type="button" class="btn btn--icon control-join__end js-token-reveal" aria-pressed="false"><i></i></button>'
        + '<button type="button" id="' + id + '-copy" class="btn btn--icon control-join__end"></button>'
        + '</div>';
}

/** @type {ReturnType<typeof vi.fn>} */
let onSaved;

/**
 * The page's markup, with the trigger list's rows for `existing`, whose names the wizard
 * reads to number its suggestion and to refuse a taken name.
 * @param {{existing?: Array<{id: number, name: string}>}} [options]
 */
function renderPage(options = {}) {
    const rows = (options.existing || [])
        .map((row) => '<tr class="triggers-row" data-trigger-id="' + row.id + '" data-trigger-name="' + row.name + '"></tr>')
        .join('');
    document.body.innerHTML = `
<script type="application/json" id="task-keys">{"editTracks": "${EDIT_TRACKS}", "scanFamily": ["${LIBRARY_SCAN}"]}</script>
<div class="settings-page" data-hooks-base="/hooks">
  <table><tbody id="triggers-list">${rows}</tbody></table>
  <button id="webhook-setup-open"></button>
  <div id="webhook-setup-modal" class="modal-backdrop" hidden>
    <div id="webhook-setup-mark"><span class="modal-title-icon"></span></div>
    <h2 id="webhook-setup-title">Add Trigger</h2>
    <p id="webhook-setup-subtitle" hidden></p>
    <button id="webhook-setup-close"></button>
    <ol class="step-progress" id="wizard-progress">
      <li class="step-progress-step is-active" data-step="1"></li>
      <li class="step-progress-step" data-step="2"></li>
      <li class="step-progress-step" data-step="3"></li>
    </ol>

    ${PICKER}

    <div class="wizard-step" data-step="1">
      <span id="wizard-step1-status"></span>
      <input type="hidden" id="wizard-source" value="" data-sources="${combo(SOURCES)}">
      <div id="wizard-task" data-combo="${combo({ options: TASKS, value: '', placeholder: 'Choose…' })}"></div>
      <div id="wizard-preset" data-combo="${combo({ options: PRESETS, value: '' })}"></div>
      <button type="button" id="wizard-preset-new" disabled></button>
      <button type="button" id="wizard-preset-edit" disabled></button>
      <div class="field" id="wizard-command-format-row" hidden>
        <div id="wizard-command-format" data-combo="${combo({ options: [{ value: 'unix', label: 'Linux or macOS' }, { value: 'windows', label: 'Windows' }, { value: 'powershell', label: 'PowerShell prompt' }], value: 'unix' })}"></div>
      </div>
      <div class="field" id="wizard-path-variable-row" hidden>
        <input type="text" id="wizard-path-variable" value="TABULARR_PATH">
      </div>
      <input type="text" id="wizard-name">
    </div>

    <div class="wizard-step" data-step="2" hidden>
      <div id="wizard-token-row">
        <div id="wizard-token-select" data-combo="${combo({ options: [{ value: '1', label: 'Bazarr' }, { value: '2', label: 'Sonarr' }], value: '1' })}"></div>
        <span id="wizard-token-status"></span>
        <div class="wizard-create-token-cta">
          <button type="button" id="wizard-create-token-toggle" aria-expanded="false"></button>
        </div>
      </div>
      <div class="wizard-create-token-row" id="wizard-create-token-row" hidden>
        <input type="text" id="wizard-new-token-label">
        <button type="button" id="wizard-create-token-btn"></button>
        <span id="wizard-create-status"></span>
        <button type="button" id="wizard-use-existing-token"></button>
        <div id="wizard-path-mappings" class="path-mapping-rows"></div>
        <button id="wizard-add-mapping" type="button"></button>
      </div>
    </div>

    <div class="wizard-step" data-step="3" hidden>
      <p id="wizard-token-error" hidden>This token could not be read</p>
      <div id="wizard-webhook-block">
       <div id="wizard-webhook-manual">
        <strong id="wizard-app-name">Sonarr</strong><li id="wizard-webhook-events"></li>
        <strong id="wizard-summary-task"></strong><span id="wizard-summary-preset"></span>
        <p id="wizard-missing-file-note" hidden><strong id="wizard-missing-file-event"></strong><span class="wizard-missing-file-app"></span><span class="wizard-missing-file-app"></span></p>
        <div class="wizard-set-webhook" data-wizard-app-source="sonarr" hidden>
          <p class="modal-description" data-wizard-app-added="sonarr" hidden>Tabularr added this webhook to Sonarr.</p>
          <button type="button" data-wizard-app-add data-wizard-app-label="Sonarr" data-wizard-app-connections="sonarr">Add to Sonarr</button>
        </div>
        <div class="wizard-set-webhook" data-wizard-app-source="radarr" hidden>
          <label><input type="checkbox" value="radarr" data-wizard-app-connection checked> Radarr<span data-wizard-app-added="radarr" hidden>Added</span></label>
          <label><input type="checkbox" value="radarr4k" data-wizard-app-connection checked> Radarr 4K<span data-wizard-app-added="radarr4k" hidden>Added</span></label>
          <button type="button" data-wizard-app-add data-wizard-app-label="Radarr" data-wizard-app-connections="radarr radarr4k">Add to Radarr</button>
        </div>
        ${revealBox('wizard-url', '…')}
        ${revealBox('wizard-password', '…')}
       </div>
       <div class="wizard-added" id="wizard-webhook-added" role="status" hidden>
         <p id="wizard-webhook-added-title">Webhook Added</p>
         <div id="wizard-webhook-added-lines"></div>
       </div>
      </div>
      <div id="wizard-bazarr-webhook-block" hidden>
        <strong id="wizard-bazarr-summary-task"></strong><span id="wizard-bazarr-summary-preset"></span>
        <div class="wizard-set-webhook" id="wizard-bazarr-set">
          <button type="button" data-wizard-set-subtitle-webhook="bazarr" data-wizard-set-name="Bazarr">Set in Bazarr</button>
          <span id="wizard-bazarr-set-status" role="status"></span>
        </div>
        <div class="control-join"><textarea id="wizard-bazarr-url" readonly>…</textarea><button type="button" id="wizard-bazarr-url-copy"></button></div>
        ${revealBox('wizard-bazarr-password', '…')}
      </div>
      <div id="wizard-custom-webhook-block" hidden>
        <strong id="wizard-custom-summary-task"></strong><span id="wizard-custom-summary-preset"></span>
        ${revealBox('wizard-custom-url', '…')}
        ${revealBox('wizard-custom-header-value', '…')}
      </div>
      <div id="wizard-shell-block" hidden>
        <p id="wizard-shell-intro-source">Your source runs this command with <code class="wizard-shell-path-variable"></code>.</p>
        <p id="wizard-shell-intro-prompt" hidden>Run this at a PowerShell prompt.</p>
        <strong id="wizard-shell-summary-task"></strong><span id="wizard-shell-summary-preset"></span>
        <span id="wizard-shell-paste-into-source">Paste this into the command field:</span>
        <span id="wizard-shell-paste-into-prompt" hidden>Copy this command:</span>
        <div class="control-join api-token-reveal">
          <code id="wizard-shell-command" class="control control--mono control--static api-token-code">…</code>
          <button type="button" id="wizard-shell-command-reveal" class="btn btn--icon control-join__end js-token-reveal" aria-pressed="false"><i></i></button>
          <button type="button" id="wizard-shell-command-copy" class="btn btn--icon control-join__end"></button>
        </div>
        <span id="wizard-shell-variable-hint"><code class="wizard-shell-path-variable"></code></span>
        <li id="wizard-shell-save-step"></li>
        <li id="wizard-shell-prompt-step" hidden></li>
        <span id="wizard-shell-source-note"></span>
      </div>
    </div>

    <span id="wizard-save-status"></span>
    <div id="wizard-app-status" class="wizard-app-status" role="status" hidden></div>
    <button type="button" id="wizard-app-retry" data-recheck="wizard-apps" hidden><i class="fa-solid fa-rotate" aria-hidden="true"></i> <span data-wizard-app-retry-label>Check Again</span></button>
    <button type="button" id="wizard-back" hidden></button>
    <button type="button" id="wizard-change-source" hidden></button>
    <button type="button" id="wizard-cancel" hidden></button>
    <button type="button" id="wizard-next"></button>
    <button type="button" id="wizard-save" hidden></button>
    <button type="button" id="wizard-done" hidden></button>
  </div>
</div>`;
    initComboboxAuto();
    onSaved = vi.fn();
    initTriggerWizard({ onSaved });
}

/** @param {string} id */
function el(id) {
    return /** @type {HTMLElement} */ (document.getElementById(id));
}

/** @param {string} id */
function visible(id) {
    return el(id) !== null && !el(id).hidden;
}

/** @param {string} id */
function click(id) {
    el(id).click();
}

/** @param {string} id @param {string} value */
function type(id, value) {
    /** @type {HTMLInputElement} */ (el(id)).value = value;
}

/**
 * @param {unknown} body
 * @param {number} [status]
 */
function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

/**
 * Answers every request the wizard makes. A save answers at once, recorded in `saves`, and
 * a reveal waits for its lever in `pending`.
 * @param {{saveRefusal?: string, presets?: Array<{id: number, preset_name: string}>}} [options]
 */
function server(options = {}) {
    /** @type {Array<{id: string, resolve: (token: string|null) => void}>} */
    const pending = [];
    /** @type {Array<{url: string, body: Record<string, unknown>}>} */
    const saves = [];
    vi.stubGlobal('fetch', vi.fn((url, init) => {
        const target = String(url);
        const reveal = /api-tokens\/([^/]+)\/reveal/.exec(target);
        if (reveal) {
            return new Promise((resolve) => {
                pending.push({
                    id: reveal[1],
                    resolve: (token) => resolve({
                        ok: token !== null,
                        status: token === null ? 404 : 200,
                        json: () => Promise.resolve(token === null
                            ? { ok: false, error: { message: 'Token not found.' } }
                            : { ok: true, data: { token } }),
                    }),
                });
            });
        }
        if (target.startsWith('/ui/settings/triggers')) {
            saves.push({ url: target, body: JSON.parse(String(init?.body || '{}')) });
            if (options.saveRefusal) {
                return jsonResponse({ ok: false, error: { message: options.saveRefusal } }, 400);
            }
            const existing = /\/ui\/settings\/triggers\/(\d+)$/.exec(target);
            return jsonResponse({ ok: true, data: { id: existing ? Number(existing[1]) : SAVED_ID, uid: SAVED_UID } }, existing ? 200 : 201);
        }
        if (target.startsWith('/ui/tasks/presets')) {
            return jsonResponse({ ok: true, data: { presets: options.presets || [] } });
        }
        if (target === '/ui/settings/api-tokens') {
            return jsonResponse({ ok: true, data: { model: { id: '7', label: 'Radarr' }, token: 'tbr_minted_here' } });
        }

        return jsonResponse({ ok: true, data: {} });
    }));

    return { pending, saves };
}

/** Let every queued promise and its continuations run. */
async function settle() {
    for (let i = 0; i < 3; i += 1) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

/**
 * Chooses a source on the kind picker: its kind's card, then its tile unless the card went
 * straight to step 1.
 * @param {string} source
 */
function pickSource(source) {
    const sourceTile = /** @type {HTMLElement} */ (document.querySelector('.service-tile[data-service="' + source + '"]'));
    const kind = /** @type {HTMLElement} */ (sourceTile.closest('[data-kind-picker-page]')).dataset.kindPickerPage;
    /** @type {HTMLElement} */ (document.querySelector('.kind-card[data-kind="' + kind + '"]')).click();
    if (!el('wizard-kind-picker').hidden) {
        sourceTile.click();
    }
}

/**
 * Fills step 1 for one source.
 * @param {string} source
 * @param {{variable?: string, format?: string, task?: string, preset?: string, name?: string}} [choices]
 */
function fillStepOne(source, choices = {}) {
    pickSource(source);
    type('wizard-name', choices.name ?? 'Subtitles after import');
    if (choices.format) {
        getCombobox('wizard-command-format')?.setValue(choices.format);
    }
    if (choices.variable) {
        type('wizard-path-variable', choices.variable);
    }
    getCombobox('wizard-task')?.setValue(choices.task ?? CLEAN_SUBTITLE_FILES);
    if (choices.preset) {
        getCombobox('wizard-preset')?.setValue(choices.preset);
    }
}

/**
 * Walks the wizard to step 3 for one source, which saves the trigger, without answering
 * the reveal.
 * @param {string} source
 * @param {{variable?: string, format?: string, task?: string, preset?: string, name?: string}} [choices]
 */
async function walkToResult(source, choices = {}) {
    click('webhook-setup-open');
    fillStepOne(source, choices);
    click('wizard-next');
    click('wizard-save');
    await settle();
}

beforeEach(() => {
    vi.clearAllMocks();
    renderPage();
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('saving the trigger', () => {
    it.each([
        ['sonarr', {}, 'sonarr'],
        ['radarr', {}, 'radarr'],
        ['bazarr', {}, 'bazarr'],
        ['custom-webhook', {}, 'script'],
        ['custom-command', {}, 'script'],
    ])('stores %s %o as the %s source', async (source, choices, stored) => {
        const { saves } = server();
        await walkToResult(source, choices);

        expect(saves).toHaveLength(1);
        expect(saves[0].url).toBe('/ui/settings/triggers');
        expect(saves[0].body).toEqual({
            name: 'Subtitles after import',
            source: stored,
            task_key: CLEAN_SUBTITLE_FILES,
            preset_ids: [],
            token_id: 1,
        });
        expect(onSaved).toHaveBeenCalledTimes(1);
        expect(document.querySelector('.wizard-step[data-step="3"]')?.hasAttribute('hidden')).toBe(false);
    });

    it('stores the chosen preset', async () => {
        const { saves } = server();
        await walkToResult('sonarr', { preset: '4' });

        expect(saves[0].body.preset_ids).toEqual([4]);
    });

    it('stores Edit Tracks presets in the order they were chosen', async () => {
        const { saves } = server();
        await walkToResult('radarr', { task: EDIT_TRACKS });
        // Edit Tracks takes several presets, so the field is a multi-select.
        click('wizard-back');
        getCombobox('wizard-preset')?.setValue(['6', '5']);
        click('wizard-save');
        await settle();

        expect(saves[1].body.preset_ids).toEqual([6, 5]);
    });

    it('updates the trigger it already saved rather than adding a second', async () => {
        const { saves } = server();
        await walkToResult('sonarr');
        click('wizard-back');
        click('wizard-save');
        await settle();

        expect(saves.map((save) => save.url)).toEqual(['/ui/settings/triggers', '/ui/settings/triggers/' + SAVED_ID]);
    });

    it('says why the server refused and stays on step 2', async () => {
        const { saves } = server({ saveRefusal: 'That task does not exist.' });
        await walkToResult('sonarr');

        expect(saves).toHaveLength(1);
        expect(el('wizard-save-status').textContent).toContain('That task does not exist.');
        expect(document.querySelector('.wizard-step[data-step="2"]')?.hasAttribute('hidden')).toBe(false);
        expect(onSaved).not.toHaveBeenCalled();
    });

    it('builds the step 3 URL from the saved trigger, ending with its name', async () => {
        const { pending } = server();
        await walkToResult('sonarr');
        pending[0].resolve('tbr_fixture');
        await settle();

        expect(el('wizard-url').textContent).toBe(window.location.origin + '/hooks/triggers/' + SAVED_UID + '/subtitles-after-import');
    });

    it('ends the URL with the name the last save stored', async () => {
        const { pending } = server();
        await walkToResult('sonarr');
        click('wizard-back');
        click('wizard-back');
        type('wizard-name', 'Fresh Imports');
        click('wizard-next');
        click('wizard-save');
        await settle();
        pending.forEach((reveal) => reveal.resolve('tbr_fixture'));
        await settle();

        expect(el('wizard-url').textContent).toBe(window.location.origin + '/hooks/triggers/' + SAVED_UID + '/fresh-imports');
    });
});

describe('a preset made without leaving the wizard', () => {
    it('opens the preset editor for the chosen task and chooses what it saves', async () => {
        const { pending, saves } = server({ presets: [{ id: 15, preset_name: 'Gentle' }] });
        vi.mocked(openTaskPresetDialog).mockResolvedValueOnce(15);
        click('webhook-setup-open');
        fillStepOne('sonarr');

        expect(/** @type {HTMLButtonElement} */ (el('wizard-preset-new')).disabled).toBe(false);
        click('wizard-preset-new');
        await settle();

        expect(openTaskPresetDialog).toHaveBeenCalledWith(CLEAN_SUBTITLE_FILES);
        expect(getCombobox('wizard-preset')?.getValue()).toBe('15');

        click('wizard-next');
        click('wizard-save');
        await settle();
        expect(saves[0].body.preset_ids).toEqual([15]);
        pending[0].resolve('tbr_fixture');
        await settle();
        expect(el('wizard-summary-preset').textContent).toContain('Gentle');
    });

    it('keeps New Preset off until a task is chosen', () => {
        click('webhook-setup-open');
        pickSource('sonarr');

        expect(/** @type {HTMLButtonElement} */ (el('wizard-preset-new')).disabled).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (el('wizard-preset-edit')).disabled).toBe(true);
    });

    it('edits the one chosen preset and keeps it chosen under its new name', async () => {
        server({ presets: [{ id: 4, preset_name: 'Very aggressive' }] });
        vi.mocked(openTaskPresetDialog).mockResolvedValueOnce(4);
        click('webhook-setup-open');
        fillStepOne('sonarr', { preset: '4' });

        expect(/** @type {HTMLButtonElement} */ (el('wizard-preset-edit')).disabled).toBe(false);
        click('wizard-preset-edit');
        await settle();

        expect(openTaskPresetDialog).toHaveBeenCalledWith(CLEAN_SUBTITLE_FILES, '4');
        expect(getCombobox('wizard-preset')?.getValue()).toBe('4');
        const options = JSON.parse(el('wizard-preset').getAttribute('data-combo') || '{}').options;
        expect(options.find((option) => option.value === '4').label).toBe('Very aggressive');
    });

    it('changes nothing when the preset editor is closed without saving', async () => {
        server();
        click('webhook-setup-open');
        fillStepOne('sonarr', { preset: '4' });
        click('wizard-preset-new');
        await settle();

        expect(getCombobox('wizard-preset')?.getValue()).toBe('4');
    });
});

describe('editing a stored trigger', () => {
    it('opens on its stored fields and saves to its id', async () => {
        const { saves } = server();
        openTriggerWizard({ id: 31, name: 'Bazarr script', source: 'script', taskKey: CLEAN_SUBTITLE_FILES, presetIds: ['4'], tokenId: '2' });

        expect(el('webhook-setup-title').textContent).toBe('Edit Trigger');
        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('Bazarr script');
        expect(/** @type {HTMLInputElement} */ (el('wizard-source')).value).toBe('custom-webhook');
        expect(getCombobox('wizard-preset')?.getValue()).toBe('4');

        click('wizard-next');
        click('wizard-save');
        await settle();

        expect(saves[0].url).toBe('/ui/settings/triggers/31');
        expect(saves[0].body).toEqual({
            name: 'Bazarr script', source: 'script', task_key: CLEAN_SUBTITLE_FILES, preset_ids: [4], token_id: 2,
        });
    });

    it('renames a trigger that keeps the name Tabularr gave it when its task changes', () => {
        openTriggerWizard({ id: 31, name: 'Sonarr: Clean Subtitle Files', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('Sonarr: Edit Tracks');
    });

    it('renames a numbered name Tabularr gave too', () => {
        openTriggerWizard({ id: 31, name: 'Sonarr: Clean Subtitle Files 2', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('Sonarr: Edit Tracks');
    });

    it('keeps a name a person typed when its task changes', () => {
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('Imports');
    });

    it('reads Add Trigger again when a new one is opened after an edit', () => {
        openTriggerWizard({ id: 31, name: 'x', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        click('webhook-setup-close');
        click('webhook-setup-open');

        expect(el('webhook-setup-title').textContent).toBe('Add Trigger');
        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('');
    });
});

describe('choosing the source', () => {
    /** @param {string} selector */
    const shown = (selector) => !(/** @type {HTMLElement} */ (document.querySelector(selector)).hidden);

    it('opens a new trigger on the kinds, with no step, no tabs and only Cancel', () => {
        click('webhook-setup-open');

        expect(shown('[data-kind-picker-page=""]')).toBe(true);
        expect(shown('.wizard-step[data-step="1"]')).toBe(false);
        expect(visible('wizard-progress')).toBe(false);
        expect(visible('wizard-cancel')).toBe(true);
        expect(['wizard-back', 'wizard-next', 'wizard-save', 'wizard-done', 'wizard-change-source'].filter(visible)).toEqual([]);
        expect(el('webhook-setup-title').textContent).toBe('Add Trigger');
        expect(document.activeElement).toBe(document.querySelector('.kind-card'));
    });

    it('names the kind on its sources, then the source with its logo on step 1', () => {
        click('webhook-setup-open');
        /** @type {HTMLElement} */ (document.querySelector('.kind-card[data-kind="mediamanager"]')).click();

        expect(el('webhook-setup-title').textContent).toBe('Add Media Manager Trigger');
        expect(visible('wizard-back')).toBe(true);
        expect(visible('wizard-progress')).toBe(false);

        /** @type {HTMLElement} */ (document.querySelector('.service-tile[data-service="radarr"]')).click();

        expect(/** @type {HTMLInputElement} */ (el('wizard-source')).value).toBe('radarr');
        expect(el('webhook-setup-title').textContent).toBe('Add Radarr Trigger');
        expect(el('webhook-setup-subtitle').textContent).toBe('Media manager');
        expect(visible('webhook-setup-subtitle')).toBe(true);
        expect(el('webhook-setup-mark').querySelector('.kind-picker-logo--head')?.textContent).toBe('Ra');
        expect(visible('wizard-progress')).toBe(true);
        expect(shown('.wizard-step[data-step="1"]')).toBe(true);
        expect(document.activeElement).toBe(el('wizard-task-input'));
    });

    it('goes straight from the subtitles card to step 1 for Bazarr', () => {
        click('webhook-setup-open');
        /** @type {HTMLElement} */ (document.querySelector('.kind-card[data-kind="subtitles"]')).click();

        expect(/** @type {HTMLInputElement} */ (el('wizard-source')).value).toBe('bazarr');
        expect(el('webhook-setup-title').textContent).toBe('Add Bazarr Trigger');
    });

    it('goes Back from step 1 to the sources and from there to the kinds', () => {
        click('webhook-setup-open');
        pickSource('custom-command');
        click('wizard-back');

        expect(shown('[data-kind-picker-page="custom"]')).toBe(true);
        expect(el('webhook-setup-title').textContent).toBe('Add Custom Trigger');
        expect(el('webhook-setup-mark').querySelector('.modal-title-icon')).not.toBeNull();
        expect(visible('webhook-setup-subtitle')).toBe(false);

        click('wizard-back');
        expect(shown('[data-kind-picker-page=""]')).toBe(true);
        expect(visible('wizard-back')).toBe(false);
    });

    it('saves the source chosen again after going Back', async () => {
        const { saves } = server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-back');
        click('wizard-back');
        pickSource('custom-webhook');
        click('wizard-next');
        click('wizard-save');
        await settle();

        expect(saves[0].body.source).toBe('script');
        expect(saves[0].body.name).toBe('Subtitles after import');
    });

    it('closes from the picker with Cancel', () => {
        click('webhook-setup-open');
        click('wizard-cancel');

        expect(el('webhook-setup-modal').hidden).toBe(true);
    });

    it('opens an edit on step 1 with its source in the header and Change Source', () => {
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });

        expect(shown('.wizard-step[data-step="1"]')).toBe(true);
        expect(visible('wizard-kind-picker')).toBe(false);
        expect(el('webhook-setup-title').textContent).toBe('Edit Trigger');
        expect(el('webhook-setup-subtitle').textContent).toBe('Sonarr Media manager');
        expect(visible('wizard-change-source')).toBe(true);
        expect(visible('wizard-back')).toBe(false);
    });

    it('keeps the source of an edit when Back leaves Change Source', () => {
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        click('wizard-change-source');

        expect(shown('[data-kind-picker-page=""]')).toBe(true);
        expect(el('webhook-setup-subtitle').textContent).toBe('Choose the new source.');
        expect(visible('wizard-back')).toBe(true);

        click('wizard-back');
        expect(shown('.wizard-step[data-step="1"]')).toBe(true);
        expect(/** @type {HTMLInputElement} */ (el('wizard-source')).value).toBe('sonarr');
        expect(el('webhook-setup-subtitle').textContent).toBe('Sonarr Media manager');
    });

    it('saves an edit to the source Change Source chose', async () => {
        const { saves } = server();
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        click('wizard-change-source');
        pickSource('bazarr');

        expect(el('webhook-setup-subtitle').textContent).toBe('Bazarr Subtitles');
        click('wizard-next');
        click('wizard-save');
        await settle();

        expect(saves[0].url).toBe('/ui/settings/triggers/31');
        expect(saves[0].body.source).toBe('bazarr');
    });
});

describe('media manager reader options', () => {
    it('uses a fake third app flag, label and event names', async () => {
        const { pending } = server();
        await walkToResult('melody');
        pending[0].resolve('tbr_fixture');
        await settle();

        expect(visible('wizard-webhook-block')).toBe(true);
        expect(visible('wizard-bazarr-webhook-block')).toBe(false);
        expect(el('wizard-app-name').textContent).toBe('Melody Music');
        expect(el('wizard-webhook-events').textContent).toBe('Enable On Music Ready, On Music Upgrade, and On Music Rename.');
    });

    it('requires the flag even when an option is named Sonarr', async () => {
        const input = el('wizard-source');
        const sources = JSON.parse(input.dataset.sources || '[]');
        sources.find((option) => option.value === 'sonarr').servarrWebhook = false;
        input.dataset.sources = JSON.stringify(sources);
        const { pending } = server();
        await walkToResult('sonarr');
        pending[0].resolve('tbr_fixture');
        await settle();

        expect(visible('wizard-webhook-block')).toBe(false);
    });

    it.each(['sonarr', 'radarr'])('preserves %s setup instruction text', async (source) => {
        const { pending } = server();
        await walkToResult(source);
        pending[0].resolve('tbr_fixture');
        await settle();
        expect(el('wizard-webhook-events').textContent).toBe('Enable On File Import and On File Upgrade.');
    });

    /**
     * A rename moves a file the library already holds, so only a trigger that starts a library
     * scan asks for the rename event, and a task trigger's steps leave it out.
     */
    it.each(['sonarr', 'radarr'])('names On Rename only for a %s trigger that starts a library scan', async (source) => {
        const { pending } = server();
        await walkToResult(source, { task: LIBRARY_SCAN });
        pending[0].resolve('tbr_fixture');
        await settle();
        expect(el('wizard-webhook-events').textContent).toBe('Enable On File Import, On File Upgrade, and On Rename.');
    });

    /**
     * The delete event repairs the media manager's own records and has nothing to do with the
     * task, so it sits in a note apart from the events the task needs.
     */
    it.each([
        ['sonarr', 'On Episode File Delete', 'Sonarr'],
        ['radarr', 'On Movie File Delete', 'Radarr'],
    ])('names %s\'s missing-file event in a note apart from the steps', async (source, event, app) => {
        const { pending } = server();
        await walkToResult(source);
        pending[0].resolve('tbr_fixture');
        await settle();

        expect(visible('wizard-missing-file-note')).toBe(true);
        expect(el('wizard-missing-file-event').textContent).toBe(event);
        expect([...document.querySelectorAll('.wizard-missing-file-app')].map((node) => node.textContent)).toEqual([app, app]);
        expect(el('wizard-webhook-events').textContent).not.toContain(event);
    });

    it('hides the missing-file note for a source that sends no such event', async () => {
        const { pending } = server();
        await walkToResult('melody');
        pending[0].resolve('tbr_fixture');
        await settle();

        expect(visible('wizard-missing-file-note')).toBe(false);
    });
});

describe('stepping through the wizard', () => {
    it('refuses to leave step 1 without a task, then without a name', () => {
        click('webhook-setup-open');
        pickSource('sonarr');
        click('wizard-next');

        expect(visible('wizard-step1-status')).toBe(true);
        expect(el('wizard-step1-status').textContent).toContain('task');
        expect(document.querySelector('.wizard-step[data-step="1"]')?.hasAttribute('hidden')).toBe(false);

        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        type('wizard-name', '  ');
        click('wizard-next');
        expect(el('wizard-step1-status').textContent).toContain('Name the trigger.');
    });

    it('shows Back and Next on step 1, Save on step 2 and Done on step 3', async () => {
        server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        expect(visible('wizard-back')).toBe(true);
        expect(visible('wizard-next')).toBe(true);
        expect(visible('wizard-save')).toBe(false);
        expect(visible('wizard-done')).toBe(false);
        expect(visible('wizard-cancel')).toBe(false);

        click('wizard-next');
        expect(visible('wizard-back')).toBe(true);
        expect(visible('wizard-next')).toBe(false);
        expect(visible('wizard-save')).toBe(true);

        click('wizard-save');
        await settle();
        expect(visible('wizard-save')).toBe(false);
        expect(visible('wizard-done')).toBe(true);
    });

    it.each(['   ', '{{path}}', '1A'])('asks for a path variable before a custom command with %j may continue', (value) => {
        click('webhook-setup-open');
        pickSource('custom-command');
        type('wizard-path-variable', value);
        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        click('wizard-next');
        expect(el('wizard-step1-status').textContent).toContain('path variable');

        type('wizard-path-variable', 'SAB_FILE');
        click('wizard-next');
        expect(el('wizard-step1-status').textContent).toBe('');
    });
});

describe('the fields each source asks for', () => {
    it.each([
        ['sonarr', { format: false, variable: false }],
        ['radarr', { format: false, variable: false }],
        ['bazarr', { format: false, variable: false }],
        ['custom-webhook', { format: false, variable: false }],
        ['custom-command', { format: true, variable: true }],
    ])('offers the right rows for %s', (source, expected) => {
        click('webhook-setup-open');
        pickSource(source);

        expect(visible('wizard-command-format-row')).toBe(expected.format);
        expect(visible('wizard-path-variable-row')).toBe(expected.variable);
    });

    it('asks for a path variable only in a format a source runs', () => {
        click('webhook-setup-open');
        pickSource('custom-command');

        getCombobox('wizard-command-format')?.setValue('powershell');
        expect(visible('wizard-path-variable-row')).toBe(false);

        getCombobox('wizard-command-format')?.setValue('windows');
        expect(visible('wizard-path-variable-row')).toBe(true);
    });
});

describe('the Set up step of a Sonarr, Radarr, or Lidarr trigger', () => {
    /**
     * Answers the save, the reveal, and the trigger's app-webhook check and add, the check and
     * the add from the queues the test fills, and records each check and add.
     * @param {{checks?: Array<Record<string, unknown>>, adds?: Array<Record<string, unknown>>}} answers
     */
    function appServer(answers) {
        /** @type {Array<{url: string, body: Record<string, unknown>}>} */
        const asked = [];
        vi.stubGlobal('fetch', vi.fn((url, init) => {
            const target = String(url);
            if (/api-tokens\/[^/]+\/reveal/.test(target)) {
                return jsonResponse({ ok: true, data: { token: 'tbr_secret_token' } });
            }
            if (target.includes('/app-webhook')) {
                asked.push({ url: target, body: JSON.parse(String(init?.body || '{}')) });
                const queue = target.endsWith('/check') ? answers.checks : answers.adds;
                return jsonResponse({ ok: true, data: queue?.shift() ?? {} });
            }
            return jsonResponse({ ok: true, data: { id: SAVED_ID, uid: SAVED_UID } }, 201);
        }));
        return asked;
    }

    /** @param {string} text */
    function reached(text) {
        return { address: 'http://192.168.1.10:7676', webhook: 'Tabularr: Imports', line: '', apps: [{ id: 'sonarr', name: 'Sonarr', added: false, reached: true, line: text }] };
    }

    it('asks whether Sonarr reaches Tabularr once the trigger is saved, and shows the answer beside Done', async () => {
        const asked = appServer({ checks: [reached('Sonarr reached Tabularr at http://192.168.1.10:7676.')] });
        await walkToResult('sonarr');
        await settle();

        expect(asked.map((request) => request.url)).toEqual(['/ui/settings/triggers/' + SAVED_ID + '/app-webhook/check']);
        expect(el('wizard-app-status').textContent).toBe('Sonarr reached Tabularr at http://192.168.1.10:7676.');
        expect(el('wizard-app-status').querySelector('.inline-status--error')).toBeNull();
        expect(visible('wizard-app-retry')).toBe(false);
        expect(visible('wizard-done')).toBe(true);
        expect(document.querySelector('[data-wizard-app-source="sonarr"]')?.hasAttribute('hidden')).toBe(false);
        expect(document.querySelector('[data-wizard-app-source="radarr"]')?.hasAttribute('hidden')).toBe(true);
    });

    it('shows an error line and Check Again for an app that cannot reach Tabularr, and asks again on it', async () => {
        const failed = 'Sonarr tried http://192.168.1.10:7676 and got no answer, so Sonarr cannot reach Tabularr at that address.';
        const asked = appServer({ checks: [{ ...reached(''), apps: [{ id: 'sonarr', name: 'Sonarr', added: false, reached: false, line: failed }] }, reached('Sonarr reached Tabularr at http://172.17.0.1:7676.')] });
        await walkToResult('sonarr');
        await settle();

        expect(el('wizard-app-status').querySelector('.inline-status--error')?.textContent).toBe(failed);
        expect(visible('wizard-app-retry')).toBe(true);
        expect(el('wizard-app-retry').textContent.trim()).toBe('Check Again');

        click('wizard-app-retry');
        await settle();

        expect(asked).toHaveLength(2);
        expect(el('wizard-app-status').textContent).toBe('Sonarr reached Tabularr at http://172.17.0.1:7676.');
        expect(visible('wizard-app-retry')).toBe(false);
    });

    it('says that Tabularr cannot check when no connection is set up', async () => {
        appServer({ checks: [{ address: 'http://192.168.1.10:7676', webhook: 'Tabularr: Imports', apps: [], line: 'Tabularr cannot check whether Sonarr reaches it.' }] });
        await walkToResult('sonarr');
        await settle();

        expect(el('wizard-app-status').textContent).toBe('Tabularr cannot check whether Sonarr reaches it.');
        expect(visible('wizard-app-retry')).toBe(false);
    });

    it('marks a connection that holds the webhook as added when the step opens', async () => {
        appServer({ checks: [{ ...reached('Sonarr reached Tabularr.'), apps: [{ id: 'sonarr', name: 'Sonarr', added: true, reached: true, line: 'Sonarr reached Tabularr.' }] }] });
        await walkToResult('sonarr');
        await settle();

        expect(document.querySelector('[data-wizard-app-added="sonarr"]')?.hasAttribute('hidden')).toBe(false);
    });

    /**
     * A refused add keeps the button, the divider, and the steps, with the reason beside Done and
     * Try Again. An add that every checked connection took replaces them with a confirmation alone,
     * and the footer then repeats nothing of it, so Done is all that is left.
     */
    it('adds the webhook to the checked connections, keeps the steps for a refusal, and shows a confirmation alone once added', async () => {
        const added = 'Added the webhook "Tabularr: Imports" in Radarr, and Radarr reached Tabularr at http://192.168.1.10:7676.';
        const asked = appServer({
            checks: [{ address: 'x', webhook: 'w', line: '', apps: [{ id: 'radarr', name: 'Radarr', added: false, reached: true, line: 'Radarr reached Tabularr.' }, { id: 'radarr4k', name: 'Radarr 4K', added: false, reached: true, line: 'Radarr 4K reached Tabularr.' }] }],
            adds: [
                { apps: [{ id: 'radarr', name: 'Radarr', added: false, line: 'Radarr saved no webhook. Set Tabularr Address.' }] },
                { apps: [{ id: 'radarr', name: 'Radarr', added: true, line: added }], line: '' },
            ],
        });
        await walkToResult('radarr');
        await settle();
        /** @type {HTMLInputElement} */ (document.querySelector('input[value="radarr4k"]')).checked = false;

        /** @type {HTMLElement} */ (document.querySelector('[data-wizard-app-source="radarr"] [data-wizard-app-add]')).click();
        await settle();

        expect(asked[1]).toEqual({ url: '/ui/settings/triggers/' + SAVED_ID + '/app-webhook', body: { connections: ['radarr'] } });
        expect(el('wizard-app-status').querySelector('.inline-status--error')?.textContent).toBe('Radarr saved no webhook. Set Tabularr Address.');
        expect(el('wizard-app-retry').textContent.trim()).toBe('Try Again');
        expect(visible('wizard-webhook-manual')).toBe(true);
        expect(visible('wizard-webhook-added')).toBe(false);

        click('wizard-app-retry');
        await settle();

        expect(asked.map((request) => request.url.endsWith('/check') ? 'check' : 'add')).toEqual(['check', 'add', 'add']);
        expect(visible('wizard-webhook-manual')).toBe(false);
        expect(visible('wizard-webhook-added')).toBe(true);
        expect(el('wizard-webhook-added-title').textContent).toBe('Webhook Added to Radarr');
        expect(el('wizard-webhook-added-lines').textContent).toBe(added);
        expect(visible('wizard-app-status')).toBe(false);
        expect(visible('wizard-app-retry')).toBe(false);
        expect(visible('wizard-done')).toBe(true);
    });

    it('keeps the steps when one of the checked connections did not take the webhook', async () => {
        appServer({
            checks: [reached('Radarr reached Tabularr.')],
            adds: [{ apps: [{ id: 'radarr', name: 'Radarr', added: true, line: 'Added the webhook in Radarr.' }, { id: 'radarr4k', name: 'Radarr 4K', added: false, line: 'Radarr 4K did not answer.' }], line: '' }],
        });
        await walkToResult('radarr');
        await settle();

        /** @type {HTMLElement} */ (document.querySelector('[data-wizard-app-source="radarr"] [data-wizard-app-add]')).click();
        await settle();

        expect(visible('wizard-webhook-manual')).toBe(true);
        expect(visible('wizard-webhook-added')).toBe(false);
        expect(el('wizard-app-status').textContent).toBe('Added the webhook in Radarr.Radarr 4K did not answer.');
    });

    it('opens the step again with the steps, not the confirmation of an earlier trigger', async () => {
        appServer({
            checks: [reached('Sonarr reached Tabularr.'), reached('Sonarr reached Tabularr.')],
            adds: [{ apps: [{ id: 'sonarr', name: 'Sonarr', added: true, line: 'Added the webhook in Sonarr.' }], line: '' }],
        });
        await walkToResult('sonarr');
        await settle();
        /** @type {HTMLElement} */ (document.querySelector('[data-wizard-app-source="sonarr"] [data-wizard-app-add]')).click();
        await settle();
        expect(visible('wizard-webhook-added')).toBe(true);

        click('wizard-done');
        await settle();
        await walkToResult('sonarr', { name: 'Second' });
        await settle();

        expect(visible('wizard-webhook-manual')).toBe(true);
        expect(visible('wizard-webhook-added')).toBe(false);
    });

    it('closes with Done whatever the check answered', async () => {
        appServer({ checks: [{ ...reached(''), apps: [{ id: 'sonarr', name: 'Sonarr', added: false, reached: false, line: 'Sonarr got no answer.' }] }] });
        await walkToResult('sonarr');
        await settle();

        click('wizard-done');
        await settle();

        expect(el('webhook-setup-modal').hidden).toBe(true);
    });

    it('starts every trigger URL with the address the page names', async () => {
        /** @type {HTMLElement} */ (document.querySelector('.settings-page')).dataset.appAddress = 'https://tabularr.example.test/';
        appServer({ checks: [reached('Sonarr reached Tabularr.')] });
        await walkToResult('sonarr', { name: 'Imports' });
        await settle();

        expect(el('wizard-url').textContent).toBe('https://tabularr.example.test/hooks/triggers/' + SAVED_UID + '/imports');
    });

    it('turns each answer into a footer line, an error for each app that did not reach Tabularr or add the webhook', () => {
        expect(appCheckLines({ apps: [{ line: 'A reached.', reached: true }, { line: 'B got no answer.', reached: false }] }))
            .toEqual([{ line: 'A reached.', error: false }, { line: 'B got no answer.', error: true }]);
        expect(appCheckLines({ apps: [], line: 'Tabularr cannot check.' })).toEqual([{ line: 'Tabularr cannot check.', error: false }]);
        expect(appAddLines({ apps: [{ line: 'Added.', added: true }, { line: 'Refused.', added: false }], line: '' }))
            .toEqual([{ line: 'Added.', error: false }, { line: 'Refused.', error: true }]);
    });

    it('says the fix once, after the lines of every app that missed, as a plain line', () => {
        const fix = 'Set Tabularr Address on Settings → General to an address that A and B can reach.';
        expect(appCheckLines({ apps: [{ line: 'A got no answer.', reached: false }, { line: 'B got no answer.', reached: false }], line: fix }))
            .toEqual([{ line: 'A got no answer.', error: true }, { line: 'B got no answer.', error: true }, { line: fix, error: false }]);
        expect(appAddLines({ apps: [{ line: 'A saved no webhook.', added: false }], line: fix }))
            .toEqual([{ line: 'A saved no webhook.', error: true }, { line: fix, error: false }]);
    });
});

describe('what step 3 shows for each source', () => {
    /** @param {string} source @param {object} [choices] */
    async function resultFor(source, choices) {
        const { pending } = server();
        await walkToResult(source, choices);
        pending[0]?.resolve('tbr_secret_token');
        await settle();
    }

    it.each([
        ['sonarr', 'wizard-webhook-block'],
        ['radarr', 'wizard-webhook-block'],
        ['bazarr', 'wizard-bazarr-webhook-block'],
        ['custom-webhook', 'wizard-custom-webhook-block'],
        ['custom-command', 'wizard-shell-block'],
    ])('shows only the %s panel', async (source, shownBlock) => {
        await resultFor(source);

        for (const block of ['wizard-webhook-block', 'wizard-bazarr-webhook-block', 'wizard-custom-webhook-block', 'wizard-shell-block']) {
            expect(visible(block)).toBe(block === shownBlock);
        }
    });

    it('names the app on the media manager panel', async () => {
        await resultFor('radarr');

        expect(el('wizard-app-name').textContent).toBe('Radarr');
    });

    it('names the path variable the command reads', async () => {
        await resultFor('custom-command', { variable: 'SAB_FILE' });

        for (const name of document.querySelectorAll('.wizard-shell-path-variable')) {
            expect(name.textContent).toBe('SAB_FILE');
        }
        expect(el('wizard-shell-command').dataset.secret).toContain('$SAB_FILE');
    });

    it('says the chosen task and preset in the summary', async () => {
        await resultFor('sonarr', { preset: '4' });

        expect(el('wizard-summary-task').textContent).toBe('Clean Subtitle Files');
        expect(el('wizard-summary-preset').textContent).toContain('Aggressive');
    });
});

describe('the command panel says where its command goes', () => {
    /** @param {string} format */
    async function shellPanelFor(format) {
        const { pending } = server();
        await walkToResult('custom-command', { format });
        pending[0]?.resolve('tbr_secret_token');
        await settle();
    }

    it.each(['unix', 'windows'])('tells the %s format to go in the source', async (format) => {
        await shellPanelFor(format);

        expect(visible('wizard-shell-intro-source')).toBe(true);
        expect(visible('wizard-shell-intro-prompt')).toBe(false);
        expect(visible('wizard-shell-paste-into-source')).toBe(true);
        expect(visible('wizard-shell-paste-into-prompt')).toBe(false);
        expect(visible('wizard-shell-save-step')).toBe(true);
        expect(visible('wizard-shell-prompt-step')).toBe(false);
        expect(visible('wizard-shell-variable-hint')).toBe(true);
        expect(visible('wizard-shell-source-note')).toBe(true);
    });

    it('presents PowerShell as a command to run, never as a field to paste into', async () => {
        await shellPanelFor('powershell');

        expect(visible('wizard-shell-intro-prompt')).toBe(true);
        expect(visible('wizard-shell-intro-source')).toBe(false);
        expect(visible('wizard-shell-paste-into-prompt')).toBe(true);
        expect(visible('wizard-shell-paste-into-source')).toBe(false);
        expect(visible('wizard-shell-prompt-step')).toBe(true);
        expect(visible('wizard-shell-save-step')).toBe(false);
        // A prompt reads no variable, so nothing names one.
        expect(visible('wizard-shell-variable-hint')).toBe(false);
        expect(visible('wizard-shell-source-note')).toBe(false);
        expect(el('wizard-shell-command').dataset.secret).toContain('Read-Host');
    });
});

describe('masking and copying', () => {
    /** @param {string} source @param {object} [choices] */
    async function resultFor(source, choices) {
        const { pending } = server();
        await walkToResult(source, choices);
        pending[0]?.resolve('tbr_secret_token');
        await settle();
    }

    /**
     * A media manager's webhook form asks for a username and password and keeps its headers
     * behind its advanced settings, so the step names the password, which is the token alone.
     */
    it('keeps the token out of the password until it is revealed', async () => {
        await resultFor('sonarr');

        const code = el('wizard-password');
        expect(code.textContent).not.toContain('tbr_secret_token');
        expect(code.textContent).not.toContain('Bearer');
        expect(code.dataset.secret).toBe('tbr_secret_token');
    });

    it('keeps the token out of the shown command', async () => {
        await resultFor('custom-command');

        const code = el('wizard-shell-command');
        expect(code.textContent).not.toContain('tbr_secret_token');
        expect(code.dataset.secret).toContain('tbr_secret_token');
    });

    it('shows the full value when the eye is pressed, and hides it again', async () => {
        await resultFor('sonarr');
        const box = /** @type {HTMLElement} */ (el('wizard-password').closest('.api-token-reveal'));
        const eye = /** @type {HTMLElement} */ (box.querySelector('.js-token-reveal'));

        eye.click();
        expect(el('wizard-password').textContent).toBe('tbr_secret_token');

        eye.click();
        expect(el('wizard-password').textContent).not.toContain('tbr_secret_token');
    });

    it('copies the real value while it is masked on screen', async () => {
        await resultFor('sonarr');

        click('wizard-password-copy');

        expect(copyTextToClipboard).toHaveBeenCalledWith(expect.anything(), 'tbr_secret_token');
    });

    it('copies the URL, which carries no credential', async () => {
        await resultFor('bazarr');

        click('wizard-bazarr-url-copy');

        const copied = vi.mocked(copyTextToClipboard).mock.calls[0][1];
        expect(copied).toBe(window.location.origin + '/hooks/triggers/' + SAVED_UID + '/subtitles-after-import');
        expect(copied).not.toContain('tbr_secret_token');
    });

    /**
     * Set in Bazarr sends the URL step 3 shows. The URL sits in a textarea, whose text node
     * keeps the placeholder the page was drawn with, so reading that sent "…" and the server
     * refused it as not this trigger's URL.
     */
    it('sends the URL the step shows when Set in Bazarr is pressed', async () => {
        const { pending, saves } = server();
        await walkToResult('bazarr');
        pending[0]?.resolve('tbr_secret_token');
        await settle();

        /** @type {HTMLElement} */ (document.querySelector('[data-wizard-set-subtitle-webhook="bazarr"]')).click();
        await settle();

        const sent = saves.find((save) => save.url.endsWith('/subtitle-manager-webhook'));
        expect(sent?.body).toEqual({
            connection: 'bazarr',
            url: window.location.origin + '/hooks/triggers/' + SAVED_UID + '/subtitles-after-import',
            replace: false,
        });
    });

    it('copies the whole command, token included', async () => {
        await resultFor('custom-command');

        click('wizard-shell-command-copy');

        const copied = vi.mocked(copyTextToClipboard).mock.calls[0][1];
        expect(copied).toContain('curl');
        expect(copied).toContain('/hooks/triggers/' + SAVED_UID);
        expect(copied).toContain('tbr_secret_token');
    });
});

describe('a reveal that is still in flight', () => {
    it('drops the answer for a token the wizard has moved on from', async () => {
        const { pending } = server();
        await walkToResult('sonarr');
        expect(pending).toHaveLength(1);
        expect(pending[0].id).toBe('1');

        // The user goes back and picks the other token while the first request is out.
        click('wizard-back');
        getCombobox('wizard-token-select')?.setValue('2');
        click('wizard-save');
        await settle();
        expect(pending).toHaveLength(2);

        // The first answer lands last. It must not be what the step shows.
        pending[1].resolve('token_for_two');
        await settle();
        pending[0].resolve('token_for_one');
        await settle();

        expect(el('wizard-password').dataset.secret).toBe('token_for_two');
    });

    it('drops the answer when the wizard was closed and opened again', async () => {
        const { pending } = server();
        await walkToResult('sonarr');

        click('webhook-setup-close');
        await walkToResult('bazarr');
        expect(pending).toHaveLength(2);

        pending[0].resolve('token_from_the_closed_session');
        await settle();

        // The stale answer never became this session's token.
        expect(el('wizard-bazarr-password').dataset.secret ?? '').not.toContain('token_from_the_closed_session');

        pending[1].resolve('token_from_this_session');
        await settle();
        expect(el('wizard-bazarr-password').dataset.secret).toBe('token_from_this_session');
    });
});

describe('a reveal the server refuses', () => {
    /** @returns {Promise<void>} */
    async function refusedResult() {
        const { pending } = server();
        await walkToResult('sonarr');
        pending[0].resolve(null);
        await settle();
    }

    it('says so instead of showing a finished setup', async () => {
        await refusedResult();

        expect(visible('wizard-token-error')).toBe(true);
        expect(el('wizard-token-error').textContent).toContain('could not be read');
    });

    it('turns off the copy buttons that would hand over a placeholder', async () => {
        await refusedResult();

        for (const id of ['wizard-password-copy', 'wizard-bazarr-password-copy', 'wizard-custom-header-value-copy', 'wizard-shell-command-copy']) {
            expect(/** @type {HTMLButtonElement} */ (el(id)).disabled).toBe(true);
        }
        click('wizard-password-copy');
        expect(copyTextToClipboard).not.toHaveBeenCalled();
    });

    it('does not ask again on every render, and clears once the wizard reopens', async () => {
        const { pending } = server();
        await walkToResult('sonarr');
        pending[0].resolve(null);
        await settle();
        expect(pending).toHaveLength(1);

        // Back and Save again: still one request, because the refusal is remembered.
        click('wizard-back');
        click('wizard-save');
        await settle();
        expect(pending).toHaveLength(1);

        // A new session asks again and succeeds.
        click('webhook-setup-close');
        await walkToResult('sonarr');
        expect(pending).toHaveLength(2);
        pending[1].resolve('tbr_second_try');
        await settle();

        expect(visible('wizard-token-error')).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (el('wizard-password-copy')).disabled).toBe(false);
        expect(el('wizard-password').dataset.secret).toBe('tbr_second_try');
    });
});

describe('the suggested name', () => {
    /** @returns {string} */
    const name = () => /** @type {HTMLInputElement} */ (el('wizard-name')).value;

    it('names a new trigger after its source and task', () => {
        click('webhook-setup-open');
        pickSource('radarr');
        expect(name()).toBe('');

        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        expect(name()).toBe('Radarr: Clean Subtitle Files');

        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);
        expect(name()).toBe('Radarr: Edit Tracks');
    });

    it('follows a source chosen again after going Back', () => {
        click('webhook-setup-open');
        pickSource('radarr');
        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        click('wizard-back');
        click('wizard-back');
        pickSource('sonarr');

        expect(name()).toBe('Sonarr: Clean Subtitle Files');
    });

    it('stops following once the user types a name', () => {
        click('webhook-setup-open');
        pickSource('radarr');
        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        type('wizard-name', 'Movie subtitles');
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(name()).toBe('Movie subtitles');
    });

    it('follows again once the user clears the name', () => {
        click('webhook-setup-open');
        pickSource('radarr');
        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);
        type('wizard-name', '');
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(name()).toBe('Radarr: Edit Tracks');
    });

    it('numbers the suggestion past the names other triggers hold, ignoring case', () => {
        renderPage({ existing: [{ id: 1, name: 'radarr: clean subtitle files' }, { id: 2, name: 'Radarr: Clean Subtitle Files 2' }] });
        click('webhook-setup-open');
        pickSource('radarr');
        getCombobox('wizard-task')?.setValue(CLEAN_SUBTITLE_FILES);

        expect(name()).toBe('Radarr: Clean Subtitle Files 3');
    });

    it('never renames a stored trigger when its task changes', () => {
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        getCombobox('wizard-task')?.setValue(EDIT_TRACKS);

        expect(name()).toBe('Imports');
    });
});

describe('a name another trigger holds', () => {
    it('is refused on step 1, before the save', () => {
        renderPage({ existing: [{ id: 3, name: 'Imports' }] });
        const { saves } = server();
        click('webhook-setup-open');
        fillStepOne('sonarr', { name: 'IMPORTS' });
        click('wizard-next');

        expect(el('wizard-step1-status').textContent).toBe('A trigger named "IMPORTS" already exists.');
        expect(document.querySelector('.wizard-step[data-step="1"]')?.hasAttribute('hidden')).toBe(false);
        expect(saves).toHaveLength(0);
    });

    it('is not refused when it is the edited trigger\'s own name', () => {
        renderPage({ existing: [{ id: 31, name: 'Imports' }] });
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        click('wizard-next');

        expect(document.querySelector('.wizard-step[data-step="2"]')?.hasAttribute('hidden')).toBe(false);
    });
});

describe('closing with unsaved changes', () => {
    it('closes at once when nothing was changed', () => {
        click('webhook-setup-open');
        pickSource('sonarr');
        click('webhook-setup-close');

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(el('webhook-setup-modal').hidden).toBe(true);
    });

    it.each(['close', 'backdrop', 'escape'])('asks before the %s way out discards a filled step', async (way) => {
        click('webhook-setup-open');
        fillStepOne('sonarr');
        if (way === 'backdrop') {
            const modal = el('webhook-setup-modal');
            modal.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
            modal.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
        } else if (way === 'escape') {
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        } else {
            click('webhook-setup-close');
        }
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(vi.mocked(confirmDialog).mock.calls[0][0]).toMatchObject({ title: 'Discard Changes', okLabel: 'Discard' });
        expect(el('webhook-setup-modal').hidden).toBe(true);
    });

    it('stays open when the question is declined', async () => {
        vi.mocked(confirmDialog).mockResolvedValueOnce(false);
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('webhook-setup-close');
        await settle();

        expect(el('webhook-setup-modal').hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (el('wizard-name')).value).toBe('Subtitles after import');
    });

    it('asks once a field of an edit changes', async () => {
        openTriggerWizard({ id: 31, name: 'Imports', source: 'sonarr', taskKey: CLEAN_SUBTITLE_FILES, presetIds: [], tokenId: '1' });
        type('wizard-name', 'Imports again');
        click('webhook-setup-close');
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
    });

    it('closes from step 3 without asking, because the trigger is saved', async () => {
        server();
        await walkToResult('sonarr');
        click('wizard-done');

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(el('webhook-setup-modal').hidden).toBe(true);
    });

    it('says a token minted before closing stays', async () => {
        server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-next');
        click('wizard-create-token-toggle');
        type('wizard-new-token-label', 'Radarr');
        click('wizard-create-token-btn');
        await settle();
        click('webhook-setup-close');
        await settle();

        expect(vi.mocked(confirmDialog).mock.calls[0][0].message)
            .toBe('Closing discards the trigger\'s unsaved changes. The token "Radarr" you created stays in API Tokens on the Security page.');
    });
});

describe('creating a token on step 2', () => {
    it('chooses the new token in the Token field and closes the create panel', async () => {
        const { saves } = server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-next');
        click('wizard-create-token-toggle');
        expect(visible('wizard-create-token-row')).toBe(true);
        type('wizard-new-token-label', 'Radarr');
        click('wizard-create-token-btn');
        await settle();

        expect(getCombobox('wizard-token-select')?.getValue()).toBe('7');
        expect(/** @type {HTMLInputElement} */ (el('wizard-token-select-input')).value).toBe('Radarr (New)');
        expect(el('wizard-token-status').textContent).toBe('Created "Radarr" and chose it.');
        expect(visible('wizard-create-token-row')).toBe(false);
        expect(visible('wizard-token-row')).toBe(true);
        expect(/** @type {HTMLInputElement} */ (el('wizard-new-token-label')).value).toBe('');

        click('wizard-save');
        await settle();
        expect(saves[0].body.token_id).toBe(7);
    });

    /**
     * The Token row stayed in sight above the create panel, so creating a token still showed
     * a dropdown choosing a different one.
     */
    it('hides the Token row while the create panel is open, and Use Existing Token brings it back', () => {
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-next');
        click('wizard-create-token-toggle');

        expect(visible('wizard-token-row')).toBe(false);
        expect(visible('wizard-create-token-row')).toBe(true);
        expect(visible('wizard-use-existing-token')).toBe(true);

        click('wizard-use-existing-token');

        expect(visible('wizard-token-row')).toBe(true);
        expect(visible('wizard-create-token-row')).toBe(false);
        expect(getCombobox('wizard-token-select')?.getValue()).toBe('1');
    });

    /** The hidden dropdown still holds a token, and saving with it would ignore the open panel. */
    it('refuses to save while the create panel is open', async () => {
        const { saves } = server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-next');
        click('wizard-create-token-toggle');
        click('wizard-save');
        await settle();

        expect(el('wizard-save-status').textContent).toBe('Create the token first, or use an existing one.');
        expect(saves).toHaveLength(0);
    });

    it('clears the note once another token is picked', async () => {
        server();
        click('webhook-setup-open');
        fillStepOne('sonarr');
        click('wizard-next');
        click('wizard-create-token-toggle');
        type('wizard-new-token-label', 'Radarr');
        click('wizard-create-token-btn');
        await settle();
        getCombobox('wizard-token-select')?.setValue('2');

        expect(el('wizard-token-status').textContent).toBe('');
    });
});
