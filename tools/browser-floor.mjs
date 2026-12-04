/**
 * Finds every CSS, JavaScript, and HTML feature the app uses that a browser at the floor lacks.
 *
 *     node tools/browser-floor.mjs          # the findings, exit 1 when there is one
 *     node tools/browser-floor.mjs --list   # the newest features in use too, newest first
 *
 * The first version of each feature is MDN's browser compatibility data, which tools/lint/
 * installs. tools/browser-floor.json holds the floor, and each feature above it that degrades or
 * is tested for before its use, with its reason. A feature whose fallback is at each use names the
 * files that have one. CODING_STANDARDS "The browser floor" states the rule.
 *
 * JavaScript is read through its types, so a member counts as the API of the type it is called
 * on. A vendored library under web/assets is minified and is not read.
 *
 * tools/browser-floor-faults.mjs finds what a browser of the floor has and draws wrong, and its
 * findings count as uses here.
 */

import fs from "node:fs";
import {createRequire} from "node:module";
import path from "node:path";
import {fileURLToPath} from "node:url";
import postcss from "postcss";
import valueParser from "postcss-value-parser";
import {FRAGMENT, missingResets, mixFaults, replacesByLoneFragment, summaryFaults, tokenColors} from "./browser-floor-faults.mjs";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const lintRequire = createRequire(path.join(root, "tools", "lint", "package.json"));

/** The browsers the floor names, by the data's names. An iPhone's or an iPad's Safari is its system's. */
export const BROWSERS = /** @type {const} */ (["chrome", "edge", "firefox", "safari"]);

/**
 * @typedef {{id: string, file: string, line: number}} Use
 * @typedef {{floor: Record<string, number>, degrades: Record<string, {reason: string, files?: string[]}>,
 *     faults?: Record<string, {without: Record<string, number|null>, instead: string}>,
 *     resets?: Array<{file: string, selector: string, declaration: string, reason: string}>}} Contract
 */

/** Ends the id of a use that a partial implementation covers. */
const PARTIAL = "#partial";

/** @returns {Contract} */
export function readContract() {
    return JSON.parse(fs.readFileSync(path.join(root, "tools", "browser-floor.json"), "utf8"));
}

/** @returns {Record<string, *>} */
export function readCompatData() {
    return lintRequire("@mdn/browser-compat-data");
}

/**
 * The first version that has a feature, by browser, or null where none does. Support behind a
 * flag, under another name, or under a prefix is no support, and a partial one is support only
 * for an id that says so.
 *
 * @param {Record<string, *>} data
 * @param {string} id
 * @returns {Record<string, number|null>}
 */
export function firstVersions(data, id) {
    const compat = /** @type {Record<string, *>} */ (compatAt(data, id));
    /** @type {Record<string, number|null>} */
    const versions = {};
    for (const browser of BROWSERS) {
        const usable = [compat.support[browser]].flat().filter((entry) => entry && !entry.flags && !entry.prefix
            && !entry.alternative_name && entry.version_added && entry.version_added !== "preview"
            && (entry.partial_implementation ? id.endsWith(PARTIAL) : !entry.version_removed));
        versions[browser] = usable.length === 0
            ? null
            : Math.min(...usable.map((entry) => Number.parseFloat(String(entry.version_added).replace("≤", ""))));
    }

    return versions;
}

/**
 * The browsers of the floor that lack the feature, with the version each first has it in.
 *
 * @param {Record<string, number|null>} versions
 * @param {Record<string, number>} floor
 * @returns {Record<string, number|null>}
 */
export function missingAt(versions, floor) {
    return Object.fromEntries(BROWSERS
        .filter((browser) => versions[browser] === null || versions[browser] > floor[browser])
        .map((browser) => [browser, versions[browser]]));
}

/**
 * The support entry at an id such as `css/properties/gap`, or null.
 *
 * @param {Record<string, *>} data
 * @param {string} id
 * @returns {Record<string, *>|null}
 */
