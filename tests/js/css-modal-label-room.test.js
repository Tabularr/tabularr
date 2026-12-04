import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A dialog label keeps room under a control that spans its column: the control of a full row,
 * or of any row once a narrow window stacks them. The room is the form's row gap, the top margin
 * of the row under it, and the label's offset, and it reaches LABEL_ROOM for every offset any
 * stylesheet gives a label. docs/STYLE_GUIDELINES.md "Where a field's text goes" states the rule.
 */
const cssDir = path.resolve("web/assets/css/app");
const LABEL_ROOM = 14;

const parse = (name) => postcss.parse(readFileSync(path.join(cssDir, name), "utf8"));

/** Every custom property tokens.css declares, as its raw value. */
const tokens = {};
parse("tokens.css").walkDecls(/^--/, (decl) => {
    tokens[decl.prop] ??= decl.value;
});

/** A length in px, with `var()` and `calc()` resolved and `1em` the label's font size. */
function px(value, em) {
    let text = value;
    for (let depth = 0; depth < 10 && text.includes("var("); depth++) {
        text = text.replace(/var\((--[\w-]+)(?:,\s*([^()]*(?:\([^()]*\)[^()]*)*))?\)/g, (_, name, fallback) => tokens[name] ?? fallback ?? "NaN");
    }
    const arithmetic = text.replace(/calc/g, "")
        .replace(/(-?[\d.]+)rem/g, (_, n) => String(n * 16))
        .replace(/(-?[\d.]+)em/g, (_, n) => String(n * em))
        .replace(/(-?[\d.]+)px/g, "$1");
    if (!/^[\d.\s+\-*/()]+$/.test(arithmetic)) {
        throw new Error(`cannot resolve ${value} (${arithmetic})`);
    }
    return Number(Function(`"use strict"; return (${arithmetic});`)());
}

/** The value a selector declares for a property in a sheet, optionally inside an at-rule. */
function declared(sheet, selector, prop, atRule = null) {
    let found = null;
    sheet.walkRules((rule) => {
        const inside = rule.parent?.type === "atrule" ? rule.parent.params : null;
        if (inside === atRule && rule.selectors.includes(selector)) {
            rule.walkDecls(prop, (decl) => {
                found = decl.value;
            });
        }
    });
    return found;
}

const modals = parse("modals.css");
const labelEm = px("var(--ctl-label-size)", 16);
const rowGap = px(declared(modals, ".modal-form-grid", "gap"), labelEm);

/** Every offset a label can take: the default, and each one any stylesheet sets. */
function offsets() {
    const found = {default: px(`var(--ctl-height)`, labelEm) / 2 - labelEm / 2};
    for (const name of readdirSync(cssDir).filter((file) => file.endsWith(".css"))) {
        parse(name).walkDecls("--modal-form-label-offset", (decl) => {
            found[`${name}: ${decl.parent.selector}`] = px(decl.value, labelEm);
        });
    }
    return found;
}

describe("dialog label room", () => {
    it("resolves the lengths it adds up", () => {
        expect(rowGap).toBe(6);
        expect(labelEm).toBeCloseTo(12.8);
        expect(px("calc((var(--ctl-height) - 1em) / 2)", labelEm)).toBeCloseTo(10.6);
    });

    it("keeps every label clear of a full row's control above it", () => {
        const margin = px(declared(modals, ".modal-form-row--full + .modal-form-row", "margin-top") ?? "0", labelEm);
        const fullLabel = px(declared(modals, ".modal-form-row--full .modal-form-label", "padding-top") ?? "0", labelEm);
        const short = Object.entries({...offsets(), "a full row's label": fullLabel})
            .filter(([, offset]) => rowGap + margin + offset < LABEL_ROOM)
            .map(([shape, offset]) => `${shape}: ${rowGap + margin + offset}px`);
        expect(short).toEqual([]);
    });

    it("leaves the room to modals.css, which no other sheet narrows", () => {
        const owned = /\.modal-form-(grid|row|label|key)[\w-]*[^\s>+~]*$/;
        const narrowed = [];
        for (const name of readdirSync(cssDir).filter((file) => file.endsWith(".css") && file !== "modals.css")) {
            parse(name).walkDecls(/^(gap|row-gap|margin|margin-top|margin-block|padding|padding-top|padding-block)$/, (decl) => {
                const selectors = decl.parent?.type === "rule" ? decl.parent.selectors : [];
                selectors.filter((selector) => owned.test(selector)).forEach((selector) => narrowed.push(`${name}: ${selector} { ${decl.prop} }`));
            });
        }
        expect(narrowed).toEqual([]);
    });

    it("keeps a stacked row's label clear of the control above it", () => {
        const narrow = "(width < 720px)";
        const margin = px(declared(modals, ".modal-form-row + .modal-form-row", "margin-top", narrow) ?? "0", labelEm);
        const label = px(declared(modals, ".modal-form-label", "padding-top", narrow) ?? "0", labelEm);
        expect(rowGap + margin + label).toBeGreaterThanOrEqual(LABEL_ROOM);
    });
});
