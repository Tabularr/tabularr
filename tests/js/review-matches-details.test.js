/**
 * Tests for review-matches-details.js, Metadata Matches' Details switch and each title's Details
 * button.
 *
 * Mirrors: web/assets/js/app/review-matches-details.js
 */

import {beforeEach, describe, expect, it} from "vitest";

const {detailsOpen, pageDetails, rememberedDetails, setPageDetails} = await import("app/review-matches-details");
const {registeredActionNames, installActionDelegation} = await import("app/actions");

installActionDelegation();

/** @returns {{scope: HTMLElement, rows: HTMLElement[], buttons: HTMLElement[], toggle: HTMLInputElement}} */
function page() {
    document.body.innerHTML = `
        <div id="review-matches" data-details-scope>
            <label class="switch"><input type="checkbox" role="switch" data-action-change="review-matches.details"></label>
            <article data-match-target><button data-action="review-matches.title-details" aria-pressed="false">Details</button></article>
            <article data-match-target><button data-action="review-matches.title-details" aria-pressed="false">Details</button></article>
        </div>`;
    const scope = /** @type {HTMLElement} */ (document.getElementById("review-matches"));
    return {
        scope,
        rows: Array.from(scope.querySelectorAll("article")).map((row) => /** @type {HTMLElement} */ (row)),
        buttons: Array.from(scope.querySelectorAll("button")).map((button) => /** @type {HTMLElement} */ (button)),
        toggle: /** @type {HTMLInputElement} */ (scope.querySelector("input")),
    };
}

