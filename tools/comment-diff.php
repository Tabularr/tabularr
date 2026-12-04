<?php

declare(strict_types=1);

/**
 * The comparison behind `tools/comment-only-diff.php`.
 *
 * It lives in its own file so `CommentOnlyDiffTest` requires it and compares two strings,
 * with no git repository and no working tree. The CLI file holds the git plumbing and the
 * reporting.
 *
 * A source holding a script block, and a `.js` file, are compared through
 * tools/js-tokens.mjs, so a file of either kind needs Node.
 */
final class CommentDiff
{
    /**
     * Doc tags whose text after the type and the variable name is free prose.
     *
     * A tag line listed neither here nor in {@see CommentDiff::PROSE_TAGS} nor in
     * {@see CommentDiff::TARGETED_TAGS} is compared whole, because what follows it names
     * something a tool resolves. `@phpstan-ignore` and `@codeCoverageIgnore` are the
     * exception handled in {@see tagKey()}: the marker and its error identifiers are
     * compared, the explanation beside them is not.
     */
    private const array DESCRIBED_TAGS = ['param', 'param-out', 'return', 'throws', 'var'];

    /**
     * Doc tags whose whole text is prose, so only the tag itself is compared.
     *
     * `@internal` marks the thing, and nothing resolves what follows it. The count of the
     * lines is still compared, so removing one is a difference. The `phpstan-` and `psalm-`
     * spellings are not listed, because `@psalm-internal` takes a namespace.
     */
    private const array PROSE_TAGS = ['internal'];

    /**
     * Doc tags whose first word names something and whose remaining text is prose.
     *
     * `@see` resolves its target, and an IDE and a reader both follow it. `@noinspection`
     * names the inspection an IDE silences, and the words after it say why, which the sweep
     * rewrites as it rewrites the words after a `@see` target.
     */
    private const array TARGETED_TAGS = ['see', 'noinspection'];

    /**
     * JSDoc tags whose text after the type and the name is free prose.
     *
     * TypeScript checks the modules from these tags, so a type and a name in a `.js` file
     * are compared as closely as one in a PHP docblock. Every alias TypeScript reads as
     * the same tag is listed, so a line cannot leave the comparison by changing its
     * spelling. Every other tag line, `@type`, `@typedef` and `@template` among them, is
     * compared whole, because what follows it names something rather than describing it.
     */
    private const array JS_DESCRIBED_TAGS = [
        'param',
        'arg',
        'argument',
        'returns',
        'return',
        'property',
        'prop',
        'throws',
        'exception',
    ];

    /**
     * JSDoc tags whose first word names something and whose remaining text is prose.
     *
     * A `@see` in a module names the module or the symbol to read, as it does in a PHP
     * docblock, and the words after it say why to look.
     */
    private const array JS_TARGETED_TAGS = ['see'];

    /**
     * The described JSDoc tags that name something after their type.
     *
     * `@returns` describes the value a function hands back and `@throws` the condition it
     * fails on, and neither names anything, so the first word after its type is prose. Reading that word as a name would hold the opening word
     * of every return description fixed.
     */
    private const array JS_NAMED_TAGS = ['param', 'arg', 'argument', 'property', 'prop'];

    /**
     * Comment markers a tool reads.
     *
     * The multiset of these is compared across every comment in the file, line comments
     * included, which the tag comparison never sees. A `@phpstan-ignore` keeps its error
     * identifiers, which must contain a dot, so a following sentence is not mistaken for
     * one.
     */
    private const array MARKER_PATTERNS = [
        '~/\*\s*plan-audit-allow\s*\*/~',
        '~/\*\s*bulk-read-allow\s*\*/~',
        '~@phpstan-ignore(?:-next-line|-line)?(?:\s+[a-zA-Z]\w*\.[\w.]+(?:\s*,\s*[a-zA-Z]\w*\.[\w.]+)*)?~',
        '~@codeCoverageIgnore(?:Start|End)?~',
    ];

    /**
     * Script `type` attributes whose body is JavaScript.
     *
     * A script element with no `type` holds JavaScript too. Every other type holds data,
     * `application/json` and `importmap` among them, and its body is compared byte for
     * byte.
     */
    private const array JAVASCRIPT_TYPES = [
        'module',
        'text/javascript',
        'application/javascript',
        'text/ecmascript',
        'application/ecmascript',
    ];

