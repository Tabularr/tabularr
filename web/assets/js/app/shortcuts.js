/**
 * The one authority for keyboard shortcuts, which runs the command a pressed chord is bound to.
 *
 * The server owns the catalog of commands and their keys, `App\Web\Config\KeyboardShortcut`,
 * and the layout delivers the effective bindings, which main.js hands to
 * {@link installShortcuts}. A module never listens for a shortcut itself. It registers a
 * handler for a command id with {@link registerShortcut}, and the key that runs it is
 * whatever the person bound on Settings → Keyboard.
 *
 * One `window` listener in the bubble phase reads every press after the page has, so a
 * control that handles a key and calls `preventDefault()` keeps it, as the Alt and arrow keys
 * on a Tracks Preset Builder rank handle do. `tests/js/shortcut-ownership-contract.test.js`
 * keeps the catalog and the handlers in step, and refuses a new page-wide `keydown` listener.
 * The design is docs/KEYBOARD_SHORTCUTS.md.
 */

import {hasOpenSurface} from "app/escape-layers";
import {commandKey} from "app/key-caps";

/**
 * @typedef {object} ShortcutHandler
 * @property {(event: KeyboardEvent) => boolean} run acts on the press and answers whether it
 *     did; only then is the browser's own action for the key prevented
 * @property {boolean} [whileEditing] runs while the caret is in a field, for a command that
 *     types nothing, such as New Window
 * @property {boolean} [overSurfaces] runs while a dialog, popover or menu is open
 * @property {boolean} [repeat] runs again for each repeat of a held key
 */

/** What owns the keystroke when focus is inside it. */
const EDITABLE = "input, textarea, select, [contenteditable]";

/** The keys that only modify another key, which are never a chord on their own. */
const MODIFIER_KEYS = new Set(["Control", "Alt", "AltGraph", "Shift", "Meta", "OS", "CapsLock", "Dead", "Process", "Unidentified"]);

/** A key that types a character other than a letter or a digit. */
const PUNCTUATION = /^[^\p{L}\p{N}\s]$/u;

/** The physical letter keys, whose `KeyboardEvent.code` names the Latin letter printed on them. */
const LETTER_CODE = /^Key([A-Z])$/;

/** The physical key of a letter or a digit. */
const LETTER_OR_DIGIT_CODE = /^(?:Key|Digit)([A-Z0-9])$/;

/** A letter outside A to Z, which a non-Latin layout types on a letter key. */
const NON_LATIN_LETTER = /^(?![A-Za-z])\p{L}$/u;

/** @type {Map<string, string[]>} The command ids each chord runs, from the bindings. */
let commandsByChord = new Map();

/** @type {Map<string, string[]>} The chords bound to each command id, from the bindings. */
let chordsByCommand = new Map();

/** @type {Map<string, Map<string, ShortcutHandler>>} The handlers per command id, by owner. */
const handlers = new Map();

/** @type {WeakSet<Window>} The windows already listened to. */
const listening = new WeakSet();

/** The chord whose last press ran a command, whose repeats are spent while it is held. */
let heldChord = "";

/**
 * Applies the bindings and starts listening on `doc`'s window.
 *
 * @param {Record<string, string[]>} bindings the chords per command id, from
 *     `window.mediaUiBootstrap.keyboardShortcuts`
 * @param {Document} [doc]
 */
export function installShortcuts(bindings, doc = document) {
    setShortcutBindings(bindings);
    const view = doc.defaultView;
    if (!view || listening.has(view)) {
        return;
    }
    listening.add(view);
    view.addEventListener("keydown", (event) => onKeydown(event, doc));
}

/**
 * Replaces the bindings, as a save on Settings → Keyboard does.
 *
 * @param {Record<string, string[]>} bindings
 */
export function setShortcutBindings(bindings) {
    /** @type {Map<string, string[]>} */
    const next = new Map();
    /** @type {Map<string, string[]>} */
    const byCommand = new Map();
    Object.entries(bindings || {}).forEach(([id, chords]) => {
        const list = (Array.isArray(chords) ? chords : []).filter((chord) => typeof chord === "string");
        byCommand.set(id, list);
        list.forEach((chord) => {
            const ids = next.get(chord) || [];
            ids.push(id);
            next.set(chord, ids);
        });
    });
    commandsByChord = next;
    chordsByCommand = byCommand;
}

/**
 * The chords bound to a command, in the order Settings → Keyboard lists them.
 *
 * @param {string} id a command id from the catalog
 * @returns {string[]} none when the command has no key
 */
export function shortcutChords(id) {
    return [...(chordsByCommand.get(id) || [])];
}

/**
 * Registers what a command does.
 *
 * Handlers run newest first, so a page's handler runs before an app-wide one for the same
 * command. A second registration under the same owner replaces the first and moves it to the
 * front, so an init that runs again registers once.
 *
 * @param {string} id a command id from the catalog, such as `files.copy`
 * @param {string} owner the registering module's name
 * @param {ShortcutHandler} handler
 */
