/**
 * Measures the room a Settings page's header has for its description and for Save's status, which
 * the two style sheets lay out by.
 *
 * The description has the header's whole width under the title and the buttons, and two lines kept
 * for it. Where the buttons take two lines, as several pages' do at 960 pixels, the second one
 * stands beside the description, so the description ends before it. Save's status stands at the
 * right end of the description's second line, in the room the description leaves there. The header
 * then never grows and nothing in it moves. The buttons and the description wrap by the window's
 * width and the size of the text, so the room is measured again whenever one of them changes size.
 */

/** The room between the description, the buttons' second line, and the status, in pixels. */
const GAP = 12;

/**
 * Writes the measured room onto the header, as `--settings-header-sub-beside` for the description
 * and the `--save-status-*` properties for Save's status.
 *
 * @param {HTMLElement} header the `.settings-action-bar`
 */
export function placeHeaderLines(header) {
    const description = header.querySelector(".settings-header-sub");
    if (!(description instanceof HTMLElement)) {
        return;
    }
    const bar = header.getBoundingClientRect();
    const box = description.getBoundingClientRect();
    const line = box.height / 2;
    // A button that ends at the very top of the description's first line touches no letter of it.
    const buttons = [...header.querySelectorAll(".settings-action-bar-actions > :not(.settings-save-status)")]
        .map((button) => button.getBoundingClientRect())
        .filter((button) => button.height > 0 && button.bottom > box.top + line / 8);
    const end = buttons.reduce((left, button) => Math.min(left, button.left - GAP), bar.right);
    header.style.setProperty("--settings-header-sub-beside", `${Math.max(0, Math.ceil(box.right - end))}px`);

    if (!header.querySelector(".settings-save-status")) {
        return;
    }
    const second = secondLineEnd(description, box.top + line, line);
    header.style.setProperty("--save-status-top", `${box.top - bar.top + line}px`);
    header.style.setProperty("--save-status-height", `${line}px`);
    header.style.setProperty("--save-status-right", `${Math.max(0, Math.ceil(bar.right - end))}px`);
    header.style.setProperty("--save-status-room", `${Math.max(0, Math.floor(end - (second === null ? bar.left : second + GAP)))}px`);
}

/**
 * Where the description's second line ends, or null while it has one line.
 *
 * @param {HTMLElement} description
 * @param {number} top the second line's top
 * @param {number} height one line's height
 * @returns {number|null}
 */
function secondLineEnd(description, top, height) {
    const text = document.createRange();
    text.selectNodeContents(description);
    const ends = [...text.getClientRects()]
        .filter((part) => part.width > 0 && Math.abs(part.top + part.height / 2 - (top + height / 2)) < height / 2)
        .map((part) => part.right);
    return ends.length === 0 ? null : Math.max(...ends);
}

/** Measures every Settings header of the page, and again whenever one of its parts changes size. */
export function initHeaderLines() {
    document.querySelectorAll(".settings-action-bar").forEach((element) => {
        const header = /** @type {HTMLElement} */ (element);
        placeHeaderLines(header);
        if (typeof ResizeObserver === "function") {
            const observer = new ResizeObserver(() => placeHeaderLines(header));
            [header, ...header.querySelectorAll(".settings-header-sub, .settings-action-bar-actions")].forEach((part) => observer.observe(part));
        }
    });
}
