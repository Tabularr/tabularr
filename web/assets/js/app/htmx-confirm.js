/**
 * The bridge that routes every `hx-confirm` through the styled dialog.
 *
 * HTMX fires a cancelable `htmx:confirm` event before every request, and an element carrying
 * `hx-confirm` would otherwise raise a native `confirm()`. A native `confirm()` is reserved
 * for a `beforeunload` guard, so every in-page confirmation goes through the themed dialog.
 * This one listener intercepts every `hx-confirm` in the app, so no page needs a handler of
 * its own.
 *
 * A request without `hx-confirm` fires `htmx:confirm` too, with an empty `question`, and
 * passes through untouched.
 *
 * An element enriches the dialog with optional attributes: `hx-confirm` carries the required
 * message, `data-confirm-title` the header, `data-confirm-variant` the icon and OK button
 * color, `data-confirm-ok` and `data-confirm-cancel` the two button labels,
 * `data-confirm-detail` the muted second line, and `data-confirm-list` a JSON list of the
 * things the action takes, under the label in `data-confirm-list-label`. With none of them the dialog shows a neutral
 * OK and Cancel.
 *
 * `data-confirm-preview` names a path the dialog reads before it opens, with the JSON object in
 * `data-confirm-preview-fields` as the form. Its answer's `confirm` joins the question: the
 * message goes after it, the detail and the list take the attributes' place, and the graver
 * of the two variants stands.
 * A null `confirm` adds nothing. An answer that cannot be read puts the text in
 * `data-confirm-preview-failed` after the question.
 *
 * `data-confirm-check` is the label of a box that has to be checked before OK goes on, and
 * `data-confirm-focus="cancel"` opens the dialog on its Cancel button.
 */

import {confirmDialog} from "app/confirm";
import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";

/** The variants confirm.js understands. Anything else falls back to "primary". */
const VALID_VARIANTS = new Set(["primary", "danger", "warning", "success", "info"]);

/**
 * @param {HTMLElement | null} elt
 * @param {string} name
 * @returns {string}
 */
function attr(elt, name) {
    return (elt && elt.getAttribute(name)) || "";
}

/**
 * Keeps `elt` in the document while the question is on screen, and returns the undo.
 *
 * HTMX drops a request whose triggering element has left the document. The first lines of
 * issueAjaxRequest are a `bodyContains(elt)` check that resolves the promise and returns,
 * with no request, no event and no console line. Confirming is not instant, so a region that
 * swaps itself on a timer does that to its own buttons: the memory widget's panel rerenders
 * every 5 seconds, so its release button did nothing on a first click and worked on a second
 * only by beating the next tick.
 *
 * While a dialog is pending, a swap that would delete the element the answer is sent from is
 * canceled, whether the region comes as the response's target or out of band. Nothing is lost, because the canceled swap is a background refresh and the next
 * one repaints. Only a swap that would destroy the pending element is touched.
 *
 * @param {HTMLElement | null} elt
 * @returns {() => void}
 */
function shieldFromSwaps(elt) {
    if (!elt) {
        return function () {
        };
    }

    /** @param {Event} e */
    const shield = function (e) {
        const detail = /** @type {any} */ (e).detail;
        const target = detail && detail.target;
        if (target && (target === elt || (target.contains && target.contains(elt)))) {
            detail.shouldSwap = false;
        }
    };

    // The capture phase, so a handler in between cannot hide the swap from this. A region a
    // response sends out of band is announced as htmx:oobBeforeSwap instead, with the same
    // detail, as the task monitor's file list sends its footer with every pull.
    document.body.addEventListener("htmx:beforeSwap", shield, true);
    document.body.addEventListener("htmx:oobBeforeSwap", shield, true);

    return function () {
        document.body.removeEventListener("htmx:beforeSwap", shield, true);
        document.body.removeEventListener("htmx:oobBeforeSwap", shield, true);
    };
}

/** The off-screen holder for an element {@link reattachIfDetached} put back. */
const DETACHED_HOLDER_ID = "confirm-detached-elt-holder";

/** How long a reattached element waits before it is given up on. */
const DETACHED_HOLDER_TTL_MS = 60000;

/**
 * Covers the removals shieldFromSwaps cannot see, which are a plain `.remove()`.
 *
 * shieldFromSwaps vetoes an HTMX swap alone, so code that tears its own DOM down directly
 * still detaches the button the answer is sent from. Closing the task monitor modal while its
 * restore confirmation is on screen does that, and HTMX's bodyContains() check then drops the
 * request with no request, no event and no console line.
 *
 * A detached element is therefore parked in a hidden holder long enough for the request to go
 * out, then removed again. Replaying the request by hand from the element's attributes would
 * have to rederive hx-vals, hx-swap and every hx-on-- handler, and would drift the moment one
 * of them changed.
 *
 * Only an element that was in the document when the question was asked is eligible. One that
 * was never attached lost nothing, and inserting it would invent a request the page never
 * rendered.
 *
 * @param {HTMLElement | null} elt
 * @param {boolean} wasInDocument whether `elt` was attached when the dialog opened
 * @returns {() => void} the cleanup, which is safe to call more than once
 */
