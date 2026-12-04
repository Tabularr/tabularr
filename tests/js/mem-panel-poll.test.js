/**
 * Tests for widgets.js. The memory panel refreshes only while it is open and the tab is
 * visible.
 *
 * widgets.js is IIFE-driven: the DOM must exist before the single dynamic import, and all
 * tests share that module instance.
 *
 * Mirrors: web/assets/js/app/widgets.js
 */

import { describe, it, expect, vi, beforeAll, beforeEach, afterEach } from 'vitest';

let panel;
let toggle;
let hidden = false;

function refreshCount() {
    return window.htmx.trigger.mock.calls.filter(([el, name]) => el === panel && name === 'refresh').length;
}

function setHidden(value) {
    hidden = value;
    document.dispatchEvent(new Event('visibilitychange'));
}

beforeAll(async () => {
    document.body.innerHTML = `
        <div id="media-table-wrapper"><div id="task-chips-area"></div></div>
        <div class="mem-widget" id="mem-widget">
            <span id="mem-summary"></span>
            <button id="mem-toggle"></button>
            <div class="mem-widget-panel" id="mem-panel" hidden></div>
        </div>`;
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
    globalThis.fetch = vi.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, cards: [] }),
    }));
    window.htmx = { trigger: vi.fn(), ajax: vi.fn() };
    vi.useFakeTimers();
    await import('app/widgets');
    panel = document.getElementById('mem-panel');
    toggle = document.getElementById('mem-toggle');
});

beforeEach(() => {
    hidden = false;
    window.htmx.trigger.mockClear();
});

afterEach(() => {
    if (!panel.hidden) {
        toggle.click();
    }
});

describe('memory panel refresh', () => {
    it('issues no request while the panel is closed', () => {
        vi.advanceTimersByTime(60_000);

        expect(refreshCount()).toBe(0);
    });

    it('refreshes on open and every five seconds while open', () => {
        toggle.click();
        expect(refreshCount()).toBe(1);

        vi.advanceTimersByTime(10_000);

        expect(refreshCount()).toBe(3);
    });

    it('stops when the tab is hidden and resumes when it is shown again', () => {
        toggle.click();
        setHidden(true);
        window.htmx.trigger.mockClear();

        vi.advanceTimersByTime(30_000);
        expect(refreshCount()).toBe(0);

        setHidden(false);
        expect(refreshCount()).toBe(1);
        vi.advanceTimersByTime(5_000);
        expect(refreshCount()).toBe(2);
    });

    it('does not start when the tab becomes visible with the panel closed', () => {
        setHidden(true);
        setHidden(false);
        vi.advanceTimersByTime(10_000);

        expect(refreshCount()).toBe(0);
    });

    it('stops when the panel closes', () => {
        toggle.click();
        toggle.click();
        window.htmx.trigger.mockClear();

        vi.advanceTimersByTime(30_000);

        expect(refreshCount()).toBe(0);
    });
});
