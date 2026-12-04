/**
 * The suggested value a settings field offers and never applies by itself.
 *
 * A few settings have a value most libraries want that no default can carry, because
 * shipping it would change what the library holds without being asked. Files to skip is the
 * case this exists for: the app indexes every file it finds, which is its contract, so the
 * list that leaves the junk beside the media out is one click rather than one default.
 *
 * A field opts in with `data-suggested-value`, and a button opts in with
 * `data-apply-suggestions`. The button fills every opted-in field in its own settings
 * section, or in its own value column on a page not yet on the settings shell, which is
 * how one click covers a group of fields whose values belong together.
 *
 * It writes to the inputs and stops. The form is left dirty, Save lights up, Reset undoes it,
 * and nothing is stored until the user saves, which is what "suggested" has to mean for a
 * setting that decides which files exist in the library.
 */

import {toast} from "app/toast";
import {getTokenField} from "app/token-field";

/** Marks a button as already wired, so a re-render cannot stack listeners on one. */
const UPGRADED = "suggestionsReady";

/**
 * The token field built into this element, or null for a plain input.
 * @param {Element} el
 */
function tokenFieldOf(el) {
    return el instanceof HTMLElement && el.hasAttribute("data-token-field") && el.id !== "" ? getTokenField(el.id) : null;
}

/** @param {string} raw @returns {string[]} */
function listOf(raw) {
    return raw.split(",").map((part) => part.trim()).filter((part) => part !== "");
}

/**
 * Whether a suggested field already holds its suggestion. A token field compares its values,
 * because its own spelling of the list may differ from the attribute's.
 * @param {Element} el
 * @returns {boolean}
 */
function holdsSuggestion(el) {
    const suggested = String(/** @type {HTMLElement} */ (el).dataset.suggestedValue || "");
    const field = tokenFieldOf(el);
    if (field) {
        const want = listOf(suggested).map((value) => value.toLowerCase());
        const have = field.getValues().map((value) => value.toLowerCase());
        return want.length === have.length && want.every((value, index) => value === have[index]);
    }
    return /** @type {HTMLInputElement | HTMLTextAreaElement} */ (el).value === suggested;
}

/**
 * Fills every suggested field inside `scope` and tells the form they changed.
 *
 * The events bubble, because the settings form listens at the form for `input` and `change`
 * to decide whether Save and Reset are enabled. A value set through the DOM fires neither on
 * its own, and neither does a token field's `setValues()`, so a filled field would look
 * unedited and the user could not save it.
 *
 * @param {ParentNode} scope
 * @returns {number} how many fields were filled
 */
export function applySuggestionsIn(scope) {
    const fields = Array.from(scope.querySelectorAll("[data-suggested-value]"));
    fields.forEach((el) => {
        const suggested = String(/** @type {HTMLElement} */ (el).dataset.suggestedValue || "");
        const tokens = tokenFieldOf(el);
        if (tokens) {
            tokens.setValues(listOf(suggested));
        } else {
            const field = /** @type {HTMLInputElement | HTMLTextAreaElement} */ (el);
            field.value = suggested;
        }
        el.dispatchEvent(new Event("input", {bubbles: true}));
        el.dispatchEvent(new Event("change", {bubbles: true}));
    });

    return fields.length;
}

/**
 * Wires every `[data-apply-suggestions]` button under `root` that is not wired yet.
 *
 * @param {ParentNode} [root]
 */
export function initSettingsSuggestions(root) {
    const scope = root || document;
    scope.querySelectorAll("[data-apply-suggestions]").forEach((el) => {
        const button = /** @type {HTMLButtonElement} */ (el);
        if (button.dataset[UPGRADED] === "1") {
            return;
        }
        button.dataset[UPGRADED] = "1";

        button.addEventListener("click", () => {
            // The section is the unit, so the fields a suggestion covers are the ones
            // rendered around it rather than a selector this module has to know the page's
            // markup for.
            const scopeOfButton = button.closest(".settings-section, .settings-row-value") || document;
            const fields = Array.from(scopeOfButton.querySelectorAll("[data-suggested-value]"));
            const alreadyCurrent = fields.length > 0 && fields.every(holdsSuggestion);
            applySuggestionsIn(scopeOfButton);

            const message = alreadyCurrent
                ? button.dataset.suggestionCurrentMessage
                : button.dataset.suggestionAppliedMessage;
            if (message) {
                (alreadyCurrent ? toast.info : toast.success)(message, {anchor: button});
            }
        });
    });
}
