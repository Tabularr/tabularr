/**
 * The growth charts of the library band and the folder history.
 *
 * The server draws every combination of a set's switches, and a switch shows the matching
 * chart, so a choice needs no request. The choices last across renders of the set, which is
 * named by its `data-growth`. A chart's column or point shows its tip on hover or focus.
 */

import {registerActions} from "app/actions";

/** The attributes a growth switch's items carry, one per switch, in the order of a chart's key. */
const SWITCHES = ["data-growth-measure", "data-growth-period", "data-growth-range"];

/**
 * Each set's switch choices, by set and then by switch attribute.
 *
 * @type {Map<string, Map<string, string>>}
 */
const choicesBySet = new Map();

/**
 * Sets up a set of charts HTMX has just swapped in, on the choices last made.
 *
 * @param {HTMLElement} set
 */
function mountGrowthCharts(set) {
    choicesBySet.get(set.dataset.growth || "")?.forEach((value, attribute) => {
        const item = set.querySelector(`.segmented-control__item[${attribute}="${CSS.escape(value)}"]`);
        if (item instanceof HTMLElement) {
            choose(item);
        }
    });
    set.addEventListener("pointerover", showTip);
    set.addEventListener("focusin", showTip);
    set.addEventListener("pointerout", hideTip);
    set.addEventListener("focusout", hideTip);
}

/**
 * Marks one item of its switch as chosen and shows the chart the set's switches name.
 *
 * @param {HTMLElement} item
 */
function choose(item) {
    const set = item.closest("[data-growth]");
    const attribute = SWITCHES.find((name) => item.hasAttribute(name));
    if (!(set instanceof HTMLElement) || attribute === undefined) {
        return;
    }
    item.closest(".segmented-control")?.querySelectorAll(".segmented-control__item").forEach((other) => {
        const chosen = other === item;
        other.classList.toggle("is-active", chosen);
        other.setAttribute("aria-pressed", chosen ? "true" : "false");
    });
    const name = set.dataset.growth || "";
    const choices = choicesBySet.get(name) ?? new Map();
    choices.set(attribute, item.getAttribute(attribute) || "");
    choicesBySet.set(name, choices);
    showChart(set);
}

/**
 * Shows the one chart whose key joins the chosen item of each switch, as `titles:month`.
 *
 * @param {HTMLElement} set
 */
function showChart(set) {
    const key = SWITCHES.flatMap((attribute) => {
        const chosen = set.querySelector(`.segmented-control__item.is-active[${attribute}]`);
        return chosen ? [chosen.getAttribute(attribute) || ""] : [];
    }).join(":");
    set.querySelectorAll("[data-growth-chart]").forEach((chart) => {
        /** @type {HTMLElement} */ (chart).hidden = chart.getAttribute("data-growth-chart") !== key;
    });
}

/**
 * Hangs a chart's tip over the column or point under the pointer or the focus, at the top of
 * its bar, kept inside the chart.
 *
 * @param {Event} event
 */
function showTip(event) {
    const target = event.target instanceof Element ? event.target.closest("[data-chart-tip]") : null;
    const chart = target?.closest(".growth-chart");
    if (!(target instanceof HTMLElement) || !(chart instanceof HTMLElement)) {
        return;
    }
    let tip = chart.querySelector(".growth-chart__tip");
    if (!(tip instanceof HTMLElement)) {
        tip = document.createElement("div");
        tip.className = "growth-chart__tip";
        tip.setAttribute("aria-hidden", "true");
        chart.append(tip);
    }
    tip.textContent = target.dataset.chartTip || "";
    const host = chart.getBoundingClientRect();
    const mark = (target.querySelector(".growth-chart__bar") ?? target).getBoundingClientRect();
    const half = tip.offsetWidth / 2;
    tip.style.left = `${Math.max(half, Math.min(markLeft(target) - host.left, host.width - half))}px`;
    tip.style.top = `${mark.top - host.top}px`;
}

/**
 * Where a column or a point stands across the page. The first and last points of a line are
 * on the plot's edges, and a lone point's mark is at its end.
 *
 * @param {HTMLElement} target
 * @returns {number}
 */
function markLeft(target) {
    const column = target.getBoundingClientRect();
    if (target.matches(".growth-chart__hit:last-child")) {
        return column.right;
    }
    return target.matches(".growth-chart__hit:first-child") ? column.left : column.left + column.width / 2;
}

/** @param {Event} event */
function hideTip(event) {
    const chart = event.target instanceof Element ? event.target.closest(".growth-chart") : null;
    chart?.querySelector(".growth-chart__tip")?.remove();
}

registerActions({
    "growth-chart.mount": (element) => mountGrowthCharts(element),
    "growth-chart.choose": (element) => choose(element),
});
