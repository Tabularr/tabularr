/**
 * Toast notifications, which report without blocking. It exports `toast`, carrying one
 * method per variant.
 *
 * A toast is what carries feedback a reader needs, such as a failed preset save, a network
 * error or a scan starting, in place of a blocking `alert()`. It blocks nothing, and leaves
 * on its own once the reader has had time to read it, which `readingTimeMs` sets from the
 * message's length, and a toast with a button stays at least `ACTION_MIN_TIMEOUT_MS`, because
 * the reader has to decide and reach the button too. A pointer over it or focus inside it holds
 * it on screen.
 *
 * `toast.error`, `toast.success`, `toast.info` and `toast.warning` each take the message.
 * A toast finds its own place from the element the reader last pressed or focused, so a
 * caller names nothing: a strip above the dialog's footer, else pinned to the trigger, else
 * the shared stack in the corner. `{anchor: element}` pins it to that element instead, for a
 * message whose subject is a field rather than the button that submitted it.
 * `{placement: "stack"}` forces the corner, for an event that answers no click at all, such as
 * the end of a task the page followed or an event Mercure pushed.
 * `{action: {label, onClick}}` adds one button, such as Undo, which runs `onClick` and
 * dismisses the toast. A toast that reports a Library Access refusal gets the button to its
 * switch without asking, and one that reports libraries on hold the button to Settings → Status. docs/STYLE_GUIDELINES.md "Toast" is the design.
 */

/**
 * @typedef {{label: string, onClick: () => void}} ToastAction
 * @typedef {{
 *   timeoutMs?: number,
 *   anchor?: HTMLElement | null,
 *   placement?: "auto" | "stack",
 *   action?: ToastAction | null,
 * }} ToastOptions
 */

import {heldLibrariesToastAction, isHeldLibrariesRefusal} from "app/held-libraries";
import {iconGlyph, iconHtml} from "app/icons";
import {isGlobalReadOnlyRefusal, libraryAccessToastAction} from "app/library-access";

/** The time to notice a toast and move the eyes to it, before reading starts. */
const READ_BASE_MS = 1500;

/** About 200 words a minute, slower than prose because a toast arrives unannounced. */
const READ_MS_PER_CHAR = 60;

/** An error also needs time to take in what failed and decide what to do about it. */
const ERROR_EXTRA_MS = 2000;

/** The shortest stay, which a confirmation of a few words gets. */
const MIN_TIMEOUT_MS = 3000;

/** The longest stay. A reader who needs more holds the toast with the pointer. */
const MAX_TIMEOUT_MS = 10000;

/**
 * The shortest stay of a toast with a button, such as Review or Undo, for every caller. Reading
 * time alone let the toast of one Bazarr download leave after 5.8 s, before a reader could
 * reach its Review button.
 */
const ACTION_MIN_TIMEOUT_MS = 10000;

/** How long a toast whose time is up stays after the pointer or focus leaves it. */
const HOLD_GRACE_MS = 1500;

const STACK_ID = "toast-stack";

/**
 * The narrowest a message may be beside its button. A button with a long label, such as Open in
 * Media Table, left a message of 28 pixels in an anchored toast, so the button moves under the
 * message instead.
 */
const MIN_MESSAGE_BESIDE_ACTION_PX = 160;

/**
 * A page's head, which holds its title and its buttons, such as the Task Dashboard's Run Task.
 * No toast covers it while it is on screen: the corner stack starts below it, and a toast that
 * would rise above its trigger into it flips below the trigger instead.
 */
const PAGE_HEAD_SELECTOR = "[data-page-head]";

/** A surface that owns its own status strip. A modal is one without saying so. */
const HOST_SELECTOR = ".modal-content, [data-toast-host]";

/** A host's action row, which the strip sits above. A host without one takes the strip itself. */
const FOOTER_SELECTOR = ".modal-footer";

/**
 * What counts as the thing the reader pressed, rather than the pixel they hit.
 *
 * `summary` is in the list because it is not focusable on click in Chrome: pressing one
 * fires a `pointerdown` whose target is the `<details>` and moves focus nowhere, so neither
 * listener below would have seen it and a toast answering that press went to the corner.
 * `label` and the two roles are here for the same reason, a control this app draws out of an
 * element the four tag names do not cover.
 */
