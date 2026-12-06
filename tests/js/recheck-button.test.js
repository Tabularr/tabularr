/**
 * A Check Again, Refresh, or Try Again button that answers in place shows its work for at least a
 * second, with the shipped htmx and through the action dispatcher.
 *
 * Mirrors: web/assets/js/app/recheck-button.js, src/Web/Presenters/PathStatusPresenter.php
 *
 * The Libraries page's warning that library paths cannot be opened answers Check Again in a few
 * milliseconds and draws the same warning again, so without a busy button that lasts long enough
 * to see, the button seemed to do nothing.
 */

import {afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installRealHtmx, unanswered} from "./support/real-htmx.js";
import {beginRecheck, installRecheckButtons, RECHECK_MIN_MS} from "app/recheck-button";
import {installActionDelegation, registerActions} from "app/actions";

const WARNING = `<div class="library-reachability"><p>60 library paths cannot be opened right now.</p>
    <button type="button" class="btn btn--sm" data-recheck="library-reachability" hx-post="/settings/libraries/reachability"
            hx-target="closest .library-reachability" hx-swap="innerHTML" hx-disabled-elt="this"><i class="fa-solid fa-rotate"></i> Check Again</button></div>`;

/** @returns {HTMLButtonElement} the page's one Check Again button */
const button = () => /** @type {HTMLButtonElement} */ (document.querySelector("[data-recheck]"));

/** @param {HTMLButtonElement} element */
const busy = (element) => element.disabled && element.getAttribute("aria-busy") === "true";

describe("a button that checks again in place", () => {
    beforeAll(() => {
        installRealHtmx();
        installRecheckButtons(document);
        installActionDelegation();
        registerActions({"recheck-test.check": () => new Promise((resolve) => setTimeout(resolve, 50))});
    });

    beforeEach(() => vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "Date"]}));

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = "";
    });

    afterAll(() => {
        delete window.htmx;
    });

    it("stays pressed and disabled for a second when the answer redraws it at once", async () => {
        document.body.innerHTML = WARNING;
        window.htmx.process(document.body);

        button().click();
        await vi.advanceTimersByTimeAsync(5);
        expect(busy(button()), "busy as soon as it is pressed").toBe(true);

        unanswered("POST")[0].answer(WARNING.replace(/^<div class="library-reachability">|<\/div>$/g, ""));
        await vi.advanceTimersByTimeAsync(5);
        expect(document.querySelectorAll("[data-recheck]")).toHaveLength(1);
        expect(busy(button()), "the button the answer drew is still busy").toBe(true);

        await vi.advanceTimersByTimeAsync(RECHECK_MIN_MS / 2);
        expect(busy(button()), "busy half a second after an answer that took 10 ms").toBe(true);

        await vi.advanceTimersByTimeAsync(RECHECK_MIN_MS);
        expect(busy(button()), "free again once the second is up").toBe(false);
    });

    it("stays busy until a slow answer arrives, then frees at once", async () => {
        document.body.innerHTML = `<div id="list"></div><button type="button" class="btn" data-recheck="list" hx-get="/list" hx-target="#list"><i class="fa-solid fa-rotate"></i> Refresh</button>`;
        window.htmx.process(document.body);

        button().click();
        await vi.advanceTimersByTimeAsync(RECHECK_MIN_MS * 2);
        expect(busy(button()), "busy while the answer is two seconds late").toBe(true);

        unanswered("GET")[0].answer("<p>rows</p>");
        await vi.advanceTimersByTimeAsync(5);
        expect(busy(button())).toBe(false);
    });

    it("gives a data-action button the same second", async () => {
        document.body.innerHTML = `<button type="button" class="btn" data-recheck="script-tasks" data-action="recheck-test.check"><i class="fa-solid fa-rotate"></i> Check Again</button>`;

        button().click();
        expect(busy(button())).toBe(true);
        await vi.advanceTimersByTimeAsync(100);
        expect(busy(button()), "busy after an answer that took 50 ms").toBe(true);
        await vi.advanceTimersByTimeAsync(RECHECK_MIN_MS);
        expect(busy(button())).toBe(false);
    });

    it("puts a button that was disabled before back as it was", async () => {
        document.body.innerHTML = `<button type="button" class="btn" data-recheck="x" disabled><i class="fa-solid fa-rotate"></i> Try Again</button>`;
        const done = beginRecheck(button())();
        await vi.advanceTimersByTimeAsync(RECHECK_MIN_MS);
        await done;
        expect(button().disabled).toBe(true);
        expect(button().hasAttribute("aria-busy")).toBe(false);
    });
});
