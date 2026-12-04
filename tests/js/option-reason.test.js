/**
 * The line that says why an option is off.
 *
 * Mirrors: web/assets/js/app/option-reason.js
 */

import {beforeEach, describe, expect, it} from "vitest";
import {describeBy, setOptionOff} from "app/option-reason";

const box = () => /** @type {HTMLInputElement} */ (document.getElementById("box"));
const line = () => /** @type {HTMLElement} */ (document.getElementById("why"));

beforeEach(() => {
    document.body.innerHTML = '<label><input id="box" type="checkbox" data-option-reason="why" aria-describedby="note"></label>'
        + '<small id="why" hidden>Check the other one first.</small>';
});

describe("setOptionOff", () => {
    it("turns the option off with its reason in view and described, and keeps the other description", () => {
        setOptionOff(box(), true);

        expect(box().disabled).toBe(true);
        expect(box().closest("label").classList.contains("is-disabled")).toBe(true);
        expect(line().hidden).toBe(false);
        expect(box().getAttribute("aria-describedby")).toBe("note why");
    });

    it("turns it on again and takes the description away, because a hidden one is still read", () => {
        setOptionOff(box(), true);
        setOptionOff(box(), false);

        expect(box().disabled).toBe(false);
        expect(box().closest("label").classList.contains("is-disabled")).toBe(false);
        expect(line().hidden).toBe(true);
        expect(box().getAttribute("aria-describedby")).toBe("note");
    });

    it("turns an option with no line off as well", () => {
        delete box().dataset.optionReason;
        setOptionOff(box(), true);

        expect(box().disabled).toBe(true);
        expect(line().hidden).toBe(true);
    });
});

describe("describeBy", () => {
    it("adds an id once and drops the attribute with the last one", () => {
        describeBy(box(), "note", true);
        expect(box().getAttribute("aria-describedby")).toBe("note");

        describeBy(box(), "note", false);
        expect(box().hasAttribute("aria-describedby")).toBe(false);
    });
});
