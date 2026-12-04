// @ts-nocheck
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {TOKEN_PATTERN, canonicalTokenExpr, splitTokenExpr} from "app/title-template";

/**
 * The chip-based template editor for the Edit Tracks title formats.
 *
 * It turns a host element into a single-line contenteditable where every `{token}`, and every
 * `{a|b}` chain, is a chip that cannot be edited, and the text between the chips is literal
 * text that can. getValue() serializes back to a template string and setValue() parses a
 * template into chips, leaving an unrecognized `{…}` as literal text. A caret button opens a
 * token picker that lists every catalog token with a live example and inserts a chip at the
 * caret. Typing a pipe between two chips, with no space, merges them into one chip that picks
 * the first non-empty alternative.
 *
 * It takes a host and an option bag rather than knowing its caller, so the Tracks Preset
 * Builder reuses it, and insertToken() puts a chip at the caret for a button outside it.
 *
 * @param {HTMLElement} host
 * @param {{
 *   catalog: Array<{id:string,label:string,description:string,kinds?:string[]}>,
 *   exampleContext?: () => Record<string,string>,
 *   onChange?: (value:string) => void,
 *   ariaLabel?: string,
 *   placeholder?: string,
 * }} options
 * @returns {{getValue: () => string, setValue: (t:string) => void, focus: () => void, insertToken: (id:string) => void, subscribe: (cb:(v:string)=>void) => void}}
 */
