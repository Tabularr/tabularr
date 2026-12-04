/**
 * Tests for settings-automatic.js. The "Automatic" toggle on numeric settings.
 *
 * Mirrors: web/assets/js/app/settings-automatic.js
 * src/Web/Views/partials/_automatic-number-field.php
 * src/Web/Views/partials/settings/file-naming/section-long-names.php
 *
 * The invariant under test throughout: the field's two inputs share one name and exactly
 * one of them is ever enabled, because a disabled input is not submitted. Everything else
 * here, the mode helpers, the bfcache re-assert, exists to keep that true.
 */

import { describe, it, expect, beforeEach } from 'vitest';
import {
    applyAutomaticFieldValue,
    automaticFieldEffectiveValue,
    automaticFieldOf,
    initAutomaticResolvedLabels,
    initAutomaticSettingFields,
    initResolvedChoiceRows,
} from 'app/settings-automatic';

/**
 * The partial's markup, in one mode or the other.
 *
 * @param {{name?: string, auto: boolean, number?: string}} opts
 */
function renderField(opts) {
    const name = opts.name ?? 'library_cache_size_mb';
    const number = opts.number ?? '197';
    const auto = opts.auto;

    const host = document.createElement('div');
    host.innerHTML = `
        <div class="auto-field" data-automatic-field>
            <label class="auto-field__mode">
                <input type="checkbox" data-automatic-toggle ${auto ? 'checked' : ''}>
                <span>Automatic</span>
            </label>
            <div class="auto-field__manual">
                <input type="hidden" name="${name}" value="auto"
                       data-automatic-sentinel ${auto ? '' : 'disabled'}>
                <input type="number" id="${name}-number" name="${name}"
                       data-automatic-number value="${number}" ${auto ? 'disabled' : ''}>
            </div>
            <div class="callout callout--sm" data-automatic-resolved ${auto ? '' : 'hidden'}>
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                <span>Currently <strong>${number} MB</strong> — 137,079 files.</span>
            </div>
        </div>`;
    return host.firstElementChild;
}

/** @param {Element} field */
function partsOf(field) {
    return {
        toggle: field.querySelector('[data-automatic-toggle]'),
        sentinel: field.querySelector('[data-automatic-sentinel]'),
        number: field.querySelector('[data-automatic-number]'),
        resolved: field.querySelector('[data-automatic-resolved]'),
    };
}

describe('automaticFieldOf()', () => {
    it('finds the container from either of the two inputs', () => {
        const field = renderField({ auto: true });
        const { sentinel, number } = partsOf(field);

        expect(automaticFieldOf(sentinel)).toBe(field);
        expect(automaticFieldOf(number)).toBe(field);
    });

    it('returns null for an ordinary field', () => {
        const input = document.createElement('input');
        input.name = 'backups.retention_count';
        document.body.appendChild(input);

        expect(automaticFieldOf(input)).toBeNull();

        input.remove();
    });
});

describe('automaticFieldEffectiveValue()', () => {
    it('is the sentinel while Automatic is on', () => {
        expect(automaticFieldEffectiveValue(renderField({ auto: true }))).toBe('auto');
    });

    it('is the number while Automatic is off', () => {
        expect(automaticFieldEffectiveValue(renderField({ auto: false, number: '128' }))).toBe('128');
    });

    it('reads the sentinel out of the markup rather than assuming the literal', () => {
        // PHP owns the sentinel string (SettingsRegistry::AUTO). If it ever changed, this
        // helper must follow it without a JS edit.
        const field = renderField({ auto: true });
        partsOf(field).sentinel.value = 'derive-it';

        expect(automaticFieldEffectiveValue(field)).toBe('derive-it');
    });
});

