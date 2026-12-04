import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A dialog's text is one column: every block starts at the same left edge, takes the same
 * width, and aligns left. A rule inside a dialog that centers text, narrows it to a measure,
 * or centers a block with auto margins starts a second column. docs/STYLE_GUIDELINES.md
 * "Modals" states the rule, and the visual suite measures the open dialogs.
 */
const cssDir = path.resolve("web/assets/css/app");
const sheets = readdirSync(cssDir).filter((name) => name.endsWith(".css"));

/**
 * A selector reaches into a dialog's text when it names the shell, a confirm, or a ctx dialog.
 * A feature's own table cells and controls inside a dialog, such as a right-aligned number
 * column, are not blocks of its text, and the visual suite measures the rest.
 */
const IN_DIALOG = /\.(modal-(content|body|footer|header|form)|confirm-dialog|ctx-dialog|et-modal)[\w-]*/;

/**
 * Rules that may narrow or center inside a dialog, each with what it holds, which is not a
 * block of the text column.
 */
const ALLOWED = new Map([
    ["edit-tracks-bulk.css: .et-modal .et-actions", "the bulk tools' button row, centered under its two-pane table"],
]);

/** Whether a declaration starts a second column of text. */
function narrows(decl) {
    if (decl.prop === "text-align") {
        return !/^(left|start|inherit|initial)$/.test(decl.value.trim());
    }
    if (/^(max-|min-)?(width|inline-size)$/.test(decl.prop)) {
        return /\d(ch|em)\b/.test(decl.value);
    }
    if (decl.prop === "margin-inline" || decl.prop === "margin") {
        const parts = decl.value.trim().split(/\s+/);
        const inline = decl.prop === "margin-inline" ? parts : [parts[1] ?? parts[0], parts[3] ?? parts[1] ?? parts[0]];
        return inline.includes("auto");
    }
    return false;
}

/** @returns {string[]} each rule inside a dialog that narrows or centers, as "sheet: selector". */
function narrowingRules(name) {
    const found = new Set();
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkDecls((decl) => {
        if (decl.parent?.type !== "rule" || !narrows(decl)) {
            return;
        }
        decl.parent.selectors.filter((selector) => IN_DIALOG.test(selector))
            .forEach((selector) => found.add(`${name}: ${selector.replace(/\s+/g, " ")}`));
    });
    return [...found];
}

describe("dialog text column", () => {
    it("reads what narrows or centers a block", () => {
        const decl = (prop, value) => ({prop, value});
        expect(narrows(decl("text-align", "center"))).toBe(true);
        expect(narrows(decl("text-align", "left"))).toBe(false);
        expect(narrows(decl("max-width", "36ch"))).toBe(true);
        expect(narrows(decl("max-width", "100%"))).toBe(false);
        expect(narrows(decl("margin-inline", "auto"))).toBe(true);
        expect(narrows(decl("margin", "0 auto var(--space-6)"))).toBe(true);
        expect(narrows(decl("margin", "0 0 var(--space-6)"))).toBe(false);
        expect(IN_DIALOG.test(".confirm-dialog--alert .confirm-dialog__body")).toBe(true);
        expect(IN_DIALOG.test(".settings-row")).toBe(false);
    });

    it("is never narrowed or centered inside a dialog", () => {
        const found = sheets.flatMap(narrowingRules).filter((rule) => !ALLOWED.has(rule));
        expect(found).toEqual([]);
    });

    it("keeps each allowance in use", () => {
        const found = new Set(sheets.flatMap(narrowingRules));
        expect([...ALLOWED.keys()].filter((rule) => !found.has(rule))).toEqual([]);
    });
});
