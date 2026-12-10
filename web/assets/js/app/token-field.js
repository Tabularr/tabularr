/**
 * The token field: a text input that turns each value into a token, with a suggestion menu
 * when the field names a value catalog.
 *
 * `createTokenField(host, options)` builds one into an empty host, `getTokenField(id)` finds it
 * by the host's id, and `initTokenFieldsAuto()` upgrades every `[data-token-field]` element,
 * whose attribute holds the options as JSON. A hidden input carries the values comma-joined,
 * so a form posts them. STYLE_GUIDELINES "Token field" has the markup and the menu.
 *
 * This module owns the tokens, the text input, editing in place and the API. The suggestion
 * menu is `app/token-field-menu`, and reordering is `app/token-field-order`.
 * `app/token-field-selection` owns token selection and clipboard events.
 *
 * A field of row ids, from a catalog of them or with `valueFor`, reads everything typed, pasted,
 * or edited as a name. Text that names no value, or two, stays in the text input.
 */

import {badgeHtml} from "app/badge";
import {pushLayer} from "app/escape-layers";
import {createTokenFieldMenu} from "app/token-field-menu";
import {installTokenFieldOrder} from "app/token-field-order";
import {installTokenFieldSelection} from "app/token-field-selection";
import {toast} from "app/toast";
import {catalogEntryFor, loadedValueCatalog, onValueCatalogLoaded, prefetchValueCatalogs, ROW_ID_CATALOGS, rowIdName,
    shownCode, valueNamed} from "app/value-catalogs";

/**
 * @typedef {import("app/value-catalogs").LibraryResult} LibraryResult
 * @typedef {import("app/value-catalogs").Catalog} Catalog
 * @typedef {{value: string, label: string, tooltip?: string}} LeadItem
 * @typedef {{lowercase?: boolean, dropLeading?: string}} Normalize
 */

/**
 * @typedef {Object} TokenFieldOptions
 * @property {string[]} [values]
 * @property {string} [surface]      "task-options", "settings" or "builders", which sets where the checkbox starts
 * @property {string | null} [catalog] the value catalog the menu offers, or none for a plain field
 * @property {Catalog | null} [source] a catalog the host supplies, offered in place of a fetched one
 * @property {LeadItem[]} [leadItems] rows the menu shows above its groups, whose tokens show the row's name
 * @property {boolean} [orderable]   tokens reorder by drag, or by Alt and an arrow key
 * @property {number} [maxValues]    1 makes a single-value field, whose next value replaces the last
 * @property {string} [name]         the hidden input's name
 * @property {string} [label]        the text input's accessible name
 * @property {string} [inputId]      the text input's id, so a `<label for>` names it
 * @property {string} [placeholder]
 * @property {(chip: HTMLElement, value: string, index: number) => void} [decorate]
 * @property {(row: HTMLElement, item: import("app/value-catalogs").MenuItem) => void} [decorateRow] paints
 *     a menu row after it is built, as the tag picker draws each row's tag as its chip
 * @property {(values: string[]) => void} [onChange]
 * @property {(query: string) => Promise<LibraryResult>} [library] the host's own library values for
 *     the typed text, which replace the catalog's library half
 * @property {(value: string) => string | null} [catalogValue] the value this field stores for a
 *     catalog entry, or null to leave the entry out
 * @property {(value: string) => string | null} [labelFor] a name for a value the catalog does not hold
 * @property {(name: string) => string | null} [valueFor] the id a name stands for, or null when it
 *     stands for none or two, which makes this a field of row ids
 * @property {boolean} [editable]    a click on a token's name edits its value in place
 * @property {boolean} [freeText]    false adds a value only from the menu
 * @property {HTMLElement[]} [fixedTokens] tokens the host builds before the values, which are not values
 * @property {boolean} [keepPlaceholder] the placeholder stays while the field holds tokens
 * @property {boolean} [menuOnFocus] false keeps the menu closed when the text takes focus, so it opens
 *     as the person types or presses an arrow key, for a field whose host opens a popover of its own then
 * @property {Normalize} [normalize] rewrites a value as it becomes a token: `lowercase` lowercases
 *     it and `dropLeading` removes those characters from its start, so `.MKV` becomes `mkv`
 * @property {string} [separator]    what joins the values in the hidden input, "," unless given
 * @property {boolean} [wholeValues] a comma is part of a value rather than its end, and a paste
 *     splits only at its line breaks, for a field of strings that may hold commas
 * @property {boolean} [prefetch]    a field built with values fetches its catalog at once, so its
 *     tokens are named before the first focus
 */

