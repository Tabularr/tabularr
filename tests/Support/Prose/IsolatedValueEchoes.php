<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

/**
 * Reads a view for the echoes of `ViewEscape::escape()` that show a name or a path, for
 * `NamesAndPathsAreIsolatedTest`.
 *
 * The view's HTML is followed character by character, so an echo inside a tag or an attribute is
 * not shown as text and is passed, and every echo in the text is read, whether words stand beside
 * it or it stands alone, as a library chip or a group header does. A variable that the view fills
 * from a path display helper, such as `$folderLabel = $showPath($folder)`, is a shown path
 * wherever the view echoes it, whatever its name says.
 */
final class IsolatedValueEchoes
{
    /** The finding for a shown name. */
    public const string NAME_FINDING = 'shows a name without ViewEscape::name()';

    /** The finding for a shown path. */
    public const string PATH_FINDING = 'shows a path without ViewEscape::shownPath()';

    /**
     * The elements whose content is text alone, which an isolating `<bdi>` cannot enter, such as
     * an option of a select.
     */
    private const array TEXT_ONLY = ['option', 'textarea', 'title'];

    /** A call that turns a path into the text a page shows. */
    private const string PATH_DISPLAY = '/\$show(?:Host)?Path\(|PathNormalizer::forDisplay\(/';

    /** @var array<int, array{line: int, value: string, finding: string}> What was found, keyed by the echo's token. */
    private array $found = [];

    /** @var list<string> The variables the view fills from a path display helper, such as `$folderLabel`. */
    private array $pathVariables = [];

    /**
     * @param string $name An expression that ends in the name of a thing a person names.
     * @param string $path An expression that shows a path.
     */
    private function __construct(
        private readonly string $name,
        private readonly string $path,
    ) {}

    /**
     * Each echo of `ViewEscape::escape()` in a view's text that shows a name or a path, in the
     * order the view writes them.
     *
     * @return list<array{line: int, value: string, finding: string}>
     */
    public static function in(string $source, string $namePattern, string $pathPattern): array
    {
        $scan = new self($namePattern, $pathPattern);
        if (preg_match_all('/(\$\w+)\s*=(?!=)([^;]*);/', $source, $assignments, PREG_SET_ORDER) > 0) {
            foreach ($assignments as $assignment) {
                if (preg_match(self::PATH_DISPLAY, $assignment[2]) === 1) {
                    $scan->pathVariables[] = $assignment[1];
                }
            }
        }
        $scan->read(token_get_all($source));
        ksort($scan->found);

        return array_values($scan->found);
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private function read(array $tokens): void
    {
        // In the text, in a tag, or in a quoted attribute value.
        $state = 'text';
        $quote = '';
        $tag = '';
        // Whether the text is inside an element whose content is text alone.
        $textOnly = false;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $html = $token[1];
                for ($k = 0, $length = strlen($html); $k < $length; $k++) {
                    $char = $html[$k];
                    if ($state === 'text') {
                        if ($char === '<') {
                            $state = 'tag';
                            $tag = '';
                        }
                    } elseif ($state === 'tag') {
                        if ($char === '>') {
                            $state = 'text';
                            if (preg_match('#^(/?)([a-zA-Z][a-zA-Z0-9]*)#', $tag, $element) === 1 && in_array(strtolower($element[2]), self::TEXT_ONLY, true)) {
                                $textOnly = $element[1] === '';
                            }
                        } elseif ($char === '"' || $char === "'") {
                            $state = 'attribute';
                            $quote = $char;
                        } else {
                            $tag .= $char;
                        }
                    } elseif ($char === $quote) {
                        $state = 'tag';
                    }
                }
                continue;
            }
            if (!is_array($token) || $token[0] !== T_OPEN_TAG_WITH_ECHO) {
                continue;
            }
            $expression = '';
            for ($j = $i + 1; $j < $count; $j++) {
                $part = $tokens[$j];
                if (is_array($part) && $part[0] === T_CLOSE_TAG) {
                    break;
                }
                $expression .= is_array($part) ? $part[1] : $part;
            }
            if ($state !== 'text' || $textOnly) {
                continue;
            }
            foreach (self::escapedValues($expression) as $n => $value) {
                // Each echo's findings keep the echo's place, and the order of its calls after it.
                $key = $i * 100 + $n;
                if (preg_match($this->path, $value) === 1 || in_array($value, $this->pathVariables, true)) {
                    $this->found[$key] = ['line' => $token[2], 'value' => $value, 'finding' => self::PATH_FINDING];
                } elseif (preg_match($this->name, $value) === 1) {
                    $this->found[$key] = ['line' => $token[2], 'value' => $value, 'finding' => self::NAME_FINDING];
                }
            }
        }
    }

    /**
     * The value of each `ViewEscape::escape()` call in an echo, wherever it stands in the echo, so
     * a name the echo writes in one branch of a choice, such as `$name !== '' ? ViewEscape::escape($name)
     * : '<em>Untitled library</em>'`, is read as well as one the echo writes alone.
     *
     * @return list<string>
     */
    private static function escapedValues(string $expression): array
    {
        $values = [];
        $call = 'ViewEscape::escape(';
        $offset = 0;
        while (($start = strpos($expression, $call, $offset)) !== false) {
            $open = $start + strlen($call);
            $depth = 1;
            $end = $open;
            for ($length = strlen($expression); $end < $length && $depth > 0; $end++) {
                $depth += match ($expression[$end]) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
            }
            $values[] = trim(substr($expression, $open, $end - $open - 1));
            $offset = $end;
        }

        return $values;
    }
}
