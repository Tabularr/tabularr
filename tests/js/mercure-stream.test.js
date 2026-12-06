/**
 * Tests the tab's end of the browser-wide Mercure connection in mercure-stream.js.
 *
 * Mirrors: web/assets/js/app/mercure-stream.js
 *
 * Background: the app is served over plain HTTP, so a browser speaks HTTP/1.1 and holds at
 * most six sockets per origin, and an SSE stream never ends. Measured on this machine, five
 * held streams left a plain fetch answering in 4 ms and the sixth left it unanswered for
 * good. The page, the task monitor and the stage monitor each used to open one, so two tabs
 * reached the ceiling and every later request to the origin waited for a tab to close.
 *
 * The socket now lives in app/mercure-worker and this module only attaches to it. The cases
 * below hold what that attachment owes the worker: no socket is ever opened here, the tab
 * names its own topics so a topic nobody asks for is never subscribed to, and a page that
 * goes away says so.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {
    addMercureTopicsFromUrl,
    isMercureLive,
    onMercureEvent,
    onMercureOpen,
    removeMercureTopics,
    resetMercureStreamForTests,
    startMercureStream,
} from 'app/mercure-stream';
import {FakeSharedWorker, WORKER_URL, installFakeSharedWorker, lastPort} from './support/fake-mercure-worker.js';

/** The page's own subscribe URL, as a controller renders it. */
const PAGE_URL = 'http://hub.test/.well-known/mercure?match=%2Ftasks&match=%2Fmem';
/** The task monitor's subscribe URL for job 7, as the partial renders it. */
const MONITOR_URL = 'http://hub.test/.well-known/mercure?match=%2Ftasks%2F7&match=%2Ftasks%2F7%2Ffiles';

/** Counts a socket this module must never open. */
class ForbiddenEventSource {
    /** @type {string[]} */
    static urls = [];

    /** @param {string} url */
    constructor(url) {
        ForbiddenEventSource.urls.push(url);
    }

    addEventListener() {
    }

    close() {
    }
}

/** Stands in for a browser that has a dedicated Worker but no SharedWorker. */
class FakeWorker {
    /** @type {FakeWorker[]} */
    static instances = [];

    /** @param {string} url */
    constructor(url) {
        this.url = url;
        /** @type {*[]} */
        this.sent = [];
        /** @type {((event: *) => void) | null} */
        this.onmessage = null;
        /** @type {(() => void) | null} */
        this.onerror = null;
        FakeWorker.instances.push(this);
    }

    /** @param {*} message */
    postMessage(message) {
        this.sent.push(message);
    }
}

/** The page transition event a back/forward cache restore fires. */
function pageShowEvent(persisted) {
    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', {value: persisted});
    return event;
}

