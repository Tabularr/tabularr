/**
 * Tokenizes JavaScript for the comment-sweep guard.
 *
 *     node tools/js-tokens.mjs < source.js
 *
 * Reads JavaScript on stdin and writes a JSON object on stdout holding `tokens` and
 * `comments`. A token is `{"kind": name, "text": source text}` and whitespace is dropped.
 * A comment is its source text. The guard in tools/comment-diff.php compares two token
 * lists to say whether a rewrite touched only the comments of a script block or a `.js`
 * file, and reads the comments for the JSDoc tag lines TypeScript resolves.
 *
 * Exit codes: 0 the array was written, 2 the source does not tokenize or TypeScript is not
 * installed. The guard turns any non-zero exit into its own exit 2, so a tokenizer that
 * cannot answer never reads as a pass.
 */

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = dirname(dirname(fileURLToPath(import.meta.url)));

/**
 * Writes one line to stderr and stops with exit code 2.
 */
function fail(message) {
    process.stderr.write(`js-tokens: ${message}\n`);
    process.exit(2);
}

/**
 * Loads one TypeScript entry point, resolved from the repository root.
 *
 * The root is named rather than inherited, so the tokenizer reads the copy this repository
 * installed even when it is invoked from another directory.
 */
async function loadTypeScript(subpath) {
    const require = createRequire(join(root, 'package.json'));
    let resolved;

    try {
        resolved = require.resolve(subpath);
    } catch {
        fail(`cannot resolve ${subpath} from ${root}. Run npm install.`);
    }

    return import(pathToFileURL(resolved).href);
}

const { createScanner } = await loadTypeScript('typescript/unstable/ast/scanner');
const { SyntaxKind } = await loadTypeScript('typescript/unstable/ast');

const K = SyntaxKind;

/**
 * Trivia kinds, which carry the comments and the whitespace the guard drops.
 *
 * The scanner is asked for them rather than told to skip them, because an unterminated
 * block comment is silently swallowed when it is skipped and is a token with
 * `isUnterminated()` when it is not.
 */
const TRIVIA = new Set([
    K.SingleLineCommentTrivia,
    K.MultiLineCommentTrivia,
    K.NewLineTrivia,
    K.WhitespaceTrivia,
    K.ConflictMarkerTrivia,
]);

/**
 * Token kinds after which a `/` divides rather than opening a regular expression.
 *
 * Every other kind either cannot end an expression or is one of the two ambiguous closers
 * handled in {@link scanSlash}.
 */
const ENDS_AN_EXPRESSION = new Set([
    K.Identifier,
    K.PrivateIdentifier,
    K.NumericLiteral,
    K.BigIntLiteral,
    K.StringLiteral,
    K.NoSubstitutionTemplateLiteral,
    K.TemplateTail,
    K.RegularExpressionLiteral,
    K.CloseBracketToken,
    K.PlusPlusToken,
    K.MinusMinusToken,
    K.ThisKeyword,
    K.SuperKeyword,
    K.TrueKeyword,
    K.FalseKeyword,
    K.NullKeyword,
]);

/**
 * The two closers that end an expression in one reading and a statement in the other.
 *
 * `(a)/b/g` divides and `if (a) /b/.test(c)` does not, and only a parser knows which. The
 * tokenizer prefers the regular expression whenever one scans, because a regular expression
 * is a single token: a rewrite inside one still changes the array, while a division that
 * leaves a stray `\` behind lets the scanner read the next `/` as the start of a comment
 * and swallow the code after it.
 */
const AMBIGUOUS_CLOSERS = new Set([K.CloseParenToken, K.CloseBraceToken]);

/**
 * Rereads a `/` as a regular expression when one can start there.
 */
function scanSlash(previous) {
    if (previous !== null && ENDS_AN_EXPRESSION.has(previous)) {
        return;
    }

    if (previous !== null && AMBIGUOUS_CLOSERS.has(previous)) {
        const fits = scanner.lookAhead(
            () => scanner.reScanSlashToken() === K.RegularExpressionLiteral && !scanner.isUnterminated(),
        );

        if (!fits) {
            return;
        }
    }

    scanner.reScanSlashToken();
}

const source = readFileSync(0, 'utf8');
const scanner = createScanner(false, undefined, source);
const tokens = [];
const comments = [];

/**
 * Open template spans and braces, innermost last.
 *
 * A `}` closes a `${` span rather than a block when the innermost entry is a template, and
 * the scanner has to reread it as the rest of the template for the text after it to be a
 * template literal instead of an identifier.
 */
const nesting = [];

let previous = null;

for (;;) {
    let kind = scanner.scan();

    if (kind === K.EndOfFile) {
        break;
    }

    if (TRIVIA.has(kind)) {
        if (scanner.isUnterminated()) {
            fail(`unterminated block comment at offset ${scanner.getTokenStart()}.`);
        }

        if (kind === K.SingleLineCommentTrivia || kind === K.MultiLineCommentTrivia) {
            comments.push(scanner.getTokenText());
        }

        continue;
    }

    if (kind === K.SlashToken || kind === K.SlashEqualsToken) {
        scanSlash(previous);
        kind = scanner.getToken();
    } else if (kind === K.CloseBraceToken && nesting[nesting.length - 1] === 'template') {
        nesting.pop();
        kind = scanner.reScanTemplateToken(false);
    }

    if (kind === K.Unknown) {
        fail(`unexpected character at offset ${scanner.getTokenStart()}.`);
    }

    if (scanner.isUnterminated()) {
        fail(`unterminated ${K[kind]} at offset ${scanner.getTokenStart()}.`);
    }

    if (kind === K.TemplateHead || kind === K.TemplateMiddle) {
        nesting.push('template');
    } else if (kind === K.OpenBraceToken) {
        nesting.push('brace');
    } else if (kind === K.CloseBraceToken) {
        nesting.pop();
    }

    tokens.push({ kind: K[kind] ?? String(kind), text: scanner.getTokenText() });
    previous = kind;
}

process.stdout.write(JSON.stringify({ tokens, comments }));
