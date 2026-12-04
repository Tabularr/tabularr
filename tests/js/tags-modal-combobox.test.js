/**
 * Integration check: the Title Tags dialogs' dropdowns are `data-combo` containers, and the
 * dialog-open helpers of settings-title-tags-dialogs.js drive them through setValue and
 * setOptions, so the hidden input the form submits carries the right value.
 *
 * It mirrors the modals.php markup for one static and one filled dropdown. It does not test
 * combobox.js itself, which combobox.test.js covers.
 */

import {beforeEach, describe, expect, it} from 'vitest';
import {initComboboxAuto, getCombobox} from 'app/combobox';
import {setComboOptions, setComboValue} from 'app/settings-title-tags-dialogs';

/** The markup the static dropdowns render with (ttag-policy-type shape). */
function staticComboMarkup(id, name, options, value) {
    const cfg = JSON.stringify({name, options, value});
    document.body.innerHTML += `<div id="${id}" data-combo='${cfg.replace(/'/g, "&#39;")}'></div>`;
}

/** The markup the dynamic dropdowns render with (empty feed-filled list). */
function dynamicComboMarkup(id, name, placeholderLabel) {
    const cfg = JSON.stringify({
        name,
        options: [{value: '', label: placeholderLabel}],
        value: '',
        placeholder: placeholderLabel,
    });
    document.body.innerHTML += `<div id="${id}" data-combo='${cfg.replace(/'/g, "&#39;")}'></div>`;
}

/** Hidden form value the combobox submits under `name`. */
function hiddenValue(id) {
    const wrapper = document.getElementById(id);
    const input = wrapper?.querySelector('input[type=hidden]');
    return input ? input.value : null;
}

describe('tags modal combobox migration', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('auto-inits a static data-combo container and submits the default value', () => {
        staticComboMarkup(
            'ttag-policy-type',
            'policy_type',
            [
                {value: 'protect_destructive', label: 'Block move to trash'},
                {value: 'block_mutation', label: 'Block all file mutations'},
            ],
            'protect_destructive',
        );

        initComboboxAuto();

        const cb = getCombobox('ttag-policy-type');
        expect(cb).not.toBeNull();
        expect(cb.getValue()).toBe('protect_destructive');
        expect(hiddenValue('ttag-policy-type')).toBe('protect_destructive');
    });

    it('setComboValue re-selects for an edit (the rule-assignment case)', () => {
        staticComboMarkup(
            'ttag-rule-assignment',
            'assignment_mode',
            [
                {value: 'add_only', label: 'Add only'},
                {value: 'maintain', label: 'Maintain'},
            ],
            'add_only',
        );
        initComboboxAuto();

        // openRuleModal(row) with ds.ttagRuleAssignment === 'maintain'
        setComboValue('ttag-rule-assignment', 'maintain');

        expect(getCombobox('ttag-rule-assignment').getValue()).toBe('maintain');
        expect(hiddenValue('ttag-rule-assignment')).toBe('maintain');
    });

    it('an optional dropdown keeps the value="" default selectable (workspace-column)', () => {
        dynamicComboMarkup('ttag-workspace-column', 'column_preset_id', 'Current columns');
        initComboboxAuto();

        const options = [
            {value: '', label: 'Current columns'},
            {value: 'col-1', label: 'My columns'},
        ];
        // Editing a row that had no preset:
        setComboOptions('ttag-workspace-column', options, '');

        const cb = getCombobox('ttag-workspace-column');
        expect(cb.getValue()).toBe('');
        expect(hiddenValue('ttag-workspace-column')).toBe('');
    });

    it('setComboOptions selects the preset a workspace saved', () => {
        dynamicComboMarkup('ttag-workspace-column', 'column_preset_id', 'Current columns');
        initComboboxAuto();

        setComboOptions('ttag-workspace-column', [{value: '', label: 'Current columns'}, {value: 'col-1', label: 'My columns'}], 'col-1');

        expect(getCombobox('ttag-workspace-column').getValue()).toBe('col-1');
        expect(hiddenValue('ttag-workspace-column')).toBe('col-1');
    });

    it('initComboboxAuto is idempotent (no double-init on repeated calls)', () => {
        staticComboMarkup(
            'ttag-workspace-view',
            'workspace_view',
            [
                {value: 'flat', label: 'Table'},
                {value: 'tree', label: 'Tree View'},
            ],
            'flat',
        );
        initComboboxAuto();
        initComboboxAuto(); // as main.js does after every htmx:afterSettle

        // Only one wrapper child .combobox is built.
        const wrappers = document.querySelectorAll('#ttag-workspace-view .combobox');
        expect(wrappers).toHaveLength(1);
    });
});
