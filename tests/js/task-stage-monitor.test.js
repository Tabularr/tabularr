/**
 * Tests for task-stage-monitor.js.
 *
 * Mirrors: web/assets/js/app/task-stage-monitor.js
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import * as mercure from 'app/mercure-stream';
import { applyStageSnapshot, elapsedLabel, initTaskStageMonitor, stopTaskStageMonitor } from 'app/task-stage-monitor';

/**
 * The server-rendered first paint: rows already exist for every planned stage.
 * @param {Array<{key: string, state: string}>} stages
 */
function renderModal(stages) {
    const modal = document.createElement('div');
    modal.id = 'task-monitor-modal';
    modal.dataset.monitorMode = 'stages';
    modal.innerHTML = `
        <span data-stage-status-label>Running</span>
        <span data-stage-percent>0%</span>
        <div data-stage-progress-fill style="width: 0%"></div>
        <ul data-stage-list>
            ${stages.map((s) => `
                <li class="tms-stage is-${s.state}" data-stage-key="${s.key}">
                    <i class="tms-stage-icon fa-regular fa-circle" data-stage-icon></i>
                    <span class="tms-stage-name">
                        <span class="tms-stage-label">${s.key}</span>
                        <span class="tms-stage-note" data-stage-note hidden></span>
                    </span>
                    <span class="tms-stage-state" data-stage-state>waiting</span>
                    <span class="tms-stage-count" data-stage-count></span>
                    <span class="tms-stage-elapsed" data-stage-elapsed></span>
                </li>`).join('')}
        </ul>
        <div data-stage-tail hidden><span data-stage-tail-text></span></div>
        <dl data-stage-metrics hidden></dl>
        <section data-stage-failed hidden>
            <h3 data-stage-failed-title></h3>
            <table><thead><tr data-stage-failed-head></tr></thead><tbody data-stage-failed-rows></tbody></table>
            <p data-stage-failed-more hidden></p>
        </section>`;
    document.body.appendChild(modal);
    return modal;
}

/** @param {string} key */
function row(key) {
    return document.querySelector(`[data-stage-key="${key}"]`);
}