export function compatAt(data, id) {
    /** @type {*} */
    let node = data;
    for (const part of id.replace(PARTIAL, "").split("/")) {
        if (!node || typeof node !== "object" || !Object.hasOwn(node, part)) {
            return null;
        }
        node = node[part];
    }

    return node?.__compat ?? null;
}

/**
 * The feature ids one stylesheet uses, with the line of each.
 *
 * A declaration under `@supports` with no `not`, a value an earlier declaration of the same property in the
 * rule stands in for, and a property whose `-webkit-` twin precedes it have a fallback of their
 * own, so none of them counts.
 *
 * @param {string} css
 * @param {Record<string, *>} data
 * @returns {Array<{id: string, line: number}>}
 */
export function cssFeatures(css, data) {
    /** @type {Array<{id: string, line: number}>} */
    const found = [];
    /** @param {string} id @param {import("postcss").Node} node */
    const add = (id, node) => {
        if (compatAt(data, id) !== null) {
            found.push({id, line: node.source?.start?.line ?? 0});
        }
    };
    /** @param {import("postcss").Node} node */
    const guarded = (node) => {
        for (let parent = /** @type {*} */ (node.parent); parent; parent = parent.parent) {
            if (parent.type === "atrule" && parent.name === "supports" && !/^\s*not\b/.test(parent.params)) {
                return true;
            }
        }
        return false;
    };

    const tree = postcss.parse(css);
    tree.walkAtRules((rule) => {
        if (guarded(rule)) {
            return;
        }
        add(`css/at-rules/${rule.name}`, rule);
        if (rule.name === "media") {
            if (/[<>]/.test(rule.params)) {
                add("css/at-rules/media/range_syntax", rule);
            }
            for (const match of rule.params.matchAll(/\(\s*([a-z-]+)\s*[:<>)]/g)) {
                add(`css/at-rules/media/${match[1]}`, rule);
            }
        }
    });
    tree.walkRules((rule) => {
        if (guarded(rule)) {
            return;
        }
        for (const match of rule.selector.matchAll(/:{1,2}([a-z-]+)/g)) {
            add(`css/selectors/${match[1]}`, rule);
        }
        if (rule.parent?.type === "rule") {
            add("css/selectors/nesting", rule);
        }
    });
    tree.walkDecls((declaration) => {
        const property = declaration.prop.toLowerCase();
        if (guarded(declaration) || /^-(?:webkit|moz)-/.test(property)) {
            return;
        }
        const custom = property.startsWith("--");
        const siblings = declaration.parent?.nodes ?? [];
        const earlier = siblings.slice(0, siblings.indexOf(declaration)).map((node) => /** @type {*} */ (node).prop);
        if (!custom && !earlier.includes(`-webkit-${property}`)) {
            add(`css/properties/${property}`, declaration);
        }
        if (!custom && earlier.includes(property)) {
            return;
        }
        valueParser(declaration.value).walk((node) => {
            const value = node.value.toLowerCase();
            if (node.type === "word") {
                if (!custom) {
                    add(`css/properties/${property}/${value}`, declaration);
                }
                const unit = /^[+-]?[\d.]+([a-z]+)$/.exec(value)?.[1];
                if (unit !== undefined) {
                    add(`css/types/length/${unit}`, declaration);
                    if (/^[sld]v/.test(unit)) {
                        add("css/types/length/viewport_percentage_units_small_large_dynamic", declaration);
                    }
                }
            }
            if (node.type === "function" && value !== "") {
                if (!custom) {
                    add(`css/properties/${property}/${value}`, declaration);
                }
                for (const group of ["", "color/", "gradient/", "image/", "transform-function/", "filter-function/", "easing-function/", "basic-shape/"]) {
                    add(`css/types/${group}${value}`, declaration);
                }
                if (node.nodes.find((child) => child.type === "word")?.value === "from") {
                    // Safari 17 reads the syntax but takes the hue as an angle, so it reads no
                    // sum of it and a number. The data calls that partial.
                    const channels = node.nodes.findIndex((child) => child.type === "div" && child.value === "/");
                    const hue = node.nodes.slice(0, channels === -1 ? undefined : channels)
                        .filter((child) => child.type === "word" || child.type === "function").at(-1);
                    const part = hue?.type === "function" && !/^calc\(\s*h\s*\*\s*[\d.]+\s*\)$/.test(valueParser.stringify(hue)) ? "" : PARTIAL;
                    add(`css/types/color/${value}/relative_syntax${part}`, declaration);
                }
            }
        });
    });

    return found;
}

