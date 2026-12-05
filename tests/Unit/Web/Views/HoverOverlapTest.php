<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;
use Tests\Support\Views\HoverOverlapScanner;

/**
 * A `title` never shares a hover with the app's tooltip.
 *
 * The browser shows the `title` of the nearest element under the pointer that has one, and
 * app/tooltip.js shows the nearest `data-tooltip`. A `title` on a tooltip's trigger, on an
 * element around it or on one inside it shows two hovers at once, usually saying the same
 * thing. The `data-help` popover button counts as a tooltip here, because a `title` over it
 * is a second voice on the help icon.
 *
 * The walk reads every view, every PHP class that builds markup out of strings and every
 * script under app/. HoverOverlapScanner says what it can and cannot see. Help that goes on
 * an element with a tooltip in it or around it moves into that tooltip, and a value a reader
 * sees clipped keeps its `title` on an element that holds no tooltip.
 */
#[ReadsFolders('src/Web', 'src/Web/Views', 'web/assets/js/app')]
final class HoverOverlapTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';
    private const string FIXTURES = __DIR__ . '/data/hover-overlap';

    /**
     * Presenters that write their hover only when one argument is passed: the argument's name
     * and its position. StateDot names its state with a tooltip, and without a label it is
     * decoration beside a word that already does.
     */
    private const array OPTIONAL_TITLES = [
        'StateDot::html' => ['label', 2],
    ];

    /** The tree holds about 360 views and 300 scripts, so fewer is a walk that lost a folder. */
    private const int MIN_VIEWS = 300;
    private const int MIN_SCRIPTS = 250;

    /**
     * The view walk opens over nine thousand tags, so a run that reads fewer than seven
     * thousand is a tag pattern that stopped matching rather than a tree that lost its markup.
     */
    private const int MIN_VIEW_TAGS = 7000;

    public function testNoViewPutsATitleAndATooltipOnOneHover(): void
    {
        $scanner = $this->scanner();
        $violations = [];
        foreach ($this->files(self::ROOT . '/src/Web/Views', 'php') as $relative => $path) {
            $violations = array_merge($violations, $scanner->scanView($path, $relative));
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testNoPhpClassBuildsATitleAndATooltipIntoOneHover(): void
    {
        $scanner = $this->scanner();
        $violations = [];
        foreach ($this->files(self::ROOT . '/src', 'php') as $relative => $path) {
            if (str_starts_with($relative, 'src/Web/Views/')) {
                continue;
            }
            $violations = array_merge($violations, $scanner->scanPhpFile($path, $relative));
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testNoScriptPutsATitleAndATooltipOnOneHover(): void
    {
        $scanner = $this->scanner();
        $violations = [];
        foreach ($this->files(self::ROOT . '/web/assets/js/app', 'js') as $relative => $path) {
            $violations = array_merge($violations, $scanner->scanJs((string) file_get_contents($path), $relative));
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    /**
     * The walks read the whole tree, and the presenters that write each attribute are known.
     *
     * An extractor that finds nothing passes every assertion above, so the floors and the
     * two presenters every view leans on are checked by name.
     */
    public function testTheWalkReadsTheWholeTree(): void
    {
        $views = $this->files(self::ROOT . '/src/Web/Views', 'php');
        $scripts = $this->files(self::ROOT . '/web/assets/js/app', 'js');
        self::assertGreaterThanOrEqual(self::MIN_VIEWS, count($views));
        self::assertGreaterThanOrEqual(self::MIN_SCRIPTS, count($scripts));

        $scanner = $this->scanner();
        foreach ($views as $relative => $path) {
            $scanner->scanView($path, $relative);
        }
        self::assertGreaterThanOrEqual(self::MIN_VIEW_TAGS, $scanner->tagsRead());

        $kinds = $this->presenterKinds();
        self::assertSame([HoverOverlapScanner::HELP], $kinds['HelpIcon'] ?? null);
        self::assertSame([HoverOverlapScanner::TITLE], $kinds['ValueTitle'] ?? null);
    }

    public function testTheViewWalkFindsEachShape(): void
    {
        $path = self::FIXTURES . '/overlaps.phtml';

        self::assertSame(
            $this->markedLines($path),
            $this->reportedLines($this->scanner()->scanView($path, 'overlaps.phtml')),
        );
    }

    public function testTheScriptWalkFindsEachShape(): void
    {
        $path = self::FIXTURES . '/overlaps.js';

        self::assertSame(
            $this->markedLines($path),
            $this->reportedLines($this->scanner()->scanJs((string) file_get_contents($path), 'overlaps.js')),
        );
    }

    public function testThePhpStringWalkFindsEachShape(): void
    {
        $path = self::FIXTURES . '/markup-strings.phtml';

        self::assertSame(
            $this->markedLines($path),
            $this->reportedLines($this->scanner()->scanPhpFile($path, 'markup-strings.phtml')),
        );
    }

    private function scanner(): HoverOverlapScanner
    {
        return new HoverOverlapScanner($this->presenterKinds(), self::OPTIONAL_TITLES);
    }

    /**
     * Each class under src/Web, by short name, with the attributes its source writes.
     *
     * @return array<string, list<string>>
     */
    private function presenterKinds(): array
    {
        $kinds = [];
        foreach ($this->files(self::ROOT . '/src/Web', 'php') as $relative => $path) {
            if (str_starts_with($relative, 'src/Web/Views/')) {
                continue;
            }
            $found = HoverOverlapScanner::kindsInPhpSource((string) file_get_contents($path));
            if ($found !== []) {
                $kinds[basename($path, '.php')] = $found;
            }
        }

        return $kinds;
    }

    /**
     * The lines a fixture marks as an overlap, with `// overlap` or `<!-- overlap -->` at the end.
     *
     * @return list<int>
     */
    private function markedLines(string $path): array
    {
        $lines = [];
        foreach (explode("\n", (string) file_get_contents($path)) as $index => $line) {
            if (preg_match('/(?:\/\/ overlap|<!-- overlap -->)\s*$/', $line) === 1) {
                $lines[] = $index + 1;
            }
        }
        self::assertNotSame([], $lines, $path . ' marks no overlap');

        return $lines;
    }

    /**
     * @param list<string> $violations
     * @return list<int>
     */
    private function reportedLines(array $violations): array
    {
        $lines = array_map(
            static fn(string $violation): int => (int) preg_replace('/^[^:]+:(\d+) .*$/s', '$1', $violation),
            $violations,
        );
        sort($lines);

        return $lines;
    }

    /**
     * @return array<string, string> path relative to the repository => absolute path
     */
    private function files(string $root, string $extension): array
    {
        $base = str_replace('\\', '/', (string) realpath(self::ROOT)) . '/';
        $out = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== $extension) {
                continue;
            }
            $path = str_replace('\\', '/', (string) $file->getRealPath());
            $out[str_starts_with($path, $base) ? substr($path, strlen($base)) : $path] = $path;
        }
        ksort($out);

        return $out;
    }
}
