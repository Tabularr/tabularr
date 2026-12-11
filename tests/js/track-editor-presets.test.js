import {afterEach, describe, expect, it, vi} from "vitest";
import {createComboBox} from "app/combobox";
import {installPresetOrdering} from "app/track-editor-presets";

afterEach(() => {
    document.body.innerHTML = "";
});

describe("Edit Tracks preset precedence", () => {
    it("persists the order produced by dragging preset chips", () => {
        document.body.innerHTML = `
            <div id="et-preset-combo"></div>
            <ol id="et-active-presets" data-preset-labels='{"1":"First","2":"Second"}'></ol>`;
        createComboBox({
            container: document.getElementById("et-preset-combo"),
            registryId: "et-preset-combo",
            options: [
                {value: "1", label: "First"},
                {value: "2", label: "Second"},
            ],
            selectedValue: ["1", "2"],
            multiSelect: true,
        });
        const onOrderChanged = vi.fn();
        installPresetOrdering(onOrderChanged);
        const items = Array.from(document.querySelectorAll(".et-active-presets__item"));

        items[1].dispatchEvent(new Event("dragstart", {bubbles: true}));
        items[0].dispatchEvent(new Event("drop", {bubbles: true, cancelable: true}));

        expect(Array.from(document.querySelectorAll(".et-active-presets__item"), (item) => item.getAttribute("data-preset-id")))
            .toEqual(["2", "1"]);
        expect(onOrderChanged).toHaveBeenCalledOnce();
    });
});

describe("adopting a preset saved by the builder", () => {
    /** The editor's Apply-presets picker, as the server renders it. */
    function mountEditor(selected = []) {
        document.body.innerHTML = `
            <div id="et-preset-combo"></div>
            <ol id="et-active-presets" data-preset-labels='{"1":"Alpha"}'></ol>`;
        const combo = createComboBox({
            container: document.getElementById("et-preset-combo"),
            registryId: "et-preset-combo",
            options: [{value: "0", label: "No presets"}, {value: "1", label: "Alpha"}],
            selectedValue: selected,
            multiSelect: true,
        });
        installPresetOrdering(() => {});
        return combo;
    }

    const save = (presetId, presetName) => document.dispatchEvent(
        new CustomEvent("track-preset-saved", {detail: {preset_id: presetId, preset_name: presetName}}),
    );

    it("offers a preset saved while the dialog stayed open", () => {
        const combo = mountEditor();

        save(42, "Zulu");

        // Listed and selectable without reopening Edit Tracks, with the "No
        // presets" entry still pinned on top and the rest in name order.
        expect(combo.getOptions()).toEqual([
            {value: "0", label: "No presets"},
            {value: "1", label: "Alpha"},
            {value: "42", label: "Zulu"},
        ]);
    });

    it("shows the description a save stored, and drops one the save cleared", () => {
        const combo = mountEditor();
        const saveWith = (description) => document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: 1, preset_name: "Alpha", description}}));

        saveWith("Forced subtitles first.");
        expect(combo.getOptions().find((option) => option.value === "1")).toMatchObject({description: "Forced subtitles first."});

        save(1, "Alpha");
        expect(combo.getOptions().find((option) => option.value === "1")?.description).toBe("Forced subtitles first.");

        saveWith("");
        expect(combo.getOptions().find((option) => option.value === "1")?.description).toBe("");
        expect(document.querySelector('#et-preset-combo .combobox-option[data-value="1"] .menu-item-description')).toBeNull();
    });

    it("keeps the list in name order rather than appending", () => {
        const combo = mountEditor();

        save(42, "Aardvark");

        expect(combo.getOptions().map((option) => option.label)).toEqual(["No presets", "Aardvark", "Alpha"]);
    });

    it("names the new preset's chip instead of showing its id", () => {
        const combo = mountEditor();
        save(42, "Zulu");

        combo.setValue(["42"]);

        expect(document.querySelector(".et-active-presets__name").textContent).toBe("Zulu");
    });

    it("relabels on rename instead of listing the preset twice", () => {
        const combo = mountEditor(["1"]);

        save(1, "Alpha renamed");

        expect(combo.getOptions()).toEqual([
            {value: "0", label: "No presets"},
            {value: "1", label: "Alpha renamed"},
        ]);
        // A rename is not a selection change: what was applied stays applied,
        // now under its new name.
        expect(combo.getValue()).toEqual(["1"]);
        expect(document.querySelector(".et-active-presets__name").textContent).toBe("Alpha renamed");
    });

    it("does not select the saved preset — saving is not applying", () => {
        const combo = mountEditor();

        save(42, "Zulu");

        expect(combo.getValue()).toEqual([]);
        expect(document.querySelectorAll(".et-active-presets__item")).toHaveLength(0);
    });
});
