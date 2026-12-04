/**
 * Tests for the sortable heads a script keeps in step.
 *
 * Mirrors: web/assets/js/app/data-table.js
 */
import {beforeEach, describe, expect, it} from "vitest";
import {setSortState, sortDirectionOf} from "app/data-table";

/** A head row as DataTable::sortHead() renders it in its default order, the first column the default. */
function heads() {
    document.body.innerHTML = `<table><thead><tr>
        <th aria-sort="ascending" data-sort-default="asc"><button class="data-table__sort">Title</button></th>
        <th aria-sort="none"><button class="data-table__sort">Files</button></th>
        <th>Note</th>
    </tr></thead></table>`;

    return /** @type {HTMLTableCellElement[]} */ ([...document.querySelectorAll("th")]);
}

describe("setSortState()", () => {
    beforeEach(() => {
        document.body.innerHTML = "";
    });

    it("marks the sorted head and turns the others back to none", () => {
        const [title, files, note] = heads();

        setSortState(files, "desc");

        expect(files.getAttribute("aria-sort")).toBe("descending");
        expect(title.getAttribute("aria-sort")).toBe("none");
        expect(note.hasAttribute("aria-sort")).toBe(false);
        expect(files.querySelector(".data-table__sort")?.classList.contains("is-sorted")).toBe(true);
        expect(files.querySelector("i")?.className).toBe("fa-solid fa-sort-down data-table__sort-icon");
        expect(files.querySelector("i")?.getAttribute("aria-hidden")).toBe("true");
        expect(title.querySelector("i")).toBeNull();
    });

    it("draws no arrow once the rows are back in their default order", () => {
        const [title, files] = heads();

        setSortState(title, "desc");
        expect(title.querySelector(".data-table__sort")?.classList.contains("is-sorted")).toBe(true);

        setSortState(title, "asc");
        expect(title.querySelector(".data-table__sort")?.classList.contains("is-sorted")).toBe(false);
        expect(files.querySelector(".data-table__sort")?.classList.contains("is-sorted")).toBe(false);
        expect(title.querySelector("i")).toBeNull();
        expect(files.querySelector("i")).toBeNull();
    });
});

describe("sortDirectionOf()", () => {
    it("reads the order a head names, or null", () => {
        const [title, files] = heads();

        expect(sortDirectionOf(title)).toBe("asc");
        expect(sortDirectionOf(files)).toBeNull();
        setSortState(files, "desc");
        expect(sortDirectionOf(files)).toBe("desc");
    });
});
