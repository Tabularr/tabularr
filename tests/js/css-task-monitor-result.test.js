import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The line under a file in the task monitor that says what happened to it, such as "No English
 * VTT subtitle", is the line most people read, so it is the clearest line of the row: the size of
 * the file name above it and one weight step heavier. Every result tone looks the same apart from
 * its color, so an unchanged file's result stands out as much as a failure's. It is neither bold,
 * because a list of hundreds of failures in bold is too heavy, nor underlined, because an
 * underline reads as a link. The reasoning lines and the paths under it keep the caption size.
 *
 * Mirrors: web/assets/css/app/task-monitor.css
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/task-monitor.css"), "utf8"));

/** Every declaration of `prop` in a rule whose selectors include one that `match` accepts. */
function declarations(match, prop) {
    const found = [];
    sheet.walkRules((rule) => {
        if (rule.selectors.some(match)) {
            rule.walkDecls(prop, (decl) => {
                found.push(`${rule.selector} { ${prop}: ${decl.value} }`);
            });
        }
    });
    return found;
}

/** The value a selector declares for a property, or null. */
function declared(selector, prop) {
    const found = declarations((s) => s === selector, prop);
    return found.length === 0 ? null : found[found.length - 1].split(": ").pop().replace(" }", "");
}

const isTone = (selector) => /\.tmr-result--[\w-]+$/.test(selector);

describe("the result line of a task monitor row", () => {
    it("is the file name's size", () => {
        expect(declared(".tmr-name", "font-size")).toBe("var(--text-label)");
        expect(declared(".tmr-result", "font-size")).toBe("var(--text-label)");
    });

    it("is one weight step heavier than the text around it, and never bold", () => {
        expect(declared(".tmr-result", "font-weight")).toBe("500");
    });

    it("looks the same in every tone apart from its color", () => {
        expect(declarations(isTone, "font-size")).toEqual([]);
        expect(declarations(isTone, "font-weight")).toEqual([]);
        expect(declarations((s) => s.startsWith(".tmr-result"), "text-decoration")).toEqual([]);
    });

    it("leaves the mark under it at the caption size", () => {
        expect(declared(".tmr-mark", "font-size")).toBe("var(--text-caption)");
    });
});
