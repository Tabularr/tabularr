/**
 * The browser's one Mercure socket.
 *
 * This runs as a SharedWorker, which the browser keeps to one instance per origin however
 * many tabs open it, so every tab shares one EventSource by construction and nothing elects
 * a holder. The reason is the socket budget. The app is served over plain HTTP, so a browser
 * speaks HTTP/1.1 and holds at most six sockets per origin, and an SSE stream never ends. A
 * socket per tab reached that ceiling at six tabs, and every further request to the origin
 * then waited for one of them to close.
 *
 * Web Locks was the previous election and is a secure-context API. It exists on https://
 * and on localhost and nowhere else, so on the plain-HTTP origin a LAN install is reached at,
 * every tab fell to the standalone path and held its own socket. SharedWorker has no such
 * gate.
 *
 * Each tab attaches over a MessagePort, names its topics and the event names it listens
 * for, and pings while it lives. The worker subscribes over the union of every tab's topics,
 * repeats each frame to every port, and reports whether the socket is open. A port that
 * stops pinging is dropped, because a discarded tab sends no farewell and a topic left
 * subscribed defeats the server's presence gate. A dropped port that speaks again is asked
 * to say hello, because a page can be frozen and thawed rather than discarded.
 *
 * A browser with a dedicated Worker but no SharedWorker runs this same script once per tab,
 * with the global scope standing in for the port. That is one socket per tab, which is the
 * floor this file can reach alone.
 *
 * It is a classic worker script, with no import and no export. A module SharedWorker is not
 * available in every browser this app runs in, and the page's import map does not reach a
 * worker either. app/core is therefore out of reach, so diagnostics travel to the tabs as
 * `log` messages and app/mercure-stream writes them.
 */
