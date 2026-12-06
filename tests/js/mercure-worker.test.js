/**
 * Tests the browser's one Mercure socket in mercure-worker.js.
 *
 * Mirrors: web/assets/js/app/mercure-worker.js
 *
 * Background: the app is served over plain HTTP, so a browser speaks HTTP/1.1 and holds at
 * most six sockets per origin, and an SSE stream never ends. A socket per tab reached that
 * ceiling at six tabs, and every later request to the origin then waited for one of them to
 * close. The worker is what makes one socket per browser a property of the browser rather
 * than the outcome of an election, because a SharedWorker is one instance per origin however
 * many tabs open it.
 *
 * The election it replaced was an exclusive Web Lock, and navigator.locks exists only in a
 * secure context, so on the plain-HTTP address the app is reached at every tab fell to the
 * standalone path and kept its own socket. That is why the cases below drive the worker
 * directly rather than through a tab: the property that matters is the worker's, and a tab's
 * view of it proved nothing last time.
 *
 * The worker is a classic script with no export, so each case loads it fresh and talks to it
 * over the global the browser would: `onconnect` for a SharedWorker, `onmessage` for a
 * dedicated one.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {FakePort} from './support/fake-mercure-worker.js';

/** The subscribe URL with its topics stripped, as app/mercure-stream sends it. */
const BASE = 'http://hub.test/.well-known/mercure';

class FakeEventSource {
    static CLOSED = 2;
    /** @type {FakeEventSource[]} */
    static instances = [];

    /** @param {string} url */
    constructor(url) {
        this.url = url;
        this.readyState = 0;
        this.onmessage = null;
        this.onopen = null;
        this.onerror = null;
        /** @type {Record<string, Function[]>} */
        this.listeners = {};
        FakeEventSource.instances.push(this);
    }

    /** @param {string} type @param {Function} fn */
    addEventListener(type, fn) {
        (this.listeners[type] = this.listeners[type] || []).push(fn);
    }

    close() {
        this.readyState = FakeEventSource.CLOSED;
    }

    /** Reports the connection as established, which is what onopen means. */
    open() {
        this.readyState = 1;
        this.onopen?.();
    }

    /** Reports the browser giving up for good, which is the only case that reconnects. */
    failPermanently() {
        this.readyState = FakeEventSource.CLOSED;
        this.onerror?.({type: 'error'});
    }

    /** @param {string} type @param {*} data @param {string} [lastEventId] */
    deliver(type, data, lastEventId = '') {
        const frame = {type, data, lastEventId};
        if (type === 'message') {
            this.onmessage?.(frame);
            return;
        }
        (this.listeners[type] || []).forEach((fn) => fn(frame));
    }
}

/** The socket the worker most recently opened. */
function lastSocket() {
    return FakeEventSource.instances[FakeEventSource.instances.length - 1];
}

/** The topics of that socket, in URL order. */
function openTopics() {
    return new URL(lastSocket().url).searchParams.getAll('match');
}

/** Loads the worker script fresh, so each case starts with no ports and no socket. */
async function loadWorker() {
    vi.resetModules();
    await import('app/mercure-worker');
}

/** Attaches one tab, the way a SharedWorker hands the script a port per document. */
function connect() {
    const port = new FakePort();
    /** @type {*} */ (window).onconnect({ports: [port]});
    return port;
}

/**
 * @param {FakePort} port
 * @param {string[]} topics
 * @param {string[]} [names]
 */
function hello(port, topics, names = ['message']) {
    port.receive({t: 'hello', tab: 'tab-' + topics.join(''), base: BASE, topics, names});
}

