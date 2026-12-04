import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The chosen item of a segmented control fills its frame from border to border at any height and
 * any pixel density. The frame's border is a whole number of screen pixels at 125% or 150%, while
 * an item placed one CSS pixel inside it lands between two screen pixels, so a frame that draws its
 * own border shows a hair of its background between the chosen item and the border. The frame
 * draws its border on a layer above its items instead, and each item stretches to the frame's
 * height rather than taking a fixed one, so a taller frame leaves no strip under its items either.
 */
const cssDir = path.resolve("web/assets/css/app");
const sheet = readFileSync(path.join(cssDir, "segmented-control.css"), "utf8");

/** Every declaration of the rules whose selector list holds this selector. */
function declared(css, selector) {
    const values = {};
    postcss.parse(css).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the segmented control's frame and items", () => {
    it("draws the frame's border on a layer above the items, not on the frame itself", () => {
        const frame = declared(sheet, ".segmented-control");
        expect(frame.border ?? "0").toMatch(/^(0|none)$/);
        const layer = declared(sheet, ".segmented-control::after");
        expect(layer.border).toBe("1px solid var(--ctl-border)");
        expect(layer.inset).toBe("0");
        expect(layer["pointer-events"]).toBe("none");
    });

    it("gives no item a fixed height in any stylesheet, so an item stretches to its frame", () => {
        const fixed = [];
        for (const name of readdirSync(cssDir).filter((file) => file.endsWith(".css"))) {
            postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkDecls(/^(height|block-size)$/, (decl) => {
                const selectors = decl.parent?.type === "rule" ? decl.parent.selectors : [];
                selectors.filter((selector) => /\.segmented-control__item(?![\w-])/.test(selector.split(/[\s>+~]+/).pop() || ""))
                    .forEach((selector) => fixed.push(`${name}: ${selector} { ${decl.prop}: ${decl.value} }`));
            });
        }
        expect(fixed).toEqual([]);
    });

    it("keeps an item at least as tall as a button, so the control lines up with one beside it", () => {
        expect(declared(sheet, ".segmented-control__item")["min-height"]).toBe("var(--ctl-height)");
        expect(declared(sheet, ".segmented-control--sm .segmented-control__item")["min-height"]).toBe("var(--ctl-height-sm)");
    });
});
