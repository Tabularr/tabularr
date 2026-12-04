<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Web\Presenters\CompareRecordRow;
use App\Web\Presenters\CompareSide;
use PHPUnit\Framework\TestCase;

/**
 * Each row of Unlinked Records gives its two links in the order the table shows them, the TMDB
 * record's link to TheTVDB and then the TheTVDB record's link to TMDB, whichever site lacks the
 * other, and a link goes both ways only when the record it names is the one Tabularr matched and
 * names it back.
 *
 * Mirrors: src/Web/Presenters/CompareRecordRow.php
 */
final class CompareRecordRowTest extends TestCase
{
    public function testTheTmdbRecordsLinkComesFirstOnEitherSide(): void
    {
        // TVDB has and TMDB lacks: the lacking record is TMDB 44547, which names TVDB 178281.
        $tvdbSide = new CompareRecordRow(1, MediaKind::Series, 'Go Nagai World', 1991, '44547', 'tmdb-url', '178281', '475054', 'tvdb-url', '44547', '');
        // TMDB has and TVDB lacks: the lacking record is TVDB 475054, which names none.
        $tmdbSide = new CompareRecordRow(1, MediaKind::Series, 'Go Nagai World', 1991, '475054', 'tvdb-url', '', '44547', 'tmdb-url', '178281', '');

        self::assertSame([
            ['fromId' => '44547', 'fromUrl' => 'tmdb-url', 'to' => '178281', 'both' => false],
            ['fromId' => '475054', 'fromUrl' => 'tvdb-url', 'to' => '44547', 'both' => false],
        ], $tvdbSide->links(CompareSide::Tvdb));
        self::assertSame([
            ['fromId' => '44547', 'fromUrl' => 'tmdb-url', 'to' => '178281', 'both' => false],
            ['fromId' => '475054', 'fromUrl' => 'tvdb-url', 'to' => '', 'both' => false],
        ], $tmdbSide->links(CompareSide::Tmdb));
    }

    public function testALinkGoesBothWaysOnlyWhenTheRecordItNamesNamesItBack(): void
    {
        $both = new CompareRecordRow(1, MediaKind::Series, 'Show', 2020, '10', '', '20', '20', '', '10', '');
        $oneWay = new CompareRecordRow(1, MediaKind::Series, 'Show', 2020, '10', '', '20', '20', '', '11', '');

        self::assertSame([true, true], array_column($both->links(CompareSide::Tvdb), 'both'));
        self::assertSame([false, false], array_column($oneWay->links(CompareSide::Tvdb), 'both'), 'TVDB 20 names another TMDB record, so neither link goes both ways.');
    }
}
