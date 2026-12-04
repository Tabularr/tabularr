/** Line parsing and severity filters shared by log viewers. */

export const LEVELS = ["DEBUG", "VERBOSE", "INFO", "NOTICE", "WARNING", "ERROR"];
const LEVEL_PREFIX = /^\[(DEBUG|VERBOSE|INFO|NOTICE|WARNING|ERROR)] /;
const IDENTITY = /^(\[(?:DEBUG|VERBOSE|INFO|NOTICE|WARNING|ERROR)] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2}: )\[job=(\d+) pid=(\d+) seq=(\d+)] /;

/** @param {string} text @param {string} carry @param {string} prevLevel */
export function parseLines(text, carry, prevLevel) {
    const parts = ((carry || "") + (text || "")).split("\n");
    const nextCarry = parts.pop() ?? "";
    let level = prevLevel || "INFO";
    const lines = parts.map((raw) => {
        const line = raw.endsWith("\r") ? raw.slice(0, -1) : raw;
        level = LEVEL_PREFIX.exec(line)?.[1] || level;
        return {text: line, level};
    });
    return {lines, carry: nextCarry, prevLevel: level};
}

/** @param {string} level @param {string} min */
export function levelAtLeast(level, min) {
    const at = LEVELS.indexOf(level);
    const floor = LEVELS.indexOf(min);
    return at === -1 || floor === -1 || at >= floor;
}

/** Extracts record identity while keeping it out of displayed task output.
 * @param {string} line
 */
export function taskLogLine(line) {
    const match = IDENTITY.exec(line);
    return match ? {
        id: `${match[2]}/${match[3]}/${match[4]}`,
        job: match[2],
        text: match[1] + line.slice(match[0].length),
    } : {id: "", job: "", text: line};
}
