/**
 * The "Show Advanced" switch on the settings pages, which flips one attribute and persists
 * one key.
 *
 * The switch hides every row SettingsRegistry flags as advanced. One rule in settings.css
 * does the hiding, keyed on `data-hide-advanced` on the page's `.settings-page` wrapper, and
 * this module toggles that attribute and remembers the choice.
 *
 * Nothing here removes a row from the DOM. The rows live inside the page's own form and keep
 * posting whether or not they are visible, because a control that posts only what it drew
 * deletes the stored value of a hidden key on the next save. Hiding is a CSS concern and the
 * payload is not.
 *
 * It is a module rather than three htmx attributes. The switch sits inside the page form and
 * has no `name`, because a named input would join the save payload and the Reset baseline's
 * dirty tracking and Save would light up for looking at a page, and a nested `<form>` is
 * invalid HTML inside one. The remaining htmx option was `hx-post` with `hx-vals` and
 * `hx-params="none"` to keep htmx from including the enclosing form on a non-GET, and in
 * htmx 2.0.10 `hx-params` filters the merged `hx-vals` as well, measured against this page:
 * the save answered 400 for a missing key with the filter on and 200 with it off. Without
 * the filter the request carries the whole settings form and two `_csrf` fields, so the
 * payload depends on which page the switch is on. `postForm()` in app/csrf sends the four
 * fields and the token from any page, with nothing implicit.
 */

import {postForm} from "app/csrf";
import {toast} from "app/toast";

/** The checkbox's id, which is also how the view finds it. Keep the two in step. */
const TOGGLE_ID = "show-advanced-toggle";

/** The registry key holding the switch's state. It is not a SettingsPage key. */
const STATE_KEY = "ui.show_advanced_settings";

/**
 * Binds the Show Advanced switch on a settings page that has one.
 *
 * It does nothing on a page with no advanced row, because the view renders no toggle there,
 * so a page that loses its last advanced key needs no change here.
 *
 * @returns {void}
 */
export function initAdvancedSettingsToggle() {
    const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById(TOGGLE_ID));
    if (!toggle) {
        return;
    }

    const page = toggle.closest(".settings-page");
    if (!page) {
        return;
    }

    toggle.addEventListener("change", function () {
        const shown = toggle.checked;

        // The rows appear first, because the switch moving is the confirmation and the rows
        // do not wait on a round trip.
        page.toggleAttribute("data-hide-advanced", !shown);

        postForm("/settings/save", {
            key: STATE_KEY,
            value: shown ? "1" : "0",
            value_type: "bool",
            category: "ui",
        }).then(function (response) {
            if (response.ok) {
                return;
            }
            // Put the page back the way it is stored, or it claims a preference the next
            // page load will not honor.
            toggle.checked = !shown;
            page.toggleAttribute("data-hide-advanced", shown);
            toast.error("The Show Advanced switch could not be saved.");
        }).catch(function () {
            toggle.checked = !shown;
            page.toggleAttribute("data-hide-advanced", shown);
            toast.error("The Show Advanced switch could not be saved.");
        });
    });
}
