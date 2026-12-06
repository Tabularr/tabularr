<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

/**
 * Reads a view for the echoes of `ViewEscape::escape()` that name a value in a sentence or show a
 * path, for `NamesInSentencesAreIsolatedTest`.
 *
 * The view's HTML is followed character by character, so an echo inside a tag or an attribute is
 * not in a sentence, and one inside an inline element such as `<strong>` or `<code>` still is. A
 * block element, such as a paragraph or a table cell, ends the sentence. A variable that the view
 * fills from a path display helper, such as `$folderLabel = $showPath($folder)`, is a shown path
 * wherever the view echoes it, whatever its name says.
 */
final class IsolatedValueEchoes
{
    /** The finding for a name in a sentence. */
    public const string NAME_FINDING = 'names a value in a sentence without ViewEscape::name()';

    /** The finding for a shown path. */
    public const string PATH_FINDING = 'shows a path without ViewEscape::shownPath()';

    /** The elements that continue the text around them, so a name inside one is still in its sentence. */
    private const array INLINE = ['a', 'abbr', 'b', 'bdi', 'code', 'em', 'i', 'kbd', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u'];

    /** A call that turns a path into the text a page shows. */
    private const string PATH_DISPLAY = '/\$show(?:Host)?Path\(|PathNormalizer::forDisplay\(/';

    /** What stands in the text for an echoed value, which is neither a word nor a space. */
    private const string ECHO = "\x01";

    /** The text of the current block so far. */
    private string $before = '';

    /** @var list<array{index: int, line: int, value: string, before: string, after: string}> The names of the block that wait to learn the text after them. */
    private array $waiting = [];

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
     * Each echo of `ViewEscape::escape()` in a view that names a value in a sentence or shows a
     * path, in the order the view writes them.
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
                        } else {
                            $this->addText($char);
                        }
                    } elseif ($state === 'tag') {
                        if ($char === '>') {
                            $state = 'text';
                            preg_match('/^\/?([a-zA-Z][a-zA-Z0-9]*)/', $tag, $element);
                            if (!in_array(strtolower($element[1] ?? ''), self::INLINE, true)) {
                                $this->endBlock();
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
            if ($state === 'text' && preg_match('/^\s*ViewEscape::escape\((.*)\)\s*;?\s*$/s', $expression, $escaped) === 1) {
                $value = trim($escaped[1]);
                if (preg_match($this->path, $value) === 1 || in_array($value, $this->pathVariables, true)) {
                    $this->found[$i] = ['line' => $token[2], 'value' => $value, 'finding' => self::PATH_FINDING];
                } elseif (preg_match($this->name, $value) === 1) {
                    $this->waiting[] = ['index' => $i, 'line' => $token[2], 'value' => $value, 'before' => $this->before, 'after' => ''];
                }
            }
            $this->addText(self::ECHO);
        }
        $this->endBlock();
    }

    private function addText(string $text): void
    {
        $this->before .= $text;
        foreach (array_keys($this->waiting) as $key) {
            $this->waiting[$key]['after'] .= $text;
        }
    }

    /** Records each waiting name that words stand beside, and starts a new block. */
    private function endBlock(): void
    {
        foreach ($this->waiting as $name) {
            if (preg_match('/[\p{L}"“(:]\s*$/u', $name['before']) === 1 || preg_match('/^\s*[\p{L}"”):]/u', $name['after']) === 1) {
                $this->found[$name['index']] = ['line' => $name['line'], 'value' => $name['value'], 'finding' => self::NAME_FINDING];
            }
        }
        $this->waiting = [];
        $this->before = '';
    }
}
