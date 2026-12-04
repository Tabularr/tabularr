/**
 * Tests for settings-defaults.js. SnapshotFormJson.
 *
 * Mirrors: web/assets/js/app/settings-defaults.js
 *
 * Note: despite the name "Json", snapshotFormJson returns a plain
 * object (delegates to snapshotFormObj), not a JSON string.
 */

import { describe, it, expect, vi } from 'vitest';
import {confirmDialog} from 'app/confirm';

vi.mock('app/confirm', () => ({confirmDialog: vi.fn()}));
import {
    adoptNewFields,
    commitDefaults,
    omitUnchangedFields,
    previewDefaults,
    refreshSavedBaseline,
    requestDefaultsReset,
    restoreDefaults,
    snapshotFormJson,
    updateResetButtonState,
    updateSaveButtonState,
} from 'app/settings-defaults';
import {getTokenField, initTokenFieldsAuto} from 'app/token-field';

describe('snapshotFormJson()', () => {
    it('returns an object of form field name→value', () => {
        const form = document.createElement('form');

        const input1 = document.createElement('input');
        input1.name = 'server_name';
        input1.value = 'My Server';
        form.appendChild(input1);

        const input2 = document.createElement('input');
        input2.name = 'port';
        input2.value = '8080';
        form.appendChild(input2);

        const result = snapshotFormJson(form);

        expect(result.server_name).toBe('My Server');
        expect(result.port).toBe('8080');
    });

    it('handles select elements', () => {
        const form = document.createElement('form');

        const select = document.createElement('select');
        select.name = 'type';
        select.innerHTML = '<option value="radarr" selected>Radarr</option>';
        form.appendChild(select);

        const result = snapshotFormJson(form);

        expect(result.type).toBe('radarr');
    });

    it('handles textarea elements', () => {
        const form = document.createElement('form');

        const textarea = document.createElement('textarea');
        textarea.name = 'notes';
        textarea.value = 'some notes';
        form.appendChild(textarea);

        const result = snapshotFormJson(form);

        expect(result.notes).toBe('some notes');
    });

    it('snapshots checkboxes by their value attribute', () => {
        const form = document.createElement('form');

        const cb1 = document.createElement('input');
        cb1.type = 'checkbox';
        cb1.name = 'enabled';
        cb1.checked = true;
        form.appendChild(cb1);

        const cb2 = document.createElement('input');
        cb2.type = 'checkbox';
        cb2.name = 'ssl';
        cb2.checked = false;
        form.appendChild(cb2);

        const result = snapshotFormJson(form);

        // snapshotField reads .value, which defaults to "on" for checkboxes
        // regardless of checked state in jsdom.
        expect(result.enabled).toBe('on');
        expect(result.ssl).toBe('on');
    });

    it('returns empty object for empty form', () => {
        const form = document.createElement('form');
        const result = snapshotFormJson(form);
        expect(result).toEqual({});
    });

    it('includes fields with empty values', () => {
        const form = document.createElement('form');

        const input = document.createElement('input');
        input.name = 'optional_field';
        input.value = '';
        form.appendChild(input);

        const result = snapshotFormJson(form);

        expect(result).toHaveProperty('optional_field');
        expect(result.optional_field).toBe('');
    });

    it('handles multiple fields of same name (takes last)', () => {
        const form = document.createElement('form');

        const input1 = document.createElement('input');
        input1.name = 'dup';
        input1.value = 'first';
        form.appendChild(input1);

        const input2 = document.createElement('input');
        input2.name = 'dup';
        input2.value = 'second';
        form.appendChild(input2);

        const result = snapshotFormJson(form);

        // namedFields iterates, map[key] = last write wins
        expect(result.dup).toBe('second');
    });
});

/**
 * An "Automatic" field is two inputs sharing one name, and every helper here has to see
 * it as ONE field holding the value that would actually be submitted.
 *
 * Read as a group these are a regression suite for one bug class: a snapshot-based form
 * differ silently mis-reads a field whose name is not unique. It cost the two pages that
 * have such a field their Save button state, their Reset button state, their Reset
 * behavior, and, worst, turned a hover over Reset into a silent conversion of
 * "Automatic" to a pinned number.
 */
