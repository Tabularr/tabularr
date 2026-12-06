/**
 * Holds that a script writes each name a sentence carries through `isolate()` or `nameHtml()`, and
 * each path it shows as the disk has it through `pathHtml()`, all from app/core.
 *
 * A right-to-left name, or one that holds a direction override, otherwise turns the rest of its
 * sentence around, and a path the rest of the path. `tests/support/isolated-values.js` reads each
 * template literal of a module and finds a value in a sentence or a shown path that none of the
 * helpers wraps. A value that only looks like one, such as a count of files or a request path, is
 * listed below with why. NamesInSentencesAreIsolatedTest holds the PHP views to the same rule.
 */

import {describe, expect, it} from 'vitest';
import {readFileSync, readdirSync} from 'node:fs';
import path from 'node:path';
import {unisolatedValues} from './support/isolated-values.js';

const JS_ROOT = path.resolve(__dirname, '../../web/assets/js/app');

/** Values the guard reads as a name or a path that are neither, keyed by module and expression, with why. */
const EXEMPT = {
    'actions.js name': 'An action name is a name in the code, which a developer reads in the console.',
    'context-menus.js files': 'The value is a count of files, such as "3 files".',
    'file-clipboard.js folder': 'The value is a phrase Tabularr writes, such as "their old folders".',
    'file-upload.js formatCount(maxFiles)': 'The value is a number.',
    'folder-picker.js names': 'The list is made of names that isolate() wraps one by one.',
    'settings-trash.js offlineFoldersText(payload.offline_folders)': 'offlineFoldersText() writes each folder through isolatePath().',
    'header-columns.js name': 'The name is the label of a field in Tabularr\'s own catalog, such as Width.',
    'grid-tree.js path': 'The value makes the key of a message, which nobody reads.',
    'review-matches-seasons.js baseRow.dataset.seasonName || ""': 'Episode Matching was being changed by another branch when the helper came, so it waits for its own change, which the private OPEN_PICKS row LIVE-UPDATES-AND-NAMES 1 tracks.',
    'settings-extension-groups.js GROUPS_PATH': 'The value is the address of a request.',
    'settings-moves.js path': 'The value makes the key of a lookup, which nobody reads.',
    'style-builder.js name': 'The name is the word icon or text, which Tabularr writes.',
    'table-layout.js files': 'The value is a phrase Tabularr writes, such as "changed files".',
    'table-layout.js file': 'The value is a phrase Tabularr writes, such as "changed file".',
    'title-tag-panel.js files': 'The value is a phrase Tabularr writes with a count of files.',
};

describe('names in sentences', () => {
    it('isolates every name a sentence carries and every path a script shows', () => {
        const used = new Set();
        const findings = [];
        for (const file of readdirSync(JS_ROOT).filter((name) => name.endsWith('.js')).sort()) {
            for (const value of unisolatedValues(readFileSync(path.join(JS_ROOT, file), 'utf8'))) {
                const key = `${file} ${value.expression}`;
                if (key in EXEMPT) {
                    used.add(key);
                    continue;
                }
                findings.push(`${file}:${value.line} ${value.finding}: ${value.expression}`);
            }
        }

        expect(findings, 'Write a name in a sentence with isolate() in a text or nameHtml() in HTML, and a shown path with pathHtml(), or list the value in EXEMPT with why.').toEqual([]);
        expect(Object.keys(EXEMPT).filter((key) => !used.has(key)), 'These exemptions match no value any more, so remove them.').toEqual([]);
    });

    it('finds a name in a sentence and a shown path, and passes what isolates them', () => {
        const source = [
            'toast.success(`A test is on its way to ${name}.`);',
            'html += `<p>Moved to <strong>${escapeHtml(folder.title)}</strong></p>`;',
            'html += `<td>${escapeHtml(row.name)}</td><span data-x="${row.name}">${escapeHtml(displayPath(row.path))}</span>`;',
            'const re = /["`]/; el.textContent = `Removed ${isolate(name)} from ${pathHtml(row.path)}.`;',
            'document.querySelector(`input[name="${name}"]`);',
        ].join('\n');

        expect(unisolatedValues(source).map((value) => [value.line, value.expression])).toEqual([
            [1, 'name'],
            [2, 'escapeHtml(folder.title)'],
            [3, 'escapeHtml(displayPath(row.path))'],
        ]);
    });
});
