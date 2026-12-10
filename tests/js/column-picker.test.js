import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {readFileSync} from "node:fs";
import {closeColumnPicker, openColumnPicker, toggleColumnPicker} from "app/column-picker";
import {columnLabel} from "app/builder-columns";
import {hasTrackColumn, normalizeStyleColumns, sharedOperatorOptions, sortStyleColumns} from "app/style-columns";
import {appState} from "app/state";

/** Mirrors: web/assets/js/app/column-picker.js, web/assets/js/app/builder-columns.js and web/assets/js/app/style-columns.js */

const field = (name, label, operators = ["eq", "is_not_null"]) => ({field: name, label, operators});

const groups = [
    {group: "audio", label: "Audio", multi_track: true, fields: [field("language", "Language"), field("title", "Title")]},
    {group: "title", label: "Title", fields: [field("original_language", "Original Language"), field("title_tags", "Title Tags", ["has_any"]), field("old", "Old", ["eq"])]},
    {group: "text", label: "Text", multi_track: true, fields: [field("language", "Language", ["contains", "is_not_null"])]},
];
groups[1].fields[2].hidden = true;

const column = (key) => ({source: key.split(".")[0], field: key.split(".")[1]});
const columns = (...keys) => keys.map(column);

describe("style columns", () => {
    it("keeps each complete column once", () => {
        expect(normalizeStyleColumns([column("audio.language"), {source: "audio"}, null, column("audio.language")])).toEqual(columns("audio.language"));
        expect(normalizeStyleColumns("audio.language")).toEqual([]);
    });

    it("puts columns in source menu order, whatever order they were picked in", () => {
        expect(sortStyleColumns(groups, columns("gone.field", "text.language", "audio.title", "title.original_language")))
            .toEqual(columns("title.original_language", "audio.title", "text.language", "gone.field"));
    });

    it("offers the operators every column takes", () => {
        const values = (...keys) => sharedOperatorOptions(groups, columns(...keys)).map((option) => option.value);
        expect(values("audio.language")).toEqual(["eq", "is_not_null"]);
        expect(values("audio.language", "text.language")).toEqual(["is_not_null"]);
        expect(values("audio.language", "title.title_tags")).toEqual([]);
    });

    it("names a column and knows a track column", () => {
        expect(columnLabel(groups, column("audio.language"))).toBe("Audio › Language");
        expect(columnLabel(groups, column("gone.field"))).toBe("gone › field");
        expect(hasTrackColumn(groups, columns("title.original_language"))).toBe(false);
        expect(hasTrackColumn(groups, columns("title.original_language", "audio.language"))).toBe(true);
    });
});

