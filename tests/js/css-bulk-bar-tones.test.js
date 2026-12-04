import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The bulk bar's toned buttons, Reject and Delete in red and Reject to the trash in orange,
 * draw their tone over the bar's outline rule, which sets every other button's ink.
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/bulk-bar.css"), "utf8"));

/** Classes, attributes, and pseudo-classes, counting the argument of `:not()` as CSS does. */
function specificity(selector) {
    const flat = selector.replace(/:not\(([^()]*)\)/g, " $1");
    return (flat.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+/g) || []).length;
}

/** Each rule that sets `color`, in source order, by selector. */
const colorRules = [];
sheet.walkRules((rule) => {
    if (rule.nodes.some((node) => node.type === "decl" && node.prop === "color")) {
        rule.selectors.forEach((selector) => colorRules.push(selector));
    }
});

describe("the bulk bar's toned buttons", () => {
    const outline = ".bulk-bar .btn:not(.btn--primary)";

    it.each(["bulk-bar-danger", "bulk-bar-warning"])("draw .%s over the outline rule", (tone) => {
        const toned = colorRules.find((selector) => selector.includes("." + tone));
        expect(toned).toBeDefined();
        const outranks = specificity(toned) > specificity(outline)
            || (specificity(toned) === specificity(outline) && colorRules.indexOf(toned) > colorRules.indexOf(outline));
        expect(outranks).toBe(true);
    });
});
