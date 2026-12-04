<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FavoritePathLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies season labels retain show context across path styles. */
final class FavoritePathLabelTest extends TestCase
{
    #[DataProvider('paths')]
    public function testSuggestedLabels(string $path, string $expected): void
    {
        self::assertSame($expected, FavoritePathLabel::suggest($path));
    }

    /** @return iterable<string, array{string, string}> */
    public static function paths(): iterable
    {
        yield 'season' => ['/media/TV/Show Name/Season 01', 'Show Name / Season 01'];
        yield 'windows' => ['T:\\TV\\Show Name\\season02\\', 'Show Name / season02'];
        yield 'unc' => ['\\\\nas\\TV\\Show Name\\S03', 'Show Name / S03'];
        yield 'specials' => ['/media/TV/Show Name/Specials/', 'Show Name / Specials'];
        yield 'series' => ['/media/TV/Show Name/Series 2', 'Show Name / Series 2'];
        yield 'staffel' => ['/media/TV/Show Name/Staffel 4', 'Show Name / Staffel 4'];
        yield 'regular folder' => ['/media/Movies/Film (2026)', 'Film (2026)'];
        yield 'season in title' => ['/media/TV/Season 01 Extras', 'Season 01 Extras'];
        yield 'episode' => ['/media/TV/S01E01', 'S01E01'];
        yield 'category' => ['/media/TV/Series', 'Series'];
        yield 'relative' => ['Season 01', 'Season 01'];
        yield 'posix root child' => ['/Season 01', 'Season 01'];
        yield 'drive root child' => ['C:/Season 01', 'Season 01'];
        yield 'empty' => ['', ''];
    }
}
