/**
 * Runs a PHP PCRE pattern and replacement in JavaScript, as RenameRuleEngine runs them.
 *
 * The server compiles the Find pattern with the `u` flag and replaces through preg_replace.
 * compilePcre() translates the pattern into a JavaScript RegExp with the same meaning:
 * Unicode `\w`, `\d`, `\s` and `\b`, inline option settings, `\Q...\E`, Python named groups,
 * literal braces and escaped punctuation. A construct JavaScript cannot express is reported as
 * unsupported rather than as invalid. expandPcreReplacement() expands the With text as
 * preg_replace does.
 */

/** @typedef {{error: "invalid"|"unsupported"}} PcreError */
/** @typedef {{regex: RegExp}|PcreError} CompiledPcre */

/** PCRE `\w` with the `u` flag, which turns on Unicode properties. */
const WORD = "\\p{L}\\p{N}\\p{Mn}\\p{Pc}";
const DIGIT = "\\p{Nd}";
const SPACE = "\\t\\n\\v\\f\\r\\x85\\u180e\\p{Z}";

/** @type {Record<string, string>} */
const OUTSIDE_CLASS = {
    w: "[" + WORD + "]",
    W: "[^" + WORD + "]",
    d: "[" + DIGIT + "]",
    D: "[^" + DIGIT + "]",
    s: "[" + SPACE + "]",
    S: "[^" + SPACE + "]",
    b: "(?:(?<=[" + WORD + "])(?![" + WORD + "])|(?<![" + WORD + "])(?=[" + WORD + "]))",
    B: "(?:(?<=[" + WORD + "])(?=[" + WORD + "])|(?<![" + WORD + "])(?![" + WORD + "]))",
    A: "(?<![\\s\\S])",
    z: "(?![\\s\\S])",
    Z: "(?=\\n?(?![\\s\\S]))",
};

/** @type {Record<string, string>} */
const INSIDE_CLASS = {w: WORD, d: DIGIT, s: SPACE};

/** Escapes PCRE accepts with a meaning JavaScript lacks or spells differently. */
const PCRE_ONLY_ESCAPES = "hHvVRXKGNoeag";

/** A leading or inline option setting such as `(?i)` or `(?x-i)`. */
const OPTION_SETTING = /^\(\?([a-zA-Z]*)(?:-([a-zA-Z]*))?\)/;

