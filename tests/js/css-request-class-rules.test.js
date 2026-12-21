import {readdirSync, readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * HTMX puts its request classes on the element that sends a request and takes them off when the
 * answer is in, and that element is often a whole list, such as Staged Files with its 500 rows.
 * Chrome restyles only the descendants a rule can match when such a class comes or goes, and it
 * finds them by the class, id, attribute, or tag of the rule's last part. A rule whose last part is
 * a bare `*` names none of them, so Chrome restyles every element below, which on Staged Files is
 * 25,000 elements, twice in every read. Every rule that reads a request class names what it styles.
 */
const ROOT = "web/assets/css";
const REQUEST_CLASSES = ["htmx-request", "htmx-settling", "htmx-swapping", "htmx-added"];

/** @param {string} folder @returns {string[]} */
function sheets(folder) {
    return readdirSync(folder, {withFileTypes: true}).flatMap((entry) => {
        const file = path.join(folder, entry.name);
        if (entry.isDirectory()) {
            return sheets(file);
        }
        return entry.name.endsWith(".css") ? [file] : [];
    });
}

/**
 * The parts of a selector between its combinators, outside every bracket and parenthesis.
 *
 * @param {string} selector
 * @returns {string[]}
 */
function compounds(selector) {
    const parts = [];
    let depth = 0;
    let part = "";
    for (const char of selector.trim()) {
        if (char === "(" || char === "[") {
            depth++;
        } else if (char === ")" || char === "]") {
            depth--;
        }
        if (depth === 0 && /[\s>+~]/.test(char)) {
            if (part !== "") {
                parts.push(part);
            }
            part = "";
            continue;
        }
        part += char;
    }
    if (part !== "") {
        parts.push(part);
    }
    return parts;
}

/**
 * Whether a selector's last part names nothing Chrome can look for: no class, id, attribute, or tag,
 * neither itself nor in every choice of an `:is()` or `:where()` it holds.
 *
 * @param {string} compound
 */
function namesNothing(compound) {
    const outside = compound.replace(/\([^()]*\)/g, "").replace(/::?[a-z-]+/g, "");
    if (outside !== "*" && outside !== "") {
        return false;
    }
    const choices = [...compound.matchAll(/:(?:is|where)\(([^()]*)\)/g)];
    return choices.length === 0 || choices.some((match) => match[1].split(",").some((choice) => namesNothing(choice.trim())));
}

/**
 * Whether a request class on an ancestor makes Chrome restyle every element below it: the class
 * stands before the selector's last part and that part names nothing, or the class stands inside an
 * `:is()` or `:where()` of the last part with a part after it, which Chrome cannot narrow either.
 *
 * @param {string} selector
 */
function restylesEverything(selector) {
    const parts = compounds(selector);
    const last = parts[parts.length - 1] ?? "";
    const reads = parts.slice(0, -1).some((part) => REQUEST_CLASSES.some((name) => part.includes(`.${name}`)));
    if (reads && namesNothing(last)) {
        return true;
    }
    return [...last.matchAll(/:(?:is|where|not)\(([^()]*)\)/g)].some((match) => match[1].split(",").some((choice) => {
        const inner = compounds(choice);
        return inner.length > 1 && inner.slice(0, -1).some((part) => REQUEST_CLASSES.some((name) => part.includes(`.${name}`)));
    }));
}

describe("rules that read an HTMX request class", () => {
    it("name what they style, so a request on a long list restyles only those elements", () => {
        const found = [];
        for (const file of sheets(ROOT)) {
            postcss.parse(readFileSync(file, "utf8")).walkRules((rule) => {
                for (const selector of rule.selectors) {
                    if (restylesEverything(selector)) {
                        found.push(`${file.replaceAll("\\", "/")}: ${selector}`);
                    }
                }
            });
        }
        expect(found).toEqual([]);
    });

    it("finds a rule whose last part is a bare star", () => {
        expect(namesNothing(compounds(".pm-row.htmx-request .state > *").at(-1))).toBe(true);
        expect(namesNothing(compounds(".pm-row.htmx-request .state > :where(.badge, .btn)").at(-1))).toBe(false);
        expect(namesNothing(compounds(".htmx-request > .pm-busy").at(-1))).toBe(false);
    });

    it("finds a request class inside the last part's :where()", () => {
        expect(restylesEverything(".list:where(.htmx-request *)")).toBe(true);
        expect(restylesEverything(".htmx-request .list")).toBe(false);
        expect(restylesEverything(".row:is(.htmx-request, .is-working) .label")).toBe(false);
    });
});