describe('applyStageSnapshot()', () => {
    /** @type {HTMLElement} */
    let modal;

    beforeEach(() => {
        modal = renderModal([
            {key: 'reconcile', state: 'pending'},
            {key: 'mediainfo', state: 'pending'},
            {key: 'plex', state: 'pending'},
        ]);
    });

    it('shows reported scan counts as columns', () => {
        applyStageSnapshot({stages: [], tail: '', metrics: [
            {label: 'Scanned', value: 1200},
            {label: 'Added', value: 42},
        ]});
        const metrics = modal.querySelector('[data-stage-metrics]');
        expect(metrics.hidden).toBe(false);
        expect(metrics.textContent).toContain('Scanned1,200');
        expect(metrics.textContent).toContain('Added42');
    });

    afterEach(() => {
        stopTaskStageMonitor();
        modal.remove();
    });

    it('lists what the run could not do, a row each, and how many more there were', () => {
        applyStageSnapshot({stages: [], tail: '', metrics: [], failed: {
            title: 'Marks Not Restored',
            columns: ['Episode', 'Account', 'Why'],
            rows: [['Some Show S01E01 Episode 1', 'Robin', 'The server did not keep it.']],
            more: 1200,
        }});
        const failed = modal.querySelector('[data-stage-failed]');
        expect(failed.hidden).toBe(false);
        expect(failed.querySelector('[data-stage-failed-title]').textContent).toBe('Marks Not Restored');
        expect([...failed.querySelectorAll('th')].map((cell) => cell.textContent)).toEqual(['Episode', 'Account', 'Why']);
        expect([...failed.querySelectorAll('td')].map((cell) => [cell.dataset.label, cell.textContent])).toEqual([
            ['Episode', 'Some Show S01E01 Episode 1'], ['Account', 'Robin'], ['Why', 'The server did not keep it.'],
        ]);
        expect(failed.querySelector('[data-stage-failed-more]').textContent).toBe('1,200 more are not listed.');

        applyStageSnapshot({stages: [], tail: '', metrics: []});
        expect(failed.hidden).toBe(true);
    });

    it('moves a row to active and shows its counter', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: 120, total: 4000, note: ''}],
            tail: '',
        });

        expect(row('reconcile')?.classList.contains('is-active')).toBe(true);
        expect(row('reconcile')?.querySelector('[data-stage-count]')?.textContent).toBe('120 / 4,000');
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('running');
        expect(row('reconcile')?.querySelector('[data-stage-note]')?.hidden).toBe(true, 'a row with no note shows no second line');
    });

    /**
     * The note sits on a line of its own under the step's name, and the state and the counter
     * have columns of their own, so a note that changes length never moves them. Written into
     * one cell as "3 / 9 · note", every new title name shifted the figures a reader was trying
     * to follow.
     */
    it('keeps the note, the state, and the counter in separate cells', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: 3, total: 9, note: 'comparing against the database'}],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('.tms-stage-name [data-stage-note]')?.textContent).toBe('comparing against the database');
        expect(row('reconcile')?.querySelector('[data-stage-note]')?.hidden).toBe(false);
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('running');
        expect(row('reconcile')?.querySelector('[data-stage-count]')?.textContent).toBe('3 / 9');
    });

    it('shows the note alone for a stage that cannot know its total', () => {
        // A keyset sweep or a directory walk genuinely cannot report a denominator
        // without doing the work twice, so it reports a rising count in its note.
        applyStageSnapshot({
            stages: [{key: 'mediainfo', label: 'MediaInfo', state: 'active', done: null, total: null, note: 'linking music tracks — 12,400 examined'}],
            tail: '',
        });

        expect(row('mediainfo')?.querySelector('[data-stage-note]')?.textContent)
            .toBe('linking music tracks — 12,400 examined');
        expect(row('mediainfo')?.querySelector('[data-stage-count]')?.textContent).toBe('');
    });

    it('distinguishes skipped from done', () => {
        // The distinction is the whole reason state is an enum: a phase that had nothing
        // to do must not be checked as work that happened.
        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'done', done: null, total: null, note: ''},
                {key: 'plex', label: 'Plex', state: 'skipped', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        expect(row('reconcile')?.classList.contains('is-done')).toBe(true);
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('done');
        expect(row('plex')?.classList.contains('is-skipped')).toBe(true);
        expect(row('plex')?.querySelector('[data-stage-state]')?.textContent).toBe('nothing to do');
        expect(row('plex')?.querySelector('[data-stage-icon]')?.className).toContain('fa-circle-minus');
    });

    it('says a step whose work failed failed, never that it had nothing to do', () => {
        applyStageSnapshot({
            stages: [{key: 'jellyfin', label: 'Lab Jellyfin', state: 'failed', done: null, total: null, note: 'The watch history was not saved, because Lab Jellyfin did not answer.'}],
            tail: '',
        });

        expect(row('jellyfin')?.classList.contains('is-failed')).toBe(true);
        expect(row('jellyfin')?.querySelector('[data-stage-state]')?.textContent).toBe('failed');
        expect(row('jellyfin')?.querySelector('[data-stage-icon]')?.className).toContain('fa-circle-xmark');
    });

    it('marks a step that left part of its work undone as one with errors, never as done', () => {
        applyStageSnapshot({
            stages: [{key: 'jellyfin', label: 'Lab Jellyfin', state: 'partial', done: null, total: null, note: '1 account, 0 marks, 1 account not read'}],
            tail: '',
        });

        expect(row('jellyfin')?.classList.contains('is-partial')).toBe(true);
        expect(row('jellyfin')?.classList.contains('is-done')).toBe(false);
        expect(row('jellyfin')?.querySelector('[data-stage-state]')?.textContent).toBe('done with errors');
        expect(row('jellyfin')?.querySelector('[data-stage-icon]')?.className).toContain('fa-triangle-exclamation');
    });

    it('keeps completed stage totals beside done', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'done', done: 120, total: 120, note: ''}],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('done');
        expect(row('reconcile')?.querySelector('[data-stage-count]')?.textContent).toBe('120 / 120');
    });

    /**
     * A media server counts no units, so its finished row carries a figure. It reads like
     * the counted rows: "done" in the state cell and the figure in the counter cell.
     */
    it('shows a finished stage figure in the counter cell', () => {
        applyStageSnapshot({
            stages: [{key: 'plex', label: 'Plex', state: 'done', done: null, total: null, note: '', figure: '71 titles, 3,707 files'}],
            tail: '',
        });

        expect(row('plex')?.querySelector('[data-stage-state]')?.textContent).toBe('done');
        expect(row('plex')?.querySelector('[data-stage-count]')?.textContent).toBe('71 titles, 3,707 files');
    });

    it('keeps a closed lane pass in its note and says done alone in the state cell', () => {
        applyStageSnapshot({
            stages: [{key: 'plex', label: 'Plex', state: 'done', done: null, total: null, note: 'pass 2 of 2: music', figure: '1,341 titles, 4,950 files'}],
            tail: '',
        });

        expect(row('plex')?.querySelector('[data-stage-note]')?.textContent).toBe('pass 2 of 2: music');
        expect(row('plex')?.querySelector('[data-stage-state]')?.textContent).toBe('done');
        expect(row('plex')?.querySelector('[data-stage-count]')?.textContent).toBe('1,341 titles, 4,950 files');
    });

    it('prefers a count over a figure and clears a figure a later event drops', () => {
        applyStageSnapshot({
            stages: [{key: 'plex', label: 'Plex', state: 'done', done: 3, total: 3, note: '', figure: '1 title, 2 files'}],
            tail: '',
        });
        expect(row('plex')?.querySelector('[data-stage-count]')?.textContent).toBe('3 / 3');

        applyStageSnapshot({
            stages: [{key: 'plex', label: 'Plex', state: 'done', done: null, total: null, note: ''}],
            tail: '',
        });
        expect(row('plex')?.querySelector('[data-stage-count]')?.textContent).toBe('');
    });

    /**
     * A step that has not started counts nothing, so its counter cell is empty whatever the
     * producer sent, and its note says what it waits for. A scan's Monitor showed TVDB
     * at `938 / 938` and drawn as the active row while it waited for Radarr.
     */
    it('shows no count for a waiting step and draws it as waiting', () => {
        applyStageSnapshot({
            stages: [{key: 'plex', label: 'TVDB', state: 'pending', done: 938, total: 938, note: 'TVDB waits for Radarr to answer first.'}],
            tail: '',
        });

        expect(row('plex')?.classList.contains('is-active')).toBe(false);
        expect(row('plex')?.querySelector('[data-stage-count]')?.textContent).toBe('');
        expect(row('plex')?.querySelector('[data-stage-state]')?.textContent).toBe('waiting');
        expect(row('plex')?.querySelector('[data-stage-note]')?.textContent).toBe('TVDB waits for Radarr to answer first.');
    });

    it('adds a row the payload names in its place, and never reorders rows', () => {
        // A scan's Changed Folders row is no step of the plan and appears only once the scan
        // walks the folders that changed during it, after NFO files and before MediaInfo.
        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'done', done: null, total: null, note: ''},
                {key: 'changed_folders', label: 'Changed Folders', state: 'active', done: 40, total: 120, note: 'walking 3 folders that changed during the scan', elapsed_ms: 4000},
                {key: 'mediainfo', label: 'MediaInfo', state: 'active', done: 10, total: 10, note: 'waiting for the folders that changed during the scan'},
                {key: 'plex', label: 'Plex', state: 'pending', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        const keys = Array.from(document.querySelectorAll('[data-stage-key]')).map((el) => el.getAttribute('data-stage-key'));
        expect(keys).toEqual(['reconcile', 'changed_folders', 'mediainfo', 'plex']);
        const added = row('changed_folders');
        expect(added.classList.contains('is-active')).toBe(true);
        expect(added.querySelector('.tms-stage-label').textContent).toBe('Changed Folders');
        expect(added.querySelector('[data-stage-count]').textContent).toBe('40 / 120');
        expect(added.querySelector('[data-stage-note]').textContent).toBe('walking 3 folders that changed during the scan');
        expect(added.querySelector('[data-stage-state]').textContent).toBe('running');
        expect(added.querySelector('[data-stage-elapsed]').textContent).toBe('4s');
    });

    it('adds a row whose payload names no row before it at the top', () => {
        applyStageSnapshot({
            stages: [
                {key: 'first', label: 'First', state: 'active', done: null, total: null, note: ''},
                {key: 'reconcile', label: 'Files', state: 'done', done: null, total: null, note: ''},
                {key: 'mediainfo', label: 'MediaInfo', state: 'pending', done: null, total: null, note: ''},
                {key: 'plex', label: 'Plex', state: 'pending', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        const keys = Array.from(document.querySelectorAll('[data-stage-key]')).map((el) => el.getAttribute('data-stage-key'));
        expect(keys).toEqual(['first', 'reconcile', 'mediainfo', 'plex']);
    });

    it('reveals the tail only when there is work belonging to no stage', () => {
        const tail = document.querySelector('[data-stage-tail]');
        expect(tail?.hasAttribute('hidden')).toBe(true);

        applyStageSnapshot({stages: [], tail: 'reconciling metadata — 42/173'});
        expect(tail?.hasAttribute('hidden')).toBe(false);
        expect(document.querySelector('[data-stage-tail-text]')?.textContent).toBe('reconciling metadata — 42/173');

        applyStageSnapshot({stages: [], tail: ''});
        expect(tail?.hasAttribute('hidden')).toBe(true);
    });
});

/**
 * The panel opened BEFORE the run published a checklist.
 *
 * The monitor is offered for every job now, so this is an ordinary way to arrive: the
 * server had nothing to render, so the first paint is the "waiting for the task to report
 * its stages" line and an empty list. Patching by key alone then updated nothing forever,
 * and removed the waiting line on its way past, so the panel announced a checklist was
 * coming and then went blank.
 */
describe('applyStageSnapshot() on a panel that rendered no rows', () => {
    /** @type {HTMLElement} */
    let modal;

    beforeEach(() => {
        modal = renderModal([]);
        const loading = document.createElement('div');
        loading.id = 'tms-loading';
        loading.textContent = 'Waiting for the task to report its stages…';
        modal.appendChild(loading);
    });

    afterEach(() => {
        stopTaskStageMonitor();
        modal.remove();
    });

    it('builds the rows from the first payload that carries a checklist', () => {
        expect(document.querySelectorAll('.tms-stage').length).toBe(0);

        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'active', done: 120, total: 4000, note: ''},
                {key: 'mediainfo', label: 'MediaInfo', state: 'pending', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        const keys = [...document.querySelectorAll('.tms-stage')].map((el) => el.dataset.stageKey);
        expect(keys).toEqual(['reconcile', 'mediainfo']);
        expect(row('reconcile')?.className).toContain('is-active');
        expect(row('reconcile')?.querySelector('[data-stage-count]')?.textContent).toBe('120 / 4,000');
        expect(row('mediainfo')?.querySelector('.tms-stage-label')?.textContent).toBe('MediaInfo');
        expect(row('mediainfo')?.querySelector('[data-stage-count]')).not.toBeNull();
        // The waiting line only goes once there is something to replace it with.
        expect(document.getElementById('tms-loading')).toBeNull();
    });

    it('patches in place afterwards instead of rebuilding the list', () => {
        const stages = [
            {key: 'reconcile', label: 'Files', state: 'active', done: 1, total: 9, note: ''},
            {key: 'mediainfo', label: 'MediaInfo', state: 'pending', done: null, total: null, note: ''},
        ];
        applyStageSnapshot({stages, tail: ''});
        const first = row('reconcile');

        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'done', done: 9, total: 9, note: ''},
                {key: 'mediainfo', label: 'MediaInfo', state: 'active', done: 2, total: 40, note: ''},
            ],
            tail: '',
        });

        expect(document.querySelectorAll('.tms-stage').length).toBe(2);
        expect(row('reconcile')).toBe(first);
        expect(row('reconcile')?.className).toContain('is-done');
        expect(row('mediainfo')?.querySelector('[data-stage-count]')?.textContent).toBe('2 / 40');
    });

    /**
     * A scan plans Radarr from its scope before it walks the files, and drops the step once the
     * walk finds no movie folder in it. A panel opened at the scan's start kept the row as
     * waiting to the end, while the scan's own stored checklist no longer had it.
     */
    it('removes a row the checklist no longer names', () => {
        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'active', done: 1, total: 9, note: ''},
                {key: 'radarr', label: 'Radarr', state: 'pending', done: null, total: null, note: ''},
                {key: 'sonarr', label: 'Sonarr', state: 'pending', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'done', done: 9, total: 9, note: ''},
                {key: 'sonarr', label: 'Sonarr', state: 'active', done: 2, total: 40, note: ''},
            ],
            tail: '',
        });

        const keys = [...document.querySelectorAll('.tms-stage')].map((el) => el.dataset.stageKey);
        expect(keys).toEqual(['reconcile', 'sonarr']);
    });

    it('keeps every row for a payload with no stages', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: 1, total: 9, note: ''}],
            tail: '',
        });

        applyStageSnapshot({stages: [], tail: 'merging metadata'});

        expect(document.querySelectorAll('.tms-stage').length).toBe(1);
    });

    it('leaves the waiting line alone for a payload with no stages', () => {
        applyStageSnapshot({stages: [], tail: 'merging metadata'});

        expect(document.querySelectorAll('.tms-stage').length).toBe(0);
        expect(document.getElementById('tms-loading')).not.toBeNull();
    });

    it('renders a stage label as text, never as markup', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: '<img src=x onerror=alert(1)>', state: 'active', done: null, total: null, note: ''}],
            tail: '',
        });

        const label = row('reconcile')?.querySelector('.tms-stage-label');
        expect(label?.querySelector('img')).toBeNull();
        expect(label?.textContent).toBe('<img src=x onerror=alert(1)>');
    });
});

