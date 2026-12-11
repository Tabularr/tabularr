/**
 * Every redraw of a card on a Metadata Matches page keeps the page where the person left it: the
 * card acted on stands where it stood on the screen, and when it left the list, the card that took
 * its place stands there. A redraw nobody acted on, such as a live update, keeps the card at the
 * top of the screen where it was. This holds for a card drawn again in place, a page refilled after
 * a Hide, a card a live update takes away, and any answer htmx swaps into a card, even when the
 * swap leaves the box that scrolls the page at its top.
 */
import {afterEach, describe, expect, it} from "vitest";

const {holdPlace, redrawCard, refillPage, dropDecidedCards} = await import("app/review-matches-refill");

/** The height of a card in the page these tests draw, in pixels, unless `heights` names another. */
const CARD = 300;

/**
 * The height of each card whose title id a test names, in pixels, which a test changes to draw a
 * card again taller or shorter.
 *
 * @type {Map<string, number>}
 */
const heights = new Map();

/** The top of the list inside the box that scrolls, below the page's heading. */
const LIST_TOP = 400;

/**
 * Draws a page of cards inside a box that scrolls, and gives each card the place on the screen the
 * box's scroll puts it at, because jsdom lays nothing out.
 *
 * @param {number[]} titles
 * @returns {HTMLElement} The box that scrolls.
 */
function page(titles) {
    document.body.innerHTML = `
        <div class="app-layout" style="overflow-y: auto">
            <div class="pm-view" id="review-matches">
                <div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=orders&amp;group=switch" data-page-url="/metadata-matches/episodes?view=orders&amp;group=switch"></div>
                <div class="pm-list">${titles.map(card).join("")}</div>
            </div>
        </div>`;
    const layout = /** @type {HTMLElement} */ (document.querySelector(".app-layout"));
    layout.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 56, bottom: 900, left: 0, right: 1440, height: 844, width: 1440});
    laidOut(layout);
    return layout;
}

/**
 * @param {number} id
 * @param {string} [text] The text of the card's heading.
 * @param {string} [live] ` data-live-morph` for a card that app/live-morph patches in place.
 */
function card(id, text = `Series ${id}`, live = "") {
    return `<article id="episode-card-${id}" class="card pm-row" data-episode-card${live} data-match-target data-match-title="${id}" hx-vals='{"card_order":"","view_group":"switch"}'><h3>${text}</h3><button type="button" data-action="set-episode-order.open-dialog">Set in Plex…</button></article>`;
}

/**
 * Gives every card of the page its place on the screen from its index and the box's scroll.
 *
 * @param {HTMLElement} layout
 */
function laidOut(layout) {
    for (const element of document.querySelectorAll("[data-match-target]")) {
        /** @type {HTMLElement} */ (element).getBoundingClientRect = () => {
            const all = [...document.querySelectorAll("[data-match-target]")];
            const heightOf = (/** @type {Element} */ one) => heights.get(one.getAttribute("data-match-title") ?? "") ?? CARD;
            const top = 56 + LIST_TOP + all.slice(0, all.indexOf(element)).reduce((sum, one) => sum + heightOf(one), 0) - layout.scrollTop;
            return /** @type {DOMRect} */ ({top, bottom: top + heightOf(element), left: 0, right: 1440, height: heightOf(element), width: 1440});
        };
    }
}

/**
 * The place of a card on the screen, as its top inside the box that scrolls.
 *
 * @param {number} id
 * @returns {number}
 */
function topOf(id) {
    const element = document.querySelector(`[data-match-title="${id}"]`);
    return element === null ? Number.NaN : Math.round(element.getBoundingClientRect().top);
}

/**
 * A stand-in for htmx 2's `ajax` that swaps the way htmx does: it raises `htmx:beforeSwap` on the
 * target, where app/live-morph patches a live region in the capture phase, swaps the answer in
 * when nothing patched it, raises `htmx:afterSwap`, answers the call, and raises
 * `htmx:afterSettle` on what it swapped in 20 ms later, as htmx's `defaultSettleDelay` does.
 *
 * @param {HTMLElement} layout The box that scrolls, whose cards are laid out again after each swap.
 * @param {(target: HTMLElement) => {html: string, swap?: () => void}} answer The answer for a call, and what its swap does to the page besides.
 */
function htmxLike(layout, answer) {
    /** @type {Promise<void>[]} */
    const settled = [];
    return {
        settled,
        ajax(/** @type {string} */ _verb, /** @type {string} */ _url, /** @type {{target: HTMLElement, source?: Element}} */ options) {
            const target = options.target;
            const {html, swap} = answer(target);
            const detail = {target, elt: options.source ?? target, serverResponse: html, shouldSwap: true, isError: false, liveMorphed: false};
            target.dispatchEvent(new CustomEvent("htmx:beforeSwap", {bubbles: true, cancelable: true, detail}));
            let swapped = target;
            if (!detail.liveMorphed) {
                const id = target.id;
                target.outerHTML = html;
                swapped = /** @type {HTMLElement} */ (document.getElementById(id));
            }
            swap?.();
            laidOut(layout);
            swapped.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true, detail: {target}}));
            settled.push(new Promise((resolve) => {
                setTimeout(() => {
                    swapped.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target}}));
                    resolve();
                }, 20);
            }));
            return Promise.resolve();
        },
    };
}

afterEach(() => {
    heights.clear();
    delete /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx;
});

