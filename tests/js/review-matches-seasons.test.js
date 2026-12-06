/**
 * Tests for review-matches-seasons.js, the comparison picker of Metadata Matches' Episode Matching area and
 * the season tables it marks.
 *
 * Mirrors: web/assets/js/app/review-matches-seasons.js
 */

import {beforeEach, describe, expect, it} from "vitest";

const {BLANK_PAIR, choosePair, closeOrderMenu, currentPair, forgetPair, marksText, markSeasons, seasonDiffers, showDone} = await import("app/review-matches-seasons");
const {registeredActionNames, installActionDelegation} = await import("app/actions");

installActionDelegation();

/** The pair the tests compare most: TheTVDB Aired against the TMDB order that fits best. */
const TVDB_BEST = Object.freeze({base: "tvdb", target: "best"});

/**
 * A series' table: On Disk, TMDB Aired that fits best, and TheTVDB Aired, with specials.
 *
 * @param {Record<string, Record<number, number>>} rows
 * @returns {string}
 */
function table(rows) {
    const seasons = [...new Set(Object.values(rows).flatMap((counts) => Object.keys(counts).map(Number)))].sort((a, b) => a - b);
    const body = Object.entries(rows).map(([keys, counts]) => {
        const name = {disk: "On Disk", "tmdb best": "TMDB Aired", "tmdb best used": "TMDB Aired", "tmdb used": "TMDB Aired", best: "TMDB Seasons", used: "TMDB DVD", tvdb: "TVDB Aired"}[keys] || keys;
        const cells = seasons.map((season) => `<td data-season="${season}" data-count="${counts[season] ?? 0}"></td>`).join("");
        return `<tr data-season-row="${keys}" data-season-name="${name}"><th><small data-season-tag></small></th>${cells}</tr>`;
    }).join("");
    return `<div data-season-block><p><span data-season-marks></span></p><table><tbody>${body}</tbody></table></div>`;
}

/** @returns {HTMLElement[]} */
function page() {
    document.body.innerHTML = `
        <div data-season-picker>
            <select data-season-pick="base" data-action-change="review-matches.season-pick"><option value="" selected></option><option value="disk"></option><option value="tvdb"></option><option value="tmdb"></option><option value="best"></option></select>
            <span data-season-note hidden></span>
            <button data-action="review-matches.season-swap" data-season-swap disabled></button>
            <select data-season-pick="target" data-action-change="review-matches.season-pick"><option value="" selected></option><option value="disk"></option><option value="tvdb"></option><option value="tmdb"></option><option value="best"></option></select>
            <span data-season-note hidden></span>
        </div>
        ${table({disk: {37: 33, 38: 32}, "tmdb best": {0: 46, 36: 31, 37: 33, 38: 33}, tvdb: {0: 46, 36: 31, 37: 31, 38: 35}})}
        ${table({disk: {0: 2, 1: 58}, "tmdb best": {1: 58}, tvdb: {0: 2, 1: 58}})}`;
    return Array.from(document.querySelectorAll("[data-season-block]")).map((block) => /** @type {HTMLElement} */ (block));
}

/** @param {HTMLElement} block */
const marked = (block) => Array.from(block.querySelectorAll("td.is-mark")).map((cell) => `${cell.closest("tr")?.dataset.seasonRow}:${cell.getAttribute("data-season")}`);
/** @param {HTMLElement} block */
const badges = (block) => Array.from(block.querySelectorAll("[data-season-marks] .badge")).map((badge) => [badge.textContent, badge.classList.contains("badge--info")]);

