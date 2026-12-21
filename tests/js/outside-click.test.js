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
 * @param {MouseEventInit} [keys] the keys held, such as `{ctrlKey: true}`
 * @returns {MouseEvent}
 */
function gesture(pressed, clicked, detail = 1, keys = {}) {
    pressed.dispatchEvent(new MouseEvent("pointerdown", {bubbles: true, ...keys}));
    const click = new MouseEvent("click", {bubbles: true, detail, ...keys});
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
    delete document.documentElement.dataset.commandKey;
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

    // WebKit follows the context menu a Ctrl+click opens on a Mac with a click, and that click is
    // part of the right-click, so it must not close the menu it just opened.
    it("is false on a Mac for the click a Ctrl+click sends, because that Ctrl+click is a right-click", () => {
        document.documentElement.dataset.commandKey = "Cmd";
        expect(isOutsideClick(gesture(elsewhere, elsewhere, 1, {ctrlKey: true}), surface)).toBe(false);
        expect(isOutsideClick(gesture(elsewhere, elsewhere, 1, {metaKey: true}), surface)).toBe(true);
    });

    it("is true on Windows and Linux for a Ctrl+click outside, which is an ordinary click there", () => {
        expect(isOutsideClick(gesture(elsewhere, elsewhere, 1, {ctrlKey: true}), surface)).toBe(true);
    });
});
