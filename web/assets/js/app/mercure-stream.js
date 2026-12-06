/**
 * The tab's end of the browser's single Mercure connection.
 *
 * Every live-update consumer registers a listener here instead of constructing its own
 * EventSource. The reason is the socket budget. The app is served over plain HTTP, so a
 * browser speaks HTTP/1.1 and holds at most six sockets per origin, and an SSE stream never
 * ends. Three streams per tab reached that ceiling at two tabs, and every further request to
 * the origin then waited for one of the six to close, which stalled new tabs and form posts
 * until the user closed a window.
 *
 * The socket itself lives in app/mercure-worker, which the browser runs as one SharedWorker
 * per origin however many tabs open it. One socket for the whole browser is therefore a
 * property of the worker rather than an election, and this module only attaches to it: it
 * names the tab's topics, names the event names the tab listens for, pings while the page is
 * alive and repeats the frames the worker sends back to the consumers here.
 *
 * An election is what this replaced. Leadership was an exclusive Web Lock, and Web Locks is a
 * secure-context API the browser exposes on https:// and on localhost and nowhere else, so on
 * the plain-HTTP address a LAN install is reached at, every tab fell to the standalone path
 * and held its own socket. The bug the lock was written to fix survived it, visible only off
 * localhost. SharedWorker has no such gate.
 *
 * The union of topics matters beyond correctness. Presence gating on the server suppresses a
 * publish to a topic nobody subscribes to, so a topic stays out of the URL until a tab asks
 * for it, and the worker subscribes over the union of every attached tab's topics.
 *
 * A browser with a dedicated Worker but no SharedWorker runs the same worker script per tab,
 * which is one socket per tab rather than three. A browser with neither has no live updates,
 * and both cases say so at warn, because a silent fallback is how the Web Lock version
 * shipped looking fixed.
 *
 * A SharedWorker that never answers `hello` is replaced by a dedicated Worker for this tab.
 * WebView2, the desktop window's engine on Windows, connects every page after the first to an
 * instance that ended with the page before it, which takes messages, answers none and raises no
 * error, so a page there opens a dedicated Worker from the start. One that
 * answers and opens no connection, while this page reaches the server, is replaced the same way.
 * The browser pane of Claude's desktop app gives a SharedWorker no network on a plain-HTTP LAN
 * address, which the worker finds with a fetch and reports as `nonet`, and the tab replaces it
 * at once.
 *
 * The worker reports a tab live once a socket is open that carries every topic the tab asked
 * for, and each turn to live runs the `onMercureOpen()` listeners, the first one included, so a
 * page reads again whatever was published before its own topics reached anyone.
 */

import {createLogger} from "app/debug";

const log = createLogger("mercure", "Mercure connection and event delivery");

/** How often this tab tells the worker it is still here. The worker drops a port silent for 150 s. */
const PING_MS = 15000;
/** Names the SharedWorker instance, so a second call reaches the same one. */
const WORKER_NAME = "media-ui-mercure";
/**
 * How long a SharedWorker has to answer `hello` before this tab opens a dedicated Worker.
 * The worker answers on receipt, which measured 8 to 17 ms in WebView2 on 2026-10-07.
 */
const HELLO_REPLY_MS = 3000;

/** Identifies this tab to the worker, which is how it separates one port's topics from another's. */
const tabId = Math.random().toString(36).slice(2) + Date.now().toString(36);

/** The page's own subscribe URL, which carries the topics the page needs. */
let subscribeUrl = "";
let started = false;
/** The worker object, which is what reports a load failure. */
/** @type {*} */
let worker = null;
/** The port to the worker. A SharedWorker's `port`, or a dedicated Worker itself. */
/** @type {*} */
let port = null;
/** Whether the worker reports its socket as open. */
let live = false;
/** The id of the last frame the worker delivered, which every listener's frame carries. */
let lastEventId = "";
/** @type {number | null} */
let pingTimerId = null;
/** Whether the worker has sent this tab anything, which is what proves it is running. */
let workerAnswered = false;
/** @type {number | null} */
let helloReplyTimerId = null;
/** The topic list last sent to the worker, joined for comparison. */
let sentTopicsKey = "";
/** Event names already announced to the worker, so a re-registration sends nothing. */
/** @type {Set<string>} */
const sentNames = new Set();

