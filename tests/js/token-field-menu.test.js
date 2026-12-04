/**
 * Mirrors: web/assets/js/app/token-field-menu.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createTokenField} from "app/token-field";
import {
    chips,
    headings,
    LANGUAGES,
    mount,
    openExtensions,
    openWithCatalog,
    press,
    resetTokenFieldFixture,
    rows,
    stubCatalogFetch,
    type,
} from "./support/token-field-fixture.js";

/** @type {ReturnType<typeof vi.fn>} */
let fetchMock;

beforeEach(() => {
    fetchMock = stubCatalogFetch();
});

afterEach(() => {
    resetTokenFieldFixture();
});

describe("the suggestion menu", () => {
    it("fetches its catalog on the first focus and not before", async () => {
        const {text, menu} = mount({catalog: "language"});
        expect(fetchMock).not.toHaveBeenCalled();
        expect(text.getAttribute("role")).toBe("combobox");
        expect(text.getAttribute("aria-expanded")).toBe("false");

        text.focus();
        await vi.waitFor(() => expect(menu.hidden).toBe(false));
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(text.getAttribute("aria-expanded")).toBe("true");
        expect(text.getAttribute("aria-controls")).toBe(menu.querySelector("[role='listbox']")?.id);
    });

    it("shows the library's values, then the rest under a heading, in task options", async () => {
        const {menu} = await openWithCatalog();
        expect(headings(menu)).toEqual(["In the Library", "Not in the Library"]);
        expect(rows(menu)).toEqual(["Englishen", "Japaneseja", "Frenchfr", "Germande", "Spanishes"]);
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        expect(checkbox.checked).toBe(true);
        expect(checkbox.closest("[role='listbox']")).toBeNull();
        expect(checkbox.parentElement?.textContent).toBe("Show values not in the library");
    });

    it("starts with the checkbox clear in the builders and remembers it per surface", async () => {
        const {menu} = await openWithCatalog({surface: "builders"});
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        expect(checkbox.checked).toBe(false);
        expect(headings(menu)).toEqual([]);
        expect(rows(menu)).toEqual(["Englishen", "Japaneseja"]);

        checkbox.click();
        expect(rows(menu)).toHaveLength(5);
        expect(window.localStorage.getItem("mediaUi.tokenField.showOutside.builders")).toBe("1");
        expect(window.localStorage.getItem("mediaUi.tokenField.showOutside.task-options")).toBeNull();

        const again = await openWithCatalog({surface: "builders"});
        expect(/** @type {HTMLInputElement} */ (again.menu.querySelector("input[type='checkbox']")).checked).toBe(true);
    });

    it("applies one field's checkbox to every field on the same surface in the page", async () => {
        const first = await openWithCatalog({surface: "builders"});
        const secondHost = document.createElement("div");
        const otherHost = document.createElement("div");
        document.body.append(secondHost, otherHost);
        createTokenField(secondHost, {catalog: "language", surface: "builders"});
        createTokenField(otherHost, {catalog: "language", surface: "task-options"});

        /** @type {HTMLInputElement} */ (first.menu.querySelector("input[type='checkbox']")).click();

        const second = /** @type {HTMLInputElement} */ (secondHost.querySelector(".token-field-text"));
        second.focus();
        await vi.waitFor(() => expect(headings(secondHost)).toEqual(["In the Library", "Not in the Library"]));
        expect(/** @type {HTMLInputElement} */ (secondHost.querySelector("input[type='checkbox']")).checked).toBe(true);

        const otherMenu = /** @type {HTMLElement} */ (otherHost.querySelector(".token-field-menu"));
        /** @type {HTMLInputElement} */ (otherHost.querySelector(".token-field-text")).focus();
        await vi.waitFor(() => expect(otherMenu.hidden).toBe(false));
        /** @type {HTMLInputElement} */ (otherMenu.querySelector("input[type='checkbox']")).click();
        second.focus();
        expect(/** @type {HTMLInputElement} */ (secondHost.querySelector("input[type='checkbox']")).checked).toBe(true);
    });

    it("returns focus to the text after a click on the checkbox, and keeps the menu open", async () => {
        const {text, menu} = await openWithCatalog();
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        checkbox.focus();
        checkbox.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true, detail: 1}));
        expect(checkbox.checked).toBe(false);
        await vi.waitFor(() => expect(document.activeElement).toBe(text));
        expect(menu.hidden).toBe(false);
        expect(headings(menu)).toEqual([]);
    });

    it("keeps focus on the checkbox when the keyboard toggles it", async () => {
        const {menu} = await openWithCatalog();
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        checkbox.focus();
        checkbox.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true, detail: 0}));
        await new Promise((resolve) => setTimeout(resolve, 5));
        expect(document.activeElement).toBe(checkbox);
    });

    it("works when storage throws", async () => {
        vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => {
            throw new Error("denied");
        });
        vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => {
            throw new Error("denied");
        });
        const {menu} = await openWithCatalog({surface: "builders"});
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        expect(checkbox.checked).toBe(false);
        checkbox.click();
        expect(rows(menu)).toHaveLength(5);

        const again = await openWithCatalog({surface: "builders"});
        expect(/** @type {HTMLInputElement} */ (again.menu.querySelector("input[type='checkbox']")).checked).toBe(true);
    });

    it("shows one list with neither heading nor checkbox for a catalog with one source", async () => {
        const {menu} = await openWithCatalog({catalog: "connection"});
        expect(headings(menu)).toEqual([]);
        expect(rows(menu)).toEqual(["Radarr3", "Sonarr7"]);
        expect(/** @type {HTMLElement} */ (menu.querySelector(".token-field-menu-foot")).hidden).toBe(true);
    });

    it("moves the highlight with Up and Down, and Enter picks the highlighted row", async () => {
        const {field, text, menu} = await openWithCatalog();
        press(text, "ArrowDown");
        press(text, "ArrowDown");
        const highlighted = menu.querySelector(".is-highlighted");
        expect(highlighted?.textContent).toBe("Japaneseja");
        expect(highlighted?.getAttribute("aria-selected")).toBe("true");
        expect(text.getAttribute("aria-activedescendant")).toBe(highlighted?.id);
        press(text, "ArrowUp");
        expect(menu.querySelector(".is-highlighted")?.textContent).toBe("Englishen");

        press(text, "Enter");
        expect(field.getValues()).toEqual(["en"]);
        expect(rows(menu)).not.toContain("Englishen");
    });

    it("highlights a strong match of the typed text, so Enter takes its value", async () => {
        const {field, text, menu} = await openWithCatalog();
        type(text, "ger");
        expect(menu.querySelector(".is-highlighted")?.textContent).toBe("Germande");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["de"]);
    });

    it("highlights an exact code in the second group over a name in the first that starts with it", () => {
        const source = {entries: [{value: "sv", label: "Swedish", aliases: ["swe"]}, {value: "sw", label: "Swahili", aliases: ["swa"]}], library: ["sv"]};
        const {field, text, menu} = mount({source, surface: "task-options"});
        text.focus();
        type(text, "sw");
        expect(rows(menu)).toEqual(["Swedishsv", "Swahilisw"]);
        expect(menu.querySelector(".is-highlighted")?.textContent).toBe("Swahilisw");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["sw"]);
    });

    it("leaves Enter to the typed text when nothing matches it strongly", async () => {
        const {field, text, menu} = await openWithCatalog();
        type(text, "an");
        expect(rows(menu)).toEqual(["Japaneseja", "Germande", "Spanishes"]);
        expect(menu.querySelector(".is-highlighted")).toBeNull();
        press(text, "Enter");
        expect(field.getValues()).toEqual(["an"]);
    });

    it("takes a row on mousedown and keeps focus in the text", async () => {
        const {field, text, menu} = await openWithCatalog();
        const row = /** @type {HTMLElement} */ (menu.querySelectorAll("[role='option']")[2]);
        const down = new MouseEvent("mousedown", {bubbles: true, cancelable: true});
        row.dispatchEvent(down);
        expect(down.defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["fr"]);
        expect(document.activeElement).toBe(text);
    });

    it("closes on Escape before anything else hears it", async () => {
        const {text, menu} = await openWithCatalog();
        const heard = vi.fn();
        document.addEventListener("keydown", heard);
        try {
            const first = press(text, "Escape");
            expect(first.defaultPrevented).toBe(true);
            expect(menu.hidden).toBe(true);
            expect(heard).not.toHaveBeenCalled();

            press(text, "Escape");
            expect(heard).toHaveBeenCalledTimes(1);
        } finally {
            document.removeEventListener("keydown", heard);
        }
    });

    it("closes on Escape from its checkbox and returns focus to the text", async () => {
        const {text, menu} = await openWithCatalog();
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']"));
        checkbox.focus();
        press(checkbox, "Escape");
        expect(menu.hidden).toBe(true);
        expect(document.activeElement).toBe(text);
    });

    it("closes when focus leaves the field", async () => {
        const {menu} = await openWithCatalog();
        /** @type {HTMLInputElement} */ (document.getElementById("outside")).focus();
        expect(menu.hidden).toBe(true);
    });

    it("stays closed on focus when its host opens a popover of its own, and opens as the person types", async () => {
        const {text, menu} = mount({catalog: "language", menuOnFocus: false});
        text.focus();
        await new Promise((resolve) => setTimeout(resolve, 20));
        expect(menu.hidden).toBe(true);
        expect(fetchMock).not.toHaveBeenCalled();

        type(text, "en");
        await vi.waitFor(() => expect(menu.hidden).toBe(false));
    });

    it("opens on Down after Escape closed it", async () => {
        const {text, menu} = await openWithCatalog();
        press(text, "Escape");
        press(text, "ArrowDown");
        expect(menu.hidden).toBe(false);
    });

    it("says so when the library holds none of the values", async () => {
        fetchMock.mockImplementation(async () => ({ok: true, json: async () => ({catalogs: {language: {...LANGUAGES, library: []}}})}));
        const {menu} = await openWithCatalog({surface: "builders"});
        expect(rows(menu)).toEqual([]);
        expect(menu.querySelector(".menu-note")?.textContent).toBe("The library holds none of these values.");
    });

    it("stays shut on a field with no catalog", () => {
        const {text, menu} = mount();
        text.focus();
        press(text, "ArrowDown");
        expect(menu.hidden).toBe(true);
        expect(text.hasAttribute("role")).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("leaves the field working as plain text when the catalog fails", async () => {
        vi.spyOn(console, "warn").mockImplementation(() => {});
        fetchMock.mockImplementation(async () => ({ok: false, status: 422, json: async () => ({})}));
        const {field, text, menu} = mount({catalog: "language"});
        text.focus();
        await vi.waitFor(() => expect(console.warn).toHaveBeenCalled());
        expect(menu.hidden).toBe(true);
        type(text, "en");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["en"]);
    });
});

