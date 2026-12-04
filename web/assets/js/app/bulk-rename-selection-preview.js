/**
 * The selection preview of the bulk rename direct editor. While the editor holds a selection,
 * every other checked row highlights the characters the same splice would change there.
 *
 * The ranges go to the CSS Custom Highlight API, so the names keep their diff markup and a
 * browser without the API shows no preview.
 */

/** The highlight name the stylesheet styles with `::highlight()`. */
const HIGHLIGHT_NAME = "br-selection-preview";

/**
 * @typedef {Object} PreviewSplice
 * @property {"start"|"end"} anchor
 * @property {number} offset Code points between the anchor and the splice.
 * @property {number} remove Code points the splice covers.
 */

/** @type {Map<Element, Range>} */
const rangesByRow = new Map();

/**
 * The splice a selection in the editor describes, counted from the anchor, or null when the
 * selection is a caret.
 * @param {number} start Code point offset of the selection start.
 * @param {number} end Code point offset of the selection end.
 * @param {number} length Code points in the editable part the selection is in.
 * @param {"start"|"end"} anchor
 * @returns {PreviewSplice|null}
 */
function selectionSplice(start, end, length, anchor) {
    if (end <= start) {
        return null;
    }
    return {anchor, offset: anchor === "start" ? start : length - end, remove: end - start};
}

/**
 * The code point span a splice covers in an editable part, or null when it does not fit.
 * @param {PreviewSplice} splice
 * @param {number} length
 * @returns {[number, number]|null}
 */
function spliceSpan(splice, length) {
    if (splice.offset + splice.remove > length) {
        return null;
    }
    const start = splice.anchor === "start" ? splice.offset : length - splice.offset - splice.remove;
    return [start, start + splice.remove];
}

/**
 * A range over a non-empty code point span of an element's text, across the text nodes the
 * diff markup splits it into.
 * @param {Element} element
 * @param {number} start
 * @param {number} end
 * @returns {Range|null}
 */
function textRange(element, start, end) {
    const text = element.textContent || "";
    const chars = Array.from(text);
    const from = chars.slice(0, start).join("").length;
    const to = from + chars.slice(start, end).join("").length;
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    const range = document.createRange();
    let seen = 0;
    let started = false;
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        const size = (node.nodeValue || "").length;
        if (!started && from < seen + size) {
            range.setStart(node, from - seen);
            started = true;
        }
        if (started && to <= seen + size) {
            range.setEnd(node, to - seen);
            return range;
        }
        seen += size;
    }
    return null;
}

/**
 * The document's highlight for the preview, or null in a browser without the API.
 * @returns {Highlight|null}
 */
function previewHighlight() {
    if (typeof CSS === "undefined" || !CSS.highlights || typeof Highlight !== "function") {
        return null;
    }
    let highlight = CSS.highlights.get(HIGHLIGHT_NAME);
    if (!highlight) {
        highlight = new Highlight();
        CSS.highlights.set(HIGHLIGHT_NAME, highlight);
    }
    return highlight;
}

/**
 * Shows the splice on one row's new name, or nothing when it does not fit there.
 * @param {Element} row
 * @param {Element} nameEl The element whose text starts with the editable part.
 * @param {number|null} editableLength Code points in the row's editable part, or null when
 *     the name does not show it.
 * @param {PreviewSplice} splice
 */
function previewRow(row, nameEl, editableLength, splice) {
    const highlight = previewHighlight();
    if (!highlight) {
        return;
    }
    const previous = rangesByRow.get(row);
    if (previous) {
        highlight.delete(previous);
        rangesByRow.delete(row);
    }
    const span = editableLength === null ? null : spliceSpan(splice, editableLength);
    const range = span && span[1] > span[0] ? textRange(nameEl, span[0], span[1]) : null;
    if (range) {
        highlight.add(range);
        rangesByRow.set(row, range);
    }
}

/**
 * Removes the preview from the rows inside an element, or from every row.
 * @param {Element} [within]
 */
function clearSelectionPreview(within) {
    const highlight = previewHighlight();
    rangesByRow.forEach((range, row) => {
        if (!within || within.contains(row)) {
            highlight?.delete(range);
            rangesByRow.delete(row);
        }
    });
}

/**
 * The text the preview covers on a row, for a test or a diagnostic.
 * @param {Element} row
 * @returns {string|null}
 */
function previewedText(row) {
    return rangesByRow.get(row)?.toString() ?? null;
}

export {HIGHLIGHT_NAME, clearSelectionPreview, previewRow, previewedText, selectionSplice, spliceSpan, textRange};
