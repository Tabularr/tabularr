/**
 * The bulk-rename transform engine, which mirrors
 * App\Library\Rename\RenameRuleEngine in PHP.
 *
 * It computes the live preview in the bulk-rename modal, and the server recomputes the names
 * from the same rules before it touches the disk.
 *
 * The order of operations is kept in step with the PHP engine, and the shared parity vectors
 * in tests/Fixtures/rename-rule-vectors.json assert that the two agree. The extension is
 * split off first, unless includeExtension is set, and every step until the last runs on the
 * stem. Then removeCount characters are removed starting at removePosition, which is
 * 1-indexed. From the end, position 1 is the last character and the count runs left. Then
 * `find` is replaced with `replaceWith` as matchMode says. Literal and regex replace all, the
 * first or the last match, and a wildcard matches the whole stem. Then `insertText` goes in at
 * `insertPos`, counted from the start or the end, and `prefix` and `suffix` are applied.
 * Cleanup replaces the problematic path characters, removes the empty brackets, collapses
 * whitespace and trims. Character cleanup removes the diacritics and then replaces the
 * Unicode symbols. The case transform runs, then each standalone number shorter than
 * padNumbersWidth gains leading zeros, then the sequential number goes in as a prefix, as a
 * suffix or at a position counted as insertPos is. The extension is reattached last and its
 * own transform runs on it. Every position counts code points, as the PHP engine does.
 *
 * @typedef {Object} RenameRules
 * @property {string}  find
 * @property {string}  replaceWith
 * @property {boolean} caseSensitive
 * @property {"literal"|"wildcard"|"regex"} matchMode
 * @property {"all"|"first"|"last"} occurrence  A wildcard matches the whole name once and ignores it.
 * @property {number}  removePosition   1-indexed; 0 disables.
 * @property {number}  removeCount      Number of characters; 0 disables.
 * @property {"start"|"end"} removeFrom  The end removePosition counts from.
 * @property {string}  prefix
 * @property {string}  suffix
 * @property {string}  insertText
 * @property {number}  insertPos        0-indexed, clamped.
 * @property {"start"|"end"} insertFrom  The end insertPos counts from.
 * @property {boolean} cleanupProblematicChars
 * @property {string}  cleanupProblematicReplacement
 * @property {boolean} cleanupEmptyBrackets
 * @property {boolean} cleanupCollapseSpaces
 * @property {boolean} cleanupTrim
 * @property {boolean} normalizeDiacritics
 * @property {boolean} replaceSymbols
 * @property {string} symbolReplacement
 * @property {"keep"|"lower"|"upper"|"title"|"sentence"} caseTransform
 * @property {boolean} numberEnabled
 * @property {number}  numberStart
 * @property {number}  numberIncrement
 * @property {number}  numberPadding    Minimum 1.
 * @property {string}  numberSeparator  Literal separator; used on both sides at position.
 * @property {"prefix"|"suffix"|"pos"} numberPlacement
 * @property {number}  numberPos        0-indexed, clamped.
 * @property {"start"|"end"} numberPosFrom  The end numberPos counts from.
 * @property {boolean} numberRestartPerFolder  Each folder counts from numberStart again.
 * @property {"selection"|"name"|"modified"|"season_episode"} numberOrder  The order the numbers follow.
 * @property {boolean} padNumbers       Pad each standalone number to padNumbersWidth.
 * @property {number}  padNumbersWidth  Minimum 1.
 * @property {boolean} includeExtension
 * @property {"keep"|"lower"|"replace"} extTransform
 * @property {string}  extReplace       Normalized to a leading dot.
 * @property {CaseVocabulary} caseVocabulary  The words title and sentence case read.
 */

import {countText, formatCount} from "app/count-formatter";
import {compilePcre, expandPcreReplacement} from "app/pcre-pattern";

/**
 * The words title case reads, from RenameRuleEngine::caseVocabulary() through the dialog.
 * @typedef {Object} CaseVocabulary
 * @property {Record<string, string>} spellings  Each known spelling keyed by its lowercase form.
 * @property {string[]} audioCodecs  Codecs whose spelling carries a channel count after it.
 * @property {string[]} smallWords   Words title case keeps lowercase inside a phrase.
 */

/** @type {CaseVocabulary} */
const EMPTY_CASE_VOCABULARY = Object.freeze({spellings: {}, audioCodecs: [], smallWords: []});

/**
 * One file of a batch as numberIndexes() orders it, as App\Library\Rename\RenameNumberingFile
 * holds it. Season and episode are null for a file on no entry.
 * @typedef {Object} NumberingFile
 * @property {string} filename
 * @property {string} directory
 * @property {number} modified  The file's modification time in seconds.
 * @property {number|null} season
 * @property {number|null} episode
 */

/** A run of digits with a space, a hyphen, an underscore, a bracket or a name edge on both sides. */
const STANDALONE_NUMBER = /(?<![^ \-_()[\]{}])[0-9]+(?![^ \-_()[\]{}])/g;

/** A string PHP's is_numeric() accepts, which Cast::toInt() reads and otherwise replaces with the default. */
const PHP_NUMERIC_STRING = /^[ \t\n\r\v\f]*[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\r\v\f]*$/;

