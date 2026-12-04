/**
 * Settings → Events live-update wiring. Mirrors events-page.js.
 *
 * The hub returns 401 locally, so this is the listener-side proof: mercure.js
 * forwards EVENTS_FLUSHED as `events-flushed-event`, and this page refreshes
 * or shows the "N New Events" affordance from that CustomEvent.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {initEventsPage} from 'app/events-page';

describe('events-page live updates', () => {
    beforeEach(() => {
        window.htmx = {trigger: vi.fn()};
        document.body.innerHTML = `
            <div id="events-filters">
                <input type="hidden" name="level" value="info">
                <input type="hidden" name="domain" value="">
                <input type="search" name="q" value="">
                <button type="button" id="events-refresh" hidden>Refresh</button>
                <div id="events-table">
                    <button type="button" class="events-message" data-event-toggle aria-expanded="false"
                            aria-controls="event-detail-1">Message</button>
                    <button type="button" class="btn btn--icon btn--quiet" data-event-toggle="chevron"
                            aria-expanded="false" aria-controls="event-detail-1"
                            aria-label="Show event details">Chevron</button>
                    <div id="event-detail-1" hidden>Detail</div>
                    <nav id="events-pagination" class="app-pagination" data-page="1">
                        <div class="app-pagination-size"><input type="hidden" name="per_page" value="50"></div>
                        <button type="button" class="app-pagination-number is-current" aria-current="page">1</button>
                    </nav>
                </div>
            </div>`;
        initEventsPage();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        delete window.htmx;
    });

    it('refreshes the table on events-flushed-event when filters are default and page 1', () => {
        window.dispatchEvent(new CustomEvent('events-flushed-event', {
            detail: {event_type: 'events.flushed', rows: [{message: 'Scan complete.'}]},
        }));

        const table = document.getElementById('events-table');
        expect(window.htmx.trigger).toHaveBeenCalledWith(table, 'htmx:abort');
        expect(window.htmx.trigger).toHaveBeenCalledWith(table, 'refresh');
        expect(document.getElementById('events-refresh')?.hidden).toBe(true);
    });

    it('shows the new-events affordance when filters are not default', () => {
        const level = document.querySelector('[name="level"]');
        if (level instanceof HTMLInputElement) {
            level.value = 'error';
        }

        window.dispatchEvent(new CustomEvent('events-flushed-event', {
            detail: {event_type: 'events.flushed', rows: [{message: 'a'}, {message: 'b'}]},
        }));

        expect(window.htmx.trigger).not.toHaveBeenCalled();
        const refresh = document.getElementById('events-refresh');
        expect(refresh?.hidden).toBe(false);
        expect(refresh?.textContent).toBe('2 New Events');
    });

    it('opens and closes the detail from the chevron while keeping both controls in sync', () => {
        const message = document.querySelector('.events-message');
        const chevron = document.querySelector('[data-event-toggle="chevron"]');
        const detail = document.getElementById('event-detail-1');

        chevron.click();

        expect(detail?.hidden).toBe(false);
        expect(chevron.getAttribute('aria-expanded')).toBe('true');
        expect(chevron.getAttribute('aria-label')).toBe('Hide event details');
        expect(message.getAttribute('aria-expanded')).toBe('true');

        message.click();

        expect(detail?.hidden).toBe(true);
        expect(chevron.getAttribute('aria-expanded')).toBe('false');
        expect(message.getAttribute('aria-expanded')).toBe('false');
    });
});