describe('applyAutomaticFieldValue()', () => {
    it('switches a pinned field to Automatic', () => {
        const field = renderField({ auto: false, number: '128' });

        applyAutomaticFieldValue(field, 'auto');

        const { toggle, sentinel, number, resolved } = partsOf(field);
        expect(toggle.checked).toBe(true);
        expect(sentinel.disabled).toBe(false);
        expect(number.disabled).toBe(true);
        expect(resolved.hidden).toBe(false);
    });

    it('never writes the sentinel into the number box', () => {
        // `input[type=number].value = "auto"` is sanitized to "" by the browser. Doing
        // that is what blanked the field on Reset while leaving Automatic switched off.
        const field = renderField({ auto: false, number: '128' });

        applyAutomaticFieldValue(field, 'auto');

        expect(partsOf(field).number.value).toBe('128');
    });

    it('pins the field to a number', () => {
        const field = renderField({ auto: true, number: '197' });

        applyAutomaticFieldValue(field, '256');

        const { toggle, sentinel, number, resolved } = partsOf(field);
        expect(toggle.checked).toBe(false);
        expect(number.value).toBe('256');
        expect(number.disabled).toBe(false);
        expect(sentinel.disabled).toBe(true);
        expect(resolved.hidden).toBe(true);
    });

    it('leaves exactly one input submittable in either mode', () => {
        const field = renderField({ auto: false });

        applyAutomaticFieldValue(field, 'auto');
        let { sentinel, number } = partsOf(field);
        expect([sentinel.disabled, number.disabled]).toEqual([false, true]);

        applyAutomaticFieldValue(field, '64');
        ({ sentinel, number } = partsOf(field));
        expect([sentinel.disabled, number.disabled]).toEqual([true, false]);
    });

    it('does nothing on markup missing a part', () => {
        const field = renderField({ auto: true });
        partsOf(field).number.remove();

        expect(() => applyAutomaticFieldValue(field, '64')).not.toThrow();
        expect(automaticFieldEffectiveValue(field)).toBe('');
    });
});

describe('initAutomaticResolvedLabels()', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    /**
     * The timezone picker's markup: the combobox's hidden input and the info callout
     * that names what Automatic resolved to.
     *
     * @param {{value?: string, sentinel?: string, hidden?: boolean}} opts
     */
    function renderResolvedLabel(opts) {
        const value = opts.value ?? 'auto';
        const sentinel = opts.sentinel ?? 'auto';
        const host = document.createElement('div');
        host.innerHTML = `
            <input type="hidden" name="general.timezone" value="${value}">
            <div class="callout callout--sm"
                 data-automatic-resolved-for="general.timezone"
                 data-automatic-value="${sentinel}"${opts.hidden ? ' hidden' : ''}>
                <span>this server: Europe/Berlin</span>
            </div>`;
        document.body.appendChild(host);

        return {
            input: host.querySelector('input'),
            callout: host.querySelector('[data-automatic-resolved-for]'),
        };
    }

    it('hides the callout as the user pins a zone and reveals it back on Automatic', () => {
        const { input, callout } = renderResolvedLabel({ value: 'auto' });

        initAutomaticResolvedLabels(document);
        expect(callout.hidden).toBe(false);

        input.value = 'Europe/London';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        expect(callout.hidden).toBe(true);

        input.value = 'auto';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        expect(callout.hidden).toBe(false);
    });

    it('re-asserts the server-rendered hidden state on load', () => {
        const { input, callout } = renderResolvedLabel({ value: 'Europe/London', hidden: true });

        initAutomaticResolvedLabels(document);

        expect(callout.hidden).toBe(true);
        expect(input.value).toBe('Europe/London');
    });

    it('reads the sentinel out of the markup rather than assuming the literal', () => {
        // PHP owns the sentinel string (SettingsRegistry::AUTO). If it ever changed,
        // this helper must follow it without a JS edit.
        const { input, callout } = renderResolvedLabel({ value: 'derive-it', sentinel: 'derive-it' });

        initAutomaticResolvedLabels(document);
        expect(callout.hidden).toBe(false);

        input.value = 'auto';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        expect(callout.hidden).toBe(true);
    });
});

