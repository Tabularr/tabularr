<?php

declare(strict_types=1);

namespace Tests\Support\Web;

/**
 * Finds every native `title` a view or a presenter writes, whatever it says, outside
 * `ValueTitle`.
 *
 * The browser shows a native `title` late, in its own font, on one unstyled line, and never on
 * a keyboard focus. Help is a `data-tooltip` or a help icon, and a native `title` is only for
 * a value a reader sees clipped, written through `ValueTitle`, which marks the element with
 * `data-title-value` so the checks that run when a page is drawn can tell a value from help.
 * The scanner reads where a `title` is written and never what it says, so no test has to know
 * a message.
 *
 * It reads a PHP file as tokens and reports four shapes:
 *
 *  - a `title=` attribute in the markup between PHP blocks, quoted, or unquoted before an echo.
 *  - a `title=` attribute in a PHP string, which covers a concatenation, a `sprintf` format,
 *    an interpolated string, and a heredoc.
 *  - a `'title'` key in an attribute array: the value of a presenter's attribute argument such
 *    as `attributes:` or `label:`, an array assigned to a variable whose name says it holds
 *    attributes, or a write of that key into one.
 *  - `data-title-value` written by hand rather than by `ValueTitle`.
 *
 * A `title=` counts after whitespace or at the start of a piece, and before a quote or the end
 * of the piece, so a selector such as `[title]`, a `data-title` attribute, a `name="title"`, an
 * SVG `<title>` element, and prose such as "title = name" in a sentence or an SQL clause pass.
 * Comments are prose, both PHP's and HTML's. An attribute array built in one function and
 * handed to another under a name that does not say so is out of reach, and the view tests'
 * renderer catches what it renders.
 */
final class NativeTitleScanner
{
    public const string NATIVE_TITLE = 'native-title';
    public const string HAND_MARK = 'hand-mark';

    /**
     * `title=` as an attribute: followed by a quote, or by the end of a piece that opens a tag
     * before it, which is where an echo or a concatenation takes over. A log line such as
     * `'the action failed title=' . $id` opens no tag, so it passes.
     */
    private const string TITLE_ATTRIBUTE = '/(?:^|\s)title\s*=\s*\\\\?["\']|<[a-zA-Z][^<>]*\stitle\s*=\s*$/i';

    /** The mark `ValueTitle` writes beside a value's title. */
    private const string VALUE_MARK = '/data-title-value/i';

    /**
     * The named arguments of the presenters that take an element's attributes as an array, such
     * as `Badge::html(attributes:)`, `ToggleSwitch::html(label:)` and `DataTable` cells.
     */
    private const array ATTRIBUTE_ARGUMENTS = ['attributes', 'label', 'input', 'hidden', 'cellAttributes', 'fillAttributes'];

    /** A variable name that says it holds an element's attributes. */
    private const string ATTRIBUTE_VARIABLE = '/^\$\w*attr/i';

    /** How many files every scan so far has read, the floor a guard checks. */
    private int $filesRead = 0;

    public function filesRead(): int
    {
        return $this->filesRead;
    }

