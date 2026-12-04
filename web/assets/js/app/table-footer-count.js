import {countNoun, formatCount} from "app/count-formatter";
/**
 * The media table footer's file counts, kept in step with the totals the canvas grid's blocks
 * count again.
 *
 * The server renders the counts into `[data-footer-files]` elements: `total` is every file the
 * result holds, and `noun` is the word after it. It does not count the folder headers a folder view interleaves. While an Also
 * Show mode shows files around the matches, `[data-footer-matches]` counts the files the
 * filter matches.
 *
 * A Folder view page that shows its rows before the view is counted renders
 * `[data-footer-count="pending"]` in place of the count, which the count replaces when the grid's
 * next request brings it, and which says so while a failed count waits to be asked for again.
 */

const TOTAL_SELECTOR = '#media-table-meta-summary [data-footer-files="total"]';
const NOUN_SELECTOR = '#media-table-meta-summary [data-footer-files="noun"]';
const MATCHES_SELECTOR = "#media-table-meta-summary [data-footer-matches]";
const PENDING_SELECTOR = "#media-table-meta-summary [data-footer-count]";

/** What the footer says while a count that failed waits to be asked for again. */
const COUNT_FAILED_TEXT = "Tabularr could not count the files and is trying again.";

/**
 * @param {Element|null} element
 * @param {number} count
 */
function writeCount(element, count) {
    if (element) {
        element.textContent = formatCount(Math.max(0, count));
    }
}

/**
 * Sets the total to what the server just counted for the current result.
 * @param {number} totalFiles
 */
export function setFooterFileTotal(totalFiles) {
    if (Number.isFinite(totalFiles) && totalFiles >= 0) {
        const pending = document.querySelector(PENDING_SELECTOR);
        if (pending) {
            const total = document.createElement("strong");
            total.dataset.footerFiles = "total";
            const noun = document.createElement("span");
            noun.dataset.footerFiles = "noun";
            pending.replaceWith("Showing ", total, " ", noun);
        }
        writeCount(document.querySelector(TOTAL_SELECTOR), totalFiles);
        const noun = document.querySelector(NOUN_SELECTOR);
        if (noun) {
            noun.textContent = countNoun(totalFiles, "file", "files");
        }
    }
}

/**
 * Sets the match count to what the server just counted for the current result.
 * @param {number} totalMatches
 */
export function setFooterMatchTotal(totalMatches) {
    if (Number.isFinite(totalMatches) && totalMatches >= 0) {
        writeCount(document.querySelector(MATCHES_SELECTOR), totalMatches);
    }
}

/**
 * Says that the count of a page shown before its count failed, while the grid asks for it again.
 * A footer that shows a count is left alone.
 */
export function setFooterCountFailed() {
    const pending = document.querySelector(PENDING_SELECTOR);
    if (pending instanceof HTMLElement) {
        pending.dataset.footerCount = "failed";
        pending.textContent = COUNT_FAILED_TEXT;
    }
}
