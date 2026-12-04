<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every `hx-swap` in the server-rendered views, with the island it belongs to.
 *
 * This is an inventory rather than a rule. Both `innerHTML` and `outerHTML` are valid htmx, so
 * no check can read one attribute and say which mode the island wanted.
 *
 * A wrong mode is neither a syntax error nor harmless. `outerHTML` where `innerHTML` was meant
 * replaces the element the page was aiming at, so the next swap has no target and htmx discards
 * the response with no console error. `innerHTML` where `outerHTML` was meant nests the returned
 * fragment inside a copy of itself, so a list that re-renders itself grows a wrapper per refresh.
 * `none` where either was meant makes a working POST look like a dead button.
 *
 * One row is read per element carrying an `hx-swap`, keyed by the most identifying thing on the
 * same tag: its `id`, else its `hx-target`, else the request attribute that fires it. That key is
 * the island. It is what a reader recognizes, and it is stable under reformatting where a line
 * number is not.
 *
 * Only literal attribute values are read. A mode assembled inside a `<?= … ?>` is decided at
 * render time and is reported as such rather than guessed at, on the same reasoning
 * {@see \Tests\Unit\Web\Views\HxTargetMustNameAnElementThatExistsTest} gives for a PHP-built
 * selector.
 *
 * A presenter writes its element's attributes from a PHP array, so a flat array holding a
 * literal `'hx-swap' => 'mode'` is read as an element too, after the file's tags. Its island
 * comes from the same keys in that array.
 */
final class HxSwapInventory
{
    /**
     * An opening tag, up to the `>` that ends it.
     *
     * Quoted attribute values are stepped over, and so are whole PHP tags. A view writes an
     * attribute whose value is built by an echo, and the `?>` that closes the echo is not the end
     * of the element. Reading it as the end drops every `hx-swap` that sits after a PHP-built
     * attribute on the same element.
     */
    private const string TAG = '/<[a-zA-Z][a-zA-Z0-9-]*(?:<\\?(?:[^?]|\\?(?!>))*\\?>|"[^"]*"|\'[^\']*\'|[^>"\'])*>/s';

    /**
     * Scan a directory of views.
     *
     * @return list<array{file: string, island: string, mode: string}>
     */
    public static function scan(string $viewsDir): array
    {
        $rows = [];

        foreach (self::files($viewsDir) as $file) {
            $code     = (string) file_get_contents($file->getPathname());
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($viewsDir) + 1));

            if (preg_match_all(self::TAG, $code, $tags) === false) {
                continue;
            }

            foreach ($tags[0] as $tag) {
                $mode = self::attribute($tag, 'hx-swap');
                if ($mode === null) {
                    continue;
                }

                $rows[] = [
                    'file'   => $relative,
                    'island' => self::island($tag),
                    'mode'   => $mode,
                ];
            }

            foreach (self::attributeArrays($code) as $attributes) {
                $rows[] = [
                    'file'   => $relative,
                    'island' => self::island($attributes),
                    'mode'   => self::attribute($attributes, 'hx-swap') ?? '(php)',
                ];
            }
        }

        return $rows;
    }

    /**
     * Each PHP array that sets a literal `hx-swap`, rewritten as the attributes of a tag.
     *
     * The array runs from the bracket that opens around the `hx-swap` key to the one that
     * closes it, so a nested array inside it, such as a query, does not end it early. Only its
     * own keys are read. A value that is not one quoted literal is written as `$php`, which
     * `attribute()` reports as built at render time.
     *
     * @return list<string>
     */
    private static function attributeArrays(string $code): array
    {
        if (preg_match_all("/'hx-swap'\s*=>\s*'[^']*'/", $code, $keys, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $tags = [];
        foreach ($keys[0] as [, $offset]) {
            $start = $offset;
            for ($depth = 0; $start > 0; $start--) {
                $char = $code[$start - 1];
                $depth += $char === ']' ? 1 : ($char === '[' ? -1 : 0);
                if ($depth < 0) {
                    break;
                }
            }
            $end = $offset;
            for ($depth = 0, $length = strlen($code); $end < $length; $end++) {
                $depth += $code[$end] === '[' ? 1 : ($code[$end] === ']' ? -1 : 0);
                if ($depth < 0) {
                    break;
                }
            }
            $array = (string) preg_replace('/\[[^\[\]]*\]/', '', substr($code, $start, $end - $start));
            preg_match_all("/'([a-z][a-z-]*)'\s*=>\s*([^,\]]+)/", $array, $pairs, PREG_SET_ORDER);
            $tag = '<array';
            foreach ($pairs as [, $name, $value]) {
                $literal = preg_match("/^'([^'\\\\]*)'$/", trim($value), $match) === 1 ? $match[1] : '$php';
                $tag .= ' ' . $name . '="' . str_replace('"', '&quot;', $literal) . '"';
            }
            $tags[] = $tag . '>';
        }

        return $tags;
    }

    /**
     * The name a reader would use for this island.
     *
     * `id` comes first, because that is what the rest of the app addresses it by. Then the target
     * it swaps into, then the request that fires it. A tag carrying none of them is named by its
     * element, which is enough to find it in a file that has one such tag.
     */
    private static function island(string $tag): string
    {
        foreach (['id', 'hx-target', 'hx-get', 'hx-post', 'hx-delete', 'hx-put', 'hx-patch'] as $attribute) {
            $value = self::attribute($tag, $attribute);
            if ($value !== null && $value !== '') {
                return $attribute . '=' . $value;
            }
        }

        preg_match('/^<([a-zA-Z][a-zA-Z0-9-]*)/', $tag, $name);

        return '<' . ($name[1] ?? '?') . '>';
    }

    /**
     * One attribute's literal value, or null when it is absent or built at render time.
     *
     * A value built at render time is returned as the marker `(php)`, so the inventory reports
     * that the controller decides it instead of pinning half an expression. Both spellings count:
     * an echo tag inside the attribute, and an attribute written from inside a PHP string where
     * the markup around it is single-quoted and the variable is concatenated in.
     *
     * The name is matched from the whitespace before it rather than from a word boundary, which
     * `-` also satisfies: asking for `id` found the `id` at the end of `data-file-id`, and a tag
     * carrying one was named after an attribute it does not have.
     */
    private static function attribute(string $tag, string $name): ?string
    {
        if (preg_match('/\s' . preg_quote($name, '/') . '="([^"]*)"/', $tag, $match) !== 1) {
            return null;
        }

        return str_contains($match[1], '<?') || str_contains($match[1], '$') ? '(php)' : trim($match[1]);
    }

    /** @return list<SplFileInfo> */
    private static function files(string $dir): array
    {
        $found = [];
        /** @var iterable<SplFileInfo> $it */
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = $file;
            }
        }

        usort($found, static fn(SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));

        return $found;
    }
}
