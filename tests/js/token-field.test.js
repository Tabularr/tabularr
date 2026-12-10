/**
 * Mirrors: web/assets/js/app/token-field.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createTokenField, getTokenField, initTokenFieldsAuto} from "app/token-field";
import {toast} from "app/toast";
import {clearValueCatalogCache, forgetValueCatalog, prefetchValueCatalogs} from "app/value-catalogs";
import {
    chips,
    LANGUAGES,
    mount,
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
    document.getSelection()?.removeAllRanges();
    resetTokenFieldFixture();
});

describe("typed values", () => {
    it("become tokens on Enter, comma and Tab, and the host reads them", () => {
        const onChange = vi.fn();
        const {field, text, hidden} = mount({onChange});

        type(text, "mkv");
        expect(press(text, "Enter").defaultPrevented).toBe(true);
        type(text, " avi ");
        expect(press(text, ",").defaultPrevented).toBe(true);
        type(text, "mp4");
        press(text, "Tab");

        expect(field.getValues()).toEqual(["mkv", "avi", "mp4"]);
        expect(hidden.value).toBe("mkv,avi,mp4");
        expect(text.value).toBe("");
        expect(onChange).toHaveBeenLastCalledWith(["mkv", "avi", "mp4"]);
    });

    it("become a token when the field loses focus", () => {
        const {field, text} = mount();
        text.focus();
        type(text, "eng");
        /** @type {HTMLInputElement} */ (document.getElementById("outside")).focus();
        expect(field.getValues()).toEqual(["eng"]);
    });

    it("split a paste on commas", () => {
        const {field, text} = mount();
        type(text, "a");
        text.setSelectionRange(1, 1);
        const paste = new Event("paste", {bubbles: true, cancelable: true});
        Object.defineProperty(paste, "clipboardData", {value: {getData: () => "b, c,,d"}});
        text.dispatchEvent(paste);

        expect(paste.defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["ab", "c", "d"]);
    });

    it("keep a comma inside a whole value, and split a paste on lines only", () => {
        const {field, text, hidden} = mount({wholeValues: true, separator: "\n"});
        type(text, "Sync, corrected by");
        expect(press(text, ",").defaultPrevented).toBe(false);
        press(text, "Enter");
        const paste = new Event("paste", {bubbles: true, cancelable: true});
        Object.defineProperty(paste, "clipboardData", {value: {getData: () => "www.example.test, ripped\r\nSubs by"}});
        text.dispatchEvent(paste);

        expect(field.getValues()).toEqual(["Sync, corrected by", "www.example.test, ripped", "Subs by"]);
        expect(hidden.value).toBe("Sync, corrected by\nwww.example.test, ripped\nSubs by");
    });

    it("make a token from a paste with no comma", () => {
        const {field, text} = mount();
        const paste = new Event("paste", {bubbles: true, cancelable: true});
        Object.defineProperty(paste, "clipboardData", {value: {getData: () => "mkv"}});
        text.dispatchEvent(paste);
        expect(paste.defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["mkv"]);
        expect(text.value).toBe("");
    });

    it("skip a value already chosen, compared case-insensitively", () => {
        const onChange = vi.fn();
        const {field, text} = mount({values: ["en"], onChange});
        type(text, "EN");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["en"]);
        expect(text.value).toBe("");
        expect(onChange).not.toHaveBeenCalled();
    });

    it("remove the last token on Backspace in empty text", () => {
        const {field, text, hidden} = mount({values: ["a", "b"]});
        expect(press(text, "Backspace").defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["a"]);
        expect(hidden.value).toBe("a");

        type(text, "x");
        expect(press(text, "Backspace").defaultPrevented).toBe(false);
        expect(field.getValues()).toEqual(["a"]);
    });

    it("tell the form through the hidden input", () => {
        const {text} = mount({name: "include_extensions"});
        const changed = vi.fn();
        document.getElementById("form")?.addEventListener("change", changed);
        type(text, "mkv");
        press(text, "Enter");

        expect(changed).toHaveBeenCalledTimes(1);
        expect(new FormData(/** @type {HTMLFormElement} */ (document.getElementById("form"))).get("include_extensions")).toBe("mkv");
    });

    it("are accepted when the catalog does not hold them", async () => {
        const {field, text} = await openWithCatalog();
        type(text, "yue");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["yue"]);
    });
});