describe('initTaskStageMonitor()', () => {
    /** @type {HTMLElement} */
    let modal;

    beforeEach(() => {
        modal = renderModal([{key: 'reconcile', state: 'pending'}]);
    });

    afterEach(() => {
        stopTaskStageMonitor();
        modal.remove();
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    /** @param {object} payload */
    function pushProgress(payload) {
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify(payload)}));
    }

    it('refreshes stage snapshots only while push is unavailable and the run is active', () => {
        vi.useFakeTimers();
        const live = vi.spyOn(mercure, 'isMercureLive').mockReturnValue(false);
        const footer = document.createElement('div');
        footer.id = 'task-monitor-footer';
        modal.appendChild(footer);
        const refresh = vi.fn();
        footer.addEventListener('task-monitor-footer-refresh', refresh);
        initTaskStageMonitor(42, '');
        vi.advanceTimersByTime(5000);
        expect(refresh).toHaveBeenCalledTimes(1);
        live.mockReturnValue(true);
        vi.advanceTimersByTime(5000);
        expect(refresh).toHaveBeenCalledTimes(1);
        pushProgress({task_job_id: 42, status: 'completed', percent: 100});
        live.mockReturnValue(false);
        vi.advanceTimersByTime(5000);
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it('replaces an empty waiting message when the run fails without a checklist', () => {
        const loading = document.createElement('div');
        loading.id = 'tms-loading';
        loading.setAttribute('data-empty-failed', 'The task failed before reporting any stages.');
        loading.innerHTML = '<i class="spinner"></i><span>Queued.</span>';
        modal.appendChild(loading);
        initTaskStageMonitor(42, '');
        pushProgress({task_job_id: 42, status: 'failed', percent: 0, stages: {stages: [], tail: 'Still working'}});
        expect(loading.textContent).toBe('The task failed before reporting any stages.');
        expect(loading.querySelector('.spinner')).toBeNull();
        expect(modal.querySelector('[data-stage-tail]').hidden).toBe(true);
    });

    it('shows what a run without a checklist says, live and at its end', () => {
        const loading = document.createElement('div');
        loading.id = 'tms-loading';
        loading.setAttribute('data-empty-canceled', 'The task was canceled before reporting any stages.');
        loading.innerHTML = '<i class="spinner"></i><span>The task has not reported any stages yet.</span>';
        modal.appendChild(loading);
        initTaskStageMonitor(42, '');

        pushProgress({task_job_id: 42, status: 'running', percent: 20, message: 'Creating database backup.'});
        expect(loading.textContent).toBe('Creating database backup.');
        pushProgress({task_job_id: 42, status: 'completed', percent: 100, message: 'Backed up 2 databases.'});
        expect(loading.textContent).toBe('Backed up 2 databases.');
        pushProgress({task_job_id: 42, status: 'canceled', percent: 20, message: ''});
        expect(loading.textContent).toBe('The task was canceled before reporting any stages.');
    });

    // The cancel's event carries the last line the run wrote, such as how far a purge got.
    it('keeps how far a run without a checklist got once it is canceled', () => {
        const loading = document.createElement('div');
        loading.id = 'tms-loading';
        loading.setAttribute('data-empty-canceled', 'The task was canceled before reporting any stages.');
        loading.innerHTML = '<i class="spinner"></i><span>Removed 140,000 of 193,044 files.</span>';
        modal.appendChild(loading);
        initTaskStageMonitor(42, '');

        pushProgress({task_job_id: 42, status: 'canceled', percent: 83, message: 'Removed 190,000 of 193,044 files.'});

        expect(loading.textContent).toBe('Removed 190,000 of 193,044 files.');
        expect(loading.querySelector('.spinner')).toBeNull();
    });

    it('patches rows from a live progress event', () => {
        initTaskStageMonitor(42, '');

        pushProgress({
            task_job_id: 42,
            status: 'running',
            percent: 37,
            // Top level, not nested under `extra`. TaskProgressEvent::toArray()
            // array_merges the extra bag into the payload.
            stages: {stages: [{key: 'reconcile', label: 'Files', state: 'active', done: 5, total: 10, note: ''}], tail: ''},
        });

        expect(row('reconcile')?.classList.contains('is-active')).toBe(true);
        expect(row('reconcile')?.querySelector('[data-stage-count]')?.textContent).toBe('5 / 10');
        expect(document.querySelector('[data-stage-percent]')?.textContent).toBe('37%');
    });

    it('ignores events for a different job', () => {
        initTaskStageMonitor(42, '');

        pushProgress({
            task_job_id: 99,
            status: 'running',
            percent: 90,
            stages: {stages: [{key: 'reconcile', label: 'Files', state: 'done', done: null, total: null, note: ''}], tail: ''},
        });

        expect(row('reconcile')?.classList.contains('is-pending')).toBe(true);
        expect(document.querySelector('[data-stage-percent]')?.textContent).toBe('0%');
    });

    it('accepts object and JSON progress frames', () => {
        initTaskStageMonitor(42, '');
        const payload = {task_job_id: 42, status: 'running', percent: 37};
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: payload}));
        expect(document.querySelector('[data-stage-percent]')?.textContent).toBe('37%');
        pushProgress(payload);
        expect(document.querySelector('[data-stage-percent]')?.textContent).toBe('37%');
    });

    it('survives a malformed frame', () => {
        initTaskStageMonitor(42, '');

        expect(() => window.dispatchEvent(new CustomEvent('task-progress-event', {detail: 'not json'}))).not.toThrow();
    });

    it('stops listening once the modal is gone', () => {
        initTaskStageMonitor(42, '');
        modal.remove();

        // Should tear itself down rather than throwing at a detached DOM.
        expect(() => pushProgress({task_job_id: 42, status: 'running', percent: 50})).not.toThrow();

        document.body.appendChild(modal);
        pushProgress({
            task_job_id: 42,
            status: 'running',
            percent: 80,
            stages: {stages: [{key: 'reconcile', label: 'Files', state: 'active', done: 8, total: 10, note: ''}], tail: ''},
        });
        expect(document.querySelector('[data-stage-percent]')?.textContent).toBe('0%');
    });
});