/** Windows-invalid filename characters plus the slash/NUL restrictions shared with Linux. */
const PROBLEMATIC_PATH_CHARS = /[<>:"\/\\|?*\u0000-\u001F\u007F]+/g;

/**
 * @param {string} filename
 * @param {boolean} includeExtension
 * @returns {[string, string]} [stem, extension] where extension includes the leading dot.
 */
function splitExtension(filename, includeExtension) {
    if (includeExtension) {
        return [filename, ""];
    }
    const dot = filename.lastIndexOf(".");
    if (dot <= 0) {
        return [filename, ""];
    }
    return [filename.slice(0, dot), filename.slice(dot)];
}

/**
 * The stem with `text` inserted at a 0-indexed position counted from `from`, clamped to the
 * stem. The position counts code points, as PHP's `mb_*` functions do.
 * @param {string} stem
 * @param {string} text
 * @param {number} pos
 * @param {"start"|"end"} from
 * @returns {string}
 */
function insertAt(stem, text, pos, from) {
    const chars = Array.from(stem);
    const offset = Math.max(0, Math.min(from === "end" ? chars.length - pos : pos, chars.length));
    return chars.slice(0, offset).join("") + text + chars.slice(offset).join("");
}

/**
 * @param {number} value
 * @param {number} width
 * @returns {string}
 */
function padNumber(value, width) {
    const sign = value < 0 ? "-" : "";
    let digits = String(Math.abs(value));
    while (digits.length < width) {
        digits = "0" + digits;
    }
    return sign + digits;
}

/**
 * @param {string} find
 * @returns {string}
 */
function escapeRegExp(find) {
    return find.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
}

/**
 * Normalizes a plain object keyed by form name into an engine {@link RenameRules} object.
 *
 * It mirrors the clamps and the enum fallbacks of PHP's RenameRules::fromArray(), so the
 * shared parity vectors agree. The modal builds one from the DOM values and the tests build
 * one directly. The case vocabulary is server data rather than a form value.
 *
 * @param {Record<string, unknown>} form
 * @param {CaseVocabulary} [caseVocabulary]
 * @returns {RenameRules}
 */
function rulesFromForm(form, caseVocabulary = EMPTY_CASE_VOCABULARY) {
    /** @param {string} key @param {string} [dflt] @returns {string} */
    const str = (key, dflt = "") => (form[key] !== undefined && form[key] !== null ? String(form[key]) : dflt);
    /** @param {string} key @param {number} dflt @returns {number} */
    const int = (key, dflt) => {
        const text = str(key, String(dflt));
        return PHP_NUMERIC_STRING.test(text) ? Math.trunc(Number(text.trim())) : dflt;
    };
    /** @param {string} key @returns {boolean} */
    const bool = (key) => {
        const v = form[key];
        return v === true || v === 1 || v === "1" || v === "true" || v === "on";
    };
    /** @param {string} v @param {string[]} allowed @param {string} dflt @returns {string} */
    const oneOf = (v, allowed, dflt) => (allowed.includes(v) ? v : dflt);
    /** @param {string} key @returns {"start"|"end"} */
    const countFrom = (key) => /** @type {"start"|"end"} */ (oneOf(str(key, "start"), ["start", "end"], "start"));

    let extReplace = str("ext_replace");
    if (extReplace !== "" && !extReplace.startsWith(".")) {
        extReplace = "." + extReplace;
    }

    return {
        find: str("find"),
        replaceWith: str("replace_with"),
        caseSensitive: bool("case_sensitive"),
        matchMode: /** @type {"literal"|"wildcard"|"regex"} */ (
            oneOf(str("match_mode", "literal"), ["literal", "wildcard", "regex"], "literal")
        ),
        occurrence: /** @type {"all"|"first"|"last"} */ (
            oneOf(str("occurrence", "all"), ["all", "first", "last"], "all")
        ),
        removePosition: Math.max(0, int("remove_position", 0)),
        removeCount: Math.max(0, int("remove_count", 0)),
        removeFrom: countFrom("remove_from"),
        prefix: str("prefix"),
        suffix: str("suffix"),
        insertText: str("insert_text"),
        insertPos: Math.max(0, int("insert_pos", 0)),
        insertFrom: countFrom("insert_from"),
        cleanupProblematicChars: bool("cleanup_problematic_chars"),
        cleanupProblematicReplacement: str("cleanup_problematic_replacement", "-"),
        cleanupEmptyBrackets: bool("cleanup_empty_brackets"),
        cleanupCollapseSpaces: bool("cleanup_collapse_spaces"),
        cleanupTrim: bool("cleanup_trim"),
        normalizeDiacritics: bool("normalize_diacritics"),
        replaceSymbols: bool("replace_symbols"),
        symbolReplacement: str("symbol_replacement", "-"),
        caseTransform: /** @type {"keep"|"lower"|"upper"|"title"|"sentence"} */ (
            oneOf(str("case_transform", "keep"), ["keep", "lower", "upper", "title", "sentence"], "keep")
        ),
        numberEnabled: bool("number_enabled"),
        numberStart: int("number_start", 1),
        numberIncrement: int("number_increment", 1),
        numberPadding: Math.max(1, int("number_padding", 1)),
        numberSeparator: str("number_separator"),
        numberPlacement: /** @type {"prefix"|"suffix"|"pos"} */ (
            oneOf(str("number_placement", "suffix"), ["prefix", "suffix", "pos"], "suffix")
        ),
        numberPos: Math.max(0, int("number_pos", 0)),
        numberPosFrom: countFrom("number_pos_from"),
        numberRestartPerFolder: bool("number_restart_per_folder"),
        numberOrder: /** @type {"selection"|"name"|"modified"|"season_episode"} */ (
            oneOf(str("number_order", "selection"), ["selection", "name", "modified", "season_episode"], "selection")
        ),
        padNumbers: bool("pad_numbers"),
        padNumbersWidth: Math.max(1, int("pad_numbers_width", 2)),
        includeExtension: bool("include_extension"),
        extTransform: /** @type {"keep"|"lower"|"replace"} */ (
            oneOf(str("ext_transform", "keep"), ["keep", "lower", "replace"], "keep")
        ),
        extReplace,
        caseVocabulary,
    };
}

/**
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyReplace(stem, rules) {
    if (rules.find === "") {
        return stem;
    }
    if (rules.matchMode === "regex") {
        return replaceRegex(stem, rules);
    }
    if (rules.matchMode === "wildcard") {
        return replaceWildcard(stem, rules);
    }
    return replaceLiteral(stem, rules);
}

/**
 * Replaces the literal matches occurrence names, found left to right without overlap.
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function replaceLiteral(stem, rules) {
    const re = new RegExp(escapeRegExp(rules.find), rules.caseSensitive ? "gu" : "giu");
    return spliceMatches(stem, Array.from(stem.matchAll(re)), rules.occurrence, () => rules.replaceWith);
}

/**
 * Replaces the matches occurrence names with the text replacement gives for each.
 * @param {string} stem
 * @param {RegExpExecArray[]} matches  Every match, left to right.
 * @param {"all"|"first"|"last"} occurrence
 * @param {(match: RegExpExecArray) => string} replacement
 * @returns {string}
 */
function spliceMatches(stem, matches, occurrence, replacement) {
    if (matches.length === 0) {
        return stem;
    }
    const chosen = occurrence === "all" ? matches
        : [occurrence === "first" ? matches[0] : matches[matches.length - 1]];
    let result = "";
    let end = 0;
    chosen.forEach((match) => {
        const offset = match.index ?? 0;
        result += stem.slice(end, offset) + replacement(match);
        end = offset + match[0].length;
    });
    return result + stem.slice(end);
}

/**
 * Replaces the regex matches occurrence names, expanding With as preg_replace does.
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function replaceRegex(stem, rules) {
    const compiled = compilePcre(rules.find, rules.caseSensitive);
    if ("error" in compiled) {
        // A pattern the preview cannot run changes nothing here, so the rest of the preview
        // keeps working, and the modal shows the error and blocks Apply through replaceError().
        return stem;
    }
    const matches = Array.from(stem.matchAll(compiled.regex));
    return spliceMatches(stem, matches, rules.occurrence, (match) => expandPcreReplacement(rules.replaceWith, match));
}

/**
 * Splits a wildcard pattern into characters, each flagged when it is a `*` or `?` wildcard.
 * A backslash before `*` or `?` makes that character literal and is dropped.
 * @param {string} pattern
 * @returns {Array<[string, boolean]>}
 */
function wildcardTokens(pattern) {
    const characters = Array.from(pattern);
    /** @type {Array<[string, boolean]>} */
    const tokens = [];
    for (let i = 0; i < characters.length; i++) {
        const character = characters[i];
        const next = characters[i + 1] ?? "";
        if (character === "\\" && (next === "*" || next === "?")) {
            tokens.push([next, false]);
            i++;
            continue;
        }
        tokens.push([character, character === "*" || character === "?"]);
    }
    return tokens;
}

/**
 * The number of unescaped `*` and `?` in a wildcard pattern.
 * @param {string} pattern
 * @returns {number}
 */
function wildcardCount(pattern) {
    return wildcardTokens(pattern).filter((token) => token[1]).length;
}

/**
 * Replaces the whole stem when it matches the wildcard pattern, and keeps it otherwise.
 *
 * Each `*` or `?` in With puts back the next capture of Find. A With that uses more captures
 * than Find makes changes nothing, and the modal blocks Apply through replaceError().
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function replaceWildcard(stem, rules) {
    if (wildcardCount(rules.replaceWith) > wildcardCount(rules.find)) {
        return stem;
    }
    const source = wildcardTokens(rules.find)
        .map(([token, isWildcard]) => (!isWildcard ? escapeRegExp(token) : (token === "*" ? "(.*?)" : "(.)")))
        .join("");
    const captures = new RegExp("^" + source + "$", rules.caseSensitive ? "su" : "sui").exec(stem);
    if (captures === null) {
        return stem;
    }
    let next = 1;
    return wildcardTokens(rules.replaceWith)
        .map(([token, isWildcard]) => (isWildcard ? (captures[next++] ?? "") : token))
        .join("");
}

/**
 * The message for a replace the engine cannot run, or null when it can, as
 * RenameRuleEngine::validate() returns.
 *
 * The engine treats either problem as a replace that changes nothing, which applyReplace
 * covers, so the modal uses this to show the error and block Apply rather than previewing
 * half the rules.
 * @param {RenameRules} rules
 * @returns {string|null}
 */
function replaceError(rules) {
    if (rules.find === "") {
        return null;
    }
    const compiled = rules.matchMode === "regex" ? compilePcre(rules.find, rules.caseSensitive) : null;
    if (compiled !== null && "error" in compiled) {
        return compiled.error === "invalid"
            ? "Invalid regular expression. Fix the pattern or set Match to Literal."
            : "The preview cannot run this regular expression. Rewrite it in simpler syntax or set Match to Literal.";
    }
    if (rules.matchMode === "wildcard") {
        const made = wildcardCount(rules.find);
        const used = wildcardCount(rules.replaceWith);
        if (used > made) {
            return "With uses " + countText(used, "wildcard", "wildcards") + " and Find has " + formatCount(made)
                + ". Remove the extra ones from With.";
        }
    }
    return null;
}

/**
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyCleanup(stem, rules) {
    if (rules.cleanupProblematicChars) {
        stem = stem.replace(PROBLEMATIC_PATH_CHARS, () => rules.cleanupProblematicReplacement);
    }
    if (rules.cleanupEmptyBrackets) {
        stem = stem.replace(/\(\s*\)|\[\s*\]|\{\s*\}/g, "");
    }
    if (rules.cleanupCollapseSpaces) {
        stem = stem.replace(/\s+/g, " ");
    }
    if (rules.cleanupTrim) {
        stem = stem.trim();
    }
    return stem;
}

/**
 * Removes the canonical diacritic marks without changing case or transliterating the script,
 * then replaces each run of Unicode symbols when that is asked for.
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyCharacterCleanup(stem, rules) {
    if (rules.normalizeDiacritics) {
        stem = stem
            .normalize("NFD")
            .replace(/(\p{Script=Latin})\p{M}+/gu, "$1")
            .normalize("NFC");
    }
    if (rules.replaceSymbols) {
        stem = stem.replace(/\p{S}[\p{S}\p{M}\u200D]*/gu, () => rules.symbolReplacement);
    }
    return stem;
}