    /**
     * Comment syntax of the file types compared one whole line at a time.
     *
     * The key is the extension, or the lowercased basename for a file that carries none.
     * `markers` are the line-comment openers and `block` the delimiters of a block comment
     * whose opening and closing markers each sit alone on their line. A `#` marker never
     * matches `#!` or `#[`, which open a shebang and a Rust attribute.
     */
    private const array LINE_COMMENT_SYNTAX = [
        'sh' => ['markers' => ['#'], 'block' => null],
        'ps1' => ['markers' => ['#'], 'block' => ['<#', '#>']],
        'py' => ['markers' => ['#'], 'block' => null],
        'rs' => ['markers' => ['//'], 'block' => ['/*', '*/']],
        'toml' => ['markers' => ['#'], 'block' => null],
        'yml' => ['markers' => ['#'], 'block' => null],
        'yaml' => ['markers' => ['#'], 'block' => null],
        'ini' => ['markers' => ['#'], 'block' => null],
        'service' => ['markers' => ['#'], 'block' => null],
        'container' => ['markers' => ['#'], 'block' => null],
        'dockerfile' => ['markers' => ['#'], 'block' => null],
    ];

    /**
     * Stands in for one run of PHP inside the inline HTML document.
     *
     * The spelling is a JavaScript identifier and a CSS identifier, because a run inside a
     * script or style block has to leave the body readable by the tokenizer that compares
     * it. The number is the run's position in the file and reads as documentation: giving
     * every run the same number detects the same changes, because the placeholder holds the
     * run's place in a document that is compared in order, and the PHP itself is compared
     * as tokens by {@see codeTokens()}.
     */
    private const string PHP_RUN_PLACEHOLDER = '__php_run_%d__';

    /**
     * Reports what changed outside the comments between two versions of one PHP file.
     *
     * An empty list means the change is comments only. Anything else is a code change
     * wearing a comment sweep's commit message, which is the one failure a reviewer cannot
     * see in a diff of this size.
     *
     * @return list<string> one message per difference
     * @throws CommentDiffParseError when either version is not parsable PHP
     * @throws CommentDiffToolError when a script block cannot be tokenized
     */
    public static function compare(string $before, string $after): array
    {
        $problems = self::compareCode(self::codeTokens($before), self::codeTokens($after));

        foreach (self::compareCounts(self::tagLines($before), self::tagLines($after)) as $problem) {
            $problems[] = 'doc tag ' . $problem;
        }

        foreach (self::compareCounts(self::markers($before), self::markers($after)) as $problem) {
            $problems[] = 'marker ' . $problem;
        }

        foreach (self::compareMarkup(self::markup($before), self::markup($after)) as $problem) {
            $problems[] = $problem;
        }

        return $problems;
    }

    /**
     * Reports what changed outside the comments between two versions of one JavaScript file.
     *
     * The token comparison cannot see a JSDoc tag at all, because a tag lives in a comment.
     * The multiset of tag lines is therefore compared as well, the way a PHP docblock's
     * tags are, so a deleted `@param` is a difference rather than a rewrite.
     *
     * @return list<string> one message per difference
     * @throws CommentDiffToolError when either version does not tokenize
     */
    public static function compareJavaScript(string $before, string $after): array
    {
        if ($before === $after) {
            return [];
        }

        $old = self::javaScriptScan($before);
        $new = self::javaScriptScan($after);
        $problems = self::compareJsTokens($old['tokens'], $new['tokens'], 'code', 0);

        foreach (self::compareCounts(
            self::jsTagLines($old['comments']),
            self::jsTagLines($new['comments']),
        ) as $problem) {
            $problems[] = 'JSDoc tag ' . $problem;
        }

        return $problems;
    }

