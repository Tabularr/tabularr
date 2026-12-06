/**
 * Tests for pinned-focus.js, which keeps the control keyboard focus moves to clear of the rows
 * pinned over a scrolling list.
 *
 * Mirrors: web/assets/js/app/pinned-focus.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const {coveredHeight, keepFocusClear, pinnedRowInFront} = await import("app/pinned-focus");

/** @param {number} top @param {number} bottom @param {number} [left] @param {number} [right] */
const box = (top, bottom, left = 0, right = 1000) => ({top, bottom, left, right});

/**
 * @param {Element} element
 * @param {{top: number, bottom: number, left?: number, right?: number}} rect
 */
function place(element, {top, bottom, left = 0, right = 1000}) {
    element.getBoundingClientRect = () => /** @type {DOMRect} */ ({top, bottom, left, right, width: right - left, height: bottom - top, x: left, y: top, toJSON: () => ({})});
}

describe("pinned-focus", () => {
    it("measures how far the lowest pinned row that crosses a control covers it", () => {
        expect(coveredHeight(box(72, 100), [box(56, 113)])).toBe(41);
        expect(coveredHeight(box(72, 100), [box(56, 113), box(113, 147)])).toBe(41);
        expect(coveredHeight(box(120, 148), [box(56, 113), box(113, 147)])).toBe(27);
        expect(coveredHeight(box(160, 188), [box(56, 113)])).toBe(0);
        expect(coveredHeight(box(72, 100, 0, 100), [box(56, 113, 200, 400)])).toBe(0);
        expect(coveredHeight(box(72, 100), [])).toBe(0);
    });

    describe("keyboard focus under a pinned toolbar", () => {
        /** @type {HTMLElement} */ let scroller;
        /** @type {HTMLElement} */ let toolbar;
        /** @type {HTMLButtonElement} */ let control;

        beforeEach(() => {
            document.body.innerHTML = `<div class="app-layout"><div class="list-toolbar list-toolbar--pinned"><input type="search"></div>
                <table><tbody><tr><td><button type="button">Hide</button></td></tr></tbody></table>
                <div class="modal"><button type="button" class="in-dialog">Close</button></div></div>`;
            scroller = /** @type {HTMLElement} */ (document.querySelector(".app-layout"));
            toolbar = /** @type {HTMLElement} */ (document.querySelector(".list-toolbar--pinned"));
            control = /** @type {HTMLButtonElement} */ (document.querySelector("td button"));
            toolbar.style.position = "sticky";
            scroller.scrollTop = 500;
            place(toolbar, {top: 56, bottom: 113});
            place(control, {top: 72, bottom: 100, left: 900, right: 928});
            vi.spyOn(HTMLElement.prototype, "matches").mockImplementation(function (selector) {
                return selector === ":focus-visible" ? true : Element.prototype.closest.call(this, selector) === this;
            });
        });

        afterEach(() => {
            vi.restoreAllMocks();
            document.body.innerHTML = "";
        });

        it("scrolls a control the pinned toolbar covers into sight under it", () => {
            let drawn = 0;
            document.elementFromPoint = () => (drawn++ === 0 ? toolbar.querySelector("input") : control);
            control.dispatchEvent(new FocusEvent("focusin", {bubbles: true}));
            expect(scroller.scrollTop).toBe(500 - 41 - 8);
        });

        it("looks again after each move, so a control under the toolbar and the headings below it shows under both", () => {
            const headings = document.createElement("div");
            headings.style.position = "sticky";
            scroller.insertBefore(headings, toolbar.nextSibling);
            place(headings, {top: 113, bottom: 147});
            // The control moves down as far as the list scrolls back, and the browser draws the
            // row that is at its top edge, or the control once no row is there.
            const top = () => 72 + (500 - scroller.scrollTop);
            control.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: top(), bottom: top() + 28, left: 900, right: 928, width: 28, height: 28, x: 900, y: top(), toJSON: () => ({})});
            document.elementFromPoint = () => (top() < 113 ? toolbar : top() < 147 ? headings : control);
            control.dispatchEvent(new FocusEvent("focusin", {bubbles: true}));
            // 72 moves to 121 under the toolbar, which the headings cover to 147, so it moves on to 155.
            expect(top()).toBe(155);
            expect(scroller.scrollTop).toBe(500 - (41 + 8) - (26 + 8));
        });

        it("takes any element whose position is sticky for a pinned row, whatever its class", () => {
            const bar = document.createElement("div");
            bar.innerHTML = "<span>3 selected</span>";
            scroller.prepend(bar);
            bar.style.position = "sticky";
            expect(pinnedRowInFront(/** @type {Element} */ (bar.firstElementChild), control, scroller)).toBe(bar);
            bar.style.position = "static";
            expect(pinnedRowInFront(/** @type {Element} */ (bar.firstElementChild), control, scroller)).toBeNull();
            // A sticky row that holds the control is the control's own place, not something over it.
            expect(pinnedRowInFront(control, control, scroller)).toBeNull();
        });

        it("leaves the page where it is when nothing covers the control", () => {
            document.elementFromPoint = () => control;
            control.dispatchEvent(new FocusEvent("focusin", {bubbles: true}));
            expect(scroller.scrollTop).toBe(500);
        });

        it("leaves a control in a dialog alone, because a dialog draws over the pinned rows", () => {
            const inDialog = /** @type {HTMLElement} */ (document.querySelector(".in-dialog"));
            place(inDialog, {top: 72, bottom: 100});
            document.elementFromPoint = () => toolbar;
            keepFocusClear(/** @type {FocusEvent} */ (/** @type {unknown} */ ({target: inDialog})));
            expect(scroller.scrollTop).toBe(500);
        });
    });
});
