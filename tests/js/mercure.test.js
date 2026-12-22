/**
 * Tests the page's live-update hook in mercure.js.
 *
 * Mirrors: web/assets/js/app/mercure.js
 *
 * The connection itself is not here. app/mercure-stream attaches the tab to
 * app/mercure-worker, which holds the browser's one socket, so this module registers
 * listeners and names topics and opens nothing. The reconnect, the backoff and the topic
 * union belong to the worker and are tested in mercure-worker.test.js.
 *
 * What is left for this file is the wiring: each event name the server publishes reaches the
 * DOM handler that acts on it, through a fake worker port rather than a fake EventSource.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {fixtureRowGrid, resetFixtureRowGrid} from './support/fixture-row-grid.js';

vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => fixtureRowGrid()}));
import {activeTaskCountMayHaveChanged, initMercureHook} from 'app/mercure';
import {resetMercureStreamForTests} from 'app/mercure-stream';
import {appState} from 'app/state';
import {FakeSharedWorker, installFakeSharedWorker, lastPort} from './support/fake-mercure-worker.js';
import {installTaskKeys, TASK_KEYS} from './support/task-keys-fixture.js';

describe('initMercureHook() attaches to the browser\'s connection', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('opens exactly one worker on init, and no socket of its own', () => {
        initMercureHook();

        expect(FakeSharedWorker.instances).toHaveLength(1);
        expect(lastPort().sentOfKind('hello')).toHaveLength(1);
    });

    it('names the page\'s topic to the worker', () => {
        initMercureHook();

        expect(lastPort().sentOfKind('hello')[0].topics).toEqual(['x']);
    });

    it('forwards an unnamed frame onto the window for the rest of the app', () => {
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        window.addEventListener('task-progress-event', record);
        try {
            lastPort().deliver('message', '{"task_key":"t1","status":"running"}');
        } finally {
            window.removeEventListener('task-progress-event', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0]).toBe('{"task_key":"t1","status":"running"}');
    });

    it('opens no worker while the debug flag disables live updates', () => {
        appState.debugDisableMercure = true;

        initMercureHook();

        expect(FakeSharedWorker.instances).toHaveLength(0);
    });

    it('registers one forwarder per event name, so a second init cannot double a frame', () => {
        // initApp() calls this once per page load today, which was measured rather than
        // assumed. What this locks is what happens when it does not: every handler the
        // hook registers is a closure built by that call, and the stream keeps its
        // handlers in a Set per event name, which has no way to recognize the previous
        // call's closure as the same listener. Registering again therefore has to withdraw
        // the previous set, or one page would act on every live update twice.
        initMercureHook();
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        window.addEventListener('task-progress-event', record);
        try {
            lastPort().deliver('message', '{"task_key":"t1","status":"running"}');
        } finally {
            window.removeEventListener('task-progress-event', record);
        }

        expect(seen).toHaveLength(1);
    });

    it('keeps the named handlers single too, so nothing refetches twice', () => {
        // The same closure problem on a named event. title.tags.changed is the one with
        // teeth: its handler refetches the table and every visible tag strip through
        // htmx.ajax, so a second registration is a second round of requests per push.
        window.mediaUiBootstrap.mercure.events = {TITLE_TAGS_CHANGED: 'title.tags.changed'};
        initMercureHook();
        initMercureHook();
        const refreshed = vi.fn();
        document.body.addEventListener('titleTagsChanged', refreshed);
        try {
            lastPort().deliver('title.tags.changed', '{"media_title_ids":[7],"catalog_changed":false}');
        } finally {
            document.body.removeEventListener('titleTagsChanged', refreshed);
        }

        expect(refreshed).toHaveBeenCalledOnce();
    });
});

describe('active task count transitions', () => {
    it('refreshes for entry and exit but not progress within the working states', () => {
        expect(activeTaskCountMayHaveChanged({task_job_id: 91001, status: 'queued'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91001, status: 'starting'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91001, status: 'running'})).toBe(false);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91001, status: 'running', percent: 42})).toBe(false);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91001, status: 'completed'})).toBe(true);
    });

    // The count leaves out a run that waits for its start time, so a run that goes back to the
    // queue to wait, or starts after waiting, may change it. A second queued event of a run that
    // went back to the queue moves its start, such as a series read that falls due sooner, which
    // may change both the count and when the count reads itself again, and only the server can tell.
    it('refreshes when a run moves into or out of the queue, and on every queued event', () => {
        expect(activeTaskCountMayHaveChanged({task_job_id: 91003, status: 'running'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91003, status: 'queued'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91003, status: 'queued'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91003, status: 'starting'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91003, status: 'running'})).toBe(false);
    });

    it('refreshes conservatively when an event carries no job id', () => {
        expect(activeTaskCountMayHaveChanged({status: 'running'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({status: 'completed'})).toBe(true);
        expect(activeTaskCountMayHaveChanged({task_job_id: 91002})).toBe(false);
    });
});

describe('events.flushed → events-flushed-event', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {EVENTS_FLUSHED: 'events.flushed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('forwards a named EVENTS_FLUSHED event as events-flushed-event', () => {
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        window.addEventListener('events-flushed-event', record);
        try {
            lastPort().deliver(
                'events.flushed',
                '{"event_type":"events.flushed","rows":[{"message":"Scan complete."}]}',
            );
        } finally {
            window.removeEventListener('events-flushed-event', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].event_type).toBe('events.flushed');
        expect(seen[0].rows).toHaveLength(1);
        expect(seen[0].rows[0].message).toBe('Scan complete.');
    });
});

describe('subtitles.new.changed and subtitle.arrived → the New Subtitles link, page, and toast', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {NEW_SUBTITLES_CHANGED: 'subtitles.new.changed', SUBTITLE_ARRIVED: 'subtitle.arrived', SUBTITLE_REQUEST_FAILED: 'subtitle.request.failed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('raises new-subtitles-changed on the body with the count that waits', () => {
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        document.body.addEventListener('new-subtitles-changed', record);
        try {
            lastPort().deliver('subtitles.new.changed', '{"version":1,"event_type":"subtitles.new.changed","count":4}');
        } finally {
            document.body.removeEventListener('new-subtitles-changed', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].count).toBe(4);
    });

    it('raises subtitle-downloads-read on the body with the rows the background read', () => {
        window.mediaUiBootstrap.mercure.events.SUBTITLE_DOWNLOADS_READ = 'subtitles.downloads.read';
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        document.body.addEventListener('subtitle-downloads-read', record);
        try {
            lastPort().deliver('subtitles.downloads.read', '{"version":1,"event_type":"subtitles.downloads.read","rows":[7,9]}');
        } finally {
            document.body.removeEventListener('subtitle-downloads-read', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].rows).toEqual([7, 9]);
    });

    it('raises new-subtitles-read on the body with the rows Read New Subtitles read', () => {
        window.mediaUiBootstrap.mercure.events.NEW_SUBTITLES_READ = 'subtitles.new.read';
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        document.body.addEventListener('new-subtitles-read', record);
        try {
            lastPort().deliver('subtitles.new.read', '{"version":1,"event_type":"subtitles.new.read","rows":[4,8]}');
        } finally {
            document.body.removeEventListener('new-subtitles-read', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].rows).toEqual([4, 8]);
    });

    it('raises subtitle-request-failed on the body with why a request to the subtitle manager failed', () => {
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        document.body.addEventListener('subtitle-request-failed', record);
        try {
            lastPort().deliver('subtitle.request.failed', '{"version":1,"event_type":"subtitle.request.failed","id":"f1","message":"Bazarr did not take the sync."}');
        } finally {
            document.body.removeEventListener('subtitle-request-failed', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].message).toBe('Bazarr did not take the sync.');
    });

    it('raises subtitle-arrived on the body with the toast of a Bazarr download', () => {
        initMercureHook();
        const seen = [];
        const record = (event) => seen.push(/** @type {CustomEvent} */ (event).detail);
        document.body.addEventListener('subtitle-arrived', record);
        try {
            lastPort().deliver('subtitle.arrived', '{"version":1,"event_type":"subtitle.arrived","id":"a1","message":"Bazarr downloaded English subtitles for Show.","review_url":"/new-subtitles?review=7","list_url":"/new-subtitles"}');
        } finally {
            document.body.removeEventListener('subtitle-arrived', record);
        }

        expect(seen).toHaveLength(1);
        expect(seen[0].review_url).toBe('/new-subtitles?review=7');
    });
});

