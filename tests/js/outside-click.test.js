/**
 * app/outside-click judges a click outside a surface only when the press that began it was
 * outside too.
 *
 * A drag that selects text inside a popover and releases past its edge fires its click on an
 * ancestor outside the popover. Every closer that read the click target alone shut its
 * popover on that release.
 */

import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {isOutsideClick} from "app/outside-click";

/** @type {HTMLElement} */
let surface;
/** @type {HTMLElement} */
let inner;
/** @type {HTMLElement} */
let elsewhere;

/**
 * Presses on one element and clicks on another, as a mouse drag does.
 *
 * @param {Element} pressed
 * @param {Element} clicked
 * @param {number} [detail] 0 for a click with no pointer behind it
 * @returns {MouseEvent}
 */
function gesture(pressed, clicked, detail = 1) {
    pressed.dispatchEvent(new MouseEvent("pointerdown", {bubbles: true}));
    const click = new MouseEvent("click", {bubbles: true, detail});
    clicked.dispatchEvent(click);
    return click;
}

beforeEach(() => {
    document.body.innerHTML = '<div id="surface"><input id="inner"></div><div id="elsewhere"></div>';
    surface = /** @type {HTMLElement} */ (document.getElementById("surface"));
    inner = /** @type {HTMLElement} */ (document.getElementById("inner"));
    elsewhere = /** @type {HTMLElement} */ (document.getElementById("elsewhere"));
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("isOutsideClick()", () => {
    it("is true when the press and the click are both outside", () => {
        expect(isOutsideClick(gesture(elsewhere, elsewhere), surface)).toBe(true);
    });

    it("is false when the click lands inside", () => {
        expect(isOutsideClick(gesture(inner, inner), surface)).toBe(false);
    });

    it("is false for a drag that starts inside and is released outside", () => {
        expect(isOutsideClick(gesture(inner, document.body), surface)).toBe(false);
    });

    it("is false when the click lands on any of several surfaces", () => {
        const trigger = document.createElement("button");
        document.body.appendChild(trigger);
        expect(isOutsideClick(gesture(trigger, trigger), surface, trigger)).toBe(false);
    });

    it("judges a keyboard click on its target alone, because the last press was an earlier gesture", () => {
        gesture(inner, inner);
        const keyboard = new MouseEvent("click", {bubbles: true, detail: 0});
        elsewhere.dispatchEvent(keyboard);
        expect(isOutsideClick(keyboard, surface)).toBe(true);
    });

    it("skips a surface that is null, as a lookup for a missing element returns", () => {
        expect(isOutsideClick(gesture(elsewhere, elsewhere), null, undefined)).toBe(true);
        expect(isOutsideClick(gesture(inner, document.body), null, surface)).toBe(false);
    });
});