describe("Metadata Matches comparison picker", () => {
    beforeEach(() => {
        localStorage.clear();
        forgetPair();
    });

    it("registers the picker, the swap, and the tables' mounts", () => {
        expect(registeredActionNames()).toEqual(expect.arrayContaining([
            "review-matches.season-picker-mount",
            "review-matches.season-pick",
            "review-matches.season-swap",
            "review-matches.seasons-mount",
            "review-matches.done-toast",
        ]));
    });

    it("starts blank on both sides, so the tables compare nothing", () => {
        expect(currentPair()).toEqual(BLANK_PAIR);
        expect(BLANK_PAIR).toEqual({base: "", target: ""});
        const [hours] = page();
        markSeasons(hours, TVDB_BEST);
        markSeasons(hours, BLANK_PAIR);
        expect(marked(hours)).toEqual([], "No cell is blue.");
        expect(badges(hours)).toEqual([], "No count is written.");
        expect(Array.from(hours.querySelectorAll("[data-season-tag]")).map((tag) => tag.textContent)).toEqual(["", "", ""], "No row is tagged.");
    });

    it("shows the notes and lets the swap act only once both sides are chosen, and remembers only such a pair", () => {
        const [hours] = page();
        const base = /** @type {HTMLSelectElement} */ (document.querySelector("[data-season-pick='base']"));
        const target = /** @type {HTMLSelectElement} */ (document.querySelector("[data-season-pick='target']"));
        const swap = /** @type {HTMLButtonElement} */ (document.querySelector("[data-season-swap]"));
        const notes = () => Array.from(document.querySelectorAll("[data-season-note]")).map((note) => /** @type {HTMLElement} */ (note).hidden);

        base.value = "tvdb";
        base.dispatchEvent(new Event("change", {bubbles: true}));
        expect(currentPair()).toEqual({base: "tvdb", target: ""});
        expect(notes()).toEqual([true, true]);
        expect(swap.disabled).toBe(true);
        expect(marked(hours)).toEqual([]);
        expect(localStorage.getItem("review_matches_compare_pair")).toBeNull();

        target.value = "best";
        target.dispatchEvent(new Event("change", {bubbles: true}));
        expect(currentPair()).toEqual(TVDB_BEST);
        expect(notes()).toEqual([false, false]);
        expect(swap.disabled).toBe(false);
        expect(marked(hours)).toEqual(["tmdb best:37", "tmdb best:38"]);
        expect(localStorage.getItem("review_matches_compare_pair")).toBe("tvdb:best");

        target.value = "";
        target.dispatchEvent(new Event("change", {bubbles: true}));
        expect(notes()).toEqual([true, true]);
        expect(marked(hours)).toEqual([]);
        expect(localStorage.getItem("review_matches_compare_pair"), "Choose an Order forgets the pair.").toBeNull();
    });

    it("forgets once a pair stored before the picker started blank", () => {
        localStorage.setItem("review_matches_compare", "tvdb:best");
        expect(currentPair()).toEqual(BLANK_PAIR);
        expect(localStorage.getItem("review_matches_compare")).toBeNull();
    });

    it("marks the seasons of the Compared row that differ from the Baseline, and counts them in blue", () => {
        const [hours, hunter] = page();
        markSeasons(hours, TVDB_BEST);
        expect(marked(hours)).toEqual(["tmdb best:37", "tmdb best:38"]);
        expect(badges(hours)).toEqual([["2 of 3 seasons differ", true]]);
        expect(hours.querySelector(".badge--info")?.textContent).toBe("2 of 3 seasons differ");
        const baseline = hours.querySelector("tr[data-season-row='tvdb'] [data-season-tag]");
        const compared = hours.querySelector("tr[data-season-row='tmdb best'] [data-season-tag]");
        expect(baseline?.textContent).toBe("Baseline");
        expect(baseline?.classList.contains("pm-seasons__tag--compared")).toBe(false);
        expect(compared?.textContent).toBe("Compared");
        expect(compared?.classList.contains("pm-seasons__tag--compared")).toBe(true);
        markSeasons(hours, {base: "best", target: "tvdb"});
        expect(compared?.classList.contains("pm-seasons__tag--compared")).toBe(false);
        markSeasons(hours, TVDB_BEST);

        markSeasons(hunter, TVDB_BEST);
        expect(marked(hunter)).toEqual(["tmdb best:0"]);
        expect(badges(hunter)).toEqual([["The specials differ", true]]);
    });

    it("marks against On Disk only the seasons that hold more files than the order lists", () => {
        const [hours] = page();
        markSeasons(hours, {base: "disk", target: "best"});
        expect(marked(hours)).toEqual([], "A file missing is no difference.");
        expect(badges(hours)).toEqual([["Every season has room for its files in TMDB Aired", false]]);

        markSeasons(hours, {base: "tvdb", target: "disk"});
        expect(marked(hours)).toEqual(["disk:37"]);
        expect(badges(hours)).toEqual([["Season 37 holds more files than TVDB Aired lists", true]]);
    });

    it("says when both choices name one row, or the series has no row for a choice", () => {
        const [hours] = page();
        markSeasons(hours, {base: "tmdb", target: "best"});
        expect(marked(hours)).toEqual([]);
        expect(badges(hours)).toEqual([["Both choices are \u{2068}TMDB Aired\u{2069} for this series", false]]);

        hours.querySelector("tr[data-season-row='tvdb']")?.remove();
        markSeasons(hours, TVDB_BEST);
        expect(badges(hours)).toEqual([["Tabularr holds no TVDB Aired order for this series", false]]);
    });

    it("swaps the two, marks every table again, and remembers the pair", () => {
        const [hours] = page();
        choosePair(TVDB_BEST);
        document.querySelector("[data-action='review-matches.season-swap']")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(currentPair()).toEqual({base: "best", target: "tvdb"});
        expect(localStorage.getItem("review_matches_compare_pair")).toBe("best:tvdb");
        expect(marked(hours)).toEqual(["tvdb:37", "tvdb:38"]);
        expect(/** @type {HTMLSelectElement} */ (document.querySelector("[data-season-pick='base']")).value).toBe("best");

        forgetPair();
        expect(currentPair()).toEqual({base: "best", target: "tvdb"}, "A later page starts on the pair this browser remembered.");
    });

    it("keeps the pair for the visit when the browser refuses storage", () => {
        const setItem = Storage.prototype.setItem;
        Storage.prototype.setItem = () => {
            throw new Error("refused");
        };
        try {
            page();
            choosePair({base: "disk", target: "tmdb"});
            expect(currentPair()).toEqual({base: "disk", target: "tmdb"});
        } finally {
            Storage.prototype.setItem = setItem;
        }
    });

    it("ignores a remembered pair that names no choice", () => {
        localStorage.setItem("review_matches_compare_pair", "tvdb:nothing");
        expect(currentPair()).toEqual(BLANK_PAIR);
    });

    /**
     * Different Seasons lists a series by the TMDB order Tabularr uses, which the row answering to
     * `used` holds, while the picker starts on the order that fits best. Where that one agrees with
     * TheTVDB, the table says which order the seasons differ in rather than that none differs.
     */
    it("names the TMDB order Tabularr uses where only that order differs from TVDB", () => {
        document.body.innerHTML = table({disk: {1: 24}, "tmdb used": {1: 48}, best: {1: 24, 2: 24}, tvdb: {1: 24, 2: 24}});
        const block = /** @type {HTMLElement} */ (document.querySelector("[data-season-block]"));
        const sentence = "The seasons differ from TVDB Aired only in TMDB Aired, the TMDB order Tabularr uses for this series";

        markSeasons(block, TVDB_BEST);
        expect(badges(block)).toEqual([[sentence, false]]);
        expect(marked(block)).toEqual([]);

        markSeasons(block, {base: "best", target: "tvdb"});
        expect(badges(block)).toEqual([[sentence, false]], "The swapped pair says the same.");

        document.body.innerHTML = table({disk: {1: 24}, used: {1: 48}, best: {1: 24, 2: 24}, tvdb: {1: 24, 2: 24}});
        markSeasons(/** @type {HTMLElement} */ (document.querySelector("[data-season-block]")), TVDB_BEST);
        expect(badges(/** @type {HTMLElement} */ (document.querySelector("[data-season-block]"))))
            .toEqual([["The seasons differ from TVDB Aired only in TMDB DVD, the TMDB order Tabularr uses for this series", false]]);
    });

    it("keeps No season differs where the order Tabularr uses agrees too, or no row is that order", () => {
        document.body.innerHTML = table({disk: {1: 24}, "tmdb best used": {1: 24, 2: 24}, tvdb: {1: 24, 2: 24}});
        const same = /** @type {HTMLElement} */ (document.querySelector("[data-season-block]"));
        markSeasons(same, TVDB_BEST);
        expect(badges(same)).toEqual([["No season differs", false]]);

        document.body.innerHTML = table({disk: {1: 24}, "tmdb best": {1: 24, 2: 24}, tvdb: {1: 24, 2: 24}});
        const orders = /** @type {HTMLElement} */ (document.querySelector("[data-season-block]"));
        markSeasons(orders, TVDB_BEST);
        expect(badges(orders)).toEqual([["No season differs", false]], "The Episode Orders area has no such row.");
    });

    /** Two TMDB orders compared with each other say nothing of TheTVDB. */
    it("keeps No season differs for a pair without TVDB", () => {
        document.body.innerHTML = table({disk: {1: 24}, "tmdb used": {1: 48}, best: {1: 48}, tvdb: {1: 24, 2: 24}});
        const block = /** @type {HTMLElement} */ (document.querySelector("[data-season-block]"));
        markSeasons(block, {base: "tmdb", target: "best"});
        expect(badges(block)).toEqual([["No season differs", false]]);
    });

    it("tells two orders apart by any count, and On Disk only by more files", () => {
        expect(seasonDiffers(3, 4, "")).toBe(true);
        expect(seasonDiffers(4, 3, "base")).toBe(true);
        expect(seasonDiffers(3, 4, "base")).toBe(false);
        expect(seasonDiffers(3, 4, "target")).toBe(true);
        expect(marksText({baseName: "A", targetName: "B", base: new Map([[1, 1], [2, 2]]), target: new Map([[1, 1], [2, 3]]), disk: ""}))
            .toEqual([{text: "1 of 2 seasons differs", marked: true}]);
    });
});

