/**
 * Tests for stacked-modal.js: a modal over another closes alone on Escape.
 *
 * Mirrors: web/assets/js/app/stacked-modal.js
 */

import {beforeEach, describe, expect, it, vi} from "vitest";
import {pushLayer} from "app/escape-layers";
import "app/stacked-modal";

/** @param {string} id */
function swapInto(id) {
    document.getElementById(id).dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
}

beforeEach(() => {
    document.body.innerHTML = `<div id="under"></div><div id="task-monitor-stack-anchor"></div><div id="task-log-modal-anchor"></div>`;
});

describe("a stacked modal", () => {
    it("closes on Escape and leaves the modal under it open", () => {
        const closeUnder = vi.fn();
        const under = pushLayer({element: document.getElementById("under"), dismiss: closeUnder});
        document.getElementById("task-monitor-stack-anchor").innerHTML = '<div class="modal-backdrop"></div>';
        swapInto("task-monitor-stack-anchor");

        document.body.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));

        expect(document.querySelector(".modal-backdrop")).toBeNull();
        expect(closeUnder).not.toHaveBeenCalled();
        under.release();
    });

    it("is only what lands in the stack's anchor", () => {
        document.getElementById("task-log-modal-anchor").innerHTML = '<div class="modal-backdrop"></div>';
        swapInto("task-log-modal-anchor");

        document.body.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));

        expect(document.querySelector(".modal-backdrop")).not.toBeNull();
    });
});