describe("a catalog the host supplies", () => {
    const source = {entries: LANGUAGES.entries, library: ["ja"]};

    it("names tokens and fills the menu without a request", () => {
        const {host, text, menu} = mount({source, values: ["de"], surface: "task-options"});
        expect(chips(host)).toEqual(["Germande"]);
        expect(text.getAttribute("role")).toBe("combobox");

        text.focus();
        expect(menu.hidden).toBe(false);
        expect(headings(menu)).toEqual(["In the Library", "Not in the Library"]);
        expect(rows(menu)).toEqual(["Japaneseja", "Englishen", "Frenchfr", "Spanishes"]);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("shows names alone when the catalog hides its values, in the menu and on the tokens", () => {
        const presets = {entries: [{value: "7", label: "Sonarr"}, {value: "3", label: "Radarr"}], library: null, hideValues: true};
        const {field, host, text, menu} = mount({source: presets, values: ["7"]});
        expect(chips(host)).toEqual(["Sonarr"]);
        text.focus();
        expect(rows(menu)).toEqual(["Radarr"]);
        type(text, "rad");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["7", "3"]);
        expect(chips(host)).toEqual(["Sonarr", "Radarr"]);
    });

    it("takes a row by key presses, and the host reads its value", () => {
        const {field, text, hidden} = mount({source, surface: "builders"});
        text.focus();
        type(text, "jap");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["ja"]);
        expect(hidden.value).toBe("ja");
    });

    it("opens on Down after Escape closed it", () => {
        const {text, menu} = mount({source});
        text.focus();
        press(text, "Escape");
        expect(menu.hidden).toBe(true);
        press(text, "ArrowDown");
        expect(menu.hidden).toBe(false);
    });
});

