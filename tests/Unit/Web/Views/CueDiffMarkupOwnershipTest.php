<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every subtitle diff is drawn by `partials/_cue-diff.php`, so no two diffs can drift apart.
 *
 * Step 2 once drew its diff three ways, each copy a little different. This reads the views,
 * the presenters, the controllers and the scripts, and refuses any name of a diff row, cell,
 * note line, fold or gone side, or of a cue inside a cell, anywhere but the shared template.
 * A CSS selector, which only reads the markup, and a comment are not counted.
 * A view that needs a diff includes the template with its switches. A new kind of row, such
 * as the MediaInfo track map, joins `OWNERS` with a reason, so the list says who draws rows.
 */
final class CueDiffMarkupOwnershipTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /**
     * The files that may write the diff's markup, relative to the repository: the cue diff,
     * the MediaInfo track map, whose rows are tracks rather than cues and which writes no
     * cue inside a cell, and the tags of an NFO file, which write none either.
     */
    private const array OWNERS = ['src/Web/Views/partials/_cue-diff.php', 'src/Web/Views/partials/_track-diff.php', 'src/Web/Views/partials/_nfo-diff.php'];

    /** A class that makes a diff, not read as a selector: rows, cells, notes, folds, gone sides and cues. */
    private const string DIFF_CLASS = '/(?<![\w.-])(diff-view__(?:row|cell|note|fold|gone)|cue-diff__cue)(?![\w-])/';

    /** A block comment, or a line comment that starts its line. */
    private const string COMMENT = '#/\*.*?\*/|^\s*//.*$#ms';

    public function testNoFileButTheSharedTemplateWritesADiffRowOrFold(): void
    {
        $files = [
            ...self::files('src/Web', 'php'),
            ...self::files('web/assets/js/app', 'js'),
        ];
        self::assertGreaterThan(500, count($files), 'The scan found too few files, so it checks nothing.');

        $offenders = [];
        foreach ($files as $file) {
            if (in_array($file, self::OWNERS, true)) {
                continue;
            }
            foreach (self::offendersIn((string) file_get_contents(self::ROOT . '/' . $file)) as $class) {
                $offenders[] = $file . ' writes ' . $class;
            }
        }

        self::assertSame([], $offenders, "A diff is drawn only by partials/_cue-diff.php. Include it with \$diff and \$diffView instead:\n" . implode("\n", $offenders));
    }

    /** The scan is only worth something while the template it exempts still writes every class. */
    public function testTheSharedTemplateWritesEveryClassTheScanLooksFor(): void
    {
        $template = (string) file_get_contents(self::ROOT . '/' . self::OWNERS[0]);

        foreach (['diff-view__row', 'diff-view__cell', 'diff-view__note', 'diff-view__fold', 'diff-view__gone', 'cue-diff__cue'] as $class) {
            self::assertContains($class, self::offendersIn($template), $class . ' is no longer written by the template, so the scan for it guards nothing.');
        }
    }

    #[DataProvider('literalProvider')]
    public function testTheScanReadsEachSpelling(string $source, bool $offends): void
    {
        self::assertSame($offends, self::offendersIn($source) !== [], $source);
    }

    /** @return array<string, array{string, bool}> */
    public static function literalProvider(): array
    {
        return [
            'a row in a view' => ['<div class="diff-view__row diff-view__row--danger">', true],
            'a fold in a view' => ['<div class="diff-view__fold" data-fold="1" hidden>', true],
            'a cue built after a hook' => ['<div class="sm-cue cue-diff__cue">', true],
            'a className assignment' => ['row.className = "diff-view__row";', true],
            'a classList call' => ['cell.classList.add("diff-view__cell");', true],
            'a template literal' => ['html += `<div class="diff-view__note">${note}</div>`;', true],
            'a class built in a variable' => ["\$classes = 'diff-view__row diff-view__row--' . \$tone;", true],
            'a selector in a script' => ['diff.querySelectorAll(".diff-view__row")', false],
            'a selector after an attribute' => ['root.querySelector("[data-diff] .diff-view__row")', false],
            'a comment' => ["/** Paints each .diff-view__row and its diff-view__fold. */\n// diff-view__cell", false],
            'the frame itself' => ['<div class="diff-view" data-diff>', false],
            'a modifier alone' => ['<div class="diff-view__row--danger">', false],
            'the kind chips' => ['<div class="diff-kinds">', false],
            'an including view' => ["<?php include __DIR__ . '/_cue-diff.php'; ?>", false],
        ];
    }

    /** @return list<string> the diff classes a source writes */
    private static function offendersIn(string $source): array
    {
        preg_match_all(self::DIFF_CLASS, (string) preg_replace(self::COMMENT, '', $source), $found);

        return array_values(array_unique($found[1]));
    }

    /** @return list<string> repository-relative paths */
    private static function files(string $directory, string $extension): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', self::ROOT)) + 1);
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }
}
