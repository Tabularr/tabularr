import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The video player's window takes the size fitViewerToPicture() in app/preview-modals sets, so on a large screen it
 * grows past the viewer's 1200 px and its player is as tall as the picture, with no band of the
 * player's 50vh below a picture shorter than that. In full screen the browser sizes the player.
 * The Edit Subtitles preview and the subtitle steps' player keep their own rules.
 */
const sheet = path.resolve("web/assets/css/app/preview.css");

/** The declarations of the rule with exactly this selector. */
function declared(selector) {
    const values = {};
    postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the video player's window", () => {
    it("takes the width the fit sets and no fixed largest width", () => {
        expect(declared(".preview-modal-dialog--video")).toEqual({width: "var(--viewer-width, 92vw)", "max-width": "none"});
    });

    it("gives the player outside full screen the picture's height and no height of its own", () => {
        expect(declared(".preview-modal-dialog--video .preview-shaka-host:not(:fullscreen)")).toEqual({
            height: "var(--viewer-picture-height, auto)",
            "min-height": "0",
            "max-height": "none",
        });
        expect(declared(".preview-modal-dialog--video .preview-shaka-host:not(:fullscreen) video")).toEqual({"max-height": "none"});
    });

    it("has a player that moved to the Picture-in-Picture window fill that window", () => {
        expect(declared(".preview-shaka-host.shaka-video-container.pip-mode")).toEqual({height: "100dvh", "min-height": "0", "max-height": "none"});
        expect(declared(".preview-shaka-host.pip-mode video")).toEqual({"max-height": "none"});
        expect(declared(".preview-pip-window")).toMatchObject({margin: "0", overflow: "hidden"});
    });
});