describe("A season table that scrolls sideways", () => {
    it("is marked while it is scrolled, so the line beside its names shows only then", () => {
        document.body.innerHTML = `<div class="pm-seasons-box"><table class="pm-seasons"></table></div>`;
        const box = document.querySelector(".pm-seasons-box");
        let left = 40;
        Object.defineProperty(box, "scrollLeft", {get: () => left, configurable: true});

        box.dispatchEvent(new Event("scroll"));
        expect(box.classList.contains("is-scrolled")).toBe(true);

        left = 0;
        box.dispatchEvent(new Event("scroll"));
        expect(box.classList.contains("is-scrolled")).toBe(false);
    });
});

describe("The menu of an order's name in an Episode Matching card", () => {
    beforeEach(() => {
        closeOrderMenu();
        document.body.innerHTML = `
            <table><tbody><tr><th><button type="button" aria-haspopup="menu" aria-expanded="false" aria-controls="pm-order-menu-5-1" data-action="review-matches.order-menu">TMDB Seasons</button></th></tr></tbody></table>
            <div class="menu menu--fixed pm-order-menu" id="pm-order-menu-5-1" role="menu" hidden>
                <div class="menu-item" role="menuitem" aria-disabled="true">Use in Tabularr</div>
                <button type="button" class="menu-item" role="menuitem">Compare Episodes</button>
            </div>`;
    });

    /** @returns {{button: HTMLElement, menu: HTMLElement}} */
    const parts = () => ({
        button: /** @type {HTMLElement} */ (document.querySelector("[aria-controls]")),
        menu: /** @type {HTMLElement} */ (document.getElementById("pm-order-menu-5-1")),
    });

    it("is registered as an action", () => {
        expect(registeredActionNames()).toContain("review-matches.order-menu");
    });

    it("opens the menu the name controls under it, and a second click closes it", () => {
        const {button, menu} = parts();
        button.click();
        expect(menu.hidden).toBe(false);
        expect(button.getAttribute("aria-expanded")).toBe("true");
        expect(menu.style.position).toBe("fixed");

        button.click();
        expect(menu.hidden).toBe(true);
        expect(button.getAttribute("aria-expanded")).toBe("false");
    });

    it("closes once a row is chosen, but not on a row that says why it cannot be chosen", () => {
        const {button, menu} = parts();
        button.click();
        /** @type {HTMLElement} */ (menu.querySelector("[aria-disabled]")).click();
        expect(menu.hidden).toBe(false);

        /** @type {HTMLElement} */ (menu.querySelector("button")).click();
        expect(menu.hidden).toBe(true);
    });

    it("closes on a click outside it", () => {
        const {button, menu} = parts();
        button.click();
        document.body.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(menu.hidden).toBe(true);
    });
});

