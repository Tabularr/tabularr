import {readFileSync, readdirSync} from 'node:fs';
import {join, relative} from 'node:path';
import {parse} from 'espree';
import {describe, expect, it} from 'vitest';

/** @param {string} directory @returns {string[]} */
function jsFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        return entry.isDirectory() ? jsFiles(path) : entry.name.endsWith('.js') ? [path] : [];
    });
}

/** @param {object} node @returns {string} */
function phrase(node) {
    if (typeof node.value === 'string') {
        return node.value.replace(/^1 /, '');
    }
    if (node.type === 'TemplateLiteral' && node.expressions.length === 1 && node.quasis[0].value.cooked === '') {
        return node.quasis[1].value.cooked.trimStart();
    }
    if (node.type === 'BinaryExpression' && node.operator === '+' && typeof node.right.value === 'string') {
        return node.right.value.trimStart();
    }
    return '\0';
}

/**
 * Finds count noun choices and locale-dependent number formatting.
 *
 * The files are plain JavaScript, so espree, the parser ESLint itself runs on them, reads them.
 * typescript-eslint's parser takes about 3.4 s over the 422 files of web/assets/js/app, which a
 * landing's load pushes past Vitest's 5 s limit, where espree takes about 0.6 s.
 *
 * @param {string} source
 */
function countChoices(source) {
    const ast = parse(source, {sourceType: 'module', ecmaVersion: 'latest'});
    const findings = [];
    const visit = (node) => {
        if (node.type === 'CallExpression' && node.callee.type === 'MemberExpression'
            && (node.callee.property.name === 'toLocaleString' || node.callee.property.value === 'toLocaleString')) {
            findings.push('toLocaleString');
        }
        if (node.type === 'ConditionalExpression' && node.test.type === 'BinaryExpression'
            && node.test.operator === '===' && node.test.right.value === 1) {
            const one = phrase(node.consequent);
            const many = phrase(node.alternate);
            if (many === one + 's' || many === one + 'es'
                || one.endsWith('y') && many === one.slice(0, -1) + 'ies'
                || one === 'y' && many === 'ies') {
                findings.push(one + '|' + many);
            }
        }
        for (const [key, value] of Object.entries(node)) {
            if (key === 'parent' || key === 'tokens' || key === 'comments') {
                continue;
            }
            if (Array.isArray(value)) {
                value.forEach((child) => { if (child?.type) { visit(child); } });
            } else if (value?.type) {
                visit(value);
            }
        }
    };
    visit(ast);
    return findings;
}

// Noun-only labels keep their separate count or domain vocabulary.
const NOUN_ONLY = {
    'settings-connections.js:|s': 'The sentence selects name or names without displaying a count.',
    'settings-database.js: on the misfiled title| on the misfiled titles': 'The sentence names the titles without displaying their count.',
};

describe('display count ownership', () => {
    it('finds a count noun choice and locale-dependent number formatting', () => {
        expect(countChoices('n === 1 ? "file" : "files"')).toEqual(['file|files']);
        expect(countChoices('n === 1 ? "1 file" : `${n} files`')).toEqual(['file|files']);
        expect(countChoices('n === 1 ? "1 entry" : n + " entries"')).toEqual(['entry|entries']);
        expect(countChoices('n["toLocaleString"]()')).toEqual(['toLocaleString']);
        expect(countChoices('n === 1 ? "" : "s"')).toEqual(['|s']);
        expect(countChoices('(n === 1)\n ? "entry" : "entries"')).toEqual(['entry|entries']);
        expect(countChoices('n.toLocaleString()')).toEqual(['toLocaleString']);
        expect(countChoices('n.toLocaleString("en-US")')).toEqual(['toLocaleString']);
        expect(countChoices('// n === 1 ? "file" : "files"; n.toLocaleString()')).toEqual([]);
        expect(countChoices('n === 1 ? "is" : "are"')).toEqual([]);
        expect(countChoices('n === 1 ? "it finishes" : "they finish"')).toEqual([]);
        expect(countChoices('n === 1 ? 1 : 0')).toEqual([]);
    });

    it('keeps counts in count-formatter', () => {
        const root = join(import.meta.dirname, '../../web/assets/js/app');
        const files = jsFiles(root);
        expect(files.length).toBeGreaterThan(200);
        const findings = [];
        const allowed = {};
        for (const path of files) {
            for (const choice of countChoices(readFileSync(path, 'utf8'))) {
                const key = relative(root, path).replaceAll('\\', '/') + ':' + choice;
                if (Object.hasOwn(NOUN_ONLY, key)) {
                    allowed[key] = (allowed[key] || 0) + 1;
                } else {
                    findings.push(key);
                }
            }
        }
        expect(findings).toEqual([]);
        expect(allowed).toEqual(Object.fromEntries(Object.keys(NOUN_ONLY).map((key) => [key, 1])));
    });
});
