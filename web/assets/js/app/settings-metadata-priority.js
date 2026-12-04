/**
 * The metadata source priority list on the Metadata settings page, and the field orders under
 * it. It exports `initMetadataPriority`.
 *
 * The module knows nothing about which metadata sources exist. The server renders one
 * `<li data-metadata-source="…">` per source from the PHP `MetadataSource` enum, and
 * everything here reorders opaque rows and writes the resulting order into a hidden field of
 * the page form: `precedence` for the main list and `field_order[<field>]` for a field. A move
 * changes that field and nothing else, so the page's Save button lights up and the order waits
 * for it, as every other setting on the page does. The page form posts an order only when it
 * changed, because each hidden field carries `data-settings-post-changed`.
 *
 * A field's list holds one more item, `<li data-metadata-unused>`, and the field does not use the
 * sources after it. A row moves across it as it moves across any other, and the hidden field
 * writes it as `-`. Use Metadata Priority empties the field's hidden field, which makes the
 * field follow the main order once saved, and puts its rows in the main list's order.
 *
 * That is the invariant. A module that keeps its own copy of the source list falls behind
 * the enum: it filters an ordering down to the sources it knows, renders a precedence that
 * is not the stored one, and drops a click whose source matches no branch.
 */

/** The stored order's mark, {@see MetadataSourcePrecedence::UNUSED_MARK} in PHP. */
const UNUSED_MARK = "-";

/** What a field's row says on its right while its order is the one Tabularr ships. */
const DEFAULT_SUMMARY = "Default";

/** @returns {HTMLElement|null} */
function listEl() {
    return /** @type {HTMLElement|null} */ (document.getElementById("metadata-priority-list"));
}

/**
 * @param {HTMLElement|null} [list] A field's list, or the main list when omitted.
 * @returns {HTMLElement[]}
 */
function rows(list) {
    const target = list === undefined ? listEl() : list;
    return target ? /** @type {HTMLElement[]} */ ([...target.querySelectorAll(".metadata-priority-row")]) : [];
}

/**
 * @param {HTMLElement} row
 * @returns {boolean} whether the row follows its list's line of unused sources
 */
function isUnused(row) {
    const mark = row.parentElement?.querySelector("[data-metadata-unused]");
    return mark !== null && mark !== undefined && Boolean(mark.compareDocumentPosition(row) & Node.DOCUMENT_POSITION_FOLLOWING);
}

/**
 * Restamps the rank numbers and the disabled state of the first and last move buttons. It runs
 * after each move, so the DOM never disagrees with itself.
 */
function refreshRanks() {
    restamp(rows());
}

/**
 * Shows each field's note about a source while that source is first in the main list and the
 * field uses it.
 */
function refreshNotes() {
    const first = currentOrder()[0] ?? "";
    document.querySelectorAll("[data-metadata-field-note]").forEach(function (note) {
        const source = note instanceof HTMLElement ? note.dataset.metadataFieldNote || "" : "";
        const row = note.closest("[data-metadata-field]")
            ?.querySelector('.metadata-priority-row[data-metadata-source="' + CSS.escape(source) + '"]');
        note.toggleAttribute("hidden", source !== first || !(row instanceof HTMLElement) || isUnused(row));
    });
}

/**
 * @param {HTMLElement[]} all
 */
function restamp(all) {
    const used = all.filter((row) => !isUnused(row));
    all.forEach(function (row, index) {
        const rank = index + 1;
        const unused = !used.includes(row);
        row.classList.toggle("metadata-priority-row--unused", unused);
        const rankEl = row.querySelector("[data-metadata-rank]");
        if (rankEl) {
            rankEl.textContent = unused ? "" : String(rank);
        }
        const up = /** @type {HTMLButtonElement|null} */ (row.querySelector('[data-metadata-move="up"]'));
        const down = /** @type {HTMLButtonElement|null} */ (row.querySelector('[data-metadata-move="down"]'));
        if (up) {
            up.disabled = row.previousElementSibling === null;
        }
        if (down) {
            // A field keeps at least one source, so its only used one has no way down.
            down.disabled = index === all.length - 1 ? row.nextElementSibling === null || used.length === 1 : !unused && used.length === 1;
        }
    });
    refreshNotes();
}

/**
 * @param {HTMLElement|null} [list]
 * @returns {string[]} the current order, highest precedence first
 */
function currentOrder(list) {
    return rows(list).map(function (row) {
        return row.dataset.metadataSource || "";
    }).filter(Boolean);
}

/**
 * A list's order as its hidden field holds it: the sources highest first, with the mark where
 * the line of unused sources is.
 *
 * @param {HTMLElement} list
 * @returns {string}
 */
function postedOrder(list) {
    return [...list.children].map(function (item) {
        if (item instanceof HTMLElement && item.dataset.metadataSource) {
            return item.dataset.metadataSource;
        }
        return item.matches("[data-metadata-unused]") ? UNUSED_MARK : "";
    }).filter(Boolean).join(",");
}

/**
 * Writes a value into an order's hidden field and tells the page form, so the dirty tracker
 * sees the change. A hidden field fires no event of its own.
 *
 * @param {HTMLInputElement|null} input
 * @param {string} value
 */
function writeOrder(input, value) {
    if (!input || input.value === value) {
        return;
    }
    input.value = value;
    input.dispatchEvent(new Event("change", {bubbles: true}));
}

/** @returns {HTMLInputElement|null} the main list's hidden field */
function mainInput() {
    return /** @type {HTMLInputElement|null} */ (document.querySelector('input[data-metadata-order-of="metadata-priority-list"]'));
}

/**
 * @param {HTMLElement} field The field's `<details>` element.
 * @returns {HTMLInputElement|null} the field's hidden field
 */
