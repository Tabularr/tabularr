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

    public function testNoFoldersHoldNoPath(): void
    {
        self::assertSame([], FoldersHoldingPath::of([])->holding('/media/a.mkv'));
    }
}
