import {describe, expect, it} from "vitest";
import {ICON_GLYPHS, ICONS, iconClasses, iconGlyph, iconHtml} from "app/icons";

/**
 * The generated module's *shape*. That it matches the PHP enum is gated on the PHP side by
 * IconCatalogConsistencyTest, which regenerates this file and byte-compares. There is no
 * point re-asserting the mapping here from a second hand-written copy of it.
 */
describe("icons catalog", () => {
    it("exposes the same keys in both maps", () => {
        expect(Object.keys(ICON_GLYPHS)).toEqual(Object.keys(ICONS));
    });

    it("is frozen, so a consumer cannot mutate the shared vocabulary", () => {
        expect(Object.isFrozen(ICONS)).toBe(true);
        expect(Object.isFrozen(ICON_GLYPHS)).toBe(true);
    });

    it("pairs each glyph with the style prefix in its class string", () => {
        // The style family is part of an icon's identity, not a constant. A few icons are
        // deliberately drawn outlined. So this asserts the two maps agree rather than that
        // every icon is solid. `app-icon` is one the free set has no glyph for. An icon drawn as
        // another's mirror image, as Skip Forward is Skip Back's arrow, carries the class that turns
        // it, and an icon with a color of its own, such as NFO Files, ends with the class that gives it.
        for (const [key, classes] of Object.entries(ICONS)) {
            const [style, ...rest] = classes.split(" ");
            expect(style).toMatch(/^(fa-(solid|regular|brands)|app-icon)$/);
            const glyph = rest.join(" ");
            expect(glyph.startsWith(ICON_GLYPHS[key])).toBe(true);
            expect(glyph.slice(ICON_GLYPHS[key].length)).toMatch(/^( fa-flip-horizontal)?( file-icon--[a-z]+)?$/);
        }
    });

    it("returns the class string for a known key", () => {
        expect(iconClasses("view-log")).toBe("fa-solid fa-file-lines");
        expect(iconGlyph("view-log")).toBe("fa-file-lines");
    });

    it("throws on an unknown key rather than rendering a blank icon", () => {
        expect(() => iconClasses("nope")).toThrow(/Unknown icon key: nope/);
        expect(() => iconGlyph("nope")).toThrow(/Unknown icon key: nope/);
        expect(() => iconHtml("nope")).toThrow(/Unknown icon key: nope/);
    });

    it("renders decorative markup that carries aria-hidden", () => {
        expect(iconHtml("tasks")).toBe(
            '<i class="fa-solid fa-list-check" aria-hidden="true"></i>'
        );
    });

    it("appends extra classes after the catalog's own", () => {
        expect(iconHtml("tasks", "sidebar-scan-icon")).toBe(
            '<i class="fa-solid fa-list-check sidebar-scan-icon" aria-hidden="true"></i>'
        );
    });

    it("keeps meanings separable even when they share a glyph today", () => {
        expect(iconGlyph("view-log")).toBe(iconGlyph("copy-filename"));
        expect(Object.keys(ICONS)).toContain("view-log");
        expect(Object.keys(ICONS)).toContain("copy-filename");
    });
});