/**
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyCase(stem, rules) {
    switch (rules.caseTransform) {
        case "lower":
            return stem.toLowerCase();
        case "upper":
            return stem.toUpperCase();
        case "title":
            return recase(stem, rules.caseVocabulary, false);
        case "sentence":
            return recase(stem, rules.caseVocabulary, true);
        default:
            return stem;
    }
}

/** A word for title and sentence case: letters, marks and digits, with inner apostrophes. */
const CASE_WORD = /[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:['’][\p{L}\p{M}\p{N}]+)*/gu;

/** The text before a word that starts a phrase, where a small word takes a capital. */
const PHRASE_START = /(?: - |[(\[]) *$/;

/**
 * The spelling of one lowercase word from the vocabulary's list and the audio, resolution and
 * 4K rules of App\Library\Release\MediaTokenSpellings::spell(), or null.
 * @param {string} lower
 * @param {CaseVocabulary} vocabulary
 * @returns {string|null}
 */
function spellWord(lower, vocabulary) {
    if (Object.hasOwn(vocabulary.spellings, lower)) {
        return vocabulary.spellings[lower];
    }
    if (vocabulary.audioCodecs.length > 0) {
        const audio = new RegExp("^(" + vocabulary.audioCodecs.join("|") + ")([0-9]+)$").exec(lower);
        if (audio !== null && Object.hasOwn(vocabulary.spellings, audio[1])) {
            return vocabulary.spellings[audio[1]] + audio[2];
        }
    }
    if (/^[0-9]{3,4}[pi]$/.test(lower)) {
        return lower;
    }
    if (/^[48]k$/.test(lower)) {
        return lower.toUpperCase();
    }
    return null;
}

/**
 * The spelling a word keeps in both title and sentence case, or null when no such rule matches.
 * @param {string} word
 * @param {CaseVocabulary} vocabulary
 * @returns {string|null}
 */
function fixedSpelling(word, vocabulary) {
    const lower = word.toLowerCase();
    const spelling = spellWord(lower, vocabulary);
    if (spelling !== null) {
        return spelling;
    }
    if (/^s\d+(?:e\d+)+$/.test(lower)) {
        return lower.toUpperCase();
    }
    if (/^\d+x\d+$/.test(lower)) {
        return lower;
    }
    return null;
}

/**
 * @param {string} lower
 * @returns {string}
 */
function capitalize(lower) {
    const [first = "", ...rest] = Array.from(lower);
    return first.toUpperCase() + rest.join("");
}

/**
 * Recases each word of the stem and keeps every character between words, as
 * RenameRuleEngine::recase() does.
 *
 * A word takes the first rule that matches it: a known spelling, an episode token, a word in
 * capitals in a name that also holds lowercase letters, a small word in title case, and last
 * a capital first letter. Sentence case lowercases every word after the first instead of the
 * last two rules. The first word is the first that holds a letter, and a word a fixed spelling
 * owns does not count toward lowercase.
 * @param {string} stem
 * @param {CaseVocabulary} vocabulary
 * @param {boolean} sentence
 * @returns {string}
 */
function recase(stem, vocabulary, sentence) {
    const words = Array.from(stem.matchAll(CASE_WORD));
    const fixed = words.map((match) => fixedSpelling(match[0], vocabulary));
    const holdsLowercase = words.some((match, index) => fixed[index] === null && /\p{Ll}/u.test(match[0]));
    const first = words.findIndex((match) => /\p{L}/u.test(match[0]));
    const smallWords = new Set(vocabulary.smallWords);

    let result = "";
    let end = 0;
    words.forEach((match, index) => {
        const word = match[0];
        const offset = match.index ?? 0;
        const gap = stem.slice(end, offset);
        result += gap + (fixed[index] ?? caseWord(word, index === first, gap, holdsLowercase, sentence, smallWords));
        end = offset + word.length;
    });
    return result + stem.slice(end);
}

/**
 * The text in title case, as RenameRuleEngine::titleCase() gives it to a case edit.
 * @param {string} text
 * @param {CaseVocabulary} vocabulary
 * @returns {string}
 */
function titleCase(text, vocabulary) {
    return recase(text, vocabulary, false);
}

/**
 * Cases one word that no fixed spelling owns.
 * @param {string} word
 * @param {boolean} first
 * @param {string} gap
 * @param {boolean} holdsLowercase
 * @param {boolean} sentence
 * @param {Set<string>} smallWords
 * @returns {string}
 */
function caseWord(word, first, gap, holdsLowercase, sentence, smallWords) {
    if (holdsLowercase && (word.match(/\p{Lu}/gu) || []).length >= 2 && !/\p{Ll}/u.test(word)) {
        return word;
    }
    const lower = word.toLowerCase();
    if (sentence) {
        return first ? capitalize(lower) : lower;
    }
    const startsPhrase = first || PHRASE_START.test(gap);
    if (!startsPhrase && smallWords.has(lower)) {
        return lower;
    }
    return capitalize(lower);
}

/**
 * @param {string} name
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyExtensionTransform(name, rules) {
    if (rules.extTransform === "keep") {
        return name;
    }
    const dot = name.lastIndexOf(".");
    if (dot <= 0) {
        return name;
    }
    const stem = name.slice(0, dot);
    const ext = name.slice(dot);
    if (rules.extTransform === "lower") {
        return stem + ext.toLowerCase();
    }
    if (rules.extTransform === "replace") {
        return stem + (rules.extReplace || "");
    }
    return name;
}

/**
 * Pads each standalone number shorter than the width with leading zeros, so `5.1` and `H.264`
 * stay as they are.
 * @param {string} stem
 * @param {RenameRules} rules
 * @returns {string}
 */
function applyPadNumbers(stem, rules) {
    if (!rules.padNumbers) {
        return stem;
    }
    return stem.replace(STANDALONE_NUMBER, (digits) => digits.padStart(Math.max(1, rules.padNumbersWidth | 0), "0"));
}

/**
 * Computes the new filename for one file with the 0-based number index `index`, which
 * numberIndexes() gives each file of a batch.
 * @param {string} filename
 * @param {RenameRules} rules
 * @param {number} index
 * @returns {string}
 */
function computeName(filename, rules, index) {
    const parts = splitExtension(filename, rules.includeExtension);
    let stem = parts[0];
    const extension = parts[1];

    const position = rules.removePosition | 0;
    const count = rules.removeCount | 0;
    if (position >= 1 && count >= 1) {
        const chars = Array.from(stem);
        const end = rules.removeFrom === "end" ? chars.length - position + 1 : position - 1 + count;
        const start = Math.max(0, Math.min(end - count, chars.length));
        stem = chars.slice(0, start).join("") + chars.slice(Math.max(0, Math.min(end, chars.length))).join("");
    }

    stem = applyReplace(stem, rules);

    if (rules.insertText !== "") {
        stem = insertAt(stem, rules.insertText, rules.insertPos | 0, rules.insertFrom);
    }

    stem = rules.prefix + stem + rules.suffix;

    stem = applyCleanup(stem, rules);
    stem = applyCharacterCleanup(stem, rules);
    stem = applyCase(stem, rules);
    stem = applyPadNumbers(stem, rules);

    if (rules.numberEnabled) {
        const value = (rules.numberStart | 0) + index * (rules.numberIncrement | 0);
        const number = padNumber(value, Math.max(1, rules.numberPadding | 0));
        if (rules.numberPlacement === "prefix") {
            stem = number + rules.numberSeparator + stem;
        } else if (rules.numberPlacement === "pos") {
            stem = insertAt(stem, rules.numberSeparator + number + rules.numberSeparator, rules.numberPos | 0, rules.numberPosFrom);
        } else {
            stem = stem + rules.numberSeparator + number;
        }
    }

    return applyExtensionTransform(stem + extension, rules);
}

/**
 * Compares two strings by code point, as PHP's strcmp() compares UTF-8 bytes.
 * @param {string} a
 * @param {string} b
 * @returns {number}
 */
function compareCodePoints(a, b) {
    const left = Array.from(a);
    const right = Array.from(b);
    for (let i = 0; i < Math.min(left.length, right.length); i++) {
        const difference = (left[i].codePointAt(0) ?? 0) - (right[i].codePointAt(0) ?? 0);
        if (difference !== 0) {
            return Math.sign(difference);
        }
    }
    return Math.sign(left.length - right.length);
}

/**
 * Compares two runs of digits by value, however long they are.
 * @param {string} a
 * @param {string} b
 * @returns {number}
 */
function compareDigits(a, b) {
    const left = a.replace(/^0+/, "");
    const right = b.replace(/^0+/, "");
    return Math.sign(left.length - right.length) || compareCodePoints(left, right);
}

/**
 * Compares two names so that `Ep 2` sorts before `Ep 10`, as RenameRuleEngine::naturalCompare().
 *
 * The names are compared lowercase in runs of digits and runs of other characters. Two digit
 * runs compare by value, and other runs by code point. Names equal by those rules compare by
 * their exact code points.
 * @param {string} a
 * @param {string} b
 * @returns {number}
 */
function naturalCompare(a, b) {
    const left = a.toLowerCase().match(/[0-9]+|[^0-9]+/g) ?? [];
    const right = b.toLowerCase().match(/[0-9]+|[^0-9]+/g) ?? [];
    for (let i = 0; i < Math.min(left.length, right.length); i++) {
        const compared = /^[0-9]/.test(left[i]) && /^[0-9]/.test(right[i])
            ? compareDigits(left[i], right[i])
            : compareCodePoints(left[i], right[i]);
        if (compared !== 0) {
            return compared;
        }
    }
    return Math.sign(left.length - right.length) || compareCodePoints(a, b);
}

/**
 * Compares two files in a numbering order other than selection, before the selection tie break.
 * @param {NumberingFile} a
 * @param {NumberingFile} b
 * @param {string} order
 * @returns {number}
 */
function compareForNumbering(a, b, order) {
    if (order === "modified" && a.modified !== b.modified) {
        return Math.sign(a.modified - b.modified);
    }
    const aHas = a.season !== null && a.episode !== null;
    const bHas = b.season !== null && b.episode !== null;
    if (order === "season_episode" && (aHas || bHas)) {
        if (!aHas || !bHas) {
            return aHas ? -1 : 1;
        }
        const episode = Math.sign(/** @type {number} */ (a.season) - /** @type {number} */ (b.season))
            || Math.sign(/** @type {number} */ (a.episode) - /** @type {number} */ (b.episode));
        if (episode !== 0) {
            return episode;
        }
    }
    return naturalCompare(a.filename, b.filename);
}

/**
 * The number index of each file in the batch, in the batch's own order, as
 * RenameRuleEngine::numberIndexes() gives it.
 *
 * The files take their numbers in numberOrder, and with numberRestartPerFolder each folder
 * counts from 0 again. Every order breaks a tie by name and then by selection order.
 * @param {NumberingFile[]} files
 * @param {RenameRules} rules
 * @returns {number[]}
 */
function numberIndexes(files, rules) {
    const order = files.map((_, index) => index);
    if (rules.numberOrder !== "selection") {
        order.sort((a, b) => compareForNumbering(files[a], files[b], rules.numberOrder) || a - b);
    }
    const indexes = files.map(() => 0);
    /** @type {Map<string, number>} */
    const next = new Map();
    order.forEach((key) => {
        const folder = rules.numberRestartPerFolder ? files[key].directory : "";
        indexes[key] = next.get(folder) ?? 0;
        next.set(folder, indexes[key] + 1);
    });
    return indexes;
}

/**
 * Computes the new names for a whole batch in selection order, where each file's number
 * index is its position.
 * @param {string[]} filenames
 * @param {RenameRules} rules
 * @returns {string[]}
 */
function computeBatch(filenames, rules) {
    return filenames.map((filename, index) => computeName(filename, rules, index));
}

/**
 * @typedef {Object} DiffSegment
 * @property {"same"|"del"|"ins"} kind
 * @property {string} text
 */

const graphemeSegmenter = typeof Intl.Segmenter === "function"
    ? new Intl.Segmenter("en", {granularity: "grapheme"})
    : null;

/**
 * Splits a filename into visible characters.
 *
 * Intl.Segmenter keeps an emoji sequence and a combining mark together, and Array.from is
 * the fallback that at least splits on code points.
 * @param {string} name
 * @returns {string[]}
 */
function splitCharacters(name) {
    const value = String(name);
    if (graphemeSegmenter === null) {
        return Array.from(value);
    }
    return Array.from(graphemeSegmenter.segment(value), (part) => part.segment);
}

/**
 * Diffs two names character by character.
 *
 * It returns contiguous segments marked `same` when they are in both, `del` when they are in
 * the old name alone, and `ins` when they are in the new one alone. The common edges are
 * removed before the edit-distance pass, so a one-rule rename stays cheap on a long filename.
 * A substitution is preferred over a shifted match, which keeps a change such as 09 to 10
 * aligned in place.
 *
 * @param {string} oldName
 * @param {string} newName
 * @returns {DiffSegment[]}
 */
function diffSegments(oldName, newName) {
    const a = splitCharacters(oldName);
    const b = splitCharacters(newName);
    let prefixLength = 0;
    while (prefixLength < a.length && prefixLength < b.length && a[prefixLength] === b[prefixLength]) {
        prefixLength++;
    }

    let aEnd = a.length;
    let bEnd = b.length;
    while (aEnd > prefixLength && bEnd > prefixLength && a[aEnd - 1] === b[bEnd - 1]) {
        aEnd--;
        bEnd--;
    }

    const oldMiddle = a.slice(prefixLength, aEnd);
    const newMiddle = b.slice(prefixLength, bEnd);
    const prefix = a.slice(0, prefixLength).join("");
    const suffix = a.slice(aEnd).join("");
    const n = oldMiddle.length;
    const m = newMiddle.length;

    // dp[x][y] = minimum edits needed to transform oldMiddle[x..] to newMiddle[y..].
    const dp = Array.from({length: n + 1}, () => new Array(m + 1).fill(0));
    for (let x = 0; x <= n; x++) {
        dp[x][m] = n - x;
    }
    for (let y = 0; y <= m; y++) {
        dp[n][y] = m - y;
    }
    for (let x = n - 1; x >= 0; x--) {
        for (let y = m - 1; y >= 0; y--) {
            if (oldMiddle[x] === newMiddle[y]) {
                dp[x][y] = dp[x + 1][y + 1];
                continue;
            }
            dp[x][y] = 1 + Math.min(dp[x + 1][y + 1], dp[x + 1][y], dp[x][y + 1]);
        }
    }

    /** @type {DiffSegment[]} */
    const segments = [];
    /** @param {"same"|"del"|"ins"} kind @param {string} text */
    const push = (kind, text) => {
        const last = segments[segments.length - 1];
        if (last && last.kind === kind) {
            last.text += text;
        } else {
            segments.push({kind, text});
        }
    };

    if (prefix !== "") {
        push("same", prefix);
    }

    let removed = "";
    let inserted = "";
    const flushChange = () => {
        if (removed !== "") {
            push("del", removed);
            removed = "";
        }
        if (inserted !== "") {
            push("ins", inserted);
            inserted = "";
        }
    };

    let x = 0;
    let y = 0;
    while (x < n && y < m) {
        if (oldMiddle[x] === newMiddle[y]) {
            flushChange();
            push("same", oldMiddle[x]);
            x++;
            y++;
        } else if (dp[x][y] === dp[x + 1][y + 1] + 1) {
            removed += oldMiddle[x];
            inserted += newMiddle[y];
            x++;
            y++;
        } else if (dp[x][y] === dp[x + 1][y] + 1) {
            removed += oldMiddle[x];
            x++;
        } else {
            inserted += newMiddle[y];
            y++;
        }
    }
    while (x < n) {
        removed += oldMiddle[x];
        x++;
    }
    while (y < m) {
        inserted += newMiddle[y];
        y++;
    }
    flushChange();

    if (suffix !== "") {
        push("same", suffix);
    }
    return segments;
}

/**
 * Builds the directory-scoped collision key for one file.
 *
 * The separator is a NUL byte, which is legal in neither a path nor a filename, so a
 * directory ending in a space cannot fuse with a name into the key of a different directory
 * and name pair. ("/x a", "b") and ("/x", "a b") therefore stay distinct.
 * @param {string} directory
 * @param {string} name
 * @returns {string}
 */
function conflictKey(directory, name) {
    return String(directory) + "\u0000" + String(name);
}

/**
 * Finds the target-name collisions in a set of computed names, scoped by directory.
 *
 * Two files collide only when they share a directory and a new name, and the returned set
 * holds every index that takes part in a collision.
 *
 * @param {string[]} directories  each file's directory, parallel to `newNames`
 * @param {string[]} newNames     each file's computed new name
 * @returns {Set<number>}
 */
function findConflicts(directories, newNames) {
    const buckets = new Map();
    newNames.forEach((name, i) => {
        const key = conflictKey(directories[i], name);
        if (!buckets.has(key)) {
            buckets.set(key, []);
        }
        buckets.get(key).push(i);
    });
    const conflicting = new Set();
    buckets.forEach((indices) => {
        if (indices.length > 1) {
            indices.forEach((/** @type {number} */ i) => conflicting.add(i));
        }
    });
    return conflicting;
}

/**
 * The name a sidecar takes when its video is renamed: the video's new stem, then the
 * sidecar's own remainder, as SidecarFiles::targetName() gives it.
 * @param {string} sidecar
 * @param {string} videoName
 * @param {string} newVideoName
 * @returns {string}
 */
function sidecarTarget(sidecar, videoName, newVideoName) {
    const [stem] = splitExtension(videoName, false);
    const [newStem] = splitExtension(newVideoName, false);
    return newStem + sidecar.slice(stem.length);
}

/**
 * Finds the collisions among the rows' new names and their sidecars' new names, scoped by
 * directory.
 *
 * A row collides as `findConflicts()` says, and also when a sidecar takes its new name. A
 * sidecar collides with any other new name and with a file in its folder that stays where
 * it is, which is a name in `folderNames` that no row and no moving sidecar holds now.
 *
 * @param {string[]} directories  each row's directory
 * @param {string[]} originals    each row's current name
 * @param {string[]} newNames     each row's new name
 * @param {Array<Array<{name: string, target: string}>>} sidecars  each row's moving sidecars
 * @param {Record<string, string[]>} folderNames  the file names each directory holds
 * @returns {{rows: Set<number>, sidecars: Set<string>, keys: Set<string>, trades: Set<number>}} the
 *     colliding rows, the colliding sidecars as `row:index`, one key per colliding name, and
 *     the rows that trade names in a circle, which are colliding rows too
 */
function findSidecarConflicts(directories, originals, newNames, sidecars, folderNames) {
    /** @type {Map<string, Array<{row: number, sidecar: number}>>} */
    const buckets = new Map();
    const add = (/** @type {string} */ key, /** @type {{row: number, sidecar: number}} */ owner) => {
        const bucket = buckets.get(key);
        if (bucket) {
            bucket.push(owner);
        } else {
            buckets.set(key, [owner]);
        }
    };
    newNames.forEach((name, row) => add(conflictKey(directories[row], name), {row, sidecar: -1}));
    sidecars.forEach((list, row) => list.forEach((move, sidecar) => add(conflictKey(directories[row], move.target), {row, sidecar})));

    /** @type {Set<string>} */
    const moving = new Set();
    originals.forEach((name, row) => moving.add(conflictKey(directories[row], name)));
    sidecars.forEach((list, row) => list.forEach((move) => moving.add(conflictKey(directories[row], move.name))));

    const result = {rows: new Set(), sidecars: new Set(), keys: new Set()};
    const mark = (/** @type {string} */ key, /** @type {{row: number, sidecar: number}} */ owner) => {
        result.rows.add(owner.row);
        result.keys.add(key);
        if (owner.sidecar >= 0) {
            result.sidecars.add(owner.row + ":" + owner.sidecar);
        }
    };
    buckets.forEach((owners, key) => {
        if (owners.length > 1) {
            owners.forEach((owner) => mark(key, owner));
        }
    });
    sidecars.forEach((list, row) => list.forEach((move, sidecar) => {
        const key = conflictKey(directories[row], move.target);
        const stays = (folderNames[directories[row]] || []).some((name) => conflictKey(directories[row], name) === key);
        if (stays && !moving.has(key)) {
            mark(key, {row, sidecar});
        }
    }));
    const trades = findTradedNames(directories, originals, newNames);
    trades.forEach((row) => mark(conflictKey(directories[row], newNames[row]), {row, sidecar: -1}));
    return /** @type {{rows: Set<number>, sidecars: Set<string>, keys: Set<string>, trades: Set<number>}} */ ({...result, trades});
}

/**
 * The rows whose new names are each other's in a circle, such as A to B and B to A.
 *
 * The task renames a file after the file that holds its new name, so names that shift along
 * all land, but in a circle every file waits for another and none of the names is ever free.
 *
 * @param {string[]} directories  each row's directory
 * @param {string[]} originals    each row's current name
 * @param {string[]} newNames     each row's new name
 * @returns {Set<number>}
 */
function findTradedNames(directories, originals, newNames) {
    /** @type {Map<string, number>} */
    const holders = new Map();
    originals.forEach((name, row) => {
        if (newNames[row] !== name) {
            holders.set(conflictKey(directories[row], name), row);
        }
    });
    /** @type {Set<number>} */
    const trades = new Set();
    newNames.forEach((name, start) => {
        /** @type {Set<number>} */
        const seen = new Set();
        let at = start;
        while (!seen.has(at)) {
            seen.add(at);
            const next = newNames[at] === originals[at] ? undefined : holders.get(conflictKey(directories[at], newNames[at]));
            if (next === undefined || next === at) {
                return;
            }
            at = next;
        }
        if (at === start) {
            trades.add(start);
        }
    });
    return trades;
}

/**
 * Splits recognized subtitle tags using the server's language and flag vocabulary.
 * @param {string} filename
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @returns {[string, string]} The filename without tags and the preserved suffix.
 */
function splitSubtitleTags(filename, vocabulary) {
    const [stem, extension] = splitExtension(filename, false);
    if (!vocabulary.extensions.includes(extension.slice(1).toLowerCase())) {
        return [filename, ""];
    }
    const words = new Set(vocabulary.words);
    const flags = new Set(vocabulary.flags);
    const segments = stem.split(".");
    let languageFound = false;
    while (segments.length > 1) {
        const word = (segments.at(-1) ?? "").trim().toLowerCase();
        const lookup = /^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/.test(word) ? word.split("-")[0] : word;
        if (!words.has(lookup)) {
            break;
        }
        if (!flags.has(word)) {
            if (languageFound) {
                break;
            }
            languageFound = true;
        }
        segments.pop();
    }
    const bareStem = segments.join(".");
    return [bareStem + extension, stem.slice(bareStem.length)];
}

/**
 * Restores the source tags on an entered or rendered name.
 * @param {string} name
 * @param {string} source
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @param {boolean} preserve
 * @returns {string}
 */
function restoreSubtitleTags(name, source, vocabulary, preserve) {
    const tags = preserve ? splitSubtitleTags(source, vocabulary)[1] : "";
    if (tags === "") {
        return name;
    }
    const [stem, extension] = splitExtension(splitSubtitleTags(name, vocabulary)[0], false);
    return stem + tags + extension;
}

/**
 * Applies rename rules while preserving the source subtitle tags.
 * @param {string} filename
 * @param {RenameRules} rules
 * @param {number} index
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @param {boolean} preserve
 * @returns {string}
 */
function computeSubtitleName(filename, rules, index, vocabulary, preserve) {
    const bare = preserve ? splitSubtitleTags(filename, vocabulary)[0] : filename;
    return restoreSubtitleTags(computeName(bare, rules, index), filename, vocabulary, preserve);
}

/**
 * Places the conflict number before the subtitle tags and extension.
 * @param {string} name
 * @param {number} number
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @param {boolean} preserve
 * @returns {string}
 */
function numberedConflictName(name, number, vocabulary, preserve) {
    const bare = preserve ? splitSubtitleTags(name, vocabulary)[0] : name;
    const [stem] = splitExtension(bare, false);
    return stem + "." + number + name.slice(stem.length);
}

/** The skip reason the worker logs and the preview shows for a name that lost its stem. */
const NO_NAME_REASON = "the rename would leave the file with no name";

/** The skip reason for direct edits that empty the editable part. */
const EMPTIED_REASON = "the edits would leave the file with no name";

/**
 * Whether a computed name leaves the file with no name, which the worker skips.
 *
 * A name that starts with a dot when the current name does not has lost its stem. A dotfile
 * stays a dotfile. App\Library\Rename\RenameTargetName holds the same rule.
 * @param {string} name
 * @param {string} current
 * @returns {boolean}
 */
function leavesNoName(name, current) {
    return name.startsWith(".") && !current.startsWith(".");
}

export {
    EMPTY_CASE_VOCABULARY,
    EMPTIED_REASON,
    NO_NAME_REASON,
    leavesNoName,
    computeSubtitleName,
    splitSubtitleTags,
    restoreSubtitleTags,
    numberedConflictName,
    computeName,
    computeBatch,
    naturalCompare,
    numberIndexes,
    conflictKey,
    findConflicts,
    findSidecarConflicts,
    sidecarTarget,
    replaceError,
    padNumber,
    splitExtension,
    rulesFromForm,
    diffSegments,
    titleCase,
};
