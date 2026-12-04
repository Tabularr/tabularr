/**
 * Which presets each list shows.
 *
 * Mirrors: web/assets/js/app/preset-lists.js
 */

import {describe, expect, it} from "vitest";
import {isHiddenPreset, presetOptions, shownPresetsFirst, toolbarPresets} from "app/preset-lists";

const PRESETS = [
    {id: "1", name: "Wide", is_hidden: false},
    {id: "2", name: "Archive", is_hidden: true},
    {id: "3", name: "Basic"},
    {id: "4", name: "Zoo", is_hidden: true},
];

describe("preset lists", () => {
    it("reads the flag, and a preset without one is shown", () => {
        expect(PRESETS.map(isHiddenPreset)).toEqual([false, true, false, true]);
        expect(isHiddenPreset(null)).toBe(false);
    });

    it("leaves hidden presets off a toolbar menu, except the ones the table is showing", () => {
        expect(toolbarPresets(PRESETS, []).map((p) => p.id)).toEqual(["3", "1"]);
        expect(toolbarPresets(PRESETS, ["4"]).map((p) => p.id)).toEqual(["3", "1", "4"]);
        expect(toolbarPresets(PRESETS, ["__all__"]).map((p) => p.id)).toEqual(["3", "1"]);
    });

    it("lists hidden presets last under their heading where they are kept", () => {
        expect(presetOptions([{id: "", name: "Unsaved"}, ...PRESETS])).toEqual([
            {value: "3", label: "Basic"},
            {value: "1", label: "Wide"},
            {value: "2", label: "Archive", group: "Hidden"},
            {value: "4", label: "Zoo", group: "Hidden"},
        ]);
    });

    it("labels each option as the caller asks", () => {
        expect(presetOptions([PRESETS[0]], (p) => p.name + " (Default)")).toEqual([{value: "1", label: "Wide (Default)"}]);
    });

    it("puts shown presets first without reordering either half or the list it was given", () => {
        const before = PRESETS.map((p) => p.id);
        expect(shownPresetsFirst(PRESETS).map((p) => p.id)).toEqual(["1", "3", "2", "4"]);
        expect(PRESETS.map((p) => p.id)).toEqual(before);
    });
});
