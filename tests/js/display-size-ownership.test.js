import {readFileSync, readdirSync} from 'node:fs';
import {join} from 'node:path';
import {describe, expect, it} from 'vitest';
import {tseslint} from '../../tools/lint/index.mjs';

/*
 * A size a person reads is written by app/byte-formatter, which matches ByteFormatter on the
 * server, and nowhere else. Each hand-rolled copy picked its own rounding, so one file read
 * "1.5 MB" in one place and "1.50 MB" in another. A file that divides by a power of 1024 and
 * also writes a unit literal such as " MB" is how every one of those copies looked, and a
 * finding is fixed by importing the formatter.
 */

/** Comments cannot supply either half of a display conversion. @param {string} source */
function hasDisplaySize(source) {
    if (!/(?:1024|1048576|1073741824|1099511627776)/.test(source)
        || !/\b(?:B|KB|MB|GB|TB|PB)\b/.test(source)) {
        return false;
    }
    const ast = tseslint.parser.parseForESLint(source, {sourceType: 'module', ecmaVersion: 'latest', tokens: true}).ast;
    const code = ast.tokens.map((token) => token.value).join(' ');
    return /\b(?:B|KB|MB|GB|TB|PB)\b/.test(code)
        && /(?:\/|Math\s*\.\s*(?:log|pow)\s*\()[^;]*(?:1024|1048576|1073741824|1099511627776)/.test(code);
}

/** @param {string} directory @returns {string[]} */
function jsFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        return entry.isDirectory() ? jsFiles(path) : entry.name.endsWith('.js') ? [path] : [];
    });
}

describe('display size ownership', () => {
    it('keeps display conversions in byte-formatter', () => {
        const files = jsFiles(join(import.meta.dirname, '../../web/assets/js'));
        expect(files.length).toBeGreaterThan(200);
        const offenders = files.filter((path) => {
            const relative = path.replaceAll('\\', '/');
            if (relative.endsWith('/app/byte-formatter.js')) {
                return false;
            }
            return hasDisplaySize(readFileSync(path, 'utf8'));
        });
        expect(offenders).toEqual([]);
    });

    it('finds inline, template and unit-table formats and ignores comments', () => {
        expect(hasDisplaySize('const size = (bytes / 1024).toFixed(1) + " KB";')).toBe(true);
        expect(hasDisplaySize('const size = `${bytes / 1024} KB`;')).toBe(true);
        expect(hasDisplaySize('const units = ["B", "KB"]; const size = bytes / 1024 + units[1];')).toBe(true);
        expect(hasDisplaySize('// const size = bytes / 1024 + " KB";')).toBe(false);
        expect(hasDisplaySize('const chunk = 4 * 1024 * 1024;')).toBe(false);
    });
});
