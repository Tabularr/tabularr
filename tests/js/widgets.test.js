/**
 * Tests for widgets.js. The task-chip popup lifecycle and the memory widget's open state.
 *
 * widgets.js is IIFE-driven: everything runs at import time, so the DOM and
 * fetch mock must exist BEFORE the (single, dynamic) import, and all tests
 * share that one module instance.
 *
 * Mirrors: web/assets/js/app/widgets.js
 */

import { describe, it, expect, vi, beforeAll, beforeEach, afterAll } from 'vitest';

const CARD = { id: 7, title: 'Fix Subtitle Files', scope: 'user', percent: 25, status: 'running' };

beforeAll(async () => {
    document.body.innerHTML = '<div id="media-table-wrapper"><div id="task-chips-area"></div></div>'
        + '<div id="mem-widget" class="mem-widget"><span id="mem-summary"></span>'
        + '<button class="mem-widget-toggle" id="mem-toggle"></button><div class="mem-widget-panel" id="mem-panel" hidden></div></div>';
    globalThis.fetch = vi.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ ok: true, cards: [CARD] }),
    }));
    window.htmx = { trigger: vi.fn(), ajax: vi.fn() };
    await import('app/widgets');
    // Let seedChips' fetch->render chain settle.
    await new Promise((resolve) => setTimeout(resolve, 0));
    await new Promise((resolve) => setTimeout(resolve, 0));
});

// The module looks for the chips again up to a second after it draws them. A busy machine ended the
// page before that, and the late look then failed the run although every test had passed.
afterAll(async () => {
    document.body.innerHTML = '';
    await new Promise((resolve) => setTimeout(resolve, 1100));
});

describe('memory widget', () => {
    it('marks the widget while its panel is open', () => {
        const widget = document.getElementById('mem-widget');
        const toggle = document.getElementById('mem-toggle');
        toggle.click();
        expect(widget.classList.contains('is-open')).toBe(true);
        expect(toggle.classList.contains('is-open')).toBe(true);
        toggle.click();
        expect(widget.classList.contains('is-open')).toBe(false);
    });

    it('widens the panel while the reading it swapped in holds the components list', () => {
        const panel = document.getElementById('mem-panel');
        panel.innerHTML = '<div class="mem-components"></div>';
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(panel.classList.contains('has-components')).toBe(true);
        panel.innerHTML = '<p class="mem-total"></p>';
        panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(panel.classList.contains('has-components')).toBe(false);
    });
});

describe('task chip popup', () => {
    it('renders a chip for the seeded active card', () => {
        const chip = document.querySelector('.task-chip');
        expect(chip).not.toBeNull();
        expect(chip.textContent).toContain('Fix Subtitle Files');
    });

    it('opens a popup on chip click and closes it on re-click', async () => {
        const chip = document.querySelector('.task-chip');
        chip.click();
        expect(document.querySelector('.task-chip-popup')).not.toBeNull();
        await new Promise((resolve) => setTimeout(resolve, 0)); // arm outside-click listeners

        chip.click();
        expect(document.querySelector('.task-chip-popup')).toBeNull();
    });

    // Regression: the outside-click/mousedown document listeners were armed via
    // setTimeout(0) with no handle. A popup opened and closed within the same
    // tick had its listeners installed AFTER closePopup() "removed" them,
    // leaking two document listeners until the next open/close cycle.
    it('does not install document listeners when the popup closes before the arm timer fires', async () => {
        const chip = document.querySelector('.task-chip');

        const addSpy = vi.spyOn(document, 'addEventListener');
        chip.click(); // open. Arm timer scheduled
        chip.click(); // close in the same tick. Must disarm the timer
        await new Promise((resolve) => setTimeout(resolve, 5)); // let any un-cleared arm timer fire

        const leaked = addSpy.mock.calls.filter(
            (call) => call[0] === 'click' || call[0] === 'mousedown',
        );
        addSpy.mockRestore();

        expect(document.querySelector('.task-chip-popup')).toBeNull();
        expect(leaked.length).toBe(0);
    });
});

/**
 * Terminal-status chip removal.
 *
 * TaskWorkerService emits the run's terminal status as the final task.progress
 * event, and that status is 'completed_with_errors' whenever any item failed
 * ("two of 10,000 items failed" must not fail the whole run). A terminal status
 * missing from TERMINAL never removes the chip. It falls through and rebuilds
 * the card, so the chip sticks in the UI until a page reload.
 */