const ORIGIN_SELECTOR = "button, a, input, select, textarea, summary, details, label,"
    + " [tabindex], [role=button], [role=menuitem]";

/** The element the reader last pressed or focused, or null. */
let origin = null;

/**
 * Moves a toast's button under its message when the message has too little room beside it.
 * A toast that is not laid out, which measures no width, is left as it is.
 *
 * @param {HTMLElement} el the toast, already in the page
 */
function layOutAction(el) {
    const message = el.querySelector(".toast__msg");
    if (!el.querySelector(".toast__action") || !(message instanceof HTMLElement)) {
        return;
    }
    const width = message.getBoundingClientRect().width;
    if (width > 0 && width < MIN_MESSAGE_BESIDE_ACTION_PX) {
        el.classList.add("toast--action-below");
    }
}

/** Each anchored toast's function that stops it following its anchor. */
const anchorTrackers = new WeakMap();

/** The anchor or host each toast belongs to. */
const toastOwners = new WeakMap();

/**
 * Each timed toast's clock: its pending timer, when its time is up, and whether the pointer
 * or focus holds it. A toast that stays until dismissed has none.
 *
 * @type {WeakMap<HTMLElement, {timer: number, dueAt: number, pointer: boolean, focus: boolean}>}
 */
const clocks = new WeakMap();

/**
 * Records the origin, once per module, from capturing document listeners.
 *
 * A capturing listener sees the event whatever a handler further in does with it, and
 * `pointerdown` beats the click that follows, so the origin is already right by the time a
 * click handler shows a toast. A keyboard activation is a `focusin` followed by a click, so
 * Enter and Space need no listener of their own.
 */
document.addEventListener("pointerdown", (event) => {
    const target = event.target instanceof Element ? event.target : null;
    origin = target ? /** @type {HTMLElement | null} */ (target.closest(ORIGIN_SELECTOR)) : null;
}, true);
document.addEventListener("focusin", (event) => {
    origin = event.target instanceof HTMLElement ? event.target : null;
}, true);

/** @return {HTMLElement} */
function ensureStack() {
    let stack = document.getElementById(STACK_ID);
    if (!stack) {
        stack = document.createElement("div");
        stack.id = STACK_ID;
        stack.className = "toast-stack";
        document.body.appendChild(stack);
        followPageHeads(stack);
    }
    placeStack(stack);
    return stack;
}

/**
 * Puts the corner stack below the page's head while the head is on screen, and back where its
 * stylesheet puts it, just below the topbar, once the head has scrolled away.
 *
 * @param {HTMLElement} stack
 */
function placeStack(stack) {
    const top = clearTop();
    stack.style.top = top > topbarBottom() + MARGIN ? top + "px" : "";
}

/**
 * Places the stack again whenever the page scrolls or the window resizes while it holds a
 * toast, so a head that scrolls away gives its room back and one that scrolls into view pushes
 * the toasts down. Scrolling is caught on the document in the capture phase, because the page
 * scrolls inside its content rather than the window.
 *
 * @param {HTMLElement} stack
 */
function followPageHeads(stack) {
    const replace = () => {
        if (stack.isConnected && stack.childElementCount > 0) {
            placeStack(stack);
        }
    };
    document.addEventListener("scroll", replace, {capture: true, passive: true});
    window.addEventListener("resize", replace);
}

/**
 * Whether an element is on screen right now.
 *
 * A dialog that closed between the click and the response is still the origin's ancestor
 * until the origin is collected, and a strip appended to it would never be seen. The origin
 * itself needs the same test: the task picker closes by setting `hidden` on the modal, which
 * leaves the button that was pressed connected but with an all-zero rect, and a toast pinned
 * to that rect lands in the top-left corner of the window.
 *
 * @param {HTMLElement} el
 * @returns {boolean}
 */
function isLive(el) {
    if (!el.isConnected || el.hidden) {
        return false;
    }
    return el.getBoundingClientRect().height > 0;
}

/**
 * The nearest live host above the origin, or null.
 *
 * It keeps walking outwards rather than giving up at the first dead one, because a collapsed
 * panel inside an open dialog is exactly that case and the dialog around it is still the
 * right place for the strip.
 *
 * @returns {HTMLElement | null}
 */
