/**
 * The fold of an option list that `App\Web\Presenters\OptionLines` draws.
 *
 * A list of more than three options shows its first lines and a button that opens the rest.
 * The list stays open until the page reloads, so the button leaves once it is used, and
 * focus moves to the first name it showed. Hover never opens it, because the rows below
 * would move under the pointer.
 */

import {registerActions} from "app/actions";

const LIST_SELECTOR = ".option-lines";
const LINE_SELECTOR = ".option-lines__line";
const MORE_SELECTOR = ".option-lines__more";

registerActions({
    "option-lines.open": (element) => {
        const list = element.closest(LIST_SELECTOR);
        if (list instanceof HTMLElement) {
            openOptionLines(list, true);
        }
    },
});

/**
 * Shows every folded line of each option list in `root`, or of `root` itself when it is
 * one, and removes the button that opened them.
 *
 * @param {Element} root A list, or an element that holds lists, such as a settings row.
 * @param {boolean} [focus] Move focus to the first name this showed.
 * @returns {void}
 */
export function openOptionLines(root, focus = false) {
    const lists = root.matches(LIST_SELECTOR) ? [root] : Array.from(root.querySelectorAll(LIST_SELECTOR));
    lists.forEach((list) => {
        const folded = Array.from(list.querySelectorAll(`${LINE_SELECTOR}[hidden]`));
        folded.forEach((line) => line.removeAttribute("hidden"));
        list.querySelector(MORE_SELECTOR)?.remove();

        // The name leads the line, so a screen reader that follows focus starts there.
        const first = folded[0]?.querySelector(".option-name");
        if (focus && first instanceof HTMLElement) {
            first.tabIndex = -1;
            first.focus();
        }
    });
}
