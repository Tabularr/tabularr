/**
 * Joins the words of a markup string that read wrong when a line ends between them.
 *
 * The twin of App\Web\Presenters\NoBreakText, and both read the cases in
 * tests/Fixtures/no-break-text.json. A short word that starts a sentence joins the word after
 * it, and so does a short word it joined, so no sentence begins with a word left alone at a
 * line's end. A number joins the word after it, so a value never leaves its unit. The join is
 * a no-break space in place of the space. An icon counts as a word, so the spaces on either
 * side of it stay two. Tags, entities and the text of `code`, `kbd`, `pre`, `samp`, `script`,
 * `style` and `textarea` are kept as they are.
 */

/** The longest first word of a sentence, in characters, that joins the word after it. */
export const SENTENCE_START_MAX = 5;

/** The longest word a sentence's first word joined that joins the next word in turn. */
export const FOLLOWER_MAX = 2;

/** Elements whose text is kept exactly. */
const VERBATIM = new Set(["code", "kbd", "pre", "samp", "script", "style", "textarea"]);

/** Elements that end the run of words before them, so no join crosses them. */
const BREAKS = new Set([
    "address", "article", "aside", "blockquote", "br", "button", "dd", "div", "dl", "dt", "figure", "footer",
    "form", "h1", "h2", "h3", "h4", "h5", "h6", "header", "hr", "input", "li", "ol", "p", "section", "select",
    "table", "td", "th", "tr", "ul",
]);

/** Elements that draw something with no text of their own, which read as a word. */
const ATOMS = new Set(["i", "img", "svg"]);

const ENTITY = /&(?:#\d+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/g;

/**
 * @typedef {{kind: "word" | "space" | "break", text: string, part: number, offset: number, length: number}} Item
 */

/**
 * The markup with its joined spaces written as `&nbsp;`.
 *
 * @param {string} html Markup the caller built and escaped.
 * @returns {string}
 */
export function noBreakHtml(html) {
    if (html === "" || !/[ \t\r\n\f]/.test(html)) {
        return html;
    }
    const parts = html.split(/(<[^>]*>)/);

    // Each item is a word, a space or a break. A space records where it sits in parts.
    /** @type {Item[]} */
    const items = [];
    let verbatim = 0;
    parts.forEach((part, index) => {
        if (index % 2 === 1) {
            const tag = tagName(part);
            if (VERBATIM.has(tag.name)) {
                verbatim = Math.max(0, verbatim + (tag.closing ? -1 : 1));
                items.push(item("break"));
            } else if (BREAKS.has(tag.name)) {
                items.push(item("break"));
            } else if (!tag.closing && ATOMS.has(tag.name) && items[items.length - 1]?.kind !== "word") {
                // An icon after a space is a word of its own. Glued to a word, it is part of it.
                items.push(item("word"));
            }
            return;
        }
        if (verbatim > 0) {
            return;
        }
        for (const match of part.matchAll(/[ \t\r\n\f]+|[^ \t\r\n\f]+/g)) {
            const chunk = match[0];
            const last = items[items.length - 1];
            if (/^[ \t\r\n\f]/.test(chunk)) {
                items.push(item("space", "", index, match.index ?? 0, chunk.length));
            } else if (last && last.kind === "word") {
                // No space came between, as across an inline tag, so it is the same word.
                last.text += chunk;
            } else {
                items.push(item("word", chunk));
            }
        }
    });

    /** @type {Map<number, Array<[number, number, string]>>} */
    const edits = new Map();
    for (const spaces of joins(items)) {
        // The gap's first space becomes `&nbsp;` and the rest go.
        spaces.forEach((space, position) => {
            const list = edits.get(space.part) || [];
            list.push([space.offset, space.length, position === 0 ? "&nbsp;" : ""]);
            edits.set(space.part, list);
        });
    }
    if (edits.size === 0) {
        return html;
    }
    for (const [index, list] of edits) {
        list.sort((a, b) => b[0] - a[0]);
        for (const [offset, length, replacement] of list) {
            parts[index] = parts[index].slice(0, offset) + replacement + parts[index].slice(offset + length);
        }
    }
    return parts.join("");
}

/**
 * One word, space or break.
 *
 * @param {Item["kind"]} kind
 * @returns {Item}
 */
function item(kind, text = "", part = 0, offset = 0, length = 0) {
    return {kind, text, part, offset, length};
}

/**
 * The spaces of each gap that joins, one list per gap.
 *
 * A sentence's first word joins when it is short. A short word it joined joins the next word
 * in turn, once. A number joins a word that starts like a unit. A word that ends a sentence
 * joins nothing.
 *
 * @param {Item[]} items
 * @returns {Item[][]}
 */
function joins(items) {
    /** @type {Item[][]} */
    const found = [];
    /** @type {string | null} */
    let before = null;
    /** @type {string | null} */
    let word = null;
    /** @type {Item[]} */
    let spaces = [];
    let onward = false;
    for (const entry of items) {
        if (entry.kind === "break") {
            [before, word, spaces, onward] = [null, null, [], false];
        } else if (entry.kind === "space") {
            if (word !== null) {
                spaces.push(entry);
            }
        } else {
            const next = entry.text;
            if (word !== null) {
                const start = before !== null && endsSentence(before) && length(word) <= SENTENCE_START_MAX;
                const join = !endsSentence(word) && (start || onward || (isNumber(word) && startsUnit(next)));
                if (join) {
                    found.push(spaces);
                }
                onward = join && start && !onward && length(next) <= FOLLOWER_MAX;
            }
            [before, word, spaces] = [word, next, []];
        }
    }
    return found;
}

/**
 * @param {string} tag
 * @returns {{name: string, closing: boolean}}
 */
function tagName(tag) {
    const match = /^<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9-]*)/.exec(tag);
    return match ? {name: match[2].toLowerCase(), closing: match[1] === "/"} : {name: "", closing: false};
}

/**
 * The word's length as read, an entity counting as one character.
 *
 * @param {string} word
 * @returns {number}
 */
function length(word) {
    return [...word.replace(ENTITY, "x")].length;
}

/**
 * A word ending in a full stop, a question mark or an exclamation mark, before any closing quote.
 *
 * @param {string} word
 * @returns {boolean}
 */
function endsSentence(word) {
    return /[.!?](?:["')\]’”»]|&(?:quot|apos|rsquo|rdquo|raquo|#0*39|#x0*27);)*$/u.test(word);
}

/**
 * @param {string} word
 * @returns {boolean}
 */
function isNumber(word) {
    return /^[+\-−]?\d(?:[\d.,]*\d)?$/u.test(word);
}

/**
 * A word a number's unit can be: it starts with a letter, a percent or a degree sign.
 *
 * @param {string} word
 * @returns {boolean}
 */
function startsUnit(word) {
    return /^(?:\p{L}|%|°|&(?:deg|percnt);)/u.test(word);
}