function liveHost() {
    if (!origin || !origin.isConnected) {
        return null;
    }
    let node = /** @type {HTMLElement | null} */ (origin.closest(HOST_SELECTOR));
    while (node) {
        if (isLive(node)) {
            return node;
        }
        const parent = node.parentElement;
        node = parent ? /** @type {HTMLElement | null} */ (parent.closest(HOST_SELECTOR)) : null;
    }
    return null;
}

/**
 * Appends the toast as its host's status strip, replacing the strip already there.
 *
 * A strip is a status line, and a status line has one value, so a second toast on the same
 * host takes the first one's place rather than stacking two reports on one action.
 *
 * @param {HTMLElement} el
 * @param {HTMLElement} host
 */
function placeInHost(el, host) {
    const target = stripTarget(host);
    target.classList.add("toast-host");
    target.querySelectorAll(".toast--scoped").forEach((previous) => {
        stopClock(/** @type {HTMLElement} */ (previous));
        anchorTrackers.get(/** @type {HTMLElement} */ (previous))?.();
        previous.remove();
    });
    el.classList.add("toast--scoped");
    target.appendChild(el);
}

/**
 * The element a host's strip goes in: its first footer that is not hidden, else the host.
 *
 * @param {HTMLElement} host
 * @returns {HTMLElement}
 */
function stripTarget(host) {
    return /** @type {HTMLElement} */ (Array.from(host.querySelectorAll(FOOTER_SELECTOR)).find((footer) => !footer.closest("[hidden]")) || host);
}

/**
 * Keeps a strip on screen while the element it lives in is replaced, as an anchored toast is
 * kept when its anchor goes.
 *
 * A footer the server sends again, as the Task Monitor's is about once a second while a run
 * works, replaces the element the strip was appended to and took the strip with it, so the
 * answer to a press in that footer was gone before it could be read. The page is watched while
 * the strip shows, which is seconds: when the strip leaves the document while its host stays,
 * it moves into the host's footer of the moment, and when the host itself leaves, such as a
 * dialog that closes to open the next task, it moves to the shared stack. Either way it keeps
 * its clock and its message. A strip that was dismissed, or that a newer strip replaced, is no
 * longer followed.
 *
 * @param {HTMLElement} el
 * @param {HTMLElement} host
 */
function followHost(el, host) {
    if (typeof MutationObserver !== "function") {
        return;
    }
    const removal = new MutationObserver(() => {
        if (el.isConnected) {
            return;
        }
        if (el.classList.contains("toast--leaving")) {
            stop();
            return;
        }
        if (host.isConnected && isLive(host)) {
            const target = stripTarget(host);
            target.classList.add("toast-host");
            target.appendChild(el);
            return;
        }
        stop();
        el.classList.remove("toast--scoped");
        moveToStack(el);
    });
    const stop = () => {
        removal.disconnect();
        anchorTrackers.delete(el);
    };
    removal.observe(document.body, {childList: true, subtree: true});
    anchorTrackers.set(el, stop);
}

/**
 * Where this toast goes, as the first rung of the chain that applies.
 *
 * An explicit anchor is the caller saying the subject is that element, so it wins over the
 * chain while it is on screen, and an anchor that is hidden or gone sends the toast to the
 * corner, because its all-zero rect would put the toast at the window's top left.
 * `placement: "stack"` is the caller saying the toast answers no click, so it skips the chain
 * entirely. Everything else reads the origin: its dialog, then the origin itself while it is
 * still on screen, then the corner.
 *
 * @param {ToastOptions} options
 * @returns {{host: HTMLElement | null, anchor: HTMLElement | null}} both null for the stack
 */
function resolvePlacement(options) {
    if (options.anchor instanceof HTMLElement) {
        return {host: null, anchor: isLive(options.anchor) ? options.anchor : null};
    }
    if (options.placement === "stack") {
        return {host: null, anchor: null};
    }
    const host = liveHost();
    if (host) {
        return {host, anchor: null};
    }
    if (origin && isLive(origin)) {
        return {host: null, anchor: origin};
    }
    return {host: null, anchor: null};
}

/**
 * How long a toast stays, in ms: a base plus reading time per character, kept between
 * `MIN_TIMEOUT_MS` and `MAX_TIMEOUT_MS`. An error gets `ERROR_EXTRA_MS` more before the cap.
 *
 * @param {string} message
 * @param {"info"|"success"|"error"|"warning"} variant
 * @returns {number}
 */