/**
 * @typedef {Object} TokenField
 * @property {() => string[]} getValues
 * @property {(values: string[]) => void} setValues
 * @property {() => string} unreadText the typed text a field of row ids has no value for, or ""
 * @property {() => void} focus
 * @property {() => void} destroy
 */

/** @type {Map<string, TokenField>} */
const registry = new Map();

let nextId = 0;

/**
 * The function that rewrites a value as `normalize` asks, or one that trims it alone.
 * @param {Normalize | undefined} normalize
 * @returns {(value: string) => string}
 */
function normalizer(normalize) {
    const lowercase = normalize?.lowercase === true;
    const leading = typeof normalize?.dropLeading === "string" ? normalize.dropLeading : "";
    return (raw) => {
        let value = raw.trim();
        if (lowercase) {
            value = value.toLowerCase();
        }
        while (leading !== "" && value !== "" && leading.includes(value.charAt(0))) {
            value = value.slice(1);
        }
        return value.trim();
    };
}

/**
 * Trims and normalizes each value, drops blanks and drops a value already present, compared
 * case-insensitively.
 * @param {Array<*>} values
 * @param {(value: string) => string} [clean]
 * @returns {string[]}
 */
function uniqueValues(values, clean = (value) => value.trim()) {
    const seen = new Set();
    const result = [];
    for (const raw of values) {
        const value = clean(String(raw ?? ""));
        if (value !== "" && !seen.has(value.toLowerCase())) {
            seen.add(value.toLowerCase());
            result.push(value);
        }
    }
    return result;
}

/**
 * What a field of row ids says about a typed text that names no value, or two.
 * @param {string} typed
 * @returns {string}
 */
export function unmatchedNameMessage(typed) {
    return `“${typed.trim()}” names nothing here, or more than one. Pick a name from the menu.`;
}

/**
 * Builds a token field into an empty host and returns its API. A host with an id is also
 * found later through `getTokenField(id)`.
 * @param {HTMLElement} host
 * @param {TokenFieldOptions} [options]
 * @returns {TokenField}
 */
