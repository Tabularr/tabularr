/**
 * The keys of the preset builders: Save, `builder.save`, and Save & Close, `builder.save-close`,
 * in the column, filter, style and tracks preset builders.
 *
 * A key acts on the builder in front, which holds the topmost open surface, or on the one
 * builder shown when no surface is open. It clicks the builder's own button, so a key runs
 * what a click runs, and a button the commit gate holds holds its key too. A builder root
 * carries `data-builder-keys`, and its two buttons carry `data-builder-command`.
 *
 * Each button's tooltip ends with the key bound to it, read when the tooltip opens, so a key
 * rebound on Settings → Keyboard reads right at once.
 */

import {refreshCommit} from "app/dialog-commit";
import {topSurfaceElement} from "app/escape-layers";
import {chordText, namedChord} from "app/key-caps";
import {registerShortcut, shortcutChords} from "app/shortcuts";

const ROOT = "[data-builder-keys]";

/** The command each button runs, by its `data-builder-command`. */
const COMMANDS = Object.freeze({"save": "builder.save", "save-close": "builder.save-close"});

/**
 * Whether an element is drawn, which a builder view that is switched away is not.
 *
 * @param {Element} element
 * @returns {boolean}
 */
function isShown(element) {
    if (element.closest("[hidden]") !== null) {
        return false;
    }
    return typeof element.checkVisibility !== "function" || element.checkVisibility();
}

/**
 * The builder a key acts on, or null when none is in front.
 *
 * A surface open over a builder, such as a confirm dialog, is in front of it, so a key does
 * nothing then. A menu or popover inside the builder keeps the builder in front.
 *
 * @param {Document} [doc]
 * @returns {HTMLElement|null}
 */
export function frontBuilder(doc = document) {
    const top = topSurfaceElement();
    const candidates = top
        ? [top.closest(ROOT), top.querySelector(ROOT)]
        : Array.from(doc.querySelectorAll(ROOT));

    return /** @type {HTMLElement|null} */ (candidates.find((root) => root instanceof HTMLElement && isShown(root)) ?? null);
}

/**
 * Clicks a button of the builder in front.
 *
 * Any key that reaches a builder counts as handled, so Ctrl+S never opens the browser's own
 * Save Page while a builder is in front, even with nothing to save.
 *
 * @param {string} command a `data-builder-command` value
 * @returns {boolean} whether a builder was in front
 */
function pressBuilderButton(command) {
    const root = frontBuilder();
    if (!root) {
        return false;
    }
    // An edit typed a moment ago may still wait for the gate's next reading.
    refreshCommit(root);
    const button = Array.from(root.querySelectorAll(`[data-builder-command="${command}"]`))
        .find((candidate) => candidate instanceof HTMLButtonElement && isShown(candidate));
    if (button instanceof HTMLButtonElement && !button.disabled) {
        button.click();
    }
    return true;
}

/**
 * Ends a builder button's tooltip with the key bound to its command.
 *
 * @param {Event} event a hover or a focus
 */
function labelKey(event) {
    const button = event.target instanceof Element ? event.target.closest("[data-builder-command]") : null;
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const command = COMMANDS[/** @type {keyof typeof COMMANDS} */ (String(button.dataset.builderCommand || ""))];
    if (!command) {
        return;
    }
    const base = button.dataset.tooltipBase ?? String(button.dataset.tooltip || "");
    button.dataset.tooltipBase = base;
    const chord = namedChord(shortcutChords(command));
    button.dataset.tooltip = chord ? `${base} ${chordText(chord)}` : base;
}

// A key works while the caret is in a field, such as the preset name, and over the builder,
// which is itself a surface.
registerShortcut("builder.save", "builder-keys", {
    run: () => pressBuilderButton("save"),
    whileEditing: true,
    overSurfaces: true,
});
registerShortcut("builder.save-close", "builder-keys", {
    run: () => pressBuilderButton("save-close"),
    whileEditing: true,
    overSurfaces: true,
});

// Capture runs before app/tooltip reads the text on the same hover or focus.
document.addEventListener("mouseover", labelKey, true);
document.addEventListener("focusin", labelKey, true);
