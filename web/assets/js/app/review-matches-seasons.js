/**
 * Metadata Matches' comparison picker and the season tables it marks.
 *
 * The picker's first dropdown is the baseline every season table on the page compares against,
 * tagged Baseline, and the second is the order compared with it, tagged Compared, whose seasons
 * that differ are marked in blue. Each table row names the picker's keys it answers
 * to, `disk`, `tvdb`, `tmdb`, and `best`, and each cell carries its count, so the marks and the
 * counts above each table are drawn here without a request.
 *
 * Both dropdowns start on Choose an Order, which compares nothing, so the tables first show their
 * plain values. The tags, the blue cells, the counts, and the lines under the dropdowns show only
 * once both are chosen, and the swap button waits for two choices. A pair the person chose is
 * remembered in this browser and held in this module for the visit, so a view, a search, or a row
 * swapped in later draws with the same pair even where the browser refuses storage.
 *
 * In an Episode Matching card each order's name opens its menu, which `toggleOrderMenu()` places
 * in the window under the name, because the table scrolls sideways inside a box that would cut a
 * menu off at its edge. After Set in Tabularr or its Undo the card is drawn again with the button
 * that now stands where the pressed one did carrying what it did, which `showDone()` shows as a
 * toast beside it before it gives that button the focus.
 */
import {registerActions} from "app/actions";
import {badgeHtml} from "app/badge";
import {countNoun, formatCount} from "app/count-formatter";
import {isolate} from "app/core";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor} from "app/popover-anchor";
import {dismissToast, toast} from "app/toast";

/** Each toast `showDone` put up that may still show, with the element it was shown beside. */
const doneToasts = new Map();

const STORAGE_KEY = "review_matches_compare_pair";

/**
 * Where the pair was kept before the picker started blank, which a browser forgets once, so a
 * pair it chose for a person by default is not taken for one the person chose.
 */
const OLD_STORAGE_KEY = "review_matches_compare";

/** What the picker offers, by key, as the dropdowns name them. */
export const PICKS = {
    disk: "On Disk",
    tvdb: "TVDB Aired",
    tmdb: "TMDB Aired",
    best: "TMDB Order That Fits Best",
};

/**
 * What a table says when the series has no row for a choice. On Disk always has one.
 *
 * @type {Record<string, string>}
 */
const LACKING = {
    tvdb: "Tabularr holds no TVDB Aired order for this series",
    tmdb: "Tabularr holds no TMDB Aired order for this series",
    best: "No TMDB order of this series is counted yet",
};

/** The pair the picker starts on: nothing on either side, so the tables compare nothing. */
export const BLANK_PAIR = Object.freeze({base: "", target: ""});

/** @type {{base: string, target: string}|null} */
let held = null;

/**
 * @param {unknown} value
 * @returns {value is keyof typeof PICKS}
 */
function isPick(value) {
    return typeof value === "string" && Object.hasOwn(PICKS, value);
}

/**
 * Whether both sides of a pair name a choice, which is when the tables compare.
 *
 * @param {{base: string, target: string}} pair
 * @returns {boolean}
 */
export function isComplete(pair) {
    return isPick(pair.base) && isPick(pair.target);
}

/** @returns {{base: string, target: string}} The pair of this visit, else the one this browser remembered, else the blank pair. */
export function currentPair() {
    if (held) {
        return held;
    }
    try {
        localStorage.removeItem(OLD_STORAGE_KEY);
        const [base, target] = String(localStorage.getItem(STORAGE_KEY) || "").split(":");
        if (isPick(base) && isPick(target)) {
            return {base, target};
        }
    } catch {
        // A browser that refuses storage starts on the blank pair.
    }
    return {...BLANK_PAIR};
}

/**
 * Holds the pair for the visit and marks every table and picker on the page with it. Only a pair
 * whose two sides are chosen is remembered in this browser, and a side set back to Choose an
 * Order forgets the pair remembered before.
 *
 * @param {{base: string, target: string}} pair
 */
export function choosePair(pair) {
    held = {base: isPick(pair.base) ? pair.base : "", target: isPick(pair.target) ? pair.target : ""};
    try {
        if (isComplete(held)) {
            localStorage.setItem(STORAGE_KEY, `${held.base}:${held.target}`);
        } else {
            localStorage.removeItem(STORAGE_KEY);
        }
    } catch {
        // The pair still holds for this visit.
    }
    for (const block of document.querySelectorAll("[data-season-block]")) {
        if (block instanceof HTMLElement) {
            markSeasons(block, held);
        }
    }
    for (const picker of document.querySelectorAll("[data-season-picker]")) {
        if (picker instanceof HTMLElement) {
            showPair(picker, held);
        }
    }
}

/** Forgets the pair of this visit, for a test. */
export function forgetPair() {
    held = null;
}