/** The regular expression parts that have a first version of their own. */
const REGEXP_PARTS = /** @type {const} */ ([
    [/\(\?<[=!]/, "javascript/regular_expressions/lookbehind_assertion"],
    [/\(\?<[A-Za-z_$]/, "javascript/regular_expressions/named_capturing_group"],
    [/\(\?[ims]*-?[ims]+:/, "javascript/regular_expressions/modifier"],
    [/\\p\{/i, "javascript/regular_expressions/unicode_character_class_escape"],
]);

/**
 * The ids a member of a TypeScript interface may stand at in the data.
 *
 * @param {string} owner
 * @param {string} member
 * @returns {string[]}
 */
function memberIds(owner, member) {
    const name = owner.replace(/Constructor$/, "").replace(/^Readonly(Array|Map|Set)$/, "$1")
        .replace(/^IteratorObject$/, "Iterator");

    return [`api/${name}/${member}`, `api/${name}/${member}_static`, `javascript/builtins/${name}/${member}`];
}

/**
 * The feature ids every module of the app uses, or every file named.
 *
 * @param {Record<string, *>} data
 * @param {string[]|null} [names] paths below the repository
 * @returns {Use[]}
 */
export function javascriptFeatures(data, names = null) {
    const ts = lintRequire("typescript");
    const config = ts.getParsedCommandLineOfConfigFile(path.join(root, "tsconfig.json"), {
        noEmit: true,
        target: ts.ScriptTarget.ESNext,
        lib: ["lib.esnext.d.ts", "lib.dom.d.ts", "lib.dom.iterable.d.ts"],
    }, {...ts.sys, onUnRecoverableConfigFileDiagnostic: () => undefined});
    const program = ts.createProgram(names?.map((name) => path.join(root, name)) ?? config.fileNames, config.options);
    const checker = program.getTypeChecker();
    /** @type {Use[]} */
    const found = [];

    for (const source of program.getSourceFiles()) {
        const file = path.relative(root, path.resolve(source.fileName)).replaceAll("\\", "/");
        if (source.isDeclarationFile || !(names === null ? file.startsWith("web/") : names.includes(file))) {
            continue;
        }
        /** @param {string} id @param {*} node */
        const add = (id, node) => {
            if (compatAt(data, id) !== null) {
                found.push({id, file, line: source.getLineAndCharacterOfPosition(node.getStart(source)).line + 1});
            }
        };
        /** @param {*} node the name @param {*} receiver the expression it is a member of, or null */
        const addName = (node, receiver) => {
            const symbol = checker.getSymbolAtLocation(node);
            /** @type {string[]} */
            const ids = [];
            for (const declaration of symbol?.declarations ?? []) {
                if (!/[\\/]lib\.[^\\/]*\.d\.ts$/.test(declaration.getSourceFile().fileName)) {
                    continue;
                }
                const owner = declaration.parent?.name?.text;
                ids.push(...(owner
                    ? memberIds(owner, symbol.name)
                    : [`api/${symbol.name}`, `api/Window/${symbol.name}`, `javascript/builtins/${symbol.name}`]));
            }
            if (ids.length > 0 && receiver !== null) {
                // A mixin such as ParentNode has no entry of its own, and the type it is mixed
                // into has one for each member.
                const type = checker.getTypeAtLocation(receiver);
                for (const part of type.isUnion() ? type.types : [type]) {
                    for (const owner of [part, ...(part.getBaseTypes?.() ?? [])]) {
                        if (owner.getSymbol()) {
                            ids.push(...memberIds(owner.getSymbol().name, symbol.name));
                        }
                    }
                }
            }
            const id = ids.find((candidate) => compatAt(data, candidate) !== null);
            if (id !== undefined) {
                add(id, node);
            }
        };
        /** @param {*} node */
        const visit = (node) => {
            if (replacesByLoneFragment(ts, checker, node)) {
                found.push({id: FRAGMENT, file, line: source.getLineAndCharacterOfPosition(node.getStart(source)).line + 1});
            }
            if (ts.isPropertyAccessExpression(node)) {
                addName(node.name, node.expression);
            } else if (ts.isIdentifier(node) && !(ts.isPropertyAccessExpression(node.parent) && node.parent.name === node)) {
                addName(node, null);
            } else if (ts.isRegularExpressionLiteral(node)) {
                for (const [part, id] of REGEXP_PARTS) {
                    if (part.test(node.text)) {
                        add(id, node);
                    }
                }
                if (node.text.slice(node.text.lastIndexOf("/")).includes("v")) {
                    add("javascript/builtins/RegExp/unicodeSets", node);
                }
            } else if (ts.isClassStaticBlockDeclaration(node)) {
                add("javascript/classes/static/initialization_blocks", node);
            } else if (ts.isImportDeclaration(node) && node.attributes) {
                add("javascript/statements/import/import_attributes", node);
            } else if (ts.isAwaitExpression(node) && outsideFunctions(ts, node)) {
                add("javascript/operators/await/top_level", node);
            } else if (ts.isVariableDeclarationList(node) && (node.flags & ts.NodeFlags.BlockScoped) === ts.NodeFlags.Using) {
                add("javascript/statements/using", node);
            }
            ts.forEachChild(node, visit);
        };
        visit(source);
    }

    return found;
}

/**
 * @param {*} ts
 * @param {*} node
 * @returns {boolean}
 */
function outsideFunctions(ts, node) {
    for (let parent = node.parent; parent; parent = parent.parent) {
        if (ts.isFunctionLike(parent)) {
            return false;
        }
    }

    return true;
}

/**
 * The feature ids one view's markup uses.
 *
 * @param {string} markup
 * @param {Record<string, *>} data
 * @returns {Array<{id: string, line: number}>}
 */
export function htmlFeatures(markup, data) {
    /** @type {Array<{id: string, line: number}>} */
    const found = [];
    const html = markup.replace(/<\?(?:php|=)[\s\S]*?(?:\?>|$)/g, (code) => code.replace(/[^\n]/g, " "));
    for (const match of html.matchAll(/<([a-z][a-z0-9]*)\b([^<>]*)/g)) {
        const line = html.slice(0, match.index).split("\n").length;
        const attributes = match[2].replace(/"[^"]*"|'[^']*'/g, "");
        const names = [...attributes.matchAll(/(?:^|\s)([a-z][a-z-]*)/g)].map((name) => name[1]);
        for (const id of [
            `html/elements/${match[1]}`,
            ...names.flatMap((name) => [`html/elements/${match[1]}/${name}`, `html/global_attributes/${name}`]),
        ]) {
            if (compatAt(data, id) !== null) {
                found.push({id, line});
            }
        }
    }

    return found;
}

/**
 * @param {string} folder
 * @param {string} extension
 * @returns {string[]}
 */
function filesUnder(folder, extension) {
    return fs.readdirSync(path.join(root, folder), {recursive: true, withFileTypes: true})
        .filter((entry) => entry.isFile() && entry.name.endsWith(extension))
        .map((entry) => path.relative(root, path.join(entry.parentPath, entry.name)).replaceAll("\\", "/"))
        .sort();
}

/**
 * Every use of a feature in the app's own sources.
 *
 * @param {Record<string, *>} data
 * @returns {Use[]}
 */
export function usesInRepository(data) {
    const uses = javascriptFeatures(data);
    /** @param {string} file */
    const read = (file) => fs.readFileSync(path.join(root, file), "utf8");
    const sheets = filesUnder("web/assets/css", ".css").filter((name) => !name.endsWith(".min.css"))
        .map((file) => ({file, css: read(file)}));
    const texts = sheets.map(({css}) => css);
    const tokens = tokenColors(texts);
    for (const {file, css} of sheets) {
        uses.push(...[...cssFeatures(css, data), ...mixFaults(css, tokens)].map((use) => ({...use, file})));
    }
    for (const file of filesUnder("src/Web/Views", ".php")) {
        uses.push(...[...htmlFeatures(read(file), data), ...summaryFaults(read(file), texts)].map((use) => ({...use, file})));
    }
    for (const file of filesUnder("web/assets/js/app", ".js")) {
        uses.push(...summaryFaults(read(file), texts).map((use) => ({...use, file})));
    }

    return uses;
}

/**
 * Each use a browser at the floor lacks and the contract does not allow, and each line of the
 * contract no use needs.
 *
 * @param {Use[]} uses
 * @param {Record<string, *>} data
 * @param {Contract} contract
 * @returns {string[]}
 */
export function problems(uses, data, contract) {
    /** @type {string[]} */
    const found = [];
    const needed = new Set();
    for (const use of uses) {
        const fault = contract.faults?.[use.id];
        const first = fault ? Object.fromEntries(BROWSERS.map((browser) => [browser, browser in fault.without ? fault.without[browser] : 0])) : firstVersions(data, use.id);
        const missing = missingAt(first, contract.floor);
        if (Object.keys(missing).length === 0) {
            continue;
        }
        const entry = contract.degrades[use.id];
        if (entry && (entry.files === undefined || entry.files.includes(use.file))) {
            needed.add(entry.files === undefined ? use.id : `${use.id} ${use.file}`);
            continue;
        }
        if (fault) {
            found.push(`${use.file}:${use.line} has ${use.id} in ${Object.keys(missing).join(", ")}. ${fault.instead}`);
            continue;
        }
        const versions = Object.entries(missing).map(([browser, version]) => `${browser} ${version ?? "never"}`).join(", ");
        found.push(`${use.file}:${use.line} uses ${use.id}, which needs ${versions}. Give it a fallback and list it in tools/browser-floor.json, or use what the floor has.`);
    }
    for (const [id, {files}] of Object.entries(contract.degrades)) {
        if (files === undefined && !needed.has(id)) {
            found.push(`tools/browser-floor.json lists ${id}, which nothing uses above the floor. Remove it.`);
        }
        for (const file of (files ?? []).filter((name) => !needed.has(`${id} ${name}`))) {
            found.push(`tools/browser-floor.json lists ${id} in ${file}, which does not use it above the floor. Remove the line.`);
        }
    }
    found.push(...missingResets(contract.resets ?? [], (file) => fs.readFileSync(path.join(root, file), "utf8")));

    return [...new Set(found)];
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const data = readCompatData();
    const contract = readContract();
    const uses = usesInRepository(data);
    if (process.argv.includes("--list")) {
        const newest = new Map(uses.filter((use) => !use.id.startsWith("fault/")).map((use) => [use.id, firstVersions(data, use.id)]));
        for (const browser of BROWSERS) {
            const ranked = [...newest].sort((a, b) => (b[1][browser] ?? Infinity) - (a[1][browser] ?? Infinity)).slice(0, 25);
            console.log(`\n${browser}, floor ${contract.floor[browser]}`);
            for (const [id, versions] of ranked) {
                console.log(`${String(versions[browser] ?? "never").padStart(7)}  ${id}`);
            }
        }
    }
    const found = problems(uses, data, contract);
    for (const line of found) {
        console.error(line);
    }
    console.log(found.length === 0 ? `Browser floor check passed. ${uses.length} uses read.` : `Browser floor check found ${found.length} problems.`);
    process.exit(found.length === 0 ? 0 : 1);
}