    /**
     * Counts the JSDoc lines that begin with a tag, keyed by what must not change.
     *
     * Only a block comment opening with `/**` is read, because that is the only comment
     * TypeScript takes tags from. A described tag keeps its tag name, its brace-delimited
     * type and its parameter name, and the description after them is prose the sweep
     * rewrites. Every other tag line is kept whole with its whitespace collapsed, so a
     * reflow is not a difference.
     *
     * @param list<string> $comments
     * @return array<string, int>
     */
    public static function jsTagLines(array $comments): array
    {
        $counts = [];

        foreach ($comments as $comment) {
            if (!str_starts_with($comment, '/**')) {
                continue;
            }

            foreach (explode("\n", $comment) as $line) {
                $stripped = self::stripDecoration($line);

                if (!str_starts_with($stripped, '@')) {
                    continue;
                }

                $key = self::jsTagKey($stripped);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Reports what changed outside the comments between two versions of one stylesheet.
     *
     * CSS has only block comments, so the whole file is compared the way a `<style>` body
     * is: the comments are removed by the quote-aware stripper and the rest compares byte
     * for byte.
     *
     * @return list<string> one message per difference
     * @throws CommentDiffParseError when a comment or a string is never closed
     */
    public static function compareStyleSheet(string $before, string $after): array
    {
        if ($before === $after) {
            return [];
        }

        return self::compareStyle($before, $after, 1, 'stylesheet');
    }

    /**
     * Reports what changed outside the comment lines between two versions of one file.
     *
     * Whole comment lines are dropped and every other line, blank lines and lines carrying
     * a trailing comment included, is compared byte for byte in order. This is stricter
     * than tokenizing on purpose: a shell script, a unit file and a Rust source have no
     * tokenizer here, and a rule that could tell a trailing comment from the code beside
     * it would be a second parser to get wrong.
     *
     * @return list<string> one message per difference
     * @throws CommentDiffParseError when a block comment is never closed
     * @throws CommentDiffToolError when the language has no comment syntax here
     */
    public static function compareLines(string $before, string $after, string $language): array
    {
        if ($before === $after) {
            return [];
        }

        return self::compareCodeLines(
            self::codeLines($before, $language),
            self::codeLines($after, $language),
        );
    }

    /**
     * Names the comment syntax one path is read with, or null when there is none for it.
     *
     * A file with no extension is matched by its lowercased basename, which is how
     * `Dockerfile` is recognized.
     */
    public static function lineLanguage(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($extension !== '' && isset(self::LINE_COMMENT_SYNTAX[$extension])) {
            return $extension;
        }

        $name = strtolower(basename($path));

        return $extension === '' && isset(self::LINE_COMMENT_SYNTAX[$name]) ? $name : null;
    }

    /**
     * Returns the lines that are not comment lines, with the line each one sits on.
     *
     * A block comment's own delimiter lines are judged by the line-marker rule like any
     * other line, so a PowerShell opener and both Rust delimiters are compared while the
     * lines between them are not. A block can therefore be rewritten but not added or
     * removed, and a session that needs to do either reports it.
     *
     * @return list<array{line: int, text: string}>
     * @throws CommentDiffParseError when a block comment is never closed
     * @throws CommentDiffToolError when the language has no comment syntax here
     */
    public static function codeLines(string $source, string $language): array
    {
        $syntax = self::LINE_COMMENT_SYNTAX[$language] ?? null;

        if ($syntax === null) {
            throw new CommentDiffToolError(sprintf('"%s" has no comment syntax here.', $language));
        }

        $kept = [];
        $inBlock = false;

        foreach (explode("\n", $source) as $index => $text) {
            $trimmed = trim($text);

            if ($syntax['block'] !== null) {
                [$open, $close] = $syntax['block'];

                if ($inBlock) {
                    if ($trimmed !== $close) {
                        continue;
                    }

                    $inBlock = false;
                } elseif ($trimmed === $open) {
                    $inBlock = true;
                }
            }

            if (self::isLineComment($text, $syntax['markers'])) {
                continue;
            }

            $kept[] = ['line' => $index + 1, 'text' => $text];
        }

        if ($inBlock) {
            throw new CommentDiffParseError('a block comment is never closed.');
        }

        return $kept;
    }

    /**
     * Says whether one line opens with a line-comment marker and nothing else.
     *
     * @param list<string> $markers
     */
    private static function isLineComment(string $text, array $markers): bool
    {
        $body = ltrim($text);

        foreach ($markers as $marker) {
            if (!str_starts_with($body, $marker)) {
                continue;
            }

            if ($marker === '#' && (str_starts_with($body, '#!') || str_starts_with($body, '#['))) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Describes where two lists of non-comment lines part.
     *
     * @param list<array{line: int, text: string}> $before
     * @param list<array{line: int, text: string}> $after
     * @return list<string>
     */
    private static function compareCodeLines(array $before, array $after): array
    {
        $limit = min(count($before), count($after));

        for ($i = 0; $i < $limit; $i++) {
            if ($before[$i]['text'] === $after[$i]['text']) {
                continue;
            }

            return [sprintf(
                'line %d changed: %s became %s',
                $after[$i]['line'],
                self::quote($before[$i]['text']),
                self::quote($after[$i]['text']),
            )];
        }

        if (count($before) === count($after)) {
            return [];
        }

        $extra = count($after) > count($before) ? $after[$limit] : $before[$limit];

        return [sprintf(
            'line %d: the file %s %d line(s) outside the comments, starting with %s',
            $extra['line'],
            count($after) > count($before) ? 'gained' : 'lost',
            abs(count($after) - count($before)),
            self::quote($extra['text']),
        )];
    }

    /**
     * Returns the tokens that carry meaning, dropping comments, whitespace and inline HTML.
     *
     * The open and close tags are compared without their trailing whitespace, because the
     * tokenizer folds the newline after `<?php` into the tag's own text and a rewritten
     * header moves it. Inline HTML is compared by {@see markup()} instead, which reads the
     * comments inside a script or style block rather than the bytes.
     *
     * @return list<array{name: string, text: string, line: int}>
     * @throws CommentDiffParseError
     */
    public static function codeTokens(string $source): array
    {
        $kept = [];

        foreach (self::tokenize($source) as $token) {
            if ($token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])) {
                continue;
            }

            $text = $token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG])
                ? rtrim($token->text)
                : $token->text;

            $kept[] = ['name' => $token->getTokenName() ?? '?', 'text' => $text, 'line' => $token->line];
        }

        return $kept;
    }

    /**
     * Counts the docblock lines that begin with a tag, keyed by what must not change.
     *
     * @return array<string, int>
     * @throws CommentDiffParseError
     */
    public static function tagLines(string $source): array
    {
        $counts = [];

        foreach (self::comments($source, true) as $comment) {
            foreach (explode("\n", $comment) as $line) {
                $stripped = self::stripDecoration($line);

                if (!str_starts_with($stripped, '@')) {
                    continue;
                }

                $key = self::tagKey($stripped);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Counts the tool-read markers in every comment of the file.
     *
     * @return array<string, int>
     * @throws CommentDiffParseError
     */
    public static function markers(string $source): array
    {
        $counts = [];
        $text = implode("\n", self::comments($source, false));

        foreach (self::MARKER_PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches) === false) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $key = self::collapse($match);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Returns the raw text of each comment.
     *
     * @return list<string>
     * @throws CommentDiffParseError
     */
    private static function comments(string $source, bool $docOnly): array
    {
        $wanted = $docOnly ? [T_DOC_COMMENT] : [T_DOC_COMMENT, T_COMMENT];
        $texts = [];

        foreach (self::tokenize($source) as $token) {
            if ($token->is($wanted)) {
                $texts[] = $token->text;
            }
        }

        return $texts;
    }

    /**
     * Tokenizes one PHP source, turning a parse error into a value the CLI reports.
     *
     * @return array<PhpToken>
     * @throws CommentDiffParseError
     */
    private static function tokenize(string $source): array
    {
        try {
            return PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (\ParseError $error) {
            throw new CommentDiffParseError($error->getMessage(), 0, $error);
        }
    }

    /**
     * Compares two token streams and describes the first place they part.
     *
     * @param list<array{name: string, text: string, line: int}> $before
     * @param list<array{name: string, text: string, line: int}> $after
     * @return list<string>
     */
    private static function compareCode(array $before, array $after): array
    {
        $limit = min(count($before), count($after));

        for ($i = 0; $i < $limit; $i++) {
            if ($before[$i] === $after[$i]) {
                continue;
            }

            if ($before[$i]['name'] === $after[$i]['name'] && $before[$i]['text'] === $after[$i]['text']) {
                continue;
            }

            return [sprintf(
                'code changed at line %d: %s %s became %s %s',
                $after[$i]['line'],
                $before[$i]['name'],
                self::quote($before[$i]['text']),
                $after[$i]['name'],
                self::quote($after[$i]['text']),
            )];
        }

        if (count($before) === count($after)) {
            return [];
        }

        $extra = count($after) > count($before) ? $after[$limit] : $before[$limit];

        return [sprintf(
            'code changed at line %d: the file %s %d token(s), starting with %s %s',
            $extra['line'],
            count($after) > count($before) ? 'gained' : 'lost',
            abs(count($after) - count($before)),
            $extra['name'],
            self::quote($extra['text']),
        )];
    }

    /**
     * Splits the inline HTML of one source into the pieces that compare differently.
     *
     * A script block holding JavaScript is a `script` piece, a style block is a `style`
     * piece, and everything else in the document is `markup` and compares byte for byte.
     * Each PHP run stands in the document as {@see CommentDiff::PHP_RUN_PLACEHOLDER}, so a
     * block that spans one still has a body a tokenizer can read.
     *
     * @return list<array{kind: string, body: string, line: int}>
     * @throws CommentDiffParseError
     */
    private static function markup(string $source): array
    {
        [$document, $marks] = self::inlineHtmlDocument($source);
        $pieces = [];
        $cursor = 0;

        foreach (self::embeddedBlocks($document) as [$kind, $start, $end]) {
            $pieces[] = [
                'kind' => 'markup',
                'body' => substr($document, $cursor, $start - $cursor),
                'line' => self::lineAt($marks, $document, $cursor),
            ];
            $pieces[] = [
                'kind' => $kind,
                'body' => substr($document, $start, $end - $start),
                'line' => self::lineAt($marks, $document, $start),
            ];
            $cursor = $end;
        }

        $pieces[] = [
            'kind' => 'markup',
            'body' => substr($document, $cursor),
            'line' => self::lineAt($marks, $document, $cursor),
        ];

        return $pieces;
    }

    /**
     * Rebuilds what lies outside `<?php ... ?>` as one document.
     *
     * Everything outside the PHP is a run of `T_INLINE_HTML` tokens with the PHP between
     * them, and a script block that interpolates a value spans several. The marks carry the
     * source line of each chunk, because a PHP run occupies lines the document does not.
     *
     * @return array{0: string, 1: list<array{0: int, 1: int}>} the document, and the
     *         offset and source line of each chunk
     * @throws CommentDiffParseError
     */
    private static function inlineHtmlDocument(string $source): array
    {
        $document = '';
        $marks = [];
        $runs = 0;
        $inPhp = false;

        foreach (self::tokenize($source) as $token) {
            if ($token->is(T_INLINE_HTML)) {
                $marks[] = [strlen($document), $token->line];
                $document .= $token->text;
                $inPhp = false;
                continue;
            }

            if ($inPhp) {
                continue;
            }

            $inPhp = true;
            $marks[] = [strlen($document), $token->line];
            $document .= sprintf(self::PHP_RUN_PLACEHOLDER, $runs);
            $runs++;
        }

        return [$document, $marks];
    }

    /**
     * Finds the script and style bodies in one inline HTML document.
     *
     * A body ends at the first `</script>` or `</style>`, which is where an HTML parser
     * ends it too, so a closer inside a string literal is not a case that arises.
     *
     * @return list<array{0: string, 1: int, 2: int}> the kind, and the body's offsets
     */
    private static function embeddedBlocks(string $document): array
    {
        $pattern = '~<(script|style)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*?)</\1\s*>~is';

        if (preg_match_all($pattern, $document, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $blocks = [];

        foreach ($matches as $match) {
            $kind = strtolower($match[1][0]);

            if ($match[3][0] === '') {
                continue;
            }

            if ($kind === 'script' && !self::isJavaScript($match[2][0])) {
                continue;
            }

            $start = (int) $match[3][1];
            $blocks[] = [$kind, $start, $start + strlen($match[3][0])];
        }

        return $blocks;
    }

    /**
     * Says whether a script element's attributes declare a JavaScript body.
     */
    private static function isJavaScript(string $attributes): bool
    {
        if (preg_match('~\btype\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $attributes, $match) !== 1) {
            return true;
        }

        $type = $match[1] . ($match[2] ?? '') . ($match[3] ?? '');
        $type = strtolower(trim(explode(';', $type)[0]));

        return $type === '' || in_array($type, self::JAVASCRIPT_TYPES, true);
    }

    /**
     * Returns the source line one offset of the document sits on.
     *
     * @param list<array{0: int, 1: int}> $marks
     */
    private static function lineAt(array $marks, string $document, int $offset): int
    {
        $line = 1;
        $from = 0;

        foreach ($marks as [$markOffset, $markLine]) {
            if ($markOffset > $offset) {
                break;
            }

            $line = $markLine;
            $from = $markOffset;
        }

        return $line + substr_count(substr($document, $from, $offset - $from), "\n");
    }

    /**
     * Compares two inline HTML documents piece by piece.
     *
     * @param list<array{kind: string, body: string, line: int}> $before
     * @param list<array{kind: string, body: string, line: int}> $after
     * @return list<string>
     * @throws CommentDiffParseError
     * @throws CommentDiffToolError
     */
    private static function compareMarkup(array $before, array $after): array
    {
        if (count($before) !== count($after)) {
            return [sprintf(
                'inline HTML changed: the file held %d script or style block(s) and now holds %d',
                intdiv(count($before) - 1, 2),
                intdiv(count($after) - 1, 2),
            )];
        }

        foreach ($before as $index => $piece) {
            $other = $after[$index];

            if ($piece['kind'] !== $other['kind']) {
                return [sprintf(
                    'inline HTML changed at line %d: a %s block became a %s block',
                    $other['line'],
                    $piece['kind'],
                    $other['kind'],
                )];
            }

            if ($piece['body'] === $other['body']) {
                continue;
            }

            $problems = match ($piece['kind']) {
                'script' => self::compareJsTokens(
                    self::javaScriptTokens($piece['body']),
                    self::javaScriptTokens($other['body']),
                    'script block',
                    $other['line'],
                ),
                'style' => self::compareStyle($piece['body'], $other['body'], $other['line']),
                default => self::compareBytes($piece['body'], $other['body'], $other['line']),
            };

            if ($problems !== []) {
                return $problems;
            }
        }

        return [];
    }

    /**
     * Compares two style bodies once their comments are gone.
     *
     * @return list<string>
     * @throws CommentDiffParseError
     */
    private static function compareStyle(string $before, string $after, int $line, string $what = 'style block'): array
    {
        $strippedBefore = self::stripStyleComments($before);
        $strippedAfter = self::stripStyleComments($after);

        if ($strippedBefore === $strippedAfter) {
            return [];
        }

        return self::compareBytes($strippedBefore, $strippedAfter, $line, $what);
    }

    /**
     * Removes the comments from a style body and collapses the space they leave.
     *
     * CSS has only block comments. The scan tracks quoted strings, because a `/*` inside
     * one is content rather than a comment. Whitespace outside a string collapses to one
     * space, so a deleted comment line is not a difference.
     *
     * @throws CommentDiffParseError when a comment or a string is never closed
     */
    private static function stripStyleComments(string $css): string
    {
        $length = strlen($css);
        $out = '';
        $i = 0;

        while ($i < $length) {
            $char = $css[$i];

            if ($char === '"' || $char === "'") {
                $end = self::endOfStyleString($css, $i);
                $out .= substr($css, $i, $end - $i);
                $i = $end;
                continue;
            }

            if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $close = strpos($css, '*/', $i + 2);

                if ($close === false) {
                    throw new CommentDiffParseError('a style block holds a comment that is never closed.');
                }

                $out .= ' ';
                $i = $close + 2;
                continue;
            }

            if (strspn($css, " \t\r\n", $i, 1) === 1) {
                $out .= ' ';
                $i += strspn($css, " \t\r\n", $i);
                continue;
            }

            $out .= $char;
            $i++;
        }

        return trim((string) preg_replace('~ +~', ' ', $out));
    }

    /**
     * Returns the offset just past a quoted string in a style body.
     *
     * @throws CommentDiffParseError when the string is never closed
     */
    private static function endOfStyleString(string $css, int $start): int
    {
        $quote = $css[$start];
        $length = strlen($css);
        $i = $start + 1;

        while ($i < $length) {
            if ($css[$i] === '\\') {
                $i += 2;
                continue;
            }

            if ($css[$i] === $quote) {
                return $i + 1;
            }

            $i++;
        }

        throw new CommentDiffParseError('a style block holds a string that is never closed.');
    }

    /**
     * Describes where two pieces of text part.
     *
     * @return list<string>
     */
    private static function compareBytes(string $before, string $after, int $line, string $what = 'inline HTML'): array
    {
        if ($before === $after) {
            return [];
        }

        $common = 0;
        $limit = min(strlen($before), strlen($after));

        while ($common < $limit && $before[$common] === $after[$common]) {
            $common++;
        }

        return [sprintf(
            '%s changed at line %d: %s became %s',
            $what,
            $line + substr_count(substr($after, 0, $common), "\n"),
            self::quote(substr($before, $common, 60)),
            self::quote(substr($after, $common, 60)),
        )];
    }

    /**
     * Describes where two JavaScript token lists part.
     *
     * @param list<array{kind: string, text: string}> $before
     * @param list<array{kind: string, text: string}> $after
     * @return list<string>
     */
    private static function compareJsTokens(array $before, array $after, string $what, int $line): array
    {
        $where = $line === 0 ? $what : sprintf('%s at line %d', $what, $line);
        $limit = min(count($before), count($after));

        for ($i = 0; $i < $limit; $i++) {
            if ($before[$i] === $after[$i]) {
                continue;
            }

            return [sprintf(
                'JavaScript %s changed at token %d: %s %s became %s %s',
                $where,
                $i,
                $before[$i]['kind'],
                self::quote($before[$i]['text']),
                $after[$i]['kind'],
                self::quote($after[$i]['text']),
            )];
        }

        if (count($before) === count($after)) {
            return [];
        }

        $extra = count($after) > count($before) ? $after[$limit] : $before[$limit];

        return [sprintf(
            'JavaScript %s changed at token %d: the block %s %d token(s), starting with %s %s',
            $where,
            $limit,
            count($after) > count($before) ? 'gained' : 'lost',
            abs(count($after) - count($before)),
            $extra['kind'],
            self::quote($extra['text']),
        )];
    }

    /**
     * Tokenizes one JavaScript source through tools/js-tokens.mjs.
     *
     * @return list<array{kind: string, text: string}>
     * @throws CommentDiffToolError when Node is absent or the source does not tokenize
     */
    private static function javaScriptTokens(string $source): array
    {
        return self::javaScriptScan($source)['tokens'];
    }

    /**
     * Reads one JavaScript source as its tokens and its comments.
     *
     * @return array{tokens: list<array{kind: string, text: string}>, comments: list<string>}
     * @throws CommentDiffToolError when Node is absent or the source does not tokenize
     */
    private static function javaScriptScan(string $source): array
    {
        $node = self::nodeBinary();
        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $process = @proc_open([$node, __DIR__ . '/js-tokens.mjs'], $descriptors, $pipes);

        if ($process === false) {
            throw new CommentDiffToolError(sprintf(
                '%s could not be started, and a script block cannot be compared without it.',
                $node,
            ));
        }

        fwrite($pipes[0], $source);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        if ($status !== 0) {
            throw new CommentDiffToolError(trim($error) !== ''
                ? trim($error)
                : sprintf('tools/js-tokens.mjs exited %d without a message.', $status));
        }

        $decoded = json_decode($out, true);

        if (!is_array($decoded) || !isset($decoded['tokens']) || !isset($decoded['comments'])) {
            throw new CommentDiffToolError('tools/js-tokens.mjs did not write a token array.');
        }

        /** @var array{tokens: list<array{kind: string, text: string}>, comments: list<string>} $decoded */
        return $decoded;
    }

    /**
     * Names the Node binary that runs the tokenizer.
     *
     * `COMMENT_DIFF_NODE` overrides it, which is how a box that keeps Node off `PATH`
     * points at one and how `CommentOnlyDiffTest` reaches the branch a machine with Node
     * installed can never enter.
     */
    private static function nodeBinary(): string
    {
        $binary = getenv('COMMENT_DIFF_NODE');

        return is_string($binary) && trim($binary) !== '' ? trim($binary) : 'node';
    }

    /**
     * Compares two multisets and names every key whose count moved.
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @return list<string>
     */
    private static function compareCounts(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        sort($keys);
        $problems = [];

        foreach ($keys as $key) {
            $was = $before[$key] ?? 0;
            $now = $after[$key] ?? 0;

            if ($was === $now) {
                continue;
            }

            if ($now === 0) {
                $problems[] = sprintf('removed: %s', $key);
                continue;
            }

            if ($was === 0) {
                $problems[] = sprintf('added: %s', $key);
                continue;
            }

            $problems[] = sprintf('count changed from %d to %d: %s', $was, $now, $key);
        }

        return $problems;
    }

    /**
     * Reduces one tag line to the part that must survive a rewrite.
     *
     * A described tag keeps its tag name, its type and its variable name. A targeted tag
     * keeps its target. A prose tag keeps the tag alone. An ignore marker keeps the marker
     * and its error identifiers. Every other tag line is kept whole, with runs of
     * whitespace collapsed so a reflow is not a difference.
     */
    private static function tagKey(string $line): string
    {
        if (preg_match('~^@(?:phpstan-ignore|codeCoverageIgnore)~', $line) === 1) {
            foreach (self::MARKER_PATTERNS as $pattern) {
                if (preg_match($pattern, $line, $match) === 1) {
                    return self::collapse($match[0]);
                }
            }
        }

        if (preg_match('~^@([A-Za-z0-9_-]+)[ \t]*(.*)$~s', $line, $match) !== 1) {
            return self::collapse($line);
        }

        $tag = $match[1];
        $rest = $match[2];
        $lower = strtolower($tag);

        if (in_array($lower, self::PROSE_TAGS, true)) {
            return '@' . $tag;
        }

        if (in_array($lower, self::TARGETED_TAGS, true)) {
            $words = preg_split('~\s~', trim($rest), 2);
            $target = $words === false ? '' : $words[0];

            return self::collapse('@' . $tag . ($target === '' ? '' : ' ' . $target));
        }

        $base = (string) preg_replace('~^(?:phpstan|psalm)-~', '', $lower);

        if (!in_array($base, self::DESCRIBED_TAGS, true)) {
            return self::collapse($line);
        }

        [$type, $offset] = self::leadingType($rest);
        $key = '@' . $tag . ' ' . $type;

        if ($base === 'param' || $base === 'param-out' || $base === 'var') {
            $remainder = ltrim(substr($rest, $offset));

            if (preg_match('~^(?:\.\.\.)?&?\$[A-Za-z_]\w*~', $remainder, $name) === 1) {
                $key .= ' ' . $name[0];
            }
        }

        return self::collapse($key);
    }

    /**
     * Reduces one JSDoc tag line to the part that must survive a rewrite.
     *
     * A described tag keeps its name, its type and its parameter name. A targeted tag keeps
     * its target. Every other tag line is kept whole.
     */
    private static function jsTagKey(string $line): string
    {
        if (preg_match('~^@([A-Za-z0-9_-]+)[ \t]*(.*)$~s', $line, $match) !== 1) {
            return self::collapse($line);
        }

        $tag = $match[1];
        $rest = $match[2];
        $lower = strtolower($tag);

        if (in_array($lower, self::JS_TARGETED_TAGS, true)) {
            $words = preg_split('~\s~', trim($rest), 2);
            $target = $words === false ? '' : $words[0];

            return self::collapse('@' . $tag . ($target === '' ? '' : ' ' . $target));
        }

        if (!in_array($lower, self::JS_DESCRIBED_TAGS, true)) {
            return self::collapse($line);
        }

        [$type, $offset] = self::bracedType($rest);
        $name = in_array($lower, self::JS_NAMED_TAGS, true)
            ? self::leadingName(ltrim(substr($rest, $offset)))
            : '';

        return self::collapse('@' . $tag . ' ' . $type . ' ' . $name);
    }

    /**
     * Splits a brace-delimited JSDoc type off the front of a tag line.
     *
     * Braces are counted rather than matched to the first `}`, so `{{width: number}}` and
     * `{Record<string, {a: number}>}` each read as one type. A line whose type is absent or
     * never closed has an empty type, which is still part of the key, so adding or removing
     * the braces is a difference.
     *
     * @return array{0: string, 1: int} the type, and the offset just past it
     */
    private static function bracedType(string $rest): array
    {
        if (($rest[0] ?? '') !== '{') {
            return ['', 0];
        }

        $length = strlen($rest);
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            if ($rest[$i] === '{') {
                $depth++;
                continue;
            }

            if ($rest[$i] !== '}') {
                continue;
            }

            $depth--;

            if ($depth === 0) {
                return [substr($rest, 0, $i + 1), $i + 1];
            }
        }

        return ['', 0];
    }

    /**
     * Returns the parameter name at the front of what follows a JSDoc type.
     *
     * An optional parameter is written `[name]` or `[name=default]`, and the brackets and
     * the default belong to the name, because each says something the description does not.
     * A tag that names nothing, `@returns` among them, has an empty name.
     */
    private static function leadingName(string $remainder): string
    {
        if (($remainder[0] ?? '') !== '[') {
            $words = preg_split('~\s~', $remainder, 2);

            return $words === false ? '' : $words[0];
        }

        $length = strlen($remainder);
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            if ($remainder[$i] === '[') {
                $depth++;
                continue;
            }

            if ($remainder[$i] !== ']') {
                continue;
            }

            $depth--;

            if ($depth === 0) {
                return substr($remainder, 0, $i + 1);
            }
        }

        return $remainder;
    }

    /**
     * Splits the type off the front of a tag line.
     *
     * A space ends the type unless it sits inside brackets or beside a `|`, `&`, `,` or
     * `:`, which is what lets `array{a: int, b: string}` and `int | null` stay one type.
     *
     * @return array{0: string, 1: int} the type, and the offset just past it
     */
    private static function leadingType(string $rest): array
    {
        $length = strlen($rest);
        $type = '';
        $i = 0;
        $depth = 0;

        while ($i < $length) {
            $char = $rest[$i];

            if ($char === '<' || $char === '(' || $char === '{' || $char === '[') {
                $depth++;
                $type .= $char;
                $i++;
                continue;
            }

            if ($char === '>' || $char === ')' || $char === '}' || $char === ']') {
                $depth = max(0, $depth - 1);
                $type .= $char;
                $i++;
                continue;
            }

            if ($char !== ' ' && $char !== "\t") {
                $type .= $char;
                $i++;
                continue;
            }

            $run = strspn($rest, " \t", $i);
            $next = $rest[$i + $run] ?? '';

            if ($next === '') {
                break;
            }

            $previous = $type === '' ? '' : $type[strlen($type) - 1];
            $joiners = ['|', '&', ',', ':'];

            if ($depth === 0 && !in_array($previous, $joiners, true) && !in_array($next, $joiners, true)) {
                break;
            }

            $type .= ' ';
            $i += $run;
        }

        return [rtrim($type), $i];
    }

    /**
     * Removes the comment decoration from one line of a docblock.
     */
    private static function stripDecoration(string $line): string
    {
        $line = trim($line);
        $line = (string) preg_replace('~^/\*\*+~', '', $line);
        $line = (string) preg_replace('~\*+/$~', '', $line);
        $line = ltrim($line);
        $line = (string) preg_replace('~^\*+~', '', $line);

        return trim($line);
    }

    /**
     * Collapses every run of whitespace to one space.
     */
    private static function collapse(string $text): string
    {
        return trim((string) preg_replace('~\s+~', ' ', $text));
    }

    /**
     * Renders one token's text for a message, shortened when it is a whole heredoc.
     */
    private static function quote(string $text): string
    {
        $text = self::collapse($text);

        if (strlen($text) > 60) {
            $text = substr($text, 0, 57) . '...';
        }

        return '"' . $text . '"';
    }
}

/**
 * Thrown when the comparison cannot be made.
 *
 * The CLI turns either subclass into exit code 2. A comparison that could not run is never
 * a pass, because a version with no token stream would otherwise read as unchanged.
 */
abstract class CommentDiffError extends \RuntimeException {}

/**
 * Thrown when a version of a file is not parsable.
 */
final class CommentDiffParseError extends CommentDiffError {}

/**
 * Thrown when the JavaScript tokenizer cannot answer.
 *
 * Node missing and a source that does not tokenize land here alike, because both leave the
 * guard unable to say whether a script block's code moved.
 */
final class CommentDiffToolError extends CommentDiffError {}