function reattachIfDetached(elt, wasInDocument) {
    if (!elt || !wasInDocument || document.body.contains(elt)) {
        return function () {
        };
    }

    let holder = document.getElementById(DETACHED_HOLDER_ID);
    if (!holder) {
        holder = document.createElement("div");
        holder.id = DETACHED_HOLDER_ID;
        holder.hidden = true;
        document.body.appendChild(holder);
    }
    holder.appendChild(elt);

    let released = false;
    const release = function () {
        if (released) {
            return;
        }
        released = true;
        if (elt.parentNode === holder) {
            holder.removeChild(elt);
        }
        if (holder && holder.childElementCount === 0 && holder.parentNode) {
            holder.remove();
        }
    };

    elt.addEventListener("htmx:afterRequest", release, {once: true});
    // A request that errors before afterRequest must not leak the node.
    setTimeout(release, DETACHED_HOLDER_TTL_MS);

    return release;
}

/** The variants from the mildest to the gravest, so a question never reads milder than either part. */
const GRAVITY = ["primary", "info", "success", "warning", "danger"];

/**
 * The graver of the element's variant and the one its preview adds.
 *
 * @param {string | undefined} own
 * @param {string | undefined} added
 * @returns {any}
 */
function graver(own, added) {
    return GRAVITY.indexOf(added || "") > GRAVITY.indexOf(own || "") ? added : own;
}

/** The elements whose question is being read, so a second press asks nothing. */
const reading = new WeakSet();

/**
 * The question an element asks, with what its preview adds.
 *
 * @param {HTMLElement} elt
 * @param {string} path
 * @param {import("app/confirm").ConfirmOptions} options
 * @returns {Promise<import("app/confirm").ConfirmOptions>}
 */
async function withPreview(elt, path, options) {
    const fields = /** @type {Record<string, string>} */ (parsePayload(attr(elt, "data-confirm-preview-fields")) || {});
    const response = await requestJson(path, {form: fields});
    const data = /** @type {any} */ (response.data)?.data;
    if (response.ok && data?.confirm === null) {
        return options;
    }
    const added = response.ok && data?.confirm ? data.confirm : {message: attr(elt, "data-confirm-preview-failed")};

    return {
        ...options,
        message: `${options.message} ${added.message}`.trim(),
        detail: added.detail || options.detail,
        list: added.list || options.list,
        listLabel: added.listLabel || options.listLabel,
        variant: graver(options.variant, added.variant),
    };
}

export function initHtmxConfirm() {
    document.body.addEventListener("htmx:confirm", function (e) {
        const evt = /** @type {any} */ (e);
        const detail = evt.detail || {};
        const question = detail.question;
        if (!question) {
            return; // no hx-confirm on this element — let HTMX proceed untouched
        }

        // This listener owns every hx-confirm, so HTMX's native confirm() is stopped and the
        // styled dialog answers. issueRequest(true) reruns the request with the confirmation
        // skipped, so HTMX does not fire this event again.
        evt.preventDefault();

        const elt = /** @type {HTMLElement | null} */ (detail.elt) || null;
        if (elt !== null && reading.has(elt)) {
            return;
        }
        const variantAttr = attr(elt, "data-confirm-variant");
        const variant = VALID_VARIANTS.has(variantAttr) ? variantAttr : "primary";
        const unshield = shieldFromSwaps(elt);
        const wasInDocument = elt !== null && document.body.contains(elt);

        /** @type {import("app/confirm").ConfirmOptions} */
        const options = {
            title: attr(elt, "data-confirm-title"),
            message: String(question),
            variant: /** @type {any} */ (variant),
            okLabel: attr(elt, "data-confirm-ok") || "OK",
            cancelLabel: attr(elt, "data-confirm-cancel") || "Cancel",
            detail: attr(elt, "data-confirm-detail"),
            list: parsePayload(attr(elt, "data-confirm-list")) || [],
            listLabel: attr(elt, "data-confirm-list-label"),
            checkbox: attr(elt, "data-confirm-check") === "" ? null : {label: attr(elt, "data-confirm-check"), required: true},
            initialFocus: attr(elt, "data-confirm-focus") === "cancel" ? "cancel" : "ok",
        };
        const preview = attr(elt, "data-confirm-preview");
        let answer;
        if (elt !== null && preview !== "") {
            reading.add(elt);
            answer = withPreview(elt, preview, options).then(confirmDialog).finally(() => reading.delete(elt));
        } else {
            answer = confirmDialog(options);
        }

        void answer.then(function (ok) {
            // Lifted before the request rather than after, because the confirmed request's
            // own response may swap the region the button sits in and a shield still up would
            // eat the update that was asked for. An element with `data-confirm-hold` keeps it
            // until its request ends instead, because its request changes what the region
            // around it shows, as Run for Real does when it stops a dry run, and a refresh
            // that arrives before the answer would detach it so that it never hears the answer.
            const holds = ok && elt !== null && elt.hasAttribute("data-confirm-hold");
            if (holds) {
                elt.addEventListener("htmx:afterRequest", unshield, {once: true});
            } else {
                unshield();
            }
            if (!ok) {
                return;
            }
            // Only after the shield is down, so the holder is the last word on whether the
            // element is in the document when HTMX checks.
            const release = reattachIfDetached(elt, wasInDocument);
            try {
                detail.issueRequest(true);
            } catch (err) {
                release();
                throw err;
            }
        }, unshield);
    });
}
