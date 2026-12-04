/**
 * Sizes the trailing gutter of a number field so a unit chip sits inside the box on the far
 * right, with the browser's spinner to the chip's left on hover.
 *
 * It exports `syncControlAffixUnits`, called with no argument on page load and with the
 * swapped subtree after an HTMX swap.
 *
 * The native number input keeps its own buttons. This module measures the chip, whose text
 * varies between "MB" and "seconds", and writes `--control-unit-width` onto the
 * `.control-affix` wrapper for CSS to read.
 *
 * It replaces no native control and wraps no input. A field opts in by putting its chip
 * inside `.control-affix.control-affix--with-unit` with the class `.control-affix-unit`.
 */

/** @type {WeakSet<HTMLElement>} */
const observed = new WeakSet();

/**
 * @param {HTMLElement} wrapper
 * @returns {HTMLElement | null}
 */
function unitChipOf(wrapper) {
    const chip = wrapper.querySelector(":scope > .control-affix-unit");
    return chip instanceof HTMLElement ? chip : null;
}

/**
 * @param {HTMLElement} wrapper
 */
function applyUnitWidth(wrapper) {
    const chip = unitChipOf(wrapper);
    if (chip === null) {
        return;
    }
    const width = Math.ceil(chip.getBoundingClientRect().width);
    wrapper.style.setProperty("--control-unit-width", `${width}px`);
}

/**
 * @param {HTMLElement} wrapper
 */
function observe(wrapper) {
    applyUnitWidth(wrapper);
    if (observed.has(wrapper)) {
        return;
    }
    const chip = unitChipOf(wrapper);
    if (chip === null) {
        return;
    }
    observed.add(wrapper);
    if (typeof ResizeObserver === "undefined") {
        return;
    }
    const ro = new ResizeObserver(() => applyUnitWidth(wrapper));
    ro.observe(chip);
}

/**
 * Measures every unit chip under `root` and keeps the gutter in step when the chip's text
 * or its font later changes size.
 *
 * Calling it again is safe, because a wrapper already observed is only remeasured.
 *
 * @param {ParentNode} [root]
 */
export function syncControlAffixUnits(root = document) {
    root.querySelectorAll(".control-affix--with-unit").forEach((el) => {
        if (el instanceof HTMLElement) {
            observe(el);
        }
    });
}

/** The units that end in an s and are no plural. `TaskMonitorSidePanel` holds the same list. */
const ABBREVIATED_UNITS = ["ms", "fps", "kbps"];

/**
 * A unit's form for a number, such as "second" for 1 and "seconds" for 2. A unit that is a
 * phrase or an abbreviation has one form. A field whose 0 means something of its own, such as a
 * time limit whose 0 means no limit, names that meaning as its zero label, and the chip says it
 * in place of the unit while the field holds 0.
 *
 * @param {unknown} value
 * @param {string} unit
 * @param {string} [zeroLabel]
 * @returns {string}
 */
export function unitFor(value, unit, zeroLabel = "") {
    const isSet = String(value ?? "").trim() !== "";
    if (zeroLabel !== "" && isSet && Number(value) === 0) {
        return zeroLabel;
    }
    const isPlural = /^[a-z]+s$/.test(unit) && !ABBREVIATED_UNITS.includes(unit);
    return isPlural && isSet && Number(value) === 1 ? unit.slice(0, -1) : unit;
}

document.addEventListener("input", (event) => {
    const input = event.target;
    const chip = input instanceof HTMLInputElement ? input.closest(".control-affix--with-unit")?.querySelector(":scope > .control-affix-unit[data-unit]") : null;
    if (input instanceof HTMLInputElement && chip instanceof HTMLElement) {
        chip.textContent = unitFor(input.value, chip.dataset.unit ?? "", chip.dataset.zeroLabel ?? "");
    }
});