describe('topbar.pages.changed → the top bar fetches its pages again', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {TOPBAR_PAGES_CHANGED: 'topbar.pages.changed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('raises topbar-pages-changed on the body when another tab turned a feature on or off', () => {
        initMercureHook();
        let seen = 0;
        const record = () => { seen += 1; };
        document.body.addEventListener('topbar-pages-changed', record);
        try {
            lastPort().deliver('topbar.pages.changed', '{"version":1,"event_type":"topbar.pages.changed"}');
        } finally {
            document.body.removeEventListener('topbar-pages-changed', record);
        }

        expect(seen).toBe(1);
    });
});

describe('connections.changed → a page that says what work needs reads it again', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {CONNECTIONS_CHANGED: 'connections.changed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('raises connections-changed on the body when a connection was saved in any tab', () => {
        initMercureHook();
        let seen = 0;
        const record = () => { seen += 1; };
        document.body.addEventListener('connections-changed', record);
        try {
            lastPort().deliver('connections.changed', '{"version":1,"event_type":"connections.changed"}');
        } finally {
            document.body.removeEventListener('connections-changed', record);
        }

        expect(seen).toBe(1);
    });
});

describe('health.changed → the Status page and the count in the top bar read Health again', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {HEALTH_CHANGED: 'health.changed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('raises health-changed on the body when a check of the connection monitor changed what Status shows', () => {
        initMercureHook();
        let seen = 0;
        const record = () => { seen += 1; };
        document.body.addEventListener('health-changed', record);
        try {
            lastPort().deliver('health.changed', '{"version":1,"event_type":"health.changed"}');
        } finally {
            document.body.removeEventListener('health-changed', record);
        }

        expect(seen).toBe(1);
    });
});

