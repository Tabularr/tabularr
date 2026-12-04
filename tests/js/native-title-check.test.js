/**
 * The check tests/js/setup.js runs after every test, which fails a test whose document ends
 * with a native title that carries no value mark.
 *
 * It reads where a title sits and never what it says, so a title a module built at run time
 * from a fixture's server message is caught the same as one written in markup.
 */

import {VALUE_TITLE_MARK as APP_MARK} from "app/value-title";
import {VALUE_TITLE_MARK, clearUnmarkedTitles, unmarkedTitles} from "./support/native-titles.js";

describe("the native title check every test ends with", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("reads the mark app/value-title writes", () => {
        expect(VALUE_TITLE_MARK).toBe(APP_MARK);
    });

    it("names each element with a title and no value mark, by its opening tag", () => {
        document.body.innerHTML = '<button type="button" title="Opens the menu">x</button>'
            + '<span title="A long name.mkv" data-title-value>A long…</span>';
        const built = document.createElement("b");
        built.title = "Built from a server message";
        document.body.append(built);

        expect(unmarkedTitles(document)).toEqual([
            '<button type="button" title="Opens the menu">',
            '<b title="Built from a server message">',
        ]);
    });

    it("passes a page with help in data-tooltip, a marked value, and an SVG title element", () => {
        document.body.innerHTML = '<button data-tooltip="Opens the menu" aria-label="Menu">x</button>'
            + '<span title="A long name.mkv" data-title-value>A long…</span>'
            + "<svg><title>Close</title></svg>";

        expect(unmarkedTitles(document)).toEqual([]);
    });

    it("takes the titles away once reported, so the next test starts clean", () => {
        document.body.innerHTML = '<i title="x"></i><i title="y" data-title-value></i>';
        clearUnmarkedTitles(document);

        expect(unmarkedTitles(document)).toEqual([]);
        expect(document.querySelector("[data-title-value]")?.getAttribute("title")).toBe("y");
    });
});