describe("lead items", () => {
    const source = {entries: LANGUAGES.entries, library: ["ja"]};
    const leadItems = [{value: "original", label: "Original Language", tooltip: "The title's language."}];

    it("come first in the menu with their tooltip, and leave once chosen", () => {
        const {field, text, menu} = mount({source, leadItems, surface: "builders"});
        text.focus();
        expect(rows(menu)).toEqual(["Original Language", "Japaneseja"]);
        const lead = /** @type {HTMLElement} */ (menu.querySelector("[role='option']"));
        expect(lead.dataset.tooltip).toBe("The title's language.");

        press(text, "ArrowDown");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["original"]);
        expect(rows(menu)).toEqual(["Japaneseja"]);
    });

    it("are found by their name, and a strong match takes Enter", () => {
        const {field, text, menu} = mount({source, leadItems, surface: "builders"});
        text.focus();
        type(text, "orig");
        expect(rows(menu)).toEqual(["Original Language"]);
        press(text, "Enter");
        expect(field.getValues()).toEqual(["original"]);

        type(text, "jap");
        expect(rows(menu)).toEqual(["Japaneseja"]);
    });

    it("name their token with no code", () => {
        const {host} = mount({source, leadItems, values: ["original", "ja"]});
        expect(chips(host)).toEqual(["Original Language", "Japaneseja"]);
        expect(host.querySelector(".token-field-remove")?.getAttribute("aria-label")).toBe("Remove Original Language");
    });
});

