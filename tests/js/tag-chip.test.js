/**
 * Tests for tag-chip.js. The one browser-side writer of a title tag chip.
 *
 * The parity block runs the SAME tests/Fixtures/title-tag-chip-parity.json the PHP
 * renderer runs (tests/Unit/Web/Presenters/TitleTagChipParityTest.php), so a drift
 * between the two implementations turns a gate red on the byte that differs.
 */

import {beforeEach, describe, expect, it} from "vitest";
import parityFixture from "../Fixtures/title-tag-chip-parity.json";
import {buildTagChip, decorateTagChip, tagChipHtml} from "app/tag-chip";

describe("tagChipHtml — shared parity fixture", () => {
    for (const testCase of parityFixture.cases) {
        it(testCase.name, () => {
            expect(tagChipHtml(testCase.spec)).toBe(testCase.expected);
        });
    }
});

describe("buildTagChip", () => {
    it("returns the element the markup describes", () => {
        const chip = buildTagChip({label: "Anime", color: "style-red", icon: "fa-tag"});

        expect(chip.tagName).toBe("SPAN");
        expect(chip.classList.contains("title-tag-chip")).toBe(true);
        expect(chip.textContent).toBe("Anime");
        expect(chip.style.getPropertyValue("--title-tag-color")).toBe("var(--style-red)");
        expect(chip.querySelector("i")?.className).toBe("fa-solid fa-tag");
    });

    it("is an anchor once it has somewhere to go", () => {
        const chip = buildTagChip({label: "4K", href: "/media?x=1"});

        expect(chip.tagName).toBe("A");
        expect(chip.getAttribute("href")).toBe("/media?x=1");
        expect(chip.hasAttribute("data-temp-filter")).toBe(true);
    });

    it("keeps the whole label, isolated, in the element that clips it, and nothing else", () => {
        const label = "An extremely long tag label that will never fit in its column";
        const chip = buildTagChip({label, icon: "fa-tag", automatic: true});

        const labelElement = chip.querySelector(".title-tag-chip-label");
        expect(labelElement?.textContent).toBe(label);
        expect([...(labelElement?.children ?? [])].map((child) => child.tagName)).toEqual(["BDI"]);
        // The icon and the wand are aria-hidden, so the label is the chip's whole text.
        expect(chip.textContent).toBe(label);
    });

    it("uses a named CSS color for a tag chip", () => {
        const chip = buildTagChip({label: "Ocean", color: "aquamarine"});

        expect(chip.style.getPropertyValue("--title-tag-color")).toBe("aquamarine");
    });
});

describe("decorateTagChip", () => {
    /** @type {HTMLElement} */
    let token;

    beforeEach(() => {
        document.body.innerHTML = '<span class="tok"><span class="lbl">Anime</span><button>x</button></span>';
        token = /** @type {HTMLElement} */ (document.querySelector(".tok"));
    });

    it("paints somebody else's element as the tag's chip", () => {
        decorateTagChip(token, {color: "style-red", icon: "fa-tag"}, token.querySelector(".lbl"));

        expect(token.classList.contains("title-tag-chip")).toBe(true);
        expect(token.classList.contains("title-tag-chip--removable")).toBe(true);
        expect(token.style.getPropertyValue("--title-tag-color")).toBe("var(--style-red)");
        expect(token.style.getPropertyValue("--title-tag-fill")).toBe("var(--title-tag-red-fill)");
        // Ahead of the label, which is where the builder puts it too.
        expect(token.firstElementChild?.className).toBe("fa-solid fa-tag");
        expect(token.querySelector(".title-tag-chip-dot")).toBeNull();
    });

    it("draws the dot for a colored tag with no icon, where the icon would go", () => {
        decorateTagChip(token, {color: "style-green"}, token.querySelector(".lbl"));

        expect(token.firstElementChild?.className).toBe("title-tag-chip-dot");
        expect(token.firstElementChild?.getAttribute("aria-hidden")).toBe("true");
    });

    it("gives a color outside the palette no fill, so the stylesheet derives one", () => {
        decorateTagChip(token, {color: "#ff8800"}, token.querySelector(".lbl"));

        expect(token.style.getPropertyValue("--title-tag-color")).toBe("#ff8800");
        expect(token.style.getPropertyValue("--title-tag-fill")).toBe("");
    });

    it("adds no icon, no dot and no color when the tag carries neither", () => {
        decorateTagChip(token, {}, token.querySelector(".lbl"));

        expect(token.classList.contains("title-tag-chip")).toBe(true);
        expect(token.querySelector("i")).toBeNull();
        expect(token.querySelector(".title-tag-chip-dot")).toBeNull();
        expect(token.getAttribute("style")).toBeNull();
    });
});
