/**
 * Tests for the ordered-list and select option controls in task-picker.js.
 *
 * renderOptionFields() draws an ordered list as an orderable token field, and
 * collectPickerOptions() reads its values in their order. Edit Tracks' preset bar holds the
 * same field. A select renders as the app's combobox and is collected as its value, whether
 * or not the container has been upgraded yet.
 */

import {afterEach, describe, expect, it} from 'vitest';
import {collectPickerOptions, renderOptionFields} from 'app/task-picker';
import {appState} from 'app/state';
import {initTokenFieldsAuto} from 'app/token-field';
import {installTaskKeys, TASK_KEYS} from './support/task-keys-fixture.js';

function mountFields(html) {
    const host = document.createElement('div');
    host.id = 'task-picker-option-fields';
    host.innerHTML = html;
    document.body.appendChild(host);
    initTokenFieldsAuto(host);
    return host;
}

/** @param {Element} target @param {string} key @param {KeyboardEventInit} [init] */
function press(target, key, init = {}) {
    target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true, ...init}));
}

/** @param {Element} host */
const tokens = (host) => Array.from(host.querySelectorAll('.token-field-token'));

afterEach(() => {
    document.body.innerHTML = '';
    appState.pickerTaskKey = null;
});

describe('ordered-list control', () => {
    it('renders the default array as orderable tokens and collects them in order', () => {
        const def = {
            options_schema: [{key: 'audio_lang_order', type: 'ordered-list', label: 'Audio language order'}],
            default_options: {audio_lang_order: ['en', 'ja', 'und']},
        };
        const host = mountFields(renderOptionFields(def, {}));

        expect(tokens(host).map((c) => c.getAttribute('data-value'))).toEqual(['en', 'ja', 'und']);
        expect(tokens(host).every((c) => c.getAttribute('draggable') === 'true')).toBe(true);
        expect(collectPickerOptions().audio_lang_order).toEqual(['en', 'ja', 'und']);
    });

    it('collects the order a person sets with Alt and an arrow key', () => {
        const def = {
            options_schema: [{key: 'sub_lang_order', type: 'ordered-list', label: 'Subs'}],
            default_options: {sub_lang_order: ['a', 'b', 'c']},
        };
        const host = mountFields(renderOptionFields(def, {}));

        const last = /** @type {HTMLElement} */ (tokens(host)[2]);
        last.focus();
        press(last, 'ArrowLeft', {altKey: true});
        press(/** @type {HTMLElement} */ (document.activeElement), 'ArrowLeft', {altKey: true});

        expect(collectPickerOptions().sub_lang_order).toEqual(['c', 'a', 'b']);
    });

    it('collects an empty ordered-list as an empty array', () => {
        const def = {
            options_schema: [{key: 'audio_keep_langs', type: 'ordered-list', label: 'Keep'}],
            default_options: {},
        };
        mountFields(renderOptionFields(def, {}));

        expect(collectPickerOptions().audio_keep_langs).toEqual([]);
    });
});

describe("Edit Tracks' preset bar", () => {
    it('offers the presets by name and posts the chosen ids in order', () => {
        installTaskKeys();
        appState.pickerTaskKey = TASK_KEYS.editTracks;
        mountFields('');
        const bar = document.createElement('div');
        bar.id = 'task-picker-preset-bar';
        const options = {
            orderable: true,
            label: 'Active track presets',
            source: {entries: [{value: '3', label: 'Anime'}, {value: '7', label: 'Movies'}], library: null},
        };
        bar.innerHTML = `<div id="task-picker-preset-ids" data-token-field='${JSON.stringify(options)}'></div>`;
        document.body.appendChild(bar);
        initTokenFieldsAuto(bar);

        const text = /** @type {HTMLInputElement} */ (bar.querySelector('.token-field-text'));
        text.focus();
        text.value = 'mov';
        text.dispatchEvent(new Event('input', {bubbles: true}));
        press(text, 'Enter');
        press(text, 'ArrowDown');
        press(text, 'Enter');

        expect(Array.from(bar.querySelectorAll('.token-field-label')).map((label) => label.textContent)).toEqual(['Movies', 'Anime']);
        expect(collectPickerOptions().preset_ids).toEqual(['7', '3']);
    });
});

describe('select control', () => {
    it('renders options as a combobox and collects the selected value', () => {
        const def = {
            options_schema: [{
                key: 'set_default_subs',
                type: 'select',
                label: 'Default subs',
                options: [
                    {value: 'none', label: 'None'},
                    {value: 'first', label: 'First'},
                ],
            }],
            default_options: {set_default_subs: 'first'},
        };
        mountFields(renderOptionFields(def, {}));

        // A select field is the app's combobox now, not a native <select>, so the
        // modal has one dropdown look throughout.
        expect(document.querySelector('select')).toBeNull();
        const el = document.querySelector('[data-option-key="set_default_subs"]');
        expect(el).not.toBeNull();
        expect(JSON.parse(el.getAttribute('data-combo')).options).toEqual([
            {value: 'none', label: 'None'},
            {value: 'first', label: 'First'},
        ]);
        expect(collectPickerOptions().set_default_subs).toBe('first');
    });

    it('collects the live combobox value once the container is upgraded', async () => {
        const {initComboboxAuto, getCombobox} = await import('app/combobox');
        const def = {
            options_schema: [{
                key: 'set_default_subs',
                type: 'select',
                label: 'Default subs',
                options: [{value: 'none', label: 'None'}, {value: 'first', label: 'First'}],
            }],
            default_options: {set_default_subs: 'first'},
        };
        mountFields(renderOptionFields(def, {}));
        initComboboxAuto();

        getCombobox('picker-opt-set_default_subs').setValue('none');

        expect(collectPickerOptions().set_default_subs).toBe('none');
    });
});