describe("a field with the host's own library", () => {
    /** @param {Array<{value: string, label?: string}>} items @param {string} [heading] */
    const libraryOf = (items, heading = "") => vi.fn(async (query) => ({
        items: items.filter((item) => (item.label || item.value).toLowerCase().includes(query.toLowerCase())),
        heading,
    }));

    it("shows the library as one list with no checkbox when it names no catalog", async () => {
        const library = libraryOf([{value: "3", label: "Movies"}, {value: "5", label: "Shows"}]);
        const {text, menu} = mount({library});

        text.focus();
        await vi.waitFor(() => expect(rows(menu)).toEqual(["Movies", "Shows"]));
        expect(headings(menu)).toEqual([]);
        expect(/** @type {HTMLElement} */ (menu.querySelector(".token-field-menu-foot")).hidden).toBe(true);
        expect(text.getAttribute("role")).toBe("combobox");
        expect(library).toHaveBeenCalledWith("");
    });

    it("asks the library again after a pause while typing", async () => {
        vi.useFakeTimers();
        const library = libraryOf([{value: "abc"}, {value: "xyz"}]);
        const {text, menu} = mount({library});
        text.focus();
        await vi.advanceTimersByTimeAsync(0);

        type(text, "x");
        type(text, "xy");
        expect(library).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(250);

        expect(library.mock.calls.map((call) => call[0])).toEqual(["", "xy"]);
        expect(rows(menu)).toEqual(["xyz"]);
        vi.useRealTimers();
    });

    it("hands each row to decorateRow once it is built, and leaves its value alone", async () => {
        const decorateRow = vi.fn((row, item) => row.classList.add(`painted-${item.value}`));
        const {text, menu} = mount({library: libraryOf([{value: "3", label: "Movies"}]), decorateRow});

        text.focus();
        await vi.waitFor(() => expect(rows(menu)).toEqual(["Movies"]));

        const row = /** @type {HTMLElement} */ (menu.querySelector("[role='option']"));
        expect(decorateRow).toHaveBeenCalledWith(row, expect.objectContaining({value: "3", label: "Movies"}));
        expect(row.classList.contains("painted-3")).toBe(true);
        expect(row.dataset.value).toBe("3");
    });

    it("shows the heading the library gives", async () => {
        const {text, menu} = mount({library: libraryOf([{value: "1GB"}], "Templates")});
        text.focus();
        await vi.waitFor(() => expect(headings(menu)).toEqual(["Templates"]));
    });

    it("takes the library's half of a catalog field and keeps each value as stored", async () => {
        const {field, text, menu} = mount({
            catalog: "language",
            surface: "builders",
            library: libraryOf([{value: "EN"}, {value: "en-PH"}]),
            catalogValue: (value) => value.toUpperCase(),
        });
        text.focus();
        await vi.waitFor(() => expect(rows(menu)).toEqual(["EnglishEN", "en-PH"]));
        /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']")).click();

        expect(headings(menu)).toEqual(["In the Library", "Not in the Library"]);
        expect(rows(menu)).toEqual(["EnglishEN", "en-PH", "FrenchFR", "GermanDE", "JapaneseJA", "SpanishES"]);
        type(text, "deu");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["deu"]);
        type(text, "germ");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["deu", "DE"]);
    });

    it("leaves out a catalog entry its catalogValue refuses", async () => {
        const {text, menu} = mount({
            catalog: "language",
            surface: "task-options",
            library: libraryOf([]),
            catalogValue: (value) => (value === "fr" ? null : value),
        });
        text.focus();
        await vi.waitFor(() => expect(rows(menu)).toEqual(["Englishen", "Germande", "Japaneseja", "Spanishes"]));
    });

    it("keeps the field working when the library fails", async () => {
        const {field, text, menu} = mount({library: async () => { throw new Error("offline"); }});
        text.focus();
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(menu.hidden).toBe(true);

        type(text, "typed");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["typed"]);
    });
});