/**
 * @param {HTMLElement} picker
 * @param {{base: string, target: string}} pair
 */
function showPair(picker, pair) {
    const complete = isComplete(pair);
    for (const select of picker.querySelectorAll("select[data-season-pick]")) {
        if (select instanceof HTMLSelectElement) {
            select.value = select.dataset.seasonPick === "target" ? pair.target : pair.base;
        }
    }
    for (const note of picker.querySelectorAll("[data-season-note]")) {
        if (note instanceof HTMLElement) {
            note.hidden = !complete;
        }
    }
    const swap = picker.querySelector("[data-season-swap]");
    if (swap instanceof HTMLButtonElement) {
        swap.disabled = !complete;
    }
}

/**
 * The row a key names: the first row that answers to it.
 *
 * @param {HTMLElement} block
 * @param {string} key
 * @returns {HTMLTableRowElement|null}
 */
function rowOf(block, key) {
    for (const row of block.querySelectorAll("tr[data-season-row]")) {
        if (row instanceof HTMLTableRowElement && String(row.dataset.seasonRow || "").split(" ").includes(key)) {
            return row;
        }
    }
    return null;
}

/**
 * @param {HTMLTableRowElement} row
 * @returns {Map<number, number>} The count of each season.
 */
function countsOf(row) {
    const counts = new Map();
    for (const cell of row.querySelectorAll("td[data-season]")) {
        if (cell instanceof HTMLElement) {
            counts.set(Number(cell.dataset.season), Number(cell.dataset.count || 0));
        }
    }
    return counts;
}

/**
 * Whether a season differs between the two rows. Two orders differ where they count a season
 * differently. Against On Disk, a season differs where it holds more files than the order lists,
 * because a count of files is lower than the order's wherever an episode is missing.
 *
 * @param {number} base The count the row compared against holds.
 * @param {number} target The count the marked row holds.
 * @param {"base"|"target"|""} disk Which of the two is On Disk, or "" for neither.
 * @returns {boolean}
 */
export function seasonDiffers(base, target, disk) {
    if (disk === "base") {
        return base > target;
    }
    if (disk === "target") {
        return target > base;
    }
    return base !== target;
}

/**
 * What the badges above a table say for one pair, from the counts of its two rows.
 *
 * `onlyIn` names TheTVDB's row and the row of the TMDB order Tabularr uses when the pair holds
 * TheTVDB's row, the other row is not the one Tabularr uses, and that order differs from TheTVDB
 * in a numbered season. Different Seasons lists a series by that order, so where the pair finds
 * no season that differs, the table says the seasons differ only in that order.
 *
 * @param {{baseName: string, targetName: string, base: Map<number, number>, target: Map<number, number>, disk: "base"|"target"|"", onlyIn?: {tvdb: string, used: string}|null}} pair
 * @returns {{text: string, marked: boolean}[]}
 */
export function marksText({baseName, targetName, base, target, disk, onlyIn = null}) {
    const seasons = [...new Set([...base.keys(), ...target.keys()])].sort((a, b) => a - b);
    const real = seasons.filter((season) => season > 0);
    const differs = (season) => seasonDiffers(base.get(season) ?? 0, target.get(season) ?? 0, disk);
    const differ = real.filter(differs);
    const specials = seasons.includes(0) && differs(0);
    const order = disk === "base" ? targetName : baseName;
    const badges = [];
    if (disk !== "") {
        if (differ.length === 0 && !specials) {
            badges.push({text: `Every season has room for its files in ${order}`, marked: false});
        } else if (differ.length === 1) {
            badges.push({text: `Season ${differ[0]} holds more files than ${order} lists`, marked: true});
        } else if (differ.length > 1) {
            badges.push({text: `${formatCount(differ.length)} seasons hold more files than ${order} lists`, marked: true});
        }
        if (specials) {
            badges.push({text: `The specials hold more files than ${order} lists`, marked: true});
        }
        return badges;
    }
    if (differ.length === 0 && onlyIn) {
        badges.push({text: `The seasons differ from ${onlyIn.tvdb} only in ${onlyIn.used}, the TMDB order Tabularr uses for this series`, marked: false});
    } else if (differ.length === 0 && !specials) {
        badges.push({text: "No season differs", marked: false});
    } else if (differ.length > 0) {
        badges.push({
            text: `${formatCount(differ.length)} of ${formatCount(real.length)} ${countNoun(real.length, "season", "seasons")} ${differ.length === 1 ? "differs" : "differ"}`,
            marked: true,
        });
    }
    if (specials) {
        badges.push({text: "The specials differ", marked: true});
    }
    return badges;
}