describe("the Columns picker", () => {
    let onChange;
    let onClose;

    /** @param {string[]} keys */
    function open(...keys) {
        openColumnPicker({
            anchor: document.getElementById("anchor"), groups, columns: columns(...keys), multiple: true,
            order: (list) => sortStyleColumns(groups, list),
            refusal: (candidate, list) => list.length === 0 || sharedOperatorOptions(groups, [...list, candidate]).length > 0 ? "" : "no condition in common",
            onChange, onClose,
        });
        return document.querySelector(".columns-picker");
    }

    const picker = () => document.querySelector(".columns-picker");
    const shownFields = () => [...picker().querySelectorAll("[data-columns-field]")].map((box) => box.dataset.columnsField);
    const activeSource = () => picker().querySelector(".columns-picker-source.is-active").dataset.columnsSource;
    const box = (key) => picker().querySelector(`[data-columns-field="${key}"]`);
    const press = (key, target = document.activeElement) => {
        const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true});
        target.dispatchEvent(event);
        return event;
    };

    beforeEach(() => {
        document.body.innerHTML = '<button id="anchor">Columns</button>';
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set(["audio", "title", "text"]);
        onChange = vi.fn();
        onClose = vi.fn();
    });

    afterEach(() => {
        closeColumnPicker();
        document.body.innerHTML = "";
    });

    it("opens a one-column style on its source", () => {
        open("text.language");
        expect(activeSource()).toBe("text");
        expect(shownFields()).toEqual(["text.language"]);
        expect(box("text.language").checked).toBe(true);
        expect(picker().querySelector(".columns-picker-count").textContent).toBe("1 column");
    });

    it("opens a style with several columns on Selected, grouped by source", () => {
        open("text.language", "audio.language");
        expect(activeSource()).toBe("");
        expect(shownFields()).toEqual(["audio.language", "text.language"]);
        expect([...picker().querySelectorAll(".columns-picker-fields .menu-heading")].map((heading) => heading.textContent)).toEqual(["Audio", "Subtitle"]);
    });

    it("opens a new style on the first source and leaves hidden fields out", () => {
        open();
        expect(activeSource()).toBe("title");
        expect(shownFields()).not.toContain("title.old");
    });

    it("checks and unchecks columns and stays open", () => {
        open("audio.language");
        box("audio.title").click();
        expect(onChange).toHaveBeenLastCalledWith(columns("audio.language", "audio.title"));
        expect(picker().querySelector('[data-columns-source="audio"]').textContent).toContain("2");
        box("audio.language").click();
        expect(onChange).toHaveBeenLastCalledWith(columns("audio.title"));
        expect(picker()).not.toBeNull();
        expect(onClose).not.toHaveBeenCalled();
    });

    it("moves the style to one column with Only and closes", () => {
        open("audio.language", "text.language");
        picker().querySelector('[data-columns-source="audio"]').click();
        picker().querySelector('[data-columns-only="audio.title"]').click();
        expect(onChange).toHaveBeenLastCalledWith(columns("audio.title"));
        expect(onClose).toHaveBeenCalledWith(true);
        expect(picker()).toBeNull();
    });

    it("disables a column that shares no condition with the checked ones", () => {
        open("audio.language");
        picker().querySelector('[data-columns-source="title"]').click();
        expect(box("title.title_tags").disabled).toBe(true);
        expect(box("title.title_tags").closest(".columns-picker-field").dataset.tooltip).toContain("no condition in common");
        expect(box("title.original_language").disabled).toBe(false);
    });

    it("searches every source, by source and column name", () => {
        open("audio.title");
        const search = picker().querySelector(".search-field-input");
        search.value = "lang";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(shownFields()).toEqual(["title.original_language", "audio.language", "text.language"]);
        expect(picker().querySelector(".columns-picker-count").textContent).toBe("3 matches, 1 column selected");
        search.value = "audio lang";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(shownFields()).toEqual(["audio.language"]);
        search.value = "zzz";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(picker().querySelector(".columns-picker-fields").textContent).toContain("No columns found.");
    });

    it("clears every column", () => {
        open("audio.language", "text.language");
        picker().querySelector("[data-columns-clear]").click();
        expect(onChange).toHaveBeenLastCalledWith([]);
        expect(picker().querySelector(".columns-picker-fields").textContent).toContain("No columns selected.");
        expect(picker().querySelector("[data-columns-clear]").disabled).toBe(true);
    });

    it("works from the keyboard: search, lists, Enter, and letters", () => {
        open("audio.title");
        expect(document.activeElement).toBe(picker().querySelector(".search-field-input"));
        expect(press("ArrowDown").defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(box("audio.title"));
        press("ArrowUp");
        expect(document.activeElement).toBe(box("audio.language"));
        press("ArrowUp");
        expect(document.activeElement).toBe(picker().querySelector(".search-field-input"));
        press("ArrowDown");
        press("ArrowLeft");
        expect(document.activeElement.dataset.columnsSource).toBe("audio");
        press("ArrowDown");
        expect(activeSource()).toBe("text");
        press("ArrowRight");
        expect(document.activeElement).toBe(box("text.language"));
        press("l");
        expect(picker().querySelector(".search-field-input").value).toBe("l");
        press("ArrowDown");
        press("Enter");
        expect(onChange).toHaveBeenCalledTimes(1);
        expect(onClose).toHaveBeenCalledWith(true);
    });

    it("marks a source's empty columns while it is open", async () => {
        appState._fieldPopulationFetching = new Set();
        vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ok: true, data: {"audio.language": true, "audio.title": false}}), {headers: {"Content-Type": "application/json"}})));
        open("audio.language");
        await vi.waitFor(() => expect(box("audio.title").closest(".combobox-option--empty")).not.toBeNull());
        expect(box("audio.language").closest(".combobox-option--empty")).toBeNull();
        vi.unstubAllGlobals();
    });

    it("closes on Escape and gives the focus back", () => {
        open("audio.title");
        press("Escape");
        expect(picker()).toBeNull();
        expect(onClose).toHaveBeenCalledWith(true);
    });

    it("keeps one picker open", () => {
        open("audio.title");
        open("text.language");
        expect(document.querySelectorAll(".columns-picker")).toHaveLength(1);
        expect(onClose).toHaveBeenCalledWith(false);
    });
});

