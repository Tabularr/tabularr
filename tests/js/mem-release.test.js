/**
 * Tests for widgets.js. The memory widget's cache-release feedback.
 *
 * The release button lives INSIDE #mem-panel, whose content is replaced
 * (innerHTML swap) by a 5-second poll while the panel is open. The module must
 * therefore hold the last release result itself and re-inject it after every
 * swap. A result written only into the DOM dies within one poll tick. It must
 * also survive a failed request (the response is an error page, not JSON).
 *
 * widgets.js is IIFE-driven: the DOM must exist BEFORE the single dynamic
 * import, and all tests share that module instance.
 *
 * Mirrors: web/assets/js/app/widgets.js
 */

import { describe, it, expect, vi, beforeAll, beforeEach } from 'vitest';

const RELEASE_PATH = '/ui/system/memory/release';

const AUTO_RELEASE_SAVE = '/settings/general/save';

/** The panel body as the server renders it (worker mode), reduced to what matters. */
const PANEL_HTML = `
    <div class="mem-release">
        <div class="mem-release-actions">
            <button type="button" id="release-btn" hx-post="${RELEASE_PATH}" hx-swap="none">
                Release cached memory
            </button>
            <form class="mem-auto-release" hx-post="${AUTO_RELEASE_SAVE}" hx-swap="none" hx-trigger="change">
                <label class="switch">
                    <input type="hidden" name="memory.auto_release_enabled" value="1">
                    <input type="checkbox" id="auto-release-toggle" checked>
                    <span class="switch-track"><span class="switch-thumb"></span></span>
                    <span class="mem-auto-release-label">Auto-release</span>
                </label>
            </form>
        </div>
        <span class="mem-release-result" role="status" aria-live="polite"></span>
    </div>`;

let panel;
let toggle;

function emitAfterRequest(detail) {
    panel.dispatchEvent(new CustomEvent('htmx:afterRequest', { detail, bubbles: true }));
}

function releaseSpan() {
    return panel.querySelector('.mem-release-result');
}

beforeAll(async () => {
    document.body.innerHTML = `
        <div id="media-table-wrapper"><div id="task-chips-area"></div></div>
        <div class="mem-widget" id="mem-widget">
            <span id="mem-summary"></span>
            <button id="mem-toggle"></button>
            <div class="mem-widget-panel" id="mem-panel" hidden></div>
        </div>`;
    globalThis.fetch = vi.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, cards: [] }),
    }));
    window.htmx = { trigger: vi.fn(), ajax: vi.fn() };
    panel = document.getElementById('mem-panel');
    toggle = document.getElementById('mem-toggle');
    await import('app/widgets');
});

beforeEach(() => {
    // Open the panel fresh. Closing it clears the held result by design.
    if (panel.hidden === false) {
        toggle.click();
    }
    panel.innerHTML = PANEL_HTML;
    toggle.click();
    expect(panel.hidden).toBe(false);
    window.htmx.trigger.mockClear();
});