/**
 * TheTVDB's row and the row of the TMDB order Tabularr uses, by name, when the pair compares
 * TheTVDB's row with another TMDB row and the order Tabularr uses differs from TheTVDB in a
 * numbered season, which is the comparison that lists a series in Different Seasons. Specials
 * are left out, as that list leaves them out. Null otherwise, and always in a table without a
 * row for the order Tabularr uses, such as the Episode Orders area's.
 *
 * @param {HTMLElement} block
 * @param {{base: string, target: string}} pair
 * @param {HTMLTableRowElement} baseRow
 * @param {HTMLTableRowElement} targetRow
 * @returns {{tvdb: string, used: string}|null}
 */
function onlyInUsed(block, pair, baseRow, targetRow) {
    const tvdbRow = pair.base === "tvdb" ? baseRow : pair.target === "tvdb" ? targetRow : null;
    const otherRow = tvdbRow === baseRow ? targetRow : baseRow;
    const usedRow = rowOf(block, "used");
    if (!tvdbRow || !usedRow || usedRow === otherRow || usedRow === tvdbRow || pair.base === "disk" || pair.target === "disk") {
        return null;
    }
    const tvdb = countsOf(tvdbRow);
    const used = countsOf(usedRow);
    const seasons = [...new Set([...tvdb.keys(), ...used.keys()])].filter((season) => season > 0);
    if (!seasons.some((season) => seasonDiffers(tvdb.get(season) ?? 0, used.get(season) ?? 0, ""))) {
        return null;
    }
    return {tvdb: tvdbRow.dataset.seasonName || "", used: usedRow.dataset.seasonName || ""};
}

/**
 * Marks one table's cells for a pair and writes the counts above it.
 *
 * @param {HTMLElement} block
 * @param {{base: string, target: string}} pair
 */
export function markSeasons(block, pair) {
    for (const cell of block.querySelectorAll("td.is-mark")) {
        cell.classList.remove("is-mark");
    }
    for (const tag of block.querySelectorAll("[data-season-tag]")) {
        tag.textContent = "";
        tag.classList.remove("pm-seasons__tag--compared");
    }
    const marks = block.querySelector("[data-season-marks]");
    if (!isComplete(pair)) {
        if (marks) {
            marks.innerHTML = "";
        }
        return;
    }
    const baseRow = rowOf(block, pair.base);
    const targetRow = rowOf(block, pair.target);
    /** @type {{text: string, marked: boolean}[]} */
    let badges;
    if (!baseRow || !targetRow) {
        badges = [{text: LACKING[baseRow ? pair.target : pair.base] || "", marked: false}];
    } else if (baseRow === targetRow) {
        badges = [{text: `Both choices are ${isolate(baseRow.dataset.seasonName || "")} for this series`, marked: false}];
    } else {
        const disk = pair.base === "disk" ? "base" : pair.target === "disk" ? "target" : "";
        const base = countsOf(baseRow);
        const target = countsOf(targetRow);
        badges = marksText({baseName: baseRow.dataset.seasonName || "", targetName: targetRow.dataset.seasonName || "", base, target, disk, onlyIn: onlyInUsed(block, pair, baseRow, targetRow)});
        for (const cell of targetRow.querySelectorAll("td[data-season]")) {
            if (cell instanceof HTMLElement) {
                const season = Number(cell.dataset.season);
                cell.classList.toggle("is-mark", seasonDiffers(base.get(season) ?? 0, target.get(season) ?? 0, disk));
            }
        }
        const baseTag = baseRow.querySelector("[data-season-tag]");
        const targetTag = targetRow.querySelector("[data-season-tag]");
        if (baseTag) {
            baseTag.textContent = "Baseline";
        }
        if (targetTag) {
            targetTag.textContent = "Compared";
            targetTag.classList.add("pm-seasons__tag--compared");
        }
    }
    if (marks) {
        marks.innerHTML = badges.map(({text, marked}) => badgeHtml(text, {small: true, tone: marked ? "info" : ""})).join("");
    }
}

/**
 * Marks a season table's box while it is scrolled sideways. The names of its rows stay in place
 * while the seasons pass under them, so a line beside the names shows then, where half a value
 * cut at their edge would otherwise read as a word of its own, and no line shows while nothing
 * passes under them.
 *
 * @param {HTMLElement} box
 */
export function markScrolled(box) {
    box.classList.toggle("is-scrolled", box.scrollLeft > 0);
}

// A scroll does not bubble, so one listener in the capture phase serves every table, including
// those a view, a search, or a page swaps in later.
document.addEventListener("scroll", (event) => {
    const box = event.target;
    if (box instanceof HTMLElement && box.classList.contains("pm-seasons-box")) {
        markScrolled(box);
    }
}, {capture: true, passive: true});

/**
 * The order menu that is open: its name button, its menu, and its handle in the menu controller.
 *
 * @type {{button: HTMLElement, menu: HTMLElement, handle: import("app/menu-controller").MenuHandle}|null}
 */
let openOrder = null;

