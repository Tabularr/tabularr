import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The text the player draws itself follows the width of the player, never the browser window: small enough
 * in the Small video of Edit Subtitles that a line of 42 characters stays on one line, 17.5 px in the
 * Large one, and five percent of the picture's height in a player as wide as the screen, which is the
 * size a browser gives the subtitles it draws itself in the full video player.
 */
const rules = postcss.parse(readFileSync("web/assets/css/app/preview.css", "utf8"));

/** @param {string} selector */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    rules.walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });

    return values;
}

/**
 * The size in px that a player of this width gives, in a window of this height.
 *
 * @param {number} width
 * @param {number | null} screenHeight the height of the screen, for a player in full screen
 */
function sizeAt(width, screenHeight = null) {
    const host = declared(".preview-shaka-host");
    const micro = /--text-micro:\s*([^;]+);/.exec(readFileSync("web/assets/css/app/tokens.css", "utf8"))?.[1];
    const vars = {"--text-micro": micro, ...host, ...(screenHeight === null ? {} : declared(".preview-shaka-host:fullscreen"))};
    let value = declared(".preview-subtitle-overlay")["font-size"];
    while (value.includes("var(")) {
        value = value.replace(/var\((--[\w-]+)\)/g, (_, name) => vars[name]);
    }
    const script = value
        .replace(/([\d.]+)(rem|cqi|vh)/g, (_, amount, unit) => String(Number(amount) * {rem: 16, cqi: width / 100, vh: (screenHeight ?? 0) / 100}[unit]))
        .replace(/calc/g, "").replace(/\b(max|min)\(/g, "Math.$1(");
    expect(script).toMatch(/^[\d.\s,+*()a-zM]+$/);

    return Function(`return ${script}`)();
}

describe("the size of a subtitle's text", () => {
    it("is measured against the player", () => {
        expect(declared(".preview-shaka-host").container).toBe("preview-player / inline-size");
        expect(declared(".preview-subtitle-overlay")["font-size"]).not.toMatch(/\d(vw|vh)/);
    });

    it("is about 12.5 px in Small, 17.5 px in Large, and never below the app's smallest text", () => {
        expect(sizeAt(309)).toBeCloseTo(12.5, 0);
        expect(sizeAt(520)).toBeCloseTo(17.5, 0);
        expect(sizeAt(240)).toBeCloseTo(10.9, 1);
        expect(sizeAt(120)).toBeCloseTo(10.88, 2);
    });

    it("is about five percent of a 16:9 picture's height in a wide player", () => {
        for (const width of [1200, 1766, 3280]) {
            expect(sizeAt(width) / (width * 9 / 16)).toBeCloseTo(0.05, 2);
        }
    });

    it("ends above the player's seek bar, which reaches 60 px from the bottom at every size", () => {
        expect(parseInt(declared(".preview-subtitle-overlay").bottom, 10)).toBeGreaterThanOrEqual(60);
    });

    it("is five percent of the screen in full screen, on a screen wider than 16:9 too", () => {
        expect(sizeAt(1920, 1080)).toBeCloseTo(54, 0);
        expect(sizeAt(3440, 1440)).toBeCloseTo(72, 0);
        expect(sizeAt(1080, 1920)).toBeLessThan(33);
    });

    it("is five percent of the height of a Picture-in-Picture window too", () => {
        const text = "--preview-subtitle-size";
        expect(declared(".preview-shaka-host.pip-mode")[text]).toBe(declared(".preview-shaka-host:fullscreen")[text]);
    });
});
