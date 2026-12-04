/**
 * Regression coverage for diff-based Media Table remembered-state saves.
 *
 * Mirrors: web/assets/js/app/bootstrap.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const descriptors = [
    {
        key: 'detail_visible',
        domId: 'media-panel-shell',
        queryParam: 'detail_shell_visible',
        settingKey: 'media_table.detail_shell_visible',
        scope: 'persistent',
        gate: 'ui.default_header_visibility',
        multiValue: false,
        inShareableUrl: false,
        default: '1',
    },
    {
        key: 'filter_preset',
        domId: 'filter-preset-id',
        queryParam: 'filter_preset_id',
        settingKey: 'media_table.last_filter_preset_id',
        scope: 'persistent',
        gate: 'ui.default_filter_preset',
        multiValue: false,
        inShareableUrl: false,
        default: '__none__',
    },
];

describe('remembered-state save snapshots', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf">
            <section id="media-panel-shell"></section>
            <button id="detail-shell-toggle-btn"><i></i></button>
            <input id="filter-preset-id" value="__none__">
        `;
        window.mediaUiBootstrap.controlRegistry = descriptors;
        window.mediaUiBootstrap.controlGates = {
            'ui.default_header_visibility': 'last_used',
            'ui.default_filter_preset': 'last_used',
        };
        window.appState.csrfToken = 'test-csrf';
        globalThis.fetch = vi.fn().mockResolvedValue({});
        vi.resetModules();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.mediaUiBootstrap.controlRegistry = [];
        window.mediaUiBootstrap.controlGates = {};
        vi.restoreAllMocks();
        vi.resetModules();
    });

    it('skips unchanged saves and posts only a subsequently changed control', async () => {
        const {parseBootstrap, saveRememberedState} = await import('app/bootstrap');
        parseBootstrap();

        saveRememberedState();
        saveRememberedState();
        expect(fetch).not.toHaveBeenCalled();

        document.getElementById('filter-preset-id').value = 'preset-7';
        saveRememberedState();

        expect(fetch).toHaveBeenCalledTimes(1);
        const body = new URLSearchParams(fetch.mock.calls[0][1].body);
        expect(Object.fromEntries(body.entries())).toEqual({
            filter_preset_id: 'preset-7',
            _csrf: 'test-csrf',
        });

        saveRememberedState();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('updates the detail snapshot after its dedicated save', async () => {
        const {parseBootstrap, saveRememberedState, toggleDetailShell} = await import('app/bootstrap');
        parseBootstrap();

        toggleDetailShell();

        expect(fetch).toHaveBeenCalledTimes(1);
        const body = new URLSearchParams(fetch.mock.calls[0][1].body);
        expect(Object.fromEntries(body.entries())).toEqual({
            _csrf: 'test-csrf',
            detail_shell_visible: '0',
        });

        saveRememberedState();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('reports the panel state as expanded rather than pressed', async () => {
        const {toggleDetailShell} = await import('app/bootstrap');
        const btn = document.getElementById('detail-shell-toggle-btn');

        toggleDetailShell();
        expect(btn.getAttribute('aria-expanded')).toBe('false');

        toggleDetailShell();
        expect(btn.getAttribute('aria-expanded')).toBe('true');
        expect(btn.hasAttribute('aria-pressed')).toBe(false);
    });
});

describe('the media panel folded until a library holds a file', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf">
            <section id="media-panel-shell" data-awaits-files="1" hidden></section>
            <button id="detail-shell-toggle-btn" aria-expanded="false"><i></i></button>
            <input id="filter-preset-id" value="__none__">
        `;
        window.mediaUiBootstrap.controlRegistry = descriptors;
        window.mediaUiBootstrap.controlGates = {
            'ui.default_header_visibility': 'last_used',
            'ui.default_filter_preset': 'last_used',
        };
        window.appState.csrfToken = 'test-csrf';
        globalThis.fetch = vi.fn().mockResolvedValue({});
        vi.resetModules();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.mediaUiBootstrap.controlRegistry = [];
        window.mediaUiBootstrap.controlGates = {};
        vi.restoreAllMocks();
        vi.resetModules();
    });

    it('opens once, sets the toggle to match and saves nothing', async () => {
        const {openMediaPanelAwaitingFiles} = await import('app/bootstrap');
        const shell = document.getElementById('media-panel-shell');
        const btn = document.getElementById('detail-shell-toggle-btn');

        expect(openMediaPanelAwaitingFiles()).toBe(true);
        expect(shell.hasAttribute('hidden')).toBe(false);
        expect(shell.dataset.awaitsFiles).toBeUndefined();
        expect(btn.getAttribute('aria-expanded')).toBe('true');
        expect(btn.dataset.tooltip).toBe('Hide media panel');
        expect(fetch).not.toHaveBeenCalled();

        shell.setAttribute('hidden', '');
        expect(openMediaPanelAwaitingFiles()).toBe(false);
        expect(shell.hasAttribute('hidden')).toBe(true);
    });

    it('leaves a panel the user folded alone', async () => {
        const {openMediaPanelAwaitingFiles} = await import('app/bootstrap');
        document.getElementById('media-panel-shell').removeAttribute('data-awaits-files');

        expect(openMediaPanelAwaitingFiles()).toBe(false);
        expect(document.getElementById('media-panel-shell').hasAttribute('hidden')).toBe(true);
    });

    it('saves the folded panel as visible, the preference it stands for', async () => {
        // No parseBootstrap() first, so nothing is snapshotted and every control is posted.
        const {saveRememberedState} = await import('app/bootstrap');

        saveRememberedState();

        const body = new URLSearchParams(fetch.mock.calls[0][1].body);
        expect(body.get('detail_shell_visible')).toBe('1');
    });

    it('a toggle while it waits is the user choice, and ends the wait', async () => {
        const {openMediaPanelAwaitingFiles, toggleDetailShell} = await import('app/bootstrap');

        toggleDetailShell();

        const shell = document.getElementById('media-panel-shell');
        expect(shell.hasAttribute('hidden')).toBe(false);
        expect(shell.dataset.awaitsFiles).toBeUndefined();
        const body = new URLSearchParams(fetch.mock.calls[0][1].body);
        expect(body.get('detail_shell_visible')).toBe('1');

        toggleDetailShell();
        expect(openMediaPanelAwaitingFiles()).toBe(false);
        expect(shell.hasAttribute('hidden')).toBe(true);
    });
});