describe('release result handling', () => {
    it('writes the freed amount and the note, and refreshes the panel at once', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: JSON.stringify({ freed: '512 MB', note: 'The OS has it back.' }) },
        });

        expect(releaseSpan().textContent).toBe('The web server gave back 512 MB. The OS has it back.');
        expect(window.htmx.trigger).toHaveBeenCalledWith(panel, 'refresh');
    });

    it('shows the note alone for a release no reading could measure', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: JSON.stringify({ measured: false, freed: '0 B', note: 'Released. No reading.' }) },
        });

        expect(releaseSpan().textContent).toBe('Released. No reading.');
    });

    it('survives the panel poll replacing the panel content', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: JSON.stringify({ freed: '512 MB', note: 'The OS has it back.' }) },
        });

        // The poll swaps innerHTML: a fresh render arrives with an EMPTY span.
        panel.innerHTML = PANEL_HTML;
        expect(releaseSpan().textContent).toBe('');
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', { bubbles: true }));

        expect(releaseSpan().textContent).toBe('The web server gave back 512 MB. The OS has it back.');
    });

    it('reports a failed request instead of throwing JSON.parse at an error page', () => {
        emitAfterRequest({
            successful: false,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: '<html>500</html>' },
        });

        expect(releaseSpan().textContent).toContain('failed');
    });

    it('reports an unreadable 200 body rather than staying silent', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: 'not json' },
        });

        expect(releaseSpan().textContent).toContain('could not be read');
    });

    it('ignores the panel refresh GET and every other request', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: '/partials/mem-widget-panel' },
            xhr: { responseText: '{}' },
        });

        expect(releaseSpan().textContent).toBe('');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('does not treat the auto-release save as a cache-release result', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: AUTO_RELEASE_SAVE },
            xhr: { responseText: '<span>Settings saved.</span>' },
            elt: panel.querySelector('.mem-auto-release'),
        });

        expect(releaseSpan().textContent).toBe('');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('keeps a Settings → General checkbox in step after the widget toggle saves', () => {
        const settingsRow = document.createElement('div');
        settingsRow.innerHTML = `
            <label class="switch">
                <input type="hidden" name="memory.auto_release_enabled" value="1">
                <input type="checkbox" id="settings-auto-release" checked>
            </label>`;
        document.body.appendChild(settingsRow);

        const form = panel.querySelector('.mem-auto-release');
        const hidden = form.querySelector('input[name="memory.auto_release_enabled"]');
        const box = form.querySelector('#auto-release-toggle');
        hidden.value = '0';
        box.checked = false;

        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: AUTO_RELEASE_SAVE },
            xhr: { responseText: '<span>Settings saved.</span>' },
            elt: form,
        });

        expect(document.getElementById('settings-auto-release').checked).toBe(false);
        expect(settingsRow.querySelector('input[name="memory.auto_release_enabled"]').value).toBe('0');
        settingsRow.remove();
    });

    it('clears the held result when the panel closes', () => {
        emitAfterRequest({
            successful: true,
            pathInfo: { requestPath: RELEASE_PATH },
            xhr: { responseText: JSON.stringify({ freed: '512 MB', note: 'n' }) },
        });

        toggle.click(); // close. The reading described a moment
        panel.innerHTML = PANEL_HTML;
        toggle.click(); // reopen
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', { bubbles: true }));

        expect(releaseSpan().textContent).toBe('');
    });
});

describe('clicks inside the panel', () => {
    // Regression: the widget's click handler toggled on ANY click inside
    // #mem-widget, and the panel is inside the widget. So pressing the release
    // button closed the panel mid-interaction.
    it('do not close the panel, while clicks on the widget chrome still toggle it', () => {
        document.getElementById('release-btn').click();
        expect(panel.hidden).toBe(false);

        document.getElementById('auto-release-toggle').click();
        expect(panel.hidden).toBe(false);

        document.getElementById('mem-summary').click();
        expect(panel.hidden).toBe(true);
    });
});

describe('clicks that are outside the widget without being a dismissal', () => {
    it('keeps the panel open when the release button\'s own confirm dialog is answered', () => {
        // The dialog is appended to <body>, so "not inside the widget" is true of the
        // OK button, and closing on it dropped the panel at the exact moment the
        // release result arrived, which is what the user clicked for.
        const backdrop = document.createElement('div');
        backdrop.className = 'modal-backdrop';
        const ok = document.createElement('button');
        backdrop.appendChild(ok);
        document.body.appendChild(backdrop);

        ok.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        ok.click();

        expect(panel.hidden).toBe(false);
        backdrop.remove();
    });

    it('still closes on a genuine click elsewhere on the page', () => {
        const elsewhere = document.createElement('div');
        document.body.appendChild(elsewhere);

        elsewhere.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        elsewhere.click();

        expect(panel.hidden).toBe(true);
        elsewhere.remove();
    });
});
