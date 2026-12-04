/**
 * Tests for builder-actions.js, the delegated actions of the three preset builders.
 *
 * Mirrors: web/assets/js/app/builder-actions.js
 *
 * The footer's Close takes the header close button's path, so an unsaved edit asks before
 * the builder closes and a clean builder closes straight away. Save leaves the builder open
 * on the saved preset and says so in the footer, and Save & Close closes it once the save
 * has gone through.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/confirm', () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));

import {installActionDelegation} from 'app/actions';
import 'app/builder-actions';
import {confirmDialog} from 'app/confirm';

installActionDelegation();

const DIRTY_FLAG = {column: 'columnBuilderDirty', filter: 'filterBuilderDirty', style: 'styleBuilderDirty'};
const PRESET_LIST = {column: 'columnPresets', filter: 'filterPresets', style: 'stylePresets'};

/**
 * The parts of a builder modal the close path reads, with the footer Close the view draws.
 * @param {string} kind
 */
function renderBuilder(kind) {
    document.body.innerHTML = `
        <div id="${kind}-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="${kind}">
            <div id="${kind}-builder-panel" class="modal-content">
                <input id="${kind}-builder-name" value="">
                <div class="modal-footer modal-footer--split shared-builder-default-only">
                    <div class="modal-footer__actions">
                        <button class="btn btn--ghost" type="button" data-action="builder.close">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    return document.getElementById(`${kind}-builder-modal`);
}

/** Lets the awaited confirm and the close after it settle. */
async function settle() {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
}

beforeEach(() => {
    vi.mocked(confirmDialog).mockReset();
    for (const flag of Object.values(DIRTY_FLAG)) {
        window.appState[flag] = false;
    }
});

describe.each(['column', 'filter', 'style'])('the %s builder footer Close', (kind) => {
    it('asks before discarding an unsaved edit, and stays open when the answer is no', async () => {
        const modal = renderBuilder(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        vi.mocked(confirmDialog).mockResolvedValue(false);

        modal.querySelector('.modal-footer [data-action="builder.close"]').click();
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(vi.mocked(confirmDialog).mock.calls[0][0].title).toBe('Discard changes?');
        expect(modal.hidden).toBe(false);
    });

    it('closes once the discard is confirmed', async () => {
        const modal = renderBuilder(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        vi.mocked(confirmDialog).mockResolvedValue(true);

        modal.querySelector('.modal-footer [data-action="builder.close"]').click();
        await settle();

        expect(modal.hidden).toBe(true);
    });

    it('closes without asking when nothing is unsaved', async () => {
        const modal = renderBuilder(kind);

        modal.querySelector('.modal-footer [data-action="builder.close"]').click();
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(true);
    });
});

/**
 * A builder modal in create mode with the footer the view draws, holding a new preset's name.
 * @param {string} kind
 */
function renderBuilderWithSave(kind) {
    document.body.innerHTML = `
        <div id="${kind}-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="${kind}">
            <div id="${kind}-builder-panel" class="modal-content">
                <input id="${kind}-builder-name" value="Night shift">
                <input id="${kind}-builder-preset-id" type="hidden" value="">
                <div class="modal-footer modal-footer--split shared-builder-default-only">
                    <div id="${kind}-builder-status" class="inline-status inline-status--sm" role="status"></div>
                    <button class="btn btn--ghost" type="button" id="${kind}-builder-delete-btn" data-action="builder.delete-preset">Discard Draft</button>
                    <div class="modal-footer__actions">
                        <button class="btn btn--ghost" type="button" data-action="builder.close">Close</button>
                        <button class="btn btn--secondary" type="button" id="${kind}-builder-save-btn" data-action="builder.save-preset" data-builder-command="save">Save</button>
                        <button class="btn btn--primary" type="button" id="${kind}-builder-save-close-btn" data-action="builder.save-close" data-builder-command="save-close"><i></i>Save &amp; Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    return document.getElementById(`${kind}-builder-modal`);
}

/** A save endpoint that answers with preset 49 in the list. */
function mockSaveEndpoint() {
    global.fetch = vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: {get: () => 'application/json'},
        json: () => Promise.resolve({
            ok: true,
            data: {saved_preset_id: '49', presets: [{id: '49', name: 'Night shift', rules: [], styles: [], columns: []}]},
        }),
    });
}

/**
 * Waits for the save to finish, which the footer status reports.
 * @param {string} kind
 */
async function saved(kind) {
    await vi.waitFor(() => expect(document.getElementById(`${kind}-builder-status`).textContent).toBe('Preset saved.'));
}

/** The fields one save request sent. */
function sentFields(call) {
    return new URLSearchParams(String(call[1].body));
}