/**
 * A run that is over has nothing working in it.
 *
 * A stored checklist can legitimately still name a stage active on a finished job. That
 * is where the run stopped, and drawing it literally is what left jobs spinning "working…"
 * forever, hours after they ended. The rows keep saying WHERE it stopped; they stop
 * claiming it is still happening. Mirrors the server-rendered first paint in
 * task-monitor-stages-modal.php, which stamps the same `data-run-over` flag.
 */
describe('a checklist for a run that has ended', () => {
    /** @type {HTMLElement} */
    let modal;

    beforeEach(() => {
        modal = renderModal([
            {key: 'reconcile', state: 'pending'},
            {key: 'mediainfo', state: 'pending'},
        ]);
    });

    afterEach(() => {
        stopTaskStageMonitor();
        modal.remove();
    });

    it('draws an active stage as stopped rather than spinning', () => {
        modal.dataset.runOver = '1';

        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: ''},
                {key: 'mediainfo', label: 'MediaInfo', state: 'pending', done: null, total: null, note: ''},
            ],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('[data-stage-icon]')?.className).not.toContain('fa-spin');
        expect(row('reconcile')?.querySelector('[data-stage-icon]')?.className).toContain('fa-circle-stop');
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('stopped');
        expect(row('mediainfo')?.querySelector('[data-stage-state]')?.textContent).toBe('not reached');
    });

    it('keeps the counter that says how far the run got', () => {
        // "924 / 942 · reading full metadata" is the useful half of the record.
        modal.dataset.runOver = '1';

        applyStageSnapshot({
            stages: [{key: 'mediainfo', label: 'MediaInfo', state: 'active', done: 924, total: 942, note: ''}],
            tail: '',
        });

        expect(row('mediainfo')?.querySelector('[data-stage-count]')?.textContent).toBe('924 / 942');
    });

    it('freezes the rows when a terminal event arrives with no checklist of its own', () => {
        // A producer that has torn its live state down reports "no news" on the terminal
        // emit. Deliberately, so a finished checklist is not overwritten by an empty one.
        // Without a freeze the panel would keep spinning the rows it already had.
        initTaskStageMonitor(42, '');
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({
                task_job_id: 42,
                status: 'running',
                percent: 61,
                stages: {stages: [{key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: ''}], tail: ''},
            }),
        }));
        expect(row('reconcile')?.querySelector('[data-stage-icon]')?.className).toContain('fa-spin');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'completed', percent: 100}),
        }));

        expect(modal.dataset.runOver).toBe('1');
        expect(row('reconcile')?.querySelector('[data-stage-icon]')?.className).not.toContain('fa-spin');
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('stopped');
    });

    it('says failed on the row where a failed run stopped', () => {
        initTaskStageMonitor(42, '');
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({
                task_job_id: 42,
                status: 'running',
                percent: 61,
                stages: {stages: [
                    {key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: ''},
                    {key: 'mediainfo', label: 'MediaInfo', state: 'pending', done: null, total: null, note: ''},
                ], tail: ''},
            }),
        }));
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'failed', percent: 61}),
        }));

        expect(modal.dataset.runFailed).toBe('1');
        expect(modal.dataset.runErrors).toBe('0');
        expect(row('reconcile')?.querySelector('[data-stage-state]')?.textContent).toBe('failed');
        expect(row('mediainfo')?.querySelector('[data-stage-state]')?.textContent).toBe('not reached');

        // A run that completed with errors may have done none of its work, so its full Progress
        // bar takes the color of its status rather than reading as success.
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'completed_with_errors', percent: 100}),
        }));
        expect(modal.dataset.runErrors).toBe('1');
        expect(modal.dataset.runFailed).toBe('0');
    });
});