/** Topics this tab needs beyond its page's own, keyed by the consumer that asked. */
/** @type {Map<string, string[]>} */
const ownTopics = new Map();
/** @type {Map<string, Set<(frame: {type: string, data: *, lastEventId: string}) => void>>} */
const listeners = new Map();
/** Runs whenever the connection reaches the open state, including after an outage. */
/** @type {Set<() => void>} */
const openListeners = new Set();

/**
 * @param {string[]} values
 * @returns {string[]}
 */
function unique(values) {
    return Array.from(new Set(values));
}

/**
 * @param {string[] | undefined} a
 * @param {string[]} b
 * @returns {boolean}
 */
function sameList(a, b) {
    return Array.isArray(a) && a.length === b.length && a.every((value, index) => value === b[index]);
}

/**
 * Reads the topics out of a subscribe URL a server-rendered partial supplied.
 *
 * @param {string} url
 * @returns {string[]}
 */
function topicsOf(url) {
    try {
        return new URL(String(url || ""), window.location.origin).searchParams.getAll("match");
    } catch {
        return [];
    }
}

/**
 * The topics the page's own subscribe URL carries. They come from the server, where
 * MercureTopics is the one source for a topic string, so none is spelled again here.
 *
 * @returns {string[]}
 */
function pageTopics() {
    return topicsOf(subscribeUrl);
}

/** @returns {string[]} every topic this tab needs. */
function localTopics() {
    const all = pageTopics();
    ownTopics.forEach((topics) => topics.forEach((topic) => all.push(topic)));
    return unique(all);
}

/**
 * The page's subscribe URL with the parts the worker owns removed.
 *
 * The worker rebuilds the query from the union of every tab's topics and from the stream
 * position it is holding, so a topic or a last_event_id carried over from this page would be
 * a second opinion on both.
 *
 * @returns {string}
 */
function baseUrl() {
    try {
        const url = new URL(subscribeUrl, window.location.origin);
        url.searchParams.delete("match");
        url.searchParams.delete("last_event_id");
        return url.toString();
    } catch {
        return "";
    }
}

/**
 * Every event name the worker attaches, which is every name any tab announced.
 *
 * A tab announces all of the published names rather than only the ones its own page
 * registered. A consumer in another tab, such as a task monitor, is served by the same
 * socket, and an event name nothing anywhere listens for would never reach it. The list is
 * the map layout.php injects from MercureEvents, so there is one source for it.
 *
 * @returns {string[]}
 */
function knownEventNames() {
    const published = window.mediaUiBootstrap?.mercure?.events;
    const names = published && typeof published === "object" ? Object.values(published).map(String) : [];
    listeners.forEach((_handlers, name) => names.push(name));
    return unique(["message", ...names.filter((name) => name !== "")]);
}

/** @param {*} message */
function send(message) {
    if (!port) {
        return;
    }
    try {
        port.postMessage(message);
    } catch {
        // A port whose worker is gone carries nothing, and no caller can act on it.
    }
}

/**
 * Announces that the connection is open.
 *
 * A consumer that has to pull authoritative state after an outage listens here, because a
 * reconnect delivers no replay of what it missed.
 */
function announceOpen() {
    openListeners.forEach((handler) => {
        try {
            handler();
        } catch (error) {
            const errMsg = error instanceof Error ? error.message : String(error);
            log.debug("Mercure open listener threw.", {error: errMsg});
        }
    });
}

/**
 * The name of the performance mark set each time live updates open, so the wait from a page's
 * navigation to its first open can be read from `performance.getEntriesByName()` in any browser.
 */
const OPEN_MARK = "tabularr-live-updates-open";