describe.each(['column', 'filter', 'style'])('the %s builder Save', (kind) => {
    beforeEach(() => {
        window.appState[PRESET_LIST[kind]] = [];
        window.appState.columnBuilderColumns = [];
        window.appState.columnBuilderMode = 'create';
        window.appState.filterBuilderRules = [];
        window.appState.styleBuilderRules = [];
        window.appState.activeStylePresetIds = [];
        mockSaveEndpoint();
    });

    it('stays open on the saved preset and says it was saved', async () => {
        const modal = renderBuilderWithSave(kind);
        window.appState[DIRTY_FLAG[kind]] = true;

        modal.querySelector('[data-action="builder.save-preset"]').click();
        await saved(kind);

        expect(modal.hidden).toBe(false);
        expect(document.getElementById(`${kind}-builder-preset-id`).value).toBe('49');
        expect(document.getElementById(`${kind}-builder-delete-btn`).textContent).toBe('Delete Preset');
        expect(document.getElementById(`${kind}-builder-status`).textContent).toBe('Preset saved.');
        expect(window.appState[DIRTY_FLAG[kind]]).toBe(false);
    });

    it('closes after the save without asking', async () => {
        const modal = renderBuilderWithSave(kind);
        window.appState[DIRTY_FLAG[kind]] = true;

        modal.querySelector('[data-action="builder.save-preset"]').click();
        await saved(kind);
        modal.querySelector('[data-action="builder.close"]').click();
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(true);
    });

    it('asks again after a further edit, and the edit clears the saved status', async () => {
        const modal = renderBuilderWithSave(kind);
        vi.mocked(confirmDialog).mockResolvedValue(false);

        modal.querySelector('[data-action="builder.save-preset"]').click();
        await saved(kind);
        const name = document.getElementById(`${kind}-builder-name`);
        name.value = 'Night shift 2';
        name.dispatchEvent(new Event('input', {bubbles: true}));

        expect(document.getElementById(`${kind}-builder-status`).textContent).toBe('');
        modal.querySelector('[data-action="builder.close"]').click();
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(modal.hidden).toBe(false);
    });

    it('keeps an edit made while the save is in flight unsaved', async () => {
        const modal = renderBuilderWithSave(kind);
        let release = () => {};
        const respond = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: {get: () => 'application/json'},
            json: () => Promise.resolve({ok: true, data: {saved_preset_id: '49', presets: []}}),
        });
        global.fetch = vi.fn(() => new Promise((resolve) => {
            release = () => resolve(respond());
        }));

        modal.querySelector('[data-action="builder.save-preset"]').click();
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(1));
        const name = document.getElementById(`${kind}-builder-name`);
        name.value = 'Night shift 2';
        name.dispatchEvent(new Event('input', {bubbles: true}));
        release();
        await vi.waitFor(() => expect(document.getElementById(`${kind}-builder-preset-id`).value).toBe('49'));

        expect(document.getElementById(`${kind}-builder-status`).textContent).toBe('');
        modal.querySelector('[data-action="builder.close"]').click();
        await settle();
        expect(confirmDialog).toHaveBeenCalledTimes(1);
    });

    it('updates the saved preset on the next save rather than creating a second one', async () => {
        const modal = renderBuilderWithSave(kind);

        modal.querySelector('[data-action="builder.save-preset"]').click();
        await saved(kind);
        modal.querySelector('[data-action="builder.save-preset"]').click();
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));

        expect(sentFields(global.fetch.mock.calls[0]).get('preset_id')).toBe('');
        expect(sentFields(global.fetch.mock.calls[1]).get('preset_id')).toBe('49');
    });
});

