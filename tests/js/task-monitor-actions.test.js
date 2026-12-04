import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/task-monitor', () => ({
    applySidePanelPreference: vi.fn(), closeTaskMonitorModal: vi.fn(), initTaskMonitor: vi.fn(),
}));
vi.mock('app/task-stage-monitor', () => ({initTaskStageMonitor: vi.fn(), stopTaskStageMonitor: vi.fn()}));

import {installActionDelegation} from 'app/actions';
import {applySidePanelPreference, closeTaskMonitorModal, initTaskMonitor} from 'app/task-monitor';
import {closeTaskMonitor, formatRunDuration, startRunDuration, stopRunDuration} from 'app/task-monitor-actions';
import {initTaskStageMonitor, stopTaskStageMonitor} from 'app/task-stage-monitor';

let listeners;

/** Builds the duration controls that the monitor footer renders. */
function renderModal(status = 'running') {
    document.body.innerHTML = `
        <div id="task-monitor-modal" data-job-id="42" data-monitor-mode="stages">
            <div id="task-monitor-footer">
                <span id="tm-run-duration-label"></span>
                <span id="tm-run-duration" data-started-at="2026-10-05T12:00:00.000Z"></span>
                <span id="task-monitor-progress-status"></span>
                <button id="task-monitor-cancel-btn"></button>
            </div>
            <div id="task-monitor-progress"></div>
        </div>`;
    document.getElementById('task-monitor-footer').dataset.jobStatus = status;
    return document.getElementById('task-monitor-modal');
}

/** Delivers a task progress payload through the module's window listener. */
function progress(detail) {
    window.dispatchEvent(new CustomEvent('task-progress-event', {detail}));
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-10-05T12:01:05.000Z'));
    vi.stubGlobal('fetch', vi.fn());
    renderModal();
    listeners = [];
    vi.spyOn(document, 'addEventListener').mockImplementation((type, listener, options) => {
        listeners.push([type, listener, options]);
        EventTarget.prototype.addEventListener.call(document, type, listener, options);
    });
    installActionDelegation();
});

