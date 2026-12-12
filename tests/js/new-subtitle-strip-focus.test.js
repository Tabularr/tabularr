/**
 * The keyboard focus on the strip of Edit Subtitles, with the shipped htmx, when the strip is
 * drawn again: by a live update of its row, as another tab's Checked raises, or by the answer to
 * one of its own buttons.
 *
 * Mirrors: web/assets/js/app/new-subtitle-walk.js
 */

import {afterAll, beforeAll, describe, expect, it, vi} from "vitest";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

vi.mock("app/subtitle-tree", () => ({
    managerRoot: () => document.getElementById("subtitle-manager"),
    showSource: vi.fn(),
    selectedRows: () => [],
}));

const {drawStrip} = await import("../../web/assets/js/app/new-subtitle-walk.js");

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

/**
 * The strip of New Subtitles row 7, with its buttons in their places: Back to New Subtitles, an
 * alert, Ask Bazarr to Sync, Delete and Blacklist, Ignore, and Checked.
 *
 * @param {{offers?: boolean}} [state] whether the subtitle manager offers its two requests
 */
const strip = ({offers = false} = {}) => `<div id="new-subtitles-strip" data-new-subtitle-id="7">`
    + '<a class="btn" href="/new-subtitles">Back to New Subtitles</a>'
    + '<button type="button" class="btn alert-chip-action" data-action="subtitles.open-clean">Ads found</button>'
    + `<button type="button" class="btn"${offers ? "" : ' aria-disabled="true"'}>Ask Bazarr to Sync</button>`
    + `<button type="button" class="btn btn--danger"${offers ? "" : ' aria-disabled="true"'}>Delete and Blacklist</button>`
    + '<button type="button" class="btn" hx-post="/ui/new-subtitles/ignore" hx-target="#new-subtitles-strip" hx-swap="outerHTML">Ignore</button>'
    + '<button type="button" class="btn btn--primary">Checked</button>'
    + "</div>";

/** @param {string} label */
const button = (label) => Array.from(document.querySelectorAll("#new-subtitles-strip button")).find((element) => element.textContent === label);

describe("the keyboard focus on the strip of Edit Subtitles", () => {
    beforeAll(() => {
        installRealHtmx();
    });

    afterAll(() => {
        delete (/** @type {any} */ (window)).htmx;
        document.body.innerHTML = "";
    });

    it("stays on the same button when a live update draws the strip again and turns its requests on", async () => {
        sent.length = 0;
        document.body.innerHTML = `<div id="subtitle-manager">${strip()}<button type="button">Close</button></div>`;
        const held = /** @type {HTMLElement} */ (button("Delete and Blacklist"));
        held.focus();

        void drawStrip();
        unanswered("GET").forEach((request) => request.answer(strip({offers: true})));
        await settle();

        const drawn = button("Delete and Blacklist");
        expect(drawn).not.toBe(held);
        expect(drawn?.hasAttribute("aria-disabled")).toBe(false);
        expect(document.activeElement).toBe(drawn);
    });

    it("stays on the button in the same place when the strip's own Ignore answers with the strip", async () => {
        sent.length = 0;
        document.body.innerHTML = `<div id="subtitle-manager">${strip()}</div>`;
        /** @type {any} */ (window).htmx.process(document.body);
        const ignore = /** @type {HTMLElement} */ (button("Ignore"));
        ignore.focus();

        ignore.click();
        await settle();
        unanswered("POST").forEach((request) => request.answer(strip().replace(">Ignore<", ">Stop Ignoring<")));
        await settle();

        expect(document.activeElement).toBe(button("Stop Ignoring"));
    });

    it("leaves the focus where it is when it is outside the strip", async () => {
        sent.length = 0;
        document.body.innerHTML = `<div id="subtitle-manager">${strip()}<button type="button" id="outside">Close</button></div>`;
        const outside = /** @type {HTMLElement} */ (document.getElementById("outside"));
        outside.focus();

        void drawStrip();
        unanswered("GET").forEach((request) => request.answer(strip({offers: true})));
        await settle();

        expect(document.activeElement).toBe(outside);
    });
});