/** Closes the open order menu, if one is open, without moving the focus. */
export function closeOrderMenu() {
    if (!openOrder) {
        return;
    }
    const {button, menu, handle} = openOrder;
    openOrder = null;
    handle.release();
    menu.hidden = true;
    button.classList.remove("is-open");
    button.setAttribute("aria-expanded", "false");
}

/**
 * Opens the menu of an order's name under it, or closes it when it is open. A row chosen in it
 * closes it, after the row's own click has run, so a dialog the row opens is not drawn behind an
 * open menu.
 *
 * @param {HTMLElement} button the order's name
 */
export function toggleOrderMenu(button) {
    const id = button.getAttribute("aria-controls");
    const menu = id ? document.getElementById(id) : null;
    const wasOpen = openOrder?.button === button;
    closeOrderMenu();
    if (wasOpen || !(menu instanceof HTMLElement)) {
        return;
    }
    menu.hidden = false;
    pinPopoverToAnchor(button, menu, {gap: 2});
    button.classList.add("is-open");
    button.setAttribute("aria-expanded", "true");
    if (menu.dataset.closesOnPick !== "1") {
        menu.dataset.closesOnPick = "1";
        menu.addEventListener("click", (event) => {
            const row = event.target instanceof Element ? event.target.closest(".menu-item") : null;
            if (row && !row.matches(":disabled, [aria-disabled='true']")) {
                closeOrderMenu();
            }
        });
    }
    openOrder = {
        button,
        menu,
        handle: openMenu({
            element: menu,
            anchor: button,
            dismiss: closeOrderMenu,
            returnFocus: button,
        }),
    };
}

/**
 * The block an order's toast sits under: the last of the season table and the notes under it,
 * before the ways out, so the toast covers neither those notes, the hint above the table, nor
 * the side bar, and runs from the left edge the name shares with them. A card with no ways out
 * keeps the toast under the name.
 *
 * @param {HTMLElement} name
 * @returns {HTMLElement}
 */
function underSeasons(name) {
    const above = name.closest("[data-match-target]")?.querySelector(".pm-ways-head")?.previousElementSibling;
    return above instanceof HTMLElement && !above.hidden ? above : name;
}

/**
 * Shows what Set in Tabularr or its Undo did as a toast beside the button that now stands where
 * the pressed one did, under the season table and its notes for an order's name, and gives that
 * button the focus, once the card drawn again is in the page.
 * The button forgets the message, so a later mount of the same card shows it no more. A holder
 * that is hidden, where the card has no such button, leaves the toast to the corner.
 *
 * @param {HTMLElement} element
 */
export function showDone(element) {
    const message = element.dataset.doneNotice || "";
    const tone = element.dataset.doneTone === "error" ? "error" : "success";
    delete element.dataset.doneNotice;
    delete element.dataset.doneTone;
    element.removeAttribute("data-on-mount");
    if (message === "") {
        return;
    }
    if (!element.hidden) {
        element.focus({preventScroll: true});
    }
    dismissOutdated();
    let shown;
    if (element.hidden) {
        shown = toast[tone](message, {placement: "stack"});
    } else if (element.classList.contains("pm-seasons__pick--menu")) {
        shown = toast[tone](message, {anchor: underSeasons(element), side: "below-start"});
    } else {
        shown = toast[tone](message, {anchor: element});
    }
    doneToasts.set(shown, element);
}

/**
 * Takes away each toast of an earlier Use or Undo whose card was drawn again since, which the
 * element it was shown beside leaving the page tells, because the card no longer shows what it
 * says, so the toast of a Use never stands beside the toast of the Undo that reversed it.
 */
function dismissOutdated() {
    for (const [shown, beside] of doneToasts) {
        if (!shown.isConnected) {
            doneToasts.delete(shown);
        } else if (!beside.isConnected) {
            doneToasts.delete(shown);
            dismissToast(shown);
        }
    }
}

registerActions({
    "review-matches.done-toast": (element) => showDone(element),
    "review-matches.order-menu": (button) => toggleOrderMenu(button),
    "review-matches.season-picker-mount": (picker) => showPair(picker, currentPair()),
    "review-matches.season-pick": (select) => {
        const picker = select.closest("[data-season-picker]");
        const pair = {...currentPair()};
        for (const each of picker?.querySelectorAll("select[data-season-pick]") ?? []) {
            if (each instanceof HTMLSelectElement) {
                pair[each.dataset.seasonPick === "target" ? "target" : "base"] = isPick(each.value) ? each.value : "";
            }
        }
        choosePair(pair);
    },
    "review-matches.season-swap": () => {
        const pair = currentPair();
        if (isComplete(pair)) {
            choosePair({base: pair.target, target: pair.base});
        }
    },
    "review-matches.seasons-mount": (block) => markSeasons(block, currentPair()),
});