describe('provider.matches.changed → the counts of Metadata Matches follow a decision made in another tab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {PROVIDER_MATCHES_CHANGED: 'provider.matches.changed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    it('raises provider-matches-changed on the body, which the top bar, the overview, and a view follow', () => {
        initMercureHook();
        let seen = 0;
        const record = () => { seen += 1; };
        document.body.addEventListener('provider-matches-changed', record);
        try {
            lastPort().deliver('provider.matches.changed', '{"version":1,"event_type":"provider.matches.changed"}');
        } finally {
            document.body.removeEventListener('provider-matches-changed', record);
        }

        expect(seen).toBe(1);
    });

    it('carries the titles the decision took off their views, so another tab takes their cards away', () => {
        initMercureHook();
        const details = [];
        const record = (event) => { details.push(event.detail); };
        document.body.addEventListener('provider-matches-changed', record);
        try {
            lastPort().deliver('provider.matches.changed', '{"version":1,"event_type":"provider.matches.changed","title_ids":[7,12]}');
            lastPort().deliver('provider.matches.changed', '{"version":1,"event_type":"provider.matches.changed"}');
            lastPort().deliver('provider.matches.changed', '{"version":1,"event_type":"provider.matches.changed","title_ids":[7],"redraw":true}');
            lastPort().deliver('provider.matches.changed', '{"version":1,"event_type":"provider.matches.changed","title_ids":[7],"redraw":true,"applying":true}');
        } finally {
            document.body.removeEventListener('provider-matches-changed', record);
        }

        // A run of Set Episode Order in Plex asks that a view showing one of its series be drawn again,
        // and while the server applies the order, that the tab which started the run draw it too.
        expect(details).toEqual([
            {titleIds: [7, 12], redraw: false, applying: false, serverReads: false, runId: 0},
            {titleIds: [], redraw: false, applying: false, serverReads: false, runId: 0},
            {titleIds: [7], redraw: true, applying: false, serverReads: false, runId: 0},
            {titleIds: [7], redraw: true, applying: true, serverReads: false, runId: 0},
        ]);
    });
});

