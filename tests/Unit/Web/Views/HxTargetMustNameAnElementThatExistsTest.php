<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * An `hx-target="#id"` must name an id something in this repository actually renders.
 *
 * htmx resolving a target to nothing is silent. The request goes out, the server does
 * the work, the response comes back, and htmx drops it on the floor. No console error,
 * no failed request, no visual difference from a slow network. The button simply appears
 * not to work, intermittently, to whoever is looking at it. Every symptom points at the
 * server, and the server is fine.
 *
 * That makes it a build gate rather than a review note, for the same reason as its
 * sibling {@see HxIncludeMustTargetAContainerTest}: renaming an element's id is a normal,
 * safe-looking edit that lands in a different file from the attribute that depends on it,
 * and nothing at all connects the two at runtime.
 *
 * ## Why this family needs a gate and not mutation coverage
 *
 * Infection generates zero mutants for `src/Web/Views`. Every statement in a template
 * is top-level, and Infection's `ExcludeNonMutableCodeVisitor` marks any node that is not
 * inside a function or method as ineligible, so the 138 files in that tree produce nothing
 * to grade at any settings (docs/TESTING.md "Mutation testing traps", trap 25). Grading them
 * therefore has to be done by hand, and it was: six `hx-target` and `hx-swap` mutants planted
 * across three islands, two of them pointing a target at an id that does not exist. All of them
 * left the 492-test view suite green. This file closes the half of that which can be decided
 * statically.
 *
 * ## What is deliberately not checked
 *
 * The `hx-swap` *mode* (`innerHTML` vs `outerHTML` vs `none`) is semantic: both values are
 * valid htmx and only the island itself knows which one it wants. Those mutants stay
 * unheld here and belong in the individual island's own view test.
 *
 * Selectors that are built by PHP, and htmx's element-relative keywords, are exempt: the
 * first cannot be resolved without rendering, and the second is resolved from the element
 * rather than from the document, so it cannot dangle in the way this test exists to catch.
 */
final class HxTargetMustNameAnElementThatExistsTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /** Roots scanned for the ids a target may legitimately name. */
    private const array ID_SOURCE_DIRS = [
        __DIR__ . '/../../../../src',
        __DIR__ . '/../../../../web/assets/js',
    ];

    /**
     * htmx selectors resolved from the element, not from the document.
     *
     * @var list<string>
     */
    private const array RELATIVE_KEYWORDS = ['closest ', 'find ', 'next ', 'previous ', 'this'];

    /**
     * Every literal `hx-target="#id"` in the views names an id the repository renders.
     *
     * @param list<array{selector: string, line: int}> $targets
     */
    #[DataProvider('viewFiles')]
    public function testEveryLiteralIdTargetResolves(string $relativePath, array $targets): void
    {
        if ($targets === []) {
            self::assertSame([], $targets);

            return;
        }

        $known = self::renderedIds();

        $dangling = [];
        foreach ($targets as $target) {
            $id = substr($target['selector'], 1);
            if (!isset($known[$id])) {
                $dangling[] = sprintf('%s:%d  hx-target="#%s"', $relativePath, $target['line'], $id);
            }
        }

        self::assertSame(
            [],
            $dangling,
            "hx-target names an id nothing renders — htmx will discard the response silently:\n"
            . implode("\n", $dangling),
        );
    }

    /**
     * The scan itself still finds targets to check.
     *
     * Without this, a change to the extraction (or a directory move) turns the whole file
     * into a green test that examines nothing. The failure mode this repository's own
     * audit calls a vacuous test, arrived at by accident rather than by writing one.
     */
    public function testTheScanStillFindsLiteralTargetsToCheck(): void
    {
        $total = 0;
        foreach (self::viewFiles() as [$_relative, $targets]) {
            $total += count($targets);
        }

        self::assertGreaterThan(
            30,
            $total,
            'The hx-target scan found almost nothing — the extraction or the views path is wrong.',
        );
    }

    /**
     * Literal `#id` targets per view file.
     *
     * @return array<string, array{string, list<array{selector: string, line: int}>}>
     */
    public static function viewFiles(): array
    {
        $cases = [];

        foreach (self::phpFilesIn(self::VIEWS_DIR) as $relative => $source) {
            $cases[$relative] = [$relative, self::literalIdTargets($source)];
        }

        return $cases;
    }

    /**
     * Literal `#id` values of `hx-target` in one source, excluding PHP-built selectors.
     *
     * @return list<array{selector: string, line: int}>
     */
    private static function literalIdTargets(string $source): array
    {
        // Spans of PHP short-echo. A target whose attribute is assembled inside one is
        // built at render time (`hx-target="#'. $esc($name). '-status"`), and the
        // quote-delimited fragment a regex sees there is half of an expression, not a
        // selector. Those are exempt rather than wrong.
        $phpSpans = [];
        if (preg_match_all('/<\?(?:=|php).*?\?>/s', $source, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$text, $offset]) {
                $phpSpans[] = [$offset, $offset + strlen($text)];
            }
        }

        $targets = [];
        if (preg_match_all('/hx-target\s*=\s*"([^"]+)"/', $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return $targets;
        }

        foreach ($matches[1] as $index => [$selector, $_valueOffset]) {
            $attributeOffset = $matches[0][$index][1];

            foreach ($phpSpans as [$start, $end]) {
                if ($attributeOffset >= $start && $attributeOffset < $end) {
                    continue 2;
                }
            }

            if (str_contains($selector, '<?') || str_contains($selector, '$')) {
                continue;
            }

            foreach (self::RELATIVE_KEYWORDS as $keyword) {
                if (str_starts_with($selector, $keyword)) {
                    continue 2;
                }
            }

            if (!str_starts_with($selector, '#')) {
                continue; // a class or element selector. A different question
            }

            $targets[] = [
                'selector' => $selector,
                'line'     => substr_count(substr($source, 0, $attributeOffset), "\n") + 1,
            ];
        }

        return $targets;
    }

    /**
     * Every id this repository renders. From markup, from PHP that builds markup, and
     * from JavaScript that creates elements.
     *
     * @return array<string, true>
     */
    private static function renderedIds(): array
    {
        /** @var array<string, true>|null $memo */
        static $memo = null;

        if ($memo !== null) {
            return $memo;
        }

        /** @var array<string, true> $ids */
        $ids = [];
        foreach (self::ID_SOURCE_DIRS as $dir) {
            foreach (self::sourceFilesIn($dir) as $source) {
                // `id="x"` in markup, and the same in PHP that builds markup.
                if (preg_match_all('/\bid\s*=\s*["\']([A-Za-z][\w:.-]*)["\']/', $source, $m) > 0) {
                    foreach ($m[1] as $id) {
                        $ids[(string) $id] = true;
                    }
                }

                // `'id' => 'x'` in the attributes a component such as `Callout::open()` takes.
                if (preg_match_all('/[\'"]id[\'"]\s*=>\s*[\'"]([A-Za-z][\w:.-]*)[\'"]/', $source, $m) > 0) {
                    foreach ($m[1] as $id) {
                        $ids[(string) $id] = true;
                    }
                }

                // `el.id = 'x'` in the JS modules.
                if (preg_match_all('/\.id\s*=\s*["\']([A-Za-z][\w:.-]*)["\']/', $source, $m) > 0) {
                    foreach ($m[1] as $id) {
                        $ids[(string) $id] = true;
                    }
                }
            }
        }

        return $memo = $ids;
    }

    /**
     * Relative path => source, for every `.php` file under a directory.
     *
     * @return array<string, string>
     */
    private static function phpFilesIn(string $directory): array
    {
        $found = [];
        $root = realpath($directory);
        self::assertIsString($root, "Missing directory: {$directory}");

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (!is_string($source)) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $found[$relative] = $source;
        }

        ksort($found);

        return $found;
    }

    /**
     * Sources of every `.php` and `.js` file under a directory.
     *
     * @return list<string>
     */
    private static function sourceFilesIn(string $directory): array
    {
        $root = realpath($directory);
        if (!is_string($root)) {
            return [];
        }

        $sources = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js'], true)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (is_string($source)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