describe("the page stays where the person left it", () => {
    it("keeps a card drawn again in place where it stood, even when the swap scrolled the box to its top", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(7);
        const htmx = htmxLike(layout, () => ({html: card(7), swap: () => (layout.scrollTop = 0)}));

        await redrawCard(htmx, /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7']")));
        await Promise.all(htmx.settled);

        expect(layout.scrollTop).toBe(1900);
        expect(topOf(7)).toBe(before);
    });

    it("keeps the card the person reads in place when a card above the screen is drawn again taller", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(6);
        const htmx = htmxLike(layout, () => ({html: card(2), swap: () => heights.set("2", 500)}));

        await redrawCard(htmx, /** @type {HTMLElement} */ (document.querySelector("[data-match-title='2']")));
        await Promise.all(htmx.settled);

        expect(topOf(6)).toBe(before);
    });

    it("keeps the card the person reads in place when several cards above the screen are drawn again at once", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(6);
        const grown = new Map([["2", 500], ["3", 700], ["7", 100]]);
        const htmx = htmxLike(layout, (target) => {
            const id = target.getAttribute("data-match-title") ?? "";
            return {html: card(Number(id)), swap: () => heights.set(id, grown.get(id) ?? CARD)};
        });

        await Promise.all(["2", "3", "7"].map((id) => redrawCard(htmx, /** @type {HTMLElement} */ (document.querySelector(`[data-match-title='${id}']`)))));
        await Promise.all(htmx.settled);

        expect(topOf(6)).toBe(before);
    });

    it("keeps a card the person acted on in place when its answer makes it taller", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(7);
        const htmx = htmxLike(layout, () => ({html: card(7), swap: () => heights.set("7", 600)}));
        const button = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7'] button"));

        await htmx.ajax("POST", "/ui/title/7/episode-orders/use", {target: /** @type {HTMLElement} */ (button.closest("article")), source: button});
        await Promise.all(htmx.settled);

        expect(topOf(7)).toBe(before);
    });

    it("keeps a card that app/live-morph patches where it stood, though the patch moved the page before any other listener of the swap ran", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        document.querySelector(".pm-list").innerHTML = [1, 2, 3, 4, 5, 6, 7, 8].map((id) => card(id, `Series ${id}`, " data-live-morph")).join("");
        laidOut(layout);
        layout.scrollTop = 1900;
        const before = topOf(7);
        // The patch runs in app/live-morph's capture listener, and a patch can move the page, as the
        // browser's scroll anchoring or a layout change does, before any listener after it runs.
        const patchMoves = () => {
            layout.scrollTop = 1500;
            laidOut(layout);
        };
        document.addEventListener("htmx:beforeSwap", patchMoves, true);
        const target = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7']"));
        const htmx = htmxLike(layout, () => ({html: card(7, "Series 7 again", " data-live-morph")}));

        try {
            await redrawCard(htmx, target);
            expect(document.querySelector("[data-match-title='7']")).toBe(target);
            expect(target.querySelector("h3")?.textContent).toBe("Series 7 again");
            expect(topOf(7)).toBe(before);
            await Promise.all(htmx.settled);
        } finally {
            document.removeEventListener("htmx:beforeSwap", patchMoves, true);
        }

        expect(topOf(7)).toBe(before);
    });

    it("puts the card that took the place of the one acted on where that one stood when a refill took it off the list", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(7);
        const acted = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7'] button"));
        const htmx = {
            ajax(/** @type {string} */ _verb, /** @type {string} */ _url, /** @type {{handler: Function, target: HTMLElement}} */ options) {
                options.handler(options.target, {xhr: {status: 200, responseText: `<div id="review-matches-params" hidden data-refill-url="/r" data-page-url="/metadata-matches/episodes?view=orders&amp;group=switch"></div><div class="pm-list">${[1, 2, 3, 4, 5, 6, 8, 9].map(card).join("")}</div>`}});
                layout.scrollTop = 0;
                laidOut(layout);
                return Promise.resolve();
            },
        };

        await refillPage(htmx, acted);

        expect(topOf(8)).toBe(before);
    });

    it("keeps the card at the top of the screen where it stood when a live update takes a card above it away", () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(6);

        dropDecidedCards(new CustomEvent("provider-matches-changed", {detail: {titleIds: [2]}}));
        laidOut(layout);

        expect(document.querySelector("[data-match-title='2']")).toBeNull();
        expect(topOf(6)).toBe(before);
    });

    it("keeps the card an htmx answer is swapped into where it stood, whatever the swap did to the scroll", () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const target = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7']"));
        const before = topOf(7);

        target.dispatchEvent(new CustomEvent("htmx:beforeSwap", {bubbles: true, detail: {target, elt: target.querySelector("button")}}));
        target.outerHTML = card(7);
        layout.scrollTop = 0;
        laidOut(layout);
        document.querySelector("[data-match-title='7']")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target}}));

        expect(topOf(7)).toBe(before);
    });

    it("leaves a swap of the whole list, such as the other half of the switch, to start at its top", () => {
        const layout = page([1, 2, 3]);
        layout.scrollTop = 300;
        const box = /** @type {HTMLElement} */ (document.getElementById("review-matches"));

        box.dispatchEvent(new CustomEvent("htmx:beforeSwap", {bubbles: true, detail: {target: box}}));
        layout.scrollTop = 0;
        box.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: box}}));

        expect(layout.scrollTop).toBe(0);
    });

    it("holds the place of the card at the top of the screen when nobody acted on a card", () => {
        const layout = page([1, 2, 3, 4, 5]);
        layout.scrollTop = 700;
        const box = /** @type {HTMLElement} */ (document.getElementById("review-matches"));
        const before = topOf(2);
        const restore = holdPlace(box);

        layout.scrollTop = 0;
        restore();

        expect(topOf(2)).toBe(before);
    });
});
