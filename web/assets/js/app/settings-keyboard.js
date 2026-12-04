/**
 * Settings → Keyboard: the capture popover Change opens, and applying a saved list at once.
 *
 * The server renders every row and owns every rule. A pressed key goes to
 * `/settings/keyboard/check`, which says whether the command may take it, what the browser
 * uses it for, and which command it moves from. Save, Remove Key, Reset and Reset All post to
 * `/settings/keyboard/bindings`, which answers with the whole list, and the list carries its
 * bindings so this tab hands them to `app/shortcuts` with no reload.
 *
 * The contract is docs/KEYBOARD_SHORTCUTS.md, "Rebinding".
 */

import {chordFromEvent, setShortcutBindings} from "app/shortcuts";
import {keyCapsElement} from "app/key-caps";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {requestJson} from "app/json-request";
import {csrfToken} from "app/csrf";
import {setInlineStatus} from "app/inline-status";
import {extractErrorMessage} from "app/core";
import {toast} from "app/toast";

const LIST_ID = "keyboard-shortcuts";
const POPOVER_ID = "keyboard-capture";
const CHECK_URL = "/settings/keyboard/check";
const SAVE_URL = "/settings/keyboard/bindings";

/**
 * Binds the Keyboard settings page.
 *
 * @returns {void}
 */
