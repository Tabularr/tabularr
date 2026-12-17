/**
 * Holds that a script writes each name it shows through `isolate()` or `nameHtml()`, and each path
 * it shows as the disk has it through `pathHtml()`, all from app/core.
 *
 * A right-to-left name, or one that holds a direction override, otherwise turns the rest of its
 * sentence around, a number beside it to its other side, and a path the rest of the path.
 * `tests/support/isolated-values.js` reads each template literal of a module and finds a shown name
 * or a shown path that none of the helpers wraps: in a template that writes HTML, a name alone
 * counts, as a chip or a heading shows one, and in a template of plain text, a name with words
 * beside it. A value that only looks like one, such as a count of files or a request path, is
 * listed below with why. NamesAndPathsAreIsolatedTest holds the PHP views to the same rule.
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
    'title-tag-app-sections.js formatCount(titles)': 'The value is a number.',
    'folder-picker.js names': 'The list is made of names that isolate() wraps one by one.',
    'settings-trash.js offlineFoldersText(payload.offline_folders)': 'offlineFoldersText() writes each folder through isolatePath().',
    'header-columns.js name': "The name is the label of a field in Tabularr's own catalog, such as Width.",
    'grid-tree.js path': 'The value makes the key of a message, which nobody reads.',
    'settings-extension-groups.js GROUPS_PATH': 'The value is the address of a request.',
    'settings-moves.js path': 'The value makes the key of a lookup, which nobody reads.',
    'choose-items.js data.items_name': 'The value is the plural noun a task declares for its items, such as parts or tracks.',
    'style-builder.js name': 'The name is the word icon or text, which Tabularr writes.',
    'table-layout.js files': 'The value is a phrase Tabularr writes, such as "changed files".',
    'table-layout.js file': 'The value is a phrase Tabularr writes, such as "changed file".',
    'title-tag-panel.js files': 'The value is a phrase Tabularr writes with a count of files.',
    'builder-columns.js escapeHtml(name)': "The name is a category of Tabularr's own columns, such as Video.",
    'color-picker.js name': "The name is a color of Tabularr's palette, such as Red.",
    'core.js escapeHtml(name)': 'optionNameHtml() writes the name of a Tabularr option.',
    'empty-state.js escapeHtml(title)': 'The title is a sentence Tabularr writes for an empty list.',
    'empty-state.js markup ? title : escapeHtml(title)': 'The title is a sentence Tabularr writes for an empty list, or markup its caller built and escaped.',
    'playback-consent.js escapeHtml(title)': 'The title is a sentence Tabularr writes about the video, which names at most its codec.',
    'preset-browser-details.js escapeHtml(details.file)': 'The value is the text of a preset file, which shows as written.',
    'preset-collection.js escapeHtml(subtitle)': 'The value is a sentence Tabularr writes about the collection.',
    'preset-merge.js escapeHtml(title)': "The title is a category of Tabularr's own templates.",
    'resting-combobox.js escapeHtml(title)': 'The title is the label of a Tabularr control.',
    'settings-title-tags-sets.js chipHtml(tag)': "tagChipHtml() writes the tag's name through nameHtml().",
    'task-picker-fields.js escapeHtml(name)': "The name is a tab of a task's options, such as Audio.",
    'task-picker-fields.js escapeHtml(title)': "The title names a group of a task's options, which Tabularr writes.",
    'task-picker-fields.js escapeHtml(group.title)': "The title names a group of a task's options, which Tabularr writes.",
    'task-picker-fields.js linkSettingNames(markOptionNames(escapeHtml(warning), field.names))': 'The value is a warning sentence Tabularr writes.',
    'task-picker-fields.js name': 'The name is the name of a Tabularr option inside a sentence Tabularr writes.',
    'task-picker.js escapeHtml(missingConnection)': 'The value is a sentence Tabularr writes about a connection a task needs.',
    'task-preset-name-dialog.js escapeHtml(item.name)': 'The name is the name of a Tabularr option a preset keeps.',
    'template-list.js name': 'The name is the name of a template Tabularr ships.',
};

describe('names and paths a script shows', () => {
    it('isolates every name and every path a script shows', () => {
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

        expect(findings, 'Write a shown name with isolate() in a text or nameHtml() in HTML, and a shown path with pathHtml(), or list the value in EXEMPT with why.').toEqual([]);
        expect(Object.keys(EXEMPT).filter((key) => !used.has(key)), 'These exemptions match no value any more, so remove them.').toEqual([]);
    });

    it('finds a shown name and a shown path, and passes what isolates them', () => {
        const source = [
            'toast.success(`A test is on its way to ${name}.`);',
            'html += `<p>Moved to <strong>${escapeHtml(folder.title)}</strong></p>`;',
            'html += `<td>${escapeHtml(row.name)}</td><span data-x="${row.name}">${escapeHtml(displayPath(row.path))}</span>`;',
            'const re = /["`]/; el.textContent = `Removed ${isolate(name)} from ${pathHtml(row.path)}.`;',
            'document.querySelector(`input[name="${name}"]`);',
            'const url = `/api/v1/libraries/${library.name}`;',
        ].join('\n');

        expect(unisolatedValues(source).map((value) => [value.line, value.expression])).toEqual([
            [1, 'name'],
            [2, 'escapeHtml(folder.title)'],
            [3, 'escapeHtml(row.name)'],
            [3, 'escapeHtml(displayPath(row.path))'],
        ]);
    });
});
