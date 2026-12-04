// Acceptance gate: every CSS class has one owning stylesheet, and a feature's classes are used
// only by that feature. Rules CO1 to CO12 are in docs/STYLE_GUIDELINES.md "Class ownership and
// naming", and the ownership data is tools/css-ownership.json. A case the rules allow on
// purpose is a manifest exception with a reason. Run by `npm run lint:css`; exit 1 = violation.
//
//   node tools/css-class-ownership.mjs          check the tree
//   node tools/css-class-ownership.mjs --report print every violation by owning file
//   node tools/css-class-ownership.mjs --paint-report [--all]
//       groups the marks features draw on their own classes by look, so one meaning drawn
//       twice stands out. --all also lists a look repeated inside one feature. Exit 0.

import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import postcss from "postcss";

const CSS_DIRECTORY = "web/assets/css/app";
const MANIFEST_PATH = "tools/css-ownership.json";
const RULES_LINK = "docs/STYLE_GUIDELINES.md#class-ownership-and-naming";
const CATALOG_LINK = "docs/STYLE_GUIDELINES.md#7-components";

// Consumer files: every place markup, a presenter or a script can name a class.
const CONSUMER_ROOTS = [
    {directory: "src", extension: ".php", recursive: true},
    {directory: "web/assets/js/app", extension: ".js", recursive: true},
    {directory: "web", extension: ".php", recursive: false},
];

const LAYOUT_FILES = [
    "src/Web/Views/layout.php",
    "src/Web/Views/layout-auth.php",
    "src/Web/Views/layout-gate.php",
];

const LAYER_KINDS = {
    tokens: "foundation",
    base: "foundation",
    components: "component",
    features: "feature",
    states: "state",
};

const KINDS = new Set(["foundation", "component", "feature", "state"]);
const SHARED_KINDS = new Set(["foundation", "component"]);
const FAMILY_MIN_LENGTH = 5;
const RULE_IDS = ["CO1", "CO2", "CO3", "CO4", "CO5", "CO6", "CO7", "CO8", "CO9", "CO10", "CO11", "CO12"];
// Rules a single selector breaks. Their key holds the selector, so each rule that breaks one is
// its own violation.
const SELECTOR_RULES = new Set(["CO1", "CO2", "CO3", "CO10", "CO11", "CO12"]);

// CO11: the height properties of a control, and the values they may take. A control is as tall
// as `--ctl-height`, `--ctl-height-sm`, `--ctl-height-xs` or `--ctl-height-lg`, so controls of
// one size line up in a row.
const HEIGHT_PROPERTIES = new Set(["height", "min-height", "max-height", "block-size", "min-block-size", "max-block-size"]);
const CONTROL_HEIGHT = /^(?:auto|none|0|100%|inherit|initial|unset|fit-content|min-content|max-content)$|var\(--ctl-height(?:-sm|-xs|-lg)?\)/u;

// CO10: the only properties a feature rule may set on a component element.
const PLACEMENT_PROPERTIES = new Set([
    "margin", "margin-top", "margin-right", "margin-bottom", "margin-left",
    "margin-inline", "margin-inline-start", "margin-inline-end",
    "margin-block", "margin-block-start", "margin-block-end",
    "align-self", "justify-self", "place-self", "order",
    "flex", "flex-grow", "flex-shrink", "flex-basis",
    "grid-area", "grid-column", "grid-column-start", "grid-column-end",
    "grid-row", "grid-row-start", "grid-row-end",
    "width", "min-width", "max-width", "inline-size", "min-inline-size", "max-inline-size",
    "min-height", "max-height", "min-block-size", "max-block-size",
    "position", "inset", "inset-inline", "inset-inline-start", "inset-inline-end",
    "inset-block", "inset-block-start", "inset-block-end", "top", "right", "bottom", "left",
    "z-index", "overflow", "overflow-x", "overflow-y", "overflow-inline", "overflow-block",
]);

const PLACEMENT_SENTENCE = "A feature rule on a component's element sets placement only: margin, alignment, order, "
    + "flex and grid placement, width, min and max height, position, z-index, overflow and display: none, "
    + "a custom property named with the feature's prefix, and an input a component lists under \"inputs\". "
    + "On a container the manifest lists under \"containers\", it may also lay out the content: display, gap, "
    + "grid templates and flex direction.";

// CO10: what a feature may also set on a container component, which draws a box and holds the
// feature's own content, so the layout of that content is the feature's.
const CHILD_LAYOUT_PROPERTIES = new Set([
    "display", "gap", "row-gap", "column-gap",
    "grid-template", "grid-template-columns", "grid-template-rows", "grid-template-areas",
    "grid-auto-flow", "grid-auto-rows", "grid-auto-columns",
    "flex-direction", "flex-wrap", "flex-flow",
    "align-items", "align-content", "justify-content", "justify-items", "place-items", "place-content",
]);