function readingTimeMs(message, variant) {
    const extra = variant === "error" ? ERROR_EXTRA_MS : 0;
    const wanted = READ_BASE_MS + READ_MS_PER_CHAR * String(message).length + extra;

    return Math.min(MAX_TIMEOUT_MS, Math.max(MIN_TIMEOUT_MS, wanted));
}

/**
 * Starts a toast's clock and lets the pointer and focus hold it.
 *
 * The time keeps running while the toast is held, and a held toast whose time runs out stays.
 * Once nothing holds it, it leaves when its time is up, or after `HOLD_GRACE_MS` when that is
 * later, so a pointer that slips off never takes the toast with it.
 *
 * @param {HTMLElement} el
 * @param {number} timeoutMs
 */
function startClock(el, timeoutMs) {
    const clock = {timer: 0, dueAt: performance.now() + timeoutMs, pointer: false, focus: false};
    clocks.set(el, clock);
    clock.timer = window.setTimeout(() => dismissToast(el), timeoutMs);

    const hold = () => {
        window.clearTimeout(clock.timer);
    };
    const release = () => {
        if (clocks.get(el) !== clock || clock.pointer || clock.focus) {
            return;
        }
        const wait = Math.max(clock.dueAt - performance.now(), HOLD_GRACE_MS);
        clock.timer = window.setTimeout(() => dismissToast(el), wait);
    };

    el.addEventListener("pointerenter", () => {
        clock.pointer = true;
        hold();
    });
    el.addEventListener("pointerleave", () => {
        clock.pointer = false;
        release();
    });
    el.addEventListener("focusin", () => {
        clock.focus = true;
        hold();
    });
    el.addEventListener("focusout", (event) => {
        if (event.relatedTarget instanceof Node && el.contains(event.relatedTarget)) {
            return;
        }
        clock.focus = false;
        release();
    });
}

/**
 * Cancels a toast's pending dismissal and forgets its clock.
 * @param {HTMLElement} el
 */
function stopClock(el) {
    const clock = clocks.get(el);
    if (clock) {
        window.clearTimeout(clock.timer);
        clocks.delete(el);
    }
}

/**
 * Shows a toast.
 * @param {string} message
 * @param {"info"|"success"|"error"|"warning"} [variant]
 * @param {ToastOptions} [opts] with `anchor`, the toast is pinned next to that element. With
 *   `placement: "stack"` it joins the shared stack. With neither it takes the host chain: the
 *   dialog strip, then the element the reader last pressed, then the stack. A `timeoutMs`
 *   replaces the reading time, and 0 makes the toast stay until it is dismissed. A toast with a
 *   button stays at least `ACTION_MIN_TIMEOUT_MS`, whatever time it was given.
 * @returns {HTMLElement}
 */
