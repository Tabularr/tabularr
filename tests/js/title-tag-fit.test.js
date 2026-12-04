import {afterEach, describe, expect, it, vi} from "vitest";
import {fitTitleTagLane} from "app/title-tag-fit";

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
});

const panel = (title) => `<span class="chip-tooltip chip-tooltip--pinned" data-title-tag-hover-panel hidden>
    <span class="chip-tooltip-title">${title}</span><span class="title-tag-tooltip-chips"></span></span>`;

const tag = (label, width, attributes = "") => `<a class="title-tag-chip" href="/media?tag=${label}" data-temp-filter ${attributes}
    data-width="${width}"><span class="title-tag-chip-label">${label}</span></a>`;

const overflowChip = (label = "+0", hidden = "hidden") => `<span class="title-tag-chip title-tag-overflow" data-title-tag-hover
    data-title-tag-overflow ${hidden} data-width="40"><span class="title-tag-chip-label">${label}</span>${panel("More title tags")}</span>`;

/**
 * jsdom has no layout, so each chip's width comes from its `data-width` and the lane's from
 * `clientWidth`. The gap is zero, which getComputedStyle answers for an unstyled lane.
 */
function mountLane(laneWidth, chips, laneAttributes = "") {
    document.body.innerHTML = `<div class="title-tag-lane" data-title-tag-fit ${laneAttributes}>${chips}</div>`;
    const lane = /** @type {HTMLElement} */ (document.querySelector("[data-title-tag-fit]"));
    Object.defineProperty(lane, "clientWidth", {configurable: true, value: laneWidth});
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function () {
        return /** @type {DOMRect} */ ({width: Number(this.dataset.width) || 0});
    });

    return lane;
}

/** Fit to row: Mine 100, Middle 80, Last 100. */
const fitLane = (width) => mountLane(width, tag("Mine", 100) + tag("Middle", 80) + tag("Last", 100) + overflowChip());

/** Group Sources When Full: Mine 100, a Plex source chip 60 standing for A, B and C at 50 each, Last 100. */
const groupLane = (width) => mountLane(width, tag("Mine", 100)
    + `<span class="title-tag-chip title-tag-source-chip" data-title-tag-hover data-title-tag-source="plex"
        data-title-tag-count="3" hidden data-width="60"><span class="title-tag-chip-label">Plex</span>${panel("Plex tags")}</span>`
    + tag("A", 50, 'data-title-tag-origin="plex"')
    + tag("B", 50, 'data-title-tag-origin="plex"')
    + tag("C", 50, 'data-title-tag-origin="plex"')
    + tag("Last", 100)
    + overflowChip());

const overflowOf = (lane) => lane.querySelector("[data-title-tag-overflow]");
const shown = (lane) => [...lane.querySelectorAll(":scope > .title-tag-chip:not([data-title-tag-overflow])")]
    .filter((chip) => !chip.hidden)
    .map((chip) => chip.querySelector(".title-tag-chip-label").textContent);
const panelLabels = (chip) => [...chip.querySelectorAll(".title-tag-tooltip-chips > a")].map((a) => a.textContent.trim());

describe("title tag fit", () => {
    it("shows every chip and keeps +N hidden when they all fit", () => {
        const lane = fitLane(280);

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine", "Middle", "Last"]);
        expect(overflowOf(lane).hidden).toBe(true);
    });

    it("hides whole chips from the end and copies them into the +N panel", () => {
        const lane = fitLane(230);

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine", "Middle"]);
        const overflow = overflowOf(lane);
        expect(overflow.hidden).toBe(false);
        expect(overflow.querySelector(".title-tag-chip-label").textContent).toBe("+1");
        expect(overflow.getAttribute("aria-label")).toBe("Show 1 more title tag");
        expect(panelLabels(overflow)).toEqual(["Last"]);
        expect(overflow.querySelector(".title-tag-tooltip-chips > a").hidden).toBe(false);
    });

    it("brings chips back and empties the panel when the lane grows again", () => {
        const lane = fitLane(150);
        fitTitleTagLane(lane);
        Object.defineProperty(lane, "clientWidth", {configurable: true, value: 400});

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine", "Middle", "Last"]);
        expect(overflowOf(lane).hidden).toBe(true);
        expect(overflowOf(lane).querySelector(".title-tag-tooltip-chips").children).toHaveLength(0);
    });

    it("caps a limited lane even when there is room, and shows fewer when there is not", () => {
        const chips = tag("One", 50) + tag("Two", 50) + tag("Three", 50) + tag("Four", 50, "hidden")
            + overflowChip("+1", "");
        const lane = mountLane(1000, chips, 'data-title-tag-limit="3"');

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["One", "Two", "Three"]);
        expect(overflowOf(lane).querySelector(".title-tag-chip-label").textContent).toBe("+1");
        expect(panelLabels(overflowOf(lane))).toEqual(["Four"]);

        Object.defineProperty(lane, "clientWidth", {configurable: true, value: 140});
        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["One", "Two"]);
        expect(overflowOf(lane).querySelector(".title-tag-chip-label").textContent).toBe("+2");
        expect(panelLabels(overflowOf(lane))).toEqual(["Three", "Four"]);
    });

    it("leaves a source's tags ungrouped while they fit", () => {
        const lane = groupLane(400);

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine", "A", "B", "C", "Last"]);
        expect(overflowOf(lane).hidden).toBe(true);
    });

    it("groups a source's tags into its chip once the row is full", () => {
        const lane = groupLane(300);

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine", "Plex", "Last"]);
        expect(overflowOf(lane).hidden).toBe(true);
        const source = lane.querySelector("[data-title-tag-source]");
        expect(panelLabels(source)).toEqual(["A", "B", "C"]);
    });

    it("counts a folded source chip as its tags and gives the +N panel each of them", () => {
        const lane = groupLane(150);

        fitTitleTagLane(lane);

        expect(shown(lane)).toEqual(["Mine"]);
        const overflow = overflowOf(lane);
        expect(overflow.querySelector(".title-tag-chip-label").textContent).toBe("+4");
        expect(panelLabels(overflow)).toEqual(["A", "B", "C", "Last"]);
    });

    it("keeps the tags apart when their source chip would be no narrower", () => {
        const lane = mountLane(150, tag("Mine", 100)
            + `<span class="title-tag-chip title-tag-source-chip" data-title-tag-source="plex" data-title-tag-count="2"
                hidden data-width="90"><span class="title-tag-chip-label">Plex</span>${panel("Plex tags")}</span>`
            + tag("A", 30, 'data-title-tag-origin="plex"')
            + tag("B", 30, 'data-title-tag-origin="plex"')
            + overflowChip());

        fitTitleTagLane(lane);

        expect(lane.querySelector("[data-title-tag-source]").hidden).toBe(true);
        expect(shown(lane)).toEqual(["Mine"]);
        expect(panelLabels(overflowOf(lane))).toEqual(["A", "B"]);
    });
});