describe.each(['column', 'filter', 'style'])('the %s builder Save & Close', (kind) => {
    beforeEach(() => {
        window.appState[PRESET_LIST[kind]] = [];
        window.appState.columnBuilderColumns = [];
        window.appState.columnBuilderMode = 'create';
        window.appState.filterBuilderRules = [];
        window.appState.styleBuilderRules = [];
        window.appState.activeStylePresetIds = [];
        mockSaveEndpoint();
    });

    it('saves and then closes without asking', async () => {
        const modal = renderBuilderWithSave(kind);
        window.appState[DIRTY_FLAG[kind]] = true;

        modal.querySelector('[data-action="builder.save-close"]').click();
        await vi.waitFor(() => expect(modal.hidden).toBe(true));

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it('stays open with the edit when the save fails', async () => {
        const modal = renderBuilderWithSave(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 500,
            headers: {get: () => 'application/json'},
            json: () => Promise.resolve({ok: false, error: 'Disk full.'}),
        });

        const button = modal.querySelector('[data-action="builder.save-close"]');
        button.click();
        await vi.waitFor(() => expect(button.getAttribute('aria-busy')).toBeNull());
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(false);
        expect(window.appState[DIRTY_FLAG[kind]]).toBe(true);
    });

    it('stays open and sends nothing when the preset has no name', async () => {
        const modal = renderBuilderWithSave(kind);
        document.getElementById(`${kind}-builder-name`).value = '';

        const button = modal.querySelector('[data-action="builder.save-close"]');
        button.click();
        await vi.waitFor(() => expect(button.getAttribute('aria-busy')).toBeNull());
        await settle();

        expect(global.fetch).not.toHaveBeenCalled();
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(false);
    });
});

describe.each(['column', 'filter', 'style'])('the %s builder Save gate', (kind) => {
    beforeEach(() => {
        window.appState[PRESET_LIST[kind]] = [];
        window.appState.columnBuilderColumns = [];
        window.appState.columnBuilderMode = 'create';
        window.appState.filterBuilderRules = [];
        window.appState.styleBuilderRules = [];
        window.appState.activeStylePresetIds = [];
        mockSaveEndpoint();
    });

    it('leaves a new preset savable, then waits for an edit once it is saved', async () => {
        const modal = renderBuilderWithSave(kind);
        document.dispatchEvent(new Event('htmx:afterSettle'));
        const save = document.getElementById(`${kind}-builder-save-btn`);
        const saveClose = document.getElementById(`${kind}-builder-save-close-btn`);
        expect(save.disabled).toBe(false);
        expect(saveClose.disabled).toBe(false);

        save.click();
        await saved(kind);
        await vi.waitFor(() => expect(save.disabled).toBe(true));
        expect(saveClose.disabled).toBe(true);

        const name = document.getElementById(`${kind}-builder-name`);
        name.value = 'Night shift 2';
        name.dispatchEvent(new Event('input', {bubbles: true}));
        await vi.waitFor(() => expect(save.disabled).toBe(false));
        expect(saveClose.disabled).toBe(false);
        expect(modal.hidden).toBe(false);
    });
});

/**
 * A builder modal on saved preset 7, with the menu entries that replace it.
 * @param {string} kind
 */
function renderBuilderWithMenu(kind) {
    document.body.innerHTML = `
        <div id="${kind}-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="${kind}">
            <div id="${kind}-builder-panel" class="modal-content">
                <input id="${kind}-builder-name" value="">
                <input id="${kind}-builder-preset-id" type="hidden" value="7">
                <div id="${kind}-builder-hamburger-menu" class="menu">
                    <button class="menu-item" type="button" data-action="builder.new-preset">New Preset</button>
                    <button class="menu-item" type="button" data-action="builder.duplicate-preset">Duplicate Preset</button>
                </div>
                <div id="${kind}-builder-rows"></div>
            </div>
        </div>`;

    return document.getElementById(`${kind}-builder-modal`);
}

const PRE_CREATE = {column: 'columnBuilderPreCreatePresetId', filter: 'filterBuilderPreCreatePresetId', style: 'styleBuilderPreCreatePresetId'};

describe.each(['column', 'filter', 'style'])('the %s builder menu entries that replace the preset', (kind) => {
    beforeEach(() => {
        window.appState[PRE_CREATE[kind]] = 'untouched';
        // A new column preset draws its rows, which reads the field population queue.
        window.appState._fieldPopulationFetching = new Set();
        global.fetch = vi.fn().mockReturnValue(new Promise(() => {}));
    });

    it('asks before New Preset discards an unsaved edit, and keeps the edit when the answer is no', async () => {
        const modal = renderBuilderWithMenu(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        vi.mocked(confirmDialog).mockResolvedValue(false);

        modal.querySelector('[data-action="builder.new-preset"]').click();
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(vi.mocked(confirmDialog).mock.calls[0][0].message).toBe(`Starting a new preset discards your unsaved ${kind} preset changes.`);
        expect(window.appState[PRE_CREATE[kind]]).toBe('untouched');
        expect(window.appState[DIRTY_FLAG[kind]]).toBe(true);
    });

    it('starts the new preset once the discard is confirmed', async () => {
        const modal = renderBuilderWithMenu(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        vi.mocked(confirmDialog).mockResolvedValue(true);

        modal.querySelector('[data-action="builder.new-preset"]').click();
        await settle();

        expect(window.appState[PRE_CREATE[kind]]).not.toBe('untouched');
    });

    it('starts a new preset without asking when nothing is unsaved', async () => {
        const modal = renderBuilderWithMenu(kind);

        modal.querySelector('[data-action="builder.new-preset"]').click();
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(window.appState[PRE_CREATE[kind]]).not.toBe('untouched');
    });

    it('asks before Duplicate discards an unsaved edit, and sends nothing when the answer is no', async () => {
        const modal = renderBuilderWithMenu(kind);
        window.appState[DIRTY_FLAG[kind]] = true;
        vi.mocked(confirmDialog).mockResolvedValue(false);

        modal.querySelector('[data-action="builder.duplicate-preset"]').click();
        await settle();

        expect(vi.mocked(confirmDialog).mock.calls[0][0].message).toBe(`Duplicating copies the saved preset and discards your unsaved ${kind} preset changes.`);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('duplicates without asking when nothing is unsaved', async () => {
        const modal = renderBuilderWithMenu(kind);

        modal.querySelector('[data-action="builder.duplicate-preset"]').click();
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(global.fetch).toHaveBeenCalledTimes(1);
    });
});