(() => {
    /** First reconnect delay after the browser abandons the connection. */
    const RECONNECT_BASE_DELAY_MS = 1000;
    /** The backoff ceiling. No wait between reconnect attempts is longer than this. */
    const RECONNECT_MAX_DELAY_MS = 30000;
    /** Topic changes inside this window reopen the connection once. */
    const TOPIC_SETTLE_MS = 150;
    /**
     * A tab silent this long is treated as gone. app/mercure-stream pings every 15 s.
     *
     * The margin is for timer throttling rather than for a slow machine. A browser runs a
     * hidden page's timers at most once a minute once it has been hidden a few minutes, so a
     * background tab pings about once a minute however often it asks to, and a threshold
     * anywhere near the ping interval drops every tab the user is not looking at. Those are
     * most of the tabs, and dropping one withdraws its topics from the subscription.
     */
    const PORT_SILENCE_MS = 150000;
    /** How often silent ports are looked for. */
    const SWEEP_MS = 30000;
    /** EventSource.CLOSED, written as a number so a test needs no EventSource global. */
    const CLOSED = 2;
    /**
     * How long a socket may stay connecting before the worker asks whether it can reach the
     * network at all. A socket that the server answers opens in tens of milliseconds, so a probe
     * runs only where something is wrong. The browser pane of Claude's desktop app gives a
     * SharedWorker on a plain-HTTP LAN address no network: its socket never opens and never
     * fails, while a fetch fails at once, and the probe is how a tab learns that in a quarter of
     * a second rather than after its own checks of several seconds.
     */
    const NETWORK_PROBE_MS = 250;

    /**
     * What a tab's end looks like from here. A MessagePort in a SharedWorker and the global
     * scope in a dedicated Worker both fit.
     *
     * @typedef {{postMessage: (message: *) => void, onmessage: ((event: *) => void) | null}} Port
     */

    /** Every attached tab, with the topics it asked for and when it last spoke. */
    /**
     * `sent` is the liveness last reported to the tab, and null until one is.
     *
     * @type {Map<Port, {tab: string, topics: string[], lastSeen: number, sent: boolean | null}>}
     */
    const ports = new Map();
    /** The subscribe URL with its topics removed, as the latest tab supplied it. */
    let base = "";
    /** Every event name any tab listens for. The unnamed frame is always attached. */
    /** @type {Set<string>} */
    const names = new Set(["message"]);
    /** @type {EventSource | null} */
    let source = null;
    /** Event names attached to the open socket, reset on every reopen. */
    /** @type {Set<string>} */
    const attachedNames = new Set();
    /** Resumes the stream where a reopen left it, so a topic change loses no frame. */
    let lastEventId = "";
    /** The topic list the newest socket was built from, joined for comparison. */
    let openTopicsKey = "";
    /** Whether a socket is open, which is half of whether a tab is live. */
    let socketOpen = false;
    /**
     * The topics the socket that last opened carries, which is the other half. A tab whose
     * topics are not all in it is not live yet, because frames on its own topics have not
     * reached anyone, and it reads its state again once a socket that carries them opens.
     *
     * @type {Set<string>}
     */
    let coveredTopics = new Set();
    /** @type {ReturnType<typeof setTimeout> | null} */
    let probeTimerId = null;
    let reconnectAttempts = 0;
    /** @type {ReturnType<typeof setTimeout> | null} */
    let reconnectTimerId = null;
    /** @type {ReturnType<typeof setTimeout> | null} */
    let topicTimerId = null;
    /** @type {ReturnType<typeof setInterval> | null} */
    let sweepTimerId = null;
    /** The address that renews the hub cookie, as the latest tab supplied it. */
    let renewUrl = "";
    /** How often the cookie is renewed, in milliseconds. */
    let renewMs = 0;
    /** @type {ReturnType<typeof setInterval> | null} */
    let renewTimerId = null;
    /**
     * Whether the server refused a renewal, which means this browser is no longer signed in.
     * Nothing reconnects until a tab says hello again, which a page loaded after signing in does.
     */
    let signedOut = false;
    /**
     * The renewal a hello runs while a refusal holds, so the socket opens only once the server
     * says this browser is signed in again. A thawed tab or one restored by Back also says hello.
     *
     * @type {Promise<void> | null}
     */
    let signInCheck = null;

    /**
     * @param {string[]} values
     * @returns {string[]}
     */
    function unique(values) {
        return Array.from(new Set(values));
    }

    /** @returns {string[]} every topic any tab needs, in a stable order. */
    function unionTopics() {
        /** @type {string[]} */
        const all = [];
        ports.forEach((entry) => entry.topics.forEach((topic) => all.push(topic)));
        return unique(all).sort();
    }

    /**
     * @param {string[]} topics
     * @returns {string}
     */
    function buildUrl(topics) {
        const url = new URL(base);
        url.searchParams.delete("match");
        url.searchParams.delete("last_event_id");
        topics.forEach((topic) => url.searchParams.append("match", topic));
        if (lastEventId !== "") {
            url.searchParams.set("last_event_id", lastEventId);
        }
        return url.toString();
    }

    /**
     * @param {Port} port
     * @param {*} message
     */
    function send(port, message) {
        try {
            port.postMessage(message);
        } catch {
            // A port whose document is gone carries nothing, and the sweep drops it.
        }
    }

    /** @param {*} message */
    function broadcast(message) {
        ports.forEach((_entry, port) => send(port, message));
    }

    /**
     * @param {string} level
     * @param {string} message
     * @param {*} [context]
     */
    function log(level, message, context) {
        broadcast({t: "log", l: level, m: message, c: context ?? null});
    }

    /**
     * Whether a tab is live: a socket is open and carries every topic the tab asked for.
     *
     * @param {{topics: string[]}} entry
     * @returns {boolean}
     */
    function isPortLive(entry) {
        return socketOpen && entry.topics.every((topic) => coveredTopics.has(topic));
    }

    /**
     * Tells each tab whose liveness changed. A tab that turns live reads its state again,
     * because nothing published before then reached it.
     */
    function reportStates() {
        ports.forEach((entry, port) => {
            const live = isPortLive(entry);
            if (entry.sent === live) {
                return;
            }
            entry.sent = live;
            send(port, {t: "state", live});
        });
    }

    /**
     * @param {boolean} open
     * @param {string[]} [topics] the topics of the socket that opened
     */
    function setSocketOpen(open, topics) {
        socketOpen = open;
        if (open && topics) {
            coveredTopics = new Set(topics);
        }
        if (!open) {
            coveredTopics = new Set();
        }
        reportStates();
    }

    function cancelNetworkProbe() {
        if (probeTimerId !== null) {
            clearTimeout(probeTimerId);
            probeTimerId = null;
        }
    }

    /**
     * Asks, once the socket has stayed connecting for NETWORK_PROBE_MS, whether this worker can
     * fetch anything, and tells every tab when it cannot. A tab whose own page reaches the server
     * then holds a connection of its own, because this worker never will. A server that is down
     * fails the probe too, and the tab tells the two apart by trying itself.
     *
     * @param {EventSource} es
     */
    function armNetworkProbe(es) {
        cancelNetworkProbe();
        if (typeof fetch !== "function") {
            return;
        }
        probeTimerId = setTimeout(() => {
            probeTimerId = null;
            if (source !== es || socketOpen) {
                return;
            }
            // The worker's own script is small, served by the same server, and needs no sign-in.
            fetch(String(scope.location?.href || ""), {method: "HEAD", cache: "no-store"}).catch(() => {
                if (source === es && !socketOpen) {
                    broadcast({t: "nonet"});
                }
            });
        }, NETWORK_PROBE_MS);
    }

    /**
     * @param {string} name
     * @param {*} event
     */
    function handleSseFrame(name, event) {
        const frameId = typeof event?.lastEventId === "string" ? event.lastEventId : "";
        if (frameId !== "") {
            lastEventId = frameId;
        }
        broadcast({t: "ev", n: name, d: event?.data, i: lastEventId});
    }

    /**
     * @param {EventSource} es
     * @param {string} name
     */
    function attachEventName(es, name) {
        if (attachedNames.has(name)) {
            return;
        }
        attachedNames.add(name);
        if (name === "message") {
            es.onmessage = (event) => handleSseFrame("message", event);
            return;
        }
        es.addEventListener(name, (event) => handleSseFrame(name, event));
    }

    /** @param {*} list */
    function mergeNames(list) {
        if (!Array.isArray(list)) {
            return;
        }
        list.forEach((value) => {
            const name = String(value || "");
            if (name === "" || names.has(name)) {
                return;
            }
            names.add(name);
            if (source) {
                attachEventName(source, name);
            }
        });
    }

    function closeSocket() {
        if (!source) {
            return;
        }
        try {
            source.close();
        } catch {
            // It is already closed.
        }
        source = null;
        attachedNames.clear();
        cancelNetworkProbe();
    }

    function scheduleReconnect() {
        if (reconnectTimerId !== null || signedOut) {
            return;
        }
        const delayMs = Math.min(RECONNECT_BASE_DELAY_MS * (2 ** reconnectAttempts), RECONNECT_MAX_DELAY_MS);
        reconnectAttempts++;
        log("warn", "Mercure connection closed. Reconnect scheduled.", {delayMs, attempt: reconnectAttempts});
        reconnectTimerId = setTimeout(() => {
            reconnectTimerId = null;
            if (ports.size === 0) {
                return;
            }
            if (renewUrl === "") {
                openSocket();
                return;
            }
            // The hub closes a subscription whose token has expired, so the cookie is renewed
            // before the socket opens again, in case no renewal ran while the page was asleep.
            void renewToken().then((allowed) => {
                if (allowed && ports.size > 0 && !signedOut) {
                    openSocket();
                }
            });
        }, delayMs);
    }

    function startRenew() {
        if (renewTimerId !== null || renewUrl === "" || renewMs <= 0) {
            return;
        }
        renewTimerId = setInterval(() => {
            void renewToken();
        }, renewMs);
    }

    function stopRenew() {
        if (renewTimerId === null) {
            return;
        }
        clearInterval(renewTimerId);
        renewTimerId = null;
    }

    /**
     * Asks the server for a fresh hub cookie, which it sets on any signed-in request.
     *
     * A refusal, as a 401, a 403 or a redirect to the sign-in page, means this browser is no
     * longer signed in, so the socket closes and nothing reconnects. A network failure says
     * nothing about the sign-in, and the reconnect that follows it tries again.
     *
     * @returns {Promise<boolean>} whether the socket may open
     */
    async function renewToken() {
        if (renewUrl === "" || signedOut) {
            return !signedOut;
        }
        /** @type {Response} */
        let response;
        try {
            response = await fetch(renewUrl, {credentials: "same-origin", cache: "no-store", redirect: "manual"});
        } catch {
            return true;
        }
        if (response.type === "opaqueredirect" || response.status === 401 || response.status === 403) {
            stopAsSignedOut();
            return false;
        }

        return true;
    }

    /**
     * Asks the server once whether this browser is signed in again, after a refusal, and opens
     * the socket only when it renews the cookie. A refusal keeps everything shut, which is what
     * a tab thawed or restored after a sign-out meets.
     */
    function confirmSignIn() {
        if (signInCheck !== null) {
            return;
        }
        signedOut = false;
        signInCheck = renewToken().then((allowed) => {
            signInCheck = null;
            if (allowed && ports.size > 0) {
                startRenew();
                openSocket();
            }
        });
    }

    function stopAsSignedOut() {
        if (signedOut) {
            return;
        }
        signedOut = true;
        stopRenew();
        if (reconnectTimerId !== null) {
            clearTimeout(reconnectTimerId);
            reconnectTimerId = null;
        }
        closeSocket();
        setSocketOpen(false);
        log("warn", "The server would not renew the live-update token, so this browser is no longer signed in. Live updates stop until a page loads again.");
    }

    /**
     * Opens the socket over the current union of topics.
     *
     * withCredentials is set, because the hub does not run anonymous and the HttpOnly
     * cookie MercureSubscriberCookie writes authorizes the
     * subscription. A same-origin request would send it anyway, and this is what keeps a
     * configured cross-origin `mercure_subscribe_url` working.
     */
    function openSocket() {
        closeSocket();
        // A reconnect still pending would open a second socket on top of this one, which is
        // the case where a topic change lands during an outage.
        if (reconnectTimerId !== null) {
            clearTimeout(reconnectTimerId);
            reconnectTimerId = null;
        }
        // A refused renewal holds every path here shut, a topic change or a closing tab included,
        // because the cookie it would subscribe with can outlive the sign-in by up to an hour.
        if (base === "" || ports.size === 0 || signedOut || signInCheck !== null) {
            return;
        }
        const topics = unionTopics();
        openTopicsKey = topics.join("|");
        // A socket reopened for a change of topics resumes from the last frame, so a tab whose
        // topics the old one carried misses nothing and stays live. With no frame yet there is
        // nothing to resume from, and every tab reads its state again once the new one opens.
        if (lastEventId === "" && socketOpen) {
            setSocketOpen(false);
        }
        try {
            const es = new EventSource(buildUrl(topics), {withCredentials: true});
            source = es;
            names.forEach((name) => attachEventName(es, name));
            armNetworkProbe(es);
            es.onopen = () => {
                if (source !== es) {
                    return;
                }
                cancelNetworkProbe();
                reconnectAttempts = 0;
                setSocketOpen(true, topics);
                log("log", "Mercure connection open.", {topicCount: topics.length, tabCount: ports.size});
            };
            es.onerror = () => {
                // A socket this worker has already replaced reports nothing worth acting on,
                // and treating its close as an outage would reconnect over a healthy one.
                if (source !== es) {
                    return;
                }
                // Every tab hears of the drop, also while the browser retries on its own, so the
                // reopening announces itself and each tab reads again what it missed meanwhile.
                setSocketOpen(false);
                // CLOSED means the browser will not retry on its own, so this takes over.
                // CONNECTING means its own retry is already in flight.
                if (es.readyState === CLOSED) {
                    cancelNetworkProbe();
                    scheduleReconnect();
                }
            };
        } catch (error) {
            const errMsg = error instanceof Error ? error.message : String(error);
            log("warn", "Mercure connection refused by the browser.", {error: errMsg});
            source = null;
        }
    }

    /**
     * Reopens the socket when the union of topics has changed, once per settle window.
     *
     * A burst of tabs opened together, or a modal opening in one tab as one closes in
     * another, costs a single reopen, and last_event_id carries the stream across it.
     */
    function scheduleTopicSync() {
        if (topicTimerId !== null) {
            return;
        }
        topicTimerId = setTimeout(() => {
            topicTimerId = null;
            if (ports.size === 0 || unionTopics().join("|") === openTopicsKey) {
                return;
            }
            openSocket();
        }, TOPIC_SETTLE_MS);
    }

    function stopSweep() {
        if (sweepTimerId === null) {
            return;
        }
        clearInterval(sweepTimerId);
        sweepTimerId = null;
    }

    /** @param {Port} port */
    function dropPort(port) {
        if (!ports.delete(port)) {
            return;
        }
        if (ports.size === 0) {
            // The browser ends a SharedWorker once its last document is gone, but a
            // dedicated one lives on with its tab in the back/forward cache, and a socket
            // held for a frozen page serves nobody.
            closeSocket();
            setSocketOpen(false);
            stopSweep();
            stopRenew();
            return;
        }
        scheduleTopicSync();
    }

    /**
     * Takes the renewal address and interval a tab sent. A change of interval restarts the
     * timer, and a hello without them, from a page of an older version, leaves both as they are.
     *
     * @param {*} renew
     */
    function applyRenewal(renew) {
        const url = String(renew?.url || "");
        const seconds = Number(renew?.seconds);
        if (url === "" || !Number.isFinite(seconds) || seconds <= 0) {
            return;
        }
        if (url === renewUrl && seconds * 1000 === renewMs) {
            return;
        }
        renewUrl = url;
        renewMs = seconds * 1000;
        stopRenew();
    }

    /** Drops every port that has stopped pinging. */
    function sweep() {
        const now = Date.now();
        const silent = [];
        ports.forEach((entry, port) => {
            if (now - entry.lastSeen > PORT_SILENCE_MS) {
                silent.push(port);
            }
        });
        silent.forEach((port) => dropPort(port));
    }

    function startSweep() {
        if (sweepTimerId !== null) {
            return;
        }
        sweepTimerId = setInterval(sweep, SWEEP_MS);
    }

    /**
     * @param {Port} port
     * @param {*} msg
     */
    function handleMessage(port, msg) {
        if (!msg || typeof msg !== "object") {
            return;
        }
        const now = Date.now();
        if (msg.t === "hello") {
            const topics = Array.isArray(msg.topics) ? msg.topics.map(String) : [];
            ports.set(port, {tab: String(msg.tab || ""), topics, lastSeen: now, sent: null});
            const nextBase = String(msg.base || "");
            if (nextBase !== "" && nextBase !== base) {
                base = nextBase;
                openTopicsKey = "";
            }
            mergeNames(msg.names);
            applyRenewal(msg.renew);
            // The state goes to this port alone. It is what a tab joining an open socket
            // reads its liveness from, and the others already know.
            reportStates();
            startSweep();
            if (signedOut) {
                confirmSignIn();
            } else if (signInCheck === null) {
                startRenew();
                if (source === null) {
                    // The common case is the first tab, which opens at once. A burst of tabs
                    // opened together folds into the settle window from the second one on.
                    openSocket();
                } else {
                    scheduleTopicSync();
                }
            }
            return;
        }
        if (msg.t === "bye") {
            dropPort(port);
            return;
        }
        if (msg.t === "names") {
            // A name is worth attaching whoever announced it, because the socket is shared
            // and the tab it matters to is not necessarily the one that spoke.
            mergeNames(msg.names);
            return;
        }
        const entry = ports.get(port);
        if (!entry) {
            // A port still speaking without an entry was dropped while its page was alive,
            // which a page frozen past the silence window is. Nothing else would bring it
            // back: it believes it is attached, so it re-announces nothing on its own, and
            // its listeners would stay silent for the rest of that tab's life.
            send(port, {t: "rehello"});
            return;
        }
        if (msg.t === "topics") {
            entry.topics = Array.isArray(msg.topics) ? msg.topics.map(String) : [];
            entry.lastSeen = now;
            reportStates();
            scheduleTopicSync();
            return;
        }
        if (msg.t === "ping") {
            entry.lastSeen = now;
        }
    }

    /** @param {Port} port */
    function attachPort(port) {
        port.onmessage = (event) => handleMessage(port, event?.data);
    }

    // The global scope, untyped because the DOM library this project checks against has
    // no worker scope, and the two hosts below are what the file has to serve.
    const scope = /** @type {*} */ (self);

    // A SharedWorker receives one connect event per tab, each with a fresh port.
    scope.onconnect = (/** @type {*} */ event) => {
        const port = event?.ports?.[0];
        if (port) {
            attachPort(port);
        }
    };

    // A dedicated Worker has no connect event, and its global scope is the port. In a
    // SharedWorker this handler is never called.
    scope.onmessage = (/** @type {*} */ event) => handleMessage(scope, event?.data);
})();
