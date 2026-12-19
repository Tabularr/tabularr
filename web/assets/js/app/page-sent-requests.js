/**
 * Marks every request a page sends by itself, so Tabularr can tell a page that refreshes itself
 * from a person who uses the app.
 *
 * Release Idle Memory gives the web workers' memory back once nobody has used the app for its
 * idle window, and the server decides that from the requests it serves. An open page keeps
 * asking for its own parts with nobody at it: a live update refreshes the task activity and the
 * status cards, a timer asks again whether the library figures are ready, and a reconnect asks for
 * everything again. When each of those counted as use, one open tab kept every worker from its
 * release for as long as a task ran. So a request carries {@link PAGE_SENT_HEADER} unless a person
 * did something in the page in the {@link PERSON_GRACE_MS} before it was sent, and the server
 * counts a marked request as use no more than it counts an uptime probe.
 *
 * A person's use is told from the page's own by what the person does, rather than from a list of
 * the requests a page sends by itself, because every request HTMX sends and every `fetch()` passes
 * through here, so a refresh added later is marked without anyone having to list it. What a person
 * does is a pointer press, a key, the mouse wheel, a touch, and the page itself being opened or
 * brought to the front, which {@link PERSON_INPUT_EVENTS} and {@link installPageSentRequests}
 * name. A click, typing, a dialog that opens, a scroll that loads rows, and an action all begin
 * with one of them, and the requests they send leave inside the grace, debounced typing included.
 * A live update that arrives in the same few seconds counts as well, which costs nothing, because
 * the person's own request already counted.
 *
 * The header goes only to Tabularr's own address, because a custom header on a request to another
 * site makes the browser ask that site first whether it accepts it.
 */

/** The request header that says a page sent the request by itself. The server reads the same name. */
export const PAGE_SENT_HEADER = "X-Tabularr-Sent-By-Page";

/**
 * How long after a person's input the page's requests still count as that person's. It covers a
 * search field's debounce and a dialog's own parts, which leave within a second of the click.
 */
export const PERSON_GRACE_MS = 3000;

/** The inputs that only a person makes. Each is read on the way down, before any handler sends. */
export const PERSON_INPUT_EVENTS = Object.freeze(["pointerdown", "keydown", "wheel", "touchstart"]);

/**
 * The clock of a person's last input in one page.
 *
 * @param {() => number} now milliseconds on a clock that only moves forward
 */
export function createPersonClock(now) {
    let lastInputAt = now();

    return {
        /** Records that a person did something in the page now. */
        personActed() {
            lastInputAt = now();
        },
        /** Whether a request sent now is the page's own, because no person acted in the grace. */
        sentByPage() {
            return now() - lastInputAt > PERSON_GRACE_MS;
        },
    };
}

/**
 * Whether `url` is Tabularr's own address, the only one that is told.
 *
 * @param {RequestInfo|URL|string|undefined} url
 * @param {string} origin the page's own origin
 * @param {string} base the page's address, against which a relative address resolves
 */
export function isOwnAddress(url, origin, base) {
    const text = typeof url === "string" ? url
        : url instanceof URL ? url.href
            : url && typeof url === "object" && "url" in url ? String(url.url)
                : "";
    try {
        return new URL(text, base).origin === origin;
    } catch {
        return false;
    }
}

/**
 * The `fetch()` arguments with {@link PAGE_SENT_HEADER} added when the page sends the request by
 * itself to Tabularr's own address, and the same arguments otherwise.
 *
 * @param {ReturnType<typeof createPersonClock>} clock
 * @param {Parameters<typeof fetch>} args
 * @param {string} origin
 * @param {string} base
 * @returns {Parameters<typeof fetch>}
 */
export function markFetch(clock, args, origin, base) {
    const [input, init] = args;
    if (!clock.sentByPage() || !isOwnAddress(input, origin, base)) {
        return args;
    }
    const fromRequest = typeof Request === "function" && input instanceof Request ? input.headers : undefined;
    const headers = new Headers(init?.headers ?? fromRequest);
    headers.set(PAGE_SENT_HEADER, "1");

    return [input, {...init, headers}];
}

/**
 * Starts the clock for this page, and marks every request HTMX sends from it. The page's own
 * opening counts as a person's input, and so does the page coming to the front again.
 *
 * @param {Document} doc
 * @param {() => number} [now]
 */
export function installPageSentRequests(doc, now = () => performance.now()) {
    const clock = createPersonClock(now);
    for (const type of PERSON_INPUT_EVENTS) {
        doc.addEventListener(type, () => clock.personActed(), {capture: true, passive: true});
    }
    doc.addEventListener("visibilitychange", () => {
        if (doc.visibilityState === "visible") {
            clock.personActed();
        }
    });
    doc.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {{headers?: Record<string, string>, path?: string}|null} */ (/** @type {CustomEvent} */ (event).detail);
        const view = doc.defaultView;
        if (detail && detail.headers && view && clock.sentByPage()
            && isOwnAddress(detail.path, view.location.origin, view.location.href)) {
            detail.headers[PAGE_SENT_HEADER] = "1";
        }
    });

    return clock;
}
