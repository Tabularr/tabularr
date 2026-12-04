import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A callout's width is the component's, in base.css: a filled one fills its row, and a guide
 * and one in a value cell fit their text. docs/STYLE_GUIDELINES.md "Callout" states the rule.
 */
const cssDir = path.resolve("web/assets/css/app");
const sheets = readdirSync(cssDir).filter((name) => name.endsWith(".css"));

/** A callout on a help page stops where the page's prose does. */
const EXEMPT = new Set(["base.css", "help-page.css"]);

/** The classes a view or a script puts on a filled callout through `extra`. */
const HOOKS = new Set(["src/Web", "web/assets/js/app"].flatMap((root) => readdirSync(root, {recursive: true})
    .filter((name) => /\.(php|js)$/.test(String(name)))
    .flatMap((name) => readFileSync(path.join(root, String(name)), "utf8").split("\n")
        .filter((line) => /Callout::|LibraryAccessLink::callout|calloutHtml\(/.test(line) && !/CalloutTone::Guide|tone: "guide"/.test(line))
        .flatMap((line) => [...line.matchAll(/extra: ['"]([\w-]+)['"]/g)].map((match) => match[1])))));

/** Whether the selector's subject, its last compound, is a callout. */
const subject = (selector) => selector.replace(/\([^()]*\)/g, (group) => group.replace(/\s/g, "")).split(/[\s>+~]+/).pop() || "";
const styles = (selector) => /\.callout(?![\w-]*body)/.test(subject(selector)) || [...HOOKS].some((hook) => new RegExp(`\\.${hook}(?![\\w-])`).test(subject(selector)));

function widthRules(name) {
    const found = [];
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkDecls(/^((min-|max-)?(width|inline-size)|flex-basis|(align|justify|place)-self)$/, (decl) => {
        const selectors = decl.parent?.type === "rule" ? decl.parent.selectors : [];
        selectors.filter(styles).forEach((selector) => found.push(`${name}: ${selector} { ${decl.prop} }`));
    });
    return found;
}

function declared(name, selector) {
    const values = {};
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("callout widths", () => {
    it("reads a callout as the subject of a selector, and nothing else", () => {
        expect(styles(".settings-section > .callout")).toBe(true);
        expect(styles(".settings-row-value--stack > :is(.field-help, .callout)")).toBe(true);
        expect(styles(".callout--guide")).toBe(true);
        expect(styles(".sm-access-notice")).toBe(true);
        expect(styles(".sm-select-hint")).toBe(false);
        expect(styles(".callout > i")).toBe(false);
        expect(styles(".callout-body")).toBe(false);
    });

    it("are set by the component alone", () => {
        expect(sheets.filter((name) => !EXEMPT.has(name)).flatMap(widthRules)).toEqual([]);
    });

    it("fill the row, fit a guide's text, and read a value cell's", () => {
        expect(declared("base.css", ".callout")).toMatchObject({"place-self": "stretch", width: "var(--callout-width, auto)", "max-width": "100%"});
        expect(declared("base.css", ".callout--guide")).toMatchObject({"place-self": "auto", width: "fit-content", "max-width": "min(100%, 125ch)"});
        expect(declared("base.css", ":is(.modal-footer, .modal-statusbar) > .callout:not(.callout--guide)").flex).toBe("1 1 auto");
        expect(declared("settings-shell.css", ".settings-row-value")["--callout-width"]).toBe("fit-content");
        expect(declared("modals.css", ".modal-form-control")["--callout-width"]).toBe("fit-content");
        expect(declared("option-row.css", ".option-row-value")["--callout-width"]).toBe("fit-content");
    });

    it("leave an option line a list item that its fold can hide", () => {
        expect(declared("option-lines.css", ".option-lines__line").display).toBe("list-item");
        expect(declared("option-lines.css", ".option-lines__line[hidden]").display).toBe("none");
    });

    it("leave an option's name at a medium weight with no tint", () => {
        const name = declared("base.css", ".option-name");
        expect(name["font-weight"]).toBe("500");
        expect(Object.keys(name).filter((prop) => /^(background|border|padding)/.test(prop))).toEqual([]);
    });
});
