/**
 * Tests for widgets.js. The collapsed memory chip after it replaces itself.
 *
 * partials/mem-summary.php fetches the reading once the page has painted and lands with
 * hx-swap="outerHTML", so the #mem-summary node the module saw at start-up is gone. A
 * Mercure update written to that captured node updates an element no longer in the
 * document, and the figure stops moving for the life of the page.
 *
 * widgets.js is IIFE-driven: the DOM must exist BEFORE the single dynamic import, and all
 * tests share that module instance.
 *
 * Mirrors: web/assets/js/app/widgets.js
 */

import { describe, it, expect, vi, beforeAll, beforeEach } from 'vitest';

let widget;
let panel;

/** Replace the chip the way an outerHTML swap does, keeping the id and nothing else. */
function swapSummary() {
    const replacement = document.createElement('span');
    replacement.className = 'mem-widget-summary';
    replacement.id = 'mem-summary';
    replacement.textContent = '300.00 MB';
    document.getElementById('mem-summary').replaceWith(replacement);

    return replacement;
}

function pushSummary(currentMb) {
    window.dispatchEvent(new CustomEvent('mem-summary-event', { detail: { current_mb: currentMb } }));
}

beforeAll(async () => {
    document.body.innerHTML = `
        <div id="media-table-wrapper"><div id="task-chips-area"></div></div>
        <div class="mem-widget" id="mem-widget">
            <i class="fa-solid fa-microchip mem-widget-icon"></i>
            <span class="mem-widget-summary" id="mem-summary">—</span>
            <button class="mem-widget-toggle" id="mem-toggle"></button>
            <div class="mem-widget-panel" id="mem-panel" hidden></div>
        </div>`;
    globalThis.fetch = vi.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, cards: [] }),
    }));
    window.htmx = { trigger: vi.fn(), ajax: vi.fn() };
    widget = document.getElementById('mem-widget');
    panel = document.getElementById('mem-panel');
    await import('app/widgets');
});

beforeEach(() => {
    if (!panel.hidden) {
        document.getElementById('mem-toggle').click();
    }
    expect(panel.hidden).toBe(true);
});

describe('the collapsed memory chip after the deferred reading lands', () => {
    it('writes a pushed figure into the replacement node', () => {
        const replacement = swapSummary();

        pushSummary('412.00 MB');

        expect(replacement.textContent).toBe('412.00 MB');
        expect(document.getElementById('mem-summary').textContent).toBe('412.00 MB');
    });

    it('ignores a push carrying no figure', () => {
        const replacement = swapSummary();

        pushSummary('');

        expect(replacement.textContent).toBe('300.00 MB');
    });

    it('still opens the panel when the replacement chip is clicked', () => {
        const replacement = swapSummary();

        replacement.click();

        expect(panel.hidden).toBe(false);
        expect(widget.contains(replacement)).toBe(true);
    });
});