describe('settings-defaults × an Automatic field', () => {
    /**
     * A settings form carrying one auto-capable key plus one ordinary one.
     *
     * @param {{auto: boolean, number?: string, retention?: string}} opts
     */
    function buildForm(opts) {
        const number = opts.number ?? '197';
        const auto = opts.auto;

        const form = document.createElement('form');
        form.dataset.defaults = JSON.stringify({
            'library_cache_size_mb': 'auto',
            'backups.retention_count': '10',
        });
        form.innerHTML = `
            <button type="button" id="settings-reset-btn"></button>
            <button type="submit" id="settings-save-btn"></button>
            <span id="settings-save-status"></span>
            <div class="settings-row">
                <div class="auto-field" data-automatic-field>
                    <label class="auto-field__mode">
                        <input type="checkbox" data-automatic-toggle ${auto ? 'checked' : ''}>
                    </label>
                    <div class="auto-field__manual">
                        <input type="hidden" name="library_cache_size_mb" value="auto"
                               data-automatic-sentinel ${auto ? '' : 'disabled'}>
                        <input type="number" name="library_cache_size_mb"
                               data-automatic-number value="${number}" ${auto ? 'disabled' : ''}>
                    </div>
                    <p class="auto-field__resolved" data-automatic-resolved ${auto ? '' : 'hidden'}></p>
                </div>
            </div>
            <div class="settings-row">
                <input type="number" name="backups.retention_count" value="${opts.retention ?? '10'}">
            </div>`;
        return form;
    }

    /** @param {HTMLFormElement} form */
    function state(form) {
        const field = form.querySelector('[data-automatic-field]');
        return {
            checked: field.querySelector('[data-automatic-toggle]').checked,
            sentinel: field.querySelector('[data-automatic-sentinel]'),
            number: field.querySelector('[data-automatic-number]'),
        };
    }

    it('snapshots the field once, as the value that would be submitted', () => {
        expect(snapshotFormJson(buildForm({ auto: true })).library_cache_size_mb).toBe('auto');
        expect(snapshotFormJson(buildForm({ auto: false, number: '128' })).library_cache_size_mb).toBe('128');
    });

    it('leaves Save disabled on an untouched form, in either mode', () => {
        // Two inputs sharing a name made the baseline unmatchable: the map kept the
        // number, the hidden sentinel then always compared unequal, and Save armed itself
        // on the first keystroke anywhere on the page and never disarmed, not even
        // straight after a successful save.
        for (const auto of [true, false]) {
            const form = buildForm({ auto });
            refreshSavedBaseline(form);
            updateSaveButtonState(form);

            expect(form.querySelector('#settings-save-btn').disabled).toBe(true);
        }
    });

    it('enables Save once the mode actually changes', () => {
        const form = buildForm({ auto: true });
        refreshSavedBaseline(form);

        state(form).sentinel.disabled = true;
        state(form).number.disabled = false;
        form.querySelector('[data-automatic-toggle]').checked = false;
        updateSaveButtonState(form);

        expect(form.querySelector('#settings-save-btn').disabled).toBe(false);
    });

    it('leaves Reset disabled when every field is already at its default', () => {
        const form = buildForm({ auto: true });

        updateResetButtonState(form);

        expect(form.querySelector('#settings-reset-btn').disabled).toBe(true);
    });

    it('enables Reset when the field is pinned away from Automatic', () => {
        const form = buildForm({ auto: false, number: '128' });

        updateResetButtonState(form);

        expect(form.querySelector('#settings-reset-btn').disabled).toBe(false);
    });

    it('Reset restores Automatic instead of blanking the number box', () => {
        const form = buildForm({ auto: false, number: '128' });

        commitDefaults(form.querySelector('#settings-reset-btn'));

        const after = state(form);
        expect(after.checked).toBe(true);
        expect(after.number.value).toBe('128');   // not "". The sanitized sentinel
        expect(after.number.disabled).toBe(true);
        expect(after.sentinel.disabled).toBe(false);
        expect(snapshotFormJson(form).library_cache_size_mb).toBe('auto');
    });

    it('a hover over Reset and away leaves an Automatic field on Automatic', () => {
        // The silent one: restoreFieldValues used to write the number into the hidden
        // sentinel, which is the enabled input in this mode, so the next save pinned
        // the value the page was merely displaying.
        const form = buildForm({ auto: true, number: '197' });

        previewDefaults(form.querySelector('#settings-reset-btn'));
        restoreDefaults(form.querySelector('#settings-reset-btn'));

        const after = state(form);
        expect(after.checked).toBe(true);
        expect(after.sentinel.value).toBe('auto');
        expect(after.sentinel.disabled).toBe(false);
        expect(snapshotFormJson(form).library_cache_size_mb).toBe('auto');
    });

    it('marks the rows a defaults preview changes, and unmarks them on the way back', () => {
        const form = buildForm({ auto: false, number: '128' });
        const rows = () => [...form.querySelectorAll('.settings-row')].map((row) => row.classList.contains('has-changed'));

        previewDefaults(form.querySelector('#settings-reset-btn'));
        expect(rows()).toEqual([true, false]);

        restoreDefaults(form.querySelector('#settings-reset-btn'));
        expect(rows()).toEqual([false, false]);
    });

    it('round-trips a pinned field through preview and back', () => {
        const form = buildForm({ auto: false, number: '128' });

        previewDefaults(form.querySelector('#settings-reset-btn'));
        expect(snapshotFormJson(form).library_cache_size_mb).toBe('auto');

        restoreDefaults(form.querySelector('#settings-reset-btn'));

        const after = state(form);
        expect(after.checked).toBe(false);
        expect(after.number.value).toBe('128');
        expect(after.number.disabled).toBe(false);
        expect(snapshotFormJson(form).library_cache_size_mb).toBe('128');
    });

    it('keeps the saved values when reset confirmation is canceled', async () => {
        const form = buildForm({auto: false, number: '128'});
        const button = form.querySelector('#settings-reset-btn');
        previewDefaults(button);
        vi.mocked(confirmDialog).mockResolvedValueOnce(false);

        await requestDefaultsReset(button);

        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({title: 'Reset Defaults'}));
        expect(snapshotFormJson(form).library_cache_size_mb).toBe('128');
    });

    it('loads the defaults after reset confirmation', async () => {
        const form = buildForm({auto: false, number: '128'});
        const button = form.querySelector('#settings-reset-btn');
        vi.mocked(confirmDialog).mockResolvedValueOnce(true);

        await requestDefaultsReset(button);

        expect(snapshotFormJson(form).library_cache_size_mb).toBe('auto');
    });

    it('highlights the whole field during a preview, not one of its two inputs', () => {
        const form = buildForm({ auto: false, number: '128' });

        previewDefaults(form.querySelector('#settings-reset-btn'));

        expect(form.querySelector('[data-automatic-field]').classList.contains('is-changed')).toBe(true);
    });

    it('still tracks the ordinary fields beside it', () => {
        const form = buildForm({ auto: true, retention: '25' });

        updateResetButtonState(form);

        expect(form.querySelector('#settings-reset-btn').disabled).toBe(false);
        expect(snapshotFormJson(form)['backups.retention_count']).toBe('25');
    });
});