describe("Metadata Matches details", () => {
    beforeEach(() => localStorage.clear());

    it("registers the switch, the button and their mounts", () => {
        expect(registeredActionNames()).toEqual(expect.arrayContaining([
            "review-matches.details",
            "review-matches.details-mount",
            "review-matches.title-details",
            "review-matches.title-details-mount",
        ]));
    });

    it("opens one title from its button and leaves the others closed", () => {
        const {rows, buttons} = page();

        buttons[0].click();

        expect(rows[0].classList.contains("is-details")).toBe(true);
        expect(buttons[0].getAttribute("aria-pressed")).toBe("true");
        expect(rows[1].classList.contains("is-details")).toBe(false);
        buttons[0].click();
        expect(detailsOpen(rows[0])).toBe(false);
    });

    it("opens every title from the switch, remembers it, and a title can still close its own", () => {
        const {rows, buttons, toggle} = page();

        toggle.checked = true;
        toggle.dispatchEvent(new Event("change", {bubbles: true}));

        expect(rows.every((row) => row.classList.contains("is-details"))).toBe(true);
        expect(rememberedDetails()).toBe(true);
        buttons[1].click();
        expect(rows[1].classList.contains("is-details")).toBe(false);
        expect(buttons[1].getAttribute("aria-pressed")).toBe("false");
    });

    it("ends each title's own choice when the switch is used again", () => {
        const {scope, rows, buttons} = page();
        buttons[0].click();

        setPageDetails(scope, false);

        expect(rows[0].classList.contains("is-details")).toBe(false);
        expect(rows[0].dataset.details).toBeUndefined();
    });

    it("keeps Details open across a swap in a browser that refuses storage", () => {
        const storage = Object.getOwnPropertyDescriptor(window, "localStorage");
        Object.defineProperty(window, "localStorage", {
            configurable: true,
            get() {
                throw new DOMException("Storage is disabled.", "SecurityError");
            },
        });
        try {
            const {scope, rows, toggle} = page();
            toggle.checked = true;
            toggle.dispatchEvent(new Event("change", {bubbles: true}));
            expect(rows[0].classList.contains("is-details")).toBe(true);
            expect(rememberedDetails()).toBe(false);

            scope.innerHTML = `
                <input type="checkbox" data-on-mount="review-matches.details-mount">
                <article data-match-target><button data-action="review-matches.title-details" data-on-mount="review-matches.title-details-mount" aria-pressed="false">Details</button></article>`;
            document.dispatchEvent(new CustomEvent("htmx:afterSettle"));

            expect(/** @type {HTMLInputElement} */ (scope.querySelector("input")).checked).toBe(true);
            expect(scope.querySelector("article")?.classList.contains("is-details")).toBe(true);
        } finally {
            if (storage) {
                Object.defineProperty(window, "localStorage", storage);
            }
        }
    });

    it("draws a page whose box holds no choice yet with the one this browser remembered", () => {
        localStorage.setItem("review_matches_details", "1");
        expect(pageDetails(null)).toBe(true);
        const box = document.createElement("div");
        box.dataset.details = "off";
        expect(pageDetails(box)).toBe(false);
    });

    it("draws a swapped-in page with the choice this browser remembered", () => {
        localStorage.setItem("review_matches_details", "1");
        document.body.innerHTML = `
            <div id="review-matches" data-details-scope>
                <input type="checkbox" data-on-mount="review-matches.details-mount">
                <article data-match-target><button data-action="review-matches.title-details" data-on-mount="review-matches.title-details-mount" aria-pressed="false">Details</button></article>
            </div>`;

        document.dispatchEvent(new CustomEvent("htmx:afterSettle"));

        const toggle = /** @type {HTMLInputElement} */ (document.querySelector("input"));
        expect(toggle.checked).toBe(true);
        expect(document.querySelector("article")?.classList.contains("is-details")).toBe(true);
        expect(document.querySelector("button")?.getAttribute("aria-pressed")).toBe("true");
    });

    describe("a candidate's own toggle", () => {
        /** @returns {{scope: HTMLElement, row: HTMLElement, candidates: HTMLElement[], toggles: HTMLButtonElement[], title: HTMLElement}} */
        function candidates() {
            document.body.innerHTML = `
                <div id="review-matches" data-details-scope>
                    <article data-match-target>
                        <button data-action="review-matches.title-details" aria-pressed="false">Details</button>
                        <ol>
                            <li class="pm-candidate"><button aria-expanded="false" data-action="review-matches.candidate-details" data-on-mount="review-matches.candidate-details-mount"></button></li>
                            <li class="pm-candidate"><button aria-expanded="false" data-action="review-matches.candidate-details" data-on-mount="review-matches.candidate-details-mount"></button></li>
                        </ol>
                    </article>
                </div>`;
            const scope = /** @type {HTMLElement} */ (document.getElementById("review-matches"));
            return {
                scope,
                row: /** @type {HTMLElement} */ (scope.querySelector("article")),
                candidates: Array.from(scope.querySelectorAll("li")).map((li) => /** @type {HTMLElement} */ (li)),
                toggles: Array.from(scope.querySelectorAll("li button")).map((button) => /** @type {HTMLButtonElement} */ (button)),
                title: /** @type {HTMLElement} */ (scope.querySelector("[data-action='review-matches.title-details']")),
            };
        }

        it("registers the toggle and its mount", () => {
            expect(registeredActionNames()).toEqual(expect.arrayContaining(["review-matches.candidate-details", "review-matches.candidate-details-mount"]));
        });

        it("opens its own candidate alone and says so", () => {
            const {candidates: items, toggles} = candidates();

            toggles[0].click();

            expect(items[0].classList.contains("is-details")).toBe(true);
            expect(toggles[0].getAttribute("aria-expanded")).toBe("true");
            expect(items[1].classList.contains("is-details")).toBe(false);
            expect(toggles[1].getAttribute("aria-expanded")).toBe("false");
            toggles[0].click();
            expect(items[0].classList.contains("is-details")).toBe(false);
        });

        it("follows the title's button and the page's switch, which end its own choice", () => {
            const {scope, candidates: items, toggles, title} = candidates();
            toggles[1].click();

            title.click();
            expect(items.every((item) => item.classList.contains("is-details"))).toBe(true);
            expect(toggles.every((toggle) => toggle.getAttribute("aria-expanded") === "true")).toBe(true);

            toggles[0].click();
            expect(items[0].classList.contains("is-details")).toBe(false);
            setPageDetails(scope, false);
            expect(items.some((item) => item.classList.contains("is-details"))).toBe(false);
            expect(items[0].dataset.details).toBeUndefined();
        });

        it("draws a candidate Search Match brings in with the details its title shows", () => {
            const {row, title} = candidates();
            title.click();
            const list = /** @type {HTMLElement} */ (row.querySelector("ol"));

            list.innerHTML = `<li class="pm-candidate"><button aria-expanded="false" data-action="review-matches.candidate-details" data-on-mount="review-matches.candidate-details-mount"></button></li>`;
            document.dispatchEvent(new CustomEvent("htmx:afterSettle"));

            expect(list.querySelector("li")?.classList.contains("is-details")).toBe(true);
            expect(list.querySelector("button")?.getAttribute("aria-expanded")).toBe("true");
        });
    });

    describe("Rematch on a Matched view", () => {
        it("opens and closes what is behind it and moves the focus to its search field", () => {
            document.body.innerHTML = `
                <div id="review-matches" data-details-scope>
                    <article data-match-target class="pm-row">
                        <button data-action="review-matches.rematch" aria-expanded="false" aria-controls="panel-1">Rematch</button>
                        <div id="panel-1" hidden><input type="search"></div>
                    </article>
                </div>`;
            const button = /** @type {HTMLElement} */ (document.querySelector("[data-action='review-matches.rematch']"));
            const panel = /** @type {HTMLElement} */ (document.getElementById("panel-1"));

            button.click();
            expect(panel.hidden).toBe(false);
            expect(button.getAttribute("aria-expanded")).toBe("true");
            expect(button.classList.contains("btn--active")).toBe(true);
            expect(document.activeElement).toBe(panel.querySelector("input"));
            expect(panel.closest("article")?.classList.contains("is-rematch")).toBe(true);

            button.click();
            expect(panel.hidden).toBe(true);
            expect(button.getAttribute("aria-expanded")).toBe("false");
            expect(button.classList.contains("btn--active")).toBe(false);
            expect(panel.closest("article")?.classList.contains("is-rematch")).toBe(false);
        });

        it("is registered with the other buttons of a title", () => {
            expect(registeredActionNames()).toEqual(expect.arrayContaining(["review-matches.rematch"]));
        });
    });
});
