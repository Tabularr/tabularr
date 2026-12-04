/**
 * Chip editor for Sonarr and Radarr filename templates.
 *
 * Paste chipifies known `{…}`. Copy and cut put the selected range's brace template on
 * the clipboard, and cut removes only that range. Wrapping stays on the chip, so
 * `{[Quality Full]}` shows `[Quality Full]` with the brackets muted. Unknown `{…}` stays
 * literal text.
 *
 * A chip is one unit of the value. Every edit is therefore expressed as a new template
 * string and re-parsed, and the caret is restored by its offset into that string, because
 * re-parsing replaces every node.
 */

import {KNOWN_KEYS, parseParts, simplifyToken} from "app/filename-template";

/**
 * @param {HTMLElement} host
 * @param {{
 *   onChange?: (value: string) => void,
 *   ariaLabel?: string,
 *   placeholder?: string,
 * }} [options]
 * @returns {{getValue: () => string, setValue: (t: string) => void, insertRaw: (raw: string) => void, focus: () => void, subscribe: (cb: (v: string) => void) => void}}
 */
function createFilenameTemplateInput(host, options = {}) {
    const listeners = [];
    if (typeof options.onChange === "function") {
        listeners.push(options.onChange);
    }

    host.classList.add("template-input", "br-tpl-wrap");
    host.textContent = "";

    const editor = document.createElement("div");
    editor.className = "template-input-editor";
    editor.setAttribute("contenteditable", "true");
    editor.setAttribute("role", "textbox");
    editor.setAttribute("aria-label", options.ariaLabel || "Filename template");
    editor.spellcheck = false;
    if (options.placeholder) {
        editor.setAttribute("data-placeholder", options.placeholder);
    }
    host.append(editor);

    let savedRange = null;

    /**
     * @param {Record<string, string>} part
     * @returns {boolean}
     */
    function isChipPart(part) {
        if (part.kind === "field" || part.kind === "edition") {
            return true;
        }
        return part.kind === "naming" && KNOWN_KEYS.has(simplifyToken(part.token));
    }

    /**
     * @param {Record<string, string>} part
     * @returns {HTMLElement}
     */
    function makeChip(part) {
        const chip = document.createElement("span");
        chip.className = "template-input-chip br-token-chip";
        chip.setAttribute("contenteditable", "false");
        chip.setAttribute("data-raw", part.raw);
        if (part.kind === "naming" && (part.prefix || part.suffix)) {
            if (part.prefix) {
                const wrap = document.createElement("span");
                wrap.className = "br-chip-wrap";
                wrap.textContent = part.prefix;
                chip.appendChild(wrap);
            }
            const label = part.token + (part.formatter ? ":" + part.formatter : "");
            chip.appendChild(document.createTextNode(label));
            if (part.suffix) {
                const wrap = document.createElement("span");
                wrap.className = "br-chip-wrap";
                wrap.textContent = part.suffix;
                chip.appendChild(wrap);
            }
        } else if (part.kind === "field") {
            chip.textContent = part.group + "." + part.field;
        } else if (part.kind === "edition") {
            const wrap = document.createElement("span");
            wrap.className = "br-chip-wrap";
            wrap.textContent = part.wrap + "-{";
            chip.appendChild(wrap);
            chip.appendChild(document.createTextNode(part.token + (part.formatter ? ":" + part.formatter : "")));
            const close = document.createElement("span");
            close.className = "br-chip-wrap";
            close.textContent = "}";
            chip.appendChild(close);
        } else {
            chip.textContent = part.token + (part.formatter ? ":" + part.formatter : "");
        }
        return chip;
    }

    /**
     * @param {string} template
     * @returns {DocumentFragment}
     */
    function parseIntoNodes(template) {
        const frag = document.createDocumentFragment();
        const parts = parseParts(String(template ?? ""));
        for (const part of parts) {
            if (isChipPart(part)) {
                frag.appendChild(makeChip(part));
            } else {
                frag.appendChild(document.createTextNode(part.raw));
            }
        }
        return frag;
    }

    /**
     * The template text one node stands for: a chip's `data-raw`, everything else as is.
     *
     * @param {Node} node
     * @returns {string}
     */
    function nodeValue(node) {
        if (node.nodeType === Node.TEXT_NODE) {
            return node.textContent || "";
        }
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return "";
        }
        if (node.classList.contains("template-input-chip")) {
            return node.getAttribute("data-raw") || "";
        }
        return node.tagName === "BR" ? "" : (node.textContent || "");
    }

    /**
     * @param {Node} container
     * @returns {string}
     */
    function serializeNodes(container) {
        let out = "";
        container.childNodes.forEach((node) => {
            out += nodeValue(node);
        });
        return out;
    }

    function getValue() {
        return serializeNodes(editor);
    }

    /**
     * The template text of everything before a range's start.
     *
     * @param {Range} range
     * @returns {string}
     */
    function valueBefore(range) {
        const head = document.createRange();
        head.selectNodeContents(editor);
        head.setEnd(range.startContainer, range.startOffset);
        return serializeNodes(head.cloneContents());
    }

    /**
     * The template text of everything after a range's end.
     *
     * @param {Range} range
     * @returns {string}
     */
    function valueAfter(range) {
        const tail = document.createRange();
        tail.selectNodeContents(editor);
        tail.setStart(range.endContainer, range.endOffset);
        return serializeNodes(tail.cloneContents());
    }

    /**
     * The template text a range covers, with each chip as its whole `{…}`.
     *
     * @param {Range} range
     * @returns {string}
     */
    function valueWithin(range) {
        return serializeNodes(range.cloneContents());
    }

    /**
     * Put the caret at an offset into the template string.
     *
     * Re-parsing builds new nodes, so the offset is the only stable address a caret has
     * across an edit.
     *
     * @param {number} offset
     */
    function placeCaretAtOffset(offset) {
        let remaining = Math.max(0, offset);
        for (const node of Array.from(editor.childNodes)) {
            const length = nodeValue(node).length;
            if (remaining > length) {
                remaining -= length;
                continue;
            }
            const range = document.createRange();
            if (node.nodeType === Node.TEXT_NODE && remaining < length) {
                range.setStart(node, remaining);
            } else {
                range.setStartAfter(node);
            }
            range.collapse(true);
            const sel = window.getSelection();
            if (sel) {
                sel.removeAllRanges();
                sel.addRange(range);
            }
            savedRange = range.cloneRange();
            return;
        }
        const last = editor.lastChild;
        if (last) {
            placeCaretAfter(last);
        }
    }

    /**
     * Replace whatever a range covers with text, re-parse, and leave the caret after it.
     *
     * @param {Range|null} range
     * @param {string} text
     */
    function replaceRangeWithText(range, text) {
        const before = range ? valueBefore(range) : getValue();
        const after = range ? valueAfter(range) : "";
        setValue(before + text + after);
        placeCaretAtOffset(before.length + text.length);
        editor.focus();
        notify();
    }

    /** The current selection, when it is inside this editor. */
    function selectionRange() {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) {
            return null;
        }
        const range = sel.getRangeAt(0);
        return editor.contains(range.startContainer) && editor.contains(range.endContainer) ? range : null;
    }

    function caretRange() {
        return savedRange && editor.contains(savedRange.startContainer) ? savedRange : null;
    }

    function setValue(template) {
        editor.textContent = "";
        editor.appendChild(parseIntoNodes(String(template ?? "")));
    }

    function notify() {
        const value = getValue();
        listeners.forEach((cb) => cb(value));
    }

    function rememberCaret() {
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            if (editor.contains(range.startContainer)) {
                savedRange = range.cloneRange();
            }
        }
    }

    function placeCaretAfter(node) {
        const range = document.createRange();
        range.setStartAfter(node);
        range.collapse(true);
        const sel = window.getSelection();
        if (sel) {
            sel.removeAllRanges();
            sel.addRange(range);
        }
        savedRange = range.cloneRange();
    }

    /**
     * @param {string} raw
     */
    function insertRaw(raw) {
        const text = String(raw ?? "");
        if (text === "") {
            return;
        }
        // The caret lands after the new chip, so a second insert continues from there
        // rather than jumping to the end of the template.
        replaceRangeWithText(caretRange(), text);
    }

    function asChip(node) {
        return node && node.nodeType === Node.ELEMENT_NODE && node.classList.contains("template-input-chip") ? node : null;
    }

    function adjacentChip(direction) {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0 || !sel.isCollapsed) {
            return null;
        }
        const range = sel.getRangeAt(0);
        const node = range.startContainer;
        const offset = range.startOffset;
        if (direction === "back") {
            if (node === editor) {
                return offset > 0 ? asChip(editor.childNodes[offset - 1]) : null;
            }
            if (node.nodeType === Node.TEXT_NODE && offset === 0) {
                return asChip(node.previousSibling);
            }
            return null;
        }
        if (node === editor) {
            return asChip(editor.childNodes[offset]);
        }
        if (node.nodeType === Node.TEXT_NODE && offset === (node.textContent || "").length) {
            return asChip(node.nextSibling);
        }
        return null;
    }

    editor.addEventListener("input", notify);
    editor.addEventListener("keyup", rememberCaret);
    editor.addEventListener("mouseup", rememberCaret);
    editor.addEventListener("blur", rememberCaret);

    editor.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
            e.preventDefault();
            return;
        }
        if (e.key === "Backspace" || e.key === "Delete") {
            const chip = adjacentChip(e.key === "Backspace" ? "back" : "forward");
            if (chip) {
                e.preventDefault();
                chip.remove();
                notify();
            }
        }
    });

    editor.addEventListener("paste", (e) => {
        e.preventDefault();
        const clipboard = e.clipboardData || window.clipboardData;
        const text = clipboard ? (clipboard.getData("text/plain") || clipboard.getData("text") || "") : "";
        replaceRangeWithText(selectionRange() || caretRange(), text);
    });

    editor.addEventListener("copy", (e) => {
        e.preventDefault();
        // The selected range, not the whole template. A collapsed caret copies nothing,
        // which is what an empty selection means everywhere else.
        const range = selectionRange();
        const text = range && !range.collapsed ? valueWithin(range) : "";
        e.clipboardData?.setData("text/plain", text);
    });

    editor.addEventListener("cut", (e) => {
        e.preventDefault();
        const range = selectionRange();
        if (!range || range.collapsed) {
            e.clipboardData?.setData("text/plain", "");
            return;
        }
        e.clipboardData?.setData("text/plain", valueWithin(range));
        replaceRangeWithText(range, "");
    });

    return {
        getValue,
        setValue,
        insertRaw,
        focus: () => editor.focus(),
        subscribe: (cb) => {
            if (typeof cb === "function") {
                listeners.push(cb);
            }
        },
    };
}

export {createFilenameTemplateInput};
