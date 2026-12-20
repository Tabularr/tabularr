/**
 * How a chord reads to a person, as key caps or as text, such as `Ctrl` + `Page Down`.
 *
 * It is the browser's half of `App\Web\Config\KeyboardChord::keys()` and `display()` and of the
 * `App\Web\Presenters\KeyCaps` presenter. `KeyboardChordTest` holds {@link KEY_LABELS} equal to
 * the server's own list, so a key reads the same in a menu as on Settings → Keyboard. The list
 * leaves out Escape, which is never a chord and which only `app/escape-layers` may name.
 */

/** The keys a Mac or its browsers keep when Cmd is held, which `KeyboardChordTest` holds equal to `App\Web\Config\CommandKey`. */
export const KEPT_BY_A_MAC = Object.freeze(["Space", "`", "Q", "H", "M", "PageUp", "PageDown"]);

/**
 * The key a person holds for a command, `Cmd` on a Mac and `Ctrl` everywhere else.
 *
 * `App\Web\Config\CommandKey` decides it for the page from the browser's computer, and the
 * layout writes it on the root element, so a text drawn here names the same key as one the
 * server drew. A script that names the key in a text calls this and never writes the key itself.
 *
 * @param {Document} [doc]
 * @returns {"Ctrl"|"Cmd"}
 */
export function commandKey(doc = document) {
    return doc.documentElement.dataset.commandKey === "Cmd" ? "Cmd" : "Ctrl";
}

/**
 * The key {@link commandKey} names, as `aria-keyshortcuts` spells it.
 *
 * @returns {"Control"|"Meta"}
 */
export function ariaCommandKey() {
    return commandKey() === "Cmd" ? "Meta" : "Control";
}

/**
 * Says whether a press or a click holds the key {@link commandKey} names. Ctrl counts on a Mac too,
 * and the Windows or Super key never counts, because it belongs to the system.
 *
 * @param {KeyboardEvent|MouseEvent} event
 * @returns {boolean}
 */
export function commandHeld(event) {
    return event.ctrlKey || (event.metaKey && commandKey() === "Cmd");
}

/** @type {Readonly<Record<string, string>>} The key caps whose label differs from the key's name. */
export const KEY_LABELS = Object.freeze({
    "ArrowUp": "Up",
    "ArrowDown": "Down",
    "ArrowLeft": "Left",
    "ArrowRight": "Right",
    "Delete": "Del",
    "Insert": "Ins",
    "PageUp": "Page Up",
    "PageDown": "Page Down",
    "ContextMenu": "Menu",
});

/**
 * The key caps of a chord in its one spelling, in order, with the command key of this computer.
 *
 * @param {string} chord such as `Ctrl+PageDown`, or `Ctrl++` for the plus key
 * @returns {string[]}
 */
export function chordKeys(chord) {
    if (chord === "+") {
        return ["+"];
    }
    const parts = chord.endsWith("++") ? [...chord.slice(0, -2).split("+"), "+"] : chord.split("+");

    const ctrl = KEPT_BY_A_MAC.includes(String(parts.at(-1))) ? "Ctrl" : commandKey();

    return parts.map((part) => (part === "Ctrl" ? ctrl : KEY_LABELS[part] ?? part));
}

/**
 * A chord written out for a sentence or a menu, such as `Ctrl+Page Down`.
 *
 * @param {string} chord
 * @returns {string}
 */
export function chordText(chord) {
    return chordKeys(chord).join("+");
}

/**
 * The key caps of one chord, given as its caps, or `none` when there are none.
 *
 * @param {string[]} caps the caps {@link chordKeys} returns
 * @param {string} [none] the text for no key
 * @param {Document} [doc]
 * @returns {HTMLElement} a `.key-caps` span
 */
export function keyCapsElement(caps, none = "No Key", doc = document) {
    const list = doc.createElement("span");
    list.className = "key-caps";
    if (caps.length === 0) {
        const empty = doc.createElement("span");
        empty.className = "key-caps-none";
        empty.textContent = none;
        list.append(empty);

        return list;
    }
    const chord = doc.createElement("span");
    chord.className = "key-caps-chord";
    caps.forEach((cap, index) => {
        if (index > 0) {
            const plus = doc.createElement("span");
            plus.className = "key-caps-plus";
            plus.setAttribute("aria-hidden", "true");
            plus.textContent = "+";
            chord.append(plus);
        }
        const kbd = doc.createElement("kbd");
        kbd.className = "key-caps-key";
        kbd.textContent = cap;
        chord.append(kbd);
    });
    list.append(chord);

    return list;
}