/** @param {boolean} next */
function setLive(next) {
    if (live === next) {
        return;
    }
    live = next;
    if (live) {
        try {
            window.performance?.mark?.(OPEN_MARK);
        } catch {
            // A browser without User Timing still delivers the updates.
        }
        announceOpen();
    }
}

/**
 * Hands a frame to every listener registered for its event name.
 *
 * @param {string} name
 * @param {*} data
 */
function dispatch(name, data) {
    const set = listeners.get(name);
    if (!set) {
        return;
    }
    const frame = {type: name, data, lastEventId};
    set.forEach((handler) => {
        try {
            handler(frame);
        } catch (error) {
            const errMsg = error instanceof Error ? error.message : String(error);
            log.debug("Mercure listener threw.", {eventName: name, error: errMsg});
        }
    });
}

/** @param {*} event */
function onWorkerMessage(event) {
    const msg = event?.data;
    if (!msg || typeof msg !== "object") {
        return;
    }
    workerAnswered = true;
    if (msg.t === "ev") {
        if (typeof msg.i === "string" && msg.i !== "") {
            lastEventId = msg.i;
        }
        dispatch(String(msg.n || ""), msg.d);
        return;
    }
    if (msg.t === "state") {
        setLive(msg.live === true);
        return;
    }
    if (msg.t === "nonet") {
        void replaceSharedWorkerWithoutNetwork();
        return;
    }
    if (msg.t === "rehello") {
        // The worker no longer has this port. A page frozen past the silence window comes
        // back believing it is still attached, and only the worker can tell it otherwise.
        sendHello();
        return;
    }
    if (msg.t === "log") {
        // The worker is a classic script with no import, so app/debug is out of its reach and
        // its diagnostics are written here instead.
        log.debug(String(msg.m || ""), msg.c ?? null);
    }
}

/** Tells the worker this tab's topics, when they are not the ones it already has. */
function sendTopics() {
    const topics = localTopics();
    const key = topics.join("|");
    if (key === sentTopicsKey) {
        return;
    }
    sentTopicsKey = key;
    send({t: "topics", tab: tabId, topics});
}

/**
 * Where and how often the worker renews the hub cookie, as layout.php publishes them. The token
 * lasts an hour, and the worker keeps it fresh for as long as a tab is attached.
 *
 * @returns {{url: string, seconds: number}}
 */
function renewal() {
    const mercure = window.mediaUiBootstrap?.mercure;
    const seconds = Number(mercure?.renewSeconds);

    return {url: String(mercure?.renewUrl || ""), seconds: Number.isFinite(seconds) && seconds > 0 ? seconds : 0};
}

function sendHello() {
    const topics = localTopics();
    sentTopicsKey = topics.join("|");
    const names = knownEventNames();
    sentNames.clear();
    names.forEach((name) => sentNames.add(name));
    send({t: "hello", tab: tabId, base: baseUrl(), topics, names, renew: renewal()});
}

function startPing() {
    if (pingTimerId !== null) {
        return;
    }
    pingTimerId = window.setInterval(() => send({t: "ping", tab: tabId}), PING_MS);
}

function stopPing() {
    if (pingTimerId === null) {
        return;
    }
    window.clearInterval(pingTimerId);
    pingTimerId = null;
}

/**
 * Attaches this tab to the worker that holds the browser's socket.
 *
 * Every step that ends with fewer live updates than the previous one says so on the console
 * independently of the debug channel threshold. The Web Lock version fell to one socket
 * per tab in silence, which is why it looked fixed on localhost and was still broken on the
 * address the app is actually reached at, and a line in the console is what would have
 * shown that the moment anyone opened the page there.
 *
 * @returns {boolean} whether a port was obtained
 */