// Stands for code between two pieces of a class value, such as `'foo-' . $x` or `foo-${x}`.
const MARK = "\u0001";
// Stands for the start of a literal inside that code which begins with whitespace or is empty,
// as in `foo${x ? " bar" : ""}`. A mark followed by a gap adds a class rather than a suffix.
const GAP = "\u0002";
const CLASS_NAME = /^-?[A-Za-z_][A-Za-z0-9_-]*$/u;
const SELECTOR_CLASS = /(?<![\w\-/.\])$@:~])\.(-?[A-Za-z_][\w-]*)(?![\w(-])/gu;
// `class="..."`, and a class a script reads from markup, such as `data-reveal-class="..."`.
const MARKUP_CLASS_ATTRIBUTE = /(?<![\w-])(?:data-[\w-]*)?class\s*=\s*(["'])/gu;
const CLASS_LIST_STRING = /^\s*-?[A-Za-z_][\w-]*(?:\s+-?[A-Za-z_][\w-]*)*\s*$/u;

function normalizePath(filePath) {
    return filePath.replaceAll("\\", "/");
}

function entryMatches(entry, name) {
    return name === entry || name.startsWith(`${entry}-`) || name.startsWith(`${entry}__`);
}

function globToRegExp(glob) {
    let pattern = "";
    for (let index = 0; index < glob.length; index += 1) {
        const character = glob[index];
        if (character === "*" && glob[index + 1] === "*") {
            const slash = glob[index + 2] === "/";
            pattern += slash ? "(?:.*/)?" : ".*";
            index += slash ? 2 : 1;
        } else if (character === "*") {
            pattern += "[^/]*";
        } else if (character === "?") {
            pattern += "[^/]";
        } else {
            pattern += character.replace(/[.+^${}()|[\]\\]/u, "\\$&");
        }
    }

    return new RegExp(`^${pattern}$`, "u");
}

// ---------------------------------------------------------------------------------------------
// Selectors

/**
 * The selector as a violation names it: one space for any run of whitespace, one space on
 * each side of `>`, `+` and `~`, one after a comma and none inside parentheses. Quoted
 * strings and attribute brackets are copied as written. A reformat keeps the same key.
 */
function canonicalSelector(selector) {
    let output = "";
    let index = 0;
    const text = selector.trim();
    while (index < text.length) {
        const character = text[index];
        const literal = /^(?:"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'|\[[^\]]*\])/u.exec(text.slice(index));
        if (literal !== null) {
            output += literal[0];
            index += literal[0].length;
            continue;
        }
        if (/[\s>+~,()]/u.test(character)) {
            const run = /^[\s>+~,()]+/u.exec(text.slice(index))[0];
            output += run
                .replace(/\s+/gu, " ")
                .replace(/ ?([>+~]) ?/gu, " $1 ")
                .replace(/ ?, ?/gu, ", ")
                .replace(/ ?\( ?/gu, "(")
                .replace(/ ?\) ?/gu, (match) => (match.endsWith(" ") ? ") " : ")"));
            index += run.length;
            continue;
        }
        output += character;
        index += 1;
    }

    return output.trim();
}

function stripQuotedAndAttributes(selector) {
    return selector
        .replace(/"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'/gu, "\"\"")
        .replace(/\[[^\]]*\]/gu, "[]");
}

/** Removes every `:name(...)` group whose name is listed, nesting included. */
function removePseudoGroups(selector, names) {
    let output = "";
    let index = 0;
    while (index < selector.length) {
        const match = /^:(?:-[a-z]+-)?([a-z-]+)\(/u.exec(selector.slice(index));
        if (match !== null && names.has(match[1])) {
            let depth = 0;
            let cursor = index + match[0].length - 1;
            for (; cursor < selector.length; cursor += 1) {
                if (selector[cursor] === "(") {
                    depth += 1;
                } else if (selector[cursor] === ")") {
                    depth -= 1;
                    if (depth === 0) {
                        break;
                    }
                }
            }
            index = cursor + 1;
            continue;
        }
        output += selector[index];
        index += 1;
    }

    return output;
}

function classNamesIn(text) {
    const names = [];
    for (const match of text.matchAll(/\.(-?[A-Za-z_][\w-]*)/gu)) {
        names.push(match[1]);
    }

    return names;
}

/** The last compound selector, the element the rule styles. */
function subjectCompound(selector) {
    let depth = 0;
    let start = 0;
    for (let index = 0; index < selector.length; index += 1) {
        const character = selector[index];
        if (character === "(") {
            depth += 1;
        } else if (character === ")") {
            depth -= 1;
        } else if (depth === 0 && /[\s>+~]/u.test(character)) {
            start = index + 1;
        }
    }

    return selector.slice(start);
}

/** The compound selectors in order, each with `next`, the combinator that joins it to the one after. */
function compoundsOf(selector) {
    const compounds = [];
    let depth = 0;
    let current = "";
    let combinator = null;
    for (const character of selector) {
        if (depth === 0 && /[\s>+~]/u.test(character)) {
            if (current !== "") {
                compounds.push({text: current, next: null});
                current = "";
            }
            combinator = /\s/u.test(character) ? combinator ?? " " : character;
            continue;
        }
        if (character === "(") {
            depth += 1;
        } else if (character === ")") {
            depth -= 1;
        }
        if (current === "" && compounds.length > 0 && combinator !== null) {
            compounds.at(-1).next = combinator;
        }
        combinator = null;
        current += character;
    }
    if (current !== "") {
        compounds.push({text: current, next: null});
    }

    return compounds;
}

/**
 * The classes of the nearest ancestor compound that names one, for a subject with no class.
 * A compound joined by `+` or `~` is a sibling and is skipped.
 */
function enclosingClasses(selector) {
    const compounds = compoundsOf(selector);
    for (let index = compounds.length - 2; index >= 0; index -= 1) {
        if (compounds[index].next === "+" || compounds[index].next === "~") {
            continue;
        }
        const names = classNamesIn(removePseudoGroups(compounds[index].text, new Set(["not", "has"])));
        if (names.length > 0) {
            return [...new Set(names)];
        }
    }

    return [];
}

function analyzeSelector(rawSelector) {
    const selector = stripQuotedAndAttributes(rawSelector);
    const withoutNot = removePseudoGroups(selector, new Set(["not"]));
    const subject = [...new Set(classNamesIn(removePseudoGroups(subjectCompound(selector), new Set(["not", "has"]))))];

    return {
        all: [...new Set(classNamesIn(selector))],
        anchors: [...new Set(classNamesIn(withoutNot))],
        subject,
        enclosing: subject.length === 0 ? enclosingClasses(selector) : [],
    };
}

function isKeyframeRule(rule) {
    for (let node = rule.parent; node; node = node.parent) {
        if (node.type === "atrule" && /keyframes$/iu.test(node.name)) {
            return true;
        }
    }

    return false;
}

function parseStylesheets(cssEntries, errors) {
    const sheets = [];
    for (const [filePath, source] of cssEntries) {
        const file = path.posix.basename(normalizePath(filePath));
        let root;
        try {
            root = postcss.parse(source, {from: file});
        } catch (error) {
            errors.push(`${file}: ${error.reason ?? error.message}`);
            continue;
        }

        const rules = [];
        root.walkRules((rule) => {
            if (isKeyframeRule(rule)) {
                return;
            }
            const declarations = rule.nodes
                .filter((node) => node.type === "decl")
                .map((node) => ({property: node.prop.toLowerCase(), value: node.value.trim()}));
            for (const selector of rule.selectors ?? []) {
                rules.push({
                    line: rule.source?.start?.line ?? 0,
                    selector: canonicalSelector(selector),
                    declarations,
                    ...analyzeSelector(selector),
                });
            }
        });
        sheets.push({file, rules});
    }

    return sheets;
}

// ---------------------------------------------------------------------------------------------
// Consumer lexers. Each produces tokens of kind `code`, `str`, `html`, `tplHead`, `tplMid` and
// `tplTail`. Comments are dropped, so a class named in a comment or docblock is not a use.

function countLines(text) {
    let lines = 0;
    for (const character of text) {
        if (character === "\n") {
            lines += 1;
        }
    }

    return lines;
}

function phpInterpolated(content) {
    return content
        .replace(/\{\$[^}]*\}/gu, MARK)
        .replace(/\$\{[^}]*\}/gu, MARK)
        .replace(/\$[A-Za-z_]\w*(?:->\w+|\[[^\]]*\])*/gu, MARK)
        .replace(/\\(["\\$])/gu, "$1");
}

function lexPhp(source) {
    const tokens = [];
    let index = 0;
    let line = 1;
    let code = "";
    let codeLine = 1;

    const flushCode = () => {
        if (code !== "") {
            tokens.push({kind: "code", text: code, line: codeLine});
            code = "";
        }
    };
    const push = (token) => {
        flushCode();
        tokens.push(token);
    };

    while (index < source.length) {
        const open = source.indexOf("<?", index);
        const htmlEnd = open === -1 ? source.length : open;
        if (htmlEnd > index) {
            push({kind: "html", text: source.slice(index, htmlEnd), line});
            line += countLines(source.slice(index, htmlEnd));
        }
        if (open === -1) {
            break;
        }

        let cursor;
        let echo;
        if (source.startsWith("<?=", open)) {
            cursor = open + 3;
            echo = true;
        } else if (source.startsWith("<?php", open)) {
            cursor = open + 5;
            echo = /^\s+(?:echo|print)\b/u.test(source.slice(cursor, cursor + 20));
        } else {
            cursor = open + 2;
            echo = false;
        }
        push({kind: "open", echo, line});
        codeLine = line;

        while (cursor < source.length) {
            const character = source[cursor];
            const next = source[cursor + 1];

            if (character === "?" && next === ">") {
                cursor += 2;
                if (source[cursor] === "\n") {
                    cursor += 1;
                    line += 1;
                }
                break;
            }
            if ((character === "/" && next === "/") || (character === "#" && next !== "[")) {
                let end = cursor;
                while (end < source.length && source[end] !== "\n" && !source.startsWith("?>", end)) {
                    end += 1;
                }
                code += " ";
                cursor = end;
                continue;
            }
            if (character === "/" && next === "*") {
                const end = source.indexOf("*/", cursor + 2);
                const stop = end === -1 ? source.length : end + 2;
                line += countLines(source.slice(cursor, stop));
                code += " ";
                cursor = stop;
                continue;
            }
            if (character === "'" || character === "\"") {
                let end = cursor + 1;
                while (end < source.length && source[end] !== character) {
                    end += source[end] === "\\" ? 2 : 1;
                }
                const raw = source.slice(cursor + 1, end);
                const text = character === "'"
                    ? raw.replace(/\\(['\\])/gu, "$1")
                    : phpInterpolated(raw);
                push({kind: "str", text, line});
                line += countLines(raw);
                cursor = end + 1;
                codeLine = line;
                continue;
            }
            if (character === "<" && source.startsWith("<<<", cursor)) {
                const header = /^<<<[ \t]*(["']?)([A-Za-z_]\w*)\1\r?\n/u.exec(source.slice(cursor));
                if (header !== null) {
                    const bodyStart = cursor + header[0].length;
                    const closing = new RegExp(`(^|\\n)[ \\t]*${header[2]}\\b`, "u");
                    const rest = source.slice(bodyStart);
                    const found = closing.exec(rest);
                    const bodyEnd = found === null ? source.length : bodyStart + found.index;
                    const raw = source.slice(bodyStart, bodyEnd);
                    push({kind: "str", text: header[1] === "'" ? raw : phpInterpolated(raw), line});
                    line += countLines(source.slice(cursor, bodyEnd));
                    cursor = found === null ? source.length : bodyEnd + found[0].length;
                    codeLine = line;
                    continue;
                }
            }
            if (character === "\n") {
                line += 1;
            }
            code += character;
            cursor += 1;
        }
        flushCode();
        push({kind: "close", line});
        index = cursor;
    }

    return tokens;
}

const REGEX_ALLOWED_AFTER_WORD = new Set([
    "return", "typeof", "case", "do", "else", "in", "of", "new", "delete", "void", "throw",
    "yield", "await", "instanceof",
]);

function lexJs(source) {
    const tokens = [];
    const braces = [];
    let index = 0;
    let line = 1;
    let code = "";
    let codeLine = 1;
    let lastSignificant = "";

    const flushCode = () => {
        if (code !== "") {
            tokens.push({kind: "code", text: code, line: codeLine});
            code = "";
        }
    };
    const push = (token) => {
        flushCode();
        tokens.push(token);
        codeLine = line;
    };

    const readTemplatePart = (start) => {
        let cursor = start;
        while (cursor < source.length) {
            if (source[cursor] === "\\") {
                cursor += 2;
                continue;
            }
            if (source[cursor] === "`") {
                return {text: source.slice(start, cursor), end: cursor + 1, head: false};
            }
            if (source[cursor] === "$" && source[cursor + 1] === "{") {
                return {text: source.slice(start, cursor), end: cursor + 2, head: true};
            }
            cursor += 1;
        }

        return {text: source.slice(start), end: source.length, head: false};
    };

    const regexAllowed = () => {
        if (lastSignificant === "") {
            return true;
        }
        if (/^[\w$]+$/u.test(lastSignificant)) {
            return REGEX_ALLOWED_AFTER_WORD.has(lastSignificant);
        }

        return !/[)\]"'`]$/u.test(lastSignificant);
    };

    while (index < source.length) {
        const character = source[index];
        const next = source[index + 1];

        if (character === "/" && next === "/") {
            while (index < source.length && source[index] !== "\n") {
                index += 1;
            }
            continue;
        }
        if (character === "/" && next === "*") {
            const end = source.indexOf("*/", index + 2);
            const stop = end === -1 ? source.length : end + 2;
            line += countLines(source.slice(index, stop));
            code += " ";
            index = stop;
            continue;
        }
        if (character === "'" || character === "\"") {
            let end = index + 1;
            while (end < source.length && source[end] !== character && source[end] !== "\n") {
                end += source[end] === "\\" ? 2 : 1;
            }
            push({kind: "str", text: source.slice(index + 1, end).replace(/\\(.)/gu, "$1"), line});
            index = end + 1;
            lastSignificant = "\"";
            continue;
        }
        if (character === "`" || (character === "}" && braces.at(-1) === "template")) {
            const continuing = character === "}";
            if (continuing) {
                braces.pop();
            }
            const part = readTemplatePart(index + 1);
            let kind;
            if (continuing) {
                kind = part.head ? "tplMid" : "tplTail";
            } else {
                kind = part.head ? "tplHead" : "str";
            }
            push({kind, text: part.text, line});
            line += countLines(part.text);
            if (part.head) {
                braces.push("template");
                lastSignificant = "(";
            } else {
                lastSignificant = "`";
            }
            index = part.end;
            continue;
        }
        if (character === "/" && regexAllowed()) {
            let end = index + 1;
            let inClass = false;
            while (end < source.length && source[end] !== "\n") {
                if (source[end] === "\\") {
                    end += 2;
                    continue;
                }
                if (source[end] === "[") {
                    inClass = true;
                } else if (source[end] === "]") {
                    inClass = false;
                } else if (source[end] === "/" && !inClass) {
                    break;
                }
                end += 1;
            }
            end += 1;
            while (/[a-z]/u.test(source[end] ?? "")) {
                end += 1;
            }
            code += " ";
            index = end;
            lastSignificant = ")";
            continue;
        }
        if (character === "{") {
            braces.push("brace");
        } else if (character === "}") {
            braces.pop();
        }
        if (character === "\n") {
            line += 1;
        }
        if (/\s/u.test(character)) {
            code += character;
            index += 1;
            continue;
        }
        if (/[\w$]/u.test(character)) {
            const word = /^[\w$]+/u.exec(source.slice(index))[0];
            code += word;
            index += word.length;
            lastSignificant = word;
            continue;
        }
        code += character;
        lastSignificant = character;
        index += 1;
    }
    flushCode();

    return tokens;
}

// ---------------------------------------------------------------------------------------------
// Class extraction from a token stream.

const JS_EXPRESSION_TRIGGERS = [
    /\bclass(?:Name)?\s*(?:\+?=(?!=)|:(?!:))/gu,
    /\b[A-Za-z_$][\w$]*(?:Class(?:es|Name|Names|List)?|Cls)\s*(?:\+?=(?!=)|\|\|=|\?\?=|:(?!:))/gu,
    /\b(?:classes|cls|classNames)\s*(?:\+?=(?!=)|\|\|=|\?\?=|:(?!:))/gu,
];
const JS_CALL_TRIGGERS = [
    /\bclassList\s*\.\s*(?:add|remove|toggle|contains|replace)\s*\(/gu,
    /\bgetElementsByClassName\s*\(/gu,
    /\b[\w$]*(?:[cC]lasses|ClassNames)\s*\.\s*(?:push|add|unshift)\s*\(/gu,
];
const PHP_EXPRESSION_TRIGGERS = [
    /\$\w*(?:[cC]lass(?:es|Name|Names|List)?|[cC]ls)\w*\s*(?:\[\s*\])?\s*(?:\.=|\?\?=|=(?![=>]))/gu,
    /[(,]\s*\w*(?:[cC]lass|[cC]ls)\w*\s*:(?!:)/gu,
];
const COMPARISON_END = /(?:[=!]==?|[<>]=|<=>)\s*$/u;
// The name a call opens with, as `badgeHtml(` or `\App\Web\Presenters\Badge::html(`.
const CALLEE = /([A-Za-z_$][\w$]*)(?:::([A-Za-z_]\w*))?\s*$/u;
// The argument that adds classes to the element a presenter or factory draws.
const EXTRA_ARGUMENT = /\bextra(?:Class)?\s*:\s*$/u;

/** The component class a presenter or factory call draws, from the manifest's `presenters`. */
function presenterComponent(presenters, name, method) {
    return presenters[`${name}::${method}`] ?? presenters[name] ?? null;
}
const PHP_CLASS_KEY = /^(?:class|classes|cls|className|\w*(?:Class|_class|Cls)\w*)$/u;

function splitClassValue(value, usage) {
    // The whole names on one element, which CO10 reads for a feature class beside a component.
    const list = [];
    for (const match of value.matchAll(new RegExp(`[^\\s${GAP}]+`, "gu"))) {
        const token = match[0];
        const markAt = token.indexOf(MARK);
        if (markAt === -1) {
            if (CLASS_NAME.test(token)) {
                usage.classes.add(token);
                list.push(token);
            }
            continue;
        }
        // `foo-${x}` builds a family of classes. `foo${x ? " bar" : ""}` adds a second class to
        // foo. `foo${n}` builds classes from the letter stem foo, which may also be a class.
        const prefix = token.slice(0, markAt);
        if (!CLASS_NAME.test(prefix)) {
            continue;
        }
        if (/[-_]$/u.test(prefix)) {
            usage.prefixes.add(prefix);
            continue;
        }
        usage.classes.add(prefix);
        list.push(prefix);
        const glued = token.slice(markAt).replace(new RegExp(`^${MARK}+`, "u"), "") !== "";
        if (glued || value[match.index + token.length] !== GAP) {
            usage.stems.add(prefix);
        }
    }
    if (list.length > 0) {
        usage.lists.push(list);
    }
}

function scanSelectors(text, usage) {
    for (const match of text.matchAll(SELECTOR_CLASS)) {
        usage.classes.add(match[1]);
    }
}

function extractUsage(tokens, language, presenters = {}) {
    // `classes` come from class contexts. `weak` holds every string that reads as a class list,
    // such as a helper's class argument. A weak use keeps a class alive for CO7 and never
    // counts for CO4, because an element id can equal a class name. `prefixes` end in a
    // separator, and `stems` end in a letter or digit, as `sp-cov--level<?= $n ?>` does.
    // `lists` holds the classes of each element, one list per class value.
    const usage = {classes: new Set(), prefixes: new Set(), stems: new Set(), weak: new Set(), lists: []};
    const concatenation = language === "php" ? /^\s*\./u : /^\s*\+/u;
    const concatenationEnd = language === "php" ? /\.\s*$/u : /\+\s*$/u;
    const expressionTriggers = language === "php" ? PHP_EXPRESSION_TRIGGERS : JS_EXPRESSION_TRIGGERS;
    const callTriggers = language === "php" ? [] : JS_CALL_TRIGGERS;

    let attribute = null;
    let frames = [];
    let depth = 0;
    const templates = [];
    // `el.classList[on ? "add" : "remove"]("x")`: the depths of open computed members, and
    // whether the one that just closed may be called next.
    const computedMembers = [];
    let computedCallNext = false;
    // The open calls, each with the presenter or factory it names and its depth, so the
    // `extra` argument of `Badge::html(..., extra: 'x')` joins the badge's class list.
    let calls = [];

    const inSink = () => frames.length > 0;
    const addWeak = (text) => {
        if (CLASS_LIST_STRING.test(text)) {
            for (const word of text.trim().split(/\s+/u)) {
                usage.weak.add(word);
            }
        }
    };

    // Text read while a `class="` attribute is open, up to its closing quote.
    const feedAttribute = (text) => {
        const close = text.indexOf(attribute.quote);
        if (close === -1) {
            attribute.value += text;
            return "";
        }
        attribute.value += text.slice(0, close);
        splitClassValue(attribute.value, usage);
        attribute = null;

        return text.slice(close + 1);
    };

    // Class attributes and selector strings inside a piece of markup or a string.
    const scanMarkup = (text) => {
        let rest = attribute === null ? text : feedAttribute(text);
        scanSelectors(rest, usage);
        while (rest !== "") {
            MARKUP_CLASS_ATTRIBUTE.lastIndex = 0;
            const match = MARKUP_CLASS_ATTRIBUTE.exec(rest);
            if (match === null) {
                return;
            }
            attribute = {quote: match[1], value: ""};
            rest = feedAttribute(rest.slice(match.index + match[0].length));
        }
    };

    const sinkString = (text, previousCode, nextCode) => {
        if (text.includes("<")) {
            return;
        }
        let value = text;
        if (!/^\s/u.test(value) && concatenationEnd.test(previousCode)) {
            value = MARK + value;
        }
        if (!/\s$/u.test(value) && concatenation.test(nextCode)) {
            value += MARK;
        }
        splitClassValue(value, usage);
    };

    const codeText = (tokenIndex) => {
        const token = tokens[tokenIndex];

        return token !== undefined && token.kind === "code" ? token.text : "";
    };

    const walkCode = (text, tokenIndex) => {
        const starts = new Map();
        for (const [triggers, type] of [[expressionTriggers, "expression"], [callTriggers, "call"]]) {
            for (const pattern of triggers) {
                pattern.lastIndex = 0;
                for (const match of text.matchAll(pattern)) {
                    const end = match.index + match[0].length;
                    const list = starts.get(end) ?? [];
                    list.push(type);
                    starts.set(end, list);
                }
            }
        }
        const computedAt = new Set();
        if (language === "php") {
            const previous = tokens[tokenIndex - 1];
            if (previous?.kind === "str" && PHP_CLASS_KEY.test(previous.text) && /^\s*=>/u.test(text)) {
                const end = text.indexOf("=>") + 2;
                starts.set(end, [...(starts.get(end) ?? []), "expression"]);
            }
            // `$attrs['class'] = 'x'` and `.=` on the same key.
            const assignment = /^\s*\]\s*(?:\.=|\?\?=|=(?![=>]))/u.exec(text);
            if (previous?.kind === "str" && PHP_CLASS_KEY.test(previous.text) && assignment !== null
                && /\[\s*$/u.test(codeText(tokenIndex - 2))) {
                const end = assignment[0].length;
                starts.set(end, [...(starts.get(end) ?? []), "expression"]);
            }
        } else {
            for (const match of text.matchAll(/\bclassList\s*\[/gu)) {
                computedAt.add(match.index + match[0].length - 1);
            }
            const previous = tokens[tokenIndex - 1];
            if (previous?.kind === "str" && previous.text === "class"
                && /setAttribute\s*\(\s*$/u.test(codeText(tokenIndex - 2)) && /^\s*,/u.test(text)) {
                const end = text.indexOf(",") + 1;
                starts.set(end, [...(starts.get(end) ?? []), "call"]);
            }
        }

        for (let position = 0; position <= text.length; position += 1) {
            for (const type of starts.get(position) ?? []) {
                frames.push({type, depth});
            }
            const character = text[position];
            if (character === undefined) {
                break;
            }
            if (computedCallNext && !/\s/u.test(character)) {
                computedCallNext = false;
                if (character === "(") {
                    depth += 1;
                    frames.push({type: "call", depth});
                    continue;
                }
            }
            if (character === "(" || character === "[" || character === "{") {
                depth += 1;
                if (computedAt.has(position)) {
                    computedMembers.push(depth);
                }
                if (character === "(") {
                    const callee = CALLEE.exec(text.slice(0, position));
                    calls.push({component: callee === null ? null : presenterComponent(presenters, callee[1], callee[2]), depth});
                }
            } else if (character === ")" || character === "]" || character === "}") {
                if (character === "]" && computedMembers.at(-1) === depth) {
                    computedMembers.pop();
                    computedCallNext = true;
                }
                depth -= 1;
                frames = frames.filter((frame) => frame.depth <= depth);
                calls = calls.filter((call) => call.depth <= depth);
            } else if (character === ";" || character === ",") {
                frames = frames.filter((frame) => frame.type === "call" || frame.depth !== depth);
            }
        }
    };

    tokens.forEach((token, tokenIndex) => {
        switch (token.kind) {
            case "code":
                walkCode(token.text, tokenIndex);
                break;
            case "open":
                if (attribute !== null && token.echo) {
                    attribute.value += MARK;
                }
                frames = [];
                calls = [];
                break;
            case "close":
                frames = [];
                calls = [];
                break;
            case "html":
                scanMarkup(token.text);
                break;
            case "str": {
                const text = language === "php" ? token.text.replace(/%(?:\d+\$)?[sd]/gu, MARK) : token.text;
                addWeak(text);
                const previous = codeText(tokenIndex - 1);
                const next = codeText(tokenIndex + 1);
                const blank = /^(?:\s|$)/u.test(text);
                // `$kind === 'created' ? ' x--new' : ''`: the compared literal is no part of the value.
                if (attribute !== null && COMPARISON_END.test(previous)) {
                    break;
                }
                const component = calls.at(-1)?.component ?? null;
                if (attribute === null && component !== null && EXTRA_ARGUMENT.test(previous) && CLASS_LIST_STRING.test(text)) {
                    const names = text.trim().split(/\s+/u);
                    names.forEach((name) => usage.classes.add(name));
                    usage.lists.push([component, ...names]);
                }
                if (attribute !== null) {
                    if (concatenationEnd.test(previous)) {
                        attribute.value += blank ? " " : MARK;
                    } else {
                        attribute.value += blank ? GAP : " ";
                    }
                } else if (inSink()) {
                    sinkString(text, previous, next);
                }
                const template = templates.at(-1);
                if (template !== undefined && blank) {
                    template.gap = true;
                }
                scanMarkup(text);
                if (attribute !== null) {
                    attribute.value += concatenation.test(next) && !/\s$/u.test(text) ? MARK : " ";
                }
                break;
            }
            case "tplHead":
                addWeak(token.text);
                templates.push({text: token.text, sink: inSink() && attribute === null, previous: codeText(tokenIndex - 1)});
                scanMarkup(token.text);
                if (attribute !== null) {
                    attribute.value += MARK;
                }
                break;
            case "tplMid":
            case "tplTail": {
                addWeak(token.text);
                const template = templates.at(-1);
                if (template !== undefined) {
                    template.text += MARK + (template.gap ? GAP : "") + token.text;
                    template.gap = false;
                }
                scanMarkup(token.text);
                if (token.kind === "tplMid") {
                    if (attribute !== null) {
                        attribute.value += MARK;
                    }
                    break;
                }
                templates.pop();
                if (template?.sink) {
                    sinkString(template.text, template.previous, codeText(tokenIndex + 1));
                }
                break;
            }
            default:
                break;
        }
    });

    return usage;
}

function extractConsumerUsage(filePath, source, presenters = {}) {
    const tokens = filePath.endsWith(".js") ? lexJs(source) : lexPhp(source);

    return extractUsage(tokens, filePath.endsWith(".js") ? "js" : "php", presenters);
}

// ---------------------------------------------------------------------------------------------
// Layouts

function layersFromLayouts(layoutEntries) {
    const layers = new Map();
    const record = (module, layer, layout) => {
        const file = `${module}.css`;
        const list = layers.get(file) ?? [];
        list.push({layer, layout});
        layers.set(file, list);
    };

    for (const [layoutPath, source] of layoutEntries) {
        const layout = normalizePath(layoutPath);
        const block = /\$cssLayers\s*=\s*\[([\s\S]*?)\n\s*\];/u.exec(source);
        if (block !== null) {
            for (const group of block[1].matchAll(/'([a-z]+)'\s*=>\s*\[([^\]]*)\]/gu)) {
                for (const module of group[2].matchAll(/'([a-z0-9-]+)'/gu)) {
                    record(module[1], group[1], layout);
                }
            }
        }
        for (const pair of source.matchAll(/\[\s*'([a-z0-9-]+)'\s*,\s*'([a-z]+)'\s*\]/gu)) {
            if (LAYER_KINDS[pair[2]] !== undefined) {
                record(pair[1], pair[2], layout);
            }
        }
    }

    return layers;
}

// ---------------------------------------------------------------------------------------------
// Manifest

function validateManifest(manifest, cssFiles, consumerFiles, errors) {
    const files = manifest.files ?? {};
    const features = manifest.features ?? {};

    for (const file of cssFiles) {
        if (files[file] === undefined) {
            errors.push(`CO8 ${file} is not in ${MANIFEST_PATH}. Add it with its kind and the class prefixes it owns.`);
        }
    }
    for (const [file, entry] of Object.entries(files)) {
        if (!cssFiles.includes(file)) {
            errors.push(`${MANIFEST_PATH} lists ${file}, which is not in ${CSS_DIRECTORY}.`);
        }
        if (!KINDS.has(entry.kind)) {
            errors.push(`${MANIFEST_PATH}: ${file} has kind "${entry.kind}", which is not one of ${[...KINDS].join(", ")}.`);
        }
        if (entry.kind === "feature" && features[entry.feature] === undefined) {
            errors.push(`${MANIFEST_PATH}: ${file} names feature "${entry.feature}", which is not declared under "features".`);
        }
        if (entry.kind !== "feature" && entry.feature !== undefined) {
            errors.push(`${MANIFEST_PATH}: ${file} is a ${entry.kind} and cannot belong to feature "${entry.feature}".`);
        }
        if (!Array.isArray(entry.owns)) {
            errors.push(`${MANIFEST_PATH}: ${file} has no "owns" list.`);
        }
    }

    const owners = new Map();
    for (const [file, entry] of Object.entries(files)) {
        for (const prefix of entry.owns ?? []) {
            if (!CLASS_NAME.test(prefix)) {
                errors.push(`${MANIFEST_PATH}: ${file} owns "${prefix}", which is not a class name.`);
            }
            if (owners.has(prefix)) {
                errors.push(`${MANIFEST_PATH}: "${prefix}" is owned by both ${owners.get(prefix)} and ${file}. One entry has one owner.`);
            }
            owners.set(prefix, file);
        }
    }

    const matchers = new Map();
    for (const [name, feature] of Object.entries(features)) {
        if (!Array.isArray(feature.consumers)) {
            errors.push(`${MANIFEST_PATH}: feature "${name}" has no "consumers" list.`);
            continue;
        }
        if (feature.parent !== undefined && features[feature.parent] === undefined) {
            errors.push(`${MANIFEST_PATH}: feature "${name}" has parent "${feature.parent}", which is not declared.`);
        }
        const seen = new Set([name]);
        for (let parent = feature.parent; parent !== undefined; parent = features[parent]?.parent) {
            if (seen.has(parent)) {
                errors.push(`${MANIFEST_PATH}: feature "${name}" has a parent cycle through "${parent}".`);
                break;
            }
            seen.add(parent);
        }
        for (const glob of feature.consumers) {
            const pattern = globToRegExp(glob);
            if (!consumerFiles.some((file) => pattern.test(file))) {
                errors.push(`${MANIFEST_PATH}: feature "${name}" lists consumer "${glob}", which matches no file.`);
            }
        }
        matchers.set(name, feature.consumers.map(globToRegExp));
    }

    const featureOfConsumer = new Map();
    for (const file of consumerFiles) {
        const matched = [...matchers].filter(([, patterns]) => patterns.some((pattern) => pattern.test(file))).map(([name]) => name);
        if (matched.length > 1) {
            errors.push(
                `CO5 ${file} is a consumer of ${matched.join(" and ")}. A consumer file belongs to at most one feature. `
                + "A partial two features render is a component and uses component classes.",
            );
        }
        if (matched.length > 0) {
            featureOfConsumer.set(file, matched[0]);
        }
    }

    for (const [name, pattern] of Object.entries(manifest.patterns ?? {})) {
        const component = files[pattern.component];
        if (component === undefined || !SHARED_KINDS.has(component.kind)) {
            errors.push(`${MANIFEST_PATH}: pattern "${name}" names ${pattern.component}, which is not a component or foundation stylesheet.`);
        }
        if (!Array.isArray(pattern.nouns) || pattern.nouns.length === 0) {
            errors.push(`${MANIFEST_PATH}: pattern "${name}" has no nouns.`);
        }
    }

    for (const [file, entry] of Object.entries(files)) {
        for (const input of entry.inputs ?? []) {
            if (entry.kind !== "component" || !/^--[a-z][\w-]*$/u.test(input)) {
                errors.push(`${MANIFEST_PATH}: ${file} lists input "${input}", and only a component lists inputs, each a custom property.`);
            }
        }
    }

    const resolve = createResolver(manifest);
    for (const name of manifest.controls ?? []) {
        if (!SHARED_KINDS.has(files[resolve.ownerOf(name) ?? ""]?.kind)) {
            errors.push(`${MANIFEST_PATH}: control "${name}" is not a class a component stylesheet owns.`);
        }
    }
    for (const name of manifest.containers ?? []) {
        if (files[resolve.ownerOf(name) ?? ""]?.kind !== "component") {
            errors.push(`${MANIFEST_PATH}: container "${name}" is not a class a component stylesheet owns.`);
        }
    }
    for (const [name, component] of Object.entries(manifest.presenters ?? {})) {
        if (!CALLEE.test(name) || CALLEE.exec(name)?.index !== 0) {
            errors.push(`${MANIFEST_PATH}: presenter "${name}" is not a function, a class or a Class::method name.`);
        }
        if (files[resolve.ownerOf(component) ?? ""]?.kind !== "component") {
            errors.push(`${MANIFEST_PATH}: presenter "${name}" draws "${component}", which no component stylesheet owns.`);
        }
    }

    for (const exception of manifest.exceptions ?? []) {
        if (!RULE_IDS.includes(exception.rule) || typeof exception.class !== "string"
            || typeof exception.reason !== "string" || exception.reason.trim() === "") {
            errors.push(`${MANIFEST_PATH}: every exception needs a rule id, a class and a reason: ${JSON.stringify(exception)}.`);
        }
    }

    return featureOfConsumer;
}

// ---------------------------------------------------------------------------------------------
// Rules

/**
 * Checks that each `presenters` entry names code that exists: a class in src/Web/Presenters,
 * with the method when the entry names one, or a function a script exports. A stale entry
 * would otherwise hide the classes its calls add from CO4 and CO10.
 */
function validatePresenters(manifest, consumerEntries, errors) {
    const sources = new Map(consumerEntries.map(([file, source]) => [normalizePath(file), source]));
    const scripts = [...sources].filter(([file]) => file.endsWith(".js")).map(([, source]) => source);
    for (const name of Object.keys(manifest.presenters ?? {})) {
        const [className, method] = name.split("::");
        const php = sources.get(`src/Web/Presenters/${className}.php`);
        const exists = php !== undefined
            ? new RegExp(`\\bclass\\s+${className}\\b`, "u").test(php)
                && (method === undefined || new RegExp(`\\bfunction\\s+${method}\\s*\\(`, "u").test(php))
            : method === undefined && scripts.some((source) => new RegExp(`\\bexport\\s+function\\s+${className}\\s*\\(`, "u").test(source));
        if (!exists) {
            errors.push(`${MANIFEST_PATH}: presenter "${name}" names no presenter class or method in src/Web/Presenters and no exported script function.`);
        }
    }
}

/** Each declared family's prefix, from a plain entry or a letter stem's `stem`. */
function familyPrefixes(manifest) {
    return (manifest.families ?? []).map((family) => (typeof family === "string" ? family : family?.stem));
}

/**
 * Checks `families`, `state` and `vendor`, which switch rules off for every class they match.
 * A family is a class-name prefix of at least FAMILY_MIN_LENGTH characters that ends in `-`
 * or `_`, or a letter stem declared as `{stem, reason}`. It is narrower than any owned prefix,
 * and some consumer builds classes from it.
 */
function validateExemptions(manifest, usages, errors) {
    const owned = Object.values(manifest.files ?? {}).flatMap((entry) => entry.owns ?? []);
    const constructions = [...usages.values()].flatMap((usage) => [...usage.prefixes, ...usage.stems]);

    for (const list of ["state", "vendor"]) {
        for (const entry of manifest[list] ?? []) {
            if (typeof entry !== "string" || !CLASS_NAME.test(entry) || /[-_]$/u.test(entry)) {
                errors.push(`${MANIFEST_PATH}: ${list} entry ${JSON.stringify(entry)} is not a class-name prefix. `
                    + `An entry x covers x, x-* and x__*, so it is written without a trailing separator.`);
            }
        }
    }

    for (const family of manifest.families ?? []) {
        const stem = typeof family === "string" ? null : family;
        const prefix = stem === null ? family : stem?.stem;
        const label = JSON.stringify(family);
        if (typeof prefix !== "string" || !CLASS_NAME.test(prefix)) {
            errors.push(`${MANIFEST_PATH}: family ${label} is not a class-name prefix.`);
            continue;
        }
        if (prefix.length < FAMILY_MIN_LENGTH || owned.some((entry) => [`${entry}-`, `${entry}_`, `${entry}__`].includes(prefix))) {
            errors.push(`${MANIFEST_PATH}: family "${prefix}" is too broad. A family names one construction's `
                + `prefix, such as "tm-outcome--", and never a whole owned prefix.`);
        }
        if (stem === null && !/[-_]$/u.test(prefix)) {
            errors.push(`${MANIFEST_PATH}: family "${prefix}" ends in a letter or digit. Declare a letter stem as `
                + `{"stem": "${prefix}", "reason": "..."} with what follows the stem.`);
        }
        if (stem !== null && (/[-_]$/u.test(prefix) || typeof stem.reason !== "string" || stem.reason.trim() === "")) {
            errors.push(`${MANIFEST_PATH}: letter stem ${label} needs a stem ending in a letter or digit and a reason.`);
        }
        if (!constructions.some((construction) => construction.startsWith(prefix))) {
            errors.push(`${MANIFEST_PATH}: family "${prefix}" is built by no consumer. Remove it, or fix the `
                + "construction the checker cannot read.");
        }
    }
}

function createResolver(manifest) {
    const entries = [];
    for (const [file, entry] of Object.entries(manifest.files ?? {})) {
        for (const prefix of entry.owns ?? []) {
            entries.push({prefix, file});
        }
    }
    entries.sort((left, right) => right.prefix.length - left.prefix.length);
    const state = manifest.state ?? [];
    const vendor = manifest.vendor ?? [];
    const families = familyPrefixes(manifest);

    return {
        ownerOf(name) {
            return entries.find((entry) => entryMatches(entry.prefix, name))?.file ?? null;
        },
        isState(name) {
            return state.some((prefix) => entryMatches(prefix, name));
        },
        isVendor(name) {
            return vendor.some((prefix) => entryMatches(prefix, name));
        },
        inFamily(name) {
            return families.some((family) => name.startsWith(family));
        },
    };
}

function unitOf(manifest, file) {
    const entry = manifest.files[file];

    return entry?.kind === "feature" ? `feature:${entry.feature}` : `file:${file}`;
}

function nounMatches(name, noun) {
    const base = name.split("--")[0];

    return base === noun || base.endsWith(`-${noun}`) || base.endsWith(`__${noun}`);
}

function isPlacement(declaration) {
    if (declaration.property === "display") {
        return declaration.value === "none";
    }

    return PLACEMENT_PROPERTIES.has(declaration.property);
}

/**
 * CO10 for a feature class on a component's element. Placement, the layout of the content of
 * a container, and a custom property named with the feature's prefix, which configures the
 * feature's content and restyles nothing.
 */
function isPlacementBeside(declaration, file, manifest, container = false) {
    if (isPlacement(declaration) || (container && CHILD_LAYOUT_PROPERTIES.has(declaration.property))
        || isComponentInput(declaration, manifest)) {
        return true;
    }
    if (!declaration.property.startsWith("--")) {
        return false;
    }
    const feature = manifest.files[file]?.feature;
    const prefixes = Object.values(manifest.files)
        .filter((entry) => entry.kind === "feature" && entry.feature === feature)
        .flatMap((entry) => entry.owns ?? []);

    return prefixes.some((prefix) => declaration.property.startsWith(`--${prefix}-`));
}

/** An input a component documents for a feature to set, such as `--badge-tone`, listed under its file's `inputs`. */
function isComponentInput(declaration, manifest) {
    return Object.values(manifest.files ?? {}).some((entry) => (entry.inputs ?? []).includes(declaration.property));
}

function computeViolations({manifest, sheets, usages, featureOfConsumer, layers}) {
    const resolve = createResolver(manifest);
    const files = manifest.files;
    const features = manifest.features ?? {};
    const violations = new Map();
    const add = (rule, className, file, consumer = "", detail = "", extra = {}) => {
        const violation = {rule, class: className, file, consumer, selector: SELECTOR_RULES.has(rule) ? detail : "", detail, ...extra};
        const key = keyOf(violation);
        if (!violations.has(key)) {
            violations.set(key, violation);
        }
    };
    const ownerFeature = (file) => (files[file]?.kind === "feature" ? files[file].feature : null);
    const unowned = (name) => !resolve.isState(name) && !resolve.isVendor(name) && resolve.ownerOf(name) === null;
    const shared = (name) => SHARED_KINDS.has(files[resolve.ownerOf(name) ?? ""]?.kind);
    // A container's modifiers and its own name are the container. Its elements, `__x`, are not.
    const containers = new Set(manifest.containers ?? []);
    const isContainer = (name) => containers.has(name.split("--")[0]);

    // CO10: each feature class that markup puts on the same element as a component class, with
    // those component classes, so a feature rule on it is held to placement too.
    const beside = new Map();
    for (const usage of usages.values()) {
        for (const list of usage.lists ?? []) {
            const components = list.filter(shared);
            if (components.length === 0) {
                continue;
            }
            for (const name of list) {
                if (ownerFeature(resolve.ownerOf(name) ?? "") !== null) {
                    const set = beside.get(name) ?? new Set();
                    components.forEach((component) => set.add(component));
                    beside.set(name, set);
                }
            }
        }
    }

    const styled = new Set();
    // CO9: the feature classes a rule restyles beyond placement. A class that only places a
    // component's element is a hook, whatever its name.
    const restyled = new Set();
    for (const sheet of sheets) {
        const entry = files[sheet.file];
        if (entry === undefined) {
            continue;
        }
        const unit = unitOf(manifest, sheet.file);

        for (const rule of sheet.rules) {
            for (const name of rule.subject) {
                // A hook on a component's element may also set what CO10 lets it set there, such
                // as the grid a container lays its content out on.
                const placement = beside.has(name)
                    ? (declaration) => isPlacementBeside(declaration, sheet.file, manifest, [...beside.get(name)].every(isContainer))
                    : isPlacement;
                if (rule.declarations.some((declaration) => !placement(declaration))) {
                    restyled.add(name);
                }
            }
            for (const name of rule.all) {
                styled.add(name);
                if (unowned(name) && !resolve.inFamily(name)) {
                    add("CO1", name, sheet.file, "", rule.selector);
                }
            }

            const anchored = rule.anchors.some((name) => {
                const owner = resolve.ownerOf(name);

                return owner !== null && unitOf(manifest, owner) === unit;
            });
            if (!anchored) {
                for (const name of rule.all) {
                    const owner = resolve.ownerOf(name);
                    if (resolve.isState(name) || resolve.isVendor(name) || (owner !== null && unitOf(manifest, owner) !== unit)) {
                        add("CO2", name, sheet.file, "", rule.selector);
                    }
                }
            }

            if (entry.kind !== "feature") {
                for (const name of rule.all) {
                    const owner = resolve.ownerOf(name);
                    if (owner !== null && ownerFeature(owner) !== null) {
                        add("CO3", name, sheet.file, "", rule.selector);
                    }
                }
            }

            // A classless subject inside a component, as `.x .option-row-value input`, is part of it.
            const element = rule.subject.length > 0 ? rule.subject : rule.enclosing;
            const components = element.filter(shared);
            if (entry.kind === "feature" && components.length > 0) {
                const container = components.every(isContainer);
                if (rule.declarations.some((declaration) => !isPlacement(declaration)
                    && !isComponentInput(declaration, manifest)
                    && !(container && CHILD_LAYOUT_PROPERTIES.has(declaration.property)))) {
                    for (const name of components) {
                        add("CO10", name, sheet.file, "", rule.selector);
                    }
                }
            }
            // A feature class on a component's element, as `.sf-reject` on `class="btn sf-reject"`.
            if (entry.kind === "feature" && components.length === 0) {
                for (const name of element.filter((candidate) => beside.has(candidate))) {
                    const container = [...beside.get(name)].every(isContainer);
                    const restyles = rule.declarations.filter((declaration) => !isPlacementBeside(declaration, sheet.file, manifest, container));
                    if (restyles.length > 0) {
                        add("CO10", name, sheet.file, "", rule.selector, {
                            components: [...beside.get(name)].sort(),
                            properties: [...new Set(restyles.map((declaration) => declaration.property))],
                        });
                    }
                }
            }
        }
    }

    const allowedFeatures = (consumer) => {
        const allowed = new Set();
        // A parent cycle is already a manifest error, and the walk stops where it repeats.
        for (let feature = featureOfConsumer.get(consumer); feature !== undefined && !allowed.has(feature); feature = features[feature]?.parent) {
            allowed.add(feature);
        }

        return allowed;
    };

    const used = new Set();
    for (const [consumer, usage] of usages) {
        const allowed = allowedFeatures(consumer);
        for (const name of usage.weak) {
            used.add(name);
        }
        for (const name of usage.classes) {
            used.add(name);
            if (!styled.has(name)) {
                continue;
            }
            const owner = resolve.ownerOf(name);
            const feature = owner === null ? null : ownerFeature(owner);
            if (feature !== null && !allowed.has(feature)) {
                add("CO4", name, owner, consumer);
            }
        }
        // A stem that is itself a styled class reads as `btn<?= $extra ?>`, which appends classes.
        const stems = [...usage.stems].filter((stem) => !styled.has(stem));
        for (const prefix of [...usage.prefixes, ...stems]) {
            if (resolve.isState(prefix) || resolve.isVendor(prefix)) {
                continue;
            }
            const owner = resolve.ownerOf(prefix);
            const feature = owner === null ? null : ownerFeature(owner);
            if (feature !== null && !allowed.has(feature)) {
                add("CO4", `${prefix}*`, owner, consumer);
            }
            if (!resolve.inFamily(prefix)) {
                add("CO7", `${prefix}*`, owner ?? "", consumer);
            }
        }
    }

    for (const name of styled) {
        const owner = resolve.ownerOf(name);
        if (owner === null || resolve.isState(name) || resolve.isVendor(name)) {
            continue;
        }
        if (!used.has(name) && !resolve.inFamily(name)) {
            add("CO7", name, owner);
        }
    }

    const banned = new Set(manifest.bannedWords ?? []);
    for (const [name] of Object.entries(features)) {
        banned.add(name);
    }
    for (const entry of Object.values(files)) {
        if (entry.kind === "feature") {
            for (const prefix of entry.owns ?? []) {
                banned.add(prefix);
            }
        }
    }
    for (const [file, entry] of Object.entries(files)) {
        if (entry.kind !== "component") {
            continue;
        }
        for (const prefix of entry.owns ?? []) {
            const word = [...banned].find((candidate) => entryMatches(candidate, prefix));
            if (word !== undefined) {
                add("CO6", prefix, file, "", word);
            }
        }
    }

    for (const [file, entry] of Object.entries(files)) {
        const imports = layers.get(file) ?? [];
        if (imports.length === 0) {
            add("CO8", "", file, "", "not imported by any layout");
            continue;
        }
        for (const {layer, layout} of imports) {
            if (LAYER_KINDS[layer] !== entry.kind) {
                add("CO8", "", file, layout, `kind ${entry.kind}, layer ${layer}`);
            }
        }
    }

    for (const [patternName, pattern] of Object.entries(manifest.patterns ?? {})) {
        for (const name of styled) {
            const owner = resolve.ownerOf(name);
            if (owner === null || files[owner]?.kind !== "feature") {
                continue;
            }
            if (restyled.has(name) && (pattern.nouns ?? []).some((noun) => nounMatches(name, noun))) {
                add("CO9", name, owner, "", `${patternName}:${pattern.component}`);
            }
        }
    }

    // CO11: a control's height comes from the control height tokens.
    const controls = manifest.controls ?? [];
    const isControl = (name) => controls.some((control) => name === control || name.startsWith(`${control}--`));
    for (const sheet of sheets) {
        for (const rule of sheet.rules) {
            const named = rule.subject.filter(isControl);
            // A textarea is a field of several lines, so it shares no row's height.
            if (named.length === 0 || /^textarea(?![\w-])/u.test(subjectCompound(rule.selector))) {
                continue;
            }
            for (const declaration of rule.declarations) {
                if (HEIGHT_PROPERTIES.has(declaration.property) && !CONTROL_HEIGHT.test(declaration.value)) {
                    add("CO11", named[0], sheet.file, "", rule.selector, {properties: [`${declaration.property}: ${declaration.value}`]});
                }
            }
        }
    }

    // CO12: a pill or a circle with a fill or an edge, drawn on a feature's own class. A dot
    // drawn by a pseudo-element is a glyph inside the element rather than a pill.
    for (const mark of paintedRules(manifest, sheets)) {
        const pill = (mark.look.fill !== null || mark.look.edge !== null) && PILL_RADIUS.test(mark.look.radius ?? "");
        if (pill && !subjectCompound(mark.selector).includes("::")) {
            add("CO12", mark.own[0], mark.file, "", mark.selector);
        }
    }

    const exceptions = manifest.exceptions ?? [];
    const usedExceptions = new Set();
    const result = [];
    for (const violation of violations.values()) {
        const index = exceptions.findIndex((exception) => exception.rule === violation.rule
            && exception.class === violation.class
            && (exception.file === undefined || exception.file === violation.file));
        if (index !== -1) {
            usedExceptions.add(index);
            continue;
        }
        result.push(violation);
    }

    return {
        violations: result.sort(compareViolations),
        unusedExceptions: exceptions.filter((_, index) => !usedExceptions.has(index)),
    };
}

function compareViolations(left, right) {
    return keyOf(left).localeCompare(keyOf(right), "en");
}

/**
 * The identity a violation is deduplicated and sorted by. CO1, CO2, CO3, CO10 and CO11 add the
 * canonical selector. CO4 adds the consumer file, and CO6, CO7 and CO8 the consumer or layout
 * they name.
 */
function keyOf(violation) {
    return `${violation.rule}|${violation.file}|${violation.class}|${violation.consumer ?? ""}|${violation.selector ?? ""}`;
}

// ---------------------------------------------------------------------------------------------
// Messages

function describe(violation, manifest) {
    const {rule, file, consumer, detail} = violation;
    const name = violation.class;
    const kindOf = (css) => {
        const entry = manifest.files[css];
        if (entry === undefined) {
            return "no manifest entry";
        }

        return entry.kind === "feature" ? `feature ${entry.feature}` : entry.kind;
    };
    const tail = `Manifest: ${MANIFEST_PATH}. Rules: ${RULES_LINK}`;

    switch (rule) {
        case "CO1":
            return `CO1 ${name} in ${file} has no owner in the manifest. Rename it under a prefix a stylesheet owns, `
                + `add its prefix to the owning file's "owns", or declare it a state, vendor or family class. `
                + `Selector: ${detail}. ${tail}`;
        case "CO2":
            return `CO2 ${file} styles ${name} in "${detail}" without naming a class ${file} owns. `
                + "Scope the rule under one of this file's classes, or move it to the file that owns the class. "
                + tail;
        case "CO3":
            return `CO3 ${file} is a ${kindOf(file)} and names ${name}, which belongs to a feature, in "${detail}". `
                + "A shared stylesheet never names a feature class. Give the variant a neutral modifier the feature "
                + `opts into from markup. ${tail}`;
        case "CO4":
            return `CO4 ${name} is owned by ${file} (${kindOf(file)}) and used by ${consumer}, which is not one of `
                + "that feature's consumers. Move it to a component stylesheet under a name without the feature's "
                + `word, or move the markup. ${tail}`;
        case "CO6":
            return `CO6 ${file} is a component and owns "${name}", which starts with the feature word "${detail}". `
                + `A component's prefix names what the component is. ${tail}`;
        case "CO7":
            if (name.endsWith("*")) {
                const prefix = name.slice(0, -1);
                const entry = /[-_]$/u.test(prefix) ? `"${prefix}"` : `{"stem": "${prefix}", "reason": "..."}`;

                return `CO7 ${consumer} builds classes from the prefix ${prefix} at run time, and no `
                    + `family in the manifest declares it. Add ${entry} to "families" once the `
                    + `construction is read and intended. ${tail}`;
            }

            return `CO7 ${name} is styled in the stylesheets and owned by ${file}, and no consumer uses it. `
                + `Delete its rules, or declare the dynamic family that builds it. ${tail}`;
        case "CO8":
            return `CO8 ${file} is declared ${kindOf(file)} and ${detail}${consumer === "" ? "" : ` in ${consumer}`}. `
                + `A stylesheet's kind matches the layer that imports it. ${tail}`;
        case "CO9": {
            const [pattern, component] = detail.split(":");

            return `CO9 ${name} in ${file} is a ${pattern}, and ${pattern} is ${component}. Use the component and `
                + `its size variants, and remove ${name}. If it must look different, add a variant to ${component} `
                + `with the reason, or list an exception with a reason. Catalog: ${CATALOG_LINK}`;
        }
        case "CO12":
            return `CO12 ${file} draws a pill on ${name} in "${detail}". A pill or a circle with a fill or an edge `
                + "is a Badge when it reports and a Chip when it is a choice. Use the component and its tone, or list "
                + `an exception with a reason. Catalog: ${CATALOG_LINK}. ${tail}`;
        case "CO11":
            return `CO11 ${file} sets ${violation.properties.join(", ")} on the control ${name} in "${detail}". A control `
                + "is as tall as var(--ctl-height), var(--ctl-height-sm), var(--ctl-height-xs) or var(--ctl-height-lg), so "
                + `controls of one size line up in a row. Use the token of the size the context needs. ${tail}`;
        case "CO10":
            if (violation.components !== undefined) {
                return `CO10 ${file} restyles ${violation.components.join(" and ")} through ${name} in "${detail}", `
                    + `because markup puts ${name} on the same element. It sets ${violation.properties.join(", ")}. `
                    + `${PLACEMENT_SENTENCE} Use a variant from the component's file, or move the look onto an `
                    + `element of the feature's own. ${tail}`;
            }

            return `CO10 ${file} restyles `
                + `${analyzeSelector(detail).subject.includes(name) ? "" : "an element inside "}the component class `
                + `${name} in "${detail}". ${PLACEMENT_SENTENCE} `
                + `Use a size variant from the component's file. ${tail}`;
        default:
            return `${rule} ${name} ${file} ${consumer}`;
    }
}

// ---------------------------------------------------------------------------------------------
// Paint report. A feature that draws a mark on its own class picks its own tokens, and nothing
// fails when a second feature draws the same meaning another way. The report groups those
// rules by the look they draw, so one meaning drawn twice stands out. It is read rather than
// enforced, because a feature also draws legitimate one-offs.

const EDGE_SIDES = {
    border: ["top", "right", "bottom", "left"],
    "border-color": ["top", "right", "bottom", "left"],
    "border-block": ["top", "bottom"],
    "border-block-color": ["top", "bottom"],
    "border-inline": ["left", "right"],
    "border-inline-color": ["left", "right"],
};
for (const [side, physical] of [["top", "top"], ["right", "right"], ["bottom", "bottom"], ["left", "left"],
    ["block-start", "top"], ["block-end", "bottom"], ["inline-start", "left"], ["inline-end", "right"]]) {
    EDGE_SIDES[`border-${side}`] = [physical];
    EDGE_SIDES[`border-${side}-color`] = [physical];
}

// The properties that give a mark its shape. They are printed beside each rule and do not
// decide its group, so one look drawn at two sizes lands in one group.
const SHAPE_PROPERTIES = new Set([
    "border-radius", "padding", "padding-block", "padding-inline", "padding-top", "padding-right",
    "padding-bottom", "padding-left", "height", "min-height", "font-size", "font-weight", "line-height",
]);

// CO12: the corner radius of a pill or a circle.
const PILL_RADIUS = /^(?:var\(--radius-pill\)|9{3,}px|50%)$/u;

const BLANK_PAINT = /^(?:none|transparent|inherit|initial|unset|revert|0)$/iu;
const BORDER_WIDTH_OR_STYLE = /(?<=^|\s)(?:-?\d*\.?\d+(?:px|rem|em)?|thin|medium|thick|solid|dashed|dotted|double|groove|ridge|inset|outset|hidden|none)(?=\s|$)/giu;
const LOOK_CHANNELS = ["fill", "edge", "ink", "shadow"];
const PAINT_SECTIONS = [
    {channel: "look", title: "Same look in several features (fill, edge, ink and shadow all match)"},
    {channel: "fill", title: "Same fill in several features"},
    {channel: "edge", title: "Same edge in several features"},
    {channel: "state", title: "One state class drawn several ways"},
    {channel: "mark", title: "Small marks, by corner radius (every one is listed)"},
];

function paintValue(value) {
    return value.replace(/\s*!important$/iu, "").replace(/\s+/gu, " ").trim();
}

/** The color of a border declaration without its width or style, or null when it draws no edge. */
function edgeColor(value) {
    const color = paintValue(value).replace(BORDER_WIDTH_OR_STYLE, "").replace(/\s+/gu, " ").trim();
    const drawsNothing = /(?:^|\s)(?:none|hidden)(?:\s|$)/iu.test(value) || /^0(?:px)?$/u.test(paintValue(value));

    return color === "" || BLANK_PAINT.test(color) || drawsNothing ? null : color;
}

/** What a rule's declarations draw, as fill, edge, ink and shadow, and the shape around them. */
function lookOf(declarations) {
    const look = {fill: null, edge: null, ink: null, shadow: null};
    const sides = {top: null, right: null, bottom: null, left: null};
    const shape = new Map();
    for (const {property, value} of declarations) {
        const painted = BLANK_PAINT.test(paintValue(value)) ? null : paintValue(value);
        if (property === "background" || property === "background-color") {
            look.fill = painted;
        } else if (property === "color") {
            look.ink = paintValue(value);
        } else if (property === "box-shadow") {
            look.shadow = painted;
        } else if (EDGE_SIDES[property] !== undefined) {
            for (const side of EDGE_SIDES[property]) {
                sides[side] = edgeColor(value);
            }
        } else if (SHAPE_PROPERTIES.has(property)) {
            shape.set(property, paintValue(value));
        }
    }
    const drawn = Object.entries(sides).filter(([, color]) => color !== null);
    if (drawn.length === 4 && drawn.every(([, color]) => color === drawn[0][1])) {
        look.edge = drawn[0][1];
    } else if (drawn.length > 0) {
        look.edge = drawn.map(([side, color]) => `${side} ${color}`).join(", ");
    }

    return {
        ...look,
        radius: shape.get("border-radius") ?? null,
        shape: [...shape].map(([property, value]) => `${property}: ${value}`).join("; "),
    };
}

/** A pill, a tag or a counter: a drawn box with a radius, a font size and a height or padding. */
function isSmallMark(look) {
    return (look.fill !== null || look.edge !== null) && /(?:^|; )border-radius: /u.test(look.shape)
        && /(?:^|; )font-size: /u.test(look.shape) && /(?:^|; )(?:height|min-height|padding[\w-]*): /u.test(look.shape);
}

function lookKey(look) {
    return LOOK_CHANNELS.map((channel) => `${channel} ${look[channel] ?? "-"}`).join(" | ");
}

/**
 * The feature rules that draw a fill, an edge or a shadow on a class their feature owns.
 * A rule whose subject also names a component class is CO10's.
 */
function paintedRules(manifest, sheets) {
    const resolve = createResolver(manifest);
    const files = manifest.files;
    const marks = [];
    for (const sheet of sheets) {
        const feature = files[sheet.file]?.kind === "feature" ? files[sheet.file].feature : null;
        if (feature === null) {
            continue;
        }
        for (const rule of sheet.rules) {
            const owners = rule.subject.map((name) => files[resolve.ownerOf(name) ?? ""]);
            const own = rule.subject.filter((name, index) => owners[index]?.feature === feature);
            const component = owners.some((owner) => SHARED_KINDS.has(owner?.kind));
            const look = lookOf(rule.declarations);
            if (own.length === 0 || component || (look.fill === null && look.edge === null && look.shadow === null)) {
                continue;
            }
            marks.push({
                feature,
                own,
                file: sheet.file,
                line: rule.line,
                selector: rule.selector,
                states: rule.subject.filter((name) => resolve.isState(name)),
                look,
            });
        }
    }

    return marks;
}

/**
 * The paint report as sections of groups `{key, features, looks, marks}`. A group spans two
 * features, or two rules when `all` is set, and a state group also draws two looks. The groups
 * that span the most features lead.
 */
function paintReport({manifest, cssEntries}, {all = false} = {}) {
    const marks = paintedRules(manifest, parseStylesheets(cssEntries, []));
    const keysOf = {
        look: (mark) => [lookKey(mark.look)],
        fill: (mark) => (mark.look.fill === null ? [] : [mark.look.fill]),
        edge: (mark) => (mark.look.edge === null ? [] : [mark.look.edge]),
        state: (mark) => mark.states,
        mark: (mark) => (isSmallMark(mark.look) ? [/(?:^|; )border-radius: ([^;]+)/u.exec(mark.look.shape)[1]] : []),
    };

    return PAINT_SECTIONS.map(({channel, title}) => {
        const grouped = new Map();
        for (const mark of marks) {
            for (const key of keysOf[channel](mark)) {
                grouped.set(key, [...(grouped.get(key) ?? []), mark]);
            }
        }
        const groups = [...grouped].map(([key, list]) => ({
            key,
            features: [...new Set(list.map((mark) => mark.feature))].sort(),
            looks: new Set(list.map((mark) => lookKey(mark.look))).size,
            marks: list,
        })).filter((group) => channel === "mark" || ((all ? group.marks.length > 1 : group.features.length > 1)
            && (channel !== "state" || group.looks > 1)));
        groups.sort((left, right) => right.features.length - left.features.length
            || right.marks.length - left.marks.length || left.key.localeCompare(right.key, "en"));

        return {channel, title, groups};
    });
}

function formatPaintReport(sections) {
    const lines = [];
    for (const {channel, title, groups} of sections) {
        lines.push("", `== ${title}: ${groups.length} groups`);
        for (const group of groups) {
            const looks = channel === "state" || channel === "mark" ? `, ${group.looks} looks` : "";
            lines.push("", `${channel} ${group.key}  [${group.features.length} features${looks}: ${group.features.join(", ")}]`);
            for (const mark of group.marks) {
                lines.push(`  ${mark.file}:${mark.line}  ${mark.selector}`);
                if (channel !== "look") {
                    lines.push(`      ${lookKey(mark.look)}`);
                }
                if (mark.look.shape !== "") {
                    lines.push(`      ${mark.look.shape}`);
                }
            }
        }
    }

    return `${lines.join("\n")}\n`;
}

// ---------------------------------------------------------------------------------------------
// Entry points

/**
 * Validates ownership over supplied sources and returns `{errors, violations}`.
 *
 * `errors` are manifest problems. `violations` carry rule ids.
 */
function validateOwnership({manifest, cssEntries, consumerEntries, layoutEntries}) {
    const errors = [];
    const sheets = parseStylesheets(cssEntries, errors);
    const cssFiles = sheets.map((sheet) => sheet.file);
    const consumerFiles = consumerEntries.map(([file]) => normalizePath(file));
    const featureOfConsumer = validateManifest(manifest, cssFiles, consumerFiles, errors);
    const usages = new Map(consumerEntries.map(([file, source]) => {
        const normalized = normalizePath(file);

        return [normalized, extractConsumerUsage(normalized, source, manifest.presenters ?? {})];
    }));
    validateExemptions(manifest, usages, errors);
    validatePresenters(manifest, consumerEntries, errors);
    const layers = layersFromLayouts(layoutEntries);
    const computed = computeViolations({manifest, sheets, usages, featureOfConsumer, layers});
    for (const exception of computed.unusedExceptions) {
        errors.push(`${MANIFEST_PATH}: exception ${exception.rule} ${exception.class} matches no violation. Remove it.`);
    }

    return {errors, violations: computed.violations};
}

function listFiles(root, directory, extension, recursive) {
    const absolute = path.join(root, directory);
    if (!fs.existsSync(absolute)) {
        return [];
    }
    const found = [];
    for (const entry of fs.readdirSync(absolute, {withFileTypes: true})) {
        const relative = `${directory}/${entry.name}`;
        if (entry.isDirectory() && recursive) {
            found.push(...listFiles(root, relative, extension, recursive));
        } else if (entry.isFile() && entry.name.endsWith(extension)) {
            found.push(relative);
        }
    }

    return found;
}

function readEntries(root, files) {
    return files.sort().map((file) => [file, fs.readFileSync(path.join(root, file), "utf8")]);
}

function loadRepository(repositoryRoot) {
    const cssFiles = listFiles(repositoryRoot, CSS_DIRECTORY, ".css", false);
    const consumerFiles = CONSUMER_ROOTS.flatMap(({directory, extension, recursive}) => listFiles(repositoryRoot, directory, extension, recursive));

    return {
        manifest: JSON.parse(fs.readFileSync(path.join(repositoryRoot, MANIFEST_PATH), "utf8")),
        cssEntries: readEntries(repositoryRoot, cssFiles),
        consumerEntries: readEntries(repositoryRoot, [...new Set(consumerFiles)]),
        layoutEntries: readEntries(repositoryRoot, LAYOUT_FILES.filter((file) => fs.existsSync(path.join(repositoryRoot, file)))),
    };
}

/** The repository check: manifest errors and violations, as messages. */
function validateRepository(repositoryRoot) {
    const repository = loadRepository(repositoryRoot);
    const {errors, violations} = validateOwnership(repository);

    return [...errors, ...violations.map((violation) => describe(violation, repository.manifest))];
}

function runCli(argv) {
    const root = process.cwd();
    const repository = loadRepository(root);
    if (argv.includes("--paint-report")) {
        process.stdout.write(formatPaintReport(paintReport(repository, {all: argv.includes("--all")})));
        return;
    }
    const {errors, violations} = validateOwnership(repository);

    if (argv.includes("--report")) {
        const byFile = new Map();
        for (const violation of violations) {
            const list = byFile.get(violation.file) ?? [];
            list.push(violation);
            byFile.set(violation.file, list);
        }
        for (const [file, list] of [...byFile].sort(([left], [right]) => left.localeCompare(right, "en"))) {
            const counts = RULE_IDS.map((rule) => [rule, list.filter((violation) => violation.rule === rule).length])
                .filter(([, count]) => count > 0).map(([rule, count]) => `${rule} ${count}`).join(", ");
            process.stdout.write(`\n${file || "(no owner)"}: ${counts}\n`);
            for (const violation of list) {
                process.stdout.write(`  ${describe(violation, repository.manifest)}\n`);
            }
        }
        const totals = RULE_IDS.map((rule) => `${rule} ${violations.filter((violation) => violation.rule === rule).length}`);
        process.stdout.write(`\n${violations.length} violations: ${totals.join(", ")}\n`);
    }

    const failures = [...errors, ...violations.map((violation) => describe(violation, repository.manifest))];
    if (failures.length > 0) {
        process.stderr.write(`CSS class ownership failed:\n${failures.map((failure) => `- ${failure}`).join("\n")}\n`);
        process.exitCode = 1;
        return;
    }

    process.stdout.write("CSS class ownership passed.\n");
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    runCli(process.argv.slice(2));
}

export {
    MANIFEST_PATH,
    analyzeSelector,
    canonicalSelector,
    describe,
    extractConsumerUsage,
    layersFromLayouts,
    lexJs,
    lexPhp,
    loadRepository,
    paintReport,
    validateOwnership,
    validateRepository,
};
