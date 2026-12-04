/**
 * The spinner a script builds.
 *
 * The twin of App\Web\Presenters\Spinner, so a spinner built here has the same markup as one
 * a view renders: the busy icon with `fa-spin` and `.spinner`.
 */
import {iconHtml} from "app/icons";

/** The logo's grid has nine cells, three rows of three. */
const LOGO_CELLS = 9;

/**
 * The turning busy icon, hidden from assistive technology, because the text beside it says
 * what is busy. The large one, which leads the title of a busy whole panel, is the logo's grid with
 * its gold cell walking the edge.
 *
 * @param {{large?: boolean, extra?: string}} [options] The whole-panel size, and further
 *     classes such as a hook.
 * @returns {string}
 */
export function spinnerHtml({large = false, extra = ""} = {}) {
    const more = extra === "" ? "" : " " + extra;
    if (large) {
        return `<span class="spinner spinner--lg${more}" aria-hidden="true">`
            + '<span class="spinner__cell"></span>'.repeat(LOGO_CELLS)
            + "</span>";
    }
    return iconHtml("busy-spinner", "fa-spin spinner" + more);
}
