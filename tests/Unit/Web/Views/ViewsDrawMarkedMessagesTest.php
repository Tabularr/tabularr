<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A view draws a message, a notice, a reason, a detail, an error, a summary, a hint, a note, a
 * warning, a description, or a sentence in an element's body with `OptionName::marked()`, because
 * such a text may carry a name in its {@see \App\Core\Utils\NameMark}, which `ViewEscape::escape()`
 * drops, so the name would read as plain words. `escape()` stays where the text goes into an
 * attribute, or into a `<textarea>`, an `<option>`, or a `<title>`, which draw no markup, because a
 * mark is dropped there on purpose.
 */
final class ViewsDrawMarkedMessagesTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    /** The kinds of text that can carry a marked name, as a word in the drawn value's name. */
    private const string PROSE = '/message|notice|reason|detail|error|summary|hint|note|warning|description|sentence/i';

    /** Names that hold one of those words but name no text: an element's id, a count, a flag, a class, or a file. */
    private const string NOT_TEXT = '/(?:id|ids|count|counts|class|classes|tone|icon|key|keys|url|level|kind|code|codes|status|total|bytes|seconds|file)$|^(?:is|has|show|shows)[A-Z_]/i';

    /** Calls that only change a text's type or spaces, whose argument is the value drawn. */
    private const array WRAPPERS = ['cast', 'tostring', 'tostringornull', 'trim', 'rtrim', 'ltrim', 'ucfirst', 'lcfirst', 'strval'];

    /** Calls that make a number of their argument, which is no text. */
    private const array NUMBERS = ['toint', 'tofloat', 'intval', 'count', 'countformatter'];

    public function testEveryProseTextInAnElementsBodyIsDrawnWithItsMarks(): void
    {
        $found = [];
        foreach (self::views() as $relative => $source) {
            foreach (self::bodyEscapesOfProse($source) as [$line, $argument]) {
                $found[] = $relative . ':' . $line . ' ' . $argument;
            }
        }

        self::assertSame([], $found, 'These draw a text that may carry a marked name with ViewEscape::escape(), which drops the mark. Draw it with OptionName::marked(), which escapes the rest of the text as escape() does.');
    }

    /** The scanner tells an element's body from an attribute, from markup-free elements, and from a number. */
    public function testTheScannerFindsABodyAndLeavesAnAttribute(): void
    {
        $source = <<<'PHP'
            <p class="a"><?= ViewEscape::escape($message) ?></p>
            <p data-tooltip="<?= ViewEscape::escape($message) ?>">x</p>
            <textarea><?= ViewEscape::escape($error) ?></textarea>
            <?= Callout::html(ViewEscape::escape($error)) ?>
            <?php echo '<span title="' . ViewEscape::escape($reason) . '">' . ViewEscape::escape($reason) . '</span>'; ?>
            <span id="<?= ViewEscape::escape($errorId) ?>"><?= ViewEscape::escape(Cast::toInt($summary['titles'] ?? 0)) ?></span>
            <div<?php if ($a): ?> data-x="<?= ViewEscape::escape($note) ?>"<?php endif; ?>><?= ViewEscape::escape($entry->description) ?></div>
            <p><?= ViewEscape::escape(Listing::moreSentence($count, $fate)) ?> <?= ViewEscape::escape(Cast::toString($row['reason'] ?? '')) ?> <?= ViewEscape::escape(DetailPanel::initials($name)) ?></p>
            PHP;

        self::assertSame(
            [[1, '$message'], [4, '$error'], [5, '$reason'], [7, '$entry->description'], [8, 'Listing::moreSentence($count, $fate)'], [8, "Cast::toString(\$row['reason'] ?? '')"]],
            self::bodyEscapesOfProse($source),
        );
    }

    /**
     * Every `ViewEscape::escape()` of a prose text in an element's body, as its line and its argument.
     *
     * @return list<array{int, string}>
     */
    private static function bodyEscapesOfProse(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $html = '';
        $hits = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $html .= $token[1];
                continue;
            }
            if (!self::isEscapeCall($tokens, $i)) {
                continue;
            }
            [$argument, $names, $end] = self::argument($tokens, $i + 3);
            $line = is_array($token) ? $token[2] : 0;
            $before = self::stringBefore($tokens, $i);
            $i = $end;
            if (!self::isProse($names) || self::inAttribute($html, $before) || self::inPlainElement($html)) {
                continue;
            }
            $hits[] = [$line, $argument];
        }

        return $hits;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function isEscapeCall(array $tokens, int $i): bool
    {
        $name = $tokens[$i];
        if (!is_array($name) || !in_array($name[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            || !str_ends_with($name[1], 'ViewEscape')) {
            return false;
        }
        $colon = $tokens[$i + 1] ?? null;
        $method = $tokens[$i + 2] ?? null;

        return is_array($colon) && $colon[0] === T_DOUBLE_COLON && is_array($method) && $method[1] === 'escape'
            && ($tokens[$i + 3] ?? null) === '(';
    }

    /**
     * The argument's source, the names that say what the drawn value is, and the index of its
     * closing parenthesis. The names are those outside any call's own arguments: the variables,
     * properties, methods, constants, and string keys that make up the value, as `message` in
     * `$entry->message` or `moreSentence` in `Listing::moreSentence($n)`. A wrapper that only
     * changes the type or the spaces, such as `Cast::toString()` or `trim()`, gives the names of
     * what it wraps. A value after `??` is a fallback and never the text itself.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return array{string, list<string>, int}
     */
    private static function argument(array $tokens, int $open): array
    {
        $depth = 0;
        $source = '';
        $byDepth = [];
        $fallback = [];
        $count = count($tokens);
        for ($j = $open; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                unset($fallback[$depth]);
                $depth--;
                if ($depth === 0) {
                    return [trim($source), self::valueNames($byDepth), $j];
                }
            }
            if ($j > $open) {
                $source .= $text;
            }
            if (is_array($token) && $token[0] === T_COALESCE) {
                $fallback[$depth] = true;
            }
            if (($fallback[$depth] ?? false) || !is_array($token)) {
                continue;
            }
            if (in_array($token[0], [T_VARIABLE, T_STRING], true)) {
                $byDepth[$depth][] = ltrim($token[1], '$');
            } elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$j - 1] ?? null) === '[') {
                $byDepth[$depth][] = trim($token[1], '\'"');
            }
        }

        return [trim($source), self::valueNames($byDepth), $count - 1];
    }

    /**
     * The names of the value at the outermost level that holds more than wrappers, or none for a
     * value a call makes into a number.
     *
     * @param array<int, list<string>> $byDepth
     * @return list<string>
     */
    private static function valueNames(array $byDepth): array
    {
        ksort($byDepth);
        foreach ($byDepth as $names) {
            $lower = array_map('strtolower', $names);
            if (array_intersect($lower, self::NUMBERS) !== []) {
                return [];
            }
            $own = array_values(array_filter($names, static fn(string $name): bool => !in_array(strtolower($name), self::WRAPPERS, true)));
            if ($own !== []) {
                return $own;
            }
        }

        return [];
    }

    /**
     * Whether the value drawn is a prose text: its last name, as `message` in `$entry->message`,
     * names one, because a name before it says only where the value comes from.
     *
     * @param list<string> $names
     */
    private static function isProse(array $names): bool
    {
        $last = end($names);

        return $last !== false && preg_match(self::PROSE, $last) === 1 && preg_match(self::NOT_TEXT, $last) !== 1;
    }

    /**
     * The string literal a concatenation joins in front of the call, as `'<span title="'` in
     * `'<span title="' . ViewEscape::escape($x)`, or null when the call is not joined to one.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function stringBefore(array $tokens, int $i): ?string
    {
        $j = $i - 1;
        while ($j >= 0 && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j--;
        }
        if (($tokens[$j] ?? null) !== '.') {
            return null;
        }
        $j--;
        while ($j >= 0 && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j--;
        }
        $literal = $tokens[$j] ?? null;

        return is_array($literal) && $literal[0] === T_CONSTANT_ENCAPSED_STRING ? substr($literal[1], 1, -1) : null;
    }

    /**
     * Whether the call writes into an attribute: inside a tag of the page's HTML, or after a joined
     * string that opens an attribute's value.
     */
    private static function inAttribute(string $html, ?string $before): bool
    {
        if ($before !== null) {
            return self::insideTag($before) || preg_match('/=\s*["\']$/', $before) === 1;
        }

        return self::insideTag($html);
    }

    private static function insideTag(string $html): bool
    {
        $open = strrpos($html, '<');
        $close = strrpos($html, '>');

        return $open !== false && ($close === false || $open > $close);
    }

    /** Whether the call writes into a `<textarea>`, an `<option>`, or a `<title>`, which draw no markup. */
    private static function inPlainElement(string $html): bool
    {
        foreach (['textarea', 'option', 'title'] as $element) {
            $open = strripos($html, '<' . $element);
            if ($open !== false && stripos($html, '</' . $element, $open) === false) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> Each view's source, by its path under the views folder. */
    private static function views(): array
    {
        $root = (string) realpath(self::VIEWS);
        $views = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $views[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($views);

        return $views;
    }
}
