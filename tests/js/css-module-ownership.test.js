import {describe, expect, it} from "vitest";
import {
    STRICT_MODULES,
    validateModuleContract,
    validateRepository,
} from "../../tools/css-module-contract.mjs";

const noFamilies = [];
const noStrictModules = {};

describe("CSS module ownership", () => {
    it("keeps the repository inside the module contract", () => {
        expect(validateRepository(process.cwd())).toEqual([]);
    });

    it("rejects duplicate selectors in the same cascade context", () => {
        const errors = validateModuleContract({
            sourceEntries: [
                ["first.css", ".duplicate { color: red; }"],
                ["second.css", ".duplicate { color: blue; }"],
            ],
            ownershipFamilies: noFamilies,
            strictModules: noStrictModules,
        });

        expect(errors).toEqual([
            "duplicate selector context ::.duplicate: first.css:1, second.css:1",
        ]);
    });

    it("allows the same selector in different responsive contexts", () => {
        const errors = validateModuleContract({
            sourceEntries: [
                ["first.css", ".responsive { display: block; }"],
                ["second.css", "@media (width <= 800px) { .responsive { display: none; } }"],
            ],
            ownershipFamilies: noFamilies,
            strictModules: noStrictModules,
        });

        expect(errors).toEqual([]);
    });

    it("rejects substantial copied declaration blocks across modules", () => {
        const block = [
            "display: flex",
            "align-items: center",
            "justify-content: center",
            "position: fixed",
            "inset: 0",
            "overflow: hidden",
            "width: 100%",
            "height: 100%",
        ].join(";");
        const errors = validateModuleContract({
            sourceEntries: [
                ["first.css", `.first { ${block}; }`],
                ["second.css", `.second { ${block}; }`],
            ],
            ownershipFamilies: noFamilies,
            strictModules: noStrictModules,
        });

        expect(errors[0]).toContain("application CSS: duplicate declaration block");
    });

    it("uses the lower duplicate threshold inside a split ownership family", () => {
        const block = "display: flex; align-items: center; gap: 1rem; min-width: 0;";
        const errors = validateModuleContract({
            sourceEntries: [
                ["shell.css", `.shell { ${block} }`],
                ["feature.css", `.feature { ${block} }`],
            ],
            ownershipFamilies: [["shell.css", "feature.css"]],
            strictModules: noStrictModules,
        });

        expect(errors[0]).toContain("shell.css, feature.css: duplicate declaration block");
    });

    it("rejects selectors outside a strict module namespace", () => {
        const errors = validateModuleContract({
            sourceEntries: [["combobox.css", ".unrelated-feature { display: block; }"]],
            ownershipFamilies: noFamilies,
            strictModules: STRICT_MODULES,
        });

        expect(errors).toEqual([
            "combobox.css:1: selector is outside the module's owned namespace: .unrelated-feature",
        ]);
    });

    it("rejects feature hooks embedded in a shared component", () => {
        const errors = validateModuleContract({
            sourceEntries: [[
                "combobox.css",
                ".path-actions-combo .combobox { display: inline-flex; }",
            ]],
            ownershipFamilies: noFamilies,
            strictModules: STRICT_MODULES,
        });

        expect(errors).toEqual([
            "combobox.css:1: selector references a feature-owned hook: .path-actions-combo .combobox",
        ]);
    });
});
