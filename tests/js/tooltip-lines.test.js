/**
 * Tests for tooltip-lines.js, which lays out the lines of a tooltip before it shows.
 *
 * Mirrors: web/assets/js/app/tooltip-lines.js
 */

import {describe, expect, it} from "vitest";

const {WIDEST_TOOLTIP, glueLastWords, moveWordsDown, sentencesOf, tooltipLines, wrapWords} = await import("app/tooltip-lines");

/** Every character is 6 px wide, so a line's width is its length times six. */
const measure = (/** @type {string} */ text) => text.length * 6;

/** The width of the text at the stylesheet's 280 px limit, less the tooltip's padding and border. */
const WIDTH = 254;
const WIDEST = WIDEST_TOOLTIP - 26;

describe("tooltip-lines", () => {
    it("leaves a tooltip that fits on one line, and one with its own line breaks, as it is", () => {
        expect(tooltipLines("Open the file. It plays here.", measure, WIDTH, WIDEST)).toBeNull();
        expect(tooltipLines("Queued: one\nRunning: another task with a name that runs long past one line", measure, WIDTH, WIDEST)).toBeNull();
    });

    it("ends a sentence at a mark a space and a capital letter follow, and at nothing else", () => {
        expect(sentencesOf("Plex matches the file to no episode. Found 3 days ago.")).toEqual([
            ["Plex", "matches", "the", "file", "to", "no", "episode."],
            ["Found", "3", "days", "ago."],
        ]);
        expect(sentencesOf("Reads at 3.5 times the speed, e.g. on a disk. Is it done? Yes! “Quoted.” (Then this.)").map((words) => words.join(" "))).toEqual([
            "Reads at 3.5 times the speed, e.g. on a disk.",
            "Is it done?",
            "Yes!",
            "“Quoted.”",
            "(Then this.)",
        ]);
    });

    it("keeps a name whole where an abbreviation or an initial ends in a period before a capital", () => {
        // Titles, people, and connections are named this way, and a tooltip that names them
        // never starts a line after "Mr." or "U.S." as if a sentence ended there.
        expect(sentencesOf("Plex shows Mr. Robot, Dr. Stone, and St. Elsewhere. Found 3 days ago.").map((words) => words.join(" "))).toEqual([
            "Plex shows Mr. Robot, Dr. Stone, and St. Elsewhere.",
            "Found 3 days ago.",
        ]);
        expect(sentencesOf("Open U.S. Marshals by J. R. R. Tolkien in “Mrs. Doubtfire” Vol. Two. Then close it.").map((words) => words.join(" "))).toEqual([
            "Open U.S. Marshals by J. R. R. Tolkien in “Mrs. Doubtfire” Vol. Two.",
            "Then close it.",
        ]);
        // 58 characters, 348 px on one line, so it wraps, and the name stays on one line.
        expect(tooltipLines("Emby shows Mr. Robot, which is not the file's episode. Found 3 days ago.", measure, WIDTH, WIDEST)?.lines[0]).toContain("Mr. Robot");
    });

    it("starts each sentence of a tooltip that runs past one line on a line of its own", () => {
        // 55 characters, 330 px on one line.
        expect(tooltipLines("Plex matches the file to no episode. Found 3 days ago.", measure, WIDTH, WIDEST)).toEqual({
            lines: ["Plex matches the file to no episode.", "Found 3 days ago."],
            width: WIDTH,
        });
    });

    it("widens just enough to take up a word that would stand alone on the last line", () => {
        // 48 characters, 288 px: 280 px leaves "again" alone, and 288 px takes it up.
        expect(tooltipLines("List this file under Media Server Matching again", measure, 280, 320)).toEqual({
            lines: ["List this file under Media Server Matching again"],
            width: 288,
        });
    });

    it("moves words down when the widest tooltip is not wide enough, so the last line holds three", () => {
        const words = "Hide this file while the server shows it wrong in the same way and keep it off lists".split(" ");
        const lines = wrapWords(words, measure, 120);
        expect(lines[lines.length - 1]).toEqual(["lists"]);
        const moved = moveWordsDown(lines, measure, 120);
        expect(moved.slice(-2)).toEqual([["way", "and", "keep"], ["it", "off", "lists"]]);
        expect(moved.flat()).toEqual(words);

        const laid = tooltipLines(words.join(" "), measure, 120, 120);
        expect(laid?.width).toBe(120);
        expect(laid?.lines.at(-1)).toBe("it off lists");
    });

    it("moves two words down where three do not fit, and leaves a line it cannot mend", () => {
        expect(moveWordsDown([["aaaa", "bbbbbbbbbb", "cc"], ["dd"]], measure, 40).at(-1)).toEqual(["cc", "dd"]);
        expect(moveWordsDown([["aaaa", "bbbb"], ["cccccccccc"]], measure, 40)).toEqual([["aaaa", "bbbb"], ["cccccccccc"]]);
    });

    it("never leaves a sentence's last line with one word in a long tooltip", () => {
        const text = "Tabularr reads each new file's MediaInfo itself while the library scan runs. A scan that finds more than a hundred new files reads them fast and leaves the rest to Read Detailed MediaInfo in the background.";
        const laid = tooltipLines(text, measure, WIDTH, WIDEST);
        expect(laid).not.toBeNull();
        expect(laid?.lines.join(" ")).toBe(text);
        expect(laid?.lines.every((line) => measure(line) <= (laid?.width ?? 0))).toBe(true);
        const sentenceEnds = laid?.lines.filter((line) => /[.?!]$/.test(line)) ?? [];
        expect(sentenceEnds).toHaveLength(2);
        expect(sentenceEnds.every((line) => line.split(" ").length >= 2)).toBe(true);
    });

    it("holds the last two words of a text of three or more together", () => {
        expect(glueLastWords("The One Where Ross Finds Out")).toBe("The One Where Ross Finds Out");
        expect(glueLastWords("Two words")).toBe("Two words");
        expect(glueLastWords(" Spaced  out  text ")).toBe(" Spaced  out text ");
        expect(glueLastWords(glueLastWords("a b c"))).toBe("a b c");
    });
});