function createTitleTemplateInput(host, options) {
    const catalog = Array.isArray(options.catalog) ? options.catalog : [];
    const catalogById = new Map(catalog.map((token) => [token.id, token]));
    const listeners = [];
    if (typeof options.onChange === "function") {
        listeners.push(options.onChange);
    }

    host.classList.add("template-input");
    host.textContent = "";

    const editor = document.createElement("div");
    editor.className = "template-input-editor";
    editor.setAttribute("contenteditable", "true");
    editor.setAttribute("role", "textbox");
    editor.setAttribute("aria-label", options.ariaLabel || "Title template");
    editor.spellcheck = false;
    if (options.placeholder) {
        editor.setAttribute("data-placeholder", options.placeholder);
    }

    const pick = document.createElement("button");
    pick.type = "button";
    pick.className = "template-input-pick";
    pick.tabIndex = -1;
    pick.setAttribute("aria-label", "Insert token");
    pick.dataset.tooltip = "Insert token";
    pick.innerHTML = '<i class="fa-solid fa-caret-down" aria-hidden="true"></i>';

    const menu = document.createElement("div");
    menu.className = "menu menu--sm menu--end template-input-menu";
    menu.hidden = true;

    host.append(editor, pick, menu);

    let savedRange = null;

    // The chips, and serializing them both ways.
    function makeChip(tokenExpr) {
        const ids = splitTokenExpr(tokenExpr);
        const canonical = canonicalTokenExpr(tokenExpr);
        const chip = document.createElement("span");
        chip.className = "template-input-chip";
        chip.setAttribute("contenteditable", "false");
        chip.setAttribute("data-token", canonical);
        const labels = ids.map((id) => {
            const meta = catalogById.get(id);
            return meta ? meta.label : id;
        });
        chip.textContent = labels.join(" or ");
        if (ids.length === 1) {
            const meta = catalogById.get(ids[0]);
            if (meta) {
                chip.dataset.tooltip = meta.description;
            }
        } else if (ids.length > 1) {
            chip.dataset.tooltip = "First non-empty of " + labels.join(", ") + ".";
        }
        return chip;
    }

    function knownExpr(expr) {
        const ids = splitTokenExpr(expr);
        return ids.length > 0 && ids.every((id) => catalogById.has(id));
    }

    function parseIntoNodes(template) {
        const frag = document.createDocumentFragment();
        const re = new RegExp(TOKEN_PATTERN, "g");
        let last = 0;
        let match;
        while ((match = re.exec(template)) !== null) {
            if (match.index > last) {
                frag.appendChild(document.createTextNode(template.slice(last, match.index)));
            }
            if (knownExpr(match[1])) {
                frag.appendChild(makeChip(match[1]));
            } else {
                // An unrecognized `{…}` is not a token, so it stays literal text.
                frag.appendChild(document.createTextNode(match[0]));
            }
            last = re.lastIndex;
        }
        if (last < template.length) {
            frag.appendChild(document.createTextNode(template.slice(last)));
        }
        return frag;
    }

    function getValue() {
        let out = "";
        editor.childNodes.forEach((node) => {
            if (node.nodeType === Node.TEXT_NODE) {
                out += node.textContent;
            } else if (node.nodeType === Node.ELEMENT_NODE) {
                if (node.classList.contains("template-input-chip")) {
                    out += "{" + (node.getAttribute("data-token") || "") + "}";
                } else if (node.tagName !== "BR") {
                    out += node.textContent;
                }
            }
        });
        return out;
    }

    function setValue(template) {
        editor.textContent = "";
        editor.appendChild(parseIntoNodes(String(template ?? "")));
    }

    function notify() {
        const value = getValue();
        listeners.forEach((cb) => cb(value));
    }

    // Tracking the caret, and inserting a chip.
    function rememberCaret() {
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            if (editor.contains(range.startContainer)) {
                savedRange = range.cloneRange();
            }
        }
    }

    /**
     * A pipe typed between two chips with no space makes them one chip that picks the first
     * non-empty alternative. A pipe with a space on either side stays a literal separator,
     * which is how the shipped format uses it.
     */
    function mergePipeFallback(rightChip) {
        let prev = rightChip.previousSibling;
        if (prev && prev.nodeType === Node.TEXT_NODE && (prev.textContent || "") === "") {
            prev = prev.previousSibling;
        }
        if (!(prev && prev.nodeType === Node.TEXT_NODE && prev.textContent === "|")) {
            return rightChip;
        }
        const left = asChip(prev.previousSibling);
        if (!left) {
            return rightChip;
        }
        const merged = makeChip((left.getAttribute("data-token") || "") + "|" + (rightChip.getAttribute("data-token") || ""));
        left.remove();
        prev.remove();
        rightChip.replaceWith(merged);
        return merged;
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

    function insertChip(tokenId) {
        const chip = makeChip(tokenId);
        const range = savedRange && editor.contains(savedRange.startContainer) ? savedRange : null;
        if (range) {
            range.deleteContents();
            range.insertNode(chip);
        } else {
            editor.appendChild(chip);
        }
        const placed = mergePipeFallback(chip);
        placeCaretAfter(placed);
        editor.focus();
        notify();
    }

    // Deleting a chip beside the caret.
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

    // The token picker menu.
    function buildMenu() {
        menu.textContent = "";
        const examples = typeof options.exampleContext === "function" ? (options.exampleContext() || {}) : {};
        catalog.forEach((token) => {
            const item = document.createElement("button");
            item.type = "button";
            item.className = "menu-item template-input-menu-item";
            item.setAttribute("data-token", token.id);
            if (token.description) {
                item.dataset.tooltip = token.description;
            } else {
                delete item.dataset.tooltip;
            }
            const label = document.createElement("span");
            label.className = "menu-item-label";
            label.textContent = token.label;
            const example = document.createElement("span");
            example.className = "menu-item-meta";
            const value = examples[token.id];
            example.textContent = value === undefined || value === null || value === "" ? "" : String(value);
            item.append(label, example);
            menu.appendChild(item);
        });
        const rule = document.createElement("div");
        rule.className = "menu-sep";
        menu.appendChild(rule);
        const hint = document.createElement("div");
        hint.className = "menu-note";
        hint.textContent = "Type | between chips (no spaces) to use the first that has a value.";
        menu.appendChild(hint);
    }

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let escapeLayer = null;

    // The stylesheet places the menu absolute under the caret, which works in a body-level
    // popover and not inside an `overflow: hidden` or scrolling ancestor, which slices a
    // 300px menu off at its edge, and no z-index undoes an overflow clip. The menu is pinned as a fixed layer instead and kept against the caret
    // while it is open. It is anchored on the wrap rather than on the caret, so it lines up
    // with the editor's leading edge the way the stylesheet's `right: 0` lined it up with the
    // trailing one, rather than hanging off a 30px button.
    const PIN_OPTIONS = {zIndex: "260", maxHeight: 300};
    let untrackMenu = null;

    function showMenu() {
        buildMenu();
        menu.hidden = false;
        pick.setAttribute("aria-expanded", "true");
        pinPopoverToAnchor(host, menu, PIN_OPTIONS);
        untrackMenu?.();
        untrackMenu = trackAnchor(host, menu, PIN_OPTIONS);
        // The menu controller closes any other open menu and closes the token menu on a click
        // outside it and its button. Escape closes it alone and returns the caret to the
        // template.
        escapeLayer = openMenu({element: menu, anchor: pick, dismiss: closeMenu, returnFocus: editor});
    }

    function closeMenu() {
        menu.hidden = true;
        pick.setAttribute("aria-expanded", "false");
        untrackMenu?.();
        untrackMenu = null;
        unpinPopover(menu);
        escapeLayer?.release();
        escapeLayer = null;
    }

    function toggleMenu() {
        if (menu.hidden) {
            showMenu();
        } else {
            closeMenu();
        }
    }

    // Wiring the events.
    editor.addEventListener("input", notify);
    // Text that arrives without a keyup, such as from an input method, moves the caret too.
    editor.addEventListener("input", rememberCaret);
    editor.addEventListener("keyup", rememberCaret);
    editor.addEventListener("mouseup", rememberCaret);
    editor.addEventListener("blur", rememberCaret);

    editor.addEventListener("keydown", (e) => {
        // Enter submits the surrounding form or acts inside the modal, and a template is one
        // line, so it is swallowed.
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
        // Insert it as plain text at the caret, then parse the whole editor again, so a token
        // in the pasted text becomes a chip.
        const range = savedRange && editor.contains(savedRange.startContainer) ? savedRange : null;
        if (range) {
            range.deleteContents();
            range.insertNode(document.createTextNode(text));
        } else {
            editor.appendChild(document.createTextNode(text));
        }
        setValue(getValue());
        savedRange = null;
        editor.focus();
        notify();
    });

    pick.addEventListener("mousedown", (e) => {
        // It listens for mousedown rather than click, so the editor's caret and selection are
        // not lost first.
        e.preventDefault();
        toggleMenu();
    });

    menu.addEventListener("click", (e) => {
        const item = e.target instanceof Element ? e.target.closest(".template-input-menu-item") : null;
        if (item instanceof HTMLElement) {
            insertChip(item.getAttribute("data-token") || "");
            closeMenu();
        }
    });

    return {
        getValue,
        setValue,
        focus: () => editor.focus(),
        insertToken: (tokenId) => insertChip(tokenId),
        subscribe: (cb) => {
            if (typeof cb === "function") {
                listeners.push(cb);
            }
        },
    };
}

export {createTitleTemplateInput};
