/**
 * The size check every Import from File shares: the tag sets', and the column, filter, style, and
 * tracks builders'. A picked file past the limit is refused by its name and size and never read,
 * because a box of tens of megabytes stops the tab, and a pasted text past it is refused before
 * anything is sent. The page carries the limit the server reads, `ImportLimit::MOST_BYTES`, as
 * `data-most-bytes` on the dialog or its file picker, so the dialog and the server refuse at the
 * same size.
 */
import {format as formatBytes} from "app/byte-formatter";

/**
 * The limit an element carries as `data-most-bytes`, or 0 when it carries none, which checks nothing.
 *
 * @param {Element|null|undefined} element
 * @returns {number}
 */
export function mostBytesOf(element) {
    const most = element instanceof HTMLElement ? Number(element.dataset.mostBytes || 0) : 0;

    return Number.isFinite(most) && most > 0 ? most : 0;
}

/**
 * The bytes a text in a box weighs as UTF-8, with the LF line ends the box holds.
 *
 * @param {string} text
 * @returns {number}
 */
export function textBytes(text) {
    return new Blob([text]).size;
}

/**
 * Why an import of this many bytes is refused, or "" when it is not, as "huge.json is 25.32 MB, and
 * a tag set takes at most 2.00 MB." The limit has the size's two decimals, so a text one byte past it
 * does not read as the same size as the limit.
 *
 * @param {number} bytes
 * @param {number} most the limit, where 0 refuses nothing
 * @param {string} named what the sentence starts with, such as a file's name or "The tag set"
 * @param {string} kind what takes the limit, such as "a tag set"
 * @returns {string}
 */
export function importTooLarge(bytes, most, named, kind) {
    return most > 0 && bytes > most ? named + " is " + formatBytes(bytes) + ", and " + kind + " takes at most " + formatBytes(most) + "." : "";
}