afterEach(() => {
    stopRunDuration();
    for (const [type, listener, options] of listeners) {
        EventTarget.prototype.removeEventListener.call(document, type, listener, options);
    }
    document.body.innerHTML = '';
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('formatRunDuration()', () => {
    it.each([
        [-5, '0s'], [0, '0s'], [59.9, '59s'], [60, '1m 0s'], [65, '1m 5s'],
        [3599, '59m 59s'], [3600, '1h 00m'], [3661, '1h 01m'], [90000, '25h 00m'],
    ])('formats %s seconds as %s', (seconds, expected) => {
        expect(formatRunDuration(seconds)).toBe(expected);
    });
});

describe('startRunDuration()', () => {
    it('updates the elapsed duration every second', () => {
        startRunDuration();
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 5s');
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Elapsed');
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Running');
        vi.advanceTimersByTime(1000);
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 6s');
        expect(fetch).not.toHaveBeenCalled();
    });

    it.each(['running', 'cancel_requested'])('starts the clock when %s has no start timestamp', (status) => {
        renderModal(status);
        const value = document.getElementById('tm-run-duration');
        delete value.dataset.startedAt;
        startRunDuration();
        expect(value.dataset.startedAt).toBe('2026-10-05T12:01:05.000Z');
        expect(value.textContent).toBe('0s');
    });

    it.each(['queued', 'starting'])('keeps %s separate from execution time', (status) => {
        renderModal(status);
        const value = document.getElementById('tm-run-duration');
        delete value.dataset.startedAt;
        startRunDuration();
        expect(value.dataset.startedAt).toBeUndefined();
        expect(value.textContent).toBe('—');
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Waiting');
    });

    it.each(['completed', 'completed_with_errors', 'failed', 'canceled'])('freezes total time when the run is %s', (status) => {
        startRunDuration();
        const footer = document.getElementById('task-monitor-footer');
        const refresh = vi.fn();
        footer.addEventListener('task-monitor-footer-refresh', refresh);
        progress({task_job_id: '42', status});
        const value = document.getElementById('tm-run-duration');
        expect(value.dataset.finishedAt).toBe('2026-10-05T12:01:05.000Z');
        expect(value.textContent).toBe('1m 5s');
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Total time');
        expect(document.getElementById('task-monitor-cancel-btn').hidden).toBe(true);
        expect(footer.dataset.jobStatus).toBe(status);
        expect(refresh).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
        vi.advanceTimersByTime(10000);
        expect(value.textContent).toBe('1m 5s');
    });

    it('retains a server supplied finish timestamp', () => {
        renderModal('completed');
        const value = document.getElementById('tm-run-duration');
        value.dataset.finishedAt = '2026-10-05T12:01:00.000Z';
        startRunDuration();
        expect(value.textContent).toBe('1m 0s');
        expect(value.dataset.finishedAt).toBe('2026-10-05T12:01:00.000Z');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('falls back to progress status and the run over marker', () => {
        const modal = renderModal('');
        const footer = document.getElementById('task-monitor-footer');
        document.getElementById('task-monitor-progress').dataset.jobStatus = 'running';
        startRunDuration();
        expect(footer.dataset.jobStatus).toBe('running');
        footer.dataset.jobStatus = '';
        document.getElementById('task-monitor-progress').dataset.jobStatus = '';
        modal.dataset.runOver = '1';
        vi.advanceTimersByTime(1000);
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Total time');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('accepts JSON progress and updates cancel controls and status classes', () => {
        startRunDuration();
        const cancel = document.getElementById('task-monitor-cancel-btn');
        progress(JSON.stringify({task_job_id: 42, status: 'cancel_requested'}));
        expect(cancel.disabled).toBe(true);
        expect(cancel.hidden).toBe(false);
        expect(cancel.textContent).toBe('Cancel requested');
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Cancel requested');
        progress({task_job_id: 42, status: 'running'});
        expect(cancel.disabled).toBe(false);
        expect(cancel.textContent).toBe('Cancel Task');
        progress({task_job_id: 42, status: 'completed_with_errors'});
        const state = document.getElementById('task-monitor-progress-status');
        expect(state.textContent).toBe('Completed with errors');
        expect(state.classList.contains('tm-status--completed-with-errors')).toBe(true);
        expect(state.classList.contains('tm-status--completed')).toBe(false);
        expect(state.classList.contains('tm-status--failed')).toBe(false);
    });

    it.each([['completed', 'tm-status--completed'], ['failed', 'tm-status--failed']])('applies the %s status class', (status, className) => {
        startRunDuration();
        progress({task_job_id: 42, status});
        expect(document.getElementById('task-monitor-progress-status').classList.contains(className)).toBe(true);
    });

    it.each(['{invalid', null, 42, {task_job_id: 99, status: 'failed'}])('ignores invalid or unrelated progress: %s', (detail) => {
        startRunDuration();
        progress(detail);
        expect(document.getElementById('task-monitor-footer').dataset.jobStatus).toBe('running');
        expect(document.getElementById('tm-run-duration').dataset.finishedAt).toBeUndefined();
        expect(vi.getTimerCount()).toBe(1);
    });

    it('does not refresh a file monitor footer on terminal progress', () => {
        document.getElementById('task-monitor-modal').dataset.monitorMode = 'files';
        const refresh = vi.fn();
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', refresh);
        startRunDuration();
        progress({task_job_id: 42, status: 'completed'});
        expect(refresh).not.toHaveBeenCalled();
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Total time');
    });

    it('replaces its previous timer and listener when started twice', () => {
        startRunDuration();
        startRunDuration();
        const refresh = vi.fn();
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', refresh);
        expect(vi.getTimerCount()).toBe(1);
        progress({task_job_id: 42, status: 'completed'});
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it('stops when the modal leaves the document', () => {
        startRunDuration();
        const modal = document.getElementById('task-monitor-modal');
        modal.remove();
        vi.advanceTimersByTime(1000);
        expect(vi.getTimerCount()).toBe(0);
        modal.dataset.jobId = '99';
        progress({task_job_id: 99, status: 'failed'});
        expect(modal.querySelector('#tm-run-duration').dataset.finishedAt).toBeUndefined();
    });

    it.each(['task-monitor-modal', 'tm-run-duration', 'tm-run-duration-label'])('does not start without %s', (id) => {
        document.getElementById(id).remove();
        startRunDuration();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('preserves the display when its start timestamp is invalid', () => {
        const value = document.getElementById('tm-run-duration');
        value.dataset.startedAt = 'invalid';
        value.textContent = 'Pending';
        startRunDuration();
        vi.advanceTimersByTime(1000);
        expect(value.textContent).toBe('Pending');
    });
});

describe('stopRunDuration() and closeTaskMonitor()', () => {
    it('stops duration updates and removes the progress listener', () => {
        startRunDuration();
        stopRunDuration();
        stopRunDuration();
        vi.advanceTimersByTime(2000);
        progress({task_job_id: 42, status: 'failed'});
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 5s');
        expect(document.getElementById('task-monitor-footer').dataset.jobStatus).toBe('running');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('stops both monitors before closing the modal with its reason', () => {
        startRunDuration();
        closeTaskMonitor('escape');
        expect(stopTaskStageMonitor).toHaveBeenCalledExactlyOnceWith();
        expect(closeTaskMonitorModal).toHaveBeenCalledExactlyOnceWith('escape');
        expect(stopTaskStageMonitor.mock.invocationCallOrder[0]).toBeLessThan(closeTaskMonitorModal.mock.invocationCallOrder[0]);
        expect(vi.getTimerCount()).toBe(0);
    });
});

describe('task monitor delegated actions', () => {
    it('mounts file and stage monitors with the element identifiers', () => {
        const modal = document.getElementById('task-monitor-modal');
        modal.dataset.onMount = 'task-monitor.mount';
        modal.dataset.mercureUrl = '/mercure?match=42';
        modal.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(initTaskMonitor).toHaveBeenCalledExactlyOnceWith('42', '/mercure?match=42');
        expect(initTaskStageMonitor).toHaveBeenCalledExactlyOnceWith('42', '');
    });

    it('mounts a stage monitor after applying its side panel preference', () => {
        const modal = document.getElementById('task-monitor-modal');
        modal.dataset.onMount = 'task-monitor.mount-stages';
        modal.dataset.liveUrl = '/mercure?stages=42';
        modal.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(applySidePanelPreference).toHaveBeenCalledExactlyOnceWith();
        expect(initTaskStageMonitor).toHaveBeenCalledExactlyOnceWith('42', '/mercure?stages=42');
        expect(applySidePanelPreference.mock.invocationCallOrder[0]).toBeLessThan(initTaskStageMonitor.mock.invocationCallOrder[0]);
        expect(initTaskMonitor).not.toHaveBeenCalled();
    });

    it('starts the duration display when the footer mounts', () => {
        const footer = document.getElementById('task-monitor-footer');
        footer.dataset.onMount = 'task-monitor.mount-footer';
        footer.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 5s');
        expect(vi.getTimerCount()).toBe(1);
    });

    it.each([['', 'button'], ['backdrop', 'backdrop']])('closes with the button reason %s', (reason, expected) => {
        const button = document.getElementById('task-monitor-cancel-btn');
        button.dataset.action = 'task-monitor.close';
        button.dataset.reason = reason;
        button.click();
        expect(closeTaskMonitorModal).toHaveBeenCalledExactlyOnceWith(expected);
        expect(stopTaskStageMonitor).toHaveBeenCalledTimes(1);
    });
});


describe('a deferred completion footer', () => {
    it('keeps Nothing done and its warning tone when the duration display mounts', () => {
        renderModal('completed');
        document.getElementById('task-monitor-footer').dataset.nothingDone = '1';
        startRunDuration();
        const status = document.getElementById('task-monitor-progress-status');
        expect(status.textContent).toBe('Nothing done');
        expect(status.classList.contains('tm-status--completed-with-errors')).toBe(true);
        expect(status.classList.contains('tm-status--completed')).toBe(false);
    });
});
