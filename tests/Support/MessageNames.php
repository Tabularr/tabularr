<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Finds each name that a message a person reads joins without `LogText::name()` or
 * `LogText::path()`, for NamesInMessagesAreIsolatedTest.
 *
 * A message is the third argument of an `emit()` call, the message of a call to a logger, or the
 * message of a `Result`. A name is an expression whose last word is name, title, folder, file,
 * filename, library, label, path, or dir, and a plural of one, such as `$files`, is a count unless
 * it is the list an `implode()` joins. The message joins a name when it stands between the parts
 * of the text: an operand of a `.` join, a value written into an interpolated string, an argument
 * of `sprintf()` after the format, the list `implode()` joins, a branch of a `?:`, or the whole
 * message. A name that the message only compares, looks up, or hands to another call, such as
 * `$path === ''` or `in_array($folder, $walked)`, is not shown, so it is not a finding.
 * `basename()`, `dirname()`, and the calls that trim or change the case of a name pass it through
 * to the text, and `count()` and its kind turn it into a number.
 */
final class MessageNames
{
    /** A name-like expression that is not an app constant. */
    private const string NAME = '/(?<![A-Z_]::)(?:\$|->|\[\')\w*?(?:name|title|folder|file|filename|library|label|path|dir)(?:\'\])?(?:\(\))?$/i';

    /**
     * A list of names, which an `implode()` joins. Outside one a plural such as `$files` or
     * `getTitles()` is a count, so it is not a name.
     */
    private const string NAMES = '/(?<![A-Z_]::)(?:\$|->|\[\')\w*?(?:name|title|folder|file|filename|library|label|path|dir)s?(?:\'\])?(?:\(\))?$/i';

    /** The logger methods that write a line, each with the place of its message among the arguments. */
    private const array LOGGER_MESSAGE = [
        'echo' => 0,
        'debug' => 0,
        'verbose' => 0,
        'info' => 0,
        'notice' => 0,
        'warning' => 0,
        'error' => 0,
        'detail' => 0,
        'log' => 1,
    ];

    /** The calls that pass a name through to the text they return. */
    private const array PASS_THROUGH = ['basename', 'dirname', 'trim', 'rtrim', 'ltrim', 'ucfirst', 'lcfirst', 'strtolower', 'strtoupper', 'mb_strtolower', 'mb_strtoupper'];

    /** The calls that format their arguments after the first into the text they return. */
    private const array FORMATS = ['sprintf', 'vsprintf'];

    /** The calls that join the list that is their second argument. */
    private const array JOINS = ['implode', 'join'];

    /** The tokens that stand before a name the text joins. */
    private const array BEFORE = ['.', '(', ',', '?', ':', '"', '{'];

    /** The tokens that stand after a name the text joins. */
    private const array AFTER = ['.', ')', ',', ':', '"', '}', '??'];

    private function __construct() {}

    /**
     * Each name a message joins without isolating it.
     *
     * `start` and `end` are the first and the last token of the name, `wrapStart` is the cast before
     * it when there is one, `list` says the name is the list an `implode()` joins, `coalesce` that a
     * `??` follows it, and `interpolated` that it is written inside a string.
     *
     * @return list<array{line: int, expression: string, start: int, end: int, wrapStart: int, list: bool, coalesce: bool, interpolated: bool}>
     */
    public static function in(string $source): array
    {
        $tokens = token_get_all($source);
        $found = [];
        foreach (self::messages($tokens) as [$open, $argument]) {
            foreach (self::namesInMessage($tokens, $open, $argument) as $name) {
                $found[] = $name;
            }
        }
        usort($found, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        return $found;
    }

    /**
     * Each call whose message a person reads, as the index of its opening parenthesis and the
     * place of its message among its arguments.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return list<array{int, int}>
     */
    private static function messages(array $tokens): array
    {
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $method = $tokens[$i + 1] ?? null;
            if (!is_array($method) || ($tokens[$i + 2] ?? null) !== '(') {
                continue;
            }
            if ($token[0] === T_OBJECT_OPERATOR || $token[0] === T_NULLSAFE_OBJECT_OPERATOR) {
                $receiver = $tokens[$i - 1] ?? null;
                if ($method[1] === 'emit') {
                    $calls[] = [$i + 2, 2];
                } elseif (isset(self::LOGGER_MESSAGE[$method[1]]) && is_array($receiver) && preg_match('/logger$/i', $receiver[1]) === 1) {
                    $calls[] = [$i + 2, self::LOGGER_MESSAGE[$method[1]]];
                }
            } elseif ($token[0] === T_DOUBLE_COLON && preg_match('/(?:^|\\\\)Result$/', is_array($tokens[$i - 1] ?? null) ? $tokens[$i - 1][1] : '') === 1) {
                $calls[] = [$i + 2, str_starts_with($method[1], 'successWith') ? 1 : 0];
            }
        }

        return $calls;
    }