export function registerShortcut(id, owner, handler) {
    const owners = handlers.get(id) || new Map();
    owners.delete(owner);
    owners.set(owner, handler);
    handlers.set(id, owners);
}

/** Every command id with a handler, for the diagnostics handle and a test. @returns {string[]} */
export function registeredShortcutIds() {
    return Array.from(handlers.keys()).sort();
}

/**
 * The chord a key event spells, or "" for a modifier pressed alone.
 *
 * `App\Web\Config\KeyboardChord` defines the spelling. Cmd reads as Ctrl on a Mac. Elsewhere
 * the Windows or Super key belongs to the system, so a press holding it spells no chord. AltGr,
 * which Windows reports as Ctrl and Alt together, reads as neither, because it types a
 * character. A non-Latin layout types its own letter on a letter key, so with Ctrl or Alt the
 * chord takes the Latin letter of the physical key, as Ctrl+C copies on a Russian keyboard.
 * Option on a Mac types another character on most keys, such as a not sign on L, or waits for the
 * next key, as on U, so with it a letter or a digit is read from the physical key as well.
 *
 * @param {KeyboardEvent} event
 * @returns {string}
 */
export function chordFromEvent(event) {
    const altGraph = typeof event.getModifierState === "function" && event.getModifierState("AltGraph");
    const ctrl = (event.ctrlKey || event.metaKey) && !altGraph;
    const alt = event.altKey && !altGraph;
    const raw = (alt && commandKey() === "Cmd" ? keyUnderOption(event) : "") || String(event.key || "");
    if (raw === "" || MODIFIER_KEYS.has(raw)) {
        return "";
    }
    if (event.metaKey && commandKey() !== "Cmd") {
        return "";
    }

    let key = raw;
    if (raw === " ") {
        key = "Space";
    } else if (raw.length === 1 && /\p{L}/u.test(raw)) {
        const physical = LETTER_CODE.exec(String(event.code || ""));
        key = (ctrl || alt) && physical !== null && NON_LATIN_LETTER.test(raw) ? physical[1] : raw.toUpperCase();
    }

    const parts = [];
    if (ctrl) {
        parts.push("Ctrl");
    }
    if (alt) {
        parts.push("Alt");
    }
    if (event.shiftKey && !PUNCTUATION.test(key)) {
        parts.push("Shift");
    }
    parts.push(key);

    return parts.join("+");
}

/**
 * The letter, the digit, or the space a press with Option spells on a Mac, or "" for another key.
 *
 * @param {KeyboardEvent} event
 * @returns {string}
 */
function keyUnderOption(event) {
    const code = String(event.code || "");
    if (code === "Space") {
        return " ";
    }

    return /^[a-z0-9]$/i.test(String(event.key || "")) ? "" : LETTER_OR_DIGIT_CODE.exec(code)?.[1] ?? "";
}

/**
 * Says whether the caret sits somewhere that owns the keystroke.
 *
 * `isContentEditable` is checked as well as the selector, because an element that inherits
 * editing from an ancestor has no attribute of its own to match.
 *
 * @param {Document} [doc]
 * @returns {boolean}
 */
export function isEditing(doc = document) {
    return isEditable(doc.activeElement);
}

/**
 * Says whether an element takes typed text.
 *
 * @param {EventTarget|null} target
 * @returns {boolean}
 */
function isEditable(target) {
    if (!(target instanceof Element)) {
        return false;
    }

    return /** @type {HTMLElement} */ (target).isContentEditable === true || target.closest(EDITABLE) !== null;
}

/** Clears the bindings and the handlers between tests. The app does not call it. */
export function resetShortcutsForTests() {
    commandsByChord = new Map();
    chordsByCommand = new Map();
    heldChord = "";
    handlers.clear();
}

/**
 * Runs the first handler that acts on the press.
 *
 * The repeats of a held key whose first press ran a command are spent rather than left to the
 * browser, so the desktop app's own Ctrl+N never opens a window for each repeat.
 *
 * @param {KeyboardEvent} event
 * @param {Document} doc
 */
function onKeydown(event, doc) {
    if (event.defaultPrevented || event.isComposing) {
        return;
    }
    const chord = chordFromEvent(event);
    if (!event.repeat) {
        heldChord = "";
    }
    const ids = commandsByChord.get(chord);
    if (!ids) {
        return;
    }

    const editing = isEditing(doc) || isEditable(event.target);
    const surface = hasOpenSurface();
    for (const id of ids) {
        const owners = Array.from(handlers.get(id)?.values() || []).reverse();
        for (const handler of owners) {
            if ((event.repeat && !handler.repeat)
                || (editing && !handler.whileEditing)
                || (surface && !handler.overSurfaces)) {
                continue;
            }
            if (handler.run(event) === true) {
                event.preventDefault();
                heldChord = chord;
                return;
            }
        }
    }
    if (event.repeat && chord === heldChord) {
        event.preventDefault();
    }
}