function connectWorker() {
    const url = workerUrl();
    if (url === "") {
        console.warn("[mercure] No worker URL in the page bootstrap. This tab gets no live updates.");
        return false;
    }
    try {
        if (typeof SharedWorker === "function" && !sharedWorkerDiesWithItsPage()) {
            const shared = new SharedWorker(url, {name: WORKER_NAME});
            attachWorker(shared, shared.port, url);
            return true;
        }
        if (typeof Worker === "function" && typeof SharedWorker === "function") {
            const dedicated = new Worker(url);
            attachWorker(dedicated, dedicated, url);
            console.warn("[mercure] WebView2 hands each page a SharedWorker that ended with the page before it. This window holds a connection of its own.");
            return true;
        }
        if (typeof Worker === "function") {
            // One worker per tab, so one socket per tab. It is the floor this module can
            // reach, and it is the ceiling that made the app freeze, so it is worth saying.
            const dedicated = new Worker(url);
            attachWorker(dedicated, dedicated, url);
            console.warn("[mercure] No SharedWorker in this browser. This tab holds a connection of its own.");
            return true;
        }
        console.warn("[mercure] No SharedWorker and no Worker in this browser. This tab gets no live updates.");
        return false;
    } catch (error) {
        const errMsg = error instanceof Error ? error.message : String(error);
        console.warn("[mercure] The worker was refused by the browser.", errMsg);
        worker = null;
        port = null;
        return false;
    }
}

/**
 * Whether this page runs in WebView2, the engine of the desktop window on Windows. Measured on
 * 2026-12-05 in that window, a SharedWorker a page connects to never answers the page that comes
 * after it: one under a new name answered in 26 ms on the first page and nothing after each of
 * two reloads, so every page load waited HELLO_REPLY_MS before it held a connection of its own.
 * WebView2 is the one engine with `window.chrome.webview`.
 *
 * @returns {boolean}
 */
function sharedWorkerDiesWithItsPage() {
    return Boolean(/** @type {*} */ (window).chrome?.webview);
}

/** @returns {string} the worker script URL layout.php publishes, or an empty string */
function workerUrl() {
    return String(window.mediaUiBootstrap?.mercure?.workerUrl || "");
}

/**
 * Makes one worker this tab's end of the connection.
 *
 * @param {*} next the worker object, which is what reports a load failure
 * @param {*} nextPort a SharedWorker's `port`, or a dedicated Worker itself
 * @param {string} url
 */
function attachWorker(next, nextPort, url) {
    worker = next;
    port = nextPort;
    // Setting onmessage starts a MessagePort, so nothing calls start() here.
    port.onmessage = onWorkerMessage;
    worker.onerror = () => console.warn("[mercure] The worker failed to load.", url);
}

/** Opens a dedicated Worker unless the SharedWorker answers `hello` within HELLO_REPLY_MS. */
function armHelloReplyCheck() {
    if (helloReplyTimerId !== null || typeof SharedWorker !== "function" || !(worker instanceof SharedWorker)) {
        return;
    }
    helloReplyTimerId = window.setTimeout(() => {
        helloReplyTimerId = null;
        if (!workerAnswered) {
            replaceSharedWorker("did not answer");
        } else if (!live) {
            void replaceUnconnectedSharedWorker();
        }
    }, HELLO_REPLY_MS);
}

/**
 * Whether this page reaches the server now, asked with a HEAD of the worker's own script, which
 * is small and needs no sign-in.
 *
 * @returns {Promise<boolean>}
 */
async function pageReachesServer() {
    const url = workerUrl();
    if (url === "") {
        return false;
    }
    try {
        const response = await fetch(new URL(url, window.location.origin).toString(), {method: "HEAD", cache: "no-store"});
        return response.ok;
    } catch {
        return false;
    }
}

/** Whether this tab still waits on a SharedWorker that is not live. */
function waitsOnSharedWorker() {
    return !live && typeof SharedWorker === "function" && worker instanceof SharedWorker;
}

/**
 * Asks again after HELLO_REPLY_MS whether the page reaches the server, while the tab still waits.
 *
 * A worker without a network never reconnects by itself, so a page that gave up after one check
 * the server could not answer, because it was restarting, stayed without live updates until it
 * was loaded again, and Settings → Script Tasks then kept a row at Checking.
 */