describe('task chip terminal statuses', () => {
    // Only the seeded card (id 7) is known to the fetch mock, so every case
    // re-seeds that same job rather than inventing an id the module can't title.
    const JOB_ID = String(CARD.id);

    /** Dispatch a task.progress Mercure payload the way mercure.js does. */
    function emitProgress(status) {
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: { event_type: 'task.progress', task_job_id: JOB_ID, status, percent: 100 },
        }));
    }

    function chipWrap() {
        return document.querySelector(`.task-chip-wrap[data-job-id="${JOB_ID}"]`);
    }

    // Re-run seedChips() through its htmx hook so a chip removed by the
    // previous case comes back (and repopulates the private cardCache).
    beforeEach(async () => {
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {
            detail: { target: document.getElementById('media-table-wrapper') },
        }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

    it.each([
        ['completed'],
        ['failed'],
        ['canceled'],
        ['completed_with_errors'],
    ])('removes the chip when the job ends with %s', (status) => {
        expect(chipWrap()).not.toBeNull(); // precondition: the chip is actually there

        emitProgress(status);

        expect(chipWrap()).toBeNull();
    });
});

/**
 * The rule: a run that waits for its start time has no chip. The server
 * leaves it out of the chips and says when the first one starts, and the chips are read again
 * then, and a run that goes back to the queue may wait for one, which only the server can tell.
 */
describe('task chips of runs that wait for their start time', () => {
    const JOB_ID = String(CARD.id);

    /** @param {{cards: object[], next_start_ms?: number}} body */
    function answer(body) {
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, ...body})}));
    }

    async function settle() {
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    function chipWrap() {
        return document.querySelector(`.task-chip-wrap[data-job-id="${JOB_ID}"]`);
    }

    beforeEach(async () => {
        answer({cards: [CARD]});
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {detail: {target: document.getElementById('media-table-wrapper')}}));
        await settle();
    });

    it('reads the chips again when a working run goes back to the queue, and drops it while it waits', async () => {
        expect(chipWrap()).not.toBeNull();
        answer({cards: [], next_start_ms: 600000});

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {event_type: 'task.progress', task_job_id: JOB_ID, status: 'queued', percent: 0}}));
        await settle();

        expect(globalThis.fetch).toHaveBeenCalled();
        expect(chipWrap()).toBeNull();
    });

    it('reads the chips again when the start of a queued run moves later, and drops it while it waits', async () => {
        answer({cards: [{...CARD, status: 'queued', percent: 0}]});
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {event_type: 'task.progress', task_job_id: JOB_ID, status: 'queued', percent: 0}}));
        await settle();
        expect(chipWrap()).not.toBeNull();
        answer({cards: [], next_start_ms: 600000});

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {event_type: 'task.progress', task_job_id: JOB_ID, status: 'queued', percent: 0, start_moved: true}}));
        await settle();

        expect(globalThis.fetch).toHaveBeenCalled();
        expect(chipWrap()).toBeNull();
    });

    it('reads the chips again when the first run that waits for its start time starts', async () => {
        answer({cards: [], next_start_ms: 5});
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {detail: {target: document.getElementById('media-table-wrapper')}}));
        await settle();
        expect(chipWrap()).toBeNull();

        answer({cards: [CARD]});
        await new Promise((resolve) => setTimeout(resolve, 20));
        await settle();

        expect(chipWrap()).not.toBeNull();
    });
});

/**
 * Every task's popup has a working Task Monitor button. A system task opens the monitor of its
 * stages, as the Task Dashboard's Monitor button does, because the server decides which monitor
 * a run gets, so the chip never dims the button or says a system task has nothing to monitor.
 */