    /**
     * The names one message joins. Each open parenthesis, bracket, or brace is a frame, and a
     * frame says whether what stands in it reaches the text.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return list<array{line: int, expression: string, start: int, end: int, wrapStart: int, list: bool, coalesce: bool, interpolated: bool}>
     */
    private static function namesInMessage(array $tokens, int $open, int $messageArgument): array
    {
        $count = count($tokens);
        $found = [];
        $frames = [new MessageNameFrame('message', wanted: $messageArgument, calleeStart: $open)];
        $expression = '';
        $start = -1;
        $end = -1;
        $quoted = false;
        for ($j = $open + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = self::text($token);
            $kind = is_array($token) ? $token[0] : null;
            if ($kind === T_WHITESPACE || $kind === T_COMMENT || $kind === T_DOC_COMMENT) {
                continue;
            }
            if (in_array($kind, [T_VARIABLE, T_STRING, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC], true)) {
                if ($expression === '') {
                    $start = $j;
                }
                $expression .= $text;
                $end = $j;
                continue;
            }
            if ($text === '[' && $expression !== '' && !$quoted) {
                // An array key is part of the expression, as in $row['name'].
                $close = self::closing($tokens, $j);
                $expression .= self::span($tokens, $j, $close);
                $end = $close;
                $j = $close;
                continue;
            }
            if ($text === '[' && $expression !== '' && $quoted) {
                // A key in a string, as in "$row[name]", is written without quotes.
                $close = self::closing($tokens, $j);
                $key = $tokens[$j + 1] ?? '';
                $expression .= is_array($key) && $key[0] === T_STRING && $close === $j + 2 ? "['" . $key[1] . "']" : self::span($tokens, $j, $close);
                $end = $close;
                $j = $close;
                continue;
            }
            if ($text === '(' && $expression !== '') {
                if (self::text($tokens[self::next($tokens, $j)] ?? '') === ')') {
                    // A call with no arguments, such as ->getLabel(), ends the expression it names.
                    $j = self::next($tokens, $j);
                    $expression .= '()';
                    $end = $j;
                    continue;
                }
                $frames[] = new MessageNameFrame('call', strtolower(ltrim($expression, '\\')), calleeStart: $start, calleeText: $expression);
                $expression = '';
                continue;
            }
            if ($expression !== '') {
                self::record($found, $tokens, $frames, $expression, $start, $end, $text, $quoted);
                $expression = '';
            }
            if ($text === '"' || $kind === T_START_HEREDOC || $kind === T_END_HEREDOC) {
                $quoted = !$quoted;
                continue;
            }
            if ($text === '(' || $text === '[' || $text === '{' || $kind === T_CURLY_OPEN || $kind === T_DOLLAR_OPEN_CURLY_BRACES) {
                $before = self::text($tokens[self::previous($tokens, $j)] ?? '');
                $frames[] = new MessageNameFrame(match (true) {
                    $kind === T_CURLY_OPEN || $kind === T_DOLLAR_OPEN_CURLY_BRACES => 'interpolation',
                    $text === '[' => 'index',
                    $text === '{' => 'brace',
                    in_array(strtolower($before), ['match', 'isset', 'empty', 'fn', 'function', 'use', 'array', 'list', 'new'], true) || $before === ')' || $before === ']' => 'index',
                    default => 'group',
                }, calleeStart: $j);
                continue;
            }
            if ($text === ')' || $text === ']' || $text === '}') {
                $frame = array_pop($frames);
                if ($frames === []) {
                    break;
                }
                if ($frame !== null && $frame->kind === 'call' && in_array(self::text($tokens[self::next($tokens, $j)] ?? ''), ['->', '?->'], true)) {
                    // A call whose value the expression goes on with, as in ->get($id)->name.
                    $expression = $frame->calleeText . '(…)';
                    $start = $frame->calleeStart;
                    $end = $j;
                }
                continue;
            }
            if ($text === ',') {
                $frames[count($frames) - 1]->argument++;
            }
        }

        return $found;
    }

