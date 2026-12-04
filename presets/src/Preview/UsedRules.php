<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use Dom\HTMLDocument;

/**
 * Keeps of a stylesheet only what a drawing can use: the rules whose selectors can match an element
 * of a drawing, and the custom properties those rules, the frame's own stylesheet, and the drawings'
 * own styles read.
 *
 * A selector can match when every class, id, and attribute it asks for is one some drawing has. That
 * keeps a rule when in doubt, because the names come from every drawing together and a selector's
 * `:not()`, `:is()`, `:where()`, and `:has()` ask for nothing. A drawing of a submitted preset can show
 * any icon and any color of Tabularr's, so the names hold every icon and color as well as what the
 * drawings of the build and of the `DrawingCorpus` use.
 */
final class UsedRules
{
    /** The at-rules whose rules are kept one by one. Every other at-rule, such as a font face or keyframes, stays whole. */
    private const array GROUPS = ['media', 'supports', 'layer', 'container'];

    /** @var array<string, true> */
    private array $classes = [];

    /** @var array<string, true> */
    private array $attributes = [];

    /** @var array<string, true> */
    private array $ids = [];

    /** @var array<string, true> The custom properties a drawing reads or a stylesheet beside this one reads. */
    private array $properties = [];

    /** @var list<string> The beginnings of custom properties that always stay, such as a color's soft fill. */
    private array $prefixes = [];

