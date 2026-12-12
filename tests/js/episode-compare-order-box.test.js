/**
 * Tests for the order's combo box of Compare Episodes, and for what Compare Episodes no longer does:
 * it changes no order, so it registers no button that opens Set Episode Order, and it draws nothing
 * again when a task ends or when Tabularr's order of the series moves.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {describe, expect, it, vi} from "vitest";

/** @type {Record<string, Function>} */
const actions = {};
vi.mock("app/actions", () => ({registerActions: (map) => Object.assign(actions, map)}));

await import("app/episode-compare");
const {getComboboxFromElement, initComboboxAuto} = await import("app/combobox");
const {toast} = await import("app/toast");

/**
 * The `data-combo` attribute of the order's combo box, as the view draws it: each order by its name.
 *
 * @returns {string}
 */
function orderCombo() {
    const config = {name: "pick", value: "themoviedb|aired:", className: "combobox--sm", ariaLabel: "Episode Order", placeholder: "Choose an Order", options: [
        {value: "themoviedb|aired:", label: "TMDB Aired"},
        {value: "themoviedb|dvd:d1", label: "TMDB DVD"},
    ]};
    return JSON.stringify(config).replace(/&/g, "&amp;").replace(/"/g, "&quot;");
}

describe("Compare Episodes", () => {
    it("registers no button that sets an order", () => {
        expect(Object.keys(actions).sort()).toEqual(["episode-compare.add", "episode-compare.change", "episode-compare.export", "episode-compare.filter"]);
    });

    it("asks for nothing when a task ends or Tabularr's order of the series moves", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo()}" hx-get="/partials/title/7/episode-compare?body=1"></div></div>
            <div class="modal-footer" id="episode-compare-footer"><button data-action="modal.remove">Close</button></div></div>`;
        initComboboxAuto();
        const fetched = vi.spyOn(globalThis, "fetch");

        document.dispatchEvent(new CustomEvent("task-run-ended"));
        document.dispatchEvent(new CustomEvent("metadataChoicesSaved", {detail: {titleIds: [7]}}));
        document.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {detail: {titleIds: [7]}}));

        expect(fetched).not.toHaveBeenCalled();
        fetched.mockRestore();
    });
});

/** A request for another order that fails puts the order the dialog shows back in the box. */
describe("The order's combo box when the dialog cannot draw another order", () => {
    it("goes back to the order the dialog shows and says why", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo()}" hx-get="/partials/title/7/episode-compare?body=1"></div>
            <div class="inline-status" id="episode-compare-status" role="alert"></div></div></div>`;
        initComboboxAuto();
        const pick = /** @type {HTMLElement} */ (document.getElementById("eo-order-pick"));
        const combo = getComboboxFromElement(pick);
        combo?.setValue("themoviedb|dvd:d1", true);
        vi.spyOn(toast, "error");

        pick.dispatchEvent(new CustomEvent("htmx:sendError", {bubbles: true, detail: {elt: pick, xhr: {status: 0, responseText: ""}}}));

        expect(combo?.getValue()).toBe("themoviedb|aired:");
        expect(/** @type {HTMLInputElement} */ (document.querySelector("#eo-order-pick input[name='pick']")).value).toBe("themoviedb|aired:");
        expect(document.getElementById("episode-compare-status")?.textContent?.trim()).toBe("The server did not answer.");
    });
});

/**
 * Choosing an order draws the dialog's body again, the order's combo box with it, so the focus
 * goes back to the new box rather than to the page.
 */
describe("The order's combo box after another order is drawn", () => {
    it("takes the focus back", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo()}" hx-get="/partials/title/7/episode-compare?body=1"></div></div></div>`;
        const asked = document.createElement("div");
        asked.id = "eo-order-pick";
        initComboboxAuto();

        document.getElementById("episode-compare-body")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {requestConfig: {elt: asked}}}));

        expect(document.activeElement).toBe(document.getElementById("eo-order-pick-input"));
    });

    it("leaves the focus alone after another request of the dialog", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo()}" hx-get="/partials/title/7/episode-compare?body=1"></div>
            <button id="clear">Clear My Choices</button></div></div>`;
        initComboboxAuto();
        const clear = /** @type {HTMLElement} */ (document.getElementById("clear"));
        clear.focus();

        document.getElementById("episode-compare-body")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {requestConfig: {elt: clear}}}));

        expect(document.activeElement).toBe(clear);
    });
});
