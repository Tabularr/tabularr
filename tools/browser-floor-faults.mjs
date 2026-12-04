/**
 * Finds what a browser at the floor has and draws wrong, which no version table tells.
 *
 * Each fault was measured in the browsers of the floor. tools/browser-floor.json names the first
 * version without it, or null where no later version was measured. tools/browser-floor.mjs reports
 * a fault as it reports a missing feature.
 */

import postcss from "postcss";
import valueParser from "postcss-value-parser";

export const FRAGMENT = "fault/replace-children-fragment";
export const NO_HUE_IN_OKLCH = "fault/color-mix-no-hue-in-oklch";
export const NONE_ELSEWHERE = "fault/color-mix-none-hue";
export const DETAILS_MARKER = "fault/details-marker";

/** @typedef {Map<string, Set<string>>} Tokens */

/**
 * The colors each custom property of the stylesheets stands for, through its aliases.
 *
 * @param {string[]} sheets
 * @returns {Tokens}
 */
export function tokenColors(sheets) {
    /** @type {Tokens} */
    const values = new Map();
    for (const css of sheets) {
        postcss.parse(css).walkDecls(/^--/, ({prop, value}) => {
            values.set(prop, (values.get(prop) ?? new Set()).add(value.trim().toLowerCase()));
        });
    }
    /** @param {string} value @param {Set<string>} seen @returns {string[]} */
    const resolve = (value, seen) => {
        const name = /^var\(\s*(--[\w-]+)\s*\)$/.exec(value)?.[1];
        if (name === undefined || seen.has(name)) {
            return name === undefined ? [value] : [];
        }

        return [...values.get(name) ?? []].flatMap((next) => resolve(next, new Set(seen).add(name)));
    };

    return new Map([...values].map(([name, stored]) => [
        name,
        new Set([...stored].flatMap((value) => resolve(value, new Set([name])))),
    ]));
}

/** Whether a color is `transparent`, a gray, or a color with no chroma, whose hue an older browser invents. @param {string} color */
function hasNoHue(color) {
    return /^(?:transparent|white|black|gr[ae]y|silver|(?:dark|light|dim)gr[ae]y|gainsboro|whitesmoke)$/.test(color)
        || /^#(?:([0-9a-f])\1\1[0-9a-f]?|([0-9a-f]{2})\2\2(?:[0-9a-f]{2})?)$/.test(color)
        || /^oklch\(\s*\S+\s+0(?:\.0+)?%?\s+(?!none)\S+?\s*[)/]/.test(color);
}

/** Whether a color's hue is written `none`. @param {string} color */
function hasNoneHue(color) {
    return /^oklch\([^,()]*\bnone\s*(?:\/[^()]*)?\)$/.test(color);
}

/**
 * The color mixes of one stylesheet an older browser draws in another hue.
 *
 * A mix in oklch with a color of no hue turns towards the hue that color is given. A mix in
 * another space reads a hue of `none` as a value of its own.
 *
 * @param {string} css
 * @param {Tokens} tokens
 * @returns {Array<{id: string, line: number}>}
 */
