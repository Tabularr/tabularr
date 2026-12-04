/**
 * The Description field of the column, filter, and style preset builders, and the line a preset menu
 * shows under a preset's name.
 */
import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {
    builderDescription,
    builderDescriptionIsDirty,
    copiedDescriptionFields,
    descriptionFields,
    markBuilderDescriptionSaved,
    presetDescription,
    presetDescriptionShown,
    showBuilderDescription,
    withPresetDescription,
} from "app/preset-description";
import {presetOptions} from "app/preset-lists";

describe.each(["column", "filter", "style"])("the %s builder's Description field", (builder) => {
    beforeEach(() => {
        document.body.innerHTML = `<input id="${builder}-builder-description">`;
    });

    const field = () => /** @type {HTMLInputElement} */ (document.getElementById(`${builder}-builder-description`));

    it("shows a saved preset's description as no edit, and an edit of it as one", () => {
        showBuilderDescription(builder, "Shows the audio.");
        expect(field().value).toBe("Shows the audio.");
        expect(builderDescriptionIsDirty(builder)).toBe(false);

        field().value = "  Shows the audio of every file. ";
        expect(builderDescription(builder)).toBe("Shows the audio of every file.");
        expect(builderDescriptionIsDirty(builder)).toBe(true);
        expect(descriptionFields(builder)).toEqual({description: "Shows the audio of every file."});

        markBuilderDescriptionSaved(builder, "Shows the audio of every file.");
        expect(builderDescriptionIsDirty(builder)).toBe(false);
    });

    it("shows a draft's description, such as a template's, as an edit nothing holds yet", () => {
        showBuilderDescription(builder, "From the template.", {saved: false});
        expect(field().value).toBe("From the template.");
        expect(builderDescriptionIsDirty(builder)).toBe(true);
    });

    it("sends an empty field as an empty description, which clears the stored one", () => {
        showBuilderDescription(builder, "Old words.");
        field().value = "";
        expect(descriptionFields(builder)).toEqual({description: ""});
    });
});

describe("a page without the field", () => {
    it("sends nothing, which keeps the stored description, and has no edit", () => {
        document.body.innerHTML = "";
        expect(descriptionFields("style")).toEqual({});
        expect(builderDescriptionIsDirty("style")).toBe(false);
    });
});

describe("the line a preset menu shows under a preset's name", () => {
    it("is the preset's description, and none for a preset without one", () => {
        expect(withPresetDescription({value: "1", label: "Audio"}, {description: " Shows the audio. "})).toEqual({value: "1", label: "Audio", description: "Shows the audio.", presetDescription: "menu"});
        expect(withPresetDescription({value: "2", label: "Bare"}, {description: ""})).toEqual({value: "2", label: "Bare"});
        expect(withPresetDescription({value: "3", label: "Old"}, {})).toEqual({value: "3", label: "Old"});
        expect(presetDescription({description: 7})).toBe("");
    });

    it("is in every builder's list of presets, marked as a builder's", () => {
        expect(presetOptions([{id: "1", name: "Audio", description: "Shows the audio."}, {id: "2", name: "Bare", description: ""}]))
            .toEqual([{value: "1", label: "Audio", description: "Shows the audio.", presetDescription: "builder"}, {value: "2", label: "Bare"}]);
    });

    it("marks the Style, Columns, and Filters menus of the Media page apart from every other menu", () => {
        expect(withPresetDescription({value: "1", label: "Audio"}, {description: "Shows the audio."}, {toolbar: true}))
            .toEqual({value: "1", label: "Audio", description: "Shows the audio.", presetDescription: "toolbar"});
    });
});

describe("whether a preset menu draws a preset's description under its name", () => {
    afterEach(() => {
        delete window.mediaUiBootstrap.presetMenuDescriptions;
    });

    it("hides it in the Media page's menus and the builders' menus, and shows it elsewhere on Automatic, the default", () => {
        window.mediaUiBootstrap = window.mediaUiBootstrap || {};
        delete window.mediaUiBootstrap.presetMenuDescriptions;
        expect(presetDescriptionShown("toolbar")).toBe(false);
        expect(presetDescriptionShown("builder")).toBe(false);
        expect(presetDescriptionShown("menu")).toBe(true);
        window.mediaUiBootstrap.presetMenuDescriptions = "automatic";
        expect(presetDescriptionShown("toolbar")).toBe(false);
        expect(presetDescriptionShown("builder")).toBe(false);
        expect(presetDescriptionShown("menu")).toBe(true);
    });

    it("shows it everywhere on Show and nowhere on Hide", () => {
        window.mediaUiBootstrap = window.mediaUiBootstrap || {};
        window.mediaUiBootstrap.presetMenuDescriptions = "show";
        expect([presetDescriptionShown("toolbar"), presetDescriptionShown("builder"), presetDescriptionShown("menu")]).toEqual([true, true, true]);
        window.mediaUiBootstrap.presetMenuDescriptions = "hide";
        expect([presetDescriptionShown("toolbar"), presetDescriptionShown("builder"), presetDescriptionShown("menu")]).toEqual([false, false, false]);
    });

    it("always shows a description that is no preset's", () => {
        window.mediaUiBootstrap = window.mediaUiBootstrap || {};
        window.mediaUiBootstrap.presetMenuDescriptions = "hide";
        expect(presetDescriptionShown(undefined)).toBe(true);
    });
});

describe("what the save of a copy sends of the description it came with", () => {
    it("takes the copy's own, then the website's entry, then its source's", () => {
        expect(copiedDescriptionFields({description: "The template's.", entry: {description: "x"}})).toEqual({description: "The template's."});
        expect(copiedDescriptionFields({description: "", entry: {description: "The website's."}, source: {description: "y"}})).toEqual({description: "The website's."});
        expect(copiedDescriptionFields({source: {description: " The file's source. "}})).toEqual({description: "The file's source."});
        expect(copiedDescriptionFields({name: "None"})).toEqual({});
        expect(copiedDescriptionFields(null)).toEqual({});
    });
});
