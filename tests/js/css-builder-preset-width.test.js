import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Preset list of the Tracks Preset Builder is as wide as the Preset list of the Column,
 * Filter, and Style Preset Builders, because it takes its width from the same rule, the
 * `.combobox.shared-builder-preset-select` rule of shared-builder.css, which the three builders
 * reach by naming the class in their `data-combo`. A long preset name is cut there as it is in
 * the other builders, and the Name field beside it shows the whole name.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * The `data-combo` configuration of the Tracks Preset Builder's Preset list, as the template
 * writes it.
 *
 * @returns {string}
 */
function trackPresetCombo() {
    const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/track-preset-builder/builder.php"), "utf8");
    const combo = /\$presetCombo = ViewEscape::jsonAttribute\(\[([\s\S]*?)\]\);/.exec(view);
    expect(combo, "the template builds the Preset list's configuration").not.toBeNull();
    return combo?.[1] ?? "";
}

/**
 * The declarations every root rule of a sheet gives the selectors that match `pattern`.
 *
 * @param {string} name
 * @param {RegExp} pattern
 * @returns {Record<string, string>}
 */
function declaredFor(name, pattern) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.some((selector) => pattern.test(selector))) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the Tracks Preset Builder's Preset list", () => {
    it("names the class the other builders name, so the shared rule sets its width", () => {
        const combo = trackPresetCombo();

        expect(combo).toMatch(/'className' => 'shared-builder-preset-select'/);
        expect(combo, "a list that fits its value grows to the whole name").not.toMatch(/combobox--fit/);
    });

    it("is not widened by a rule of its own", () => {
        const own = declaredFor("track-preset-builder.css", /tpb-preset-select|#track-preset-selector/);

        expect(own.width).toBeUndefined();
        expect(own["max-width"]).toBeUndefined();
        expect(own.flex).toBeUndefined();
    });

    it("takes the width the shared rule gives the other builders' lists", () => {
        expect(declaredFor("shared-builder.css", /^\.combobox\.shared-builder-preset-select$/).width).toBe("340px");
    });
});