describe('settings-defaults × a token field', () => {
    /** @param {string[]} values */
    function buildForm(values) {
        const form = document.createElement('form');
        form.dataset.defaults = JSON.stringify({'library.enrich.only_extensions': '@audio, @video'});
        const options = JSON.stringify({name: 'library.enrich.only_extensions', values, separator: ', '});
        form.innerHTML = `
            <button type="button" id="settings-reset-btn"></button>
            <button type="submit" id="settings-save-btn"></button>
            <span id="settings-save-status"></span>
            <div class="settings-row"><div id="enrich" data-token-field='${options}'></div></div>`;
        document.body.replaceChildren(form);
        initTokenFieldsAuto(form);
        return form;
    }

    const tokens = () => getTokenField('enrich')?.getValues();

    it('reads a field at its default as no change, so Reset starts disabled', () => {
        const form = buildForm(['@audio', '@video']);

        updateResetButtonState(form);

        expect(snapshotFormJson(form)['library.enrich.only_extensions']).toBe('@audio, @video');
        expect(form.querySelector('#settings-reset-btn').disabled).toBe(true);
    });

    it('shows the defaults in the tokens during a preview, and the saved values after it', () => {
        const form = buildForm(['mkv']);
        const button = form.querySelector('#settings-reset-btn');

        previewDefaults(button);
        expect(tokens()).toEqual(['@audio', '@video']);
        expect(form.querySelector('#enrich').classList.contains('is-changed')).toBe(true);

        restoreDefaults(button);
        expect(tokens()).toEqual(['mkv']);
        expect(snapshotFormJson(form)['library.enrich.only_extensions']).toBe('mkv');
    });

    it('loads the default tokens after reset confirmation and enables Save', async () => {
        const form = buildForm(['mkv']);
        refreshSavedBaseline(form);
        vi.mocked(confirmDialog).mockResolvedValueOnce(true);

        await requestDefaultsReset(form.querySelector('#settings-reset-btn'));

        expect(tokens()).toEqual(['@audio', '@video']);
        expect(snapshotFormJson(form)['library.enrich.only_extensions']).toBe('@audio, @video');
        updateSaveButtonState(form);
        expect(form.querySelector('#settings-save-btn').disabled).toBe(false);
    });
});

