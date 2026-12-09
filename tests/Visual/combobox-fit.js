/**
 * Measures every combo box a page shows against the rule for a closed box's width, and returns a
 * sentence for each box that breaks it.
 *
 * A closed box is as wide as its longest option, plus the arrow's own space and a clear gap
 * before the arrow that is at least the gap the field keeps at its left edge. So no option's
 * text reaches the arrow, and none is cut with an ellipsis while the box has room to grow. A box
 * that cannot grow, because it already fills its column, cuts a long option before the gap and
 * never under the arrow.
 *
 * The function runs in the page through `page.evaluate`, so it holds everything it needs. It
 * opens each box to read its options, because a closed box draws none, measures each option's
 * text in the field's own font, and closes the box again. An icon menu shows no text and is left
 * out, and so is a box inside an element that is not drawn.
 *
 * @param {string} rootSelector the element whose combo boxes are measured, or "" for the page
 * @returns {Promise<string[]>}
 */
export async function comboboxFitProblems(rootSelector) {
    const root = rootSelector === "" ? document : document.querySelector(rootSelector);
    if (!root) {
        return [`Nothing matches ${rootSelector}.`];
    }
    const px = (/** @type {string} */ value) => {
        const n = parseFloat(value);
        return Number.isFinite(n) ? n : 0;
    };
    // A timer rather than an animation frame, because a page in a background tab draws no frames.
    const frames = () => new Promise((resolve) => setTimeout(resolve, 60));
    const ruler = document.createElement("canvas").getContext("2d");
    /** @type {string[]} */
    const problems = [];
    for (const box of root.querySelectorAll(".combobox")) {
        if (!(box instanceof HTMLElement) || box.getClientRects().length === 0 || /\bcombobox--icon-menu/.test(box.className)) {
            continue;
        }
        const input = box.querySelector(":scope > .combobox-input");
        const toggle = box.querySelector(":scope > .combobox-toggle");
        if (!(input instanceof HTMLInputElement) || !(toggle instanceof HTMLElement)) {
            continue;
        }
        const name = input.getAttribute("aria-label") || box.id || input.value;
        const field = getComputedStyle(input);
        const flat = box.classList.contains("combobox--flat");
        const inputBox = input.getBoundingClientRect();
        const textLeft = inputBox.left + px(field.borderLeftWidth) + px(field.paddingLeft);
        const textRight = inputBox.right - px(field.borderRightWidth) - px(field.paddingRight);

        // A flat box draws no cell for its arrow, so the gap runs to the arrow itself, and a box
        // with a border draws the arrow in a cell of its own, so the gap runs to that cell.
        const arrow = flat ? toggle.querySelector("i") ?? toggle : toggle;
        let stop = arrow.getBoundingClientRect().left;
        const marks = box.querySelector(":scope > .combobox-marks");
        if (marks instanceof HTMLElement && marks.getBoundingClientRect().width > 0) {
            stop = Math.min(stop, marks.getBoundingClientRect().left);
        }
        // A field that holds its label inside it, as a builder row's does, starts its text past the
        // label, so its gap is the field's own padding token rather than the label's room.
        const token = px(field.getPropertyValue("--ctl-padding-x"));
        const left = token > 0 ? Math.min(px(field.paddingLeft), token) : px(field.paddingLeft);
        const edge = flat ? px(getComputedStyle(box).paddingLeft) + px(field.paddingLeft) : left;
        if (stop - textRight < edge - 0.5) {
            problems.push(`${name}: the text stops ${(stop - textRight).toFixed(1)}px before the arrow, closer than the ${edge}px the field keeps at its left edge.`);
        }

        toggle.click();
        await frames();
        const labels = [...box.querySelectorAll(".combobox-option .menu-item-label")].map((label) => [...label.childNodes]
            .filter((node) => !(node instanceof Element && node.classList.contains("menu-item-description")))
            .map((node) => node.textContent ?? "").join("").trim());
        if (box.classList.contains("is-open")) {
            toggle.click();
            await frames();
        }

        ruler.font = `${field.fontStyle} ${field.fontWeight} ${field.fontSize} ${field.fontFamily}`;
        let longest = "";
        let longestWidth = 0;
        for (const label of labels) {
            const width = ruler.measureText(label).width;
            if (width > longestWidth) {
                longest = label;
                longestWidth = width;
            }
        }
        const room = textRight - textLeft;
        if (longestWidth <= room + 0.5) {
            continue;
        }
        // A box fills its column when it is as wide as the first element around it that is not
        // drawn to its own content's width.
        let column = box.parentElement;
        while (column && /^inline/.test(getComputedStyle(column).display) && column.parentElement) {
            column = column.parentElement;
        }
        const columnStyle = column ? getComputedStyle(column) : null;
        const columnWidth = column && columnStyle ? column.clientWidth - px(columnStyle.paddingLeft) - px(columnStyle.paddingRight) : 0;
        if (box.getBoundingClientRect().width < columnWidth - 1) {
            problems.push(`${name}: the text has ${room.toFixed(1)}px while its longest option, "${longest}", needs ${longestWidth.toFixed(1)}px, and the box could grow.`);
        }
    }

    return problems;
}