/**
 * How long each step took. The column that gives every row a right-hand edge.
 *
 * Mirrors App\Core\Progress\Stage::elapsedLabel(), which paints the same list
 * server-side on first load. The two must agree: if they did not, a duration would
 * reformat itself the instant the first live event arrived, implying the number had
 * changed when only the code printing it did.
 */
describe('elapsedLabel()', () => {
    it('scales the unit with the magnitude', () => {
        expect(elapsedLabel(400)).toBe('<1s');
        expect(elapsedLabel(1000)).toBe('1s');
        expect(elapsedLabel(42000)).toBe('42s');
        expect(elapsedLabel(60000)).toBe('1m 0s');
        expect(elapsedLabel(192000)).toBe('3m 12s');
        expect(elapsedLabel(3600000)).toBe('1h 00m');
        expect(elapsedLabel(3840000)).toBe('1h 04m');
    });

    /**
     * `0s` is reserved for nothing. A step that finished inside one tick says `<1s`; a
     * step nobody timed says nothing at all. Opposite claims that must not share a
     * rendering.
     */
    it('says nothing for a step that was never timed', () => {
        expect(elapsedLabel(null)).toBe('');
        expect(elapsedLabel(undefined)).toBe('');
        expect(elapsedLabel('')).toBe('');
        expect(elapsedLabel('not a number')).toBe('');
        expect(elapsedLabel(0)).toBe('<1s');
    });
});