describe('task chip popup monitor button', () => {
    // Seed the fetch mock with just this card, then drive the re-seed hook the
    // same way the terminal-status block above does. Await two microtask flushes
    // so seedChips' fetch->render chain settles before we click.
    async function renderCard(card) {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, cards: [card] }),
        }));
        document.getElementById('task-chips-area').innerHTML = '';
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {
            detail: { target: document.getElementById('media-table-wrapper') },
        }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    async function openPopup() {
        const chip = document.querySelector('.task-chip');
        chip.click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        return document.querySelector('.task-chip-popup');
    }

    async function closePopup() {
        const chip = document.querySelector('.task-chip');
        if (chip) {
            chip.click();
        }
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    it('opens the monitor of a system task, as the Task Dashboard does', async () => {
        const ajax = vi.fn();
        window.htmx = { ajax };
        const anchor = document.createElement('div');
        anchor.id = 'task-log-modal-anchor';
        document.body.appendChild(anchor);
        await renderCard({ id: 91, title: 'Library Scan', scope: 'system', percent: 40, status: 'running' });
        const popup = await openPopup();

        const monitorBtn = popup.querySelector('.tcp-monitor-btn');
        expect(monitorBtn).not.toBeNull();
        expect(monitorBtn.disabled).toBe(false);
        expect(monitorBtn.classList.contains('is-inert')).toBe(false);
        expect(popup.textContent).not.toContain('no per-file activity');
        expect(monitorBtn.getAttribute('title')).toBeNull();

        monitorBtn.click();
        expect(ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/91', expect.objectContaining({ target: '#task-log-modal-anchor' }));
        delete window.htmx;
        anchor.remove();
    });

    it('keeps the monitor button enabled for a user task', async () => {
        await renderCard({ id: 92, title: 'Fix Subtitle Files', scope: 'user', percent: 40, status: 'running' });
        const popup = await openPopup();

        const monitorBtn = popup.querySelector('.tcp-monitor-btn');
        expect(monitorBtn).not.toBeNull();
        expect(monitorBtn.disabled).toBe(false);
        expect(monitorBtn.classList.contains('is-inert')).toBe(false);

        await closePopup();
    });

    it.each([
        ['state-cancel-token', '', 'state-cancel-token'],
        ['', 'bootstrap-cancel-token', 'bootstrap-cancel-token'],
    ])('cancels with the available token despite an empty meta tag for state %s and bootstrap %s', async (state, bootstrap, expected) => {
        const stateToken = window.appState.csrfToken;
        const bootstrapToken = window.mediaUiBootstrap.csrfToken;
        const bridge = window.mediaUi;
        const meta = document.createElement('meta');
        meta.name = 'csrf-token';
        meta.content = '';
        document.head.append(meta);
        window.appState.csrfToken = state;
        window.mediaUiBootstrap.csrfToken = bootstrap;
        window.mediaUi = {...bridge, confirmDialog: vi.fn().mockResolvedValue(true)};
        try {
            await renderCard({id: 93, title: 'Fix Subtitle Files', scope: 'user', percent: 40, status: 'running'});
            const popup = await openPopup();
            globalThis.fetch.mockClear();

            popup.querySelector('.tcp-cancel-btn').click();
            await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledOnce());

            const [url, init] = globalThis.fetch.mock.calls[0];
            expect(url).toBe('/ui/tasks/93/cancel');
            expect(init.headers['X-CSRF-Token']).toBe(expected);
            expect(JSON.parse(init.body)).toEqual({_csrf: expected});
        } finally {
            meta.remove();
            window.appState.csrfToken = stateToken;
            window.mediaUiBootstrap.csrfToken = bootstrapToken;
            window.mediaUi = bridge;
            await closePopup();
        }
    });
});


/**
 * The strip shows the chips that fit and a count chip for the rest, so it never runs over the
 * render time and the row summary beside it. jsdom lays nothing out, so the widths are stubbed.
 */
/**
 * The popover's log line is a sentence, so it wraps between words. Each word is its own box that
 * ellipsizes when it is wider than the popover, so no word is broken in the middle, on the first
 * draw and on every progress event after it.
 */
