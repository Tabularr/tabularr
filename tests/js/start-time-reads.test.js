/**
 * Tests for start-time-reads.js.
 *
 * Mirrors: web/assets/js/app/start-time-reads.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {scheduleStartTimeReads, START_TIME_CAME_EVENT} from 'app/start-time-reads';

describe('scheduleStartTimeReads()', () => {
    let originalHtmx;

    beforeEach(() => {
        vi.useFakeTimers();
        originalHtmx = window.htmx;
        window.htmx = {trigger: vi.fn()};
    });

    afterEach(() => {
        document.body.innerHTML = '';
        scheduleStartTimeReads();
        vi.useRealTimers();
        window.htmx = originalHtmx;
    });

    // A region that leaves out a run that waits for its start time is read again when that run
    // starts, because a run a concurrency limit then holds sends no event.
    it('reads a region again when the first run that waits for its start time starts', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="600000"></span>';

        scheduleStartTimeReads();
        vi.advanceTimersByTime(599_999);
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('topbar-task-count'), START_TIME_CAME_EVENT);
        expect(START_TIME_CAME_EVENT).toBe('run-start-time-came');
    });

    it('keeps one wait for each region, the one it named last', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="600000"></span>';
        scheduleStartTimeReads();
        document.getElementById('topbar-task-count')?.setAttribute('data-next-start-ms', '1000');
        scheduleStartTimeReads();

        vi.advanceTimersByTime(1000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(600_000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
    });

    // Every swap on the page sets the waits, so a swap of another region must not start a wait
    // over, or a start hours away would move later with each swap and never come.
    it('keeps the pending wait when a later swap finds the same start', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="171000"></span>';
        scheduleStartTimeReads();
        vi.advanceTimersByTime(170_000);
        scheduleStartTimeReads();

        vi.advanceTimersByTime(1000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
    });

    it('clears the wait of a region that names no start any more', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="1000"></span>';
        scheduleStartTimeReads();
        document.getElementById('topbar-task-count')?.removeAttribute('data-next-start-ms');
        scheduleStartTimeReads();

        vi.advanceTimersByTime(5000);
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});