export function createTokenField(host, options = {}) {
    const catalogId = options.catalog || null;
    const source = options.source || null;
    const leadItems = (options.leadItems || []).filter((item) => item && typeof item.value === "string" && item.value !== "");
    const orderable = options.orderable === true;
    const maxValues = Number(options.maxValues) > 0 ? Number(options.maxValues) : Infinity;
    const freeText = options.freeText !== false;
    const fixedTokens = options.fixedTokens || [];
    const clean = normalizer(options.normalize);
    const separator = typeof options.separator === "string" && options.separator !== "" ? options.separator : ",";
    const wholeValues = options.wholeValues === true;

    let values = uniqueValues(options.values || [], clean).slice(0, maxValues);
    let destroyed = false;
    let pasteQueue = Promise.resolve();

    host.replaceChildren();
    host.classList.add("token-field");
    host.dataset.tokenFieldReady = "1";

    const text = document.createElement("input");
    text.type = "text";
    text.className = "token-field-text";
    text.autocomplete = "off";
    text.spellcheck = false;
    text.placeholder = options.placeholder || "";
    if (options.inputId) {
        text.id = options.inputId;
    }
    if (options.label) {
        text.setAttribute("aria-label", options.label);
    }

    const hidden = document.createElement("input");
    hidden.type = "hidden";
    if (options.name) {
        hidden.name = options.name;
    }

    const catalog = () => source || (catalogId ? loadedValueCatalog(catalogId) : null);

    /** @param {string} value @returns {LeadItem | null} */
    const leadFor = (value) => leadItems.find((item) => item.value.toLowerCase() === value.toLowerCase()) || null;

    /** @param {string} value */
    const entryFor = (value) => leadFor(value) || catalogEntryFor(catalog(), value);

    /** @param {string} value @returns {string} */
    const nameFor = (value) => entryFor(value)?.label || options.labelFor?.(value)
        || (catalogId !== null && ROW_ID_CATALOGS.includes(catalogId) ? rowIdName(catalogId, value) : value);

    const namesOnly = options.valueFor !== undefined || (catalogId !== null && ROW_ID_CATALOGS.includes(catalogId));

    /**
     * The value a typed text stands for, or null when a field of row ids has none for it.
     * @param {string} typed
     * @returns {string | null}
     */
    const valueOf = (typed) => {
        if (!namesOnly) {
            return typed;
        }
        return options.valueFor ? options.valueFor(typed) : valueNamed([...(catalog()?.entries || []), ...leadItems], typed);
    };

    /** @param {string} value */
    const pick = (value) => {
        text.value = "";
        addValues([value]);
        if (values.length >= maxValues) {
            menu.close();
            return;
        }
        menu.render();
    };

    const menu = createTokenFieldMenu({
        host,
        text,
        uid: `token-field-${++nextId}`,
        options,
        leadItems,
        clean,
        values: () => values,
        catalog,
        entryFor,
        namesOnly,
        pick,
    });
    host.append(text, hidden, menu.element);

    /** @param {string} value @param {number} index @returns {HTMLElement} */
    const chipFor = (value, index) => {
        const entry = entryFor(value);
        const chip = document.createElement("span");
        chip.className = "token-field-token";
        chip.dataset.value = value;
        // A click focuses any token. Only a token that drags is a Tab stop, so a long list
        // never fills the Tab order.
        chip.tabIndex = orderable ? 0 : -1;
        const label = document.createElement("span");
        label.className = "token-field-label";
        label.textContent = nameFor(value);
        chip.appendChild(label);
        if (entry && !leadFor(value) && shownCode(catalog(), entry.value, entry.label) !== "") {
            const code = document.createElement("span");
            code.className = "token-field-code";
            code.textContent = value;
            chip.appendChild(code);
        }
        if (entry && "badge" in entry && entry.badge) {
            chip.insertAdjacentHTML("beforeend", badgeHtml(String(entry.badge), {small: true, tone: "warning"}));
        }
        if (entry && "members" in entry && Array.isArray(entry.members)) {
            chip.dataset.tooltip = entry.members.join(", ");
        }
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "token-field-remove";
        remove.tabIndex = -1;
        remove.setAttribute("aria-label", `Remove ${label.textContent}`);
        remove.textContent = "×";
        chip.appendChild(remove);
        if (orderable) {
            chip.draggable = true;
        }
        options.decorate?.(chip, value, index);
        return chip;
    };

    const renderChips = () => {
        host.querySelectorAll(":scope > .token-field-token").forEach((chip) => chip.remove());
        fixedTokens.forEach((chip) => {
            chip.dataset.tokenFieldFixed = "1";
            host.insertBefore(chip, text);
        });
        values.forEach((value, index) => host.insertBefore(chipFor(value, index), text));
        selection.refresh();
        hidden.value = values.join(separator);
        text.placeholder = options.keepPlaceholder || values.length + fixedTokens.length === 0 ? (options.placeholder || "") : "";
    };

    /** @param {string[]} next */
    const commitValues = (next) => {
        if (next.join("\u0000") === values.join("\u0000")) {
            return;
        }
        values = next;
        selection.clear();
        renderChips();
        hidden.dispatchEvent(new Event("input", {bubbles: true}));
        hidden.dispatchEvent(new Event("change", {bubbles: true}));
        options.onChange?.([...values]);
    };

    /** @param {string[]} added */
    const addValues = (added) => {
        const normalized = added.map(clean).filter((value) => value !== "");
        if (maxValues === 1 && normalized.length > 0) {
            commitValues([normalized[normalized.length - 1]]);
            return;
        }
        const fresh = uniqueValues(normalized).filter((value) => !values.some((current) => current.toLowerCase() === value.toLowerCase()));
        if (fresh.length === 0) {
            return;
        }
        commitValues([...values, ...fresh].slice(0, maxValues));
    };

    /** @param {number} index */
    const removeAt = (index) => {
        commitValues(values.filter((_, position) => position !== index));
    };

    /** Adds the typed text, unless it names no value of a field of row ids. @returns {boolean} whether it was read */
    const commitText = () => {
        if (!freeText || text.value.trim() === "") {
            return true;
        }
        const value = valueOf(text.value);
        if (value === null) {
            return false;
        }
        text.value = "";
        addValues([value]);
        return true;
    };

    /** @param {KeyboardEvent} event */
    const onTextKeydown = (event) => {
        if (event.defaultPrevented) {
            return;
        }
        const open = menu.isOpen();
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            if (!menu.enabled) {
                return;
            }
            event.preventDefault();
            if (open) {
                menu.move(event.key === "ArrowDown" ? 1 : -1);
            } else {
                menu.open();
            }
            return;
        }
        if (event.key === "Enter") {
            // Enter adds a value and never submits the form around the field.
            event.preventDefault();
            const highlighted = open ? menu.highlightedValue() : null;
            if (highlighted !== null) {
                pick(highlighted);
                return;
            }
            if (!commitText()) {
                toast.warning(unmatchedNameMessage(text.value), {anchor: host});
            }
            menu.render();
            return;
        }
        // A name may hold a comma, so a comma ends none in a field of row ids.
        if (event.key === "," && freeText && !namesOnly && !wholeValues) {
            event.preventDefault();
            commitText();
            menu.render();
            return;
        }
        if (event.key === "Tab") {
            commitText();
            return;
        }
        if (event.key === "Backspace" && text.value === "" && values.length > 0) {
            event.preventDefault();
            removeAt(values.length - 1);
            menu.render();
        }
    };

    /** Resolves pasted names and keeps unmatched names visible. @param {string[]} parts */
    const pasteNames = async (parts) => {
        if (destroyed) {
            return;
        }
        const [library] = await Promise.all([
            Promise.resolve().then(() => options.library?.("")).catch(() => null),
            catalogId ? prefetchValueCatalogs([catalogId]) : Promise.resolve(),
        ]);
        if (destroyed) {
            return;
        }
        const current = catalog();
        const entries = [...(current?.entries || []), ...(current?.groups || [])]
            .map((entry) => ({value: options.catalogValue ? options.catalogValue(entry.value) : entry.value, label: entry.label}))
            .filter((entry) => entry.value !== null);
        const candidates = [...entries, ...leadItems, ...(library?.items || []),
            ...values.map((value) => ({value, label: nameFor(value)}))];
        /** @type {string[]} */
        const accepted = [];
        /** @type {string[]} */
        const remaining = [];
        for (const part of parts) {
            const name = part.trim();
            if (name === "") {
                continue;
            }
            const matches = new Set(candidates
                .filter((entry) => (entry.label || entry.value || "").toLowerCase() === name.toLowerCase())
                .map((entry) => String(entry.value)));
            if (matches.size === 1) {
                accepted.push([...matches][0]);
            } else if (freeText && !namesOnly) {
                accepted.push(name);
            } else {
                remaining.push(name);
            }
        }
        text.value = [text.value, ...remaining].filter((value) => value !== "").join(", ");
        addValues(accepted);
        menu.render();
    };

    /** @param {ClipboardEvent} event */
    const onPaste = (event) => {
        const pasted = event.clipboardData?.getData("text/plain") ?? "";
        if (pasted === "") {
            return;
        }
        event.preventDefault();
        selection.clear();
        const start = text.selectionStart ?? text.value.length;
        const end = text.selectionEnd ?? text.value.length;
        const combined = text.value.slice(0, start) + pasted + text.value.slice(end);
        text.value = "";
        const parts = namesOnly && valueOf(combined) !== null ? [combined] : combined.split(wholeValues ? /\r?\n/ : ",");
        if (!freeText || namesOnly || catalog()?.hideValues || options.labelFor || (catalogId && !catalog())) {
            pasteQueue = pasteQueue.then(() => pasteNames(parts));
            return;
        }
        addValues(parts);
        menu.render();
    };

    /** @param {KeyboardEvent} event */
    const onHostKeydown = (event) => {
        if (event.defaultPrevented) {
            return;
        }
        const target = event.target;
        if (!(target instanceof HTMLElement) || !target.classList.contains("token-field-token") || target.dataset.tokenFieldFixed) {
            return;
        }
        if (event.key === "Backspace" || event.key === "Delete") {
            event.preventDefault();
            removeAt(values.indexOf(target.dataset.value || ""));
            text.focus();
        }
    };

    /** @param {MouseEvent} event */
    const onHostMousedown = (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target || menu.element.contains(target)) {
            return;
        }
        if (target.closest(".token-field-remove")) {
            // The click removes the token, and focus stays where it was.
            event.preventDefault();
            return;
        }
        if (target === host) {
            event.preventDefault();
            text.focus();
        }
    };

    /**
     * Replaces one value with the text edited in its token. Empty text removes the value, and
     * text naming another chosen value merges the two.
     * @param {string} previous
     * @param {string} edited
     */
    const replaceValue = (previous, edited) => {
        const isSame = namesOnly && edited.trim() === nameFor(previous);
        const value = isSame ? previous : (edited.trim() === "" ? "" : valueOf(edited));
        if (value === null) {
            toast.warning(unmatchedNameMessage(edited), {anchor: host});
        }
        const next = clean(value ?? previous);
        const index = values.indexOf(previous);
        if (index < 0 || next === previous) {
            renderChips();
            return;
        }
        const duplicate = values.some((value, position) => position !== index && value.toLowerCase() === next.toLowerCase());
        commitValues(next === "" || duplicate
            ? values.filter((_, position) => position !== index)
            : values.map((value, position) => (position === index ? next : value)));
        renderChips();
    };

    /** @param {HTMLElement} chip */
    const startEdit = (chip) => {
        const label = chip.querySelector(".token-field-label");
        const previous = chip.dataset.value || "";
        if (!(label instanceof HTMLElement) || chip.classList.contains("is-editing")) {
            return;
        }
        menu.close();
        const input = document.createElement("input");
        input.type = "text";
        input.className = "token-field-edit";
        input.value = namesOnly ? nameFor(previous) : previous;
        input.setAttribute("aria-label", `Edit ${label.textContent}`);
        input.style.width = `${Math.max(2, Math.min(input.value.length + 1, 24))}ch`;
        chip.classList.add("is-editing");
        // A drag in the text selects it, as in any text field, rather than moving the chip. The
        // chip is drawn again when the edit ends, and draggable again then.
        chip.draggable = false;
        label.replaceWith(input);
        input.focus();
        let finished = false;
        // Escape abandons the edit and nothing else, so the dialog around the field stays open.
        const escapeLayer = pushLayer({element: input, dismiss: () => finish(false, true)});
        /** @param {boolean} save @param {boolean} refocus */
        const finish = (save, refocus) => {
            if (finished) {
                return;
            }
            finished = true;
            escapeLayer.release();
            if (save) {
                replaceValue(previous, input.value);
            } else {
                renderChips();
            }
            if (refocus) {
                menu.focusTextQuietly();
            }
        };
        input.addEventListener("keydown", (event) => {
            if (event.key === "Enter") {
                // The edit owns this key, so the form around it never submits.
                event.preventDefault();
                event.stopPropagation();
                finish(true, true);
            }
        });
        input.addEventListener("blur", () => finish(true, false));
    };

    /** @param {MouseEvent} event */
    const onHostClick = (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const remove = target?.closest(".token-field-remove");
        const chip = target?.closest(".token-field-token");
        if (!(chip instanceof HTMLElement) || !host.contains(chip) || chip.dataset.tokenFieldFixed) {
            return;
        }
        // A click in the text being edited places the cursor there, as in any text field, so the
        // focus stays in it and the edit goes on. Only a click outside it ends the edit.
        if (target?.closest(".token-field-edit")) {
            return;
        }
        if (remove) {
            event.preventDefault();
            removeAt(values.indexOf(chip.dataset.value || ""));
            menu.render();
            return;
        }
        if (document.getSelection()?.isCollapsed === false) {
            return;
        }
        if (options.editable && target?.closest(".token-field-label")) {
            event.preventDefault();
            startEdit(chip);
            return;
        }
        chip.focus();
    };

    /** @param {FocusEvent} event */
    const onFocusout = (event) => {
        const next = event.relatedTarget;
        if (next instanceof Node && host.contains(next)) {
            return;
        }
        commitText();
        menu.close();
    };

    text.addEventListener("keydown", onTextKeydown);
    text.addEventListener("paste", onPaste);
    host.addEventListener("keydown", onHostKeydown);
    host.addEventListener("mousedown", onHostMousedown);
    host.addEventListener("click", onHostClick);
    host.addEventListener("focusout", onFocusout);
    const selection = installTokenFieldSelection({
        host, text, values: () => values, commit: commitValues, closeMenu: menu.close,
        copyValue: (value) => !freeText || namesOnly || catalog()?.hideValues || options.labelFor?.(value)
            ? nameFor(value) : value,
    });
    const stopOrdering = orderable ? installTokenFieldOrder({host, values: () => values, commit: commitValues}) : () => {};

    renderChips();
    if (catalogId && options.prefetch === true && values.length > 0) {
        void prefetchValueCatalogs([String(catalogId)]);
    }
    // The catalog names these tokens whenever it lands, whoever asked for it.
    const stopListening = catalogId
        ? onValueCatalogLoaded(catalogId, () => {
            renderChips();
            if (menu.isOpen()) {
                menu.render();
            }
        })
        : () => {};

    /** @type {TokenField} */
    const api = {
        getValues: () => [...values],
        setValues: (next) => {
            selection.clear();
            values = uniqueValues(next, clean).slice(0, maxValues);
            renderChips();
            menu.render();
        },
        unreadText: () => (namesOnly && valueOf(text.value) === null ? text.value.trim() : ""),
        focus: () => text.focus(),
        destroy: () => {
            destroyed = true;
            selection.destroy();
            stopListening();
            stopOrdering();
            menu.destroy();
            text.removeEventListener("keydown", onTextKeydown);
            text.removeEventListener("paste", onPaste);
            host.removeEventListener("keydown", onHostKeydown);
            host.removeEventListener("mousedown", onHostMousedown);
            host.removeEventListener("click", onHostClick);
            host.removeEventListener("focusout", onFocusout);
            host.replaceChildren();
            host.classList.remove("token-field");
            delete host.dataset.tokenFieldReady;
            if (host.id && registry.get(host.id) === api) {
                registry.delete(host.id);
            }
        },
    };
    if (host.id) {
        registry.get(host.id)?.destroy();
        registry.set(host.id, api);
    }
    return api;
}

/**
 * The token field built into the host with this id, or null.
 * @param {string} id
 * @returns {TokenField | null}
 */
export function getTokenField(id) {
    const field = registry.get(id) || null;
    if (field && !document.getElementById(id)?.dataset.tokenFieldReady) {
        registry.delete(id);
        return null;
    }
    return field;
}

/**
 * Builds a token field into every `[data-token-field]` element not built yet. The attribute
 * holds the options as JSON, and an empty attribute builds a plain field.
 * @param {ParentNode} [root]
 */
export function initTokenFieldsAuto(root = document) {
    root.querySelectorAll("[data-token-field]").forEach((host) => {
        if (!(host instanceof HTMLElement) || host.dataset.tokenFieldReady === "1") {
            return;
        }
        let options = {};
        try {
            options = JSON.parse(host.dataset.tokenField || "{}") || {};
        } catch (error) {
            console.warn("[tokenField] The data-token-field options are not JSON:", host.id, error);
        }
        createTokenField(host, options);
    });
}
