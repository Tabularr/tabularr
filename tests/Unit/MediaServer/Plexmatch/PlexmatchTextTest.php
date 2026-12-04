<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchText;
use PHPUnit\Framework\TestCase;

final class PlexmatchTextTest extends TestCase
{
    public function testTheFileHoldsACommentAndEpisodeLinesAlone(): void
    {
        self::assertSame(
            "# Written by Tabularr. Changes made here are kept, and Tabularr then leaves the file alone.\n"
            . "ep: S01E13: Season 02/Show - S02E01.mkv\nep: S00E04: Specials/a: b.mkv\n",
            PlexmatchText::of([new PlexmatchLine('Season 02/Show - S02E01.mkv', 1, 13), new PlexmatchLine('Specials/a: b.mkv', 0, 4)]),
        );
        self::assertSame('', PlexmatchText::EMPTY);
        self::assertSame(hash('sha256', 'x'), PlexmatchText::hash('x'));
    }

    public function testLinesKeepThroughTheirStoredForm(): void
    {
        $lines = [new PlexmatchLine('Season 02/Trois \'x\' "y".mkv', 2000, 101)];

        self::assertEquals($lines, PlexmatchLine::fromJson(PlexmatchLine::toJson($lines)));
        self::assertSame([], PlexmatchLine::fromJson('[["a","b",1],[1],"x"]'));
        self::assertSame(['2000:101', 'ep: S2000E101: new.mkv'], [$lines[0]->place(), $lines[0]->at('new.mkv')->text()]);
    }

    /** The record says which lines are the app's own, so one name that is not UTF-8 empties no list. */
    public function testALineWhoseNameIsNotUtf8KeepsItsBytes(): void
    {
        $lines = [new PlexmatchLine("Season 01/Show \xE9.mkv", 1, 1), new PlexmatchLine('Season 01/Show.mkv', 1, 2)];

        self::assertEquals($lines, PlexmatchLine::fromJson(PlexmatchLine::toJson($lines)));
    }
}