describe('mercure-stream', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        ForbiddenEventSource.urls = [];
        FakeWorker.instances = [];
        resetMercureStreamForTests();
        vi.stubGlobal('EventSource', ForbiddenEventSource);
        // The event names layout.php injects from MercureEvents. Every tab announces all of
        // them, because a consumer in another tab is served by the same socket.
        window.mediaUiBootstrap = {
            mercure: {
                events: {
                    TASK_PROGRESS: 'task.progress',
                    TASK_FILE_UPDATED: 'task.file.updated',
                    TASK_FILES_DISCOVERED: 'task.files.discovered',
                    FILE_STATUS: 'file.status',
                },
            },
        };
    });

    afterEach(() => {
        resetMercureStreamForTests();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        delete (/** @type {*} */ (window)).mediaUiBootstrap;
    });

    describe('the socket is the worker\'s, never this module\'s', () => {
        it('opens one SharedWorker, named so every tab reaches the same one', () => {
            installFakeSharedWorker();

            startMercureStream(PAGE_URL);

            expect(FakeSharedWorker.instances).toHaveLength(1);
            expect(FakeSharedWorker.instances[0].url).toBe(WORKER_URL);
            expect(FakeSharedWorker.instances[0].options).toEqual({name: 'media-ui-mercure'});
        });

        it('constructs no EventSource, whatever the page does', () => {
            installFakeSharedWorker();

            startMercureStream(PAGE_URL);
            onMercureEvent('task.progress', () => {
            });
            addMercureTopicsFromUrl('task-monitor', MONITOR_URL);
            lastPort().reportLive(true);
            vi.advanceTimersByTime(60000);

            // The regression this module exists for. A socket opened here is a socket per
            // tab, and six is the whole HTTP/1.1 budget for the origin.
            expect(ForbiddenEventSource.urls).toEqual([]);
        });

        it('attaches a second time to nothing, so a re-init costs no worker', () => {
            installFakeSharedWorker();

            startMercureStream(PAGE_URL);
            startMercureStream(PAGE_URL);

            expect(FakeSharedWorker.instances).toHaveLength(1);
        });

        it('opens no worker when the page carries no subscribe URL', () => {
            installFakeSharedWorker();

            startMercureStream('');

            expect(FakeSharedWorker.instances).toHaveLength(0);
        });

        it('opens no worker when the bootstrap names no worker URL', () => {
            FakeSharedWorker.instances = [];
            vi.stubGlobal('SharedWorker', FakeSharedWorker);
            // A page rendered before the worker was wired into layout.php, which is what an
            // upgrade with a cached document looks like.
            window.mediaUiBootstrap = {mercure: {events: {}}};

            startMercureStream(PAGE_URL);

            expect(FakeSharedWorker.instances).toHaveLength(0);
        });

        it('falls back to a dedicated Worker, which is one socket for this tab alone', () => {
            window.mediaUiBootstrap = {mercure: {events: {}, workerUrl: WORKER_URL}};
            vi.stubGlobal('Worker', FakeWorker);

            startMercureStream(PAGE_URL);

            expect(FakeWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances[0].url).toBe(WORKER_URL);
            expect(FakeWorker.instances[0].sent[0].t).toBe('hello');
        });

        it('leaves the tab without live updates when the browser has neither', () => {
            window.mediaUiBootstrap = {mercure: {events: {}, workerUrl: WORKER_URL}};

            startMercureStream(PAGE_URL);

            expect(isMercureLive()).toBe(false);
            expect(ForbiddenEventSource.urls).toEqual([]);
        });
    });

    describe('a SharedWorker that never answers', () => {
        /**
         * WebView2 in the desktop shell connects a page to a dead SharedWorker after the
         * window's first full navigation. It takes every message and answers none, so the tab
         * believed live updates were off and the task monitor stood still.
         */
        function installSilentSharedWorker() {
            installFakeSharedWorker();
            FakeSharedWorker.silent = true;
            vi.stubGlobal('Worker', FakeWorker);
            return vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        }

        it('opens a dedicated Worker for this tab once the reply window passes', () => {
            const warn = installSilentSharedWorker();

            startMercureStream(PAGE_URL);
            vi.advanceTimersByTime(2999);
            expect(FakeWorker.instances).toHaveLength(0);
            vi.advanceTimersByTime(1);

            expect(FakeWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances[0].url).toBe(WORKER_URL);
            expect(FakeWorker.instances[0].sent[0].t).toBe('hello');
            expect(FakeWorker.instances[0].sent[0].topics).toEqual(['/tasks', '/mem']);
            expect(lastPort().closed).toBe(true);
            expect(warn.mock.calls[0][0]).toContain('did not answer');
            warn.mockRestore();
        });

        it('keeps the SharedWorker when it answers inside the reply window', () => {
            installFakeSharedWorker();
            FakeSharedWorker.silent = true;
            vi.stubGlobal('Worker', FakeWorker);

            startMercureStream(PAGE_URL);
            vi.advanceTimersByTime(2999);
            lastPort().reportLive(true);
            vi.advanceTimersByTime(60000);

            expect(FakeWorker.instances).toHaveLength(0);
            expect(lastPort().closed).toBe(false);
            expect(isMercureLive()).toBe(true);
        });

        it('keeps a SharedWorker that answers hello', () => {
            installFakeSharedWorker();
            vi.stubGlobal('Worker', FakeWorker);

            startMercureStream(PAGE_URL);
            vi.advanceTimersByTime(60000);

            expect(FakeWorker.instances).toHaveLength(0);
            expect(lastPort().sentOfKind('ping')).toHaveLength(4);
        });

        it('delivers frames and pings through the dedicated Worker', () => {
            const warn = installSilentSharedWorker();
            const frames = [];
            onMercureEvent('task.progress', (frame) => frames.push(frame.data));

            startMercureStream(PAGE_URL);
            vi.advanceTimersByTime(3000);
            const dedicated = FakeWorker.instances[0];
            dedicated.onmessage?.({data: {t: 'state', live: true}});
            dedicated.onmessage?.({data: {t: 'ev', n: 'task.progress', d: '{"pct":40}', i: 'id-1'}});
            vi.advanceTimersByTime(15000);

            expect(isMercureLive()).toBe(true);
            expect(frames).toEqual(['{"pct":40}']);
            expect(dedicated.sent.filter((message) => message.t === 'ping').length).toBeGreaterThan(0);
            warn.mockRestore();
        });

        it('says so when the browser has no Worker to fall back to', () => {
            const warn = installSilentSharedWorker();
            vi.stubGlobal('Worker', undefined);

            startMercureStream(PAGE_URL);
            vi.advanceTimersByTime(3000);

            expect(warn.mock.calls[0][0]).toContain('no live updates');
            expect(isMercureLive()).toBe(false);
            warn.mockRestore();
        });
    });

    describe('a SharedWorker that answers and does not connect', () => {
        /**
         * The browser pane of Claude's desktop app gives a SharedWorker no network, so its socket
         * fails for good while the page and a dedicated Worker reach the server. A first scan
         * then ended on a table that stayed empty.
         *
         * @param {() => Promise<*>} answer what the page's own request to the server gives
         */
        function installUnconnectedSharedWorker(answer) {
            installFakeSharedWorker();
            window.mediaUiBootstrap.mercure.renewUrl = '/mercure/renew';
            window.mediaUiBootstrap.mercure.renewSeconds = 900;
            vi.stubGlobal('Worker', FakeWorker);
            vi.stubGlobal('fetch', vi.fn(answer));
            return vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        }

        async function startAndWait() {
            startMercureStream(PAGE_URL);
            lastPort().reportLive(false);
            await vi.advanceTimersByTimeAsync(6000);
        }

        it('opens a dedicated Worker while the page reaches the server', async () => {
            const warn = installUnconnectedSharedWorker(() => Promise.resolve({ok: true}));

            await startAndWait();

            expect(fetch).toHaveBeenCalledTimes(1);
            expect(lastPort().sentOfKind('bye')).toHaveLength(1);
            expect(FakeWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances[0].sent[0].t).toBe('hello');
            expect(warn.mock.calls[0][0]).toContain('did not connect');
            warn.mockRestore();
        });

        it('leaves the reconnect to the SharedWorker while the server cannot be reached', async () => {
            const warn = installUnconnectedSharedWorker(() => Promise.reject(new Error('refused')));

            await startAndWait();

            expect(FakeWorker.instances).toHaveLength(0);
            expect(lastPort().closed).toBe(false);
            warn.mockRestore();
        });

        it('asks again while the server cannot be reached, and opens a dedicated Worker once it answers', async () => {
            // Measured in the browser pane on guest 993: the service was down for 4 s across the
            // page's one check at 3 s, and the page was still not live 30 s later, so a Script
            // Tasks row drawn as Checking stayed at Checking until the page was loaded again.
            let up = false;
            const warn = installUnconnectedSharedWorker(() => (up ? Promise.resolve({ok: true}) : Promise.reject(new TypeError('Failed to fetch'))));

            await startAndWait();
            expect(FakeWorker.instances).toHaveLength(0);

            up = true;
            await vi.advanceTimersByTimeAsync(6000);

            expect(FakeWorker.instances).toHaveLength(1);
            expect(warn.mock.calls[0][0]).toContain('did not connect');
            warn.mockRestore();
        });

        it('keeps a SharedWorker that connects meanwhile', async () => {
            const warn = installUnconnectedSharedWorker(() => Promise.resolve({ok: true}));

            startMercureStream(PAGE_URL);
            lastPort().reportLive(false);
            await vi.advanceTimersByTimeAsync(4000);
            lastPort().reportLive(true);
            await vi.advanceTimersByTimeAsync(60000);

            expect(FakeWorker.instances).toHaveLength(0);
            warn.mockRestore();
        });
    });

    describe('the desktop window on Windows', () => {
        afterEach(() => {
            delete (/** @type {*} */ (window)).chrome;
        });

        it('opens a dedicated Worker from the start, because WebView2 hands each page a SharedWorker that ended with the page before it', () => {
            // Measured in the window on guest 992: the app's SharedWorker never answered a page
            // after the first, and every page load waited 3.2 s before it held a connection.
            installFakeSharedWorker();
            vi.stubGlobal('Worker', FakeWorker);
            /** @type {*} */ (window).chrome = {webview: {}};
            const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

            startMercureStream(PAGE_URL);

            expect(FakeSharedWorker.instances).toHaveLength(0);
            expect(FakeWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances[0].sent[0].t).toBe('hello');
            expect(warn.mock.calls[0][0]).toContain('WebView2');
            warn.mockRestore();
        });

        it('keeps the SharedWorker in every other browser', () => {
            installFakeSharedWorker();
            vi.stubGlobal('Worker', FakeWorker);

            startMercureStream(PAGE_URL);

            expect(FakeSharedWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances).toHaveLength(0);
        });
    });

    describe('a SharedWorker that reports it has no network', () => {
        /**
         * The browser pane of Claude's desktop app gives a SharedWorker on a plain-HTTP LAN
         * address no network: a fetch inside it failed in 1 ms while its socket neither opened
         * nor failed, and every page load waited 6.3 s for the checks above, losing what was
         * published meanwhile. The worker now says `nonet` and the tab is live at once.
         *
         * @param {() => Promise<*>} answer what the page's own request to the server gives
         */
        function installWorkerWithoutNetwork(answer) {
            installFakeSharedWorker();
            vi.stubGlobal('Worker', FakeWorker);
            vi.stubGlobal('fetch', vi.fn(answer));
            return vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        }

        it('opens a dedicated Worker at once while the page reaches the server', async () => {
            const warn = installWorkerWithoutNetwork(() => Promise.resolve({ok: true}));
            startMercureStream(PAGE_URL);
            const shared = lastPort();

            shared.receive({t: 'nonet'});
            await vi.advanceTimersByTimeAsync(0);

            // Well inside the reply window, which is what the page used to wait out twice.
            expect(FakeWorker.instances).toHaveLength(1);
            expect(FakeWorker.instances[0].sent[0].t).toBe('hello');
            expect(shared.sentOfKind('bye')).toHaveLength(1);
            expect(warn.mock.calls[0][0]).toContain('has no network');
            FakeWorker.instances[0].onmessage?.({data: {t: 'state', live: true}});
            expect(isMercureLive()).toBe(true);
            warn.mockRestore();
        });

        it('keeps the SharedWorker while the page cannot reach the server either', async () => {
            const warn = installWorkerWithoutNetwork(() => Promise.reject(new TypeError('Failed to fetch')));
            startMercureStream(PAGE_URL);

            lastPort().receive({t: 'nonet'});
            await vi.advanceTimersByTimeAsync(0);

            expect(FakeWorker.instances).toHaveLength(0);
            expect(lastPort().closed).toBe(false);
            warn.mockRestore();
        });

        it('ignores the report once the tab is live', async () => {
            const warn = installWorkerWithoutNetwork(() => Promise.resolve({ok: true}));
            startMercureStream(PAGE_URL);
            lastPort().reportLive(true);

            lastPort().receive({t: 'nonet'});
            await vi.advanceTimersByTimeAsync(0);

            expect(fetch).not.toHaveBeenCalled();
            expect(FakeWorker.instances).toHaveLength(0);
            warn.mockRestore();
        });
    });

    describe('every fallback says so', () => {
        /**
         * A silent fallback is how the previous fix shipped. The Web Lock election dropped to
         * one socket per tab wherever navigator had no locks, said nothing about it, and the
         * app went on freezing at six tabs with every test green. A console line is what makes
         * the degraded case visible on the machine it degrades on, and diagLog emits nothing.
         *
         * @returns {import('vitest').MockInstance}
         */
        function captureWarnings() {
            return vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        }

        it('warns when the bootstrap names no worker URL', () => {
            const warn = captureWarnings();
            window.mediaUiBootstrap = {mercure: {events: {}}};

            startMercureStream(PAGE_URL);

            expect(warn.mock.calls[0][0]).toContain('no live updates');
            warn.mockRestore();
        });

        it('warns that a dedicated Worker is a connection this tab holds alone', () => {
            const warn = captureWarnings();
            window.mediaUiBootstrap = {mercure: {events: {}, workerUrl: WORKER_URL}};
            vi.stubGlobal('Worker', FakeWorker);

            startMercureStream(PAGE_URL);

            expect(warn.mock.calls[0][0]).toContain('No SharedWorker');
            warn.mockRestore();
        });

        it('warns when the browser offers no worker at all', () => {
            const warn = captureWarnings();
            window.mediaUiBootstrap = {mercure: {events: {}, workerUrl: WORKER_URL}};

            startMercureStream(PAGE_URL);

            expect(warn.mock.calls[0][0]).toContain('no live updates');
            warn.mockRestore();
        });

        it('says nothing on the path that holds one connection for the browser', () => {
            const warn = captureWarnings();
            installFakeSharedWorker();

            startMercureStream(PAGE_URL);

            expect(warn).not.toHaveBeenCalled();
            warn.mockRestore();
        });
    });

    describe('what the tab tells the worker', () => {
        it('names its page topics and every published event name', () => {
            installFakeSharedWorker();

            startMercureStream(PAGE_URL);

            const [hello] = lastPort().sentOfKind('hello');
            expect(hello.base).toBe('http://hub.test/.well-known/mercure');
            expect(hello.topics).toEqual(['/tasks', '/mem']);
            expect(hello.names.slice().sort()).toEqual([
                'file.status', 'message', 'task.file.updated', 'task.files.discovered', 'task.progress',
            ]);
        });

        it('passes on where and how often the worker renews the hub cookie, and nothing when the page names neither', () => {
            installFakeSharedWorker();
            /** @type {*} */ (window.mediaUiBootstrap).mercure.renewUrl = '/ui/session/live-updates-token';
            /** @type {*} */ (window.mediaUiBootstrap).mercure.renewSeconds = 1200;

            startMercureStream(PAGE_URL);

            expect(lastPort().sentOfKind('hello')[0].renew).toEqual({url: '/ui/session/live-updates-token', seconds: 1200});

            resetMercureStreamForTests();
            delete (/** @type {*} */ (window.mediaUiBootstrap).mercure.renewUrl);
            startMercureStream(PAGE_URL);
            expect(lastPort().sentOfKind('hello')[0].renew).toEqual({url: '', seconds: 1200});
        });

        it('names a consumer\'s topics when it asks for them', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            addMercureTopicsFromUrl('task-monitor', MONITOR_URL);

            expect(lastPort().sentOfKind('topics')[0].topics)
                .toEqual(['/tasks', '/mem', '/tasks/7', '/tasks/7/files']);
        });

        it('withdraws them again, so the server stops publishing to them', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            addMercureTopicsFromUrl('task-monitor', MONITOR_URL);

            removeMercureTopics('task-monitor');

            // Presence gating is what suppresses per-file events for a job nobody watches, and
            // a topic left behind defeats it.
            expect(lastPort().sentOfKind('topics').pop().topics).toEqual(['/tasks', '/mem']);
        });

        it('says nothing for topics the page already carries', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            addMercureTopicsFromUrl('other', 'http://hub.test/.well-known/mercure?match=%2Ftasks');

            expect(lastPort().sentOfKind('topics')).toEqual([]);
        });

        it('announces an event name registered after the hello', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            onMercureEvent('title.tags.changed', () => {
            });

            // The worker attaches it to the open socket, so a name that appears with a modal
            // does not wait for a reopen.
            expect(lastPort().sentOfKind('names')).toEqual([{t: 'names', names: ['title.tags.changed']}]);
        });

        it('announces a name only once, however many consumers register it', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            onMercureEvent('title.tags.changed', () => {
            });
            onMercureEvent('title.tags.changed', () => {
            });

            expect(lastPort().sentOfKind('names')).toHaveLength(1);
        });

        it('pings, so the worker knows the tab is still there', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            vi.advanceTimersByTime(45000);

            // The worker drops a port that has gone silent, because a discarded tab sends no
            // farewell and its topics would stay subscribed.
            expect(lastPort().sentOfKind('ping')).toHaveLength(3);
        });

        it('says hello again when the worker says it no longer has this port', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            lastPort().receive({t: 'rehello'});

            // A page frozen past the worker's silence window is thawed rather than reloaded,
            // so it comes back believing it is still attached.
            expect(lastPort().sentOfKind('hello')).toHaveLength(2);
        });

        it('says goodbye when the page goes away, and stops pinging', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            lastPort().reportLive(true);

            window.dispatchEvent(new Event('pagehide'));
            vi.advanceTimersByTime(45000);

            expect(lastPort().sentOfKind('bye')).toHaveLength(1);
            expect(lastPort().sentOfKind('ping')).toHaveLength(0);
            expect(isMercureLive()).toBe(false);
        });

        it('says hello again when the page comes back from the cache', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            window.dispatchEvent(new Event('pagehide'));

            window.dispatchEvent(pageShowEvent(true));

            // The port survives the freeze, and the farewell withdrew it, so a restored tab
            // that stayed silent would receive nothing for the rest of its life.
            expect(lastPort().sentOfKind('hello')).toHaveLength(2);
            expect(lastPort().sentOfKind('ping')).toHaveLength(0);
            vi.advanceTimersByTime(15000);
            expect(lastPort().sentOfKind('ping')).toHaveLength(1);
        });

        it('ignores a page show that is not a cache restore', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);

            window.dispatchEvent(pageShowEvent(false));

            expect(lastPort().sentOfKind('hello')).toHaveLength(1);
        });
    });

    describe('what the worker tells the tab', () => {
        it('hands one frame to every listener registered for its name', () => {
            const first = vi.fn();
            const second = vi.fn();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            onMercureEvent('task.progress', first);
            onMercureEvent('task.progress', second);

            lastPort().deliver('task.progress', '{"status":"running"}', 'urn:uuid:7');

            expect(first).toHaveBeenCalledTimes(1);
            expect(second).toHaveBeenCalledTimes(1);
            expect(first.mock.calls[0][0]).toEqual({
                type: 'task.progress', data: '{"status":"running"}', lastEventId: 'urn:uuid:7',
            });
        });

        it('a listener that throws does not stop the next one', () => {
            const second = vi.fn();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            onMercureEvent('task.progress', () => {
                throw new Error('handler is broken');
            });
            onMercureEvent('task.progress', second);

            lastPort().deliver('task.progress', '{}');

            expect(second).toHaveBeenCalledTimes(1);
        });

        it('stops delivering to a listener that has been removed', () => {
            const handler = vi.fn();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            const off = onMercureEvent('task.progress', handler);

            off();
            lastPort().deliver('task.progress', '{}');

            expect(handler).not.toHaveBeenCalled();
        });

        it('reports liveness from the worker, which reports it from the socket', () => {
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            expect(isMercureLive()).toBe(false);

            lastPort().reportLive(true);
            expect(isMercureLive()).toBe(true);

            lastPort().reportLive(false);
            expect(isMercureLive()).toBe(false);
        });

        it('announces the open on the transition, so a consumer pulls once', () => {
            const onOpen = vi.fn();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            onMercureOpen(onOpen);

            lastPort().reportLive(true);
            lastPort().reportLive(true);

            // The transition is the signal, not the message, or every state report would
            // trigger a pull of everything the page shows.
            expect(onOpen).toHaveBeenCalledTimes(1);
        });

        it('announces the open again after an outage', () => {
            const onOpen = vi.fn();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            onMercureOpen(onOpen);

            lastPort().reportLive(true);
            lastPort().reportLive(false);
            lastPort().reportLive(true);

            // A reconnect replays nothing, so the consumer has to reread what it missed.
            expect(onOpen).toHaveBeenCalledTimes(2);
        });
    });
});
