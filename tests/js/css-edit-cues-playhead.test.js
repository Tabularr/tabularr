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

/**
 * A mark that changes the size of anything has the browser lay out the whole table again, which takes
 * a tenth of a second in a file of 10,000 cues, at the start and the end of every cue.
 */
it("marks the cue being spoken with colors alone, which lays out no row again", () => {
    /** @type {string[]} */
    const used = [];
    for (const sheet of ["subtitle-step", "subtitle-preview"]) {
        postcss.parse(readFileSync(`web/assets/css/app/${sheet}.css`, "utf8")).walkRules(/tr\.is-playing/, (rule) => rule.walkDecls((decl) => {
            used.push(decl.prop);
        }));
    }

    expect([...new Set(used)].sort()).toEqual(["background", "color"]);
});

/**
 * The other lists that mark the cue a video plays take the same blue, because their teal is a
 * selection as well: the preview panel of Edit Subtitles, and the lines of Sync to Audio.
 */
it("marks the cue a video plays in the playhead color in every list of cues", () => {
    /** @type {Record<string, string>} */
    const values = {};
    for (const sheet of ["subtitle-preview", "subtitle-step-sync"]) {
        postcss.parse(readFileSync(`web/assets/css/app/${sheet}.css`, "utf8")).walkRules(/is-playing|is-located/, (rule) => rule.walkDecls((decl) => {
            values[`${rule.selector} ${decl.prop}`] = decl.value;
        }));
    }

    expect(values).toEqual({
        ".sp-cues tr.is-playing td background": "var(--playhead-bg)",
        ".sp-cues tr.is-playing td:first-child background": "var(--playhead)",
        ".sp-cues tr.is-playing td:first-child color": "var(--playhead-content)",
        ".sm-sync-row.is-located > td background": "var(--playhead-bg)",
    });
});
