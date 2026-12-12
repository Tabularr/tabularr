/**
 * The New Subtitles page's own requests with the shipped htmx, which queues a request that the
 * page sends while another of its requests is on its way.
 *
 * Mirrors: web/assets/js/app/new-subtitles.js
 */

import {afterAll, beforeAll, describe, expect, it, vi} from "vitest";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

vi.mock("app/context-menus", () => ({loadCtxDialog: vi.fn()}));
vi.mock("app/mercure-stream", () => ({addMercureTopicsFromUrl: vi.fn(), onMercureEvent: vi.fn(() => vi.fn()), removeMercureTopics: vi.fn()}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/combobox", () => ({getComboboxFromElement: vi.fn()}));
vi.mock("app/restore-job", () => ({followJob: vi.fn()}));

const {installActionDelegation} = await import("app/actions");
const {drawArrivals, followCount, readUnreadRows, resetFactsForTests} = await import("../../web/assets/js/app/new-subtitles.js");

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

/** @param {string[]} ids @param {string[]} [checked] @param {boolean} [unread] */
const rows = (ids, checked = [], unread = false) => ids.map((id) => `<div class="ns-row" data-new-subtitle-row data-id="${id}"${unread ? " data-unread" : ""}>
    <input type="checkbox" class="ns-select" value="${id}"${checked.includes(id) ? " checked" : ""}></div>`).join("");

/** @param {string} drawnAt @param {string} body */
const content = (drawnAt, body) => `<form id="new-subtitles-filters"><input type="hidden" name="status" value="waiting"></form>
    <div id="new-subtitles-arrivals"></div>
    <div data-new-subtitles-list data-total="3" data-selectable="3" data-page="1" data-drawn-at="${drawnAt}">${body}</div>
    <div id="new-subtitles-sink"></div>`;

describe("new-subtitles with the shipped htmx", () => {
    beforeAll(() => {
        installRealHtmx();
        installActionDelegation();
    });

    afterAll(() => {
        delete (/** @type {any} */ (window)).htmx;
        document.body.innerHTML = "";
        resetFactsForTests();
    });

    it("Show Them keeps the check marks when a facts request of the page is on its way", async () => {
        document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", rows(["1", "2"], ["1"], true))}</div>`;
        readUnreadRows();
        expect(unanswered("POST").map((request) => request.url)).toEqual(["/ui/new-subtitles/facts"]);
        drawArrivals(1);

        /** @type {HTMLElement} */ (document.querySelector('[data-action="new-subtitles.show-arrivals"]')).click();
        await settle();
        unanswered("POST").forEach((request) => request.answer(""));
        await settle();
        unanswered("GET").forEach((request) => request.answer(content("2026-12-03 12:05:00", rows(["9", "1", "2"]))));
        await settle();

        expect(sent.filter((request) => request.method === "GET").map((request) => request.url.split("?")[0])).toEqual(["/partials/new-subtitles"]);
        expect(document.querySelector("[data-new-subtitles-list]")?.getAttribute("data-drawn-at")).toBe("2026-12-03 12:05:00");
        expect(/** @type {HTMLInputElement} */ (document.querySelector('.ns-select[value="1"]')).checked).toBe(true);
        expect(/** @type {HTMLInputElement} */ (document.querySelector('.ns-select[value="9"]')).checked).toBe(false);
    });

    it("reads every row that was not read yet when the list is drawn again while a facts request is on its way", async () => {
        resetFactsForTests();
        sent.length = 0;
        const ids = Array.from({length: 15}, (_, i) => String(i + 101));
        document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", rows(ids, [], true))}</div>`;
        readUnreadRows();
        drawArrivals(1);
        /** @type {HTMLElement} */ (document.querySelector('[data-action="new-subtitles.show-arrivals"]')).click();
        await settle();

        // The server keeps the facts each request read, so a facts answer draws its rows read, and
        // a list drawn after it draws them read too.
        const readOnServer = new Set();
        const unreadIds = () => ids.filter((id) => !readOnServer.has(id));
        for (let round = 0; round < 10 && (unanswered("POST").length > 0 || unanswered("GET").length > 0); round++) {
            unanswered("POST").forEach((request) => {
                const read = new URLSearchParams(request.body).getAll("ids[]");
                read.forEach((id) => {
                    readOnServer.add(id);
                    document.querySelector(`[data-new-subtitle-row][data-id="${id}"]`)?.removeAttribute("data-unread");
                });
                request.answer("");
            });
            unanswered("GET").forEach((request) => request.answer(content("2026-12-03 12:05:00",
                rows(ids.filter((id) => readOnServer.has(id))) + rows(unreadIds(), [], true))));
            await settle();
        }

        const read = sent.filter((request) => request.method === "POST").flatMap((request) => new URLSearchParams(request.body).getAll("ids[]"));
        expect(new Set(read)).toEqual(new Set(ids));
        expect(document.querySelectorAll("[data-new-subtitle-row][data-unread]").length).toBe(0);
    });

    it("follows later changes after another tab marked a row while a facts request was on its way", async () => {
        resetFactsForTests();
        sent.length = 0;
        document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", rows(["1", "2"], [], true))}</div>`;
        readUnreadRows();

        await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 5, checked: [2]}}));
        await settle();
        unanswered("POST").forEach((request) => request.answer(""));
        await settle();
        const marked = '<div class="ns-row is-checked" id="new-subtitle-2" hx-swap-oob="true" data-new-subtitle-row data-id="2" data-just-marked></div>';
        unanswered("GET").forEach((request) => request.answer(marked));
        await settle();

        expect(document.querySelector('[data-new-subtitle-row][data-id="2"]')?.hasAttribute("data-just-marked")).toBe(false);
    });

    it("draws no row the list stopped showing while the rows a change named were on their way, as the bar's Ignore with a box checked does", async () => {
        sent.length = 0;
        document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", rows(["1", "2"], ["2"]).replaceAll('data-new-subtitle-row data-id="', 'data-new-subtitle-row id="new-subtitle-X" data-id="').replace("new-subtitle-X", "new-subtitle-1").replace("new-subtitle-X", "new-subtitle-2"))}</div>`;
        const missing = vi.fn();
        document.body.addEventListener("htmx:oobErrorNoTarget", missing);

        // The hub's event for the bar's Ignore names row 2, which the list still shows.
        await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 4, ignored: [2], checked: [1]}}));
        await settle();
        // The bar's answer draws the whole list again without row 2, its sink with it, before the
        // rows arrive.
        /** @type {HTMLElement} */ (document.getElementById("new-subtitles")).innerHTML = content("2026-12-03 12:01:00",
            '<div class="ns-row" id="new-subtitle-1" data-new-subtitle-row data-id="1"><input type="checkbox" class="ns-select" value="1"></div>');
        unanswered("GET").forEach((request) => request.answer(
            '<div class="ns-row is-checked" id="new-subtitle-1" hx-swap-oob="outerHTML" data-new-subtitle-row data-id="1" data-just-marked>one</div>'
            + '<div class="ns-row is-ignored" id="new-subtitle-2" hx-swap-oob="outerHTML" data-new-subtitle-row data-id="2" data-just-marked>two</div>'));
        await settle();

        expect(missing).not.toHaveBeenCalled();
        expect(document.getElementById("new-subtitle-1")?.textContent).toBe("one");
        expect(document.getElementById("new-subtitle-2")).toBeNull();
    });

    describe("the keyboard focus on a row drawn again on its own", () => {
        /**
         * A row with its buttons in their places, Delete and Blacklist turned off or on.
         *
         * @param {string} id
         * @param {{oob?: boolean, offers?: boolean, checked?: boolean}} [state]
         */
        const row = (id, {oob = false, offers = false, checked = false} = {}) => `<div class="ns-row${checked ? " is-checked" : ""}" id="new-subtitle-${id}"${oob ? ' hx-swap-oob="outerHTML"' : ""} data-new-subtitle-row data-id="${id}">`
            + `<input type="checkbox" class="ns-select" value="${id}"><span class="ns-actions">`
            + `<button type="button" data-row-action="blacklist"${offers ? "" : ' aria-disabled="true"'}>Delete and Blacklist</button>`
            + '<button type="button" data-action="new-subtitles.review" data-row-action="review">Review</button>'
            + '<button type="button" data-row-action="trash">Move to Trash</button>'
            + (checked ? '<button type="button" data-row-action="stop-ignoring">Stop Ignoring</button>' : '<button type="button" data-row-action="mark-checked">Checked</button>')
            + "</span></div>";

        it("keeps the focus on the same button of a row a live update draws again, as Bazarr's history read turns its Delete and Blacklist on", async () => {
            resetFactsForTests();
            sent.length = 0;
            document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", row("1") + row("2").replace("data-id=\"2\"", "data-id=\"2\" data-unread"))}</div>`;
            const blacklist = /** @type {HTMLElement} */ (document.querySelector('#new-subtitle-2 [data-row-action="blacklist"]'));
            blacklist.focus();
            expect(document.activeElement).toBe(blacklist);

            readUnreadRows();
            unanswered("POST").forEach((request) => request.answer(row("2", {oob: true, offers: true})));
            await settle();

            const drawn = document.querySelector('#new-subtitle-2 [data-row-action="blacklist"]');
            expect(drawn).not.toBe(blacklist);
            expect(drawn?.hasAttribute("aria-disabled")).toBe(false);
            expect(document.activeElement).toBe(drawn);
        });

        it("puts the focus on the button in the same place when the row drawn again no longer has the one that held it", async () => {
            resetFactsForTests();
            sent.length = 0;
            document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", row("1") + row("2").replace("data-id=\"2\"", "data-id=\"2\" data-unread"))}</div>`;
            /** @type {HTMLElement} */ (document.querySelector('#new-subtitle-2 [data-row-action="mark-checked"]')).focus();

            readUnreadRows();
            unanswered("POST").forEach((request) => request.answer(row("2", {oob: true, checked: true})));
            await settle();

            expect(document.activeElement).toBe(document.querySelector('#new-subtitle-2 [data-row-action="stop-ignoring"]'));
        });

        it("leaves the focus where it is when a live update draws another row again", async () => {
            resetFactsForTests();
            sent.length = 0;
            document.body.innerHTML = `<div id="new-subtitles">${content("2026-12-03 12:00:00", row("1") + row("2").replace("data-id=\"2\"", "data-id=\"2\" data-unread"))}</div>`;
            const review = /** @type {HTMLElement} */ (document.querySelector('#new-subtitle-1 [data-row-action="review"]'));
            review.focus();

            readUnreadRows();
            unanswered("POST").forEach((request) => request.answer(row("2", {oob: true, offers: true})));
            await settle();

            expect(document.activeElement).toBe(review);
        });
    });
});
