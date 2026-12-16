/**
 * A click on an order's name in an Episode Matching card, through the shipped htmx with answers that
 * wait for the test, as a slow server sends them. The click washes the row it opens the card on at
 * once, while the card is drawn again, so until the new card arrives nothing on the card may act for
 * an order the wash does not show: the panels of the order drawn before are taken away, what the
 * click sends is the order the wash shows, and every other request sent from the card, such as the
 * redraw when a task ends, asks for that order too.
 *
 * Mirrors: web/assets/js/app/review-matches-seasons.js
 */

import {afterAll, beforeAll, beforeEach, describe, expect, it} from "vitest";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

/**
 * A card drawn open on TMDB Aired, with a row for each of three orders and the Tabularr panel of
 * TMDB Aired, whose Set in Tabularr posts that order.
 *
 * @param {string} open The order the card is drawn open on, as `service|value`, or '' for none.
 * @returns {string}
 */
function card(open) {
    const row = (pick, name) => {
        const washed = pick === open;
        return `<tr${washed ? ' class="is-card-order"' : ""} data-season-name="${name}"><th><button type="button" class="pm-seasons__pick pm-seasons__pick--card" aria-pressed="${washed}"`
            + ` hx-get="/partials/title/1/episode-order-card" hx-vals='${JSON.stringify({card_order: washed ? "" : pick})}' data-card-order-pick="${pick}"`
            + ` hx-target="closest [data-match-target]" hx-swap="outerHTML" hx-sync="closest [data-match-target]:replace" data-action="review-matches.card-order">${name}</button></th></tr>`;
    };
    const [service, value] = open.split("|");
    const panels = open === "" ? "" : `<h3 class="pm-section-head">What ${open} Would Do</h3><ul class="pm-reach" data-card-panels><li class="pm-reach__panel" data-reach="tabularr">`
        + `<button type="button" data-row-action="use-order" hx-post="/ui/title/1/episode-orders/use" hx-vals='${JSON.stringify({service, order: value})}' hx-target="closest [data-match-target]" hx-swap="outerHTML">Set in Tabularr</button></li></ul>`;
    return `<article id="episode-card-1" data-match-target data-episode-card data-match-title="1" hx-vals='${JSON.stringify({card_order: open, view_group: "needs"})}'>`
        + `<table><tbody>${row("themoviedb|aired:", "TMDB Aired")}${row("themoviedb|dvd:", "TMDB DVD")}${row("thetvdb|aired:", "TVDB Aired")}</tbody></table>${panels}</article>`;
}

/**
 * Draws the card again as a task's end does, sent from the card itself. A click that replaces it
 * aborts it, which ends its promise.
 *
 * @param {HTMLElement} article
 */
const redraw = (article) => {
    Promise.resolve(window.htmx.ajax("GET", "/partials/title/1/episode-order-card", {target: article, swap: "outerHTML", source: article})).catch(() => {});
};

/** @param {string} name */
const pickOf = (name) => /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".pm-seasons__pick--card")).find((button) => button.textContent === name));

/** @returns {string[]} The rows washed now, by name. */
const washed = () => Array.from(document.querySelectorAll("tr.is-card-order")).map((row) => /** @type {HTMLElement} */ (row).dataset.seasonName ?? "");

/**
 * The order a request asks the card to be drawn open on, from its address or its body.
 *
 * @param {{url: string, body: string}} request
 * @returns {string|null}
 */
const cardOrderOf = (request) => new URLSearchParams(request.url.split("?")[1] ?? request.body).get("card_order");

describe("A click on an order's name while the card is drawn again", () => {
    beforeAll(async () => {
        installRealHtmx();
        // A browser ends an aborted request at once, which frees the card for the request that replaced it.
        window.XMLHttpRequest.prototype.abort = function () {
            this.answered = true;
            this.onabort?.();
        };
        // The page delegates each data-action as main.js does.
        const {installActionDelegation} = await import("app/actions");
        installActionDelegation();
        await import("app/review-matches-seasons");
    });

    afterAll(() => {
        delete window.htmx;
        document.body.innerHTML = "";
    });

    beforeEach(() => {
        // The requests of an earlier test went to a card that is gone.
        sent.forEach((request) => {
            request.answered = true;
        });
        document.body.innerHTML = card("themoviedb|aired:");
        window.htmx.process(document.body);
    });

    it("takes the panels of the order drawn before away at once, so a press right after it sends nothing for that order", async () => {
        pickOf("TMDB DVD").click();
        await settle();

        expect(washed()).toEqual(["TMDB DVD"]);
        expect(document.querySelector("[data-card-panels]")).toBeNull();
        expect(document.querySelector(".pm-section-head")).toBeNull();
        /** @type {HTMLElement|null} */ (document.querySelector('[data-row-action="use-order"]'))?.click();
        await settle();
        expect(unanswered("POST").map((request) => request.body)).toEqual([], "No press sets TMDB Aired under the wash of TMDB DVD.");
    });

    it("sends the order its wash shows when a second order is clicked before the first answer comes", async () => {
        pickOf("TMDB DVD").click();
        pickOf("TVDB Aired").click();
        await settle();

        expect(washed()).toEqual(["TVDB Aired"]);
        expect(cardOrderOf(unanswered("GET").at(-1) ?? {url: "", body: ""})).toBe("thetvdb|aired:");
    });

    it("closes the card when the washed order is clicked again before its answer comes, as the wash shows", async () => {
        pickOf("TMDB DVD").click();
        pickOf("TMDB DVD").click();
        await settle();

        expect(washed()).toEqual([]);
        expect(cardOrderOf(unanswered("GET").at(-1) ?? {url: "", body: ""})).toBe("");
    });

    it("opens the card on the order drawn open when it is clicked again after another order, as the wash shows", async () => {
        pickOf("TMDB DVD").click();
        pickOf("TMDB Aired").click();
        await settle();

        expect(washed()).toEqual(["TMDB Aired"]);
        expect(cardOrderOf(unanswered("GET").at(-1) ?? {url: "", body: ""})).toBe("themoviedb|aired:");
    });

    it("replaces a redraw a task's end sent just before the click, so the card opens on the clicked order", async () => {
        const article = /** @type {HTMLElement} */ (document.getElementById("episode-card-1"));
        redraw(article);
        await settle();
        pickOf("TMDB DVD").click();
        await settle();

        const waiting = unanswered("GET");
        expect(waiting.map(cardOrderOf)).toEqual(["themoviedb|dvd:"], "The click replaced the redraw.");
        waiting.forEach((request) => request.answer(card(cardOrderOf(request) ?? "")));
        await settle();
        expect(washed()).toEqual(["TMDB DVD"]);
    });

    it("has a redraw a task's end asked for before the answer comes ask for the clicked order", async () => {
        pickOf("TMDB DVD").click();
        const article = /** @type {HTMLElement} */ (document.getElementById("episode-card-1"));
        redraw(article);
        await settle();
        unanswered("GET").forEach((request) => request.answer(card("themoviedb|dvd:")));
        await settle();
        unanswered("GET").forEach((request) => request.answer(card(cardOrderOf(request) ?? "")));
        await settle();

        expect(washed()).toEqual(["TMDB DVD"]);
        expect(document.querySelector(".pm-section-head")?.textContent).toBe("What themoviedb|dvd: Would Do");
    });
});
