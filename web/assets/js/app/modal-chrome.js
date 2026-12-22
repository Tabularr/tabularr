/**
 * The title, the help button and the close button of a dialog a script builds.
 *
 * The twin of App\Web\Presenters\ModalChrome, so a dialog built here shows the same title,
 * help button and close button as one a view renders. The header around them is a plain
 * `.modal-header` in the caller's markup.
 */
import {escapeHtml} from "app/core";
import {helpButtonHtml} from "app/help-topics";
import {iconHtml} from "app/icons";

/**
 * The dialog's title, an `h2.modal-title` with an optional icon before its words.
 *
 * @param {string} text The title, escaped here.
 * @param {{icon?: string, id?: string, extra?: string, tooltip?: string}} [options] An icon key from
 *     app/icons, the id `aria-labelledby` names, further classes such as
 *     `modal-title--sm` or a hook, and the tooltip of a title a narrow dialog can cut, such as
 *     a file name, which makes the title a Tab stop so the keyboard shows it too.
 * @returns {string}
 */
export function modalTitleHtml(text, {icon = "", id = "", extra = "", tooltip = ""} = {}) {
    return `<h2 class="modal-title${extra === "" ? "" : " " + escapeHtml(extra)}"`
        + (id === "" ? "" : ` id="${escapeHtml(id)}"`)
        + (tooltip === "" ? "" : ` tabindex="0" data-tooltip="${escapeHtml(tooltip)}"`) + ">"
        + (icon === "" ? "" : iconHtml(icon))
        + escapeHtml(text)
        + "</h2>";
}

/**
 * The close button, a ghost icon button with the app's close icon.
 *
 * @param {{label?: string, extra?: string, action?: string}} [options] The accessible name,
 *     further classes a script finds the button by, and the `data-action` that closes the
 *     dialog.
 * @returns {string}
 */
export function modalCloseHtml({label = "Close", extra = "", action = ""} = {}) {
    return `<button type="button" class="modal-close${extra === "" ? "" : " " + escapeHtml(extra)}"`
        + ` aria-label="${escapeHtml(label)}"${action === "" ? "" : ` data-action="${escapeHtml(action)}"`}>${iconHtml("close")}</button>`;
}

/**
 * The help button, left of the close button, for a dialog some shipped page claims.
 *
 * @param {string} id the dialog's id, a value of `App\Web\Help\HelpDialog`, such as `directory-picker`
 * @returns {string} "" when no page claims the dialog
 */
export function modalHelpHtml(id) {
    return helpButtonHtml(`dialog:${id}`);
}