describe("tokens", () => {
    it("show a catalog value's name with its code, and any other value as typed", async () => {
        await prefetchValueCatalogs(["language"]);
        const {host} = mount({catalog: "language", values: ["en", "yue"]});
        expect(chips(host)).toEqual(["Englishen", "yue"]);
        expect(host.querySelector(".token-field-code")?.textContent).toBe("en");
    });

    it("are named once a catalog another field asked for lands", async () => {
        const loading = prefetchValueCatalogs(["language"]);
        const {host} = mount({catalog: "language", values: ["de"]});
        expect(chips(host)).toEqual(["de"]);
        await loading;
        await vi.waitFor(() => expect(chips(host)).toEqual(["Germande"]));
    });

    it("are named once a catalog lands that was asked for after the field was built", async () => {
        const {host} = mount({catalog: "language", values: ["de"]});
        expect(fetchMock).not.toHaveBeenCalled();

        await prefetchValueCatalogs(["language"]);
        expect(chips(host)).toEqual(["Germande"]);
    });

    it("follow the catalog when it is fetched again", async () => {
        await prefetchValueCatalogs(["language"]);
        const {host} = mount({catalog: "language", values: ["de"]});
        expect(chips(host)).toEqual(["Germande"]);

        const renamed = {...LANGUAGES, entries: LANGUAGES.entries.map((entry) => (entry.value === "de" ? {...entry, label: "Deutsch"} : entry))};
        fetchMock.mockImplementation(async () => ({ok: true, json: async () => ({catalogs: {language: renamed}})}));
        forgetValueCatalog("language");
        await prefetchValueCatalogs(["language"]);
        expect(chips(host)).toEqual(["Deutschde"]);
    });

    it("go away through their remove button", () => {
        const {field, host} = mount({values: ["a", "b"]});
        const remove = /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-remove")[0]);
        expect(remove.getAttribute("aria-label")).toBe("Remove a");
        remove.click();
        expect(field.getValues()).toEqual(["b"]);
    });

    it("pass through decorate with their place in the list", () => {
        const decorate = vi.fn((chip, value, index) => chip.classList.add(`is-${value}-${index}`));
        const {host} = mount({values: ["a", "b"], decorate});
        expect(decorate).toHaveBeenCalledWith(expect.any(HTMLElement), "a", 0);
        expect(decorate).toHaveBeenCalledWith(expect.any(HTMLElement), "b", 1);
        expect(host.querySelector(".token-field-token.is-b-1")).not.toBeNull();
    });
});

describe("a single-value field", () => {
    it("replaces its value", () => {
        const {field, text} = mount({maxValues: 1, values: ["a"]});
        type(text, "b");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["b"]);
    });
});

describe("a focused token", () => {
    it("removes a focused token with Delete", () => {
        const {field, host, text} = mount({orderable: true, values: ["a", "b"]});
        const second = /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-token")[1]);
        second.focus();
        press(second, "Delete");
        expect(field.getValues()).toEqual(["a"]);
        expect(document.activeElement).toBe(text);
    });
});