    /**
     * Adds what a drawing uses: the classes, ids, and attributes of its elements, and the custom
     * properties its own styles read.
     */
    public function addDrawing(string $html): void
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($document->getElementsByTagName('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $this->attributes[strtolower($attribute->name)] = true;
            }
            foreach ($element->classList as $class) {
                if (is_string($class)) {
                    $this->classes[$class] = true;
                }
            }
            if ($element->id !== '') {
                $this->ids[$element->id] = true;
            }
            $this->readsProperties($element->getAttribute('style') ?? '');
        }
    }

    /**
     * Adds classes a drawing can carry that no drawing of the build shows, such as an icon a submitted
     * preset names.
     *
     * @param iterable<string> $classes
     */
    public function addClasses(iterable $classes): void
    {
        foreach ($classes as $class) {
            $this->classes[$class] = true;
        }
    }

    /**
     * Keeps every custom property whose name begins with one of these, such as `--style-red` with its
     * `--style-red-fill`, because a submitted preset can name a color no drawing of the build shows.
     *
     * @param iterable<string> $names Names without their dashes.
     */
    public function addPropertyFamilies(iterable $names): void
    {
        foreach ($names as $name) {
            $this->prefixes[] = '--' . $name;
        }
    }

    /** Adds the custom properties a stylesheet beside this one reads, such as the frame's own. */
    public function addReader(string $css): void
    {
        $this->readsProperties($css);
    }

    /**
     * What the drawings use, so that a process of its own can hand them to the build.
     *
     * @return array{classes: list<string>, attributes: list<string>, ids: list<string>, properties: list<string>}
     */
    public function names(): array
    {
        return [
            'classes'    => array_map(strval(...), array_keys($this->classes)),
            'attributes' => array_map(strval(...), array_keys($this->attributes)),
            'ids'        => array_map(strval(...), array_keys($this->ids)),
            'properties' => array_map(strval(...), array_keys($this->properties)),
        ];
    }

    /**
     * Adds what another process collected with `names()`.
     *
     * @param array{classes: list<string>, attributes: list<string>, ids: list<string>, properties: list<string>} $names
     */
    public function addNames(array $names): void
    {
        $this->classes    += array_fill_keys($names['classes'], true);
        $this->attributes += array_fill_keys($names['attributes'], true);
        $this->ids        += array_fill_keys($names['ids'], true);
        $this->properties += array_fill_keys($names['properties'], true);
    }

    /** The stylesheet with only the rules and custom properties a drawing can use. */
    public function keep(string $css): string
    {
        $rules = $this->rules(self::withoutComments($css));
        $read  = $this->properties;
        self::collect($rules, $read);
        $defined = [];
        self::definitions($rules, $defined);
        foreach (array_keys($defined) as $name) {
            if ($this->isFamily($name)) {
                $read[$name] = true;
            }
        }
        // A property that is read keeps the properties its own value reads.
        $queue = array_keys($read);
        while ($queue !== []) {
            $name = (string) array_pop($queue);
            foreach ($defined[$name] ?? [] as $value) {
                foreach (self::reads($value) as $other) {
                    if (!isset($read[$other])) {
                        $read[$other] = true;
                        $queue[]      = $other;
                    }
                }
            }
        }

        return $this->write($rules, $read);
    }

    /**
     * The stylesheet as a tree: each node a rule with its selector and its declarations, an at-rule
     * with the rules inside it, or a text kept as it is.
     *
     * @return list<array{kind: 'rule', selector: string, body: string}|array{kind: 'group', prelude: string, rules: list<mixed>}|array{kind: 'text', text: string}>
     */
    private function rules(string $css): array
    {
        $nodes = [];
        $at    = 0;
        $end   = strlen($css);
        while ($at < $end) {
            [$prelude, $stop] = self::until($css, $at, '{;');
            $prelude = trim($prelude);
            if ($stop >= $end || $css[$stop] === ';') {
                if ($prelude !== '') {
                    $nodes[] = ['kind' => 'text', 'text' => $prelude . ';'];
                }
                $at = $stop + 1;
                continue;
            }
            [$body, $close] = self::until($css, $stop + 1, '}');
            $at             = $close + 1;
            $name           = preg_match('~^@([\w-]+)~', $prelude, $m) === 1 ? strtolower($m[1]) : '';
            $nodes[]        = match (true) {
                in_array($name, self::GROUPS, true) => ['kind' => 'group', 'prelude' => $prelude, 'rules' => $this->rules($body)],
                $name !== ''                        => ['kind' => 'text', 'text' => $prelude . '{' . $body . '}'],
                default                             => ['kind' => 'rule', 'selector' => $prelude, 'body' => $body],
            };
        }

        return array_values(array_filter($nodes, fn(array $node): bool => $node['kind'] !== 'rule' || $this->matches($node['selector'])));
    }

    /**
     * Whether one selector of the list can match: every class, id, and attribute it asks for is one a
     * drawing has. An escaped name is not read, so its selector stays.
     */
    private function matches(string $list): bool
    {
        foreach (self::split($list, ',') as $selector) {
            $selector = self::withoutArguments($selector);
            if (str_contains($selector, '\\')) {
                return true;
            }
            preg_match_all('~\[\s*([\w:-]+)~', $selector, $attributes);
            $selector = (string) preg_replace('~\[[^\]]*\]~', '', $selector);
            preg_match_all('~\.(-?[_a-zA-Z][\w-]*)~', $selector, $classes);
            preg_match_all('~#(-?[_a-zA-Z][\w-]*)~', $selector, $ids);
            if (
                array_diff_key(array_flip($classes[1]), $this->classes) === []
                && array_diff_key(array_flip(array_map(strtolower(...), $attributes[1])), $this->attributes) === []
                && array_diff_key(array_flip($ids[1]), $this->ids) === []
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed>         $rules
     * @param array<string, true> $read
     */
    private static function collect(array $rules, array &$read): void
    {
        foreach ($rules as $node) {
            /** @var array{kind: string, selector?: string, body?: string, rules?: list<mixed>, text?: string} $node */
            match ($node['kind']) {
                'group' => self::collect($node['rules'] ?? [], $read),
                'text'  => $read += array_fill_keys(self::reads($node['text'] ?? ''), true),
                default => array_map(static function (string $declaration) use (&$read): void {
                    if (!str_starts_with(ltrim($declaration), '--')) {
                        $read += array_fill_keys(self::reads($declaration), true);
                    }
                }, self::split($node['body'] ?? '', ';')),
            };
        }
    }

    /**
     * Every value each custom property is given, by its name.
     *
     * @param list<mixed>                 $rules
     * @param array<string, list<string>> $defined
     */
    private static function definitions(array $rules, array &$defined): void
    {
        foreach ($rules as $node) {
            /** @var array{kind: string, body?: string, rules?: list<mixed>} $node */
            if ($node['kind'] === 'group') {
                self::definitions($node['rules'] ?? [], $defined);
            } elseif ($node['kind'] === 'rule') {
                foreach (self::split($node['body'] ?? '', ';') as $declaration) {
                    if (preg_match('~^\s*(--[\w-]+)\s*:(.*)$~s', $declaration, $m) === 1) {
                        $defined[$m[1]][] = $m[2];
                    }
                }
            }
        }
    }

    /**
     * @param list<mixed>         $rules
     * @param array<string, true> $read
     */
    private function write(array $rules, array $read): string
    {
        $css = '';
        foreach ($rules as $node) {
            /** @var array{kind: string, selector?: string, body?: string, prelude?: string, rules?: list<mixed>, text?: string} $node */
            if ($node['kind'] === 'text') {
                $css .= ($node['text'] ?? '') . "\n";
            } elseif ($node['kind'] === 'group') {
                $inner = $this->write($node['rules'] ?? [], $read);
                $css  .= $inner === '' ? '' : ($node['prelude'] ?? '') . " {\n" . $inner . "}\n";
            } else {
                $body = $this->declarations($node['body'] ?? '', $read);
                $css .= $body === '' ? '' : trim($node['selector'] ?? '') . ' {' . $body . "}\n";
            }
        }

        return $css;
    }

    /**
     * A rule's declarations without the custom properties nothing reads. A rule that nests rules
     * stays whole.
     *
     * @param array<string, true> $read
     */
    private function declarations(string $body, array $read): string
    {
        if (str_contains($body, '{')) {
            return $body;
        }
        $kept = [];
        foreach (self::split($body, ';') as $declaration) {
            $name = preg_match('~^\s*(--[\w-]+)\s*:~', $declaration, $m) === 1 ? $m[1] : null;
            if (trim($declaration) !== '' && ($name === null || isset($read[$name]) || $this->isFamily($name))) {
                $kept[] = trim($declaration);
            }
        }

        return implode(';', $kept);
    }

    private function isFamily(string $name): bool
    {
        foreach ($this->prefixes as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix . '-')) {
                return true;
            }
        }

        return false;
    }

    private function readsProperties(string $text): void
    {
        $this->properties += array_fill_keys(self::reads($text), true);
    }

    /**
     * The custom properties a text reads with `var()`.
     *
     * @return list<string>
     */
    private static function reads(string $text): array
    {
        preg_match_all('~var\(\s*(--[\w-]+)~', $text, $found);

        return $found[1];
    }

    /** A selector without the arguments of its functions, such as what `:not()` leaves out. */
    private static function withoutArguments(string $selector): string
    {
        do {
            $selector = (string) preg_replace('~(:{1,2}[\w-]+)\([^()]*\)~', '$1', $selector, -1, $count);
        } while ($count > 0);

        return $selector;
    }

    /**
     * The text from a position to the first of the stop characters outside a string, brackets, and
     * parentheses, with where it stopped.
     *
     * @return array{string, int}
     */
    private static function until(string $css, int $from, string $stops): array
    {
        $depth = 0;
        $end   = strlen($css);
        for ($at = $from; $at < $end; $at++) {
            $char = $css[$at];
            if ($char === '"' || $char === "'") {
                $at = self::stringEnd($css, $at);
            } elseif ($char === '\\') {
                $at++;
            } elseif ($char === '{') {
                if ($depth === 0 && str_contains($stops, '{')) {
                    break;
                }
                $depth++;
            } elseif ($char === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && str_contains($stops, $char)) {
                break;
            }
        }

        return [substr($css, $from, $at - $from), $at];
    }

    /**
     * A list split at a separator outside strings, brackets, and parentheses.
     *
     * @return list<string>
     */
    private static function split(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $end   = strlen($text);
        for ($at = 0; $at < $end; $at++) {
            $char = $text[$at];
            if ($char === '"' || $char === "'") {
                $at = self::stringEnd($text, $at);
            } elseif ($char === '\\') {
                $at++;
            } elseif (str_contains('([{', $char)) {
                $depth++;
            } elseif (str_contains(')]}', $char)) {
                $depth--;
            } elseif ($char === $separator && $depth === 0) {
                $parts[] = substr($text, $start, $at - $start);
                $start   = $at + 1;
            }
        }
        $parts[] = substr($text, $start);

        return $parts;
    }

    /** Where the string that opens at a position closes. */
    private static function stringEnd(string $text, int $open): int
    {
        $quote = $text[$open];
        $end   = strlen($text);
        for ($at = $open + 1; $at < $end; $at++) {
            if ($text[$at] === '\\') {
                $at++;
            } elseif ($text[$at] === $quote) {
                return $at;
            }
        }

        return $end;
    }

    private static function withoutComments(string $css): string
    {
        $out = '';
        $end = strlen($css);
        for ($at = 0; $at < $end; $at++) {
            $char = $css[$at];
            if ($char === '"' || $char === "'") {
                $close = self::stringEnd($css, $at);
                $out  .= substr($css, $at, $close - $at + 1);
                $at    = $close;
            } elseif ($char === '/' && ($css[$at + 1] ?? '') === '*') {
                $close = strpos($css, '*/', $at + 2);
                $at    = $close === false ? $end : $close + 1;
            } else {
                $out .= $char;
            }
        }

        return $out;
    }
}
