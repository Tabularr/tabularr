/**
 * Tests for htmx-origin.js. Who issued an HTMX request.
 *
 * Mirrors: web/assets/js/app/htmx-origin.js
 *
 * The question every HTMX response handler must ask before it acts, because
 * lifecycle events bubble: a handler on a container hears its descendants'
 * requests too.
 */

import {describe, expect, it} from "vitest";
import {htmxRequestOrigin, isOwnHtmxRequest} from "app/htmx-origin";

/**
 * The event HTMX dispatches: on the requesting element, bubbling, with that
 * element stamped into detail.elt by triggerEvent.
 *
 * @param {Element} elt
 * @returns {CustomEvent}
 */
function htmxEvent(elt) {
    return new CustomEvent("htmx:afterRequest", {
        bubbles: true,
        detail: {elt, successful: true},
    });
}

describe("htmxRequestOrigin()", () => {
    it("answers with the element HTMX made the request for", () => {
        const form = document.createElement("form");
        expect(htmxRequestOrigin(htmxEvent(form))).toBe(form);
    });

    it("still answers while the event bubbles past an ancestor", () => {
        const form = document.createElement("form");
        const field = document.createElement("input");
        form.appendChild(field);
        document.body.appendChild(form);

        /** @type {Element|null} */
        let seen = null;
        form.addEventListener("htmx:afterRequest", (event) => {
            seen = htmxRequestOrigin(event);
        });
        field.dispatchEvent(htmxEvent(field));

        // The whole point: the form hears it, but it is the field's request.
        expect(seen).toBe(field);
        form.remove();
    });

    it("falls back to the event target when no detail is carried", () => {
        const button = document.createElement("button");
        document.body.appendChild(button);

        /** @type {Element|null} */
        let seen = null;
        button.addEventListener("htmx:afterRequest", (event) => {
            seen = htmxRequestOrigin(event);
        });
        button.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true}));

        expect(seen).toBe(button);
        button.remove();
    });

    it("answers null rather than guessing", () => {
        expect(htmxRequestOrigin(null)).toBeNull();
        expect(htmxRequestOrigin(undefined)).toBeNull();
    });
});

describe("isOwnHtmxRequest()", () => {
    it("is true only for the element's own request", () => {
        const form = document.createElement("form");
        const field = document.createElement("input");
        form.appendChild(field);

        expect(isOwnHtmxRequest(form, htmxEvent(form))).toBe(true);
        expect(isOwnHtmxRequest(form, htmxEvent(field))).toBe(false);
    });

    it("tolerates a missing element", () => {
        expect(isOwnHtmxRequest(null, htmxEvent(document.createElement("form")))).toBe(false);
    });
});
