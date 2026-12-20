import {readFileSync} from "node:fs";
import postcss from "postcss";
import {expect, it} from "vitest";

/**
 * Edit Cues marks where the video is in three places: the line on the waveform, the number of the cue
 * being spoken, and that cue's box. All three take the one playhead color, which is the blue and never
 * the red of an error, because the same rows carry warnings about the cues themselves.
 */
it("draws the playhead and the marks of the cue being spoken in the playhead color", () => {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync("web/assets/css/app/subtitle-step.css", "utf8")).walkRules((rule) => rule.walkDecls((decl) => {
        values[`${rule.selector} ${decl.prop}`] = decl.value;
    }));

    expect(values[".sm-wave-playhead border-left"]).toBe("2px solid var(--playhead)");
    expect(values[".sm-wave-cue.is-playing box-shadow"]).toBe("inset 0 -3px 0 var(--playhead)");
    expect(values[".sm-edit-table tr.is-playing .sm-edit-play background"]).toBe("var(--playhead)");
    expect(values[".sm-edit-table tr.is-playing .sm-edit-play color"]).toBe("var(--playhead-content)");
    expect(readFileSync("web/assets/css/app/tokens.css", "utf8")).toContain("--playhead: var(--info);");
});