/** A group that sets options for its contents, such as `(?i:` or `(?:`. */
const OPTION_GROUP = /^\(\?([a-zA-Z]*)(?:-([a-zA-Z]*))?:/;

/** A counted quantifier, including PCRE's `{,n}`. */
const COUNTED_QUANTIFIER = /^\{(\d*)(?:(,)(\d*))?\}/;

/** Whether the browser compiles option groups such as `(?i:a)`. */
const SUPPORTS_OPTION_GROUPS = (() => {
    try {
        new RegExp("(?i:a)", "u");
        return true;
    } catch {
        return false;
    }
})();

/** @type {{key: string, compiled: CompiledPcre}|null} */
let lastCompiled = null;

/**
 * Compiles a Find pattern as RenameRuleEngine::buildRegex() does, as a global RegExp.
 * @param {string} find
 * @param {boolean} caseSensitive
 * @returns {CompiledPcre}
 */
function compilePcre(find, caseSensitive) {
    const key = (caseSensitive ? "1" : "0") + find;
    if (lastCompiled === null || lastCompiled.key !== key) {
        lastCompiled = {key, compiled: translate(find, caseSensitive)};
    }
    return lastCompiled.compiled;
}

/**
 * Translates a PCRE pattern into a JavaScript RegExp.
 * @param {string} find
 * @param {boolean} caseSensitive
 * @returns {CompiledPcre}
 */
function translate(find, caseSensitive) {
    const options = {i: !caseSensitive, m: false, s: false, x: false};
    let rest = find;
    let lead = OPTION_SETTING.exec(rest);
    while (lead !== null) {
        if (!setOptions(options, lead[1], lead[2] ?? "", "imsx")) {
            return {error: "unsupported"};
        }
        rest = rest.slice(lead[0].length);
        lead = OPTION_SETTING.exec(rest);
    }
    const source = translateBody(Array.from(rest), options.x);
    if (typeof source !== "string") {
        return source;
    }
    const flags = "gu" + (options.i ? "i" : "") + (options.m ? "m" : "") + (options.s ? "s" : "");
    try {
        return {regex: new RegExp(source, flags)};
    } catch {
        return {error: "invalid"};
    }
}

/**
 * Applies the letters of an option setting, or returns false for a letter outside allowed.
 * @param {Record<string, boolean>} options
 * @param {string} on
 * @param {string} off
 * @param {string} allowed
 * @returns {boolean}
 */
function setOptions(options, on, off, allowed) {
    for (const letter of on + off) {
        if (!allowed.includes(letter)) {
            return false;
        }
    }
    for (const letter of on) {
        options[letter] = true;
    }
    for (const letter of off) {
        options[letter] = false;
    }
    return true;
}

/**
 * A code point written as an escape that means itself inside and outside a class.
 * @param {string} character
 * @returns {string}
 */
function literal(character) {
    return "\\u{" + (character.codePointAt(0) ?? 0).toString(16) + "}";
}

/**
 * Translates the pattern after its leading option settings.
 *
 * Each open group keeps the inline option groups opened inside it. They close before the
 * group closes and reopen after each `|`, because a PCRE option setting reaches to the end of
 * its group and into the later alternatives.
 * @param {string[]} chars
 * @param {boolean} extended
 * @returns {string|PcreError}
 */
function translateBody(chars, extended) {
    /** @type {string[][]} */
    const groups = [[]];
    let out = "";
    let inClass = false;
    let classStart = false;
    for (let p = 0; p < chars.length; p++) {
        const c = chars[p];
        if (c === "\\") {
            const next = chars[p + 1];
            if (next === undefined) {
                return {error: "invalid"};
            }
            p++;
            if (next === "Q") {
                let q = p + 1;
                while (q < chars.length && !(chars[q] === "\\" && chars[q + 1] === "E")) {
                    out += literal(chars[q]);
                    q++;
                }
                p = q < chars.length ? q + 1 : q;
                classStart = false;
                continue;
            }
            if (next === "E") {
                continue;
            }
            classStart = false;
            if (!/[0-9A-Za-z]/.test(next)) {
                out += literal(next);
                continue;
            }
            const table = inClass ? INSIDE_CLASS : OUTSIDE_CLASS;
            if (table[next] !== undefined) {
                out += table[next];
                continue;
            }
            if ((inClass && "WDS".includes(next)) || PCRE_ONLY_ESCAPES.includes(next)) {
                return {error: "unsupported"};
            }
            if (next === "p" || next === "P") {
                const property = translateProperty(chars, p);
                if (property === null) {
                    return {error: "invalid"};
                }
                out += property.text;
                p = property.end;
                continue;
            }
            if (next === "x" && chars[p + 1] === "{") {
                const close = chars.indexOf("}", p + 2);
                const hex = close === -1 ? "" : chars.slice(p + 2, close).join("");
                if (!/^[0-9A-Fa-f]{1,6}$/.test(hex)) {
                    return {error: "invalid"};
                }
                out += "\\u{" + hex + "}";
                p = close;
                continue;
            }
            out += "\\" + next;
            continue;
        }
        if (inClass) {
            if (c === "[" && ":.=".includes(chars[p + 1] ?? "")) {
                return {error: "unsupported"};
            }
            if (c === "]" && classStart) {
                out += "\\]";
                classStart = false;
                continue;
            }
            if (c === "]") {
                out += "]";
                inClass = false;
                continue;
            }
            classStart = false;
            out += c;
            continue;
        }
        if (extended && /[\t\n\v\f\r ]/.test(c)) {
            continue;
        }
        if (extended && c === "#") {
            while (p + 1 < chars.length && chars[p + 1] !== "\n") {
                p++;
            }
            continue;
        }
        if (c === "[") {
            inClass = true;
            classStart = true;
            out += "[";
            if (chars[p + 1] === "^") {
                out += "^";
                p++;
            }
            continue;
        }
        if (c === "]" || c === "}") {
            out += "\\" + c;
            continue;
        }
        if (c === "{") {
            const counted = COUNTED_QUANTIFIER.exec(chars.slice(p, p + 24).join(""));
            if (counted === null || (counted[1] === "" && (counted[2] === undefined || counted[3] === ""))) {
                out += "\\{";
                continue;
            }
            out += "{" + (counted[1] === "" ? "0" : counted[1]) + (counted[2] ?? "") + (counted[3] ?? "") + "}";
            p += counted[0].length - 1;
            if (chars[p + 1] === "+") {
                return {error: "unsupported"};
            }
            continue;
        }
        if (c === "*" || c === "+" || c === "?") {
            out += c;
            if (chars[p + 1] === "+") {
                return {error: "unsupported"};
            }
            continue;
        }
        if (c === "|") {
            const open = groups[groups.length - 1];
            out += ")".repeat(open.length) + "|" + open.join("");
            continue;
        }
        if (c === ")") {
            if (groups.length === 1) {
                out += ")";
                continue;
            }
            out += ")".repeat((groups.pop() ?? []).length) + ")";
            continue;
        }
        if (c === "(" && chars[p + 1] === "*") {
            return {error: "unsupported"};
        }
        if (c === "(" && chars[p + 1] === "?") {
            const group = translateGroupOpening(chars.slice(p).join(""), groups);
            if ("error" in group) {
                return group;
            }
            out += group.text;
            p += group.skip - 1;
            continue;
        }
        if (c === "(") {
            groups.push([]);
        }
        out += c;
    }
    return out + ")".repeat(groups[0].length);
}

/**
 * Translates the `\p` or `\P` property escape whose letter sits at p, or returns null.
 *
 * PCRE takes a one-letter name without braces, `^` for negation and a bare script name,
 * which matches the script extensions.
 * @param {string[]} chars
 * @param {number} p
 * @returns {{text: string, end: number}|null}
 */
function translateProperty(chars, p) {
    let negated = chars[p] === "P";
    let name = chars[p + 1] ?? "";
    let end = p + 1;
    if (name === "{") {
        end = chars.indexOf("}", p + 2);
        if (end === -1) {
            return null;
        }
        name = chars.slice(p + 2, end).join("");
    }
    if (name.startsWith("^")) {
        negated = !negated;
        name = name.slice(1);
    }
    const letter = negated ? "P" : "p";
    for (const candidate of [name, "Script_Extensions=" + name]) {
        try {
            new RegExp("\\p{" + candidate + "}", "u");
            return {text: "\\" + letter + "{" + candidate + "}", end};
        } catch {
            // The next spelling may compile.
        }
    }
    return null;
}

/**
 * Translates a `(?` construct, opening a group on the stack where it opens one.
 * @param {string} rest  The pattern from the `(` on.
 * @param {string[][]} groups
 * @returns {{text: string, skip: number}|PcreError}
 */
function translateGroupOpening(rest, groups) {
    const setting = OPTION_SETTING.exec(rest);
    if (setting !== null) {
        const opening = optionGroup(setting[1], setting[2]);
        if (opening === null) {
            return {error: "unsupported"};
        }
        groups[groups.length - 1].push(opening);
        return {text: opening, skip: setting[0].length};
    }
    const optionGroupMatch = OPTION_GROUP.exec(rest);
    if (optionGroupMatch !== null) {
        const opening = optionGroupMatch[0] === "(?:" ? "(?:" : optionGroup(optionGroupMatch[1], optionGroupMatch[2]);
        if (opening === null) {
            return {error: "unsupported"};
        }
        groups.push([]);
        return {text: opening, skip: optionGroupMatch[0].length};
    }
    const comment = /^\(\?#[^)]*\)/.exec(rest);
    if (comment !== null) {
        return {text: "", skip: comment[0].length};
    }
    const backReference = /^\(\?P=(\w+)\)/.exec(rest);
    if (backReference !== null) {
        return {text: "\\k<" + backReference[1] + ">", skip: backReference[0].length};
    }
    const named = /^\(\?(?:P?<(\w+)>|'(\w+)')/.exec(rest);
    if (named !== null) {
        groups.push([]);
        return {text: "(?<" + (named[1] ?? named[2]) + ">", skip: named[0].length};
    }
    const lookaround = /^\(\?(?:=|!|<=|<!)/.exec(rest);
    if (lookaround !== null) {
        groups.push([]);
        return {text: lookaround[0], skip: lookaround[0].length};
    }
    return {error: "unsupported"};
}

/**
 * The JavaScript opening of an option group for i, m and s, or null when it has no equivalent.
 * @param {string} on
 * @param {string|undefined} off
 * @returns {string|null}
 */
function optionGroup(on, off) {
    if (!SUPPORTS_OPTION_GROUPS || !/^[ims]*$/.test(on + (off ?? ""))) {
        return null;
    }
    return "(?" + on + (off !== undefined && off !== "" ? "-" + off : "") + ":";
}

/**
 * Expands a With text against one match as preg_replace does.
 *
 * `$n`, `${n}` and `\n` with one or two digits put back group n, and an unmatched or missing
 * group puts back nothing. A backslash before `\` or `$` makes it literal. Every other
 * character, `$&` and `$$` included, stays as written.
 * @param {string} template
 * @param {ArrayLike<string|undefined>} groups  The match and its groups, as RegExp#exec returns them.
 * @returns {string}
 */
function expandPcreReplacement(template, groups) {
    let out = "";
    let lastLiteral = "";
    for (let p = 0; p < template.length;) {
        const c = template[p];
        if (c === "\\" || c === "$") {
            if (lastLiteral === "\\") {
                out = out.slice(0, -1) + c;
                lastLiteral = "";
                p++;
                continue;
            }
            const reference = groupReference(template, p);
            if (reference !== null) {
                out += (reference.group < groups.length ? groups[reference.group] : undefined) ?? "";
                p = reference.end;
                continue;
            }
        }
        out += c;
        lastLiteral = c;
        p++;
    }
    return out;
}

/**
 * The group a `$` or `\` at p refers to and the index after it, or null when it is literal.
 * @param {string} template
 * @param {number} p
 * @returns {{group: number, end: number}|null}
 */
function groupReference(template, p) {
    if (p + 1 >= template.length) {
        return null;
    }
    let q = p;
    const brace = template[q] === "$" && template[q + 1] === "{";
    q += brace ? 2 : 1;
    if (!/[0-9]/.test(template[q] ?? "")) {
        return null;
    }
    let group = Number(template[q]);
    q++;
    if (/[0-9]/.test(template[q] ?? "")) {
        group = group * 10 + Number(template[q]);
        q++;
    }
    if (brace) {
        if (template[q] !== "}") {
            return null;
        }
        q++;
    }
    return {group, end: q};
}

export {compilePcre, expandPcreReplacement};