describe("getTokenField and initTokenFieldsAuto", () => {
    it("build every data-token-field host from its JSON and find it by id", () => {
        document.body.innerHTML = `<form id="form"><div id="exts" data-token-field='{"name": "exclude_extensions", "values": ["nfo", "txt"], "label": "Extensions"}'></div></form>`;
        initTokenFieldsAuto();
        initTokenFieldsAuto();

        const field = getTokenField("exts");
        expect(field?.getValues()).toEqual(["nfo", "txt"]);
        expect(document.querySelectorAll("#exts .token-field-text")).toHaveLength(1);
        expect(document.querySelector("#exts .token-field-text")?.getAttribute("aria-label")).toBe("Extensions");

        field?.setValues(["srt", " ", "SRT", "ass"]);
        expect(new FormData(/** @type {HTMLFormElement} */ (document.getElementById("form"))).get("exclude_extensions")).toBe("srt,ass");
    });

    it("forget a field once it is destroyed or its host is gone", () => {
        const {field, host} = mount({values: ["a"]}, "gone");
        expect(getTokenField("gone")).toBe(field);
        field.destroy();
        expect(getTokenField("gone")).toBeNull();
        expect(host.classList.contains("token-field")).toBe(false);

        mount({values: ["a"]}, "removed");
        document.body.innerHTML = "";
        expect(getTokenField("removed")).toBeNull();
    });

    it("focus the text through the API", () => {
        const {field, text} = mount();
        field.focus();
        expect(document.activeElement).toBe(text);
    });
});

describe("token names from the host", () => {
    it("name a value the catalog does not hold", () => {
        const {host} = mount({values: ["3", "9"], labelFor: (value) => (value === "3" ? "Movies" : null)});
        expect(chips(host)).toEqual(["Movies", "9"]);
        expect(host.querySelector(".token-field-remove")?.getAttribute("aria-label")).toBe("Remove Movies");
    });
});

describe("an editable field", () => {
    /** @param {HTMLElement} host @param {number} index @returns {HTMLInputElement} */
    const edit = (host, index) => {
        /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-label")[index]).click();
        return /** @type {HTMLInputElement} */ (host.querySelector(".token-field-edit"));
    };

    it("edits a value in place from a click on its name and saves on Enter", () => {
        const onChange = vi.fn();
        const {field, host, text} = mount({values: ["x264", "hevc"], editable: true, onChange});
        const input = edit(host, 0);
        expect(input.value).toBe("x264");
        expect(document.activeElement).toBe(input);

        input.value = "x265";
        const enter = press(input, "Enter");

        expect(enter.defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["x265", "hevc"]);
        expect(onChange).toHaveBeenCalledWith(["x265", "hevc"]);
        expect(document.activeElement).toBe(text);
    });

    it("keeps the value on Escape, and the dialog around it does not hear the key", () => {
        const heard = vi.fn();
        document.addEventListener("keydown", heard);
        const {field, host} = mount({values: ["x264"], editable: true});
        const input = edit(host, 0);
        input.value = "other";
        press(input, "Escape");
        document.removeEventListener("keydown", heard);

        expect(heard).not.toHaveBeenCalled();
        expect(field.getValues()).toEqual(["x264"]);
        expect(chips(host)).toEqual(["x264"]);
    });

    it("saves on blur, removes a value edited to nothing and merges one edited into another", () => {
        const {field, host} = mount({values: ["a", "b", "c"], editable: true});
        let input = edit(host, 0);
        input.value = "a2";
        input.dispatchEvent(new FocusEvent("blur"));
        expect(field.getValues()).toEqual(["a2", "b", "c"]);

        input = edit(host, 1);
        input.value = " ";
        press(input, "Enter");
        expect(field.getValues()).toEqual(["a2", "c"]);

        input = edit(host, 1);
        input.value = "A2";
        press(input, "Enter");
        expect(field.getValues()).toEqual(["a2"]);
    });

    it("keeps editing on a click or a drag inside the text, so the cursor goes where the click was, and ends only on a click outside, Enter, or Escape", () => {
        const {field, host} = mount({values: ["x264", "hevc"], editable: true, orderable: true});
        const input = edit(host, 0);
        const chip = /** @type {HTMLElement} */ (input.closest(".token-field-token"));
        expect(chip.draggable, "a drag in the text selects it rather than moving the chip").toBe(false);

        input.setSelectionRange(2, 2);
        input.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true, button: 0}));
        input.dispatchEvent(new MouseEvent("mouseup", {bubbles: true, cancelable: true, button: 0}));
        input.click();

        expect(host.querySelector(".token-field-edit")).toBe(input);
        expect(document.activeElement).toBe(input);
        expect(input.selectionStart).toBe(2);

        input.value = "x265";
        input.blur();
        expect(field.getValues()).toEqual(["x265", "hevc"]);
        expect(host.querySelector(".token-field-edit")).toBeNull();
        expect(/** @type {HTMLElement} */ (host.querySelector(".token-field-token")).draggable, "a chip moves again once its edit ends").toBe(true);
    });

    it("does not edit unless asked", () => {
        const {host} = mount({values: ["a"]});
        /** @type {HTMLElement} */ (host.querySelector(".token-field-label")).click();
        expect(host.querySelector(".token-field-edit")).toBeNull();
    });
});

