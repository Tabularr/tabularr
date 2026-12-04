/**
 * Tests for growth-chart.js: the switches that show one chart of a set, the choices that last
 * across renders, and the tip over a column or a point.
 *
 * Mirrors: web/assets/js/app/growth-chart.js
 */

import {beforeAll, beforeEach, describe, expect, it} from "vitest";
import {installActionDelegation} from "app/actions";
import "app/growth-chart";

const SET = `<section data-growth="added" data-on-mount="growth-chart.mount">
    <span class="segmented-control">
        <button type="button" class="segmented-control__item is-active" data-action="growth-chart.choose" data-growth-measure="titles" aria-pressed="true">Titles</button>
        <button type="button" class="segmented-control__item" data-action="growth-chart.choose" data-growth-measure="files" aria-pressed="false">Files</button>
    </span>
    <span class="segmented-control">
        <button type="button" class="segmented-control__item" data-action="growth-chart.choose" data-growth-period="week" aria-pressed="false">Weeks</button>
        <button type="button" class="segmented-control__item is-active" data-action="growth-chart.choose" data-growth-period="month" aria-pressed="true">Months</button>
    </span>
    <div class="growth-chart" data-growth-chart="titles:week" hidden></div>
    <div class="growth-chart" data-growth-chart="titles:month">
        <a class="growth-chart__column" href="/media" data-chart-tip="Oct 2026 · 12 titles"><span class="growth-chart__bar"></span></a>
    </div>
    <div class="growth-chart" data-growth-chart="files:week" hidden></div>
    <div class="growth-chart" data-growth-chart="files:month" hidden></div>
</section>
<section data-growth="folder" data-on-mount="growth-chart.mount">
    <span class="segmented-control">
        <button type="button" class="segmented-control__item" data-action="growth-chart.choose" data-growth-measure="files" aria-pressed="false">Files</button>
        <button type="button" class="segmented-control__item is-active" data-action="growth-chart.choose" data-growth-measure="size" aria-pressed="true">Storage</button>
    </span>
    <span class="segmented-control">
        <button type="button" class="segmented-control__item is-active" hx-get="/partials/history/folder">Week</button>
    </span>
    <div class="growth-chart" data-growth-chart="files" hidden></div>
    <div class="growth-chart" data-growth-chart="size">
        <div class="growth-chart__hits"><span class="growth-chart__hit" data-chart-tip="first"></span><span class="growth-chart__hit" data-chart-tip="middle"></span><span class="growth-chart__hit" data-chart-tip="last"></span></div>
    </div>
</section>`;

/** Swaps fresh sets in, as htmx does, and lets their mount actions run. */
function render() {
    document.body.innerHTML = SET;
    document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: document.body}}));
}

/** @param {string} selector */
function element(selector) {
    return /** @type {HTMLElement} */ (document.querySelector(selector));
}

/**
 * @param {string} set
 * @returns {string[]} the keys of the set's charts shown
 */
function shownCharts(set) {
    return [...document.querySelectorAll(`[data-growth="${set}"] [data-growth-chart]`)]
        .filter((chart) => !(/** @type {HTMLElement} */ (chart)).hidden)
        .map((chart) => chart.getAttribute("data-growth-chart") || "");
}

beforeAll(() => installActionDelegation());

beforeEach(() => {
    render();
    // The choices outlive a render, so each test starts from the same ones.
    element('[data-growth="added"] [data-growth-measure="titles"]').click();
    element('[data-growth="added"] [data-growth-period="month"]').click();
    element('[data-growth="folder"] [data-growth-measure="size"]').click();
});

describe("a set's switches", () => {
    it("show the one chart they name", () => {
        element('[data-growth="added"] [data-growth-measure="files"]').click();
        expect(shownCharts("added")).toEqual(["files:month"]);
        expect(element('[data-growth="added"] [data-growth-measure="files"]').getAttribute("aria-pressed")).toBe("true");
        expect(element('[data-growth="added"] [data-growth-measure="titles"]').classList.contains("is-active")).toBe(false);

        element('[data-growth="added"] [data-growth-period="week"]').click();
        expect(shownCharts("added")).toEqual(["files:week"]);
    });

    it("keep their choices across a new render, each set its own", () => {
        element('[data-growth="added"] [data-growth-measure="files"]').click();
        element('[data-growth="added"] [data-growth-period="week"]').click();

        render();

        expect(shownCharts("added")).toEqual(["files:week"]);
        expect(shownCharts("folder")).toEqual(["size"]);
        expect(element('[data-growth="added"] [data-growth-period="week"]').getAttribute("aria-pressed")).toBe("true");
    });

    it("leave a switch that loads the view again out of the chart's key", () => {
        element('[data-growth="folder"] [data-growth-measure="files"]').click();

        expect(shownCharts("folder")).toEqual(["files"]);
        expect(element('[data-growth="folder"] [hx-get]').classList.contains("is-active")).toBe(true);
    });
});

describe("a chart's tip", () => {
    it("hangs over the column under the pointer and drops on leaving", () => {
        const column = element(".growth-chart__column");
        column.dispatchEvent(new Event("pointerover", {bubbles: true}));

        expect(element(".growth-chart__tip").textContent).toBe("Oct 2026 · 12 titles");

        column.dispatchEvent(new Event("pointerout", {bubbles: true}));
        expect(document.querySelector(".growth-chart__tip")).toBeNull();
    });

    it("stands on the point, which is at the edge of the first and the last column", () => {
        const chart = element('[data-growth-chart="size"]');
        chart.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, top: 0, width: 400});
        const hits = [...chart.querySelectorAll(".growth-chart__hit")];
        [[0, 100], [100, 300], [300, 400]].forEach(([left, right], index) => {
            hits[index].getBoundingClientRect = () => /** @type {DOMRect} */ ({left, right, width: right - left, top: 0});
        });

        const lefts = hits.map((hit) => {
            hit.dispatchEvent(new Event("pointerover", {bubbles: true}));
            return element(".growth-chart__tip").style.left;
        });

        expect(lefts).toEqual(["0px", "200px", "400px"]);
    });
});
