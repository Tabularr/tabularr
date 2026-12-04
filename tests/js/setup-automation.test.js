/**
 * Setup's Automation step: a trigger card and the check wait for an address the app can call,
 * one address per app is a switch away, each card's URL follows its address, and Library Scan's
 * time is off with the scan.
 *
 * Mirrors: web/assets/js/app/setup-automation.js
 */

import {afterEach, describe, expect, it} from 'vitest';

import {installActionDelegation} from 'app/actions';
import {initSetupAutomation, isAppAddress} from 'app/setup-automation';

installActionDelegation();

/** @param {{address?: string, split?: boolean}} options */
function render({address = '', split = false} = {}) {
    document.body.innerHTML = `
        <form data-setup-form data-setup-automation>
            <input type="radio" id="scan-keep" name="library_scan" value="keep" data-setup-untimed>
            <input type="radio" id="scan-daily" name="library_scan" value="daily" checked>
            <input type="radio" id="scan-off" name="library_scan" value="off" data-setup-untimed>
            <input type="time" name="library_scan_time" value="02:00" data-setup-scan-time>
            <div class="setup-address" data-setup-address>
                <input type="hidden" name="split_addresses" value="${split ? '1' : '0'}" data-setup-split>
                <button type="button" id="split" data-action="setup.split-address" data-split-label="Use a Different Address for Each App" data-join-label="Use One Address for All">Use a Different Address for Each App</button>
                <input id="shared" name="app_address" value="${address}" data-setup-app-address>
                <button type="button" id="check" data-setup-check>Check</button>
                <input id="radarr-address" name="app_address_for[radarr]" value="" data-setup-app-address-for="radarr">
            </div>
            <input type="checkbox" id="sonarr" name="trigger[]" value="sonarr" checked data-setup-trigger>
            <input type="checkbox" id="radarr" name="trigger[]" value="radarr" checked data-setup-trigger>
            <code id="sonarr-base" data-setup-url-base="sonarr"></code>
            <code id="radarr-base" data-setup-url-base="radarr"></code>
        </form>`;
    initSetupAutomation();
}

/** @param {string} id @param {string} value */
function type(id, value) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById(id));
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
}

const element = (id) => /** @type {HTMLInputElement} */ (document.getElementById(id));

describe('the Automation step', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('takes only an http or https address with a host', () => {
        expect(isAppAddress('http://192.168.1.10:7676')).toBe(true);
        expect(isAppAddress('https://tabularr.example')).toBe(true);
        expect(isAppAddress('')).toBe(false);
        expect(isAppAddress('192.168.1.10:7676')).toBe(false);
        expect(isAppAddress('ftp://host')).toBe(false);
    });

    it('keeps the trigger cards and the check disabled while Tabularr Address is blank', () => {
        render();

        expect(element('sonarr').disabled).toBe(true);
        expect(element('check').disabled).toBe(true);
        expect(element('sonarr-base').textContent).toBe('http://…');

        type('shared', 'http://192.168.1.10:7676/');

        expect(element('sonarr').disabled).toBe(false);
        expect(element('check').disabled).toBe(false);
        expect(element('sonarr-base').textContent).toBe('http://192.168.1.10:7676');
    });

    it('gives each app its own address, filled from Tabularr Address, and joins them again', () => {
        render({address: 'http://192.168.1.10:7676'});

        element('split').click();

        expect(element('split').textContent).toBe('Use One Address for All');
        expect(document.querySelector('[data-setup-split]').value).toBe('1');
        expect(document.querySelector('[data-setup-address]').classList.contains('is-split')).toBe(true);
        expect(element('radarr-address').value).toBe('http://192.168.1.10:7676');

        type('radarr-address', 'http://172.17.0.1:7676');

        expect(element('radarr-base').textContent).toBe('http://172.17.0.1:7676');
        expect(element('sonarr-base').textContent).toBe('http://192.168.1.10:7676');

        element('split').click();

        expect(document.querySelector('[data-setup-split]').value).toBe('0');
        expect(element('radarr-base').textContent).toBe('http://192.168.1.10:7676');
    });

    it('turns Library Scan time off with the scan', () => {
        render({address: 'http://192.168.1.10:7676'});

        const off = element('scan-off');
        off.checked = true;
        off.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.querySelector('[data-setup-scan-time]').disabled).toBe(true);
    });

    it('gives the time back to the choice that takes one', () => {
        render({address: 'http://192.168.1.10:7676'});
        const time = document.querySelector('[data-setup-scan-time]');

        element('scan-keep').checked = true;
        element('scan-keep').dispatchEvent(new Event('change', {bubbles: true}));
        expect(time.disabled).toBe(true);

        element('scan-daily').checked = true;
        element('scan-daily').dispatchEvent(new Event('change', {bubbles: true}));
        expect(time.disabled).toBe(false);
    });

    it('leaves the card of an app that did not answer disabled', () => {
        render({address: 'http://192.168.1.10:7676'});
        element('radarr').removeAttribute('data-setup-trigger');
        element('radarr').disabled = true;

        type('shared', 'http://192.168.1.11:7676');

        expect(element('radarr').disabled).toBe(true);
        expect(element('sonarr').disabled).toBe(false);
    });
});