describe('an Accept run that ends → Staged files refresh', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {TASK_PROGRESS: 'task.progress'}, topics: {}},
        };
        installFakeSharedWorker();
        installTaskKeys();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
    });

    /** @param {string} taskKey @param {number} jobId @param {string} status */
    function pushProgress(taskKey, jobId, status) {
        lastPort().deliver('task.progress', JSON.stringify({task_key: taskKey, task_job_id: jobId, status}));
    }

    // The page renders a row an unfinished Accept run covers as being accepted. A run that
    // fails deletes no staged row, so nothing else would tell the page the row is free again.
    it('refreshes the page when an Accept run finishes, even one that failed', () => {
        initMercureHook();
        const refreshes = vi.fn();
        document.body.addEventListener('staged-outputs-changed', refreshes);
        try {
            pushProgress(TASK_KEYS.acceptStaged, 9101, 'running');
            refreshes.mockClear();
            pushProgress(TASK_KEYS.acceptStaged, 9101, 'running');
            expect(refreshes).not.toHaveBeenCalled();

            pushProgress(TASK_KEYS.acceptStaged, 9101, 'failed');
            expect(refreshes).toHaveBeenCalledOnce();

            pushProgress('4c0462e8', 9102, 'running');
            pushProgress('4c0462e8', 9102, 'completed');
            expect(refreshes).toHaveBeenCalledOnce();
        } finally {
            document.body.removeEventListener('staged-outputs-changed', refreshes);
        }
    });
});

describe('staged.outputs.changed → at most one read a second', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        window.mediaUiBootstrap = {
            mercure: {events: {STAGED_OUTPUTS_CHANGED: 'staged.outputs.changed'}, topics: {}},
        };
        installFakeSharedWorker();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
        Object.defineProperty(document, 'hidden', {configurable: true, get: () => false});
    });

    /** @param {number} count */
    function pushStaged(count) {
        lastPort().deliver('staged.outputs.changed', JSON.stringify({version: 1, event_type: 'staged.outputs.changed', count}));
    }

    /**
     * A run that stages four files a second for three seconds tells the page each time, and the page
     * hears it once at once, then at most once a second while the messages keep coming, and once
     * more with the last count when they stop, so a long fast run never leaves the list as it was.
     */
    it('passes the first message on at once, then at most one a second, and the last one when they stop', () => {
        initMercureHook();
        /** @type {Array<[number, number]>} */
        const heard = [];
        const start = Date.now();
        const record = (/** @type {Event} */ event) => heard.push([Date.now() - start, /** @type {CustomEvent} */ (event).detail?.count]);
        document.body.addEventListener('staged-outputs-changed', record);
        try {
            for (let count = 1; count <= 12; count++) {
                pushStaged(count);
                vi.advanceTimersByTime(250);
            }
            vi.advanceTimersByTime(5000);
        } finally {
            document.body.removeEventListener('staged-outputs-changed', record);
        }

        expect(heard).toEqual([[0, 1], [1000, 4], [2000, 8], [3000, 12]]);
    });

    /**
     * While the person scrolls or types, a message waits until half a second after the last wheel
     * turn, scroll, or key, because drawing a long list then would hold up what the person does,
     * and the once-a-second rule and the message after the run still hold.
     */
    it('holds the message while the person scrolls or types and passes it on half a second after', () => {
        initMercureHook();
        /** @type {Array<[number, number]>} */
        const heard = [];
        const start = Date.now();
        const record = (/** @type {Event} */ event) => heard.push([Date.now() - start, /** @type {CustomEvent} */ (event).detail?.count]);
        document.body.addEventListener('staged-outputs-changed', record);
        try {
            // Messages at 0, 250, ... 2750 ms; a wheel turn every 200 ms from 300 to 1500 ms, a key at 2700 ms.
            for (let at = 0, count = 1; at < 6000; at += 50) {
                if (at % 250 === 0 && at < 3000) {
                    pushStaged(count++);
                }
                if (at >= 300 && at <= 1500 && at % 200 === 100) {
                    document.body.dispatchEvent(new WheelEvent('wheel', {deltaY: 60, bubbles: true}));
                }
                if (at === 2700) {
                    document.querySelector('body')?.dispatchEvent(new KeyboardEvent('keydown', {key: 'S', bubbles: true}));
                }
                vi.advanceTimersByTime(50);
            }
        } finally {
            document.body.removeEventListener('staged-outputs-changed', record);
        }

        // The first at once, nothing while the wheel turns until half a second after its last turn at
        // 1500 ms, and the last one, due a second later at 3000 ms, half a second after the key.
        expect(heard).toEqual([[0, 1], [2000, 8], [3200, 12]]);
    });

    /** A message a hidden tab hears waits until the tab is shown, and then it is passed on at once. */
    it('holds what a hidden tab hears until the tab is shown again', () => {
        initMercureHook();
        let hidden = true;
        Object.defineProperty(document, 'hidden', {configurable: true, get: () => hidden});
        const heard = vi.fn();
        document.body.addEventListener('staged-outputs-changed', heard);
        try {
            for (let count = 1; count <= 8; count++) {
                pushStaged(count);
                vi.advanceTimersByTime(500);
            }
            expect(heard).not.toHaveBeenCalled();

            hidden = false;
            document.dispatchEvent(new Event('visibilitychange'));
            expect(heard).toHaveBeenCalledOnce();
            expect(heard.mock.calls[0][0].detail.count).toBe(8);

            vi.advanceTimersByTime(5000);
            expect(heard).toHaveBeenCalledOnce();
        } finally {
            document.body.removeEventListener('staged-outputs-changed', heard);
        }
    });

    /** @param {number} count @param {number[]|undefined} ids */
    function pushStagedRows(count, ids) {
        lastPort().deliver('staged.outputs.changed', JSON.stringify({version: 1, event_type: 'staged.outputs.changed', count, ...(ids ? {ids} : {})}));
    }

    /**
     * The messages a second holds back pass on every row they named, so the page reads each of
     * them, and one message that named no rows makes the event name none, so the page reads its
     * whole list.
     */
    it('passes on every row the messages it held named, or none when one of them named none', () => {
        initMercureHook();
        /** @type {Array<unknown>} */
        const heard = [];
        const record = (/** @type {Event} */ event) => heard.push(/** @type {CustomEvent} */ (event).detail?.ids);
        document.body.addEventListener('staged-outputs-changed', record);
        try {
            pushStagedRows(1, [11]);
            pushStagedRows(2, [12]);
            pushStagedRows(3, [13, 12]);
            vi.advanceTimersByTime(1000);
            pushStagedRows(4, [14]);
            pushStagedRows(5, undefined);
            pushStagedRows(6, [16]);
            vi.advanceTimersByTime(1000);
        } finally {
            document.body.removeEventListener('staged-outputs-changed', record);
        }

        expect(heard).toEqual([[11], [12, 13], undefined]);
    });

    /** A tab that was hidden reads its whole list when it is shown, whatever the messages named. */
    it('passes on no rows to a tab shown again, so it reads its whole list', () => {
        initMercureHook();
        let hidden = true;
        Object.defineProperty(document, 'hidden', {configurable: true, get: () => hidden});
        const heard = vi.fn();
        document.body.addEventListener('staged-outputs-changed', heard);
        try {
            pushStagedRows(1, [21]);
            hidden = false;
            document.dispatchEvent(new Event('visibilitychange'));
        } finally {
            document.body.removeEventListener('staged-outputs-changed', heard);
        }

        expect(heard).toHaveBeenCalledOnce();
        expect(heard.mock.calls[0][0].detail.count).toBe(1);
        expect(heard.mock.calls[0][0].detail.ids).toBeUndefined();
    });
});

