import {describe, expect, it} from "vitest";
import {BUILT_IN_GROUP, presetMenuOption} from "app/task-preset-menu";
import {iconClasses} from "app/icons";

describe("task preset menu option", () => {
    it("is a saved preset's name, with its description when it has one", () => {
        expect(presetMenuOption({id: 7, preset_name: "Nightly", description: " "})).toEqual({value: "7", label: "Nightly"});
        expect(presetMenuOption({id: 7, preset_name: "Nightly", description: " Runs at night. "}, "Nightly (Scan)"))
            .toEqual({value: "7", label: "Nightly (Scan)", description: "Runs at night.", presetDescription: "menu"});
    });

    it("gives a built-in preset the lock and the Built-in group, as the server does", () => {
        expect(presetMenuOption({id: 4, preset_name: "Standard", description: "Repairs only.", is_built_in: true})).toEqual({
            value: "4",
            label: "Standard",
            description: "Repairs only.",
            presetDescription: "menu",
            group: BUILT_IN_GROUP,
            icon: iconClasses("locked"),
            iconTitle: "Built-in preset",
        });
        expect(BUILT_IN_GROUP).toBe("Built-in");
    });

    it("groups a preset under its task in a menu of more than one task, and a built-in keeps its lock", () => {
        expect(presetMenuOption({id: 7, preset_name: "Nightly"}, "Nightly", "Library Scan"))
            .toEqual({value: "7", label: "Nightly", group: "Library Scan"});
        expect(presetMenuOption({id: 4, preset_name: "Standard", is_built_in: true}, "Standard", "Fix Subtitle Files")).toEqual({
            value: "4",
            label: "Standard",
            group: "Fix Subtitle Files",
            icon: iconClasses("locked"),
            iconTitle: "Built-in preset",
        });
    });
});