export function initKeyboardSettings() {
    const popover = document.getElementById(POPOVER_ID);
    if (!(popover instanceof HTMLElement)) {
        return;
    }
    const field = /** @type {HTMLElement|null} */ (popover.querySelector("[data-keyboard-capture-field]"));
    const keys = /** @type {HTMLElement|null} */ (popover.querySelector("[data-keyboard-capture-keys]"));
    const label = popover.querySelector("[data-keyboard-capture-label]");
    const save = /** @type {HTMLButtonElement|null} */ (popover.querySelector("[data-keyboard-capture-save]"));
    const refusal = popover.querySelector("[data-keyboard-capture-refusal]");
    const warning = popover.querySelector("[data-keyboard-capture-warning]");
    const moves = popover.querySelector("[data-keyboard-capture-moves]");
    if (!field || !keys || !label || !save) {
        return;
    }

    /** @type {{command: string, anchor: HTMLElement} | null} */
    let current = null;
    /** The checked chord Save would bind, or empty while nothing may be saved. */
    let chord = "";
    /** Bumped by every check and every close, so a late answer is dropped. */
    let checkSeq = 0;
    /** @type {import("app/menu-controller").MenuHandle|null} */
    let layer = null;
    /** @type {(() => void) | null} */
    let untrack = null;
    /** The command whose Change button takes focus once the saved list lands. */
    let focusAfterSave = "";
    let appliedBindings = "";

    /** Hands the list's bindings to the shortcut authority when they changed. */
    function applyBindings() {
        const list = document.getElementById(LIST_ID);
        const json = list?.dataset.keyboardBindings || "";
        if (json === "" || json === appliedBindings) {
            return;
        }
        appliedBindings = json;
        setShortcutBindings(JSON.parse(json));
    }

    /**
     * Shows a chord's key caps in the field, or the waiting text.
     *
     * @param {string[]} caps
     */
    function showKeys(caps) {
        keys.replaceChildren(keyCapsElement(caps, "Waiting for a Key"));
    }

    /**
     * Writes the three status lines.
     *
     * @param {string} refused @param {string} warned @param {string} moved
     */
    function showNotes(refused, warned, moved) {
        setInlineStatus(refusal, refused, {tone: "error"});
        setInlineStatus(warning, warned, {tone: "warning"});
        setInlineStatus(moves, moved);
    }

    /**
     * Opens the popover under a row's Change button.
     *
     * @param {HTMLElement} row
     * @param {HTMLElement} anchor
     */
    function open(row, anchor) {
        if (current) {
            close(false);
        }
        current = {command: row.dataset.keyboardCommand || "", anchor};
        label.textContent = row.dataset.keyboardLabel || "";
        chord = "";
        save.disabled = true;
        showKeys([]);
        showNotes("", "", "");
        popover.hidden = false;
        anchor.setAttribute("aria-expanded", "true");
        // The menu controller closes any other open menu and closes this one on an outside
        // click. Escape cancels the capture, so it is never recorded as a key.
        layer = openMenu({element: popover, anchor, dismiss: () => close(true), close: () => close(false)});
        pinPopoverToAnchor(anchor, popover);
        untrack = trackAnchor(anchor, popover);
        field.focus();
    }

    /** @param {boolean} restoreFocus */
    function close(restoreFocus) {
        if (!current) {
            return;
        }
        const anchor = current.anchor;
        current = null;
        checkSeq++;
        layer?.release();
        layer = null;
        untrack?.();
        untrack = null;
        popover.hidden = true;
        unpinPopover(popover);
        anchor.setAttribute("aria-expanded", "false");
        if (restoreFocus && anchor.isConnected) {
            anchor.focus();
        }
    }

    /**
     * Asks the server what binding the pressed chord would do, and shows the answer.
     *
     * @param {string} pressed
     */
    async function check(pressed) {
        if (!current) {
            return;
        }
        const seq = ++checkSeq;
        chord = "";
        save.disabled = true;
        // The pressed key shows at once, and the server's names for it replace these.
        showKeys(pressed.endsWith("+") ? [...pressed.slice(0, -1).split("+").filter(Boolean), "+"] : pressed.split("+"));
        showNotes("", "", "");
        const query = new URLSearchParams({command: current.command, chord: pressed});
        const result = await requestJson(CHECK_URL + "?" + query.toString());
        if (seq !== checkSeq) {
            return;
        }
        if (!result.ok) {
            showKeys([]);
            showNotes(result.message, "", "");
            return;
        }
        const answer = result.data || {};
        showKeys(Array.isArray(answer.keys) ? answer.keys : []);
        showNotes(String(answer.refusal || ""), String(answer.warning || ""), String(answer.moves || ""));
        chord = answer.refusal ? "" : String(answer.chord || "");
        save.disabled = chord === "";
    }

    /**
     * Posts one change for the open command and swaps the list the server answers with.
     *
     * @param {"assign"|"unbind"} change
     */
    function submit(change) {
        const list = document.getElementById(LIST_ID);
        if (!current || !list || !window.htmx) {
            return;
        }
        focusAfterSave = current.command;
        window.htmx.ajax("POST", SAVE_URL, {
            source: list,
            target: list,
            swap: "outerHTML",
            values: {change, command: current.command, chord, _csrf: csrfToken()},
        });
        close(false);
    }

    field.addEventListener("keydown", function (event) {
        // Tab still moves focus out of the field, and a press another listener took is left.
        if (event.defaultPrevented || event.isComposing || event.key === "Tab") {
            return;
        }
        // The press is the key being recorded, so neither the browser nor app/shortcuts acts on it.
        event.preventDefault();
        event.stopPropagation();
        const pressed = event.repeat ? "" : chordFromEvent(event);
        if (pressed !== "") {
            void check(pressed);
        }
    });

    popover.addEventListener("click", function (event) {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-keyboard-capture-save]")) {
            submit("assign");
        } else if (target?.closest("[data-keyboard-capture-unbind]")) {
            submit("unbind");
        } else if (target?.closest("[data-keyboard-capture-cancel]")) {
            close(true);
        }
    });

    document.addEventListener("click", function (event) {
        const button = event.target instanceof Element ? event.target.closest("[data-keyboard-change]") : null;
        const row = button?.closest("[data-keyboard-command]");
        if (button instanceof HTMLElement && row instanceof HTMLElement) {
            open(row, button);
        }
    });

    document.addEventListener("htmx:afterSettle", function () {
        applyBindings();
        if (focusAfterSave === "") {
            return;
        }
        const button = document.querySelector(`[data-keyboard-command="${CSS.escape(focusAfterSave)}"] [data-keyboard-change]`);
        focusAfterSave = "";
        if (button instanceof HTMLElement) {
            button.focus();
        }
    });

    // A refused or failed save leaves the list as it was and says why.
    document.addEventListener("htmx:responseError", function (event) {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (!String(detail?.pathInfo?.requestPath || "").startsWith(SAVE_URL)) {
            return;
        }
        focusAfterSave = "";
        let payload = null;
        try {
            payload = JSON.parse(String(detail?.xhr?.responseText || ""));
        } catch {
            payload = null;
        }
        toast.error(extractErrorMessage(payload, "The keyboard shortcuts could not be saved."));
    });

    applyBindings();
}