// A large two-choice control is a radio group, which is one setting however many radios it
// draws, and its row names the checked value for the sentence that states its effect.
describe('a radio group', () => {
    function radioForm() {
        document.body.innerHTML = `
            <form data-defaults='{"library_read_only":"1"}'>
                <button type="button" id="settings-reset-btn"></button>
                <button type="submit" id="settings-save-btn"></button>
                <div class="settings-row" data-choice="0">
                    <div class="segmented-control" role="radiogroup">
                        <input type="radio" name="library_read_only" value="1" id="ro-1">
                        <input type="radio" name="library_read_only" value="0" id="ro-0" checked>
                    </div>
                </div>
            </form>`;
        const form = /** @type {HTMLFormElement} */ (document.querySelector('form'));
        return {
            form,
            row: /** @type {HTMLElement} */ (form.querySelector('.settings-row')),
            group: /** @type {HTMLElement} */ (form.querySelector('[role=radiogroup]')),
            readOnly: /** @type {HTMLInputElement} */ (form.querySelector('#ro-1')),
            readWrite: /** @type {HTMLInputElement} */ (form.querySelector('#ro-0')),
            reset: /** @type {HTMLButtonElement} */ (form.querySelector('#settings-reset-btn')),
            save: /** @type {HTMLButtonElement} */ (form.querySelector('#settings-save-btn')),
        };
    }

    it('is one setting whose value is the checked radio', () => {
        const {form} = radioForm();

        expect(snapshotFormJson(form)).toEqual({library_read_only: '0'});
    });

    it('enables Save while another radio is checked and Reset while it differs from the default', () => {
        const {form, readOnly, readWrite, reset, save} = radioForm();
        refreshSavedBaseline(form);
        updateSaveButtonState(form);
        updateResetButtonState(form);
        expect(save.disabled).toBe(true);
        expect(reset.disabled).toBe(false);

        readOnly.checked = true;
        updateSaveButtonState(form);
        updateResetButtonState(form);
        expect(save.disabled).toBe(false);
        expect(reset.disabled).toBe(true);

        readWrite.checked = true;
        updateSaveButtonState(form);
        expect(save.disabled).toBe(true);
    });

    it('previews the default with its sentence and puts the stored choice back', () => {
        const {group, readOnly, readWrite, reset, row} = radioForm();

        previewDefaults(reset);
        expect(readOnly.checked).toBe(true);
        expect(row.dataset.choice).toBe('1');
        expect(group.classList.contains('is-changed')).toBe(true);

        restoreDefaults(reset);
        expect(readWrite.checked).toBe(true);
        expect(row.dataset.choice).toBe('0');
        expect(group.classList.contains('is-changed')).toBe(false);
    });

    it('announces the loaded default as a change of the checked radio', () => {
        const {readOnly, reset} = radioForm();
        const changed = vi.fn();
        readOnly.addEventListener('change', changed);

        commitDefaults(reset);

        expect(readOnly.checked).toBe(true);
        expect(changed).toHaveBeenCalledTimes(1);
    });
});

describe('a field posted only when it changed', () => {
    /** The Metadata page form: one setting, and the hidden field that carries the main order. */
    function mountOrderForm() {
        document.body.innerHTML = `
          <form data-defaults='{"metadata.match_titles":"1"}'>
            <input type="hidden" name="metadata.match_titles" value="1">
            <input type="hidden" name="precedence" data-settings-post-changed value="servarr,plex">
          </form>`;
        const form = /** @type {HTMLFormElement & {_savedBaseline?: Object<string,string>}} */ (document.querySelector('form'));
        form._savedBaseline = snapshotFormJson(form);

        return form;
    }

    /** An order the page drew is no change, so the save leaves it out and queues no rebuild. */
    it('is left out of a save while it holds what the page drew, and posted once it changes', () => {
        const form = mountOrderForm();
        const parameters = {'metadata.match_titles': '1', precedence: 'servarr,plex'};
        omitUnchangedFields(form, parameters);
        expect(parameters).toEqual({});

        /** @type {HTMLInputElement} */ (form.querySelector('[name="precedence"]')).value = 'plex,servarr';
        const changed = {'metadata.match_titles': '1', precedence: 'plex,servarr'};
        omitUnchangedFields(form, changed);
        expect(changed).toEqual({precedence: 'plex,servarr'});
    });

    /** Rows drawn after the page loaded join the baseline with the stored values they were drawn with. */
    it('joins the saved baseline when it was drawn after the page loaded, keeping what was there', () => {
        const form = mountOrderForm();
        form.insertAdjacentHTML('beforeend', '<input name="plex_provider.host" value="http://192.0.2.20:7676">');
        form._savedBaseline.precedence = 'emby';

        adoptNewFields(form);

        expect(form._savedBaseline['plex_provider.host']).toBe('http://192.0.2.20:7676');
        expect(form._savedBaseline.precedence).toBe('emby');
    });
});
