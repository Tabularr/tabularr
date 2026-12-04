// Acceptance gate: every color token a stylesheet names says what the color is for. The names
// follow `--{tone}-{role}-{prominence}-{state}`, and rules CR1 to CR4 are in
// docs/STYLE_GUIDELINES.md "Color Tokens". Every violation fails.
// Run by `npm run lint:css` and by the merge gate's CssContractsTest; exit 1 = violation.
//
//   node tools/css-color-roles.mjs            check the tree
//   node tools/css-color-roles.mjs --report   also print every violation grouped by rule and file

import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import postcss from "postcss";
import valueParser from "postcss-value-parser";

const CSS_DIRECTORY = "web/assets/css";
const TOKENS_FILE = "web/assets/css/app/tokens.css";
const THEMES_DIRECTORY = "web/assets/css/themes";
const RULES_LINK = "docs/STYLE_GUIDELINES.md#2-color-tokens";

// Files outside the stylesheets that can name a token, for CR2 and CR4.
const REFERENCE_ROOTS = [
    {directory: "src", extension: ".php"},
    {directory: "web/assets/js/app", extension: ".js"},
];

// A highlight tone is the neon of its base tone, so its name is two words.
export const TONES = ["accent", "accent2", "accent-highlight", "success", "info", "warning", "warning-highlight", "danger", "danger-highlight", "running", "canceled", "changed", "queued", "neutral"];
export const ROLES = ["bg", "border", "text", "icon", "content"];
export const PROMINENCES = ["muted", "emphasis"];
export const LEVELS = ["deeper", "main", "surface", "elevated"];
export const STATES = ["hover", "active", "selected", "disabled"];
// The one pair of states a name may carry, in this order.
const STATE_PAIRS = ["selected-hover"];
export const RULE_IDS = ["CR1", "CR2", "CR3", "CR4"];

