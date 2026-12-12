/**
 * The keyboard focus on a New Subtitles row that a live update draws again: it stays on the row's
 * control when the focus was in the row, and a redraw whose answer drew no row forgets it, so a
 * later redraw of that row never takes the focus back after the person moved it off the page, as a
 * click on an empty place does.
 *
 * Mirrors: web/assets/js/app/new-subtitles.js
 */

import {afterAll, describe, expect, it, vi} from "vitest";

vi.mock("app/context-menus", () => ({loadCtxDialog: vi.fn()}));
vi.mock("app/mercure-stream", () => ({addMercureTopicsFromUrl: vi.fn(), onMercureEvent: vi.fn(() => vi.fn()), removeMercureTopics: vi.fn()}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/combobox", () => ({getComboboxFromElement: vi.fn()}));
vi.mock("app/restore-job", () => ({followJob: vi.fn()}));

const {keepRowFocus, restoreRowFocus} = await import("../../web/assets/js/app/new-subtitles.js");

/** @param {string} id */
const row = (id) => `<div class="ns-row" data-new-subtitle-row data-id="${id}"><button type="button">Review</button><button type="button">Checked</button></div>`;

/** Draws the page with rows 5 and 7. */
const draw = () => {
    document.body.innerHTML = `<div id="new-subtitles"><div data-new-subtitles-list>${row("5")}${row("7")}</div></div>`;
};

/** @param {string} id */
const rowOf = (id) => /** @type {HTMLElement} */ (document.querySelector(`[data-new-subtitle-row][data-id="${id}"]`));

/**
 * Swaps a row as htmx's out-of-band swap does, raising the two events around it.
 *
 * @param {string} id the row the swap replaces
 * @param {string} html what the answer draws in its place
 */
const swap = (id, html) => {
    const old = rowOf(id);
    keepRowFocus(new CustomEvent("htmx:oobBeforeSwap", {detail: {target: old}}));
    const holder = document.createElement("div");
    holder.innerHTML = html;
    const drawn = /** @type {HTMLElement} */ (holder.firstElementChild);
    old.replaceWith(drawn);
    restoreRowFocus(/** @type {any} */ ({target: drawn}));
};

describe("the keyboard focus on a New Subtitles row drawn again", () => {
    afterAll(() => {
        document.body.innerHTML = "";
    });

    it("stays on the same control of the row", () => {
        draw();
        /** @type {HTMLElement} */ (rowOf("5").querySelectorAll("button")[1]).focus();

        swap("5", row("5"));

        expect(document.activeElement).toBe(rowOf("5").querySelectorAll("button")[1]);
    });

    it("is not taken back by a later redraw after a redraw that drew no row", () => {
        draw();
        /** @type {HTMLElement} */ (rowOf("5").querySelectorAll("button")[1]).focus();
        swap("5", '<div class="ns-row-gone" data-id="5"></div>');
        document.querySelector(".ns-row-gone")?.replaceWith(document.createRange().createContextualFragment(row("5")));
        /** @type {HTMLElement} */ (document.activeElement).blur();

        swap("5", row("5"));

        expect(document.activeElement).toBe(document.body);
    });
});
