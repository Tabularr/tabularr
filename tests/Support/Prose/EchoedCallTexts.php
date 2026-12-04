<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

/**
 * The sentences a class builds that a view shows as a sentence, read from the class, so a short
 * sentence of a presenter names its controls with their marks as a view's own text does.
 *
 * A view echoes such a sentence escaped, as `ViewEscape::escape($change->help())`, or with its marks,
 * as `$change->helpHtml()`, inside a paragraph or an element whose class names a description, a
 * help line, a note, a lead, or a purpose. The guard finds the class of the call through the view's
 * imports and the types it gives its variables, and reads each sentence the method's string literals
 * hold. A literal of a method with marks is the text between two of its marks, so a name written
 * plain beside a marked one is found too. A call whose class the view does not name is listed, so
 * the view gives its variable a type the guard can follow.
 */
final class EchoedCallTexts
{
    /** An element whose content is a sentence when it has no class that says so: a paragraph. */
    private const array SENTENCE_ELEMENTS = ['p'];

    /** A class that says its element holds a sentence. */
    private const string SENTENCE_CLASS = '/class="[^"]*(?:desc|help|hint|note|lead|purpose|intro|summary|explain|caption|empty)[^"]*"/i';

    /** Elements whose content is a value or a name of its own, never a sentence of a description. */
    private const array VALUE_ELEMENTS = ['td', 'th', 'button', 'a', 'label', 'option', 'code', 'strong', 'b', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'title'];

    /**
     * @param list<MarkupText> $texts      The sentences of the methods the views echo into a sentence element.
     * @param list<string>     $unresolved Each call a view echoes there whose class it does not name, as `file:line expression`.
     */
    private function __construct(
        public readonly array $texts,
        public readonly array $unresolved,
    ) {}

