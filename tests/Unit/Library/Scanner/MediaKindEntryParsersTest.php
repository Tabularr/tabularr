<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\EntryNumbers;
use PHPUnit\Framework\TestCase;

final class MediaKindEntryParsersTest extends TestCase
{
    public function testASeriesNameIsReadByTheSeriesParser(): void
    {
        $series = $this->createMock(SeriesEntryParser::class);
        $series->expects(self::once())->method('parse')->with('/tv/Show - S01E02.mkv')
            ->willReturn(new EntryNumbers(1, [2]));

        $numbers = (new MediaKindEntryParsers($series))->parse(MediaKind::Series, '/tv/Show - S01E02.mkv');

        self::assertSame([1, [2]], [$numbers->volumeNumber, $numbers->entryNumbers]);
    }

    /**
     * A movie has no entries, music waits for its tags, and a path with no kind reads nothing,
     * so none of them asks a parser.
     */
    public function testEveryOtherKindReadsNothingFromAName(): void
    {
        $series = $this->createMock(SeriesEntryParser::class);
        $series->expects(self::never())->method('parse');
        $parsers = new MediaKindEntryParsers($series);

        foreach ([MediaKind::Movie, MediaKind::Music, null] as $kind) {
            $numbers = $parsers->parse($kind, '/lib/Album/05 - Track S01E02.flac');

            self::assertSame([null, [], []], [$numbers->volumeNumber, $numbers->entryNumbers, $numbers->absoluteNumbers]);
        }
    }
}
