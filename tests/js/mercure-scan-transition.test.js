/**
 * Tests the scan-state-changed transition gate in mercure.js and the detail the event carries.
 *
 * Mirrors: web/assets/js/app/mercure.js
 */

import {describe, expect, it} from 'vitest';
import {isScanStatusTransition, scanStateDetail} from 'app/mercure';

describe('isScanStatusTransition()', () => {
    // A repeated queued event moves the start of a scan that waits in the queue, which may make it
    // count as in flight now or later, so it is never suppressed.
    it('suppresses repeated working statuses, never a queued one, and allows terminal replay after cleanup', () => {
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'queued'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'queued'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'running'})).toBe(false);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'running'})).toBe(false);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'running'})).toBe(false);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'completed'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'completed'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-1', status: 'queued'})).toBe(true);
    });

    // Regression: completed_with_errors is terminal (the worker emits it as the
    // run's last event when any item failed) but was absent from the terminal
    // list, so its key was retained instead of deleted. A replayed terminal event
    // was then suppressed as a "repeat", and the map entry leaked for the life of
    // the tab. One dead key per errored scan.
    it('treats completed_with_errors as terminal, like completed', () => {
        expect(isScanStatusTransition({task_job_id: 'scan-err', status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-err', status: 'completed_with_errors'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-err', status: 'completed_with_errors'})).toBe(true);
    });

    it('tracks interleaved jobs independently', () => {
        expect(isScanStatusTransition({task_job_id: 'scan-2a', status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-2b', status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-2a', status: 'running'})).toBe(false);
        expect(isScanStatusTransition({task_job_id: 'scan-2b', status: 'running'})).toBe(false);
    });

    it('uses task_key as a fallback key and always allows unkeyed events', () => {
        expect(isScanStatusTransition({task_key: 'scan-3', status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_key: 'scan-3', status: 'running'})).toBe(false);
        expect(isScanStatusTransition({status: 'running'})).toBe(true);
        expect(isScanStatusTransition({status: 'running'})).toBe(true);
        expect(isScanStatusTransition({task_job_id: 'scan-4'})).toBe(true);
    });
});

describe('scanStateDetail()', () => {
    it('says a scan finished on each status a run ends with, and not before', () => {
        for (const status of ['completed', 'completed_with_errors', 'failed', 'canceled', 'Completed']) {
            expect(scanStateDetail({status})).toEqual({finished: true});
        }
        for (const status of ['queued', 'starting', 'running', '']) {
            expect(scanStateDetail({status})).toEqual({finished: false});
        }
        expect(scanStateDetail(null)).toEqual({finished: false});
    });
});