export function mixFaults(css, tokens) {
    /** @type {Array<{id: string, line: number}>} */
    const found = [];
    postcss.parse(css).walkDecls((declaration) => {
        valueParser(declaration.value.toLowerCase()).walk((node) => {
            if (node.type !== "function" || node.value !== "color-mix") {
                return;
            }
            /** @type {import("postcss-value-parser").Node[][]} */
            const parts = [[]];
            for (const child of node.nodes) {
                if (child.type === "div" && child.value === ",") {
                    parts.push([]);
                } else {
                    parts.at(-1)?.push(child);
                }
            }
            const space = valueParser.stringify(parts[0]).trim().split(/\s+/)[1];
            const written = parts.slice(1).map((part) => valueParser.stringify(part).replace(/\s+[\d.]+%\s*$/, "").replace(/^\s*[\d.]+%\s+/, "").trim());
            const colors = written.flatMap((color) => {
                const name = /^var\(\s*(--[\w-]+)/.exec(color)?.[1];

                return name === undefined ? [color] : [...tokens.get(name) ?? []];
            });
            const line = declaration.source?.start?.line ?? 0;
            if (space === "oklch" && colors.some(hasNoHue)) {
                found.push({id: NO_HUE_IN_OKLCH, line});
            }
            // In oklab, `transparent` takes the hue with it.
            if (space !== "oklch" && colors.some(hasNoneHue) && !(space === "oklab" && written.includes("transparent"))) {
                found.push({id: NONE_ELSEWHERE, line});
            }
        });
    });

    return found;
}

/**
 * The summaries of one view or module whose list mark Safari 17 draws, because a rule takes it
 * away through `display` or `list-style` alone.
 *
 * @param {string} markup
 * @param {string[]} sheets
 * @returns {Array<{id: string, line: number}>}
 */
export function summaryFaults(markup, sheets) {
    /** @type {Set<string>} */
    const unmarked = new Set();
    /** @type {Set<string>} */
    const covered = new Set();
    for (const css of sheets) {
        postcss.parse(css).walkRules((rule) => {
            for (const selector of rule.selectors) {
                const subject = selector.trim().split(/[\s>+~]+/).at(-1) ?? "";
                const classes = [...subject.replace(/:[:\w-]+(?:\([^)]*\))?/g, "").matchAll(/\.([\w-]+)/g)].map((match) => match[1]);
                if (subject.includes("::-webkit-details-marker")) {
                    classes.forEach((name) => covered.add(name));
                } else if (!/:{1,2}[a-z]/.test(subject)) {
                    rule.each((node) => {
                        if (node.type === "decl" && ((node.prop === "display" && /flex|grid|block/.test(node.value)) || (/^list-style/.test(node.prop) && node.value === "none"))) {
                            classes.forEach((name) => unmarked.add(name));
                        }
                    });
                }
            }
        });
    }

    return [...markup.matchAll(/<summary\b[^>]*?class=\\?["']([^"'<\\]*)/g)].flatMap((match) => {
        const classes = match[1].split(/\s+/).filter((name) => name !== "");

        return classes.some((name) => unmarked.has(name)) && !classes.some((name) => covered.has(name))
            ? [{id: DETAILS_MARKER, line: markup.slice(0, match.index).split("\n").length}]
            : [];
    });
}

/**
 * Whether a call replaces an element's children by one fragment and nothing else.
 *
 * A clone has the type Node, so what it copies is read in its place.
 *
 * @param {*} ts
 * @param {*} checker
 * @param {*} node
 * @returns {boolean}
 */
export function replacesByLoneFragment(ts, checker, node) {
    if (!ts.isCallExpression(node) || !ts.isPropertyAccessExpression(node.expression)
        || node.expression.name.text !== "replaceChildren" || node.arguments.length !== 1
        || ts.isSpreadElement(node.arguments[0])) {
        return false;
    }
    const [given] = node.arguments;
    const cloned = ts.isCallExpression(given) && ts.isPropertyAccessExpression(given.expression) && given.expression.name.text === "cloneNode";
    const type = checker.getTypeAtLocation(cloned ? given.expression.expression : given);

    return (type.isUnion() ? type.types : [type])
        .some((/** @type {*} */ part) => part.getSymbol()?.name === "DocumentFragment");
}

/**
 * Each style a browser of the floor gives an element that today's browsers do not, and that no
 * longer stands where the contract says the app takes it back.
 *
 * @param {Array<{file: string, selector: string, declaration: string, reason: string}>} resets
 * @param {(file: string) => string} read
 * @returns {string[]}
 */
export function missingResets(resets, read) {
    return resets.filter(({file, selector, declaration}) => {
        let stands = false;
        postcss.parse(read(file)).walkRules((rule) => {
            stands ||= rule.selectors.includes(selector) && rule.nodes.some((node) => node.type === "decl" && `${node.prop}: ${node.value}` === declaration);
        });

        return !stands;
    }).map(({file, selector, declaration, reason}) => `${file} lacks \`${selector} { ${declaration}; }\`. ${reason}`);
}