describe("the picker of one column", () => {
    let onChange;
    let onClose;
    let button;

    const picker = () => document.querySelector(".columns-picker");
    const choice = (key) => picker().querySelector(`[data-columns-field="${key}"]`);
    const toggle = (...keys) => toggleColumnPicker(button, {groups, columns: columns(...keys), onChange, onClose});
    const press = (key) => document.activeElement.dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true}));

    beforeEach(() => {
        document.body.innerHTML = '<button id="anchor">Column</button>';
        button = document.getElementById("anchor");
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set(["audio", "title", "text"]);
        onChange = vi.fn();
        onClose = vi.fn();
    });

    afterEach(() => {
        closeColumnPicker();
        document.body.innerHTML = "";
    });

    /**
     * The picker as tall as its content: the full 420 pixels while it lists a source beside its
     * columns, and 120 once a search narrows it to a few results.
     *
     * @param {{top: number}} field where the field stands in a 768 pixel window
     */
    const sized = (field) => {
        vi.spyOn(window, "innerHeight", "get").mockReturnValue(768);
        button.getBoundingClientRect = () => ({left: 100, top: field.top, width: 200, height: 28, right: 300, bottom: field.top + 28, x: 100, y: field.top, toJSON: () => ({})});
        vi.spyOn(HTMLElement.prototype, "offsetHeight", "get").mockImplementation(function () {
            if (!this.classList.contains("columns-picker")) {
                return 0;
            }
            return this.querySelector(".columns-picker-body--search") ? 120 : 420;
        });
    };
    const search = (text) => {
        const box = picker().querySelector(".search-field-input");
        box.value = text;
        box.dispatchEvent(new Event("input", {bubbles: true}));
    };

    it("shrinks to its results and stays against a field it opened above", () => {
        sized({top: 700});
        toggle("audio.language");
        expect(picker().style.top).toBe(`${700 - 420 - 4}px`);

        search("title");

        expect(picker().style.maxHeight).toBe("120px");
        expect(picker().style.top).toBe(`${700 - 120 - 4}px`);
        vi.restoreAllMocks();
    });

    it("stays under a field it opened below while a search narrows it", () => {
        sized({top: 300});
        toggle("audio.language");
        expect(picker().style.top).toBe(`${300 + 28 + 4}px`);

        search("title");

        expect(picker().style.top).toBe(`${300 + 28 + 4}px`);
        expect(picker().style.maxHeight).toBe("120px");
        vi.restoreAllMocks();
    });

    it("keeps the side it opened on when a narrowed list would fit on the other", () => {
        // 438 pixels of room above and 302 below: the full list opens above, and a narrowed one
        // that would fit below stays above, against its field.
        sized({top: 450});
        toggle("audio.language");
        expect(picker().style.top).toBe(`${450 - 420 - 4}px`);

        search("title");

        expect(picker().style.top).toBe(`${450 - 120 - 4}px`);
        vi.restoreAllMocks();
    });

    it("lets a searched list shrink rather than keep the height of the two lists", () => {
        const css = readFileSync("web/assets/css/app/columns-picker.css", "utf8");
        expect(css).toMatch(/\.columns-picker-body--search \{[^}]*flex-basis: auto;/);
    });

    it("has no boxes, no Selected list, no Only, and no footer", () => {
        toggle("audio.language");
        expect(picker().querySelector('input[type="checkbox"], [data-columns-only], .columns-picker-footer, [data-columns-source=""]')).toBeNull();
        expect(choice("audio.language").getAttribute("aria-current")).toBe("true");
        expect(button.getAttribute("aria-expanded")).toBe("true");
    });

    it("takes a column and closes", () => {
        toggle("audio.language");
        choice("audio.title").click();
        expect(onChange).toHaveBeenCalledExactlyOnceWith(columns("audio.title"));
        expect(onClose).toHaveBeenCalledExactlyOnceWith(true);
        expect(picker()).toBeNull();
        expect(button.getAttribute("aria-expanded")).toBe("false");
    });

    it("changes nothing for the column the cell already names", () => {
        toggle("audio.language");
        choice("audio.language").click();
        expect(onChange).not.toHaveBeenCalled();
        expect(onClose).toHaveBeenCalledWith(true);
    });

    it("closes when its own button is pressed again", () => {
        toggle("audio.language");
        toggle("audio.language");
        expect(picker()).toBeNull();
    });

    it("takes the first match on Enter in the search box", () => {
        toggle();
        const search = picker().querySelector(".search-field-input");
        press("Enter");
        expect(picker()).not.toBeNull();
        search.value = "audio title";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        press("Enter");
        expect(onChange).toHaveBeenCalledWith(columns("audio.title"));
    });

    it("walks its columns with the arrows and takes one on Enter", () => {
        toggle("audio.language");
        press("ArrowDown");
        expect(document.activeElement).toBe(choice("audio.language"));
        press("ArrowDown");
        press("Enter");
        expect(onChange).toHaveBeenCalledWith(columns("audio.title"));
    });

    it("offers no column of a source that is not connected, and says why", () => {
        const offline = groups.map((group) => group.group === "audio" ? {...group, disabled: true, title: "Add a Plex connection to use this source."} : group);
        toggleColumnPicker(button, {groups: offline, columns: columns("audio.language"), onChange, onClose});
        expect(choice("audio.language").disabled).toBe(false);
        expect(choice("audio.title").disabled).toBe(true);
        expect(choice("audio.title").parentElement.dataset.tooltip).toBe("Add a Plex connection to use this source.");
    });
});
