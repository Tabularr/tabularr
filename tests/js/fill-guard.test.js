/**
 * A field that takes a new secret stays read-only, so a browser's password manager fills nothing
 * into it, until a person focuses it.
 *
 * Mirrors: web/assets/js/app/fill-guard.js
 */

import {describe, expect, it} from 'vitest';
import {guardField, installFillGuard} from 'app/fill-guard';

describe('the fill guard', () => {
    it('makes a guarded field writable as it takes the focus, also one drawn later, and leaves others alone', () => {
        installFillGuard();
        installFillGuard();
        document.body.innerHTML = '<input id="key" type="password" readonly data-fill-guard><input id="plain" readonly>';
        const key = /** @type {HTMLInputElement} */ (document.getElementById('key'));
        const plain = /** @type {HTMLInputElement} */ (document.getElementById('plain'));

        key.focus();
        plain.focus();

        expect([key.readOnly, plain.readOnly]).toEqual([false, true]);
    });

    it('empties a field and makes it read-only again', () => {
        document.body.innerHTML = '<input id="key" type="password" data-fill-guard value="filled">';
        const key = /** @type {HTMLInputElement} */ (document.getElementById('key'));

        guardField(key);
        guardField(null);

        expect([key.value, key.readOnly]).toEqual(['', true]);
    });
});