// A color token whose first segment is one of these is held to the grammar. A prominence word
// never starts a valid name, so `--muted` fails rather than escaping the check.
const HEADS = new Set([...TONES, "text", "border", "bg", ...PROMINENCES]);
// The style decoration palette and the file type colors stay outside the grammar, so a stylesheet
// may mix them.
const UNGOVERNED_PALETTE = /^--(?:style|file)-/u;
const COLOR_FUNCTIONS = new Set(["rgb", "rgba", "hsl", "hsla", "hwb", "lab", "lch", "oklab", "oklch", "color", "color-mix", "light-dark"]);
const COLOR_WORD = /^(?:#[0-9a-f]{3,8}|transparent|currentcolor)$/iu;
const TOKEN_NAME = /(?<![\w-])--[a-z][a-z0-9-]*(?![\w-])/gu;
const VAR_REFERENCE = /var\(\s*(--[a-z][a-z0-9-]*)/gu;
// A view or a script sets a custom property in a style attribute or through setProperty().
const RUNTIME_ASSIGNMENT = /(?<![\w-])(--[a-z][a-z0-9-]*)\s*:|setProperty\(\s*["'](--[a-z][a-z0-9-]*)["']/gu;

function normalizePath(filePath) {
    return filePath.replaceAll("\\", "/");
}

/**
 * The slots of a role token name, or null when the name does not follow the grammar.
 *
 * `--warning-text-muted` gives `{tone: "warning", role: "text", prominence: "muted", states: []}`.
 */
export function parseRoleName(name) {
    const words = name.replace(/^--/u, "").split("-");
    const twoWordTone = words.length > 1 && TONES.includes(`${words[0]}-${words[1]}`);
    const head = twoWordTone ? `${words[0]}-${words[1]}` : words[0];
    const rest = words.slice(twoWordTone ? 2 : 1);
    let index = 0;
    const take = (values) => (index < rest.length && values.includes(rest[index]) ? rest[index++] : undefined);
    const slots = {};
    if (TONES.includes(head)) {
        slots.tone = head;
        slots.role = take(ROLES);
        slots.prominence = take(PROMINENCES);
    } else if (head === "text" || head === "border") {
        slots.role = head;
        slots.prominence = take(PROMINENCES);
    } else if (head === "bg") {
        slots.role = head;
        slots.level = take(LEVELS);
    } else {
        return null;
    }
    const states = rest.slice(index);
    if (!states.every((state) => STATES.includes(state))) {
        return null;
    }
    if (states.length > 1 && !STATE_PAIRS.includes(states.join("-"))) {
        return null;
    }
    if (head === "bg" && slots.level === undefined && states.length === 0) {
        return null;
    }

    return {...slots, states};
}

function headOf(name) {
    return name.replace(/^--/u, "").split("-")[0];
}

function canonicalExpression(text) {
    return text.replace(/\s+/gu, " ").replace(/\(\s+/gu, "(").replace(/\s+\)/gu, ")").replace(/\s*,\s*/gu, ", ").trim();
}

function varNamesIn(nodes) {
    const names = [];
    valueParser.walk(nodes, (node) => {
        if (node.type === "function" && node.value.toLowerCase() === "var") {
            const name = node.nodes.find((child) => child.type === "word" && child.value.startsWith("--"));
            if (name !== undefined) {
                names.push(name.value);
            }
        }
    });

    return names;
}

function isRelativeColor(node) {
    const first = node.nodes.find((child) => child.type !== "space");

    return COLOR_FUNCTIONS.has(node.value.toLowerCase()) && first?.type === "word" && first.value.toLowerCase() === "from";
}

function parseSheets(cssEntries) {
    return cssEntries.map(([file, css]) => ({file: normalizePath(file), root: postcss.parse(css, {from: file})}));
}

/** Every custom property the token and theme files declare, with each value it takes. */
function declaredTokens(sheets, isTokenSource) {
    const declared = new Map();
    for (const {file, root} of sheets) {
        if (!isTokenSource(file)) {
            continue;
        }
        root.walkDecls(/^--/u, (declaration) => {
            const entry = declared.get(declaration.prop) ?? {files: [], values: []};
            if (!entry.files.includes(file)) {
                entry.files.push(file);
            }
            entry.values.push(declaration.value);
            declared.set(declaration.prop, entry);
        });
    }

    return declared;
}

/** A predicate telling whether a declared token holds a color, as opposed to a size or a number. */
function colorClassifier(declared) {
    const known = new Map();
    const isColor = (name, seen = new Set()) => {
        if (known.has(name)) {
            return known.get(name);
        }
        if (seen.has(name) || !declared.has(name)) {
            return false;
        }
        seen.add(name);
        const result = declared.get(name).values.some((value) => {
            let found = false;
            valueParser(value).walk((node) => {
                if (found) {
                    return false;
                }
                if (node.type === "function" && COLOR_FUNCTIONS.has(node.value.toLowerCase())) {
                    found = true;
                } else if (node.type === "word" && (COLOR_WORD.test(node.value) || (node.value.startsWith("--") && isColor(node.value, seen)))) {
                    found = true;
                }

                return undefined;
            });

            return found;
        });
        known.set(name, result);

        return result;
    };

    return isColor;
}

/**
 * A predicate telling whether a name carries a theme color into a mix: a color token the token and
 * theme files declare, or a custom property a stylesheet sets to one. A property a view or a
 * script sets holds a color known only at run time, so it carries none.
 */
function themeColorCarrier(sheets, isTokenSource, declared, isColor, setAtRuntime) {
    const localValues = new Map();
    for (const {file, root} of sheets) {
        if (isTokenSource(file)) {
            continue;
        }
        root.walkDecls(/^--/u, (declaration) => {
            localValues.set(declaration.prop, [...(localValues.get(declaration.prop) ?? []), declaration.value]);
        });
    }
    const carries = (name, seen = new Set()) => {
        if (UNGOVERNED_PALETTE.test(name) || seen.has(name)) {
            return false;
        }
        if (declared.has(name)) {
            return isColor(name);
        }
        if (setAtRuntime.has(name) || !localValues.has(name)) {
            return false;
        }
        seen.add(name);

        return localValues.get(name).some((value) => varNamesIn(valueParser(value).nodes).some((inner) => carries(inner, seen)));
    };

    return carries;
}

function addCounted(counted, rule, file, expression) {
    const key = `${rule}|${file}|${expression}`;
    const entry = counted.get(key) ?? {rule, file, expression, count: 0};
    entry.count += 1;
    counted.set(key, entry);
}

/**
 * Every violation in the supplied sources.
 *
 * CR2 and CR3 violations carry a `count` of uses in their file. CR1 and CR4 name a token.
 */
export function analyze({cssEntries, referenceEntries = [], tokensFile = TOKENS_FILE, themesDirectory = THEMES_DIRECTORY}) {
    const themePrefix = `${normalizePath(themesDirectory)}/`;
    const isTokenSource = (file) => file === normalizePath(tokensFile) || file.startsWith(themePrefix);
    const sheets = parseSheets(cssEntries);
    const declared = declaredTokens(sheets, isTokenSource);
    const isColor = colorClassifier(declared);
    const governed = (name) => HEADS.has(headOf(name)) && isColor(name);
    const setAtRuntime = new Set(referenceEntries.flatMap(([, source]) => [...source.matchAll(RUNTIME_ASSIGNMENT)].map((match) => match[1] ?? match[2])));
    const carriesThemeColor = themeColorCarrier(sheets, isTokenSource, declared, isColor, setAtRuntime);
    const counted = new Map();
    const referenced = new Set();

    for (const {file, root} of sheets) {
        const tokenSource = isTokenSource(file);
        root.walkDecls((declaration) => {
            const parsed = valueParser(declaration.value);
            for (const name of varNamesIn(parsed.nodes)) {
                if (name !== declaration.prop) {
                    referenced.add(name);
                }
                if (!tokenSource && governed(name) && parseRoleName(name) === null) {
                    addCounted(counted, "CR2", file, name);
                }
            }
            if (tokenSource) {
                return;
            }
            parsed.walk((node) => {
                if (node.type !== "function") {
                    return undefined;
                }
                const fn = node.value.toLowerCase();
                if (fn !== "color-mix" && !isRelativeColor(node)) {
                    return undefined;
                }
                // A color known only at run time may be mixed over a theme color, as a title tag's
                // color is mixed into its chip's fill, because no role can hold it.
                const names = varNamesIn(node.nodes);
                if (names.some((name) => carriesThemeColor(name)) && !names.some((name) => setAtRuntime.has(name) && !declared.has(name))) {
                    addCounted(counted, "CR3", file, canonicalExpression(valueParser.stringify(node)));
                }

                return false;
            });
        });
    }

    for (const [file, source] of referenceEntries) {
        const normalized = normalizePath(file);
        for (const [name] of source.matchAll(TOKEN_NAME)) {
            referenced.add(name);
        }
        for (const [, name] of source.matchAll(VAR_REFERENCE)) {
            if (governed(name) && parseRoleName(name) === null) {
                addCounted(counted, "CR2", normalized, name);
            }
        }
    }

    const violations = [];
    for (const [name, {files}] of declared) {
        if (!governed(name)) {
            continue;
        }
        if (parseRoleName(name) === null) {
            violations.push({rule: "CR1", file: files[0], expression: name});
        }
        if (files.includes(normalizePath(tokensFile)) && !referenced.has(name)) {
            violations.push({rule: "CR4", file: normalizePath(tokensFile), expression: name});
        }
    }
    violations.push(...counted.values());

    return violations.sort(compareViolations);
}

function compareViolations(left, right) {
    return RULE_IDS.indexOf(left.rule) - RULE_IDS.indexOf(right.rule)
        || left.file.localeCompare(right.file, "en")
        || left.expression.localeCompare(right.expression, "en");
}

/** The message for one violation, with its fix. */
export function describe(violation) {
    const {rule, file, expression, count} = violation;
    const times = count === 1 ? "once" : `${count} times`;
    switch (rule) {
        case "CR1":
            return `CR1 ${file} declares ${expression}, which does not follow --{tone}-{role}-{prominence}-{state}. `
                + `Name it for its use case from the catalog in ${RULES_LINK}.`;
        case "CR2":
            return `CR2 ${file} uses ${expression} ${times}. The name says how the color is made rather than what it is for. `
                + `Use the role token for the use case from ${RULES_LINK}.`;
        case "CR3":
            return `CR3 ${file} mixes a theme color locally ${times}: ${expression}. `
                + "Use a role token. A use no role covers gets a new role in tokens.css, never a local mix.";
        case "CR4":
            return `CR4 ${file} declares ${expression}, and no stylesheet, view or script references it. `
                + "Delete it, and its overrides in the themes.";
        default:
            return `${rule} ${file} ${expression}`;
    }
}

function listFiles(root, directory, extension) {
    const absolute = path.join(root, directory);
    if (!fs.existsSync(absolute)) {
        return [];
    }

    return fs.readdirSync(absolute, {withFileTypes: true}).flatMap((entry) => {
        const relative = `${directory}/${entry.name}`;
        if (entry.isDirectory()) {
            return listFiles(root, relative, extension);
        }

        return entry.isFile() && entry.name.endsWith(extension) ? [relative] : [];
    });
}

function readEntries(root, files) {
    return files.sort().map((file) => [file, fs.readFileSync(path.join(root, file), "utf8")]);
}

/** The stylesheets and the reference files of the tree at `root`. */
export function loadRepository(root) {
    return {
        cssEntries: readEntries(root, listFiles(root, CSS_DIRECTORY, ".css")),
        referenceEntries: readEntries(root, REFERENCE_ROOTS.flatMap(({directory, extension}) => listFiles(root, directory, extension))),
    };
}

function report(violations) {
    for (const rule of RULE_IDS) {
        const list = violations.filter((violation) => violation.rule === rule);
        if (list.length === 0) {
            continue;
        }
        process.stdout.write(`\n${rule}: ${list.length}\n`);
        let file = null;
        for (const violation of list) {
            if (violation.file !== file) {
                file = violation.file;
                process.stdout.write(`  ${file}\n`);
            }
            process.stdout.write(`    ${violation.expression}${violation.count === undefined ? "" : ` x${violation.count}`}\n`);
        }
    }
    const totals = RULE_IDS.map((rule) => `${rule} ${violations.filter((violation) => violation.rule === rule).length}`);
    process.stdout.write(`\n${violations.length} violations: ${totals.join(", ")}\n`);
}

function runCli(argv) {
    const violations = analyze(loadRepository(process.cwd()));
    if (argv.includes("--report")) {
        report(violations);
    }
    if (violations.length > 0) {
        process.stderr.write(`CSS color roles failed:\n${violations.map((violation) => `- ${describe(violation)}`).join("\n")}\n`);
        process.exitCode = 1;
        return;
    }
    process.stdout.write("CSS color roles passed.\n");
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    runCli(process.argv.slice(2));
}