    /**
     * Every native title in one PHP file.
     *
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    public function scanFile(string $path, string $label): array
    {
        $this->filesRead++;
        $source = (string) file_get_contents($path);
        $lines = explode("\n", $source);
        $tokens = token_get_all($source);
        $findings = [];

        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            if ($id === T_INLINE_HTML) {
                $text = (string) preg_replace_callback(
                    '/<!--.*?-->/s',
                    static fn(array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
                    $text,
                );
                $findings = array_merge($findings, $this->readPieces($text, $line, $label, $lines));
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $literal = $id === T_CONSTANT_ENCAPSED_STRING ? substr($text, 1, -1) : $text;
                $findings = array_merge($findings, $this->readPieces($literal, $line, $label, $lines, false));
            }
        }

        $findings = array_merge($findings, $this->attributeArrayKeys($tokens, $label, $lines));
        usort($findings, static fn(array $a, array $b): int => [$a['line'], $a['kind']] <=> [$b['line'], $b['kind']]);

        return $findings;
    }

    /**
     * The titles and hand-written marks in one piece of markup.
     *
     * Inline markup is read one line at a time, so the start of a line counts as whitespace
     * and the end of a line before an echo counts as the end of a piece.
     *
     * @param list<string> $lines
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    private function readPieces(string $text, int $firstLine, string $label, array $lines, bool $byLine = true): array
    {
        $findings = [];
        $pieces = $byLine ? explode("\n", $text) : [$text];
        $line = $firstLine;
        foreach ($pieces as $piece) {
            $pieceLine = $line;
            if (!$byLine) {
                // A string's own line is where its attribute sits, which is not its first line
                // when the string runs over several.
                if (preg_match(self::TITLE_ATTRIBUTE, $piece, $match, PREG_OFFSET_CAPTURE) === 1) {
                    $pieceLine = $line + substr_count($piece, "\n", 0, (int) $match[0][1]);
                }
            }
            if (preg_match(self::TITLE_ATTRIBUTE, $piece) === 1) {
                $findings[] = $this->finding($label, $pieceLine, self::NATIVE_TITLE, $lines);
            }
            if (preg_match(self::VALUE_MARK, $piece) === 1) {
                $findings[] = $this->finding($label, $pieceLine, self::HAND_MARK, $lines);
            }
            $line += $byLine ? 1 : substr_count($piece, "\n");
        }

        return $findings;
    }

    /**
     * Each `'title'` key in an array that becomes an element's attributes.
     *
     * An `attributes:` argument runs to the comma or the bracket that ends it, and an
     * assignment to an attribute variable runs to its semicolon. Inside either, a `'title'`
     * followed by `=>` is a key. A write such as `$attributes['title'] = …` is one too.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @param list<string> $lines
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    private function attributeArrayKeys(array $tokens, string $label, array $lines): array
    {
        $code = array_values(array_filter(
            $tokens,
            static fn(array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $findings = [];
        $count = count($code);
        for ($i = 0; $i < $count; $i++) {
            $token = $code[$i];
            if (!is_array($token)) {
                continue;
            }
            $end = null;
            if ($token[0] === T_STRING && in_array($token[1], self::ATTRIBUTE_ARGUMENTS, true) && ($code[$i + 1] ?? null) === ':') {
                $end = [',', ')', ']'];
            } elseif ($token[0] === T_VARIABLE && preg_match(self::ATTRIBUTE_VARIABLE, $token[1]) === 1) {
                $next = $code[$i + 1] ?? null;
                if ($next === '=' || (is_array($next) && $next[0] === T_CONCAT_EQUAL)) {
                    $end = [';'];
                } elseif ($next === '[' && $this->isTitleString($code[$i + 2] ?? null) && ($code[$i + 3] ?? null) === ']' && ($code[$i + 4] ?? null) === '=') {
                    $findings[] = $this->finding($label, $token[2], self::NATIVE_TITLE, $lines);
                }
            }
            if ($end === null) {
                continue;
            }
            $depth = 0;
            for ($j = $i + 2; $j < $count; $j++) {
                $inner = $code[$j];
                if (in_array($inner, ['(', '[', '{'], true) || (is_array($inner) && in_array($inner[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif (in_array($inner, [')', ']', '}'], true)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($depth === 0 && in_array($inner, $end, true)) {
                    break;
                }
                $arrow = $code[$j + 1] ?? null;
                if ($this->isTitleString($inner) && is_array($arrow) && $arrow[0] === T_DOUBLE_ARROW && is_array($inner)) {
                    $findings[] = $this->finding($label, $inner[2], self::NATIVE_TITLE, $lines);
                }
            }
        }

        return $findings;
    }

    /** @param array{0: int, 1: string, 2: int}|string|null $token */
    private function isTitleString(array|string|null $token): bool
    {
        return is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
            && strtolower(substr($token[1], 1, -1)) === 'title';
    }

    /**
     * @param list<string> $lines
     * @return array{file: string, line: int, kind: string, text: string}
     */
    private function finding(string $label, int $line, string $kind, array $lines): array
    {
        return [
            'file' => $label,
            'line' => $line,
            'kind' => $kind,
            'text' => trim(substr(trim($lines[$line - 1] ?? ''), 0, 140)),
        ];
    }

    /**
     * One finding per line, for a failure message somebody has to act on.
     *
     * @param list<array{file: string, line: int, kind: string, text: string}> $findings
     */
    public static function describe(array $findings): string
    {
        return implode("\n  ", array_map(
            static fn(array $f): string => $f['file'] . ':' . $f['line'] . ' [' . $f['kind'] . ']  ' . $f['text'],
            $findings,
        ));
    }
}
