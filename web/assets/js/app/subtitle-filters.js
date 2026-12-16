/**
 * The Edit Subtitles filters: which subtitles they hide, and what the modal says about it.
 *
 * The filter bar's own controls hold the filters' state, so the state a person sees is the
 * state that applies. A filter hides rows and dims their chips, and never removes either.
 * Whatever it hides is named: the bar counts the hidden subtitles and says why, a file row's
 * status reads "1 of 7 subtitles", and a file whose subtitles are all hidden lists the reasons
 * in their place.
 */

import {formatCount, countText} from "app/count-formatter";
import {getComboboxFromElement} from "app/combobox";
import {controlName, hiddenSentence, offReason, paintHiddenLine, paintHiddenNote, searchReason} from "app/hidden-line";

/**
 * @typedef {{external: boolean, embedded: boolean, image_based: boolean, language: string, search: string}} FilterView
 * @typedef {"external"|"embedded"|"image_based"|"language"|"search"} FilterName
 */

/** The kind toggles, in the bar's order, with the name each shows. */
const KINDS = /** @type {const} */ ({external: "External", embedded: "Embedded", image_based: "Image-based"});

/** @type {FilterName[]} the order reasons are named in, which is the bar's */
const FILTER_NAMES = ["external", "embedded", "image_based", "language", "search"];

/** Filters that hide nothing, which Show All sets. @type {Readonly<FilterView>} */
export const SHOW_ALL = Object.freeze({external: true, embedded: true, image_based: true, language: "", search: ""});

/** The subtitle rows under `scope`. @param {ParentNode} scope @returns {HTMLElement[]} */
export function trackRows(scope) {
    return /** @type {HTMLElement[]} */ (Array.from(scope.querySelectorAll(".sm-row-track[data-source]")));
}

/** @param {ParentNode} root @param {string} kind @returns {HTMLElement | null} */
function kindToggle(root, kind) {
    return root.querySelector(`[data-action="subtitles.toggle-kind"][data-kind="${kind}"]`);
}

/** @param {ParentNode} root @returns {HTMLInputElement | null} */
function searchInput(root) {
    return root.querySelector(".sm-tools .search-field-input");
}

/**
 * The filters as the bar shows them.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} tree
 * @returns {FilterView}
 */
export function readFilters(root, tree) {
    const pressed = (/** @type {string} */ kind) => kindToggle(root, kind)?.getAttribute("aria-pressed") === "true";
    return {
        external: pressed("external"),
        embedded: pressed("embedded"),
        image_based: pressed("image_based"),
        language: String(tree.dataset.language || ""),
        search: searchInput(root)?.value ?? "",
    };
}

/**
 * Sets the bar's controls without remembering anything. A language the bar does not list is
 * read as every language.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} tree
 * @param {Partial<FilterView>} view
 */
export function writeFilters(root, tree, view) {
    Object.keys(KINDS).forEach((kind) => {
        const on = view[/** @type {keyof typeof KINDS} */ (kind)];
        if (on !== undefined) {
            kindToggle(root, kind)?.setAttribute("aria-pressed", on ? "true" : "false");
        }
    });
    if (view.language !== undefined) {
        const holder = root.querySelector(".sm-language");
        const combo = getComboboxFromElement(holder);
        const known = combo === null || view.language === "" || combo.getOptions().some((option) => option.value === view.language);
        tree.dataset.language = known ? view.language : "";
        combo?.setValue(tree.dataset.language, true);
    }
    const search = searchInput(root);
    if (view.search !== undefined && search) {
        search.value = view.search;
    }
}

/** Collects displayed cell values and tooltips, including active flag names. @param {HTMLElement} row */
function rowSearchText(row) {
    const cells = Array.from(row.querySelectorAll(".sm-nm, [data-col]"));
    const values = cells.flatMap((cell) => [cell.textContent || "", ...Array.from(cell.querySelectorAll("[data-tooltip], [title]"), (node) => node.getAttribute("data-tooltip") || node.getAttribute("title") || "")]);
    return [row.dataset.origin, row.dataset.language, ...values].join(" ").replace(/\s+/g, " ").toLowerCase();
}

/**
 * Whether the search finds the file itself, by its name or its status as the server wrote it.
 *
 * @param {HTMLElement} block
 * @param {string} text
 */
