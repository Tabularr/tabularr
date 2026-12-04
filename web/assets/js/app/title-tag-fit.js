import {countText, formatCount} from "app/count-formatter";
/**
 * Fits the detail panel's title tags into the room beside the title. It exports
 * `initTitleTagFit`, `fitTitleTagLane` and `watchTitleTagLanes`.
 *
 * partials/tags/title-strip.php renders every chip and a +N chip into a lane marked
 * `data-title-tag-fit`. This module shows the chips whole or hides them, never shortening
 * one, and gives every hidden tag to the +N chip's panel. Three settings shape the lane:
 *
 *   fit      as many chips as fit, then +N
 *   group    each hidden source chip (`data-title-tag-source`) stands in for its members
 *            (`data-title-tag-origin`) once the row is full, the largest source first,
 *            and only where that saves room. Then +N.
 *   limited  `data-title-tag-limit` caps the chips, and the room may show fewer.
 *
 * The lane's flex basis is zero, so its width is the room the title row leaves and does not
 * depend on which chips are showing. Hiding a chip therefore never resizes the lane, and one
 * ResizeObserver refits a lane whenever that room changes without feeding back into itself.
 */

const LANE_SELECTOR = "[data-title-tag-fit]";

/** @type {ResizeObserver|null} */
let observer = null;
/** @type {Set<HTMLElement>} */
const observed = new Set();

/**
 * Shows as many chips as fit and folds the rest into the +N chip.
 * @param {HTMLElement} lane
 */
export function fitTitleTagLane(lane) {
    const overflow = /** @type {HTMLElement|null} */ (lane.querySelector(":scope > [data-title-tag-overflow]"));
    if (!overflow) {
        return;
    }
    // Every child of the lane is a chip, so everything but the +N chip is a candidate.
    const items = /** @type {HTMLElement[]} */ ([...lane.children]).filter((child) => child !== overflow);
    const sources = items.filter((item) => item.dataset.titleTagSource !== undefined);
    const tags = items.filter((item) => item.dataset.titleTagSource === undefined);
    const limit = Number(lane.dataset.titleTagLimit) || tags.length;

    /** @type {Set<HTMLElement>} */
    const folded = new Set(tags.slice(limit));
    tags.forEach((tag, index) => {
        tag.hidden = index >= limit;
    });
    sources.forEach((source) => {
        source.hidden = true;
    });
    setOverflow(overflow, folded);

    if (!fits(lane)) {
        groupBySource(lane, sources, tags);
    }
    for (let index = items.length - 1; index >= 0 && !fits(lane); index--) {
        if (!items[index].hidden) {
            items[index].hidden = true;
            folded.add(items[index]);
            setOverflow(overflow, folded);
        }
    }
    fillPanel(overflow, items.filter((item) => folded.has(item)), tags);
}

/**
 * Shows source chips in place of their members, the source with the most tags first, until
 * the lane fits. A source chip that is no narrower than its members stays hidden.
 * @param {HTMLElement} lane
 * @param {HTMLElement[]} sources
 * @param {HTMLElement[]} tags
 */
function groupBySource(lane, sources, tags) {
    const largestFirst = [...sources].sort((a, b) => countTags([b]) - countTags([a]));
    for (const source of largestFirst) {
        const members = membersOf(source, tags);
        const before = usedWidth(lane);
        members.forEach((member) => {
            member.hidden = true;
        });
        source.hidden = false;
        if (usedWidth(lane) >= before) {
            members.forEach((member) => {
                member.hidden = false;
            });
            source.hidden = true;
            continue;
        }
        fillPanel(source, members, tags);
        if (fits(lane)) {
            return;
        }
    }
}

/**
 * @param {HTMLElement} source
 * @param {HTMLElement[]} tags
 */
function membersOf(source, tags) {
    return tags.filter((tag) => tag.dataset.titleTagOrigin === source.dataset.titleTagSource);
}

