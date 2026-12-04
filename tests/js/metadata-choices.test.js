import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {createComboBox} from "app/combobox";
import {initMetadataChoices, openMetadataChoices} from "app/metadata-choices";
import {toast} from "app/toast";

const page = {load: vi.fn(), close: vi.fn(), refreshDetail: vi.fn()};

beforeAll(() => {
    // The wiring is delegated to the body, so one registration serves every test.
    installActionDelegation();
    initMetadataChoices(page);
});

afterEach(() => {
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

/** @param {Record<string, unknown>} detail */
function saved(detail) {
    document.body.dispatchEvent(new CustomEvent("metadataChoicesSaved", {detail}));
}

describe("opening the dialog", () => {
    it("asks for the titles once, and for none when there is none", () => {
        openMetadataChoices([3, 4, 0, Number.NaN]);
        openMetadataChoices([]);

        expect(page.load.mock.calls).toEqual([["/partials/ctx-dialog/metadata-choices?title_ids=3%2C4"]]);
    });

    it("opens from the panel for its title", () => {
        document.body.innerHTML = '<button data-action="metadata-choices.open" data-title-id="9"></button>';

        document.querySelector('[data-action="metadata-choices.open"]').click();

        expect(page.load).toHaveBeenCalledWith("/partials/ctx-dialog/metadata-choices?title_ids=9");
    });
});

describe("Use Default for All", () => {
    it("sets every field to the default", () => {
        document.body.innerHTML = `
            <form id="metadata-choices-form"><div id="a" data-metadata-choice="first_source"></div></form>
            <button data-action="metadata-choices.use-defaults"></button>`;
        const combo = createComboBox({
            container: document.getElementById("a"),
            name: "first_source",
            options: [{value: "", label: "Use Default"}, {value: "plex", label: "Plex"}],
            selectedValue: "plex",
        });

        document.querySelector('[data-action="metadata-choices.use-defaults"]').click();

        expect(combo.getValue()).toBe("");
    });

    it("sets a choice of Yes or No to the default, and says so once", () => {
        document.body.innerHTML = `
            <form id="metadata-choices-form"><div data-metadata-choice="original_title">
                <input type="radio" name="original_title" value=""><input type="radio" name="original_title" value="yes" checked></div></form>
            <button data-action="metadata-choices.use-defaults"></button>`;
        const changed = vi.fn();
        document.getElementById("metadata-choices-form").addEventListener("change", changed);

        document.querySelector('[data-action="metadata-choices.use-defaults"]').click();
        document.querySelector('[data-action="metadata-choices.use-defaults"]').click();

        expect(/** @type {HTMLInputElement} */ (document.querySelector('input[value=""]')).checked).toBe(true);
        expect(changed).toHaveBeenCalledTimes(1);
    });
});

describe("an episode order", () => {
    /** @param {string} first */
    function fields(first) {
        document.body.innerHTML = `
            <form id="metadata-choices-form">
                <div id="first" data-metadata-choice="first_source"></div>
                <div id="order" data-metadata-choice="episode_order"></div>
            </form>`;
        const source = createComboBox({
            container: document.getElementById("first"),
            name: "first_source",
            options: ["", "servarr", "themoviedb", "thetvdb"].map((value) => ({value, label: value})),
            selectedValue: first,
        });
        const order = createComboBox({
            container: document.getElementById("order"),
            name: "episode_order",
            options: ["", "themoviedb|aired:", "themoviedb|alternate:g1", "thetvdb|aired:", "absolute"].map((value) => ({value, label: value})),
            selectedValue: "",
        });

        return {source, order};
    }

    it("puts its provider first, and the source before it back when it is taken back", () => {
        const {source, order} = fields("servarr");

        order.setValue("themoviedb|alternate:g1");
        expect(source.getValue()).toBe("themoviedb");
        order.setValue("thetvdb|aired:");
        expect(source.getValue()).toBe("thetvdb");
        order.setValue("");
        expect(source.getValue()).toBe("servarr");
    });

    it("leaves a first source a person chose after it", () => {
        const {source, order} = fields("");

        order.setValue("themoviedb|aired:");
        source.setValue("servarr");
        order.setValue("");

        expect(source.getValue()).toBe("servarr");
    });

    it("sets nothing for the orders of a selection", () => {
        const {source, order} = fields("servarr");

        order.setValue("absolute");

        expect(source.getValue()).toBe("servarr");
    });
});

describe("a save", () => {
    it("closes the dialog, says what was done, and reads the panel again", () => {
        const success = vi.spyOn(toast, "success").mockImplementation(() => {});

        saved({titleIds: [5], artwork: false, message: "Metadata choices saved.", warns: false});

        expect(page.close).toHaveBeenCalledTimes(1);
        expect(page.refreshDetail).toHaveBeenCalledTimes(1);
        expect(success).toHaveBeenCalledWith("Metadata choices saved.");
    });

    it("leaves the panel and says nothing where an episode order moved the first source", () => {
        const success = vi.spyOn(toast, "success").mockImplementation(() => {});

        saved({titleIds: [5], artwork: true, quiet: true});

        expect(page.close).not.toHaveBeenCalled();
        expect(page.refreshDetail).not.toHaveBeenCalled();
        expect(success).not.toHaveBeenCalled();
    });

    it("warns where a provider could not be asked, and leaves the page when nothing changed", () => {
        const warning = vi.spyOn(toast, "warning").mockImplementation(() => {});

        saved({titleIds: [], artwork: false, message: "TMDB could not be asked again.", warns: true});

        expect(warning).toHaveBeenCalledWith("TMDB could not be asked again.");
        expect(page.refreshDetail).not.toHaveBeenCalled();
    });

    it("fetches the titles' shown images past the browser's cache, and no other title's", async () => {
        vi.spyOn(toast, "success").mockImplementation(() => {});
        const fetched = vi.fn().mockResolvedValue({ok: true, blob: () => Promise.resolve(new Blob())});
        vi.stubGlobal("fetch", fetched);
        document.body.innerHTML = `
            <img src="/media/5/artwork?type=poster"><img src="/media/5/artwork?type=poster"><img src="/media/6/artwork?type=poster">`;

        saved({titleIds: [5], artwork: true, message: "Saved.", warns: false});
        await vi.waitFor(() => expect(fetched).toHaveBeenCalled());

        expect(fetched.mock.calls).toEqual([["/media/5/artwork?type=poster", {cache: "reload", credentials: "same-origin"}]]);
    });
});

describe("a refusal", () => {
    it("shows the answer in the footer and clears it with the next request", () => {
        document.body.innerHTML = '<form id="metadata-choices-form"></form><div data-metadata-choices-status></div>';
        const form = document.getElementById("metadata-choices-form");
        const status = document.querySelector("[data-metadata-choices-status]");

        form.dispatchEvent(new CustomEvent("htmx:responseError", {bubbles: true, detail: {elt: form, xhr: {responseText: "<div>Choose a value from the list.</div>"}}}));
        expect(status.textContent).toContain("Choose a value from the list.");

        form.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: form}}));
        expect(status.textContent).toBe("");
    });
});