describe("a field that takes values only from its menu", () => {
    it("adds nothing typed by Enter, comma, Tab or blur and keeps an unmatched paste", async () => {
        const onChange = vi.fn();
        const {field, text} = mount({freeText: false, library: async () => ({items: []}), onChange});
        text.focus();
        type(text, "free");
        press(text, "Enter");
        expect(press(text, ",").defaultPrevented).toBe(false);
        press(text, "Tab");
        const paste = new Event("paste", {bubbles: true, cancelable: true});
        Object.assign(paste, {clipboardData: {getData: () => "a,b"}});
        text.dispatchEvent(paste);
        text.blur();

        expect(paste.defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual([]);
        await vi.waitFor(() => expect(text.value).toBe("freea, b"));
        expect(onChange).not.toHaveBeenCalled();
    });

    it("adds a value picked from the menu, or a strong match on Enter", async () => {
        const {field, text, menu} = mount({
            freeText: false,
            library: async () => ({items: [{value: "7", label: "Anime"}, {value: "9", label: "Kids"}]}),
        });
        text.focus();
        await vi.waitFor(() => expect(rows(menu)).toEqual(["Anime", "Kids"]));
        type(text, "kid");
        press(text, "Enter");
        expect(field.getValues()).toEqual(["9"]);
    });
});

describe("fixed tokens", () => {
    /** @param {string} name @returns {HTMLElement} */
    const fixed = (name) => {
        const chip = document.createElement("span");
        chip.className = "token-field-token";
        chip.innerHTML = `<span class="token-field-label">${name}</span><button type="button" class="token-field-remove">×</button>`;
        return chip;
    };

    it("sit before the values, and neither post nor fall to Backspace or their own remove button", () => {
        const rule = fixed("Rule tag");
        const onRemove = vi.fn();
        rule.querySelector("button")?.addEventListener("click", onRemove);
        const {field, host, text, hidden} = mount({values: ["a"], fixedTokens: [rule], placeholder: "Add"});

        expect(chips(host)).toEqual(["Rule tag", "a"]);
        expect(hidden.value).toBe("a");
        expect(text.placeholder).toBe("");
        press(text, "Backspace");
        press(text, "Backspace");
        expect(field.getValues()).toEqual([]);
        expect(chips(host)).toEqual(["Rule tag"]);

        /** @type {HTMLElement} */ (rule.querySelector("button")).click();
        expect(onRemove).toHaveBeenCalledTimes(1);
        expect(chips(host)).toEqual(["Rule tag"]);
    });
});

describe("keepPlaceholder", () => {
    it("keeps the placeholder while the field holds tokens", () => {
        const kept = mount({values: ["a"], placeholder: "Search", keepPlaceholder: true});
        expect(kept.text.placeholder).toBe("Search");
        const dropped = mount({values: ["a"], placeholder: "Search"});
        expect(dropped.text.placeholder).toBe("");
    });
});

describe("the text input's id", () => {
    it("lets a label name the text input", () => {
        document.body.innerHTML = '<label for="opt-langs-input">Languages</label><div id="opt-langs"></div>';
        createTokenField(/** @type {HTMLElement} */ (document.getElementById("opt-langs")), {inputId: "opt-langs-input"});

        const label = /** @type {HTMLLabelElement} */ (document.querySelector("label"));
        expect(label.control).toBe(document.querySelector("#opt-langs .token-field-text"));
    });
});

describe("normalize", () => {
    it("lowercases a value and drops a leading dot as it becomes a token, and merges what then repeats", () => {
        const {field, text} = mount({normalize: {lowercase: true, dropLeading: "."}, values: [".MKV", "@Video"]});
        expect(field.getValues()).toEqual(["mkv", "@video"]);

        type(text, "..Mp4");
        press(text, "Enter");
        type(text, ".@AUDIO");
        press(text, ",");
        type(text, ".mkv");
        press(text, "Enter");
        type(text, ".");
        press(text, "Enter");

        expect(field.getValues()).toEqual(["mkv", "@video", "mp4", "@audio"]);
        field.setValues([".AVI", "avi"]);
        expect(field.getValues()).toEqual(["avi"]);
    });

    it("leaves a value as typed without the option", () => {
        const {field, text} = mount();
        type(text, ".MKV");
        press(text, "Enter");
        expect(field.getValues()).toEqual([".MKV"]);
    });
});

describe("separator", () => {
    it("joins the hidden input's values with the separator given", () => {
        const {hidden, field} = mount({values: ["@audio", "@video"], separator: ", "});
        expect(hidden.value).toBe("@audio, @video");
        field.setValues(["mkv"]);
        expect(hidden.value).toBe("mkv");
    });
});

describe("a field destroyed before its catalog lands", () => {
    it("draws nothing when the catalog arrives", async () => {
        /** @type {(value: unknown) => void} */
        let release = () => {};
        fetchMock.mockImplementation(() => new Promise((resolve) => {
            release = resolve;
        }));
        const loading = prefetchValueCatalogs(["language"]);
        const {field, host} = mount({catalog: "language", values: ["en"]});
        field.destroy();

        release({ok: true, json: async () => ({catalogs: {language: LANGUAGES}})});
        await loading;
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(host.childElementCount).toBe(0);
    });
});

describe("prefetch", () => {
    it("fetches the catalog of a field built with values, and names its tokens before any focus", async () => {
        const {host} = mount({catalog: "language", values: ["de"], prefetch: true});

        await vi.waitFor(() => expect(chips(host)).toEqual(["Germande"]));
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it("waits for the first focus when the field is empty or the option is off", () => {
        mount({catalog: "language", prefetch: true});
        mount({catalog: "language", values: ["de"]}, "other");

        expect(fetchMock).not.toHaveBeenCalled();
    });
});

/** @param {HTMLInputElement} text @param {string} value */
function paste(text, value) {
    const event = new Event("paste", {bubbles: true, cancelable: true});
    Object.assign(event, {clipboardData: {getData: () => value}});
    text.dispatchEvent(event);
    return event;
}

describe("pasted token values", () => {
    it("makes a token from a single pasted value", () => {
        const {field, text} = mount();
        expect(paste(text, "nf").defaultPrevented).toBe(true);
        expect(field.getValues()).toEqual(["nf"]);
        expect(text.value).toBe("");
    });

    it("keeps unknown and ambiguous menu names in the input", async () => {
        const {field, text} = mount({freeText: false, source: {entries: [
            {value: "1", label: "Anime"}, {value: "2", label: "Same"}, {value: "3", label: "Same"},
        ], library: null}});
        expect(paste(text, "anime, Unknown, Same").defaultPrevented).toBe(true);
        await vi.waitFor(() => expect(field.getValues()).toEqual(["1"]));
        expect(text.value).toBe("Unknown, Same");
    });

    it("keeps a menu name that only matches part of an option", async () => {
        const {field, text} = mount({freeText: false, source: {entries: [{value: "1", label: "Anime"}], library: null}});
        paste(text, "Ani");
        await vi.waitFor(() => expect(text.value).toBe("Ani"));
        expect(field.getValues()).toEqual([]);
    });

    it("keeps the last pasted value in a single-value field even if it is already selected", () => {
        const {field, text} = mount({values: ["b"], maxValues: 1});
        paste(text, "a, b");
        expect(field.getValues()).toEqual(["b"]);
    });

    it("normalizes every pasted value and drops duplicates", () => {
        const {field, text} = mount({normalize: {lowercase: true, dropLeading: "."}});
        paste(text, ".MKV, ..MP4, mkv");
        expect(field.getValues()).toEqual(["mkv", "mp4"]);
        paste(text, ".AVI");
        expect(field.getValues()).toEqual(["mkv", "mp4", "avi"]);
    });

    it("round trips catalog names to ids in a free-text field", async () => {
        const {field, text} = mount({source: {entries: [{value: "7", label: "Sonarr"}], library: null, hideValues: true}});
        paste(text, "Sonarr");
        await vi.waitFor(() => expect(field.getValues()).toEqual(["7"]));
    });

    it("keeps a failed library lookup visible", async () => {
        const {field, text} = mount({freeText: false, library: () => Promise.reject(new Error("Unavailable"))});
        paste(text, "Anime");
        await vi.waitFor(() => expect(text.value).toBe("Anime"));
        expect(field.getValues()).toEqual([]);
    });

    it("does not lose text typed while a menu lookup is pending", async () => {
        /** @type {(result: {items: {value: string, label: string}[]}) => void} */
        let finish = () => {};
        const {field, text} = mount({freeText: false, library: () => new Promise((resolve) => { finish = resolve; })});
        paste(text, "Anime, Missing");
        text.value = "typing";
        text.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.waitFor(() => {
            finish({items: [{value: "7", label: "Anime"}]});
            expect(field.getValues()).toEqual(["7"]);
        });
        expect(text.value).toBe("typing, Missing");
    });

    it("ignores a menu lookup after the field is destroyed", async () => {
        /** @type {(result: {items: {value: string, label: string}[]}) => void} */
        let finish = () => {};
        const onChange = vi.fn();
        const library = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        const {field, text, host} = mount({freeText: false, onChange, library});
        paste(text, "Anime");
        await vi.waitFor(() => expect(library).toHaveBeenCalled());
        field.destroy();
        finish({items: [{value: "7", label: "Anime"}]});
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(host.childElementCount).toBe(0);
        expect(onChange).not.toHaveBeenCalled();
    });

    it("keeps consecutive menu pastes in clipboard order", async () => {
        const {field, text} = mount({freeText: false, source: {entries: [
            {value: "1", label: "Anime"}, {value: "2", label: "Kids"},
        ], library: null}});
        paste(text, "Anime");
        paste(text, "Kids");
        await vi.waitFor(() => expect(field.getValues()).toEqual(["1", "2"]));
    });

    it("preserves a mouse selection across editable token labels", () => {
        const {host, field} = mount({values: ["a", "b"], editable: true});
        document.getSelection()?.removeAllRanges();
        const range = document.createRange();
        range.selectNodeContents(host);
        document.getSelection()?.addRange(range);
        /** @type {HTMLElement} */ (host.querySelector(".token-field-label")).click();
        expect(host.querySelector(".token-field-edit")).toBeNull();
        expect(field.getValues()).toEqual(["a", "b"]);
        document.getSelection()?.removeAllRanges();
    });

    it("still makes two free-text tokens from a comma list", () => {
        const {field, text} = mount();
        paste(text, "a, b");
        expect(field.getValues()).toEqual(["a", "b"]);
    });

    it("still removes a focused token on Backspace", () => {
        const {host, field} = mount({values: ["a", "b"], orderable: true});
        const second = /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-token")[1]);
        second.focus();
        press(second, "Backspace");
        expect(field.getValues()).toEqual(["a"]);
    });
});

describe("a field of row ids", () => {
    const LIBRARIES = {
        entries: [
            {value: "1", label: "Movies"}, {value: "2", label: "1984"}, {value: "1984", label: "TV"},
            {value: "5", label: "Kids"}, {value: "6", label: "kids"}, {value: "7", label: "Film, Old"},
        ],
        library: null, hideValues: true, gone: "Removed Library",
    };

    beforeEach(async () => {
        vi.spyOn(toast, "warning").mockImplementation(() => {});
        vi.stubGlobal("fetch", vi.fn(async () => ({ok: true, json: async () => ({catalogs: {library: LIBRARIES}})})));
        await prefetchValueCatalogs(["library"]);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it("reads what is typed as a name, also a name of digits alone", () => {
        const {field, text} = mount({catalog: "library"});
        text.focus();
        type(text, "1984");
        press(text, "Enter");

        expect(field.getValues()).toEqual(["2"]);
    });

    it.each(["7", "9", "KIDS", "Nowhere"])("keeps %s in the text, because it is not the name of exactly one", (typed) => {
        const {field, text} = mount({catalog: "library"});
        text.focus();
        type(text, typed);
        const menuOffersNothing = typed !== "KIDS";
        press(text, "Escape");
        text.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));

        expect(field.getValues()).toEqual([]);
        expect(text.value).toBe(typed);
        expect(field.unreadText()).toBe(typed);
        if (menuOffersNothing) {
            press(text, "Enter");
            expect(toast.warning).toHaveBeenCalledWith(`“${typed}” names nothing here, or more than one. Pick a name from the menu.`, {anchor: expect.any(HTMLElement)});
            expect(field.getValues()).toEqual([]);
        }
    });

    it("shows no id while its names load", async () => {
        clearValueCatalogCache();
        const {host} = mount({catalog: "library", values: ["1"]});
        expect(chips(host)).toEqual(["…"]);

        await prefetchValueCatalogs(["library"]);
        expect(chips(host)).toEqual(["Movies"]);
    });

    it("finds no row by its id", () => {
        const {text, menu} = mount({catalog: "library"});
        text.focus();
        type(text, "198");

        expect(rows(menu)).toEqual(["1984"]);
    });

    it("names a row that was removed, and edits a token by its name", () => {
        const {field, host} = mount({catalog: "library", values: ["1", "99"], editable: true});
        expect(chips(host)).toEqual(["Movies", "Removed Library"]);

        /** @type {HTMLElement} */ (host.querySelector(".token-field-label")).click();
        const input = /** @type {HTMLInputElement} */ (host.querySelector(".token-field-edit"));
        expect(input.value).toBe("Movies");
        input.value = "1984";
        press(input, "Enter");
        expect(field.getValues()).toEqual(["2", "99"]);
    });

    it("keeps a token whose edit names nothing, and one left as it was", () => {
        const {field, host} = mount({catalog: "library", values: ["1", "99"], editable: true});
        const edit = (index, value) => {
            /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-label")[index]).click();
            const input = /** @type {HTMLInputElement} */ (host.querySelector(".token-field-edit"));
            input.value = value ?? input.value;
            press(input, "Enter");
        };
        edit(1);
        expect(toast.warning).not.toHaveBeenCalled();
        edit(0, "7");

        expect(field.getValues()).toEqual(["1", "99"]);
        expect(toast.warning).toHaveBeenCalledTimes(1);
    });

    it("pastes names, also one with a comma, and keeps the rest in the text", async () => {
        const {field, text} = mount({catalog: "library"});
        const paste = (data) => {
            const event = new Event("paste", {bubbles: true, cancelable: true});
            Object.assign(event, {clipboardData: {getData: () => data}});
            text.dispatchEvent(event);
        };
        paste("Film, Old");
        await vi.waitFor(() => expect(field.getValues()).toEqual(["7"]));
        paste("movies, 5");
        await vi.waitFor(() => expect(field.getValues()).toEqual(["7", "1"]));
        expect(text.value).toBe("5");
    });

    it("names an entry that is not offered and leaves it out of the menu", async () => {
        clearValueCatalogCache();
        vi.stubGlobal("fetch", vi.fn(async () => ({ok: true, json: async () => ({catalogs: {connection: {
            entries: [{value: "1", label: "Sonarr"}, {value: "2", label: "Old Radarr", offered: false}], library: null, hideValues: true, gone: "Removed Connection",
        }}})})));
        await prefetchValueCatalogs(["connection"]);
        const {host, text, menu} = mount({catalog: "connection", values: ["2", "3"]});

        expect(chips(host)).toEqual(["Old Radarr", "Removed Connection"]);
        text.focus();
        expect(rows(menu)).toEqual(["Sonarr"]);
    });
});
