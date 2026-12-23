import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Audio menu of Edit Subtitles stands on a row of its own below the video, outside the black box,
 * and the video and the row share the height the video's place has without the menu, so the cues keep
 * their room. The menu is as tall as the small buttons below it.
 */

/** @param {string} file @param {string} selector @param {string} [container] the @container the rule stands in */
function declared(file, selector, container = "") {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(`web/assets/css/app/${file}`, "utf8")).walkRules((rule) => {
        const within = rule.parent?.type === "atrule" ? rule.parent.params : "";
        if (rule.selectors.includes(selector) && within === container) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });

    return values;
}

describe("the Audio menu below the video of a step", () => {
    it("leaves the black to the video's box and takes the panel's own ground", () => {
        expect(declared("subtitle-step.css", ".sm-step-screen").background).toBe("var(--black)");
        expect(declared("subtitle-step.css", ".sm-audio").background).toBeUndefined();
        const place = declared("subtitle-step-layout.css", ".sm-vl-slot");
        expect([place.background, place.overflow]).toEqual([undefined, undefined]);
    });

    it("takes its height from the video's place, which keeps its size", () => {
        expect(declared("subtitle-step-layout.css", ".sm-vl-slot")["aspect-ratio"]).toBe("16 / 9");
        expect(declared("subtitle-step.css", ".sm-step-screen")).toMatchObject({flex: "1 1 auto", "min-height": "0"});
        expect(declared("subtitle-step.css", ".sm-audio").flex).toBe("0 0 auto");
    });

    it("hides what scrolls under it in Small, where the video stays in view", () => {
        const small = '.sm-vl[data-video-size="small"] .sm-vl-slot';
        expect(declared("subtitle-step-layout.css", small, "sm-vl (width >= 900px)").background).toBe("var(--bg-surface)");
    });

    it("holds a picture taller than 4:3 to half of the column in Small, its Audio row included, so the buttons under it stay in reach", () => {
        const tall = '.sm-vl[data-video-size="small"] .sm-step-player[data-tall]';
        expect(declared("subtitle-step-layout.css", tall, "sm-vl (width >= 900px)")).toEqual({"max-height": "50cqh"});
    });

    it("is as tall as the small buttons, in their text size", () => {
        expect(declared("combobox.css", ".combobox--xs")).toMatchObject({"--ctl-height": "var(--ctl-height-xs)", "--ctl-font-size": "var(--text-caption)"});
        expect(declared("buttons.css", ".btn--xs")).toMatchObject({height: "var(--ctl-height-xs)", "font-size": "var(--text-caption)"});
    });

    it("rounds the corners of the video's box and of Convert's sample, which are square in Small at the column's edges", () => {
        const small = declared("subtitle-step-layout.css", '.sm-vl[data-video-size="small"] .sm-vl-slot', "sm-vl (width >= 900px)");
        expect([declared("subtitle-step-layout.css", ".sm-vl")["--sm-vl-radius"], small["--sm-vl-radius"]]).toEqual(["var(--radius-lg)", "0"]);
        expect(declared("subtitle-step.css", ".sm-step-screen")["border-radius"]).toBe("var(--sm-vl-radius)");
        expect(declared("subtitle-step-convert.css", ".sm-cv-frame")["border-radius"]).toBe("var(--sm-vl-radius)");
    });

    it("lines up with the buttons below it in Small", () => {
        const column = "sm-vl (width >= 900px)";
        const buttons = declared("subtitle-step-layout.css", '.sm-vl[data-video-size="small"] .sm-vl-controls', column);
        const row = declared("subtitle-step-layout.css", '.sm-vl[data-video-size="small"] .sm-audio', column);
        expect(buttons.padding).toBe(`var(--space-4) ${row["padding-inline"]}`);
    });

    it("never scrolls around a player, whose scroll bar would narrow the picture, only within the question whether to convert", () => {
        expect(declared("subtitle-step.css", ".sm-step-screen").overflow).toBe("hidden");
        expect(declared("subtitle-step.css", ".sm-step-screen > .preview-consent")).toMatchObject({"max-height": "100%", overflow: "auto"});
    });

    it("goes with the video when a sentence takes the video's place", () => {
        expect(declared("subtitle-step.css", ".sm-step-player[data-refused] > .sm-audio").display).toBe("none");
        expect(declared("subtitle-step.css", ".sm-step-player[data-refused] > .sm-step-screen > :not(.sm-step-player-refusal)").display).toBe("none");
    });
});