function fileMatches(block, text) {
    if (text === "") {
        return true;
    }
    const received = Number(block.dataset.receivedCount || 0);
    return [block.querySelector(".sm-ep")?.textContent, block.querySelector(".sm-ttl")?.textContent,
        block.querySelector(".sm-vn")?.getAttribute("title"), originalStatus(block),
        received > 0 ? `${formatCount(received)} received` : ""].join(" ").toLowerCase().includes(text);
}

/**
 * The filters that hide `row`, in the bar's order.
 *
 * @param {HTMLElement} row
 * @param {FilterView} view
 * @param {string} text the search, trimmed and in lower case
 * @param {boolean} fileFound whether the search finds the row's file
 * @returns {FilterName[]}
 */
function hidersOf(row, view, text, fileFound) {
    const origin = row.dataset.origin === "external" ? "external" : "embedded";
    /** @type {FilterName[]} */
    const hiders = [];
    if (!view[origin]) {
        hiders.push(origin);
    }
    if (!view.image_based && row.classList.contains("is-image")) {
        hiders.push("image_based");
    }
    // A VobSub file with several languages names each of them, with a space between.
    if (view.language !== "" && !(row.dataset.language || "").split(" ").includes(view.language)) {
        hiders.push("language");
    }
    if (!fileFound && !rowSearchText(row).includes(text)) {
        hiders.push("search");
    }
    return hiders;
}

/**
 * The filters as they would be with every one of `rows` shown. A filter that hides none of
 * them keeps its value.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} tree
 * @param {HTMLElement[]} rows
 * @returns {Partial<FilterView>}
 */
export function filtersShowing(root, tree, rows) {
    const view = readFilters(root, tree);
    const text = view.search.trim().toLowerCase();
    /** @type {Record<string, boolean | string>} */
    const change = {};
    rows.forEach((row) => {
        const block = row.closest("[data-video-block]");
        hidersOf(row, view, text, block instanceof HTMLElement && fileMatches(block, text))
            .forEach((name) => {
                change[name] = SHOW_ALL[name];
            });
    });
    return change;
}

/**
 * Why the named filters hide subtitles, in the bar's order.
 *
 * @param {Set<FilterName>} names
 * @param {FilterView} view
 * @param {HTMLElement} root
 * @returns {string[]} markup
 */
function reasonsOf(names, view, root) {
    return FILTER_NAMES.filter((filter) => names.has(filter)).map((filter) => {
        if (filter === "language") {
            const option = getComboboxFromElement(root.querySelector(".sm-language"))?.getOptions().find((item) => item.value === view.language);
            return `the language is ${controlName(option?.label ?? view.language)}`;
        }
        return filter === "search" ? searchReason(view.search) : offReason(KINDS[filter]);
    });
}

/** @param {HTMLElement} block */
function originalStatus(block) {
    if (block.dataset.status === undefined) {
        block.dataset.status = block.querySelector(".sm-row-video > .sm-stt")?.textContent ?? "";
    }
    return block.dataset.status;
}

/**
 * Writes a file row's status: the files received for it, else how many of its subtitles show,
 * else what the server wrote.
 *
 * @param {HTMLElement} block
 */
export function paintStatus(block) {
    const status = block.querySelector(".sm-row-video > .sm-stt");
    if (!status) {
        return;
    }
    const original = originalStatus(block);
    const received = Number(block.dataset.receivedCount || 0);
    const total = Number(block.dataset.trackCount || 0);
    const hidden = Number(block.dataset.hiddenCount || 0);
    const text = received > 0 ? `${formatCount(received)} received`
        : hidden > 0 ? `${formatCount(total - hidden)} of ${countText(total, "subtitle", "subtitles")}` : original;
    if (status.textContent !== text) {
        status.textContent = text;
    }
    status.classList.toggle("sm-has-received", received > 0);
}

/**
 * Dims a chip or a `+N` entry whose row is hidden, or restores it. A dimmed one shows its row
 * rather than checking it, so a dimmed entry is a plain item of its menu, and its tooltip says
 * what a click does.
 *
 * @param {HTMLElement} chip
 * @param {boolean} hidden
 */