function show(message, variant = "info", opts) {
    const options = opts || {};
    const {host, anchor} = resolvePlacement(options);

    const el = document.createElement("div");
    if (anchor || host) {
        toastOwners.set(el, anchor || host);
    }
    el.className = "toast toast--" + variant + (anchor ? " toast--anchored" : "");
    el.setAttribute("role", variant === "error" ? "alert" : "status");

    const icons = {
        info: iconGlyph("status-info"),
        success: iconGlyph("status-success"),
        error: iconGlyph("status-error"),
        warning: iconGlyph("status-warning"),
    };
    const icon = icons[variant] || icons.info;

    el.innerHTML = '<i class="fa-solid ' + icon + ' toast__icon" aria-hidden="true"></i>'
        + '<span class="toast__msg"></span>'
        + '<button type="button" class="toast__close" aria-label="Dismiss">'
        + iconHtml("close")
        + "</button>";

    const msgEl = el.querySelector(".toast__msg");
    if (msgEl) {msgEl.textContent = message;}

    const dismiss = () => dismissToast(el);
    const closeEl = el.querySelector(".toast__close");
    if (closeEl) {closeEl.addEventListener("click", dismiss);}
    // A refusal by Library Access offers the way to its switch wherever it is reported, and one
    // by a held removal of libraries the way to where it is settled.
    const action = options.action
        || (variant !== "success" && isGlobalReadOnlyRefusal(message) ? libraryAccessToastAction() : null)
        || (variant !== "success" && isHeldLibrariesRefusal(message) ? heldLibrariesToastAction() : null);
    if (action && typeof action.onClick === "function") {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "btn btn--sm toast__action";
        button.textContent = String(action.label || "");
        button.addEventListener("click", () => {
            dismiss();
            action.onClick();
        });
        el.insertBefore(button, closeEl);
    }
    const asked = typeof options.timeoutMs === "number" ? options.timeoutMs : readingTimeMs(message, variant);
    const hasButton = Boolean(action && typeof action.onClick === "function");
    const timeoutMs = hasButton && asked > 0 ? Math.max(asked, ACTION_MIN_TIMEOUT_MS) : asked;

    if (host) {
        placeInHost(el, host);
        layOutAction(el);
        followHost(el, host);
    } else if (anchor) {
        // An anchored toast floats on the body with fixed positioning, so it is pinned next
        // to its trigger rather than living in the shared stack.
        document.body.appendChild(el);
        layOutAction(el);
        positionNearAnchor(el, anchor);
        followAnchor(el, anchor);
    } else {
        ensureStack().appendChild(el);
        layOutAction(el);
    }

    // Force a reflow, so the enter transition runs.
    void el.offsetWidth;
    el.classList.add("toast--visible");

    if (timeoutMs > 0) {
        startClock(el, timeoutMs);
    }
    return el;
}

/**
 * Takes a toast off the screen with its leave transition. A toast already leaving is left
 * alone, so a timeout after a press or a second press changes nothing.
 *
 * @param {HTMLElement} el
 */
function dismissToast(el) {
    if (el.classList.contains("toast--leaving")) {
        return;
    }
    el.classList.add("toast--leaving");
    stopClock(el);
    toastOwners.delete(el);
    anchorTrackers.get(el)?.();
    window.setTimeout(() => el.remove(), 200);
}

/**
 * Dismisses a surface's toasts, including those anchored outside its DOM subtree.
 * @param {HTMLElement} surface
 */
function dismissToastsWithin(surface) {
    document.querySelectorAll(".toast").forEach((el) => {
        const owner = toastOwners.get(el);
        if (el instanceof HTMLElement && (surface.contains(el) || (owner && surface.contains(owner)))) {
            dismissToast(el);
        }
    });
}

/** Keep this much clearance from the viewport edges and the topbar, in px. */
const MARGIN = 8;

/**
 * The bottom of the topbar, or 0 on a page without one, such as the sign-in page.
 *
 * @returns {number}
 */
function topbarBottom() {
    const topbar = document.querySelector(".topbar");

    return topbar ? topbar.getBoundingClientRect().bottom : 0;
}

/**
 * The highest row a toast may occupy, which is below the topbar and below every page head on
 * screen.
 *
 * The topbar is fixed and drawn under --z-overlay, so a toast that rose above a button near
 * the top of a page, such as the dashboard's Run Task, sat across the topbar's own buttons, and
 * a toast in the corner stack sat across the page head's buttons until it was dismissed. Above
 * either is not room, so the stack starts below them and a toast flips below its trigger
 * instead. A head that holds the trigger itself is left out, so a toast answering Run Task
 * still sits just below Run Task. A head that has scrolled under the topbar is out of sight
 * and takes no room. A page with no topbar keeps the viewport margin.
 *
 * @param {HTMLElement | null} [anchor] The trigger a toast is pinned to, if any.
 * @returns {number}
 */
function clearTop(anchor = null) {
    const topbar = topbarBottom();
    let bottom = topbar;
    document.querySelectorAll(PAGE_HEAD_SELECTOR).forEach((head) => {
        if (!(head instanceof HTMLElement) || head.hidden || (anchor && head.contains(anchor))) {
            return;
        }
        const rect = head.getBoundingClientRect();
        if (rect.bottom > topbar && rect.top < window.innerHeight) {
            bottom = Math.max(bottom, rect.bottom);
        }
    });

    return Math.max(MARGIN, bottom + MARGIN);
}