    /**
     * Adds the expression that just ended to the findings when it is a name the text joins.
     *
     * @param list<array{line: int, expression: string, start: int, end: int, wrapStart: int, list: bool, coalesce: bool, interpolated: bool}> $found
     * @param list<array{int, string, int}|string> $tokens
     * @param list<MessageNameFrame> $frames
     */
    private static function record(array &$found, array $tokens, array $frames, string $expression, int $start, int $end, string $after, bool $quoted): void
    {
        $shown = self::shown($frames);
        if ($shown === null || preg_match($shown === 'list' ? self::NAMES : self::NAME, $expression) !== 1) {
            return;
        }
        $wrapStart = $start;
        $beforeIndex = self::previous($tokens, $start);
        $before = $tokens[$beforeIndex] ?? '';
        if (is_array($before) && $before[0] === T_STRING_CAST) {
            $wrapStart = $beforeIndex;
            $before = $tokens[self::previous($tokens, $beforeIndex)] ?? '';
        }
        $beforeText = self::text($before);
        $beforeKind = is_array($before) ? $before[0] : null;
        $joinedBefore = in_array($beforeText, self::BEFORE, true) || in_array($beforeKind, [T_ENCAPSED_AND_WHITESPACE, T_CURLY_OPEN, T_START_HEREDOC], true);
        $afterIndex = self::next($tokens, $end);
        $afterToken = $tokens[$afterIndex] ?? '';
        $joinedAfter = in_array($after, self::AFTER, true) || (is_array($afterToken) && in_array($afterToken[0], [T_ENCAPSED_AND_WHITESPACE, T_END_HEREDOC], true));
        if (!$joinedBefore || !$joinedAfter) {
            return;
        }
        $found[] = [
            'line' => is_array($tokens[$start]) ? $tokens[$start][2] : 0,
            'expression' => $expression,
            'start' => $start,
            'end' => $end,
            'wrapStart' => $wrapStart,
            'list' => $shown === 'list',
            'coalesce' => $after === '??',
            'interpolated' => $quoted,
        ];
    }

    /**
     * Whether what stands in the innermost frame reaches the text: `text`, `list` for the list an
     * `implode()` joins, or null.
     *
     * @param list<MessageNameFrame> $frames
     */
    private static function shown(array $frames): ?string
    {
        $shown = null;
        foreach ($frames as $frame) {
            $shown = match ($frame->kind) {
                'message' => $frame->argument === $frame->wanted ? 'text' : null,
                'group', 'brace', 'interpolation' => $shown === 'text' ? 'text' : null,
                'index' => null,
                default => match (true) {
                    $shown !== 'text' => null,
                    in_array($frame->callee, self::PASS_THROUGH, true) => 'text',
                    in_array($frame->callee, self::FORMATS, true) => $frame->argument >= 1 ? 'text' : null,
                    in_array($frame->callee, self::JOINS, true) => $frame->argument === 1 ? 'list' : null,
                    default => null,
                },
            };
            if ($shown === null) {
                return null;
            }
        }

        return $shown;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($j = $open; $j < $count; $j++) {
            $text = self::text($tokens[$j]);
            if ($text === '[' || $text === '(') {
                $depth++;
            } elseif ($text === ']' || $text === ')') {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return $count - 1;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function span(array $tokens, int $from, int $to): string
    {
        $text = '';
        for ($j = $from; $j <= $to; $j++) {
            $text .= self::text($tokens[$j]);
        }

        return $text;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function previous(array $tokens, int $index): int
    {
        do {
            $index--;
        } while ($index > 0 && is_array($tokens[$index]) && in_array($tokens[$index][0], [T_WHITESPACE, T_COMMENT], true));

        return $index;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function next(array $tokens, int $index): int
    {
        $count = count($tokens);
        do {
            $index++;
        } while ($index < $count - 1 && is_array($tokens[$index]) && in_array($tokens[$index][0], [T_WHITESPACE, T_COMMENT], true));

        return $index;
    }

    /** @param array{int, string, int}|string $token */
    private static function text(array|string $token): string
    {
        return is_array($token) ? $token[1] : $token;
    }
}
