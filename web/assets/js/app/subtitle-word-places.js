/**
 * Where a text stands in the text of a cue, for Find Next and Replace All of the Edit step: every place it
 * is written, or with Whole Words on only the places where it is no part of a longer word.
 *
 * A word is made of letters, their accents, and digits of any script. An apostrophe between two of them is
 * part of the word, so "can" is not found in "can't", and one at the start or the end of a word is a quotation
 * mark. A tag is no part of a word and is not searched: its name is never found, and a word goes on over a
 * tag that stands inside it, as in "wo<i>rd</i>".
 */

const WORD = /[\p{L}\p{M}\p{N}]/u;

const APOSTROPHE = /['\u2019]/;

/** The tags of SubRip and WebVTT, those of ASS, and the line breaks and spaces ASS writes as codes. */
const MARKUP = /<\/?[A-Za-z][^<>\n]*>|\{\\[^{}\n]*\}|\\[Nnh]/g;

/**
 * @param {string} text
 * @param {string} find
 * @param {boolean} [whole] whether only whole words are found
 * @returns {number[]} where each match starts, from the left, none of them inside another
 */
export function wordPlaces(text, find, whole = false) {
    /** @type {number[]} */
    const places = [];
    if (find === "") {
        return places;
    }
    const seen = whole ? visible(text) : null;
    for (let at = text.indexOf(find); at >= 0;) {
        const isFound = seen === null || isWhole(seen, find, at);
        if (isFound) {
            places.push(at);
        }
        at = text.indexOf(find, at + (isFound ? find.length : 1));
    }
    return places;
}

/**
 * Puts the replacement at every place of the text.
 *
 * @param {string} text
 * @param {number[]} places
 * @param {number} length how long the text found is
 * @param {string} replace
 * @returns {string}
 */
export function replacedAt(text, places, length, replace) {
    let made = "";
    let from = 0;
    for (const at of places) {
        made += text.slice(from, at) + replace;
        from = at + length;
    }
    return made + text.slice(from);
}

/**
 * The letters a viewer sees, each with where it stands in the text, and the stretches that are markup. A line
 * break written as a code counts as a space.
 *
 * @typedef {{markup: [number, number][], letters: {at: number, to: number, letter: string}[]}} Visible
 * @param {string} text
 * @returns {Visible}
 */
function visible(text) {
    /** @type {Visible} */
    const seen = {markup: [], letters: []};
    const add = (/** @type {number} */ from, /** @type {number} */ to) => {
        for (let at = from; at < to;) {
            const letter = String.fromCodePoint(text.codePointAt(at) ?? 0);
            seen.letters.push({at, to: at + letter.length, letter});
            at += letter.length;
        }
    };
    let from = 0;
    for (const match of text.matchAll(MARKUP)) {
        const to = match.index + match[0].length;
        add(from, match.index);
        seen.markup.push([match.index, to]);
        if (match[0].startsWith("\\")) {
            seen.letters.push({at: match.index, to, letter: " "});
        }
        from = to;
    }
    add(from, text.length);
    return seen;
}

/**
 * @param {Visible} seen
 * @param {string} find
 * @param {number} at
 * @returns {boolean} whether the match at this place is no part of a longer word and of no tag
 */
function isWhole({markup, letters}, find, at) {
    const to = at + find.length;
    if (markup.some(([from, end]) => at < end && to > from && (at > from || to < end))) {
        return false;
    }
    const first = letters.findIndex((one) => one.at >= at);
    const after = letters.findIndex((one) => one.at >= to);
    const next = after < 0 ? letters.length : after;
    const own = first < 0 ? [] : letters.slice(first, next);
    if (own.length === 0) {
        return true;
    }
    const isWord = (/** @type {number} */ index) => WORD.test(letters[index]?.letter ?? "");
    const isJoined = (/** @type {number} */ index, /** @type {number} */ by) => isWord(index) || (APOSTROPHE.test(letters[index]?.letter ?? "") && isWord(index + by));
    return !(isWord(first) && isJoined(first - 1, -1)) && !(isWord(next - 1) && isJoined(next, 1));
}