describe('mercure-worker', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        FakeEventSource.instances = [];
        vi.stubGlobal('EventSource', FakeEventSource);
    });

    afterEach(() => {
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        delete (/** @type {*} */ (window)).onconnect;
        /** @type {*} */ (window).onmessage = null;
    });

    describe('one socket for the whole browser', () => {
        it('opens nothing until a tab says hello', async () => {
            await loadWorker();

            connect();

            // A port exists, but it has named no topics and no hub, so there is nothing to
            // subscribe to yet.
            expect(FakeEventSource.instances).toHaveLength(0);
        });

        it('opens one socket however many tabs attach', async () => {
            await loadWorker();

            const first = connect();
            const second = connect();
            const third = connect();
            hello(first, ['/tasks']);
            hello(second, ['/tasks']);
            hello(third, ['/tasks']);
            vi.advanceTimersByTime(150);

            // The regression the worker exists for: this was a socket per tab, and six is the
            // whole HTTP/1.1 budget for the origin.
            expect(FakeEventSource.instances).toHaveLength(1);
        });

        it('repeats every frame to every attached tab', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();
            hello(first, ['/tasks'], ['message', 'task.progress']);
            hello(second, ['/tasks']);
            vi.advanceTimersByTime(150);

            lastSocket().deliver('task.progress', '{"status":"running"}', 'urn:uuid:9');

            const expected = {t: 'ev', n: 'task.progress', d: '{"status":"running"}', i: 'urn:uuid:9'};
            expect(first.sentOfKind('ev')).toEqual([expected]);
            expect(second.sentOfKind('ev')).toEqual([expected]);
        });

        it('closes the socket when the last tab leaves', async () => {
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);
            const socket = lastSocket();
            socket.open();

            port.receive({t: 'bye', tab: 'tab-/tasks'});

            expect(socket.readyState).toBe(FakeEventSource.CLOSED);
        });
    });

    describe('topics are the union of every tab\'s', () => {
        it('subscribes over both tabs\' topics', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();

            hello(first, ['/tasks']);
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);

            expect(openTopics()).toEqual(['/mem', '/tasks']);
        });

        it('never subscribes to a topic no tab asked for', async () => {
            await loadWorker();
            const port = connect();

            hello(port, ['/tasks']);

            // Presence gating on the server suppresses a publish to a topic with no
            // subscriber, so a wildcard or a leftover topic defeats the gate for everyone.
            expect(openTopics()).toEqual(['/tasks']);
        });

        it('folds two topic changes inside the settle window into one reopen', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            expect(FakeEventSource.instances).toHaveLength(1);

            const second = connect();
            hello(second, ['/mem']);
            first.receive({t: 'topics', tab: 'tab-/tasks', topics: ['/tasks', '/tasks/7']});
            vi.advanceTimersByTime(150);

            expect(FakeEventSource.instances).toHaveLength(2);
            expect(openTopics()).toEqual(['/mem', '/tasks', '/tasks/7']);
        });

        it('does not reopen when the union is unchanged', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();
            hello(first, ['/tasks']);
            hello(second, ['/tasks']);

            second.receive({t: 'topics', tab: 'tab-/tasks', topics: ['/tasks']});
            vi.advanceTimersByTime(150);

            expect(FakeEventSource.instances).toHaveLength(1);
        });

        it('drops a departed tab\'s topics on its farewell', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();
            hello(first, ['/tasks']);
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);

            second.receive({t: 'bye', tab: 'tab-/mem'});
            vi.advanceTimersByTime(150);

            expect(openTopics()).toEqual(['/tasks']);
        });

        it('carries the last event id across a reopen, so the gap loses no frame', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            lastSocket().deliver('message', '{}', 'urn:uuid:41');

            const second = connect();
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);

            expect(new URL(lastSocket().url).searchParams.get('last_event_id')).toBe('urn:uuid:41');
        });
    });

    describe('a tab that stops answering', () => {
        it('is dropped, and a tab that keeps pinging is kept', async () => {
            await loadWorker();
            const silent = connect();
            const alive = connect();
            hello(silent, ['/gone']);
            hello(alive, ['/here']);
            vi.advanceTimersByTime(150);
            expect(openTopics()).toEqual(['/gone', '/here']);

            // A discarded tab sends no farewell, and a topic left subscribed keeps the server
            // publishing to it, which is what defeats presence gating.
            for (let tick = 0; tick < 6; tick++) {
                vi.advanceTimersByTime(30000);
                alive.receive({t: 'ping', tab: 'tab-/here'});
            }
            vi.advanceTimersByTime(150);

            expect(openTopics()).toEqual(['/here']);
        });

        it('survives the once-a-minute ping a hidden tab is throttled to', async () => {
            await loadWorker();
            const hidden = connect();
            hello(hidden, ['/here']);

            // A browser runs a hidden page's timers at most once a minute, so a background
            // tab pings at a minute whatever interval it asked for. Dropping it withdraws its
            // topics, and most of a user's tabs are background tabs.
            for (let minute = 0; minute < 5; minute++) {
                vi.advanceTimersByTime(60000);
                hidden.receive({t: 'ping', tab: 'tab-/here'});
            }
            vi.advanceTimersByTime(150);

            expect(openTopics()).toEqual(['/here']);
            expect(hidden.sentOfKind('rehello')).toEqual([]);
        });

        it('asks a dropped tab to say hello when it speaks again', async () => {
            await loadWorker();
            const frozen = connect();
            const alive = connect();
            hello(frozen, ['/frozen']);
            hello(alive, ['/here']);
            for (let tick = 0; tick < 6; tick++) {
                vi.advanceTimersByTime(30000);
                alive.receive({t: 'ping', tab: 'tab-/here'});
            }
            vi.advanceTimersByTime(150);
            expect(openTopics()).toEqual(['/here']);

            // A frozen page is thawed rather than reloaded, so it comes back believing it is
            // attached. Without this it would receive nothing for the rest of its life.
            frozen.receive({t: 'ping', tab: 'tab-/frozen'});
            expect(frozen.sentOfKind('rehello')).toEqual([{t: 'rehello'}]);

            hello(frozen, ['/frozen']);
            vi.advanceTimersByTime(150);

            expect(openTopics()).toEqual(['/frozen', '/here']);
        });

        it('lets a tab that said goodbye stay gone', async () => {
            await loadWorker();
            const leaving = connect();
            const alive = connect();
            hello(leaving, ['/leaving']);
            hello(alive, ['/here']);
            vi.advanceTimersByTime(150);

            leaving.receive({t: 'bye', tab: 'tab-/leaving'});
            leaving.receive({t: 'bye', tab: 'tab-/leaving'});

            // A farewell is a decision, not a lapse, and asking a closing page to come back
            // would put its topics straight back into the subscription.
            expect(leaving.sentOfKind('rehello')).toEqual([]);
        });
    });

    describe('event names', () => {
        it('attaches every name the joining tab announced', async () => {
            await loadWorker();
            const port = connect();

            hello(port, ['/tasks'], ['message', 'task.progress', 'file.status']);

            expect(Object.keys(lastSocket().listeners).sort()).toEqual(['file.status', 'task.progress']);
        });

        it('attaches a name announced after the socket is already open', async () => {
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);
            lastSocket().open();

            port.receive({t: 'names', names: ['task.files.discovered']});

            expect(Object.keys(lastSocket().listeners)).toEqual(['task.files.discovered']);
        });

        it('attaches a name one tab announced to a socket every tab shares', async () => {
            await loadWorker();
            const page = connect();
            const monitor = connect();
            hello(page, ['/tasks']);
            hello(monitor, ['/tasks'], ['message', 'file.status']);
            vi.advanceTimersByTime(150);

            lastSocket().deliver('file.status', '{"file_ids":[1]}');

            // The tab that announced the name is not necessarily the one the frame is for.
            expect(page.sentOfKind('ev')).toHaveLength(1);
        });
    });

    describe('liveness', () => {
        it('reports the socket state to the joining tab at once', async () => {
            await loadWorker();
            const port = connect();

            hello(port, ['/tasks']);

            expect(port.sentOfKind('state')).toEqual([{t: 'state', live: false}]);
        });

        it('reports open only from the socket opening', async () => {
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);

            // A hub that accepts the connection and then answers nothing leaves the socket
            // connecting. Counting that as live is what left a stuck tab with no fallback
            // poll armed.
            lastSocket().readyState = 0;
            expect(port.sentOfKind('state')).toEqual([{t: 'state', live: false}]);

            lastSocket().open();

            expect(port.sentOfKind('state')).toEqual([{t: 'state', live: false}, {t: 'state', live: true}]);
        });

        it('tells a tab that joins an open socket that it is live', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            lastSocket().open();

            const second = connect();
            hello(second, ['/tasks']);

            expect(second.sentOfKind('state')[0]).toEqual({t: 'state', live: true});
        });

        it('reports the outage to every tab', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();
            hello(first, ['/tasks']);
            hello(second, ['/tasks']);
            vi.advanceTimersByTime(150);
            lastSocket().open();

            lastSocket().failPermanently();

            expect(first.sentOfKind('state').pop()).toEqual({t: 'state', live: false});
            expect(second.sentOfKind('state').pop()).toEqual({t: 'state', live: false});
        });

        it('reports a drop the browser retries on its own, and its reopening, to every tab', async () => {
            await loadWorker();
            const first = connect();
            const second = connect();
            hello(first, ['/tasks']);
            hello(second, ['/tasks']);
            vi.advanceTimersByTime(150);
            const socket = lastSocket();
            socket.open();

            // A restarted hub drops the connection, and the browser reconnects the same socket.
            // Frames published while it was away reach no tab, so each tab has to hear that it
            // reopened to read again what it shows.
            socket.readyState = 0;
            socket.onerror?.({type: 'error'});
            socket.open();

            const expected = [{t: 'state', live: false}, {t: 'state', live: true}, {t: 'state', live: false}, {t: 'state', live: true}];
            expect(first.sentOfKind('state')).toEqual(expected);
            expect(second.sentOfKind('state')).toEqual(expected);
            expect(FakeEventSource.instances).toHaveLength(1);
        });

        it('tells a tab whose topics the open socket lacks that it is live only once a socket carrying them opens', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            lastSocket().open();
            lastSocket().deliver('message', '{}', 'urn:uuid:1');

            // Settings → Script Tasks joins a browser whose open socket carries no script task
            // topic. A check that ends before the socket is reopened with it reaches nobody, and
            // the row stayed at Checking: the tab was told it was live at its hello, so its
            // reread ran before the frame was published and nothing ran after it.
            const second = connect();
            hello(second, ['/script-tasks']);
            expect(second.sentOfKind('state')).toEqual([{t: 'state', live: false}]);

            vi.advanceTimersByTime(150);
            lastSocket().open();

            expect(second.sentOfKind('state')).toEqual([{t: 'state', live: false}, {t: 'state', live: true}]);
            // The first tab's topics were carried throughout, and the new socket resumed from the
            // last frame, so it missed nothing and has nothing to read again.
            expect(first.sentOfKind('state')).toEqual([{t: 'state', live: false}, {t: 'state', live: true}]);
        });

        it('tells every tab of a reopening for new topics when no frame has come to resume from', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            lastSocket().open();

            const second = connect();
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);
            lastSocket().open();

            expect(first.sentOfKind('state')).toEqual([{t: 'state', live: false}, {t: 'state', live: true}, {t: 'state', live: false}, {t: 'state', live: true}]);
        });
    });

    describe('a socket that neither opens nor fails', () => {
        it('tells every tab when a fetch fails too, so a tab that reaches the server opens its own', async () => {
            const fetchMock = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
            vi.stubGlobal('fetch', fetchMock);
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);

            await vi.advanceTimersByTimeAsync(250);

            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(fetchMock.mock.calls[0][1]).toEqual({method: 'HEAD', cache: 'no-store'});
            expect(port.sentOfKind('nonet')).toEqual([{t: 'nonet'}]);
        });

        it('fetches nothing when the socket opens in time', async () => {
            const fetchMock = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
            vi.stubGlobal('fetch', fetchMock);
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);
            lastSocket().open();

            await vi.advanceTimersByTimeAsync(1000);

            expect(fetchMock).not.toHaveBeenCalled();
            expect(port.sentOfKind('nonet')).toEqual([]);
        });

        it('says nothing when the fetch succeeds, because the worker has a network and its socket waits on the hub', async () => {
            vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ok: true, status: 200})));
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);

            await vi.advanceTimersByTimeAsync(1000);

            expect(port.sentOfKind('nonet')).toEqual([]);
        });
    });

    describe('reconnect with backoff', () => {
        it('reopens after the browser abandons the connection for good', async () => {
            await loadWorker();
            hello(connect(), ['/tasks']);

            lastSocket().failPermanently();
            expect(FakeEventSource.instances).toHaveLength(1);
            vi.advanceTimersByTime(1000);

            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('does not reopen while the browser is still retrying on its own', async () => {
            await loadWorker();
            hello(connect(), ['/tasks']);

            const socket = lastSocket();
            socket.readyState = 0;
            socket.onerror?.({type: 'error'});
            vi.advanceTimersByTime(30000);

            expect(FakeEventSource.instances).toHaveLength(1);
        });

        it('schedules one reconnect for a burst of error events', async () => {
            await loadWorker();
            hello(connect(), ['/tasks']);

            const socket = lastSocket();
            socket.failPermanently();
            socket.failPermanently();
            socket.failPermanently();
            vi.advanceTimersByTime(120000);

            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('backs off, and resets the backoff on a successful open', async () => {
            await loadWorker();
            hello(connect(), ['/tasks']);

            lastSocket().failPermanently();
            vi.advanceTimersByTime(1000);
            expect(FakeEventSource.instances).toHaveLength(2);

            lastSocket().failPermanently();
            vi.advanceTimersByTime(1999);
            expect(FakeEventSource.instances).toHaveLength(2);
            vi.advanceTimersByTime(1);
            expect(FakeEventSource.instances).toHaveLength(3);

            lastSocket().open();
            lastSocket().failPermanently();
            vi.advanceTimersByTime(1000);

            expect(FakeEventSource.instances).toHaveLength(4);
        });

        it('ignores a late error from a socket it has already replaced', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            const replaced = lastSocket();
            const second = connect();
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);
            expect(FakeEventSource.instances).toHaveLength(2);

            // The reopen closed it. Acting on its close would reconnect over the healthy
            // socket that took its place.
            replaced.failPermanently();
            vi.advanceTimersByTime(30000);

            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('drops a pending reconnect when a topic change opens the socket first', async () => {
            await loadWorker();
            const first = connect();
            hello(first, ['/tasks']);
            lastSocket().failPermanently();

            const second = connect();
            hello(second, ['/mem']);
            vi.advanceTimersByTime(150);
            expect(FakeEventSource.instances).toHaveLength(2);

            // Without the pending timer being dropped this opens a third socket on top of the
            // one the topic change just made.
            vi.advanceTimersByTime(30000);

            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('stops reconnecting once the last tab is gone', async () => {
            await loadWorker();
            const port = connect();
            hello(port, ['/tasks']);
            lastSocket().failPermanently();

            port.receive({t: 'bye', tab: 'tab-/tasks'});
            vi.advanceTimersByTime(30000);

            expect(FakeEventSource.instances).toHaveLength(1);
        });
    });

    /**
     * The hub token lasts an hour and the hub ends a subscription when it expires, so the
     * worker renews the cookie while a tab is attached. A refusal means the browser is no
     * longer signed in, and live updates stop until a page loads again.
     */
    describe('renewing the hub cookie', () => {
        const RENEW = {url: '/ui/session/live-updates-token', seconds: 1200};

        /** @param {FakePort} port @param {string[]} topics */
        const helloWithRenewal = (port, topics) => port.receive({t: 'hello', tab: 'tab-' + topics.join(''), base: BASE, topics, names: ['message'], renew: RENEW});

        /**
         * Lets `ms` pass while each tab pings every 15 s as a live page does, because the
         * worker drops a tab that has been silent for 150 s.
         *
         * @param {number} ms
         * @param {FakePort[]} ports
         */
        const elapseWhileAlive = async (ms, ports) => {
            for (let passed = 0; passed < ms; passed += 15000) {
                await vi.advanceTimersByTimeAsync(Math.min(15000, ms - passed));
                ports.forEach((port) => port.receive({t: 'ping', tab: 'tab-/tasks'}));
            }
        };

        /** @param {{status?: number, type?: string}} answer */
        const answerRenewalsWith = (answer) => {
            const fetchMock = vi.fn(() => Promise.resolve({ok: (answer.status ?? 204) < 300, status: answer.status ?? 204, type: answer.type ?? 'basic'}));
            vi.stubGlobal('fetch', fetchMock);
            return fetchMock;
        };

        it('renews on its interval while a tab is attached, and stops when the last one leaves', async () => {
            const fetchMock = answerRenewalsWith({status: 204});
            await loadWorker();
            const port = connect();
            helloWithRenewal(port, ['/tasks']);
            lastSocket().open();

            await elapseWhileAlive(1200 * 1000, [port]);
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(fetchMock).toHaveBeenCalledWith(RENEW.url, {credentials: 'same-origin', cache: 'no-store', redirect: 'manual'});
            await elapseWhileAlive(1200 * 1000, [port]);
            expect(fetchMock).toHaveBeenCalledTimes(2);

            port.receive({t: 'bye', tab: 'tab-/tasks'});
            await vi.advanceTimersByTimeAsync(3600 * 1000);
            expect(fetchMock).toHaveBeenCalledTimes(2);
        });

        it('renews before it reconnects, because the hub ended the expired subscription', async () => {
            const fetchMock = answerRenewalsWith({status: 204});
            await loadWorker();
            helloWithRenewal(connect(), ['/tasks']);

            lastSocket().failPermanently();
            await vi.advanceTimersByTimeAsync(1000);

            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('reconnects after a renewal that failed on the network, which says nothing of the sign-in', async () => {
            vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('Failed to fetch'))));
            await loadWorker();
            helloWithRenewal(connect(), ['/tasks']);

            lastSocket().failPermanently();
            await vi.advanceTimersByTimeAsync(1000);

            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it.each([
            ['a 401', {status: 401}],
            ['a 403', {status: 403}],
            ['a redirect to the sign-in page', {status: 0, type: 'opaqueredirect'}],
        ])('closes the socket and stops reconnecting on %s, until a page loads again', async (_label, answer) => {
            answerRenewalsWith(answer);
            await loadWorker();
            const port = connect();
            helloWithRenewal(port, ['/tasks']);
            const socket = lastSocket();
            socket.open();

            await elapseWhileAlive(1200 * 1000, [port]);

            expect(socket.readyState).toBe(FakeEventSource.CLOSED);
            expect(port.sentOfKind('state').at(-1)).toEqual({t: 'state', live: false});
            await elapseWhileAlive(120 * 1000, [port]);
            expect(FakeEventSource.instances).toHaveLength(1);

            const fetchMock = answerRenewalsWith({status: 204});
            helloWithRenewal(port, ['/tasks']);
            expect(FakeEventSource.instances).toHaveLength(1);
            await vi.advanceTimersByTimeAsync(0);
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(FakeEventSource.instances).toHaveLength(2);
        });

        it('keeps the socket shut for a tab that says hello again while the server still refuses', async () => {
            answerRenewalsWith({status: 0, type: 'opaqueredirect'});
            await loadWorker();
            const port = connect();
            helloWithRenewal(port, ['/tasks']);
            lastSocket().open();
            await elapseWhileAlive(1200 * 1000, [port]);
            expect(FakeEventSource.instances).toHaveLength(1);

            // A tab thawed past the silence window, or restored by Back, says hello again.
            port.receive({t: 'ping', tab: 'tab-/tasks'});
            helloWithRenewal(port, ['/tasks']);
            helloWithRenewal(connect(), ['/media']);
            await vi.advanceTimersByTimeAsync(1000);

            expect(FakeEventSource.instances).toHaveLength(1);
            expect(port.sentOfKind('state').at(-1)).toEqual({t: 'state', live: false});
        });

        it('opens nothing on a topic change or a closing tab after a refused renewal', async () => {
            answerRenewalsWith({status: 401});
            await loadWorker();
            const first = connect();
            const second = connect();
            helloWithRenewal(first, ['/tasks']);
            helloWithRenewal(second, ['/media']);
            await vi.advanceTimersByTimeAsync(150);
            const opened = FakeEventSource.instances.length;

            await elapseWhileAlive(1200 * 1000, [first, second]);
            expect(lastSocket().readyState).toBe(FakeEventSource.CLOSED);

            first.receive({t: 'topics', tab: 'tab-/tasks', topics: ['/tasks', '/jobs']});
            second.receive({t: 'bye', tab: 'tab-/media'});
            await vi.advanceTimersByTimeAsync(1000);

            expect(FakeEventSource.instances).toHaveLength(opened);
        });
    });

    describe('a browser with a dedicated Worker but no SharedWorker', () => {
        it('serves that tab over the worker global, which is its port', async () => {
            // jsdom's postMessage insists on a targetOrigin and the worker's send is wrapped
            // in try/catch, so the call is observed through a spy rather than a listener.
            const postMessage = vi.spyOn(window, 'postMessage').mockImplementation(() => undefined);
            await loadWorker();

            /** @type {*} */ (window).onmessage({data: {t: 'hello', tab: 'solo', base: BASE, topics: ['/tasks'], names: ['message']}});

            expect(openTopics()).toEqual(['/tasks']);
            expect(postMessage).toHaveBeenCalledWith({t: 'state', live: false});

            lastSocket().open();
            lastSocket().deliver('message', '{"ok":true}', 'urn:uuid:3');

            expect(postMessage).toHaveBeenCalledWith({t: 'ev', n: 'message', d: '{"ok":true}', i: 'urn:uuid:3'});
            postMessage.mockRestore();
        });
    });
});