function fieldInput(field) {
    return /** @type {HTMLInputElement|null} */ (field.querySelector('input[name^="field_order["]'));
}

/**
 * Writes a field's order after a move. The row says Default again when the order is back to
 * the one the page was drawn with and that one was the default, and says nothing otherwise.
 *
 * @param {HTMLElement} field The field's `<details>` element.
 */
function fieldMoved(field) {
    const list = /** @type {HTMLElement|null} */ (field.querySelector("[data-metadata-field-list]"));
    if (!list) {
        return;
    }
    const order = postedOrder(list);
    writeOrder(fieldInput(field), order);
    const summary = field.querySelector("[data-metadata-field-order]");
    if (summary) {
        summary.textContent = order === field.dataset.metadataDrawnOrder && field.dataset.metadataDrawnDefault === "1" ? DEFAULT_SUMMARY : "";
    }
    // What the order waited on was said of the order the page drew, which this move replaced.
    field.querySelector("[data-metadata-field-waits]")?.remove();
    const resetButton = /** @type {HTMLButtonElement|null} */ (field.querySelector("[data-metadata-field-reset]"));
    if (resetButton) {
        resetButton.disabled = false;
    }
}

/**
 * Makes a field follow the main order: its rows take the main list's order, every source is
 * used, and its hidden field is emptied, which the save reads as following Metadata Priority.
 *
 * @param {HTMLElement} field The field's `<details>` element.
 */
function resetField(field) {
    const list = /** @type {HTMLElement|null} */ (field.querySelector("[data-metadata-field-list]"));
    if (!list) {
        return;
    }
    const main = currentOrder();
    const fieldRows = rows(list);
    const rank = (/** @type {HTMLElement} */ row) => {
        const at = main.indexOf(row.dataset.metadataSource || "");
        return at === -1 ? main.length + fieldRows.indexOf(row) : at;
    };
    const mark = list.querySelector("[data-metadata-unused]");
    [...fieldRows].sort((a, b) => rank(a) - rank(b)).forEach((row) => list.append(row));
    if (mark) {
        list.append(mark);
    }
    restamp(rows(list));
    writeOrder(fieldInput(field), "");
    const summary = field.querySelector("[data-metadata-field-order]");
    if (summary) {
        summary.textContent = "metadataFieldShipsFollowing" in field.dataset ? DEFAULT_SUMMARY : "";
    }
    field.querySelector("[data-metadata-field-waits]")?.remove();
    const resetButton = /** @type {HTMLButtonElement|null} */ (field.querySelector("[data-metadata-field-reset]"));
    if (resetButton) {
        resetButton.disabled = true;
    }
}

/**
 * @param {HTMLElement} row
 * @param {"up"|"down"} direction
 */
function move(row, direction) {
    const fieldList = /** @type {HTMLElement|null} */ (row.closest("[data-metadata-field-list]"));
    const sibling = direction === "up" ? row.previousElementSibling : row.nextElementSibling;
    if (!(sibling instanceof HTMLElement)) {
        return;
    }
    if (direction === "up") {
        sibling.before(row);
    } else {
        sibling.after(row);
    }

    // Keep the keyboard on the button that was pressed rather than on whatever the DOM move
    // left focused, so repeated presses walk a row up the list.
    if (fieldList) {
        restamp(rows(fieldList));
        /** @type {HTMLButtonElement|null} */
        (row.querySelector('[data-metadata-move="' + direction + '"]'))?.focus();
        const field = /** @type {HTMLElement|null} */ (fieldList.closest("[data-metadata-field]"));
        if (field) {
            fieldMoved(field);
        }
        return;
    }
    refreshRanks();
    /** @type {HTMLButtonElement|null} */
    (row.querySelector('[data-metadata-move="' + direction + '"]'))?.focus();
    const list = listEl();
    if (list) {
        writeOrder(mainInput(), postedOrder(list));
    }
}

export function initMetadataPriority() {
    const sections = [document.getElementById("metadata-priority") || listEl(), document.getElementById("field-order")]
        .filter(/** @returns {section is HTMLElement} */ (section) => section !== null);
    if (sections.length === 0) {
        return;
    }

    // Each field remembers the order it was drawn with and whether that one was the default, so
    // a row moved back says Default again.
    document.querySelectorAll("[data-metadata-field]").forEach(function (field) {
        const list = field.querySelector("[data-metadata-field-list]");
        if (field instanceof HTMLElement && list instanceof HTMLElement) {
            field.dataset.metadataDrawnOrder = postedOrder(list);
            field.dataset.metadataDrawnDefault = field.querySelector("[data-metadata-field-order]")?.textContent === DEFAULT_SUMMARY ? "1" : "0";
        }
    });

    // One listener on each section serves the main list and every field list.
    sections.forEach((section) => section.addEventListener("click", onClick));
    refreshRanks();
}

/** @param {MouseEvent} event */
function onClick(event) {
    const target = /** @type {HTMLElement} */ (event.target);
    const reset = target.closest("[data-metadata-field-reset]");
    if (reset instanceof HTMLButtonElement && !reset.disabled) {
        const field = /** @type {HTMLElement|null} */ (reset.closest("[data-metadata-field]"));
        if (field) {
            resetField(field);
        }
        return;
    }
    const button = target.closest("[data-metadata-move]");
    if (!(button instanceof HTMLElement) || /** @type {HTMLButtonElement} */ (button).disabled) {
        return;
    }
    const row = /** @type {HTMLElement|null} */ (button.closest(".metadata-priority-row"));
    const direction = button.dataset.metadataMove === "up" ? "up" : "down";
    if (row) {
        move(row, direction);
    }
}
