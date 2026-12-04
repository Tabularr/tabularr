<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A title tag chip has one writer per language, and this is what keeps it that way.
 *
 * The markup used to be copy-pasted in nine places. Six view partials each carrying
 * their own `$chipColor` closure, the media table's column presenter, and two JS
 * builders. Plus a tenth that only carried the class. The copies drifted: the
 * detail-panel lane mixed the tag color 34% into transparent over the hero overlay,
 * which turned a red tag into a muddy brown, while everything else mixed 18% into the
 * surface, and the icon inherited the text color everywhere, so the one element that
 * could have shown the exact color the user picked never did.
 *
 * The class name is the thing to guard, because writing it is how an eleventh copy
 * starts. Everything that renders a chip goes through
 * {@see \App\Web\Presenters\TitleTagChip} or web/assets/js/app/tag-chip.js, whose
 * agreement is proved byte for byte by {@see \Tests\Unit\Web\Presenters\TitleTagChipParityTest}.
 *
 * CSS is not scanned: a stylesheet is where the name is supposed to appear, and the
 * recipe itself lives in web/assets/css/app/tag-chip.css.
 */
final class TitleTagChipHasOneRendererTest extends TestCase
{
    private const string CHIP_CLASS = 'title-tag-chip';

    /** Directory to extension. Everywhere the app builds markup. */
    private const array SCAN_ROOTS = [
        'src/Web' => 'php',
        'web/assets/js/app' => 'js',
    ];

    /** The two renderers, and nothing else. Paths are repo-relative, `/` separated. */
    private const array RENDERERS = [
        'src/Web/Presenters/TitleTagChip.php',
        'web/assets/js/app/tag-chip.js',
    ];

    public function testOnlyTheTwoRenderersSpellTheChipClass(): void
    {
        $offenders = [];
        foreach (self::SCAN_ROOTS as $root => $extension) {
            foreach (self::sourceFiles($root, $extension) as $relativePath => $file) {
                if (in_array($relativePath, self::RENDERERS, true)) {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                if ($source !== false && str_contains($source, self::CHIP_CLASS)) {
                    $offenders[] = $relativePath;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A title tag chip is built in one place per language, and these files write its\n"
            . "class themselves. Call App\Web\Presenters\TitleTagChip (PHP) or\n"
            . "app/tag-chip (JS) instead; if the chip needs something they cannot express,\n"
            . "add it to both renderers rather than to a copy.\n"
            . implode("\n", $offenders),
        );
    }

    /** Both renderers exist and are found by the scan, so an empty result is never a pass. */
    public function testTheGuardIsLookingAtTheRenderersItExempts(): void
    {
        $scanned = [];
        foreach (self::SCAN_ROOTS as $root => $extension) {
            foreach (array_keys(self::sourceFiles($root, $extension)) as $relativePath) {
                $scanned[] = $relativePath;
            }
        }

        self::assertGreaterThan(100, count($scanned), 'the scan found almost no source files');
        foreach (self::RENDERERS as $renderer) {
            self::assertContains($renderer, $scanned);
            $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $renderer);
            self::assertStringContainsString(self::CHIP_CLASS, $source, "$renderer no longer writes the chip");
        }
    }

    /** @return array<string, SplFileInfo> keyed by repo-relative, `/`-separated path */
    private static function sourceFiles(string $root, string $extension): array
    {
        $repoRoot = dirname(__DIR__, 4);
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/' . $root)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== $extension) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            $files[$relative] = $file;
        }

        return $files;
    }
}
