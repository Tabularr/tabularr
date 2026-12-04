/**
 * Tests for control-affix.js. Measuring a variable-length unit chip so it
 * can sit inside a number field without covering the UA spinner.
 *
 * Mirrors: web/assets/js/app/control-affix.js
 */

import {afterEach, describe, expect, it} from "vitest";
import {syncControlAffixUnits, unitFor} from "app/control-affix";

/**
 * @param {string} unit
 * @param {number} width
 * @returns {HTMLElement}
 */
function mountField(unit, width) {
    const wrap = document.createElement("div");
    wrap.className = "control-affix control-affix--with-unit";
    wrap.innerHTML = `<input type="number" value="100"><span class="control-affix-unit">${unit}</span>`;
    const chip = wrap.querySelector(".control-affix-unit");
    chip.getBoundingClientRect = () => ({
        width,
        height: 16,
        top: 0,
        left: 0,
        bottom: 16,
        right: width,
        x: 0,
        y: 0,
        toJSON() {
            return {};
        },
    });
    document.body.appendChild(wrap);
    return wrap;
}

describe("syncControlAffixUnits()", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("writes the measured chip width onto the wrapper", () => {
        const wrap = mountField("MB", 28.2);

        syncControlAffixUnits();

        expect(wrap.style.getPropertyValue("--control-unit-width")).toBe("29px");
    });

    it("sizes a longer unit independently of a shorter one", () => {
        const mb = mountField("MB", 28);
        const seconds = mountField("seconds", 72);

        syncControlAffixUnits();

        expect(mb.style.getPropertyValue("--control-unit-width")).toBe("28px");
        expect(seconds.style.getPropertyValue("--control-unit-width")).toBe("72px");
    });

    it("ignores an affix that has no unit chip", () => {
        const wrap = document.createElement("div");
        wrap.className = "control-affix control-affix--with-unit";
        wrap.innerHTML = `<input type="text" value=""><span class="control-affix-hint">Default</span>`;
        document.body.appendChild(wrap);

        syncControlAffixUnits();

        expect(wrap.style.getPropertyValue("--control-unit-width")).toBe("");
    });

    it("is safe to call twice on the same wrapper", () => {
        const wrap = mountField("days", 40);

        syncControlAffixUnits();
        syncControlAffixUnits();

        expect(wrap.style.getPropertyValue("--control-unit-width")).toBe("40px");
    });
});

describe("unitFor()", () => {
    it.each([
        [1, "seconds", "second"], ["1", "seconds", "second"], ["1.0", "seconds", "second"], [2, "seconds", "seconds"], [0, "seconds", "seconds"], ["", "seconds", "seconds"],
        [1, "ms", "ms"], [1, "kbps", "kbps"], [1, "s", "s"], [1, "chars/s", "chars/s"], [1, "MB", "MB"], [1, "of the episodes", "of the episodes"],
    ])("gives %s %s as %s", (value, unit, expected) => expect(unitFor(value, unit)).toBe(expected));

    it("follows what is typed in a field that names its unit", () => {
        const wrap = mountField("seconds", 10);
        const [input, chip] = wrap.children;
        chip.setAttribute("data-unit", "seconds");
        input.value = "1";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(chip.textContent).toBe("second");
        input.value = "12";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(chip.textContent).toBe("seconds");
        chip.removeAttribute("data-unit");
        input.value = "1";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(chip.textContent).toBe("seconds");
    });

    it("says the field's zero label in place of the unit at 0, such as No Limit for a time limit", () => {
        expect([unitFor(0, "seconds", "No Limit"), unitFor("0", "seconds", "No Limit"), unitFor("", "seconds", "No Limit"), unitFor(1, "seconds", "No Limit")])
            .toEqual(["No Limit", "No Limit", "seconds", "second"]);
        const wrap = mountField("seconds", 10);
        const [input, chip] = wrap.children;
        chip.setAttribute("data-unit", "seconds");
        chip.setAttribute("data-zero-label", "No Limit");
        input.value = "0";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(chip.textContent).toBe("No Limit");
        input.value = "30";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(chip.textContent).toBe("seconds");
    });
});
