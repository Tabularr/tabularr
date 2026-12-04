<?php

declare(strict_types=1);

namespace Site\Markdown;

use Site\View\Html;

/**
 * Colors the code of a fenced block in `console`, `json`, `yaml` and `python`, and the API
 * reference's curl samples as `shell`.
 *
 * Every other language comes back escaped and plain. Each token is a `<span>` whose class
 * `site.css` colors: `k` a key or keyword, `s` a string, `n` a number, `c` a comment or
 * output, and `p` the console prompt, which the copy button leaves out.
 *
 * A value written as `[[/srv/media]]` in any language is a placeholder the reader replaces.
 * It comes back as a `v` span that holds the value alone, so a copy gives a usable command.
 * A mark that reads two ways, such as the shell test `[[ -f x ]]`, stays as written, and
 * `markProblems()` names it, so `ContentChecker` refuses the page or the API sample.
 */
final class Highlighter
{
    /** The class of a placeholder's span, which each copy's markup draws as a value to replace. */
    public const string PLACEHOLDER = 'v';

    /** The private use character that stands in for each placeholder while the tokens are found. */
    private const string MARK = "\u{E000}";

    /** A placeholder: a value with no bracket that starts with no space, on one line. */
    private const string PLACEHOLDER_PATTERN = '/\[\[([^\[\]\s][^\[\]\n]*)\]\]/';

    /** @var array<string, string> One alternation per language, each branch a named class. */
    private const array PATTERNS = [
        'json' => '/(?<k>"(?:\\\\.|[^"\\\\])*"(?=\s*:))|(?<s>"(?:\\\\.|[^"\\\\])*")|(?<n>-?\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b)|(?<l>\b(?:true|false|null)\b)/',
        'yaml' => '/(?<c>#[^\n]*)|(?<k>^[ \t]*(?:- )?[A-Za-z0-9_.-]+(?=:(?:\s|$)))|(?<s>"(?:\\\\.|[^"\\\\\n])*"|\'[^\'\n]*\')|(?<n>\b\d+(?:\.\d+)?\b)|(?<l>\b(?:true|false|null)\b)/m',
        'shell' => '/(?<c>^\s*#[^\n]*)|(?<s>"(?:\\\\.|[^"\\\\])*"|\'[^\']*\')|(?<l>^curl\b)/m',
        'python' => '/(?<c>#[^\n]*)|(?<s>"""[\s\S]*?"""|\'\'\'[\s\S]*?\'\'\'|[rbf]?"(?:\\\\.|[^"\\\\\n])*"|[rbf]?\'(?:\\\\.|[^\'\\\\\n])*\')|(?<l>\b(?:and|as|async|await|break|class|continue|def|elif|else|except|False|finally|for|from|if|import|in|is|lambda|None|not|or|pass|raise|return|True|try|while|with|yield)\b)|(?<n>\b\d+(?:\.\d+)?\b)/',
    ];

    /** The class each named group takes. A literal keyword shares the key color. */
    private const array CLASSES = ['k' => 'k', 's' => 's', 'n' => 'n', 'c' => 'c', 'l' => 'k'];

    public static function highlight(string $language, string $code): string
    {
        $values = [];
        $marked = (string) preg_replace_callback(self::PLACEHOLDER_PATTERN, static function (array $match) use (&$values): string {
            $values[] = $match[1];

            return self::MARK;
        }, $code);

        return (string) preg_replace_callback('/' . self::MARK . '/u', static function () use (&$values): string {
            return '<span class="' . self::PLACEHOLDER . '">' . Html::e((string) array_shift($values)) . '</span>';
        }, self::tokens($language, $marked));
    }

    /**
     * Each line of the code whose placeholder mark reads two ways, with what is wrong and how
     * to write it instead. A line holds one problem at most.
     *
     * @return list<array{line: int, problem: string}> Lines count from 1, the code's first line.
     */
    public static function markProblems(string $code): array
    {
        $problems = [];
        foreach (explode("\n", $code) as $index => $line) {
            $problem = self::lineProblem($line);
            if ($problem !== null) {
                $problems[] = ['line' => $index + 1, 'problem' => $problem];
            }
        }

        return $problems;
    }

    /**
     * The first mark of a line that pairs with nothing, holds a space or a bracket, or nests.
     * A line with none holds only the marks `PLACEHOLDER_PATTERN` pairs.
     */
    private static function lineProblem(string $line): ?string
    {
        $open = null;
        preg_match_all('/\[\[|\]\]/', $line, $marks, PREG_OFFSET_CAPTURE);
        foreach ($marks[0] as [$mark, $at]) {
            if ($mark === '[[' && $open !== null) {
                return 'opens [[ inside a placeholder that is still open. Close the first placeholder with ]], or write literal brackets apart, as [ [';
            }
            if ($mark === '[[') {
                if (preg_match('/\G\s/', $line, $space, 0, $at + 2) === 1) {
                    return 'follows [[ with a space, as the shell test [[ -f file ]] does, and a code block reads [[ as the start of a placeholder. Write a placeholder as [[value]] with no space after [[, and a shell test as [ -f file ] or test -f file';
                }
                $open = $at + 2;
                continue;
            }
            if ($open === null) {
                return 'closes ]] with no [[ before it on the line, and a code block reads ]] as the end of a placeholder. Write literal brackets apart, as ] ], or a placeholder as [[value]] on one line';
            }
            $value = substr($line, $open, $at - $open);
            if ($value === '') {
                return 'writes the empty placeholder [[]], which shows nothing. Write the value between the brackets, or literal brackets apart, as [ [ ] ]';
            }
            if (strpbrk($value, '[]') !== false) {
                return 'writes the placeholder [[' . $value . ']], whose value holds a bracket, so the brackets nest. Write a value with no bracket, and literal brackets apart, as [ [ and ] ]';
            }
            $open = null;
        }

        return $open === null ? null : 'opens [[ and does not close it with ]] on the same line. Write a placeholder as [[value]] on one line, and literal brackets apart, as [ [';
    }

    private static function tokens(string $language, string $code): string
    {
        if ($language === 'console') {
            return self::console($code);
        }

        $pattern = self::PATTERNS[$language] ?? null;
        if ($pattern === null) {
            return Html::e($code);
        }

        $html   = '';
        $offset = 0;
        if (preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === false) {
            return Html::e($code);
        }

        foreach ($matches as $match) {
            [$text, $start] = $match[0];
            if ($text === null || $text === '') {
                continue;
            }

            $html  .= Html::e(substr($code, $offset, $start - $offset));
            $html  .= self::span($match, $text);
            $offset = $start + strlen($text);
        }

        return $html . Html::e(substr($code, $offset));
    }

    /**
     * Marks `$ ` at the start of a line as the prompt, and every other line as output.
     */
    private static function console(string $code): string
    {
        $lines = [];
        foreach (explode("\n", $code) as $line) {
            if (str_starts_with($line, '$ ')) {
                $lines[] = '<span class="p">$ </span>' . Html::e(substr($line, 2));
            } elseif ($line === '') {
                $lines[] = '';
            } else {
                $lines[] = '<span class="c">' . Html::e($line) . '</span>';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int|string, array{0: ?string, 1: int}> $match
     */
    private static function span(array $match, string $text): string
    {
        foreach (self::CLASSES as $group => $class) {
            if (($match[$group][0] ?? null) !== null) {
                return '<span class="' . $class . '">' . Html::e($text) . '</span>';
            }
        }

        return Html::e($text);
    }
}
