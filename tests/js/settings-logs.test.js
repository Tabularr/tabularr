/**
 * Tests for settings-logs.js. The Settings → Logs live tail.
 *
 * Mirrors: web/assets/js/app/settings-logs.js
 *
 * The line parsing is tests/js/log-lines.test.js and the pane is tests/js/log-pane.test.js.
 * These pin what the page adds: when it tails, the follow toggle and the level list.
 */

import { afterEach, describe, expect, it, vi } from 'vitest';
import { initLogsPage } from 'app/settings-logs';
import { LEVELS } from 'app/log-lines';
import {getCombobox, initComboboxAuto} from 'app/combobox';

describe('log viewer modal', () => {
    afterEach(() => {
        getCombobox('logs-file-combo')?.destroy();
        getCombobox('logs-level-combo')?.destroy();
        vi.clearAllTimers();
        vi.useRealTimers();
        vi.restoreAllMocks();
        document.body.replaceChildren();
        delete globalThis.fetch;
    });

    /**
     * @param {{levelDisabled?: boolean}} [opts]
     */
    function renderViewerMarkup(opts = {}) {
        const debugOption = opts.levelDisabled
            ? '{"value":"DEBUG","label":"Debug","disabled":true}'
            : '{"value":"DEBUG","label":"Debug","disabled":false}';
        document.body.innerHTML = `
            <button id="logs-open-viewer" type="button">Open</button>
            <div id="logs-viewer-modal" hidden>
                <button id="logs-close-viewer" type="button">Close</button>
                <div id="logs-file-combo" data-combo='{"options":[{"value":"app.log","label":"app.log"}],"value":"app.log"}'></div>
                <div id="logs-level-combo" data-combo='{"options":[${debugOption},{"value":"INFO","label":"Info","disabled":false}],"value":"INFO"}'></div>
                <input id="logs-text-filter">
                <button id="logs-follow-toggle"></button>
                <a id="logs-download-current"></a>
                <div id="logs-viewer" data-default-file="app.log" data-tail-url="/ui/logs/tail" data-download-url="/ui/logs/download" data-state-url="/ui/logs/state"></div>
                <button id="logs-jump-bottom"></button>
            </div>
            <tbody id="logs-file-table-body"><tr><td><button data-logs-view="app.log">View</button></td></tr></tbody>
        `;
    }

    /**
     * A fetch stub that answers the toolbar-state endpoint and the tail endpoint
     * separately. They are the two calls the viewer makes and they carry different shapes.
     *
     * @param {{files?: Array<{value: string, label: string}>, levels?: Array<{value: string, label: string, disabled: boolean, title: string}>}} [state]
     */
    function stubFetch(state = {}) {
        globalThis.fetch = vi.fn((url) => {
            if (String(url).startsWith('/ui/logs/state')) {
                return Promise.resolve({
                    ok: true,
                    status: 200,
                    json: () => Promise.resolve({
                        data: {
                            files: state.files ?? [{value: 'app.log', label: 'app.log'}],
                            levels: state.levels ?? LEVELS.map((v) => ({value: v, label: v, disabled: false, title: ''})),
                            defaultFile: 'app.log',
                            defaultLevel: 'DEBUG',
                            minLevel: 'debug',
                        },
                    }),
                });
            }

            return Promise.resolve({
                ok: true,
                status: 200,
                json: () => Promise.resolve({data: {chunk: '', nextOffset: 0, truncated: false}}),
            });
        });
    }

    it('uses comboboxes and waits to tail until the viewer is opened', () => {
        vi.useFakeTimers();
        renderViewerMarkup();
        stubFetch();

        initComboboxAuto();
        initLogsPage();

        expect(document.querySelectorAll('.combobox')).toHaveLength(2);
        expect(globalThis.fetch).not.toHaveBeenCalled();

        document.getElementById('logs-open-viewer').click();

        expect(document.getElementById('logs-viewer-modal').hidden).toBe(false);
        const requested = globalThis.fetch.mock.calls.map((call) => String(call[0]));
        expect(requested.some((url) => url.startsWith('/ui/logs/tail'))).toBe(true);
        // Opening is also when the toolbar catches up on anything that changed while the
        // page sat there. A new log file, or a different minimum_log_level.
        expect(requested).toContain('/ui/logs/state');
    });

    it('labels the next update action and jumps to the newest line when updates resume', () => {
        vi.useFakeTimers();
        renderViewerMarkup();
        stubFetch();
        const viewer = document.getElementById('logs-viewer');
        Object.defineProperty(viewer, 'scrollHeight', {value: 1200, configurable: true});
        Object.defineProperty(viewer, 'clientHeight', {value: 300, configurable: true});

        initComboboxAuto();
        initLogsPage();
        document.getElementById('logs-open-viewer').click();
        const follow = document.getElementById('logs-follow-toggle');
        expect(follow.textContent.trim()).toBe('Pause Updates');
        follow.click();
        expect(follow.textContent.trim()).toBe('Resume Updates');
        viewer.scrollTop = 120;
        viewer.dispatchEvent(new Event('scroll'));

        follow.click();
        expect(follow.textContent.trim()).toBe('Pause Updates');

        expect(viewer.scrollTop).toBe(1200);
        expect(document.getElementById('logs-jump-bottom').hidden).toBe(true);
    });

    it('draws tailed lines in the log pane under the chosen level', async () => {
        vi.useFakeTimers();
        renderViewerMarkup();
        stubFetch();
        globalThis.fetch.mockImplementation((url) => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve(String(url).startsWith('/ui/logs/state')
                ? {data: {files: [], levels: [], defaultFile: 'app.log', defaultLevel: 'INFO'}}
                : {data: {chunk: '[DEBUG] detail\n[WARNING] careful\n', nextOffset: 32, truncated: false}}),
        }));

        initComboboxAuto();
        initLogsPage();
        document.getElementById('logs-open-viewer').click();
        for (let i = 0; i < 8; i++) {
            await Promise.resolve();
        }

        const lines = [...document.querySelectorAll('#logs-viewer .log-pane-line')];
        expect(lines.map((line) => line.className)).toEqual([
            'log-pane-line log-pane-line--debug', 'log-pane-line log-pane-line--warning',
        ]);
        expect(lines.map((line) => line.hidden)).toEqual([true, false]);
    });

});