function checkReachAgainLater() {
    if (helloReplyTimerId !== null) {
        window.clearTimeout(helloReplyTimerId);
    }
    helloReplyTimerId = window.setTimeout(() => {
        helloReplyTimerId = null;
        if (waitsOnSharedWorker()) {
            void replaceUnconnectedSharedWorker();
        }
    }, HELLO_REPLY_MS);
}

/**
 * Replaces a SharedWorker that has no connection although this page reaches the server, and
 * asks again later while the server cannot be reached.
 *
 * @returns {Promise<void>}
 */
async function replaceUnconnectedSharedWorker() {
    if (!(await pageReachesServer())) {
        if (waitsOnSharedWorker()) {
            checkReachAgainLater();
        }
        return;
    }
    helloReplyTimerId = window.setTimeout(() => {
        helloReplyTimerId = null;
        if (!live) {
            send({t: "bye", tab: tabId});
            replaceSharedWorker("did not connect");
        }
    }, HELLO_REPLY_MS);
}

/**
 * Replaces a SharedWorker that reports it cannot fetch anything, when this page can. The browser
 * pane of Claude's desktop app gives a SharedWorker no network on a plain-HTTP LAN address, and
 * the worker says so a quarter of a second after its socket starts, so the page is live at once
 * rather than after the checks of HELLO_REPLY_MS. While the page cannot reach the server either,
 * it asks again later.
 *
 * @returns {Promise<void>}
 */
async function replaceSharedWorkerWithoutNetwork() {
    if (!waitsOnSharedWorker()) {
        return;
    }
    if (!(await pageReachesServer())) {
        if (waitsOnSharedWorker()) {
            checkReachAgainLater();
        }
        return;
    }
    if (!waitsOnSharedWorker()) {
        return;
    }
    if (helloReplyTimerId !== null) {
        window.clearTimeout(helloReplyTimerId);
        helloReplyTimerId = null;
    }
    send({t: "bye", tab: tabId});
    replaceSharedWorker("has no network");
}

/**
 * Replaces the SharedWorker with a dedicated Worker for this tab.
 *
 * That costs this tab a socket of its own, which the warning says, and keeps live updates.
 *
 * @param {string} what what the SharedWorker did, for the console
 */
function replaceSharedWorker(what) {
    if (!port) {
        return;
    }
    try {
        port.close();
    } catch {
        // A port to a dead worker has nothing to release.
    }
    worker = null;
    port = null;
    const url = workerUrl();
    if (typeof Worker !== "function") {
        console.warn(`[mercure] The SharedWorker ${what} and this browser has no Worker. This tab gets no live updates.`);
        return;
    }
    try {
        const dedicated = new Worker(url);
        attachWorker(dedicated, dedicated, url);
    } catch (error) {
        const errMsg = error instanceof Error ? error.message : String(error);
        console.warn(`[mercure] The SharedWorker ${what} and a Worker was refused. This tab gets no live updates.`, errMsg);
        return;
    }
    console.warn(`[mercure] The SharedWorker ${what}. This tab holds a connection of its own.`);
    sendHello();
}

function handlePageHide() {
    // The worker drops this port's topics at once rather than waiting out the silence, so a
    // closed tab stops holding a subscription the server's presence gate reads as wanted.
    send({t: "bye", tab: tabId});
    stopPing();
    live = false;
}

/**
 * @param {PageTransitionEvent} event
 */
function handlePageShow(event) {
    if (!event?.persisted || !started) {
        return;
    }
    // A tab restored from the back/forward cache holds the same port, and the `bye` it sent
    // on the way out withdrew it. Saying hello again is what re-registers it.
    sendHello();
    startPing();
}

/**
 * Withdraws this tab from the browser's Mercure connection until the page loads again.
 *
 * The desktop window calls it when its Server is stopping or restarting. The worker closes the
 * socket once no tab is attached, and a socket left open holds the Server's shutdown to its
 * whole grace period. The reload that follows the Server's return attaches again.
 */
function detachMercureStream() {
    if (!started) {
        return;
    }
    handlePageHide();
}

/**
 * Starts this tab's participation in the browser's Mercure connection.
 *
 * @param {string} url the page's subscribe URL, topics included
 */
