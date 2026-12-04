/**
 * The worker end of app/mercure-stream, faked for a jsdom test.
 *
 * jsdom has no SharedWorker, and a real one would open a real socket anyway. Every test that
 * needs live updates installs this instead and drives the tab from the worker's side: the
 * port records what the tab sent and hands back the `state`, `ev` and `log` messages the real
 * worker would.
 *
 * This file sits outside the suite's `*.test.js` include, so it is a helper rather than a
 * test file with no cases in it.
 */

import {vi} from 'vitest';

/** A URL shaped like the one layout.php stamps, so a test can assert the tab used it. */
const WORKER_URL = '/assets/js/app/mercure-worker.js?v=1700000000';

/** One tab's end of the connection to the worker. */
class FakePort {
    /**
     * @param {boolean} [silent] whether the worker behind this port answers nothing, as a
     * dead SharedWorker in WebView2 does
     */
    constructor(silent = false) {
        /** Every message the tab posted, in order. */
        /** @type {*[]} */
        this.sent = [];
        /** @type {((event: *) => void) | null} */
        this.onmessage = null;
        this.closed = false;
        this.silent = silent;
    }

    /**
     * Records the message and answers `hello` with the socket's state, as the real worker does.
     *
     * @param {*} message
     */
    postMessage(message) {
        this.sent.push(message);
        if (message?.t === 'hello' && !this.silent && !this.closed) {
            this.reportLive(false);
        }
    }

    close() {
        this.closed = true;
    }

    /**
     * Hands the tab a message as though the worker had sent it.
     *
     * @param {*} message
     */
    receive(message) {
        this.onmessage?.({data: message});
    }

    /**
     * Delivers one SSE frame the worker repeated.
     *
     * @param {string} name
     * @param {*} data
     * @param {string} [lastEventId]
     */
    deliver(name, data, lastEventId = '') {
        this.receive({t: 'ev', n: name, d: data, i: lastEventId});
    }

    /**
     * Reports the socket's state, which is what `isMercureLive()` answers from.
     *
     * @param {boolean} isLive
     */
    reportLive(isLive) {
        this.receive({t: 'state', live: isLive});
    }

    /**
     * The messages of one kind the tab sent.
     *
     * @param {string} kind
     * @returns {*[]}
     */
    sentOfKind(kind) {
        return this.sent.filter((message) => message?.t === kind);
    }
}

/** Stands in for the browser's SharedWorker, one instance per `new`. */
class FakeSharedWorker {
    /** @type {FakeSharedWorker[]} */
    static instances = [];
    /** Whether instances created from now on answer nothing. */
    static silent = false;

    /**
     * @param {string} url
     * @param {*} [options]
     */
    constructor(url, options) {
        this.url = url;
        this.options = options;
        this.port = new FakePort(FakeSharedWorker.silent);
        /** @type {(() => void) | null} */
        this.onerror = null;
        FakeSharedWorker.instances.push(this);
    }
}

/** The port of the worker the tab most recently opened. */
function lastPort() {
    return FakeSharedWorker.instances[FakeSharedWorker.instances.length - 1]?.port;
}

/**
 * Installs the fake worker and the bootstrap value the tab reads its URL from.
 *
 * The bootstrap is merged rather than replaced, because most callers set
 * `window.mediaUiBootstrap.mercure.events` first and the tab announces those names.
 *
 * @param {string} [url]
 * @returns {typeof FakeSharedWorker}
 */
function installFakeSharedWorker(url = WORKER_URL) {
    FakeSharedWorker.instances = [];
    FakeSharedWorker.silent = false;
    vi.stubGlobal('SharedWorker', FakeSharedWorker);
    const bootstrap = window.mediaUiBootstrap || (window.mediaUiBootstrap = {});
    bootstrap.mercure = {...(bootstrap.mercure || {}), workerUrl: url};
    return FakeSharedWorker;
}

export {FakePort, FakeSharedWorker, WORKER_URL, installFakeSharedWorker, lastPort};
