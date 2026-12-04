<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\PlexmatchDatabaseTest;

#[CoversClass(PlexmatchNumbers::class)]
final class PlexmatchNumbersTest extends PlexmatchDatabaseTest
{
    public function testTheAppsLinesAreRead(): void
    {
        self::assertSame(['places' => [], 'foreign' => false], $this->numbers());
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)]);

        self::assertSame(['places' => [$this->folder . '/Season 02/S02E01.mkv' => '1:3'], 'foreign' => false], $this->numbers());
    }

    public function testAFileSomebodyElseWroteOrChangedHasNoLinesOfTheApps(): void
    {
        file_put_contents($this->folder . '/.plexmatch', "title: Some Show\n");
        self::assertSame(['places' => [], 'foreign' => true], $this->numbers());

        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)]);
        file_put_contents($this->folder . '/.plexmatch', "ep: S09E09: mine.mkv\n", FILE_APPEND);
        self::assertSame(['places' => [], 'foreign' => true], $this->numbers());
    }

    public function testAnEmptiedFileSaysNothing(): void
    {
        file_put_contents($this->folder . '/.plexmatch', '');
        self::assertSucceeded($this->records()->save(new PlexmatchRecord($this->folder, 1, PlexmatchState::Emptied, PlexmatchText::hash(''), [new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)], 'tmdbAiring')));

        self::assertSame(['places' => [], 'foreign' => false], $this->numbers());
    }

    /** @return array{places: array<string, string>, foreign: bool} */
    private function numbers(): array
    {
        return new PlexmatchNumbers($this->finder(), $this->handler())->of($this->folder);
    }
}
