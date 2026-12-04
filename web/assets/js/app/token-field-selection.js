/**
 * Selection and the clipboard for one token field.
 *
 * Ctrl+A in an empty input and Shift+Arrow select a range of tokens, Backspace or Delete
 * removes it, and copy or cut writes it as a comma list in field order. The field decides
 * whether a token copies its stored value or its shown name.
 */
import {pushLayer} from "app/escape-layers";

/**
 * @typedef {Object} TokenFieldSelectionContext
 * @property {HTMLElement} host
 * @property {HTMLInputElement} text
 * @property {() => string[]} values
 * @property {(next: string[]) => void} commit
 * @property {(value: string) => string} copyValue
 * @property {() => void} closeMenu
 */

/**
 * Installs range selection and native copy and cut handlers for one token field.
 * @param {TokenFieldSelectionContext} context
 * @returns {{clear: () => void, refresh: () => void, destroy: () => void}}
 */
export function installTokenFieldSelection(context) {
    const {host, text} = context;
    let anchor = -1;
    let cursor = -1;
    /** @type {Range | null} */
    let nativeRange = null;
    /** @type {import("app/escape-layers").EscapeLayer | null} */
    let layer = null;

    const chips = () => [...host.querySelectorAll(":scope > .token-field-token:not([data-token-field-fixed])")];
    const selected = () => chips().filter((chip) => chip.classList.contains("is-selected"));

    const clearNativeRange = () => {
        const selection = document.getSelection();
        if (nativeRange && selection?.rangeCount && selection.getRangeAt(0) === nativeRange) {
            selection.removeAllRanges();
        }
        nativeRange = null;
    };

    const clear = () => {
        clearNativeRange();
        chips().forEach((chip) => chip.classList.remove("is-selected"));
        anchor = -1;
        cursor = -1;
        layer?.release();
        layer = null;
    };

    const paint = () => {
        const low = Math.min(anchor, cursor);
        const high = Math.max(anchor, cursor);
        chips().forEach((chip, index) => chip.classList.toggle("is-selected", index >= low && index < high));
        if (low === high) {
            clearNativeRange();
            layer?.release();
            layer = null;
            return;
        }
        const all = chips();
        const first = all[low]?.querySelector(".token-field-label");
        const last = all[high - 1]?.querySelector(".token-field-label");
        if (first && last) {
            nativeRange = document.createRange();
            nativeRange.setStart(first, 0);
            nativeRange.setEnd(last, last.childNodes.length);
            const selection = document.getSelection();
            selection?.removeAllRanges();
            selection?.addRange(nativeRange);
        }
        context.closeMenu();
        layer ??= pushLayer({element: host, dismiss: clear});
    };

    /** @param {Element[]} tokens */
    const remove = (tokens) => {
        const removed = new Set(tokens.map((chip) => /** @type {HTMLElement} */ (chip).dataset.value));
        clear();
        context.commit(context.values().filter((value) => !removed.has(value)));
        text.focus();
    };

    /** @param {KeyboardEvent} event */
    const onKeydown = (event) => {
        const all = chips();
        const index = all.indexOf(/** @type {Element} */ (event.target));
        if (event.target !== text && index < 0) {
            return;
        }
        const command = (event.ctrlKey || event.metaKey) && !event.altKey;
        if (command && event.key.toLowerCase() === "a" && event.target === text) {
            if (text.value !== "" || selected().length > 0 || all.length === 0) {
                clear();
                return;
            }
            event.preventDefault();
            anchor = 0;
            cursor = all.length;
            paint();
            return;
        }
        if (event.shiftKey && !command && !event.altKey && ["ArrowLeft", "ArrowRight"].includes(event.key)) {
            const step = event.key === "ArrowLeft" ? -1 : 1;
            if (event.target === text && cursor < 0 && (step > 0 || text.selectionStart !== 0 || text.selectionEnd !== 0)) {
                return;
            }
            event.preventDefault();
            if (anchor < 0) {
                anchor = index < 0 ? all.length : index + (step < 0 ? 1 : 0);
                cursor = anchor;
            }
            cursor = Math.max(0, Math.min(all.length, cursor + step));
            paint();
            return;
        }
        if (["Backspace", "Delete"].includes(event.key) && selected().length > 0) {
            event.preventDefault();
            remove(selected());
            return;
        }
        if (!command && !event.altKey && (event.key.length === 1 || ["ArrowLeft", "ArrowRight"].includes(event.key))) {
            clear();
        }
    };

    /** @param {ClipboardEvent} event */
    const onClipboard = (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target !== text) {
            return;
        }
        if (target === text && text.selectionStart !== text.selectionEnd) {
            return;
        }
        const selection = document.getSelection();
        let tokens = selected();
        if (selection && !selection.isCollapsed) {
            tokens = chips().filter((chip) => {
                const label = chip.querySelector(".token-field-label");
                return label && Array.from({length: selection.rangeCount}, (_, index) => selection.getRangeAt(index))
                    .some((range) => range.intersectsNode(label));
            });
        } else if (tokens.length === 0) {
            tokens = chips().filter((chip) => chip === document.activeElement);
        }
        if (tokens.length === 0 || !event.clipboardData) {
            return;
        }
        const chosen = new Set(tokens.map((chip) => /** @type {HTMLElement} */ (chip).dataset.value));
        const copied = context.values().filter((value) => chosen.has(value)).map(context.copyValue);
        event.clipboardData.setData("text/plain", copied.join(", "));
        event.preventDefault();
        if (event.type === "cut") {
            selection?.removeAllRanges();
            remove(tokens);
        }
    };

    /** @param {FocusEvent} event */
    const onFocusout = (event) => {
        if (!(event.relatedTarget instanceof Node) || !host.contains(event.relatedTarget)) {
            clear();
        }
    };

    /** @param {MouseEvent} event */
    const onMousedown = (event) => {
        if (event.button === 0) {
            clear();
        }
    };

    host.addEventListener("keydown", onKeydown, true);
    host.addEventListener("copy", onClipboard);
    host.addEventListener("cut", onClipboard);
    host.addEventListener("input", clear);
    host.addEventListener("mousedown", onMousedown);
    host.addEventListener("focusout", onFocusout);
    return {
        clear,
        refresh: paint,
        destroy: () => {
            clear();
            host.removeEventListener("keydown", onKeydown, true);
            host.removeEventListener("copy", onClipboard);
            host.removeEventListener("cut", onClipboard);
            host.removeEventListener("input", clear);
            host.removeEventListener("mousedown", onMousedown);
            host.removeEventListener("focusout", onFocusout);
        },
    };
}