describe("group entries", () => {
    it("sit under a Groups heading above the extensions, with their count and their members on hover", async () => {
        const {menu} = await openExtensions();

        expect(headings(menu)).toEqual(["Groups", "In the Library", "Not in the Library"]);
        expect(rows(menu).slice(0, 2)).toEqual(["@audio2 extensions", "@video3 extensions"]);
        const video = /** @type {HTMLElement} */ (menu.querySelector("[role='option'][data-value='@video']"));
        expect(video.dataset.tooltip).toBe("mkv, mp4, avi");
        expect(rows(menu).slice(2)).toEqual(["mka", "mkv", "avi", "flac", "mp4"]);
    });

    it("show whatever the checkbox says", async () => {
        const {menu} = await openExtensions({surface: "builders"});

        expect(/** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']")).checked).toBe(false);
        expect(rows(menu)).toEqual(["@audio2 extensions", "@video3 extensions", "mka", "mkv"]);
    });

    it("are all an @ offers, and Enter takes the one the text names", async () => {
        const {field, text, menu} = await openExtensions();

        type(text, "@");
        expect(rows(menu)).toEqual(["@audio2 extensions", "@video3 extensions"]);
        type(text, "@vi");
        expect(rows(menu)).toEqual(["@video3 extensions"]);
        press(text, "Enter");

        expect(field.getValues()).toEqual(["@video"]);
        expect(rows(menu)[0]).toBe("@audio2 extensions");
        expect(rows(menu)).not.toContain("@video3 extensions");
    });

    it("make a token that reads as stored and names its members on hover", async () => {
        const {host, field} = await openExtensions();
        field.setValues(["@video", "mkv", "@vidoe"]);

        expect(chips(host)).toEqual(["@video", "mkv", "@vidoe"]);
        const tokens = /** @type {HTMLElement[]} */ ([...host.querySelectorAll(".token-field-token")]);
        expect(tokens[0].dataset.tooltip).toBe("mkv, mp4, avi");
        expect(tokens[1].dataset.tooltip).toBeUndefined();
        expect(tokens[2].dataset.tooltip).toBeUndefined();
        expect(host.querySelector(".token-field-code")).toBeNull();
    });
});

describe("normalize", () => {
    it("searches the menu with the text as it would become a token", async () => {
        const {text, menu} = await openExtensions();

        type(text, ".MK");
        expect(rows(menu)).toEqual(["mka", "mkv"]);
        expect(press(text, "ArrowDown").defaultPrevented).toBe(true);
    });
});
