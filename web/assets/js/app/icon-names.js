/**
 * The names of the links that show only their icon on a narrow window, which are the settings
 * menu's pages and Setup's steps. It exports `initIconNames`.
 *
 * A link carries its name in `data-icon-name` and its accessible name in `aria-label`. Below
 * 960px, where the stylesheet hides the link's text, the name becomes the link's tooltip, which
 * app/tooltip shows on hover and on keyboard focus. An element inside with `data-icon-state`
 * adds its text to both, because it is hidden with the name.
 */

/** The width below which the stylesheets show only the icons. */
const ICONS_ONLY = "(width < 960px)";

/** Names the links now and whenever the window crosses the width. */
export function initIconNames() {
    const iconsOnly = window.matchMedia?.(ICONS_ONLY);
    if (!iconsOnly || document.querySelector("[data-icon-name]") === null) {
        return;
    }
    const apply = () => {
        document.querySelectorAll("[data-icon-name]").forEach((element) => {
            const link = /** @type {HTMLElement} */ (element);
            const state = link.querySelector("[data-icon-state]")?.textContent?.trim() || "";
            const name = state === "" ? link.dataset.iconName || "" : `${link.dataset.iconName}: ${state}`;
            if (iconsOnly.matches) {
                link.dataset.tooltip = name;
            } else {
                delete link.dataset.tooltip;
            }
            if (state !== "" && iconsOnly.matches) {
                link.setAttribute("aria-label", name);
            } else if (state !== "") {
                link.removeAttribute("aria-label");
            }
        });
    };

    apply();
    iconsOnly.addEventListener("change", apply);
}