describe('initResolvedChoiceRows()', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    /**
     * The Long Name Handling markup: the combobox's hidden input and the Windows Path Limit row.
     *
     * @param {{value?: string, resolvesTo?: string}} opts
     */
    function renderRow(opts) {
        const host = document.createElement('div');
        host.innerHTML = `
            <input type="hidden" name="library.long_names" value="${opts.value ?? 'auto'}">
            <div class="settings-row"
                 data-resolved-choice-for="library.long_names"
                 data-resolved-choice-shows="fit_windows_paths"
                 data-automatic-value="auto"
                 data-automatic-resolves-to="${opts.resolvesTo ?? 'fit_file_names'}">
                <input type="number" name="library.windows_path_limit" value="259">
            </div>`;
        document.body.appendChild(host);

        return {
            input: host.querySelector('input[type="hidden"]'),
            row: host.querySelector('[data-resolved-choice-for]'),
        };
    }

    /** @param {HTMLInputElement} input @param {string} value */
    function choose(input, value) {
        input.value = value;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    it('shows the row under Automatic only where Automatic resolves to the value', () => {
        const windows = renderRow({ resolvesTo: 'fit_windows_paths' });
        initResolvedChoiceRows(document);
        expect(windows.row.hidden).toBe(false);

        document.body.innerHTML = '';
        const linux = renderRow({ resolvesTo: 'fit_file_names' });
        initResolvedChoiceRows(document);
        expect(linux.row.hidden).toBe(true);
    });

    it('follows the choice as the user changes it', () => {
        const { input, row } = renderRow({ value: 'auto', resolvesTo: 'fit_file_names' });
        initResolvedChoiceRows(document);

        choose(input, 'fit_windows_paths');
        expect(row.hidden).toBe(false);

        choose(input, 'refuse');
        expect(row.hidden).toBe(true);

        choose(input, 'auto');
        expect(row.hidden).toBe(true);
    });

    it('keeps the hidden row in the form, so its value still posts', () => {
        const { row } = renderRow({ value: 'refuse' });
        initResolvedChoiceRows(document);

        expect(row.hidden).toBe(true);
        expect(document.querySelector('[name="library.windows_path_limit"]')).not.toBeNull();
    });
});

describe('initAutomaticSettingFields()', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('keeps the two inputs in step as the checkbox changes', () => {
        const field = renderField({ auto: true });
        document.body.appendChild(field);

        initAutomaticSettingFields(document);

        const { toggle, sentinel, number, resolved } = partsOf(field);
        toggle.checked = false;
        toggle.dispatchEvent(new Event('change', { bubbles: true }));

        expect(sentinel.disabled).toBe(true);
        expect(number.disabled).toBe(false);
        expect(resolved.hidden).toBe(true);

        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', { bubbles: true }));

        expect(sentinel.disabled).toBe(false);
        expect(number.disabled).toBe(true);
        expect(resolved.hidden).toBe(false);
    });

    it('re-asserts the rendered state when a restored checkbox disagrees with it', () => {
        // The back/forward case: the browser hands back `checked` from before the
        // navigation while the `disabled` attributes are whatever the server wrote.
        const field = renderField({ auto: true });
        document.body.appendChild(field);
        partsOf(field).toggle.checked = false;

        initAutomaticSettingFields(document);

        const { sentinel, number } = partsOf(field);
        expect(sentinel.disabled).toBe(true);
        expect(number.disabled).toBe(false);
    });

    it('binds each toggle once', () => {
        const field = renderField({ auto: true });
        document.body.appendChild(field);

        initAutomaticSettingFields(document);
        initAutomaticSettingFields(document);

        const { toggle } = partsOf(field);
        expect(toggle.dataset.automaticBound).toBe('1');

        // A double binding would still leave a consistent state, so the observable
        // proof is the marker plus a single clean transition.
        toggle.checked = false;
        toggle.dispatchEvent(new Event('change', { bubbles: true }));
        expect(automaticFieldEffectiveValue(field)).toBe('197');
    });
});