describe("What Use in Tabularr or its Undo did on an Episode Matching card", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div class="pm-way__act"><button type="button" data-row-action="undo-use" data-done-notice="Saved. TMDB fetches this series' episodes again in the background." data-done-tone="success" data-on-mount="review-matches.done-toast">Undo</button></div>
            <div class="pm-done"><span hidden data-done-notice="The order could not be saved." data-done-tone="error"></span></div>`;
    });

    it("is a toast beside the button that stands where the pressed one did, which takes the focus, and shows once", () => {
        const button = /** @type {HTMLElement} */ (document.querySelector("button"));
        // jsdom lays nothing out, so the button is given the size a page gives it.
        button.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 300, bottom: 330, left: 400, right: 500, width: 100, height: 30, x: 400, y: 300, toJSON: () => ({})});
        showDone(button);
        const shown = Array.from(document.querySelectorAll(".toast")).at(-1);
        expect(shown?.textContent).toContain("TMDB fetches this series' episodes again in the background.");
        expect(shown?.classList.contains("toast--success")).toBe(true);
        expect(shown?.classList.contains("toast--anchored")).toBe(true);
        expect(document.activeElement).toBe(button);
        expect(button.hasAttribute("data-done-notice")).toBe(false);
        expect(button.hasAttribute("data-on-mount")).toBe(false);

        const before = document.querySelectorAll(".toast").length;
        showDone(button);
        expect(document.querySelectorAll(".toast").length).toBe(before, "A later mount of the same card shows nothing again.");
    });

    it("sits below an order's name, from its left edge, after a Use or an Undo from the order's menu", () => {
        document.body.insertAdjacentHTML("beforeend", '<button type="button" class="pm-seasons__pick pm-seasons__pick--menu" data-done-notice="Saved." data-done-tone="success">TMDB Aired</button>');
        const name = /** @type {HTMLElement} */ (document.querySelector(".pm-seasons__pick--menu"));
        name.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 300, bottom: 330, left: 200, right: 300, width: 100, height: 30, x: 200, y: 300, toJSON: () => ({})});
        showDone(name);
        const shown = /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".toast")).at(-1));
        expect(shown.classList.contains("toast--anchored")).toBe(true);
        expect(shown.style.left).toBe("200px", "The toast starts where the name starts, so it covers neither the card's note nor the side bar.");
    });

    it("sits below the season table and the notes under it, from the name's left edge, on a card with notes", () => {
        document.body.insertAdjacentHTML("beforeend", `
            <article data-match-target>
                <div class="pm-season-block"><button type="button" class="pm-seasons__pick pm-seasons__pick--menu" data-done-notice="Saved." data-done-tone="success">TMDB Aired</button></div>
                <div class="inline-status" id="newest-note">The newest episode of this series does not fit the episode order Tabularr uses.</div>
                <h3 class="pm-ways-head">Ways Out, in the Order to Try Them</h3>
            </article>`);
        const name = /** @type {HTMLElement} */ (document.querySelector("article .pm-seasons__pick--menu"));
        name.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 300, bottom: 330, left: 200, right: 300, width: 100, height: 30, x: 200, y: 300, toJSON: () => ({})});
        const note = /** @type {HTMLElement} */ (document.getElementById("newest-note"));
        note.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 420, bottom: 440, left: 200, right: 700, width: 500, height: 20, x: 200, y: 420, toJSON: () => ({})});
        showDone(name);
        const shown = /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".toast")).at(-1));
        expect(shown.style.top).toBe("448px", "The toast starts under the note, which it would cover under a lower order's name.");
        expect(shown.style.left).toBe("200px");
        expect(document.activeElement).toBe(name);
    });

    it("takes away the toast of the Use it undoes, whose card was drawn again, so the two never show together", () => {
        const button = /** @type {HTMLElement} */ (document.querySelector("button"));
        button.dataset.doneNotice = "Saved, but the refetch could not be queued. TMDB is now the series' first source.";
        showDone(button);
        const used = /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".toast")).at(-1));
        // The Undo draws the card again, so the button the Use's toast was shown beside leaves the page.
        button.replaceWith(Object.assign(document.createElement("button"), {textContent: "Use in Tabularr"}));
        const again = /** @type {HTMLElement} */ (document.querySelector(".pm-way__act button"));
        again.dataset.doneNotice = "Undone. Tabularr numbers this series as it did before.";
        again.dataset.doneTone = "success";
        showDone(again);
        expect(used.classList.contains("toast--leaving")).toBe(true, "The Use's toast says what the card no longer shows.");
        const undone = /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".toast")).at(-1));
        expect(undone.textContent).toContain("Undone.");
        expect(undone.classList.contains("toast--leaving")).toBe(false);
    });

    it("leaves the toast of another card that was not drawn again", () => {
        document.body.insertAdjacentHTML("beforeend", '<div class="pm-way__act" id="other"><button type="button" data-done-notice="Saved." data-done-tone="success">Undo</button></div>');
        const other = /** @type {HTMLElement} */ (document.querySelector("#other button"));
        showDone(other);
        const kept = /** @type {HTMLElement} */ (Array.from(document.querySelectorAll(".toast")).at(-1));
        showDone(/** @type {HTMLElement} */ (document.querySelector("button")));
        expect(kept.classList.contains("toast--leaving")).toBe(false);
    });

    it("goes to the corner in its tone where the card has no button in that place", () => {
        showDone(/** @type {HTMLElement} */ (document.querySelector("span[hidden]")));
        const shown = Array.from(document.querySelectorAll(".toast")).at(-1);
        expect(shown?.textContent).toContain("The order could not be saved.");
        expect(shown?.classList.contains("toast--error")).toBe(true);
        expect(shown?.classList.contains("toast--anchored")).toBe(false);
    });
});
