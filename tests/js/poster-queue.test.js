import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {AHEAD_AT_ONCE, FETCHED_AT_ONCE, HELD_AT_ONCE, PosterMemory, PosterQueue, REMEMBERED_BYTES, forgetShownPosters} from "../../web/assets/js/app/poster-queue.js";

/** @type {Array<{url: string, signal: AbortSignal, priority: string | undefined, answer: (status: number) => void, lose: () => void}>} */
let asked = [];

const flush = async () => {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
};

/**
 * @param {PosterQueue} queue
 * @param {number} id
 * @param {boolean} held
 */
function add(queue, id, held) {
    return addUrl(queue, `/media/${id}/artwork?type=poster&v=1`, held);
}

/**
 * @param {PosterQueue} queue
 * @param {string} url
 * @param {boolean} held
 */
function addUrl(queue, url, held) {
    const image = document.createElement("img");
    image.decode = () => Promise.resolve();
    const shown = vi.fn();
    queue.add(image, url, held, shown);
    return {image, shown, url};
}

/** A queue with a memory of its own, so no test sees the posters another one showed. */
const newQueue = (limit = REMEMBERED_BYTES) => new PosterQueue(new PosterMemory(limit));

/**
 * Asks for a card's poster and answers it.
 *
 * @param {PosterQueue} queue
 * @param {{image: HTMLImageElement}} card
 */
async function load(queue, card) {
    const before = asked.length;
    queue.want(card.image);
    queue.run();
    vi.advanceTimersByTime(100);
    asked[before].answer(200);
    await flush();
}

beforeEach(() => {
    asked = [];
    vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "performance"]});
    vi.stubGlobal("fetch", (/** @type {string} */ url, /** @type {RequestInit} */ init) => new Promise((resolve, reject) => {
        const signal = /** @type {AbortSignal} */ (init.signal);
        signal.addEventListener("abort", () => reject(new DOMException("gone", "AbortError")));
        asked.push({url, signal, priority: init.priority, answer: (status) => resolve({status, ok: status === 200, blob: () => Promise.resolve(new Blob(["x"]))}), lose: () => reject(new TypeError("Failed to fetch"))});
    }));
    let made = 0;
    URL.createObjectURL = vi.fn(() => "blob:" + ++made);
    URL.revokeObjectURL = vi.fn();
    HTMLImageElement.prototype.decode = () => Promise.resolve();
});

