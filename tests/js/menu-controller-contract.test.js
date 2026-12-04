/**
 * Source contract: menus and popovers close through app/menu-controller and nowhere else.
 *
 * Each menu once listened for outside clicks on the document, and a toggle that stopped its
 * click from bubbling hid that click from every other open menu, so the power menu stayed open
 * under the memory panel. A module now opens its menu with `openMenu()`, and only the controller
 * asks `isOutsideClick()`. A module that asks it for another reason is listed with that reason.
 *
 * The behavior is covered by menu-controller.test.js.
 */

import {describe, expect, it} from "vitest";
import {readFileSync, readdirSync} from "node:fs";
import {join} from "node:path";

const JS_ROOT = "web/assets/js/app";

/** The modules that may ask `isOutsideClick()`, each with its reason. */
const ALLOWED = {
    "menu-controller.js": "the controller itself",
    "outside-click.js": "the authority that answers the question",
    "top-search.js": "commits a staged search when a click leaves the box, which is not a menu closing",
};

/** @returns {string[]} the module file names */
function modules() {
    return readdirSync(JS_ROOT).filter((name) => name.endsWith(".js"));
}

describe("menu controller contract", () => {
    it("lets only the controller and the listed modules ask isOutsideClick()", () => {
        const offenders = modules().filter((name) => !(name in ALLOWED)
            && /\bisOutsideClick\b/.test(readFileSync(join(JS_ROOT, name), "utf8")));

        expect(offenders, "open the menu with openMenu() from app/menu-controller instead").toEqual([]);
    });

    it("is registered in the import map and loaded by main.js", () => {
        expect(readFileSync("src/Web/Views/layout.php", "utf8")).toContain("'menu-controller'");
        expect(readFileSync(join(JS_ROOT, "main.js"), "utf8")).toContain('import "app/menu-controller";');
    });
});
