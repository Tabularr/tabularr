import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A control with `control--fit`, or a combobox with `combobox--fit`, keeps the width of its value
 * wherever it stands, such as the Media Server list of Set Episode Order over several series, which
 * holds only a server's name. For one series that list is a cell of the strip over the list and
 * takes the cell's width. A `.field` is a flex column, whose default `align-items` stretches each
 * child to the column's width, and a dialog's body gives every select and text field the whole
 * width, so the control's own rule has to undo both.
 *
 * Mirrors: web/assets/css/app/forms.css, web/assets/css/app/combobox.css,
 * src/Web/Views/partials/set-episode-order/server.php
 */
const cssDir = path.resolve("web/assets/css/app");

/** @param {string} name @param {string} selector @returns {Record<string, string>} */
function declared(name, selector) {
    const values = {};
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a control that fits its value", () => {
    it("takes the width of its value over a dialog's full-width fields", () => {
        expect(declared("forms.css", ".control.control--fit")).toEqual({"field-sizing": "content", width: "auto"});
        expect(declared("modals.css", ".modal-body input[type=\"text\"]")).toEqual({width: "100%"});
    });

    it("is not stretched across a field's column", () => {
        expect(declared("forms.css", ".field > .control.control--fit")).toEqual({"align-self": "flex-start", "max-width": "100%"});
    });

    it("is the fitted combobox of a field, such as the Media Server list of Set Episode Order", () => {
        expect(declared("combobox.css", ".combobox--fit")).toEqual({width: "auto", "max-width": "100%"});
        expect(declared("combobox.css", ".field > .combobox--fit")).toEqual({"align-self": "flex-start"});
        const view = readFileSync(path.resolve("src/Web/Views/partials/set-episode-order/server.php"), "utf8");
        expect(view).toMatch(/'className' => \$serverInStrip \? 'combobox--sm' : 'combobox--fit'/);
        expect(view).toMatch(/<div class="field" data-set-order-on="choose">\s*<label for="set-episode-order-connection-input">Media Server<\/label>/);
    });
});
