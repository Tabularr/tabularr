/**
 * Tests for the progress bar a script builds.
 *
 * Mirrors: web/assets/js/app/progress.js
 */
import {describe, expect, it} from "vitest";
import {progressHtml, setProgress} from "app/progress";

describe("progressHtml()", () => {
    it("is the track and one fill, as the presenter writes them", () => {
        expect(progressHtml(62.5))
            .toBe('<div class="progress"><div class="progress__fill" style="width: 62.5%"></div></div>');
    });

    it("writes each modifier whole and drops a tone it does not know", () => {
        expect(progressHtml(10, {small: true, tone: "warning", extra: "hook"}))
            .toContain('class="progress progress--sm progress--warning hook"');
        expect(progressHtml(10, {tone: /** @type {any} */ ("loud")})).toContain('class="progress"');
    });

    it("clamps the share", () => {
        expect(progressHtml(140)).toContain("width: 100%");
        expect(progressHtml(Number.NaN)).toContain("width: 0%");
    });
});

describe("setProgress()", () => {
    it("moves the fill and ignores a missing bar", () => {
        const host = document.createElement("div");
        host.innerHTML = progressHtml(0);
        const bar = host.querySelector(".progress");

        setProgress(bar, 48);
        setProgress(null, 10);

        expect(/** @type {HTMLElement} */ (host.querySelector(".progress__fill")).style.width).toBe("48%");
    });
});
