/**
 * The text of a WebVTT cue as a person edits it, and the same text as the file writes it, so the
 * video of the Edit step shows an unsaved cue as the saved file will.
 *
 * The same rules run on the server, in `WebVttCueText`, whose docblock says why each is there, and
 * one list of examples in tests/Fixtures/webvtt-cue-text.json holds the two to each other.
 */

/** What follows an ampersand that opens a character reference. */
const REFERENCE_REST = "(?:[A-Za-z][A-Za-z0-9]*|#[0-9]+|#[xX][0-9A-Fa-f]+);";

/** What follows a less-than sign that opens a tag of any name, or a time inside the cue. */
const TAG_REST = String.raw`\/?(?:[A-Za-z][^<>\n]*|\d[\d:.]*)>`;

const NO_REFERENCE = `(?!${REFERENCE_REST})`;

const NO_TAG = `(?!${TAG_REST})`;

const KNOWN_REFERENCE = /^&(?:amp|lt|gt|nbsp|lrm|rlm|#[0-9]+|#[xX][0-9A-Fa-f]+);$/;

const KNOWN_TAG = /^<(?:\/?(?:c|i|b|u|ruby|rt|v|lang)(?:[.\s][^<>\n]*)?|(?:\d{2,}:)?\d{2}:\d{2}\.\d{3})>$/;

/** A time inside a cue's text, which shows the words after it from that time on. */
const TIME = /<(?:(\d+):)?(\d{2}):(\d{2})\.(\d{3})>/g;

/**
 * The text a person edits.
 *
 * @param {string} written
 * @returns {string}
 */
export function shownText(written) {
    return written
        .replace(/(?<=\n)&nbsp;(?=\n)/g, "")
        .replaceAll("&gt;", ">")
        .replace(new RegExp("&lt;" + NO_TAG, "g"), "<")
        .replace(new RegExp("&amp;" + NO_REFERENCE, "g"), "&");
}

/**
 * The text as the file writes it.
 *
 * @param {string} shown
 * @param {string} [before] the text the person was shown, whose tags and references stay what they
 *   were, or "" for a cue the person inserted
 * @returns {string}
 */
export function writtenText(shown, before = "") {
    const kept = (/** @type {string} */ markup, /** @type {RegExp} */ known) => known.test(markup) || (markup.length > 1 && before.includes(markup));
    return shown.replace(/\r\n?/g, "\n").replace(/^\n+|\n+$/g, "")
        .replace(new RegExp(`<(?:${TAG_REST})?`, "g"), (tag) => kept(tag, KNOWN_TAG) ? tag : `&lt;${tag.slice(1)}`)
        .replace(new RegExp(`&(?:${REFERENCE_REST})?`, "g"), (reference) => kept(reference, KNOWN_REFERENCE) ? reference : `&amp;${reference.slice(1)}`)
        .replaceAll("-->", "--&gt;")
        .replace(/(?<=\n)[ \t]*(?=\n)/g, "&nbsp;");
}

/**
 * The text with each time inside it moved by this much, never to before 0.
 *
 * @param {string} text
 * @param {number} by milliseconds, later when positive
 * @returns {string}
 */
export function withMovedTimes(text, by) {
    return text.replace(TIME, (_, hours, minutes, seconds, millis) => {
        const ms = Math.max(0, ((Number(hours ?? 0) * 60 + Number(minutes)) * 60 + Number(seconds)) * 1000 + Number(millis) + by);
        const two = (/** @type {number} */ value) => String(value).padStart(2, "0");
        const hour = Math.floor(ms / 3600000);
        return `<${hours !== undefined || hour > 0 ? `${two(hour)}:` : ""}${two(Math.floor(ms / 60000) % 60)}:${two(Math.floor(ms / 1000) % 60)}.${String(ms % 1000).padStart(3, "0")}>`;
    });
}

/** A letter of a script written from right to left, and one of any other script. */
const RIGHT_TO_LEFT = /[\p{Script=Arabic}\p{Script=Hebrew}\p{Script=Syriac}\p{Script=Thaana}\p{Script=Nko}]/u;
const LETTER = /\p{L}/u;

/**
 * The direction a box of a cue's text is laid out in. The browser finds it by itself, for each line,
 * from the first letter. In a cue with tags that would be a letter of a tag, as the `i` of `<i>`, so
 * there the words decide, and the box takes their direction as a whole.
 *
 * @param {string} text
 * @returns {"auto" | "rtl" | "ltr"}
 */
export function cueDirection(text) {
    const words = text.replace(/\{[^}]*\}|<[^<>\n]*>|&[A-Za-z]+;/g, "");
    const first = words === text ? null : LETTER.exec(words)?.[0] ?? null;
    if (first === null) {
        return "auto";
    }
    return RIGHT_TO_LEFT.test(first) ? "rtl" : "ltr";
}
