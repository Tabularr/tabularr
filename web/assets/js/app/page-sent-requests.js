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
 * does is a pointer press or release, a key, the mouse wheel, a touch, a drag and its drop, text
 * that the browser puts in a field without a key press, and the page itself being opened or
 * brought to the front, which {@link PERSON_INPUT_EVENTS}, {@link TEXT_ENTRY_EVENT}, and
 * {@link installPageSentRequests} name. A click, typing, a dialog that opens, a scroll that loads
 * rows, and an action all begin with one of them, and the requests they send leave inside the
 * grace, debounced typing included. A live update that arrives in the same few seconds counts as
 * well, which costs nothing, because the person's own request already counted.
 *
 * A video or audio that plays in the page is a person watching or listening, so it counts as the
 * person's input for as long as it plays, and the segments and the keep-alive the player asks for
 * then count as use. A paused player is not, so a paused video left in a tab keeps nothing awake.
 *
 * A person can use a page for a long time without the page sending anything: typing a long text
 * into a dialog's form, or watching a video the browser has already loaded. The server sees no
 * request then, so after the person acts the page sends {@link PRESENCE_PATH} once, when nothing
 * of the person's has gone to the server for {@link PRESENCE_NOTE_MS}, and that request counts as
 * use. A click that sends its own request sends no note, because the note waits out the grace and
 * looks again.
 *
 * The header goes only to Tabularr's own address, because a custom header on a request to another
 * site makes the browser ask that site first whether it accepts it.
 */

import {hearInPageAndWindow} from "app/player-runtime";

/** The request header that says a page sent the request by itself. The server reads the same name. */
export const PAGE_SENT_HEADER = "X-Tabularr-Sent-By-Page";

/**
 * How long after a person's input the page's requests still count as that person's. It covers a
 * search field's debounce and a dialog's own parts, which leave within a second of the click.
 */
export const PERSON_GRACE_MS = 3000;

/**
 * The inputs that only a person makes. Each is read on the way down, before any handler sends. A
 * drag fires no pointer event between its start and its drop, so the drop is named as well.
 */
export const PERSON_INPUT_EVENTS = Object.freeze(["pointerdown", "pointerup", "keydown", "wheel", "touchstart", "dragstart", "drop"]);

/**
 * The event a field fires when its text changes. Dictation, an on-screen keyboard, and an autofill
 * pick put text in a field with no key press, so this event is a person's too, but only when the
 * browser made it, because the page fires untrusted ones itself when a picker writes its choice
 * into a field. {@link isPersonInput} tells the two apart.
 */
export const TEXT_ENTRY_EVENT = "input";

/**
 * Whether an event that {@link installPageSentRequests} listens for is a person's: every one is,
 * except an input event the page fired itself.
 *
 * @param {{type: string, isTrusted: boolean}} event
 * @returns {boolean}
 */
export function isPersonInput(event) {
    return event.type !== TEXT_ENTRY_EVENT || event.isTrusted;
}

/**
 * The event a playing video or audio fires several times a second, and never while it is paused.
 * It does not bubble, so it is read on the way down.
 */
export const PLAYING_EVENT = "timeupdate";

/** The address of the presence note, which answers with nothing and counts as use. The server reads the same path. */
export const PRESENCE_PATH = "/ui/system/presence";

/**
 * How long a person may act without anything of theirs reaching the server before the page sends
 * a presence note. The shortest idle window Release Idle Memory takes is five minutes, so a note a
 * minute keeps it from ever passing while a person is at the page.
 */
export const PRESENCE_NOTE_MS = 60_000;

/**
 * The clock of a person's last input in one page.
 *
 * @param {() => number} now milliseconds on a clock that only moves forward
 */
export function createPersonClock(now) {
    let lastInputAt = now();
    // The page's opening counted as use, so the first note is due a minute after it.
    let lastCountedAt = now();

    return {
        /** Records that a person did something in the page now. */
        personActed() {
            lastInputAt = now();
        },
        /** Whether a request sent now is the page's own, because no person acted in the grace. */
        sentByPage() {
            return now() - lastInputAt > PERSON_GRACE_MS;
        },
        /** Records that a request that counts as use left for Tabularr now. */
        counted() {
            lastCountedAt = now();
        },
        /** Whether nothing that counts as use has left for {@link PRESENCE_NOTE_MS}. */
        presenceDue() {
            return now() - lastCountedAt >= PRESENCE_NOTE_MS;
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
    if (!isOwnAddress(input, origin, base)) {
        return args;
    }
    if (!clock.sentByPage()) {
        clock.counted();
        return args;
    }
    const fromRequest = typeof Request === "function" && input instanceof Request ? input.headers : undefined;
    const headers = new Headers(init?.headers ?? fromRequest);
    headers.set(PAGE_SENT_HEADER, "1");

    return [input, {...init, headers}];
}

/**
 * Sends the presence note with the browser's own `fetch()`, taken before the fetch guard wraps it,
 * so a note answered while the session has ended sends nobody to the sign-in page from a form the
 * person is filling in. The next request of the person's own does that.
 *
 * @param {Document} doc
 * @returns {(url: string) => void}
 */
function presenceSender(doc) {
    const view = doc.defaultView;
    const send = view && typeof view.fetch === "function" ? view.fetch.bind(view) : null;

    return (url) => {
        void send?.(url, {credentials: "same-origin", cache: "no-store"}).catch(() => {});
    };
}

/**
 * Starts the clock for this page, and marks every request HTMX sends from it. The page's own
 * opening counts as a person's input, and so does the page coming to the front again and a video
 * or audio that plays in it.
 *
 * @param {Document} doc
 * @param {() => number} [now]
 * @param {(url: string) => void} [sendNote] sends the presence note
 * @param {(work: () => void, ms: number) => void} [later] runs `work` once `ms` have passed
 */
export function installPageSentRequests(doc, now = () => performance.now(), sendNote = presenceSender(doc),
    later = (work, ms) => { setTimeout(work, ms); }) {
    const clock = createPersonClock(now);
    let noteWaiting = false;
    const personActed = () => {
        clock.personActed();
        if (noteWaiting || !clock.presenceDue()) {
            return;
        }
        // The input's own request, if it sends one, leaves inside the grace and counts, so the
        // note looks again once the grace has passed.
        noteWaiting = true;
        later(() => {
            noteWaiting = false;
            if (clock.presenceDue()) {
                clock.counted();
                sendNote(PRESENCE_PATH);
            }
        }, PERSON_GRACE_MS);
    };
    /** @param {Event} event */
    const onInput = (event) => {
        if (isPersonInput(event)) {
            personActed();
        }
    };
    // A video in the Picture-in-Picture window is watched as one in the page is.
    hearInPageAndWindow(doc, [...PERSON_INPUT_EVENTS, TEXT_ENTRY_EVENT, PLAYING_EVENT], onInput);
    doc.addEventListener("visibilitychange", () => {
        if (doc.visibilityState === "visible") {
            personActed();
        }
    });
    doc.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {{headers?: Record<string, string>, path?: string}|null} */ (/** @type {CustomEvent} */ (event).detail);
        const view = doc.defaultView;
        if (!detail || !detail.headers || !view || !isOwnAddress(detail.path, view.location.origin, view.location.href)) {
            return;
        }
        if (clock.sentByPage()) {
            detail.headers[PAGE_SENT_HEADER] = "1";
        } else {
            clock.counted();
        }
    });

    return clock;
}
