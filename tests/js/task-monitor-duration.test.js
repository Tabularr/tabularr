import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {startRunDuration, stopRunDuration} from 'app/task-monitor-actions';

describe('task monitor run duration', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-09-22T12:00:00Z'));
        document.body.innerHTML = `
            <div id="task-monitor-modal" data-job-id="42" data-run-over="0">
                <div id="task-monitor-footer" data-job-status="running">
                    <span id="task-monitor-progress-status">Running</span>
                    <span id="tm-run-duration-label">Elapsed</span>
                    <span id="tm-run-duration" data-started-at="2026-09-22T11:59:00Z" data-finished-at="">1m 0s</span>
                    <button id="task-monitor-cancel-btn">Cancel task</button>
                </div>
            </div>`;
    });

    afterEach(() => {
        stopRunDuration();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('ticks while running and freezes the total on completion', () => {
        startRunDuration();
        vi.advanceTimersByTime(5000);
        expect(document.getElementById('tm-run-duration')?.textContent).toBe('1m 5s');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'completed'}),
        }));
        expect(document.getElementById('tm-run-duration-label')?.textContent).toBe('Total time');
        expect(document.getElementById('tm-run-duration')?.textContent).toBe('1m 5s');

        vi.advanceTimersByTime(5000);
        expect(document.getElementById('tm-run-duration')?.textContent).toBe('1m 5s');
    });

    it('refreshes stage actions once on completion and updates status immediately', () => {
        document.getElementById('task-monitor-modal').dataset.monitorMode = 'stages';
        const refresh = vi.fn();
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', refresh);
        startRunDuration();
        const event = () => new CustomEvent('task-progress-event', {
            detail: {task_job_id: 42, status: 'completed_with_errors'},
        });
        window.dispatchEvent(event());
        window.dispatchEvent(event());
        expect(refresh).toHaveBeenCalledTimes(1);
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Completed with errors');
        expect(document.getElementById('task-monitor-progress-status').classList.contains('tm-status--completed-with-errors')).toBe(true);
        expect(document.getElementById('task-monitor-cancel-btn').hidden).toBe(true);
    });

    it('leaves file-mode completion actions to the existing file refresh', () => {
        const refresh = vi.fn();
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', refresh);
        startRunDuration();
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'completed'}),
        }));
        expect(refresh).not.toHaveBeenCalled();
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Completed');
    });

    it('ignores other jobs and malformed frames and keeps timing', () => {
        startRunDuration();
        for (const detail of ['invalid', null, JSON.stringify({task_job_id: 99, status: 'completed'})]) {
            window.dispatchEvent(new CustomEvent('task-progress-event', {detail}));
        }
        vi.advanceTimersByTime(3000);
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 3s');
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Running');
    });

    it('disables cancellation while the task acknowledges it and freezes on cancel', () => {
        startRunDuration();
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'cancel_requested'}),
        }));
        expect(document.getElementById('task-monitor-cancel-btn').disabled).toBe(true);
        expect(document.getElementById('task-monitor-progress-status').textContent).toBe('Cancel requested');
        vi.advanceTimersByTime(3000);
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'canceled'}),
        }));
        vi.advanceTimersByTime(3000);
        expect(document.getElementById('tm-run-duration').textContent).toBe('1m 3s');
        expect(document.getElementById('tm-run-duration-label').textContent).toBe('Total time');
    });

    it('uses authoritative timestamps when the footer is swapped and remounted', () => {
        startRunDuration();
        const value = document.getElementById('tm-run-duration');
        value.dataset.finishedAt = '2026-09-22T12:01:04Z';
        document.getElementById('task-monitor-footer').dataset.jobStatus = 'completed';
        startRunDuration();
        vi.advanceTimersByTime(10000);
        expect(value.textContent).toBe('2m 4s');
        expect(vi.getTimerCount()).toBe(0);
    });
});