function startMercureStream(url) {
    subscribeUrl = String(url || "");
    if (subscribeUrl === "" || started) {
        return;
    }
    started = true;
    if (!connectWorker()) {
        return;
    }
    window.addEventListener("pagehide", handlePageHide);
    window.addEventListener("pageshow", /** @type {(e: Event) => void} */ (handlePageShow));
    sendHello();
    armHelloReplyCheck();
    startPing();
}

/**
 * Registers a listener for one Mercure event name.
 *
 * The handler receives a frame shaped like the MessageEvent an EventSource would deliver,
 * carrying `type`, `data` and `lastEventId`, so nothing downstream had to change when the
 * socket moved into a worker.
 *
 * @param {string} name
 * @param {(frame: {type: string, data: *, lastEventId: string}) => void} handler
 * @returns {() => void} removes this listener
 */
function onMercureEvent(name, handler) {
    const key = String(name || "");
    if (key === "" || typeof handler !== "function") {
        return () => {
        };
    }
    let set = listeners.get(key);
    if (!set) {
        set = new Set();
        listeners.set(key, set);
    }
    set.add(handler);
    if (started && !sentNames.has(key)) {
        sentNames.add(key);
        send({t: "names", names: [key]});
    }
    return () => {
        listeners.get(key)?.delete(handler);
    };
}

/**
 * Adds the topics one consumer needs, which reopens the worker's socket when they are new.
 *
 * The topics are read out of the subscribe URL the server rendered for that consumer, so
 * MercureTopics stays the only place a topic string is spelled.
 *
 * @param {string} key names the consumer, so its topics can be withdrawn again
 * @param {string} url a subscribe URL carrying the topics
 */
function addMercureTopicsFromUrl(key, url) {
    const topics = topicsOf(url);
    if (topics.length === 0) {
        removeMercureTopics(key);
        return;
    }
    if (sameList(ownTopics.get(key), topics)) {
        return;
    }
    ownTopics.set(key, topics);
    sendTopics();
}

/**
 * Withdraws one consumer's topics, so the server stops publishing to a topic nobody reads.
 *
 * @param {string} key
 */
function removeMercureTopics(key) {
    if (!ownTopics.delete(key)) {
        return;
    }
    sendTopics();
}

/**
 * Registers a listener for the connection reaching the open state.
 *
 * @param {() => void} handler
 * @returns {() => void} removes this listener
 */
function onMercureOpen(handler) {
    if (typeof handler !== "function") {
        return () => {
        };
    }
    openListeners.add(handler);
    return () => {
        openListeners.delete(handler);
    };
}

/**
 * Whether live updates are arriving, which is what a fallback poll's gate asks.
 *
 * It is the worker's own report, and the worker reports open only from the socket's onopen.
 * A hub that accepts the connection and then answers nothing leaves the socket connecting,
 * which reads as not live here, so the fallback poll arms.
 *
 * @returns {boolean}
 */
function isMercureLive() {
    return live;
}

/**
 * Resets every piece of module state. Tests call it between cases, and nothing else does.
 */
function resetMercureStreamForTests() {
    stopPing();
    if (helloReplyTimerId !== null) {
        window.clearTimeout(helloReplyTimerId);
        helloReplyTimerId = null;
    }
    workerAnswered = false;
    window.removeEventListener("pagehide", handlePageHide);
    window.removeEventListener("pageshow", /** @type {(e: Event) => void} */ (handlePageShow));
    if (port && typeof port.close === "function") {
        try {
            port.close();
        } catch {
            // It is already closed.
        }
    }
    port = null;
    worker = null;
    listeners.clear();
    openListeners.clear();
    ownTopics.clear();
    sentNames.clear();
    subscribeUrl = "";
    started = false;
    live = false;
    lastEventId = "";
    sentTopicsKey = "";
}

export {
    addMercureTopicsFromUrl,
    detachMercureStream,
    isMercureLive,
    onMercureEvent,
    onMercureOpen,
    removeMercureTopics,
    resetMercureStreamForTests,
    startMercureStream,
};