describe('task chip popup log line', () => {
    const LOG = 'Reading MediaInfo 68 of 303 files - measuring with 2 reads at once';

    function words(popup) {
        return [...popup.querySelectorAll('.tcp-log-value .tcp-log-word')].map((word) => word.textContent);
    }

    it('draws each word of the log as a box of its own, with the spaces between them', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, cards: [{ ...CARD, log: LOG }] }),
        }));
        document.getElementById('task-chips-area').innerHTML = '';
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {
            detail: { target: document.getElementById('media-table-wrapper') },
        }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));
        document.querySelector('.task-chip').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        const popup = document.querySelector('.task-chip-popup');

        expect(words(popup)).toEqual(LOG.split(' '));
        expect(popup.querySelector('.tcp-log-value').textContent).toBe(LOG);

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: { event_type: 'task.progress', task_job_id: String(CARD.id), status: 'running', percent: 40, message: '[INFO] Reading <b>69</b> files' },
        }));

        expect(words(popup)).toEqual(['Reading', '<b>69</b>', 'files']);
        expect(popup.querySelector('.tcp-log-value b')).toBeNull();
        document.querySelector('.task-chip').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
});

describe('task chip strip room', () => {
    const CARDS = [
        { id: 31, title: 'Library Scan', scope: 'system', percent: 37, status: 'running' },
        { id: 32, title: 'Library Scan', scope: 'system', percent: 0, status: 'queued' },
        { id: 33, title: 'Library Scan', scope: 'system', percent: 0, status: 'queued' },
        { id: 34, title: 'Library Scan', scope: 'system', percent: 0, status: 'queued' },
    ];

    async function renderCards(cards, room) {
        const area = document.getElementById('task-chips-area');
        Object.defineProperty(area, 'clientWidth', { configurable: true, get: () => room });
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, cards }),
        }));
        area.innerHTML = '';
        document.dispatchEvent(new CustomEvent('htmx:afterSettle', {
            detail: { target: document.getElementById('media-table-wrapper') },
        }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    beforeAll(() => {
        Object.defineProperty(HTMLElement.prototype, 'offsetWidth', {
            configurable: true,
            get() {
                if (this.classList.contains('task-chip-more-wrap')) {
                    return 40;
                }
                return this.classList.contains('task-chip-wrap') ? 100 : 0;
            },
        });
    });

    function shownIds() {
        return Array.from(document.querySelectorAll('.task-chip-wrap'))
            .filter((wrap) => !wrap.hidden)
            .map((wrap) => wrap.dataset.jobId);
    }

    it('shows every chip and no count chip when they fit', async () => {
        await renderCards(CARDS, 1000);

        expect(shownIds()).toEqual(['31', '32', '33', '34']);
        expect(document.querySelector('.task-chip-more-wrap').hidden).toBe(true);
    });

    it('puts the chips that do not fit behind a count chip', async () => {
        await renderCards(CARDS, 250);

        expect(shownIds()).toEqual(['31', '32']);
        const more = document.querySelector('.task-chip-more');
        expect(more.closest('.task-chip-more-wrap').hidden).toBe(false);
        expect(more.textContent).toBe('+2');
        expect(more.getAttribute('aria-label')).toBe('2 more tasks');
    });

    it('lists the tasks behind the count chip and opens one over it', async () => {
        await renderCards(CARDS, 250);
        document.querySelector('.task-chip-more').click();

        const rows = Array.from(document.querySelectorAll('.task-chip-more-menu .menu-item'));
        expect(rows.map((row) => row.dataset.jobId)).toEqual(['33', '34']);
        expect(rows[0].querySelector('.menu-item-meta').textContent).toBe('Waiting');

        rows[1].click();
        expect(document.querySelector('.task-chip-more-menu')).toBeNull();
        expect(document.querySelector('.task-chip-popup').dataset.popupId).toBe('34');
        expect(document.querySelector('.task-chip-more').classList.contains('is-active')).toBe(true);

        // The count chip closes the popup and lists the tasks again, and a second press closes
        // the list.
        document.querySelector('.task-chip-more').click();
        expect(document.querySelector('.task-chip-popup')).toBeNull();
        expect(document.querySelector('.task-chip-more-menu')).not.toBeNull();
        document.querySelector('.task-chip-more').click();
        expect(document.querySelector('.task-chip-more-menu')).toBeNull();
    });

    it('marks a waiting run apart from the running one', async () => {
        await renderCards(CARDS, 1000);

        const chips = Array.from(document.querySelectorAll('.task-chip-wrap .task-chip'));
        expect(chips.map((chip) => chip.classList.contains('is-waiting'))).toEqual([false, true, true, true]);
        expect(chips[1].dataset.tooltip).toBe('Library Scan (Waiting)');
        expect(chips[0].dataset.tooltip).toBe('Library Scan (37%)');
    });
});