    public static function fromRepository(string $repository): self
    {
        $texts = [];
        $unresolved = [];
        $read = [];
        $root = str_replace('\\', '/', (string) realpath($repository));
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repository . '/src/Web/Views', \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($views as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $item->getPathname());
            }
        }
        sort($files);
        foreach ($files as $path) {
            $file = ltrim(substr($path, strlen(str_replace('\\', '/', $repository))), '/');
            foreach (self::calls((string) file_get_contents($path)) as $call) {
                if ($call['class'] === null) {
                    $unresolved[] = $file . ':' . $call['line'] . ' ' . $call['expression'];
                    continue;
                }
                $key = $call['class'] . '::' . $call['method'];
                if (isset($read[$key]) || !method_exists($call['class'], $call['method'])) {
                    continue;
                }
                $read[$key] = true;
                array_push($texts, ...self::sentencesOf(new \ReflectionMethod($call['class'], $call['method']), $root));
            }
        }

        return new self($texts, $unresolved);
    }

    /**
     * Each call of a method that a view echoes into a sentence element, with the class the view
     * gives it, or null when the view names none.
     *
     * @return list<array{class: class-string|null, method: string, line: int, expression: string}>
     */
    public static function calls(string $source): array
    {
        $types = self::types($source);
        $calls = [];
        foreach (self::echoes($source) as [$expression, $offset, $escaped]) {
            if (!self::inSentenceElement($source, $offset)) {
                continue;
            }
            if (preg_match_all('/(?:\$(\w+)|\b([A-Z]\w*)(?:::[A-Z]\w*)?)\s*(?:->|::)\s*(\w+)\s*\(/', $expression, $found, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($found as $call) {
                $method = $call[3];
                // A call echoed with its marks is read only when it says so by its name, because
                // any other call echoed raw, such as a badge or an icon, writes markup, not a sentence.
                if ((!$escaped && !str_ends_with($method, 'Html')) || in_array($method, ['html', 'escape', 'format', 'url', 'value'], true)) {
                    continue;
                }
                $class = $call[1] !== '' ? ($types['$' . $call[1]] ?? null) : self::resolve($call[2], $types);
                $calls[] = [
                    'class'      => $class,
                    'method'     => $method,
                    'line'       => substr_count($source, "\n", 0, $offset) + 1,
                    'expression' => trim((string) preg_replace('/\s+/', ' ', $expression)),
                ];
            }
        }

        return $calls;
    }

    /**
     * Each echo of a view: the expression `ViewEscape::escape()` takes, or the expression of a
     * `<?=` that is no escape, with its offset and whether it is escaped.
     *
     * @return list<array{0: string, 1: int, 2: bool}>
     */
    private static function echoes(string $source): array
    {
        $echoes = [];
        if (preg_match_all('/ViewEscape::escape\(/', $source, $hits, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($hits[0] as [$hit, $offset]) {
                $echoes[] = [self::balanced($source, $offset + strlen($hit)), $offset, true];
            }
        }
        if (preg_match_all('/<\?=\s*(?!ViewEscape::)/', $source, $hits, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($hits[0] as [$hit, $offset]) {
                $end = strpos($source, '?>', $offset);
                $echoes[] = [substr($source, $offset + strlen($hit), ($end === false ? strlen($source) : $end) - $offset - strlen($hit)), $offset, false];
            }
        }
        usort($echoes, static fn(array $a, array $b): int => $a[1] <=> $b[1]);

        return $echoes;
    }

    /** The expression from `$start` to the parenthesis that closes the one before it. */
    private static function balanced(string $source, int $start): string
    {
        $depth = 1;
        $length = strlen($source);
        for ($end = $start; $end < $length && $depth > 0; $end++) {
            $depth += match ($source[$end]) {
                '('     => 1,
                ')'     => -1,
                default => 0,
            };
        }

        return substr($source, $start, $end - $start - 1);
    }

    /** Whether the nearest element that opens before `$offset` holds a sentence. */
    private static function inSentenceElement(string $source, int $offset): bool
    {
        $before = substr($source, max(0, $offset - 800), min(800, $offset));
        if (preg_match_all('/<([a-z][\w-]*)\b((?:[^>"]|"[^"]*")*)>/', $before, $tags, PREG_SET_ORDER) === 0) {
            return false;
        }
        $tag = $tags[count($tags) - 1];
        // An echo inside the tag itself, as an attribute's value, is no text of the element.
        if (preg_match('/<[a-z][\w-]*\b(?:[^>"]|"[^"]*")*$/', $before) === 1) {
            return false;
        }
        if (in_array($tag[1], self::VALUE_ELEMENTS, true)) {
            return false;
        }

        return in_array($tag[1], self::SENTENCE_ELEMENTS, true) || preg_match(self::SENTENCE_CLASS, $tag[2]) === 1;
    }

    /**
     * The class of each variable a view types: by a `@var` or `@param` tag, by a list of a class
     * that a `foreach` walks, by `X::cases()`, by `instanceof`, by a fallback to an enum case, by a
     * closure's typed parameter, and by the declared return type of the call that sets it.
     *
     * @return array<string, class-string> The class, keyed by the variable with its `$`, and the imports, keyed by their short name.
     */
    private static function types(string $source): array
    {
        $types = [];
        if (preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER) > 0) {
            foreach ($uses as $use) {
                $short = ($use[2] ?? '') !== '' ? $use[2] : substr((string) strrchr('\\' . $use[1], '\\'), 1);
                if (class_exists($use[1]) || interface_exists($use[1])) {
                    $types[$short] = $use[1];
                }
            }
        }
        $lists = [];
        // A shape's key that holds a list of a class, such as `array{titles: list<CompareTitleRow>} $review`.
        if (preg_match_all('/@(?:var|param)\s+array\{(.*?)\}\s+\$(\w+)/', $source, $shapes, PREG_SET_ORDER) > 0) {
            foreach ($shapes as [, $shape, $name]) {
                if (preg_match_all('/(\w+):\s*list<([\w\\\\]+)>/', $shape, $keys, PREG_SET_ORDER) > 0) {
                    foreach ($keys as [, $key, $element]) {
                        $lists[$name . "['" . $key . "']"] = $element;
                    }
                }
            }
        }
        if (preg_match_all('/@(?:var|param)\s+([^\s$]+)\s+\$(\w+)/', $source, $tagged, PREG_SET_ORDER) > 0) {
            foreach ($tagged as [, $type, $name]) {
                if (preg_match('/^(?:list|array|iterable)<(?:[^,<>]+,\s*)?\??([\w\\\\]+)>$/', $type, $element) === 1) {
                    $lists[$name] = $element[1];
                } elseif (($class = self::resolve(preg_replace('/^\?|\|null$|^null\|/', '', $type) ?? '', $types)) !== null) {
                    $types['$' . $name] = $class;
                }
            }
        }
        // Each typing below may read a variable an earlier one typed, so the source is read in order.
        $patterns = [
            '/foreach\s*\(\s*\$(\w+(?:\[\'\w+\'\])?)\s+as\s+(?:\$\w+\s*=>\s*)?\$(\w+)\s*\)/'         => 'list',
            '/foreach\s*\(\s*([A-Z]\w*)::cases\(\)\s+as\s+(?:\$\w+\s*=>\s*)?\$(\w+)\s*\)/'           => 'cases',
            '/\$(\w+)\s*=\s*[^;]*?\binstanceof\s+([A-Z]\w*)/'                                        => 'instanceof',
            '/\$(\w+)\s*=\s*(?:[^;]*\?\?\s*)?([A-Z]\w*)::[A-Z][a-z]\w*\s*;/'                          => 'case',
            '/(?:fn|function)\s*\(\s*\??([A-Z]\w*)\s+\$(\w+)/'                                        => 'closure',
            '/\$(\w+)\s*=\s*(?:\$(\w+)\s*->|([A-Z]\w*)::)\s*(\w+)\s*\([^;]*\)\s*;/'                    => 'returns',
        ];
        $matches = [];
        foreach ($patterns as $pattern => $kind) {
            if (preg_match_all($pattern, $source, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
                foreach ($found as $hit) {
                    // A group that did not take part reads as empty, so every kind reads five groups.
                    $matches[] = [$hit[0][1], $kind, array_pad(array_map(static fn(array $group): string => $group[0], $hit), 5, '')];
                }
            }
        }
        usort($matches, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($matches as [, $kind, $hit]) {
            [$variable, $class] = match ($kind) {
                'list'       => [$hit[2], isset($lists[$hit[1]]) ? self::resolve($lists[$hit[1]], $types) : null],
                'cases', 'closure' => [$hit[2], self::resolve($hit[1], $types)],
                'instanceof', 'case' => [$hit[1], self::resolve($hit[2], $types)],
                'returns'    => [$hit[1], self::returnOf($hit[2] !== '' ? ($types['$' . $hit[2]] ?? null) : self::resolve($hit[3], $types), $hit[4])],
            };
            if ($class !== null && !isset($types['$' . $variable])) {
                $types['$' . $variable] = $class;
            }
        }

        return $types;
    }

    /**
     * @param array<string, class-string> $types
     * @return class-string|null
     */
    private static function resolve(string $name, array $types): ?string
    {
        $class = $types[$name] ?? (str_contains($name, '\\') ? ltrim($name, '\\') : null);

        return $class !== null && (class_exists($class) || interface_exists($class)) ? $class : null;
    }

    /**
     * @param class-string|null $class
     * @return class-string|null
     */
    private static function returnOf(?string $class, string $method): ?string
    {
        if ($class === null || !method_exists($class, $method)) {
            return null;
        }
        $type = new \ReflectionMethod($class, $method)->getReturnType();
        $name = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;

        return $name === 'self' || $name === 'static' ? $class : ($name !== null && (class_exists($name) || interface_exists($name)) ? $name : null);
    }

    /**
     * Each sentence the string literals of the method hold.
     *
     * @return list<MarkupText>
     */
    private static function sentencesOf(\ReflectionMethod $method, string $root): array
    {
        $path = str_replace('\\', '/', (string) $method->getFileName());
        if (!str_starts_with($path, $root . '/src/')) {
            return [];
        }
        $file = substr($path, strlen($root) + 1);
        $lines = file($path) ?: [];
        $start = (int) $method->getStartLine();
        $body = implode('', array_slice($lines, $start - 1, (int) $method->getEndLine() - $start + 1));
        $texts = [];
        foreach (token_get_all('<?php ' . $body) as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $literal = $token[1][0] === "'"
                ? str_replace(['\\\\', "\\'"], ['\\', "'"], substr($token[1], 1, -1))
                : stripcslashes(substr($token[1], 1, -1));
            if (preg_match('/<[a-zA-Z\/]/', $literal) === 1 || !MarkupTexts::isSentence($literal)) {
                continue;
            }
            $texts[] = new MarkupText($file, 'class sentence', $literal, [[0, $start + $token[2] - 1]]);
        }

        return $texts;
    }
}
