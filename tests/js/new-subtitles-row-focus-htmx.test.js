/**
 * The keyboard focus on a New Subtitles row with the shipped htmx, through each live update that
 * redraws, removes, or moves the focused row: the focus stays on the row's control, or moves to the
 * row that takes the place of a row that left the list, and never falls to the page.
 *
 * Mirrors: web/assets/js/app/new-subtitles.js
 */

import {afterAll, beforeAll, describe, expect, it, vi} from "vitest";
import {installRealHtmx} from "./support/real-htmx.js";

vi.mock("app/context-menus", () => ({loadCtxDialog: vi.fn()}));
vi.mock("app/mercure-stream", () => ({addMercureTopicsFromUrl: vi.fn(), onMercureEvent: vi.fn(() => vi.fn()), removeMercureTopics: vi.fn()}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/combobox", () => ({getComboboxFromElement: vi.fn()}));
vi.mock("app/restore-job", () => ({followJob: vi.fn()}));

await import("../../web/assets/js/app/new-subtitles.js");

/**
 * @param {string} id
 * @param {string} [extra] what the row's tag carries besides its id
 */
const row = (id, extra = "") => `<div id="new-subtitle-${id}" class="ns-row" data-new-subtitle-row data-id="${id}"${extra}><input type="checkbox" class="ns-select" value="${id}"><button type="button" data-row-action="review">Review</button><button type="button" data-row-action="check">Checked</button></div>`;

/** Draws the page with rows 5, 7, and 9. */
const draw = () => {
    document.body.innerHTML = `<div id="new-subtitles"><div data-new-subtitles-list>${row("5")}${row("7")}${row("9")}</div><div id="new-subtitles-sink"></div></div>`;
};

/** @param {string} id @param {string} action */
const control = (id, action) => /** @type {HTMLElement} */ (document.querySelector(`#new-subtitle-${id} [data-row-action="${action}"]`));

/**
 * Lands an answer in the page's sink as a live update's answer lands, with its rows out of band,
 * and lets what the page queued for once the answer is swapped run.
 *
 * @param {string} html
 */
const land = async (html) => {
    /** @type {any} */ (window).htmx.swap("#new-subtitles-sink", html, {swapStyle: "innerHTML"});
    await Promise.resolve();
};

describe("the keyboard focus on a New Subtitles row with the shipped htmx", () => {
    beforeAll(() => {
        installRealHtmx();
    });

    afterAll(() => {
        delete (/** @type {any} */ (window)).htmx;
        document.body.innerHTML = "";
    });

    it("stays on the control of a row a live update draws again", async () => {
        draw();
        control("7", "check").focus();

        await land(row("7", ' hx-swap-oob="outerHTML"'));

        expect(document.activeElement).toBe(control("7", "check"));
    });

    it("moves to the row in the place of a row a live update removes", async () => {
        draw();
        control("7", "check").focus();

        await land('<div id="new-subtitle-7" hx-swap-oob="delete"></div>');

        expect(document.querySelector("#new-subtitle-7")).toBeNull();
        expect(document.activeElement).toBe(control("9", "check"));
    });

    it("moves to the row before when the last row is removed", async () => {
        draw();
        control("9", "review").focus();

        await land('<div id="new-subtitle-9" hx-swap-oob="delete"></div>');

        expect(document.activeElement).toBe(control("7", "review"));
    });

    it("stays where the person put it when another row is removed or drawn again", async () => {
        draw();
        control("5", "review").focus();

        await land(`<div id="new-subtitle-9" hx-swap-oob="delete"></div>${row("7", ' hx-swap-oob="outerHTML"')}`);

        expect(document.activeElement).toBe(control("5", "review"));
    });

    it("is not taken back by a later redraw once the person moved it off the list", async () => {
        draw();
        control("7", "check").focus();
        await land('<div id="new-subtitle-7" hx-swap-oob="delete"></div>');
        /** @type {HTMLElement} */ (document.activeElement).blur();
        document.querySelector("[data-new-subtitles-list]")?.insertAdjacentHTML("beforeend", row("7"));

        await land(row("7", ' hx-swap-oob="outerHTML"'));

        expect(document.activeElement).toBe(document.body);
    });
});
