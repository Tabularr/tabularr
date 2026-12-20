<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Plans\FoldersHoldingPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FoldersHoldingPath::class)]
final class FoldersHoldingPathTest extends TestCase
{
    /** The lookup names the same folders a comparison with each folder of the list does. */
    public function testItNamesTheFoldersAComparisonWithEachOneNames(): void
    {
        $folders = [
            '/media/Series/Show', '/media/Series/Show/Season 01', '/media/Series/Show 2/', '/media/Series', '/media/Series/SHOW',
            'D:\\Media\\Movies\\Film (2020)', 'D:/Media', '//server/share/Music', '/', '/media/Séries/Élan', '/media/Series/0',
        ];
        $paths = [
            '/media/Series/Show/Season 01/a.mkv', '/media/Series/Show', '/media/Series/Show 2/a.mkv', '/media/Series/Shows/a.mkv', '/media/series/show/a.mkv',
            'D:/Media/Movies/Film (2020)/Film.mkv', 'D:\\Media\\Movies\\Other\\a.mkv', '//server/share/Music/Band/a.flac', '/a.mkv', 'a.mkv', '', '/media/Séries/Élan/é.mkv', '/media/Series/0/0',
        ];
        $lookup = FoldersHoldingPath::of($folders);
        foreach ($paths as $path) {
            $expected = [];
            foreach ($folders as $folder) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                    $expected[PathNormalizer::onDiskKey($folder)] ??= $folder;
                }
            }
            uksort($expected, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

            self::assertSame(array_values($expected), $lookup->holding($path), $path);
        }
    }

    /** The same over thousands of made-up plans, whose names differ in case, Unicode form, separator, and depth. */
    public function testItAgreesWithTheComparisonOverMadeUpPlans(): void
    {
        mt_srand(833);
        $roots = ['/media', '/', '', 'D:/', 'D:\\Media', '//server/share', '\\\\server\\share', '/Volumes/É', "/Volumes/E\u{0301}"];
        $names = ['Show', 'show', 'SHOW', 'Show 2', 'Show.', '0', 'Élan', "E\u{0301}lan", 'élan', 'Season 01', 'a', 'b%', '..b', 'Back\\Slash'];
        $pick = static fn(array $from): string => $from[mt_rand(0, count($from) - 1)];
        $make = static function (int $deepest) use ($roots, $names, $pick): string {
            $path = $pick($roots);
            for ($depth = mt_rand(0, $deepest); $depth > 0; $depth--) {
                $path .= (mt_rand(0, 9) === 0 ? '\\' : '/') . $pick($names);
            }

            return $path . (mt_rand(0, 5) === 0 ? '/' : '');
        };
        for ($plan = 0; $plan < 3000; $plan++) {
            $folders = array_map(static fn(): string => $make(3), range(1, mt_rand(1, 8)));
            $lookup = FoldersHoldingPath::of($folders);
            for ($file = 0; $file < 5; $file++) {
                $path = $make(5);
                $expected = [];
                foreach ($folders as $folder) {
                    if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                        $expected[PathNormalizer::onDiskKey($folder)] ??= $folder;
                    }
                }
                uksort($expected, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
                if (array_values($expected) !== $lookup->holding($path)) {
                    self::fail('The folders ' . json_encode($folders) . ' hold ' . json_encode($path) . ' otherwise.');
                }
            }
        }
        $this->addToAssertionCount(3000 * 5);
    }

    public function testNoFoldersHoldNoPath(): void
    {
        self::assertSame([], FoldersHoldingPath::of([])->holding('/media/a.mkv'));
    }
}