/**
 * The width the visible children take, gaps included. The widths are summed rather than read
 * from `scrollWidth`, which never reports content that overflows the start edge.
 * @param {HTMLElement} lane
 */
function usedWidth(lane) {
    const visible = [...lane.children].filter((child) => !(/** @type {HTMLElement} */ (child)).hidden);
    const gap = Number.parseFloat(getComputedStyle(lane).columnGap) || 0;

    return visible.reduce((sum, child) => sum + child.getBoundingClientRect().width, 0)
        + gap * Math.max(0, visible.length - 1);
}

/** @param {HTMLElement} lane */
function fits(lane) {
    return usedWidth(lane) <= lane.clientWidth + 0.5;
}

/**
 * The tags a run of chips stands for, where a source chip stands for all of its own.
 * @param {HTMLElement[]} chips
 */
function countTags(chips) {
    return chips.reduce((sum, chip) => sum + (Number(chip.dataset.titleTagCount) || 1), 0);
}

/**
 * Shows the +N chip while anything is folded and counts the tags behind it.
 * @param {HTMLElement} overflow
 * @param {Set<HTMLElement>} folded
 */
function setOverflow(overflow, folded) {
    const count = countTags([...folded]);
    overflow.hidden = count === 0;
    // The label is the chip's one span besides its panel, which tag-chip.js and
    // TitleTagChip write the same way.
    const label = overflow.querySelector(":scope > span:not([data-title-tag-hover-panel])");
    if (label) {
        label.textContent = `+${formatCount(count)}`;
    }
    overflow.setAttribute("aria-label", `Show ${countText(count, "more title tag", "more title tags")}`);
}

/**
 * Copies chips into a +N or source chip's panel, one chip per tag, so a source chip gives
 * the panel each of its members.
 * @param {HTMLElement} chip
 * @param {HTMLElement[]} chips
 * @param {HTMLElement[]} tags
 */
function fillPanel(chip, chips, tags) {
    const holder = chip.querySelector("[data-title-tag-hover-panel] .title-tag-tooltip-chips");
    if (!holder) {
        return;
    }
    const copies = chips
        .flatMap((item) => (item.dataset.titleTagSource !== undefined ? membersOf(item, tags) : [item]))
        .map((item) => {
            const copy = /** @type {HTMLElement} */ (item.cloneNode(true));
            copy.hidden = false;
            return copy;
        });
    holder.replaceChildren(...copies);
}

/**
 * Fits and observes every lane not yet watched, and forgets the lanes a swap removed. The
 * detail panel calls it after inserting a panel, which arrives without an HTMX swap.
 */
export function watchTitleTagLanes() {
    observed.forEach((lane) => {
        if (!lane.isConnected) {
            observer?.unobserve(lane);
            observed.delete(lane);
        }
    });
    document.querySelectorAll(LANE_SELECTOR).forEach((node) => {
        const lane = /** @type {HTMLElement} */ (node);
        if (observed.has(lane)) {
            return;
        }
        fitTitleTagLane(lane);
        if (observer) {
            observer.observe(lane);
            observed.add(lane);
        }
    });
}

/**
 * The page-level wiring. A live update or a save replaces the lane through an HTMX swap.
 * Fitting on the swap as well as the settle keeps the unfitted lane from being painted.
 */
export function initTitleTagFit() {
    if (typeof ResizeObserver === "function") {
        observer = new ResizeObserver((entries) => {
            entries.forEach((entry) => fitTitleTagLane(/** @type {HTMLElement} */ (entry.target)));
        });
    }
    document.body.addEventListener("htmx:afterSwap", watchTitleTagLanes);
    document.body.addEventListener("htmx:afterSettle", watchTitleTagLanes);
    // A web font that arrives late widens every label without resizing the lane.
    void document.fonts?.ready.then(() => observed.forEach(fitTitleTagLane));
    watchTitleTagLanes();
}
