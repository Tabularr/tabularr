/**
 * Where the lines of a tooltip break, worked out before the tooltip shows, so it never jumps.
 *
 * A tooltip that fits on one line stays as it is. One that does not starts each sentence on a
 * line of its own, and no sentence ends with one word alone on its last line. A sentence ends at a
 * period, a question mark, or an exclamation mark that a space and a capital letter follow, so an
 * abbreviation in lower case or a number such as 3.5 does not end one, and neither does an initial
 * or a short form that comes before a name, such as "U.S." or "Mr.", so a name stays whole. Where a sentence's last line
 * would hold one word, the tooltip widens just enough to take that word up, up to `WIDEST_TOOLTIP`,
 * and where that is not enough, words move down from the line before, so the last line holds three
 * words, or two when three do not fit. A tooltip whose text holds its own line breaks keeps them.
 *
 * The layout is measured here rather than left to CSS `text-wrap: pretty`, because WebKitGTK and
 * older Safari, which draw the desktop windows, do not have it. The lines are put in the text as
 * line breaks, which the tooltip's `white-space: pre-line` keeps, so the browser draws exactly
 * the lines measured here.
 *
 * The functions are pure, and a caller passes the measure of a run of text on one line, which
 * app/tooltip takes from a canvas set to the tooltip's font. A text the chip tooltip draws in a
 * table cell cannot widen its column, so `glueLastWords` holds the last two words of each of its
 * texts together instead.
 */

/**
 * The widest a tooltip grows to take up a word that would stand alone, in px, border included.
 * The stylesheet's limit is 280 px, and 40 px more takes up a word of most lengths.
 */
export const WIDEST_TOOLTIP = 320;

/** How few words a sentence's last line holds at the least, and how many it holds when they fit. */
const FEWEST_LAST_WORDS = 2;
const BEST_LAST_WORDS = 3;

/**
 * The end of a sentence: its mark, with a closing quote or parenthesis after it, then the space
 * before the next sentence, whose first letter, after an opening quote or parenthesis, is a capital.
 */
const SENTENCE_END = /([.?!]["”’)]?)\s+(?=["“‘(]?\p{Lu})/gu;

/**
 * A word whose period marks it as short rather than ending a sentence, when a capital follows: an
 * initial or a run of them, such as "J." or "U.S.", and the short forms that come before a name,
 * such as "Mr." or "St.", because titles, people, and places are named that way.
 */
const ABBREVIATION = /^(?:(?:\p{L}\.)*\p{L}|Mr|Mrs|Ms|Mx|Dr|St|Jr|Sr|Mt|Ft|Lt|Sgt|Capt|Col|Gen|Gov|Prof|Rev|Hon|Vs|Vol|No|Pt|Ep|Bros)$/u;

/** A no-break space, which holds the two words on either side of it on one line. */
const NO_BREAK_SPACE = " ";

/**
 * @typedef {(text: string) => number} Measure The width of a run of text on one line, in px.
 * @typedef {{lines: string[], width: number}} TooltipLines The lines, and the width they need at most.
 */

/**
 * The sentences of a text, each with its words.
 *
 * @param {string} text
 * @returns {string[][]}
 */
export function sentencesOf(text) {
    const trimmed = text.trim();
    return trimmed.replace(SENTENCE_END, (found, mark, at) => {
        const word = trimmed.slice(0, at).split(/\s/).pop()?.replace(/^["“‘(]+/, "") ?? "";
        return mark === "." && ABBREVIATION.test(word) ? found : mark + "\n";
    }).split("\n")
        .map((sentence) => sentence.split(/\s+/).filter((word) => word !== ""))
        .filter((words) => words.length > 0);
}

/**
 * The lines of one sentence filled word by word, as the browser fills them: a line takes the next
 * word while it still fits. A word wider than a whole line stands on a line of its own.
 *
 * @param {string[]} words
 * @param {Measure} measure
 * @param {number} width
 * @returns {string[][]}
 */
export function wrapWords(words, measure, width) {
    /** @type {string[][]} */
    const lines = [];
    /** @type {string[]} */
    let line = [];
    for (const word of words) {
        if (line.length > 0 && measure([...line, word].join(" ")) > width) {
            lines.push(line);
            line = [];
        }
        line.push(word);
    }
    if (line.length > 0) {
        lines.push(line);
    }
    return lines;
}

/**
 * Whether a sentence's last line holds one word alone under a line before it.
 *
 * @param {string[][]} lines
 */
function endsAlone(lines) {
    return lines.length > 1 && lines[lines.length - 1].length < FEWEST_LAST_WORDS;
}

/**
 * Moves words down from the line before the last, so the last holds three words, or two where
 * three do not fit on it or would leave the line before with one. Lines that cannot change stay.
 *
 * @param {string[][]} lines
 * @param {Measure} measure
 * @param {number} width
 * @returns {string[][]}
 */
export function moveWordsDown(lines, measure, width) {
    if (!endsAlone(lines)) {
        return lines;
    }
    const before = lines[lines.length - 2];
    const last = lines[lines.length - 1];
    for (let count = BEST_LAST_WORDS - last.length; count >= FEWEST_LAST_WORDS - last.length; count--) {
        const kept = before.slice(0, before.length - count);
        const moved = [...before.slice(before.length - count), ...last];
        if (kept.length >= FEWEST_LAST_WORDS && measure(moved.join(" ")) <= width) {
            return [...lines.slice(0, -2), kept, moved];
        }
    }
    return lines;
}

/**
 * The lines a tooltip's text is drawn in, or null when it is drawn as it is: on one line, or in
 * the lines its own line breaks make.
 *
 * @param {string} text
 * @param {Measure} measure
 * @param {number} width The width of the text at the stylesheet's limit, in px.
 * @param {number} widest The width of the text at `WIDEST_TOOLTIP`, in px.
 * @returns {TooltipLines|null}
 */
export function tooltipLines(text, measure, width, widest) {
    if (text.includes("\n") || measure(text.trim()) <= width) {
        return null;
    }
    const sentences = sentencesOf(text);
    for (let at = Math.floor(width); at <= widest; at++) {
        const wrapped = sentences.map((words) => wrapWords(words, measure, at));
        if (!wrapped.some(endsAlone)) {
            return {lines: wrapped.flat().map((line) => line.join(" ")), width: at};
        }
    }
    const lines = sentences.flatMap((words) => moveWordsDown(wrapWords(words, measure, width), measure, width));
    return {lines: lines.map((line) => line.join(" ")), width};
}

/**
 * A text with its last two words held together, so a line that wraps it never ends with one
 * word alone, where it holds three words or more. A text of one or two words stays as it is.
 *
 * @param {string} text
 * @returns {string}
 */
export function glueLastWords(text) {
    const space = text.trimEnd().search(/\s+\S+\s*$/);
    if (space < 0 || text.trim().split(/\s+/).length < BEST_LAST_WORDS) {
        return text;
    }
    return text.slice(0, space) + text.slice(space).replace(/^\s+/, NO_BREAK_SPACE);
}