function paintChip(chip, hidden) {
    if (chip.classList.contains("is-filtered") === hidden) {
        return;
    }
    chip.classList.toggle("is-filtered", hidden);
    chip.dataset.shownTitle ??= chip.dataset.tooltip ?? "";
    const title = chip.dataset.shownTitle;
    chip.dataset.tooltip = hidden ? `${title === "" ? "" : title + "\n"}Hidden by the filters. Click to show it.` : title;
    if (chip.classList.contains("menu-item")) {
        chip.setAttribute("role", hidden ? "menuitem" : "menuitemcheckbox");
        chip.removeAttribute("aria-checked");
    }
}

/**
 * Each toggle's count of the subtitles it covers, and the quiet look of one that covers none.
 *
 * @param {HTMLElement} root
 * @param {Record<keyof typeof KINDS, number>} counts
 */
function paintKindCounts(root, counts) {
    Object.entries(counts).forEach(([kind, count]) => {
        const toggle = kindToggle(root, kind);
        const label = toggle?.querySelector(".chip__count");
        toggle?.classList.toggle("chip--muted", count === 0);
        if (label) {
            label.textContent = formatCount(count);
        }
    });
}

/**
 * Hides the rows the filters leave out, dims their chips, and says what is hidden and why.
 *
 * A file leaves the list only when the search finds neither it nor any of its subtitles. One
 * whose subtitles the other filters hide stays, with a line that names them.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} tree
 */
export function applyFilterView(root, tree) {
    const view = readFilters(root, tree);
    const text = view.search.trim().toLowerCase();
    const counts = {external: 0, embedded: 0, image_based: 0};
    /** @type {Set<FilterName>} */
    const reasons = new Set();
    /** @type {Map<string, string>} the line for each set of reasons, which most files share */
    const lines = new Map();
    const sentence = (/** @type {number} */ hidden, /** @type {Set<FilterName>} */ names) => hiddenSentence(hidden, "subtitle", "subtitles", reasonsOf(names, view, root));
    let hiddenTotal = 0;
    let shownVideos = 0;
    const blocks = /** @type {HTMLElement[]} */ (Array.from(tree.querySelectorAll("[data-video-block]")));
    blocks.forEach((block) => {
        const fileFound = fileMatches(block, text);
        const rows = trackRows(block);
        /** @type {Set<string>} */
        const hiddenIds = new Set();
        /** @type {Set<FilterName>} */
        const blockReasons = new Set();
        let searchFound = fileFound;
        rows.forEach((row) => {
            counts[row.dataset.origin === "external" ? "external" : "embedded"]++;
            counts.image_based += row.classList.contains("is-image") ? 1 : 0;
            const hiders = hidersOf(row, view, text, fileFound);
            searchFound ||= !hiders.includes("search");
            const hidden = hiders.length > 0;
            if (hidden) {
                hiddenIds.add(String(row.dataset.source || ""));
                hiders.forEach((name) => blockReasons.add(name));
            }
            if (row.hidden !== hidden) {
                row.hidden = hidden;
            }
        });
        block.querySelectorAll(".sm-chips [data-source]").forEach((chip) => {
            paintChip(/** @type {HTMLElement} */ (chip), hiddenIds.has(String(/** @type {HTMLElement} */ (chip).dataset.source || "")));
        });
        block.hidden = !searchFound;
        shownVideos += searchFound ? 1 : 0;
        block.dataset.trackCount = String(rows.length);
        block.dataset.hiddenCount = String(hiddenIds.size);
        hiddenTotal += hiddenIds.size;
        blockReasons.forEach((name) => reasons.add(name));
        paintStatus(block);
        let line = "";
        if (rows.length > 0 && hiddenIds.size === rows.length) {
            const key = [rows.length, ...blockReasons].join(" ");
            line = lines.get(key) ?? sentence(rows.length, blockReasons);
            lines.set(key, line);
        }
        paintHiddenNote(block.querySelector(".sm-tracks"), line, {extra: "sm-hidden-note"});
    });
    paintKindCounts(root, counts);
    paintHiddenLine(root.querySelector("[data-subtitle-hidden]"), sentence(hiddenTotal, reasons));
    const empty = tree.querySelector("[data-subtitle-filter-empty]");
    if (empty instanceof HTMLElement) {
        empty.hidden = shownVideos > 0 || blocks.length === 0;
    }
}
