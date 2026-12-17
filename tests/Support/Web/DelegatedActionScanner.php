<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\PathNormalizer;

/**
 * Reads both ends of the delegated action wiring: the names anything asks for, and the names
 * the ES modules register.
 *
 * Two populations ask. The views write the attribute, and the modules that build markup in
 * the browser write the same attribute into a string.
 *
 * A control that names an action nobody registered is dead, and nothing says so. It renders,
 * it is clickable, and the click reaches a dispatcher that has no handler for it. That is
 * the failure this scanner exists to turn into a build error, in the shape
 * {@see ViewInlineHandlerScanner} uses for the attributes these names replaced.
 *
 * A name always carries a namespace and a dot. `data-action` predates the dispatcher as a
 * per-module marker read by a listener of its own, and path-nav's crumbs, the context menu
 * rows and the three builders' row controls all carry a bare one. The dot is the line
 * between the two, in the scanner and in `web/assets/js/app/actions.js` alike.
 */
final class DelegatedActionScanner
{
    /**
     * Every attribute the dispatcher reads, in the HTML spelling.
     *
     * `actions.js` holds the same list in its dataset spelling, and
     * `ViewActionsAreRegisteredTest` reads that file to keep the two in step.
     */
    public const array ATTRIBUTES = [
        'data-action',
        'data-action-change',
        'data-action-input',
        'data-action-mousedown',
        'data-action-enter',
        'data-action-leave',
        'data-action-error',
        'data-hx-before-request',
        'data-hx-after-request',
        'data-on-mount',
    ];

    /**
     * A name as it is written: lower case, a dot, and nothing a template could expand.
     *
     * A value the view computes, whether through a PHP tag or a concatenation inside one, is
     * skipped rather than reported. The literal it resolves to lives in the PHP that builds
     * it, and a scan of the attribute sees only the expression.
     */
    private const string NAME_PATTERN = '/^[a-z][a-z0-9-]*(?:\.[a-z0-9-]+)+$/';

    /**
     * The namespaced names the views name, each with where it was found.
     *
     * @return list<array{file: string, line: int, action: string}>
     */
    public static function usedInViews(string $viewRoot): array
    {
        return self::namesIn(self::phpFiles($viewRoot), $viewRoot);
    }

    /**
     * The namespaced names the ES modules name in the markup they build.
     *
     * A module that builds a control writes the attribute or assigns its dataset property.
     * Both forms can name an unregistered action. The view scan cannot see these controls.
     *
     * @return list<array{file: string, line: int, action: string}>
     */
    public static function usedInModules(string $moduleRoot): array
    {
        return self::namesIn(self::jsFiles($moduleRoot), $moduleRoot);
    }

    /**
     * Every namespaced action name in `$files`, with where it was found.
     *
     * Four spellings cover attributes, dataset assignments, configured actions and an
     * attribute a presenter writes. A combobox's footer button uses an `'action'` key in the
     * view's config array, a step 2 panel hands the shared diff partial a key ending in
     * `Action`, such as `'pickAction'`, and a dialog's close button passes
     * `'data-action' => '…'` to ModalChrome::close().
     *
     * @param list<string> $files
     * @return list<array{file: string, line: int, action: string}>
     */
    private static function namesIn(array $files, string $root): array
    {
        $patterns = [
            '/\b(' . implode('|', array_map('preg_quote', self::ATTRIBUTES)) . ')="([^"]*)"/',
            "/'(action|[a-z]\\w*Action)'\\s*=>\\s*'([^']*)'/",
            '/\b(dataset\.action(?:Change|Input)?)\s*=\s*"([^"]+)"/',
            "/'(" . implode('|', array_map('preg_quote', self::ATTRIBUTES)) . ")'\\s*=>\\s*'([^']*)'/",
        ];

        $found = [];
        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            $lines = explode(chr(10), $contents);
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }

                foreach ($matches[2] as $index => $match) {
                    $action = $match[0];
                    if (preg_match(self::NAME_PATTERN, $action) !== 1) {
                        continue;
                    }

                    $line = substr_count($contents, chr(10), 0, (int) $matches[1][$index][1]) + 1;

                    // `actions.js` writes `data-action="namespace.verb"` in its own docblock
                    // while explaining the attribute. Prose is not a control.
                    if (self::isComment($lines[$line - 1] ?? '')) {
                        continue;
                    }

                    $found[] = [
                        'file' => self::relativePath($root, $file),
                        'line' => $line,
                        'action' => $action,
                    ];
                }
            }
        }

        usort($found, static fn(array $a, array $b): int
            => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return $found;
    }

    /**
     * Every name passed to `registerActions()` anywhere under `$moduleRoot`.
     *
     * A source scan rather than a run, because running the modules means a DOM, an import
     * map and a browser. The call is one shape in every module, and the test below asserts
     * that the shape still matches something.
     *
     * @return list<string>
     */
    public static function registeredInModules(string $moduleRoot): array
    {
        $names = [];
        foreach (self::jsFiles($moduleRoot) as $file) {
            $contents = (string) file_get_contents($file);
            if (preg_match_all('/registerActions\(\{(.*?)\n\}\);/s', $contents, $blocks) === 0) {
                continue;
            }

            foreach ($blocks[1] as $block) {
                preg_match_all('/^\s{4}"([^"]+)":/m', $block, $keys);
                foreach ($keys[1] as $name) {
                    $names[] = $name;
                }
            }
        }

        sort($names);

        return array_values(array_unique($names));
    }

    /**
     * One finding per line, for a failure message somebody has to act on.
     *
     * @param list<array{file: string, line: int, action: string}> $found
     */
    public static function describe(array $found): string
    {
        return implode("\n  ", array_map(
            static fn(array $f): string => $f['file'] . ':' . $f['line'] . '  ' . $f['action'],
            $found,
        ));
    }

    /** Whether the line is a comment rather than markup or configuration. */
    private static function isComment(string $line): bool
    {
        $trimmed = ltrim($line);

        return str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '*')
            || str_starts_with($trimmed, '/*');
    }

    /** @return list<string> */
    private static function phpFiles(string $root): array
    {
        return self::filesWithExtension($root, 'php');
    }

    /** @return list<string> */
    private static function jsFiles(string $root): array
    {
        return self::filesWithExtension($root, 'js');
    }

    /** @return list<string> */
    private static function filesWithExtension(string $root, string $extension): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === $extension) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relativePath(string $root, string $file): string
    {
        $normalizedRoot = PathNormalizer::normalize($root);
        $normalized = PathNormalizer::normalize($file);

        return str_starts_with($normalized, $normalizedRoot . '/')
            ? substr($normalized, strlen($normalizedRoot) + 1)
            : $normalized;
    }
}
