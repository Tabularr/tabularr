import {readFileSync, readdirSync} from 'node:fs';
import {join, relative} from 'node:path';
import {describe, expect, it} from 'vitest';

/** @param {string} directory @returns {string[]} */
function jsFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        return entry.isDirectory() ? jsFiles(path) : entry.name.endsWith('.js') ? [path] : [];
    });
}

/** A unit or a clock's colon written after a computed part, such as `}m `, `}:${`, or `m left`. */
const UNIT = /\}(?:h|m|s|ms)\b|\}:\$\{|[hms] left|" ?(?:min|hr)"/;

/** Arithmetic on the units of time. */
const TIME_MATH = /\/ ?60\b|\/ ?3600|% ?60\b|3_600_000|60_000|\b6000\b|360_000/;

/** The files that write a time a file format or a clock of the day dictates, with what it is. */
const FILE_FORMATS = {
    'date-field.js': 'A time of the day, 14:30, which is no span.',
    'subtitle-ass-file.js': 'The time of an ASS or SSA event, as the file holds it.',
    'subtitle-cue-text.js': 'The time inside the text of a WebVTT cue, as the file holds it.',
    'subtitle-step-speech.js': 'The cue time each line of the step shows, as the subtitle file holds it.',
    'subtitle-step-sync.js': 'The SRT and ASS cue times the step writes into the file.',
};

/** @param {string} source @returns {number[]} the lines that write a span by hand */
function handWrittenSpans(source) {
    return source.split('\n').flatMap((line, index) => (UNIT.test(line) && TIME_MATH.test(line) ? [index + 1] : []));
}

describe('duration ownership', () => {
    it('finds a span written by hand', () => {
        expect(handWrittenSpans('return `${Math.floor(s / 60)}m ${s % 60}s`;')).toEqual([1]);
        expect(handWrittenSpans('return "~" + Math.floor(left / 3600) + "h left";')).toEqual([1]);
        expect(handWrittenSpans('return `${h}:${pad(Math.floor(s / 60) % 60)}`;')).toEqual([1]);
        expect(handWrittenSpans('return `${width}px`;')).toEqual([]);
        expect(handWrittenSpans('const minutes = Math.floor(total / 60);')).toEqual([]);
    });

    it('keeps every span a person reads in count-formatter', () => {
        const root = join(import.meta.dirname, '../../web/assets/js/app');
        const files = jsFiles(root);
        expect(files.length).toBeGreaterThan(200);
        const findings = [];
        const formats = {};
        for (const path of files) {
            const file = relative(root, path).replaceAll('\\', '/');
            if (file === 'count-formatter.js') {
                continue;
            }
            const lines = handWrittenSpans(readFileSync(path, 'utf8'));
            if (Object.hasOwn(FILE_FORMATS, file)) {
                formats[file] = lines.length > 0;
                continue;
            }
            findings.push(...lines.map((line) => `${file}:${line}`));
        }
        expect(findings).toEqual([]);
        expect(formats).toEqual(Object.fromEntries(Object.keys(FILE_FORMATS).map((file) => [file, true])));
    });
});