/**
 * Pins an anchored toast above its trigger, flipping below where there is no room, aligned
 * to the trigger's right edge and clamped to the viewport on all four sides. A toast that
 * flips below a trigger near the bottom rises until it ends inside the window, and one taller
 * than the window keeps its top in sight, because the top line says what went wrong. It uses
 * fixed positioning and runs when the toast is shown and again whenever `followAnchor` sees
 * the layout change.
 *
 * It measures with the toast moved to the viewport's left edge. A fixed toast with no width
 * of its own shrinks to the room right of its `left`, so measuring at a `left` the window
 * has since narrowed past reads one letter per line, and the clamp would keep that width.
 *
 * @param {HTMLElement} el
 * @param {HTMLElement} anchor
 */
function positionNearAnchor(el, anchor) {
    const GAP = 8;
    const rect = anchor.getBoundingClientRect();

    // Measure it hidden at the left edge, where it has its natural width, before it is placed.
    el.style.visibility = "hidden";
    el.style.top = "0px";
    el.style.left = "0px";
    const width = el.offsetWidth;
    const height = el.offsetHeight;

    const maxTop = window.innerHeight - height - MARGIN;
    let top = rect.top - height - GAP;
    if (top < clearTop(anchor)) {
        top = rect.bottom + GAP; // no room above the trigger, or only the topbar's or the head's: flip below
    }
    if (top > maxTop) {
        top = maxTop;
    }
    if (top < MARGIN) {
        top = MARGIN;
    }

    let left = rect.right - width; // align right edges
    const maxLeft = window.innerWidth - width - MARGIN;
    if (left > maxLeft) {
        left = maxLeft;
    }
    if (left < MARGIN) {
        left = MARGIN;
    }

    el.style.top = top + "px";
    el.style.left = left + "px";
    el.style.visibility = "";
}

/**
 * Moves an anchored toast whose anchor left the screen to the shared stack, where it keeps its
 * clock and its message.
 *
 * @param {HTMLElement} el
 */
function moveToStack(el) {
    el.classList.remove("toast--anchored");
    el.style.top = "";
    el.style.left = "";
    el.style.visibility = "";
    toastOwners.delete(el);
    ensureStack().appendChild(el);
}

/**
 * Keeps an anchored toast beside its anchor while it shows, placing it again whenever the
 * window or the anchor resizes. Tracking stops when the toast starts leaving or is taken
 * out of the document. An anchor that is hidden or replaced while the toast shows sends the
 * toast to the shared stack, because it has no rect to place it by, and the toast would
 * otherwise stay where the anchor was or sit at the window's top left.
 *
 * @param {HTMLElement} el
 * @param {HTMLElement} anchor
 */
function followAnchor(el, anchor) {
    const reposition = () => {
        if (!el.isConnected) {
            stop();
            return;
        }
        if (isLive(anchor)) {
            positionNearAnchor(el, anchor);
            return;
        }
        stop();
        if (!el.classList.contains("toast--leaving")) {
            moveToStack(el);
        }
    };
    const observer = typeof ResizeObserver === "function" ? new ResizeObserver(reposition) : null;
    // A swap that replaces the anchor need not resize anything, so the page is watched for the
    // anchor leaving it while the toast shows, which is seconds.
    const removal = typeof MutationObserver === "function"
        ? new MutationObserver(() => {
            if (!anchor.isConnected) {
                reposition();
            }
        })
        : null;
    const stop = () => {
        window.removeEventListener("resize", reposition);
        if (observer) {
            observer.disconnect();
        }
        if (removal) {
            removal.disconnect();
        }
        anchorTrackers.delete(el);
    };

    window.addEventListener("resize", reposition);
    if (observer) {
        observer.observe(anchor);
    }
    if (removal) {
        removal.observe(document.body, {childList: true, subtree: true});
    }
    anchorTrackers.set(el, stop);
}

export {dismissToast, dismissToastsWithin, readingTimeMs};

export const toast = {
    /** @param {string} msg @param {ToastOptions} [opts] */ info: (msg, opts) => show(msg, "info", opts),
    /** @param {string} msg @param {ToastOptions} [opts] */ success: (msg, opts) => show(msg, "success", opts),
    /** @param {string} msg @param {ToastOptions} [opts] */ error: (msg, opts) => show(msg, "error", opts),
    /** @param {string} msg @param {ToastOptions} [opts] */ warning: (msg, opts) => show(msg, "warning", opts),
};
