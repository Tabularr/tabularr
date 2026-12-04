/**
 * Tests for provider-match-credits.js, the "Candidates from" line of Metadata Matches and the
 * detail panel's Match block.
 *
 * Mirrors: web/assets/js/app/provider-match-credits.js
 */

import {describe, expect, it} from "vitest";

const {syncCandidateCredits} = await import("app/provider-match-credits");

/**
 * @param {string} rows
 * @param {string} [panel]
 */
function page(rows, panel = "") {
    document.body.innerHTML = `
        <div id="review-matches" data-candidates-scope>
            <p data-candidates-credit="thetvdb" hidden>Candidates from TheTVDB</p>
            ${rows}
        </div>
        <div data-candidates-scope>
            <p data-candidates-credit="thetvdb" hidden>Candidates from TheTVDB</p>
            ${panel}
        </div>`;
    return Array.from(document.querySelectorAll("[data-candidates-credit]")).map((line) => /** @type {HTMLElement} */ (line));
}

describe("provider match credits", () => {
    it("shows the line of the region that lists the provider's candidates, and only that one", () => {
        const [reviewLine, panelLine] = page('<ol data-candidates-from="thetvdb"><li>Heat</li></ol>', '<ol data-candidates-from="themoviedb"><li>Heat</li></ol>');

        syncCandidateCredits();

        expect(reviewLine.hidden).toBe(false);
        expect(panelLine.hidden).toBe(true);
    });

    it("hides the line again once the region lists none of the provider's candidates", () => {
        const [reviewLine] = page('<ol data-candidates-from="thetvdb"><li>Heat</li></ol>');
        syncCandidateCredits();

        document.querySelector("[data-candidates-from]")?.remove();
        syncCandidateCredits();

        expect(reviewLine.hidden).toBe(true);
    });

    it("follows the results a swap brings in", () => {
        const [reviewLine] = page('<div class="results"></div>');
        const results = /** @type {HTMLElement} */ (document.querySelector(".results"));

        results.innerHTML = '<ol data-candidates-from="thetvdb"><li>Heat</li></ol>';
        document.dispatchEvent(new CustomEvent("htmx:afterSettle"));

        expect(reviewLine.hidden).toBe(false);
    });
});
