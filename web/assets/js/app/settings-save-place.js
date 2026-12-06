/**
 * Places Save's status in a Settings page's header so the header keeps its height.
 *
 * While the header's buttons take one line, the status has a line of its own under them, which
 * settings.css lays out. A page whose Show Advanced, Reset Defaults, and Save take two lines beside
 * its title, as several do at 960 pixels, has no room for a third, so the status goes on Save's own
 * line, before Save, where the line has room left. The header then never grows and its title never
 * moves. The buttons wrap by the window's width, so the place is taken again whenever the header
 * changes size.
 */

/** The buttons that save a Settings page, the shared one and the desktop app's. */
const SAVE = "#settings-save-btn, #desktop-settings-save";

/**
 * Marks the header's buttons with `data-save-beside` while Save sits on a line below the first
 * button, with where Save's line is, which settings.css places the status by.
 *
 * @param {HTMLElement} actions the `.settings-action-bar-actions` group
 */
export function placeSaveStatus(actions) {
    const save = actions.querySelector(SAVE);
    const first = actions.querySelector(":scope > :not(.settings-save-status)");
    if (!(save instanceof HTMLElement) || !(first instanceof HTMLElement) || first === save) {
        actions.removeAttribute("data-save-beside");
        return;
    }
    if (save.offsetTop <= first.offsetTop + 1) {
        actions.removeAttribute("data-save-beside");
        return;
    }
    actions.style.setProperty("--save-line-top", `${save.offsetTop}px`);
    actions.style.setProperty("--save-line-height", `${save.offsetHeight}px`);
    actions.style.setProperty("--save-line-end", `${actions.clientWidth - save.offsetLeft}px`);
    actions.setAttribute("data-save-beside", "");
}

/** Places Save's status in every Settings header of the page, and again whenever a header resizes. */
export function initSaveStatusPlace() {
    document.querySelectorAll(".settings-action-bar-actions").forEach((element) => {
        const actions = /** @type {HTMLElement} */ (element);
        if (!actions.querySelector(":scope > .settings-save-status")) {
            return;
        }
        placeSaveStatus(actions);
        if (typeof ResizeObserver === "function") {
            new ResizeObserver(() => placeSaveStatus(actions)).observe(actions);
        }
    });
}
