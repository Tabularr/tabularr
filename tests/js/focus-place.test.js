/**
 * Tests for focus-place.js, which notes where a control sits in its list and finds its nearest
 * neighbor once an action took it.
 *
 * Mirrors: web/assets/js/app/focus-place.js
 */

import {afterEach, describe, expect, it} from "vitest";
import {markPlace, neighborOf} from "app/focus-place";

/** @param {string} id @returns {HTMLElement} */
const byId = (id) => /** @type {HTMLElement} */ (document.getElementById(id));

/** A keyed list of three rows, each with a menu button, under a container with an Add button. */
function list() {
    document.body.innerHTML = '<main><section id="groups"><button id="add">Add Group</button><ul id="rows">'
        + ["a", "b", "c"].map((key) => `<li id="row-${key}"><span>${key}</span><button class="kebab" id="kebab-${key}">Actions</button></li>`).join("")
        + "</ul></section></main>";
}

afterEach(() => {
    document.body.innerHTML = "";
});

describe("markPlace()", () => {
    it("notes the row, the rows on each side, and the containers around it", () => {
        list();

        const place = markPlace(byId("kebab-b"));

        expect(place?.row).toBe("row-b");
        expect(place?.after).toEqual(["row-c"]);
        expect(place?.before).toEqual(["row-a"]);
        expect(place?.containers).toEqual(["rows", "groups"]);
    });

    it("finds no place for a control in no keyed list", () => {
        document.body.innerHTML = '<main><section id="pane"><button id="edit">Edit Group</button></section></main>';

        expect(markPlace(byId("edit"))).toBeNull();
    });

    it("reads no list in the elements at the top of the page, such as the dialog anchors", () => {
        document.body.innerHTML = '<main id="page"></main><div id="ctx-dialog-anchor"><div class="modal"><button id="delete">Delete Group</button></div></div>'
            + '<div id="task-keys"><button id="stray">Keys</button></div>';

        expect(markPlace(byId("delete"))).toBeNull();
    });
});

describe("neighborOf()", () => {
    it("gives the next row's control like the one that left", () => {
        list();
        const place = markPlace(byId("kebab-b"));

        byId("row-b").remove();

        expect(neighborOf(place)).toBe(byId("kebab-c"));
    });

    it("gives the previous row's control when the last row left", () => {
        list();
        const place = markPlace(byId("kebab-c"));

        byId("row-c").remove();

        expect(neighborOf(place)).toBe(byId("kebab-b"));
    });

    it("gives the container's first control when the only row left", () => {
        document.body.innerHTML = '<main><section id="groups"><button id="add">Add Group</button><ul id="rows"><li id="row-a"><button id="kebab-a">Actions</button></li><li id="row-x" hidden></li></ul></section></main>';
        const place = markPlace(byId("kebab-a"));

        byId("row-a").remove();

        expect(neighborOf(place)).toBe(byId("add"));
    });

    it("gives nothing while the control is still on the page", () => {
        list();

        expect(neighborOf(markPlace(byId("kebab-a")))).toBeNull();
    });
});