afterEach(() => {
    forgetShownPosters();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe("PosterQueue", () => {
    it("asks for nothing that is not on screen, and for nothing before the cards rest", () => {
        const queue = newQueue();
        add(queue, 1, true);
        const seen = add(queue, 2, true);
        queue.want(seen.image);
        queue.run();
        expect(asked).toHaveLength(0);
        vi.advanceTimersByTime(100);
        expect(asked.map((request) => request.url)).toEqual(["/media/2/artwork?type=poster&v=1"]);
    });

    it("asks for one poster the server has to fetch at a time, and a few it holds", async () => {
        const queue = newQueue();
        for (let id = 1; id <= 10; id++) {
            queue.want(add(queue, id, false).image);
            queue.want(add(queue, 100 + id, true).image);
        }
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked.filter((request) => /\/media\/\d{3}\//.test(request.url))).toHaveLength(HELD_AT_ONCE);
        expect(asked.filter((request) => /\/media\/\d{1,2}\//.test(request.url))).toHaveLength(FETCHED_AT_ONCE);
        // Two workers then always leave one for the pages.
        expect(FETCHED_AT_ONCE).toBe(1);

        asked[0].answer(200);
        await flush();
        expect(asked).toHaveLength(HELD_AT_ONCE + FETCHED_AT_ONCE + 1);
    });

    it("shows a poster once it is decoded", async () => {
        const queue = newQueue();
        const card = add(queue, 1, true);
        queue.want(card.image);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(card.shown).not.toHaveBeenCalled();
        asked[0].answer(200);
        await flush();
        expect(card.shown).toHaveBeenCalledTimes(1);
        expect(card.image.getAttribute("src")).toMatch(/^blob:/);
    });

    it("leaves the card its initials when the answer is not a picture it can decode", async () => {
        const queue = newQueue();
        const card = add(queue, 1, true);
        card.image.decode = () => Promise.reject(new DOMException("broken", "EncodingError"));
        queue.want(card.image);
        queue.run();
        vi.advanceTimersByTime(100);
        asked[0].answer(200);
        await flush();
        expect(card.shown).not.toHaveBeenCalled();
    });

    it("asks again after a server too busy to fetch, and not after one with no poster", async () => {
        const queue = newQueue();
        const busy = add(queue, 1, false);
        queue.want(busy.image);
        queue.run();
        vi.advanceTimersByTime(100);
        asked[0].answer(503);
        await flush();
        vi.advanceTimersByTime(1000);
        expect(asked).toHaveLength(1);
        vi.advanceTimersByTime(1000);
        expect(asked).toHaveLength(2);
        asked[1].answer(404);
        await flush();
        vi.advanceTimersByTime(60000);
        expect(asked).toHaveLength(2);
        expect(busy.shown).not.toHaveBeenCalled();
    });

    it("asks again when the server gave no answer, and for no other poster until the wait is over", async () => {
        const queue = newQueue();
        const first = add(queue, 1, false);
        const second = add(queue, 2, false);
        queue.want(first.image);
        queue.want(second.image);
        queue.run();
        vi.advanceTimersByTime(100);

        asked[0].lose();
        await flush();
        vi.advanceTimersByTime(1000);
        expect(asked).toHaveLength(1);
        vi.advanceTimersByTime(14000);
        expect(asked).toHaveLength(2);
        // A proxy in front of the server says the same in its own way.
        asked[1].answer(504);
        await flush();
        vi.advanceTimersByTime(15000);
        asked[2].answer(200);
        await flush();
        expect(first.shown).toHaveBeenCalledTimes(1);
        asked[3].answer(200);
        await flush();
        expect(second.shown).toHaveBeenCalledTimes(1);
    });

    it("waits longer after each refusal in a row, up to twelve seconds", async () => {
        vi.spyOn(Math, "random").mockReturnValue(0.5);
        const queue = newQueue();
        const busy = add(queue, 1, false);
        queue.want(busy.image);
        queue.run();
        vi.advanceTimersByTime(100);
        /** @type {number[]} */
        const gaps = [];
        let last = performance.now();
        for (let refusal = 0; refusal < 6; refusal++) {
            asked[asked.length - 1].answer(503);
            await flush();
            const before = asked.length;
            while (asked.length === before) {
                vi.advanceTimersByTime(100);
            }
            gaps.push(Math.round((performance.now() - last) / 100) * 100);
            last = performance.now();
        }

        expect(gaps).toEqual([1500, 3000, 6000, 12000, 12000, 12000]);
    });

    it("cancels the request of a card that left, and keeps the picture it showed", async () => {
        const queue = newQueue();
        const first = add(queue, 1, true);
        const second = add(queue, 2, true);
        queue.want(first.image);
        queue.want(second.image);
        queue.run();
        vi.advanceTimersByTime(100);
        asked[0].answer(200);
        await flush();
        queue.forget(first.image);
        expect(URL.revokeObjectURL).not.toHaveBeenCalled();
        expect(first.image.hasAttribute("src")).toBe(false);
        queue.forget(second.image);
        expect(asked[1].signal.aborted).toBe(true);
        await flush();
        expect(second.shown).not.toHaveBeenCalled();
    });

    it("asks for nothing once it is stopped", () => {
        const queue = newQueue();
        queue.want(add(queue, 1, true).image);
        queue.run();
        queue.stop();
        queue.want(add(queue, 2, true).image);
        vi.advanceTimersByTime(1000);
        queue.run();
        expect(asked).toHaveLength(0);
    });
});

describe("The posters a page has shown", () => {
    /** An image a card shows a remembered poster in. */
    const card = () => document.createElement("img");

    it("shows a poster shown, retired, and shown again at once, with one request", async () => {
        const queue = newQueue();
        const first = add(queue, 1, true);
        await load(queue, first);
        const address = first.image.getAttribute("src");
        queue.forget(first.image);

        const again = card();
        expect(queue.showRemembered(again, first.url)).toBe(true);
        expect(again.getAttribute("src")).toBe(address);
        vi.advanceTimersByTime(60000);
        expect(asked).toHaveLength(1);
        expect(URL.revokeObjectURL).not.toHaveBeenCalled();
    });

    it("shows a poster the server had to fetch at once the second time, with no request", async () => {
        const queue = newQueue();
        const row = {};
        const first = {image: document.createElement("img"), url: "/media/1/artwork?type=poster"};
        first.image.decode = () => Promise.resolve();
        queue.add(first.image, first.url, false, vi.fn(), row);
        await load(queue, first);
        queue.forget(first.image);

        expect(queue.showRemembered(card(), first.url, row)).toBe(true);
        vi.advanceTimersByTime(60000);
        expect(asked).toHaveLength(1);
    });

    it("gives up the least recently shown poster past its bound, and its address only once no card shows it", async () => {
        // Each answer is one byte, so a bound of two bytes holds two posters.
        const queue = newQueue(2);
        const a = add(queue, 1, true);
        const b = add(queue, 2, true);
        await load(queue, a);
        await load(queue, b);
        const addressOf = {a: a.image.getAttribute("src"), b: b.image.getAttribute("src")};
        queue.forget(a.image);
        queue.forget(b.image);
        // Showing a again makes b the least recently shown.
        const shownA = card();
        expect(queue.showRemembered(shownA, a.url)).toBe(true);

        await load(queue, add(queue, 3, true));
        expect(queue.showRemembered(card(), b.url)).toBe(false);
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
        expect(URL.revokeObjectURL).toHaveBeenLastCalledWith(addressOf.b);

        // a goes next, but its card still shows it, so its address stays until the card lets it go.
        await load(queue, add(queue, 4, true));
        expect(queue.showRemembered(card(), a.url)).toBe(false);
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
        expect(shownA.getAttribute("src")).toBe(addressOf.a);
        queue.forget(shownA);
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(2);
        expect(URL.revokeObjectURL).toHaveBeenLastCalledWith(addressOf.a);
    });

    it("leaves its posters to the next grid of the page when its own grid stops", async () => {
        const memory = new PosterMemory();
        const stopped = new PosterQueue(memory);
        const first = add(stopped, 1, true);
        await load(stopped, first);
        stopped.stop();
        expect(URL.revokeObjectURL).not.toHaveBeenCalled();

        const next = new PosterQueue(memory);
        const image = card();
        expect(next.showRemembered(image, first.url)).toBe(true);
        expect(image.getAttribute("src")).toMatch(/^blob:/);
        vi.advanceTimersByTime(60000);
        expect(asked).toHaveLength(1);
    });

    it("never shows the old picture of a poster that changed, because its address names a new version", async () => {
        const queue = newQueue();
        const old = addUrl(queue, "/media/1/artwork?type=poster&v=100", true);
        await load(queue, old);
        queue.forget(old.image);

        const changed = "/media/1/artwork?type=poster&v=200";
        expect(queue.showRemembered(card(), changed)).toBe(false);
        await load(queue, addUrl(queue, changed, true));
        expect(asked.map((request) => request.url)).toEqual([old.url, changed]);
    });

    it("asks again for a poster whose address names no version when rows read anew show it", async () => {
        // An address without a version is of a poster whose source is asked at the next look,
        // and rows the server sent again are a new look.
        const queue = newQueue();
        const rows = {first: {}, again: {}};
        const due = "/media/1/artwork?type=poster";
        const image = document.createElement("img");
        image.decode = () => Promise.resolve();
        queue.add(image, due, true, vi.fn(), rows.first);
        await load(queue, {image});
        const old = image.getAttribute("src");
        queue.forget(image);

        // The same rows, as when the card scrolls away and comes back, ask nothing.
        const back = card();
        expect(queue.showRemembered(back, due, rows.first)).toBe(true);
        queue.forget(back);

        expect(queue.showRemembered(card(), due, rows.again)).toBe(false);
        const next = document.createElement("img");
        next.decode = () => Promise.resolve();
        queue.add(next, due, true, vi.fn(), rows.again);
        await load(queue, {image: next});
        expect(asked.map((request) => request.url)).toEqual([due, due]);
        expect(next.getAttribute("src")).not.toBe(old);
        expect(URL.revokeObjectURL).toHaveBeenCalledWith(old);

        // The picture the new look brought is the one the page remembers from then on.
        const later = card();
        expect(queue.showRemembered(later, due, rows.again)).toBe(true);
        expect(later.getAttribute("src")).toBe(next.getAttribute("src"));
        expect(queue.showRemembered(card(), due, rows.first)).toBe(false);
    });

    it("remembers no answer it could not decode", async () => {
        const queue = newQueue();
        const broken = add(queue, 1, true);
        broken.image.decode = () => Promise.reject(new DOMException("broken", "EncodingError"));
        await load(queue, broken);
        queue.forget(broken.image);

        expect(queue.showRemembered(card(), broken.url)).toBe(false);
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
    });

    it("shows one picture for two cards of one title that asked at once", async () => {
        const queue = newQueue();
        const one = add(queue, 1, true);
        const two = add(queue, 1, true);
        queue.want(one.image);
        queue.want(two.image);
        queue.run();
        vi.advanceTimersByTime(100);
        asked[0].answer(200);
        asked[1].answer(200);
        await flush();

        expect(two.image.getAttribute("src")).toBe(one.image.getAttribute("src"));
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
        expect(two.shown).toHaveBeenCalledTimes(1);
    });

    it("gives every poster up when the page unloads, and none when the browser keeps the page for Back", async () => {
        const queue = new PosterQueue();
        const first = add(queue, 1, true);
        await load(queue, first);
        queue.forget(first.image);

        dispatchEvent(Object.assign(new Event("pagehide"), {persisted: true}));
        expect(queue.showRemembered(card(), first.url)).toBe(true);
        dispatchEvent(Object.assign(new Event("pagehide"), {persisted: false}));
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
        expect(queue.showRemembered(card(), first.url)).toBe(false);
    });

    it("is room for about a thousand posters of 63 KB, the median the artwork cache holds", () => {
        expect(Math.round(REMEMBERED_BYTES / (63 * 1024))).toBeGreaterThanOrEqual(1000);
    });
});

describe("The next screen's posters", () => {
    const ahead = (/** @type {number} */ id) => `/media/${id}/artwork?type=poster&v=1`;

    it("are asked for at a low priority only once every card on screen has its poster", async () => {
        const queue = newQueue();
        const card = add(queue, 1, true);
        queue.want(card.image);
        queue.lookAhead([ahead(2), ahead(3)]);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked.map((request) => request.url)).toEqual(["/media/1/artwork?type=poster&v=1"]);

        asked[0].answer(200);
        await flush();
        vi.advanceTimersByTime(100);
        expect(asked.slice(1).map((request) => [request.url, request.priority])).toEqual([[ahead(2), "low"], [ahead(3), "low"]]);
    });

    it("ask for a few at a time, which leaves room for the cards that come on screen", async () => {
        const queue = newQueue();
        queue.lookAhead([2, 3, 4, 5, 6, 7].map(ahead));
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked).toHaveLength(AHEAD_AT_ONCE);
        expect(AHEAD_AT_ONCE).toBeLessThan(HELD_AT_ONCE);
    });

    it("show on a card at once with no request when it comes on screen", async () => {
        const queue = newQueue();
        queue.lookAhead([ahead(2)]);
        queue.run();
        vi.advanceTimersByTime(100);
        asked[0].answer(200);
        await flush();

        const card = add(queue, 2, true);
        queue.want(card.image);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked).toHaveLength(1);
        expect(card.shown).toHaveBeenCalledTimes(1);
        expect(card.image.getAttribute("src")).toMatch(/^blob:/);
    });

    it("are dropped by a new list, so a fling asks only for where it stops", () => {
        const queue = newQueue();
        queue.lookAhead([ahead(2), ahead(3)]);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked).toHaveLength(2);

        queue.lookAhead([ahead(9)]);
        queue.run();
        expect(asked.every((request) => request.signal.aborted)).toBe(true);
        queue.lookAhead([ahead(10)]);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked.slice(2).map((request) => request.url)).toEqual([ahead(10)]);
    });

    it("never include a poster whose address names no version, which the server may fetch from its source", () => {
        const queue = newQueue();
        queue.lookAhead(["/media/2/artwork?type=poster"]);
        queue.run();
        vi.advanceTimersByTime(100);
        expect(asked).toHaveLength(0);
    });

    it("end with the grid", () => {
        const queue = newQueue();
        queue.lookAhead([ahead(2)]);
        queue.run();
        vi.advanceTimersByTime(100);
        queue.stop();
        expect(asked[0].signal.aborted).toBe(true);
    });
});
