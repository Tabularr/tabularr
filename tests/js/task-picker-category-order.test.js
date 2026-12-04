import {describe, expect, it} from "vitest";
import {orderedTaskCategories} from "app/task-picker";

/**
 * The task picker lists its categories in the order the catalog's `category_rank` gives, so
 * Connections comes right after Manage, and a category no rank names comes last by name.
 *
 * Mirrors: web/assets/js/app/task-picker.js, src/Tasks/Execution/TaskCategories.php
 */
describe("orderedTaskCategories", () => {
    const defs = [
        {category: "subtitles", category_rank: 13},
        {category: "connections", category_rank: 9},
        {category: "manage", category_rank: 8},
        {category: "audio", category_rank: 0},
        {category: "metadata", category_rank: 10},
        {category: "zebra"},
        {category: "custom"},
    ];

    it("puts Connections right after Manage, and the rest in their ranks", () => {
        expect(orderedTaskCategories(defs.map((d) => d.category), defs)).toEqual(["audio", "manage", "connections", "metadata", "subtitles", "custom", "zebra"]);
    });

    it("lists each category once", () => {
        expect(orderedTaskCategories(["manage", "manage", "connections"], defs)).toEqual(["manage", "connections"]);
    });
});