describe('applyStageSnapshot() durations', () => {
    /** @type {HTMLElement} */
    let modal;

    beforeEach(() => {
        modal = renderModal([
            {key: 'reconcile', state: 'pending'},
            {key: 'mediainfo', state: 'pending'},
        ]);
    });

    afterEach(() => {
        stopTaskStageMonitor();
        modal.remove();
    });

    it('writes each row its own duration', () => {
        applyStageSnapshot({
            stages: [
                {key: 'reconcile', label: 'Files', state: 'done', done: null, total: null, note: '', elapsed_ms: 192000},
                {key: 'mediainfo', label: 'MediaInfo', state: 'active', done: 3, total: 9, note: '', elapsed_ms: 8000},
            ],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('[data-stage-elapsed]')?.textContent).toBe('3m 12s');
        expect(row('mediainfo')?.querySelector('[data-stage-elapsed]')?.textContent).toBe('8s');
    });

    /**
     * A producer that stops reporting a duration is saying the row no longer has one. A
     * stale figure left in place would be read as belonging to whatever the row says now.
     */
    it('clears a duration the payload no longer carries', () => {
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: '', elapsed_ms: 5000}],
            tail: '',
        });
        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: ''}],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('[data-stage-elapsed]')?.textContent).toBe('');
    });

    /**
     * The rows this module BUILDS. The panel opened before its run published a
     * checklist. Need the cell too. It is a grid track; one that appeared only once a
     * duration existed would shift the two columns beside it under a reader mid-scan.
     */
    it('gives a row it builds itself the same duration cell', () => {
        modal.remove();
        modal = renderModal([]);

        applyStageSnapshot({
            stages: [{key: 'reconcile', label: 'Files', state: 'active', done: null, total: null, note: '', elapsed_ms: 61000}],
            tail: '',
        });

        expect(row('reconcile')?.querySelector('[data-stage-elapsed]')?.textContent).toBe('1m 1s');
    });
});
