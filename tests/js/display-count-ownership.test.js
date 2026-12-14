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

/**
 * The literal text of a branch, with a NUL where the code computes a part, or null when the
 * branch holds no literal.
 *
 * @param {object} node
 * @returns {string|null}
 */
function literalText(node) {
    if (node.type === 'Literal' && typeof node.value === 'string') {
        return node.value;
    }
    if (node.type === 'TemplateLiteral') {
        const text = node.quasis.map((quasi) => quasi.value.cooked).join('\0');
        return text.replaceAll('\0', '') === '' && node.quasis.length === 1 ? null : text;
    }
    if (node.type === 'BinaryExpression' && node.operator === '+') {
        const text = (literalText(node.left) ?? '\0') + (literalText(node.right) ?? '\0');
        return text.replaceAll('\0', '') === '' ? null : text;
    }
    // A name alone is one computed part, so `noun` against `noun + "s"` compares as a noun and its plural.
    if (node.type === 'Identifier' || (node.type === 'MemberExpression' && !node.computed)) {
        return '\0';
    }
    return null;
}

/** Plurals the s rule does not make, singular first. */
const IRREGULAR = {child: 'children', person: 'people', index: 'indexes', match: 'matches'};

/**
 * The singular and the plural a choice holds after their common start and end are cut, as
 * `CountNounMustUseFormatterRule` cuts them in PHP, or null when they are no noun's two forms.
 *
 * @param {string} singular
 * @param {string} plural
 * @returns {string|null}
 */
function pluralPair(singular, plural) {
    // A literal 1 stands where the plural computes its count, at the start or after a space.
    const one = singular.replace(/(?<=^|[ (])1(?= )/g, '\0');
    let prefix = 0;
    while (prefix < Math.min(one.length, plural.length) && one[prefix] === plural[prefix]) {
        prefix++;
    }
    while (prefix > 0 && /[A-Za-z]/.test(one[prefix - 1])) {
        prefix--;
    }
    let suffix = 0;
    while (suffix < one.length - prefix && suffix < plural.length - prefix
        && one[one.length - 1 - suffix] === plural[plural.length - 1 - suffix]) {
        suffix++;
    }
    while (suffix > 0 && /[A-Za-z]/.test(one[one.length - suffix])) {
        suffix--;
    }
    const a = one.slice(prefix, one.length - suffix).toLowerCase();
    const b = plural.slice(prefix, plural.length - suffix).toLowerCase();
    const isPair = (a === '' && b === 's') || (a === 'y' && b === 'ies')
        || (/^[a-z]+$/.test(a) && (b === a + 's' || b === a + 'es'
            || (a.endsWith('y') && b === a.slice(0, -1) + 'ies') || IRREGULAR[a] === b));
    return isPair ? a + '|' + b : null;
}

/**
 * Which branch of a comparison with 1 holds the singular, or null when the test is no such
 * comparison or compares a call such as `match()` that answers 1 as a flag.
 *
 * @param {object} test
 * @returns {'one-first'|'many-first'|null}
 */
function branchOrder(test) {
    if (test.type !== 'BinaryExpression') {
        return null;
    }
    // `n >= 2` and `n < 2` are `n > 1` and `n <= 1` written another way, on either side.
    const twoOnRight = test.right.type === 'Literal' && test.right.value === 2;
    const twoOnLeft = test.left.type === 'Literal' && test.left.value === 2;
    if ((twoOnRight && test.operator === '>=') || (twoOnLeft && test.operator === '<=')) {
        return 'many-first';
    }
    if ((twoOnRight && test.operator === '<') || (twoOnLeft && test.operator === '>')) {
        return 'one-first';
    }
    const oneOnRight = test.right.type === 'Literal' && test.right.value === 1;
    const oneOnLeft = test.left.type === 'Literal' && test.left.value === 1;
    if (!oneOnRight && !oneOnLeft) {
        return null;
    }
    switch (test.operator) {
        case '===': case '==': return 'one-first';
        case '!==': case '!=': return 'many-first';
        case '>': return oneOnRight ? 'many-first' : 'one-first';
        case '<=': return oneOnRight ? 'one-first' : 'many-first';
        default: return null;
    }
}

/**
 * Whether a branch is a form the caller gives, a name that says it is the form for one or for
 * many, such as `one`, `plural`, or `options.itemSingular`.
 *
 * @param {object} node
 * @returns {boolean}
 */
function isCallerForm(node) {
    const name = node.type === 'Identifier' ? node.name
        : node.type === 'MemberExpression' && !node.computed ? node.property.name : null;
    return typeof name === 'string' && /^(?:one|many|singular|plural|nouns?)$|Singular$|Plural$/i.test(name);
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
        const order = node.type === 'ConditionalExpression' ? branchOrder(node.test) : null;
        if (order !== null) {
            const [one, many] = order === 'one-first' ? [node.consequent, node.alternate] : [node.alternate, node.consequent];
            const singular = literalText(one);
            const plural = literalText(many);
            const pair = singular !== null && plural !== null ? pluralPair(singular, plural) : null;
            if (pair !== null) {
                findings.push(pair);
            } else if (isCallerForm(one) && isCallerForm(many)) {
                findings.push('one|many');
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

// The formatter makes the choice the guard looks for, so it is the one file the guard passes over.
const AUTHORITY = 'count-formatter.js';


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
        expect(countChoices('n !== 1 ? "files" : "file"')).toEqual(['file|files']);
        expect(countChoices('1 === n ? "match" : "matches"')).toEqual(['match|matches']);
        expect(countChoices('n > 1 ? "Countries" : "Country"')).toEqual(['country|countries']);
        expect(countChoices('n === 1 ? "The subtitle file " : "The subtitle files "')).toEqual(['file|files']);
        expect(countChoices('n === 1 ? one : many')).toEqual(['one|many']);
        expect(countChoices('n === 1 ? path : label')).toEqual([]);
        expect(countChoices('n === 1 ? "Copied 1 row as text." : `Copied ${n} rows as text.`')).toEqual(['row|rows']);
        expect(countChoices('n === 1 ? noun : noun + "s"')).toEqual(['|s']);
        expect(countChoices('n === 1 ? noun : `${noun}s`')).toEqual(['|s']);
        expect(countChoices('n >= 2 ? "files" : "file"')).toEqual(['file|files']);
        expect(countChoices('2 > n ? "file" : "files"')).toEqual(['file|files']);
    });

    it('keeps counts in count-formatter', () => {
        const root = join(import.meta.dirname, '../../web/assets/js/app');
        const files = jsFiles(root);
        expect(files.length).toBeGreaterThan(200);
        const findings = [];
        for (const path of files) {
            const file = relative(root, path).replaceAll('\\', '/');
            if (file === AUTHORITY) {
                continue;
            }
            for (const choice of countChoices(readFileSync(path, 'utf8'))) {
                findings.push(file + ':' + choice);
            }
        }
        expect(findings).toEqual([]);
    });
});
