/**
 * The one authority for which element issued an HTMX request, which is the question every
 * HTMX response handler asks before it acts.
 *
 * An HTMX lifecycle event bubbles, so a handler on a form, a modal or any other container
 * fires for the requests of every `hx-*` element inside it rather than for the container's
 * own. A handler that skips this check reads another element's response as its own, and the
 * symptom is never an error. In the Libraries settings the Path field's existence probe fires
 * on every keystroke, and a save handler without the check closes the dialog on each one,
 * mid-typing, discarding the half-entered path. In the Media Table settings `hx-target` is
 * inherited too, so a card inside the page form swaps into `#settings-save-status` and the
 * page reads as saved.
 *
 * A container's handler acts only on a request the container issued. Compare identity, as
 * `htmxRequestOrigin(event) === myElement`, rather than ids, which can be typed wrong and on
 * a form do not mean what they look like. See settleModalFormRequest in
 * app/settings-editor-core.
 */

/**
 * Returns the element HTMX issued this request for, or null when the event carries no usable
 * origin.
 *
 * `detail.elt` is HTMX's own answer, which `triggerEvent` stamps onto every lifecycle event
 * it fires. `event.target` is the same element, because HTMX dispatches on it, and it stands
 * in for an event built by hand in a test.
 *
 * @param {Event|null|undefined} event an htmx:* lifecycle event
 * @returns {Element|null}
 */
export function htmxRequestOrigin(event) {
    if (!event) {
        return null;
    }
    const detail = /** @type {{elt?: unknown}|null} */ (/** @type {CustomEvent} */ (event).detail);
    if (detail && detail.elt instanceof Element) {
        return detail.elt;
    }
    return event.target instanceof Element ? event.target : null;
}

/**
 * Says whether `element` is the element that issued this request, rather than a descendant
 * whose event is bubbling past it.
 *
 * @param {Element|null|undefined} element
 * @param {Event|null|undefined} event
 * @returns {boolean}
 */
export function isOwnHtmxRequest(element, event) {
    return element instanceof Element && htmxRequestOrigin(event) === element;
}
