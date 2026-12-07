// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

/**
 * How a status line colors its message, read from inline-status.css.
 *
 * A warning whose first sentence says what happened and whose advice says what to do about it,
 * such as the warning of a gone ID on Metadata Matches, keeps the warning's color for that first
 * sentence alone. The advice follows it in the same paragraph, after a space, in the text color,
 * so it wraps under the sentence's text rather than standing on a line of its own, and the
 * warning's color still marks only what happened.
 *
 * Mirrors: web/assets/css/app/inline-status.css
 */

const CSS = readFileSync(path.join(process.cwd(), "web/assets/css/app/inline-status.css"), "utf8");

/** The computed style of each part of a warning line whose advice follows its first sentence. */
function warningParts() {
    const style = document.createElement("style");
    style.textContent = CSS;
    document.head.append(style);
    document.body.innerHTML = '<div class="inline-status inline-status--sm inline-status--warning">'
        + '<span class="inline-status__text">TMDB deleted the record. <span class="inline-status__advice">Search TMDB for it.</span></span></div>';
    const text = getComputedStyle(document.querySelector(".inline-status__text"));
    const advice = getComputedStyle(document.querySelector(".inline-status__advice"));
    const parts = {
        textColor: text.getPropertyValue("color"),
        adviceColor: advice.getPropertyValue("color"),
        adviceDisplay: advice.getPropertyValue("display"),
    };
    style.remove();

    return parts;
}

describe("A warning line with advice", () => {
    it("keeps the warning's color for its first sentence", () => {
        expect(warningParts().textColor).toBe("var(--inline-status-warning-text, var(--warning-text))");
    });

    it("draws the advice in the text color", () => {
        expect(warningParts().adviceColor).toBe("var(--inline-status-text, var(--text))");
    });

    it("runs the advice on in the same paragraph rather than on a line of its own", () => {
        expect(["inline", ""]).toContain(warningParts().adviceDisplay);
    });
});