describe('task.jobs.mutated → dashboard refresh in a non-acting tab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
        appState._taskDashboardRegionRefreshTimer = null;
        window.htmx = {trigger: vi.fn()};
        // Event names come from the server-injected bootstrap, not a JS literal.
        window.mediaUiBootstrap = {
            mercure: {events: {TASK_JOBS_MUTATED: 'task.jobs.mutated'}, topics: {}},
        };
        installFakeSharedWorker();
        // The settled dashboard: only the two result regions declare
        // hx-trigger="refresh"; the container carries no htmx attributes.
        document.body.innerHTML = `
            <div id="task-activity-content">
                <div id="td-active-results" hx-get="/partials/task-dashboard/active" hx-trigger="refresh"></div>
                <div id="td-history-results" hx-get="/partials/task-dashboard/history" hx-trigger="refresh"></div>
            </div>`;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        appState._taskDashboardRegionRefreshTimer = null;
        delete window.mediaUiBootstrap;
        document.body.innerHTML = '';
    });

    /**
     * Deliver a job-list mutation push on the browser's connection.
     * @param {string} data
     */
    function pushJobsMutated(data) {
        lastPort().deliver('task.jobs.mutated', data);
    }

    it('reloads both dashboard regions when jobs are bulk-deleted elsewhere', () => {
        // Regression: bulkDelete published a task.progress event carrying
        // task_job_id=0 and status='deleted'. Every dashboard consumer keys off
        // a real job id (jobId < 1 is rejected) and 'deleted' is not a job
        // status, so the broadcast was dropped by every tab. Only the acting
        // tab, which refreshes itself directly, ever updated. A second open tab
        // kept showing rows whose jobs no longer existed.
        initMercureHook();
        const history = document.getElementById('td-history-results');
        const active = document.getElementById('td-active-results');

        pushJobsMutated('{"event_type":"task.jobs.mutated","action":"deleted","job_count":2}');

        expect(window.htmx.trigger).toHaveBeenCalledWith(history, 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(active, 'refresh');
    });

    it('reloads both dashboard regions when statuses are bulk-set elsewhere', () => {
        initMercureHook();
        const history = document.getElementById('td-history-results');
        const active = document.getElementById('td-active-results');
        const countRefreshes = vi.fn();
        document.body.addEventListener('active-task-count-changed', countRefreshes);

        pushJobsMutated('{"event_type":"task.jobs.mutated","action":"status_set","job_count":1,"status":"completed"}');

        expect(window.htmx.trigger).toHaveBeenCalledWith(history, 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(active, 'refresh');
        expect(countRefreshes).toHaveBeenCalledOnce();
    });

    it('reloads both dashboard regions when a matching action reviews runs elsewhere, from the count alone', () => {
        initMercureHook();
        const history = document.getElementById('td-history-results');
        const active = document.getElementById('td-active-results');

        pushJobsMutated('{"event_type":"task.jobs.mutated","action":"reviewed","job_count":48000,"reviewed":true}');

        expect(window.htmx.trigger).toHaveBeenCalledWith(history, 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(active, 'refresh');
    });

    it('never fires at the container, which owns no hx-trigger once the shell has swapped itself away', () => {
        initMercureHook();
        const content = document.getElementById('task-activity-content');

        pushJobsMutated('{"event_type":"task.jobs.mutated","action":"deleted","job_count":1}');

        expect(window.htmx.trigger).not.toHaveBeenCalledWith(content, 'refresh');
    });

    it('no-ops on a page with no dashboard, and ignores a malformed payload', () => {
        initMercureHook();
        pushJobsMutated('not json');
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        document.body.innerHTML = '';
        pushJobsMutated('{"event_type":"task.jobs.mutated","action":"deleted","job_count":1}');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});

describe('library.stats.ready → panel reload', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetMercureStreamForTests();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
        window.htmx = {trigger: vi.fn()};
        // Event names come from the server-injected bootstrap, not a JS literal.
        window.mediaUiBootstrap = {
            mercure: {events: {LIBRARY_STATS_READY: 'library.stats.ready'}, topics: {}},
        };
        installFakeSharedWorker();
        // The shape media-panel-idle.php + library-stats-panel.php actually
        // render: the loader swaps the panel in with hx-swap="innerHTML", so the
        // spinner that declares hx-trigger="libraryStatsReady" is the loader's
        // CHILD.
        document.body.innerHTML = `
            <div id="library-stats-panel-loader"
                 hx-get="/partials/library-panel"
                 hx-trigger="load, libraryChanged from:body">
                <div id="library-stats-watcher"
                     class="library-stats-activity"
                     hx-get="/partials/library-panel"
                     hx-trigger="libraryStatsReady"
                     hx-target="#library-stats-panel-loader"></div>
            </div>`;
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        appState.mercureUrl = null;
        delete window.mediaUiBootstrap;
        document.body.innerHTML = '';
    });

    /** Deliver a library.stats.ready push on the browser's connection. */
    function pushStatsReady() {
        lastPort().deliver('library.stats.ready', '{}');
    }

    it('fires libraryStatsReady at the element that declares it', () => {
        // Regression: the hook fired at #library-stats-panel-loader, the
        // spinner's PARENT. DOM events bubble up, never down, so the only
        // listener never heard it, and the panel deliberately has no polling
        // fallback ("Mercure pushes a reload when stats are ready"), leaving
        // "Analyzing Libraries" spinning until a manual reload.
        initMercureHook();
        const spinner = document.getElementById('library-stats-watcher');
        expect(spinner).not.toBeNull(); // precondition

        pushStatsReady();

        expect(window.htmx.trigger).toHaveBeenCalledWith(spinner, 'libraryStatsReady');
    });

    it('does not fire at the loader, which listens for libraryChanged instead', () => {
        initMercureHook();
        const loader = document.getElementById('library-stats-panel-loader');

        pushStatsReady();

        expect(window.htmx.trigger).not.toHaveBeenCalledWith(loader, 'libraryStatsReady');
    });

    it('reads a rendered panel again when it shows no spinner', () => {
        // Statistics computed while a first scan still walked render as fresh, with no
        // watcher, so the run the scan queues at its end reached nothing: on a lab guest
        // the banner kept 14,530 files beside a table of 60,000.
        document.body.innerHTML = `
            <div id="library-stats-panel-loader">
                <section class="library-stats-panel"></section>
            </div>`;
        initMercureHook();
        const loader = document.getElementById('library-stats-panel-loader');

        pushStatsReady();

        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        expect(window.htmx.trigger).toHaveBeenCalledWith(loader, 'libraryStatsReady');
    });

    it('no-ops when no panel is rendered', () => {
        document.body.innerHTML = '<div id="library-stats-panel-loader"></div>';
        initMercureHook();

        pushStatsReady();

        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});


describe('file.status lane contract', () => {
    beforeEach(() => {
        resetMercureStreamForTests();
        appState.mercureUrl = 'https://hub.example/.well-known/mercure?match=x';
        appState.debugDisableMercure = false;
        window.mediaUiBootstrap = {mercure: {events: {FILE_STATUS: 'file.status', FILE_SCANNING: 'file.scanning'}, topics: {}}};
        installFakeSharedWorker();
    });
    afterEach(() => {
        resetMercureStreamForTests();
        resetFixtureRowGrid();
        appState.mercureUrl = null;
        vi.unstubAllGlobals();
        delete window.mediaUiBootstrap;
    });
    it.each(['updated', 'unchanged', 'deferred'])('applies %s and associates the job', (lane) => {
        document.body.innerHTML = '<table><tr class="media-row" data-row-id="11" data-row-status="queued"><td class="row-lane"></td></tr></table>';
        initMercureHook();
        lastPort().deliver('file.status', JSON.stringify({file_ids: [11], task_job_id: 42, status: 'skipped', lane, reason: 'modified 2 s ago'}));
        const row = document.querySelector('tr');
        expect(row.dataset.rowStatus).toBe(lane);
        expect(row.dataset.taskJobId).toBe('42');
        expect(row.dataset.taskReason).toBe('modified 2 s ago');
    });

    /** Draws a row that shows Extract Audio's result, hands the hub one event, and reads the row. */
    const after = (name, payload) => {
        document.body.innerHTML = '<table><tr class="media-row" data-row-id="11" data-row-status="updated" data-task-job-id="42" data-task-label="Extract Audio"><td class="row-lane"></td></tr></table>';
        initMercureHook();
        lastPort().deliver(name, JSON.stringify(payload));
        const row = document.querySelector('tr');
        return [row.dataset.rowStatus, row.dataset.taskJobId, row.dataset.taskLabel];
    };

    /** A status with no run in it is nobody's result, such as a bulk refresh's was. */
    it('draws no status for an event that names no run', () => {
        expect(after('file.status', {file_ids: [11, 12], status: 'failed', lane: 'failed'})).toEqual(['updated', '42', 'Extract Audio']);
        document.body.innerHTML = '<table><tr class="media-row" data-row-id="12"><td class="row-lane"></td></tr></table>';
        lastPort().deliver('file.status', JSON.stringify({file_ids: [12], status: 'updated', lane: 'updated'}));
        expect(document.querySelector('tr').dataset.rowStatus).toBeUndefined();
    });

    it("gives a scan's failed read to the scan and not to the task that ran before it", () => {
        expect(after('file.status', {file_ids: [11], scan_job_id: '43', status: 'failed', lane: 'failed'})).toEqual(['failed', '43', undefined]);
    });

    it('runs the row of a file the scan reads, and gives the last result back when the scan has none', () => {
        expect(after('file.scanning', {media_file_id: 11, task_job_id: '43'})).toEqual(['scanning', '43', undefined]);
        lastPort().deliver('file.status', JSON.stringify({file_ids: [11], scan_job_id: '43', status: 'idle', lane: 'idle'}));
        const row = document.querySelector('tr');
        expect([row.dataset.rowStatus, row.dataset.taskJobId, row.dataset.taskLabel]).toEqual(['updated', '42', 'Extract Audio']);
    });
});
