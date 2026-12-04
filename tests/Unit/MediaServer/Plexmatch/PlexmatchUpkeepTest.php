<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchOwner;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\MediaServer\Plexmatch\PlexmatchUpkeep;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\PlexmatchDatabaseTest;

/** The app's own renames keep their lines. */
final class PlexmatchUpkeepTest extends PlexmatchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)], true);
    }

    public function testARenamedFileKeepsItsLine(): void
    {
        $this->moved(['Season 02/S02E01.mkv' => 'Season 02/S02E01 - Name.mkv']);

        self::assertSame(PlexmatchText::of([new PlexmatchLine('Season 02/S02E01 - Name.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]), $this->file());
        $record = $this->record();
        self::assertSame([PlexmatchText::hash((string) $this->file()), PlexmatchState::Written, true], [$record?->hash, $record?->state, $record?->readOwed]);
        self::assertSame('Season 02/S02E01 - Name.mkv', $record?->lines[0]->path);
    }

    public function testEveryFileOfARenamedFolderKeepsItsLine(): void
    {
        $this->moved(['Season 02' => 'Season 2']);

        self::assertSame(['Season 2/S02E01.mkv', 'Season 2/S02E02.mkv'], array_map(static fn(PlexmatchLine $line): string => $line->path, $this->record()->lines ?? []));
    }

    public function testAFileThatLeftTheSeriesLosesItsLine(): void
    {
        $this->upkeep()->afterMoves([['oldPath' => $this->folder . '/Season 02/S02E01.mkv', 'newPath' => dirname($this->folder) . '/Other/x.mkv']]);

        self::assertSame(PlexmatchText::of([new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]), $this->file());
    }

    public function testAFileNoLineNamesChangesNothing(): void
    {
        $held = $this->file();

        $this->moved(['Season 01/S01E01.mkv' => 'Season 01/new.mkv', 'Season 02/S02E02.srt' => 'x.srt']);
        $this->upkeep()->afterMoves([['oldPath' => $this->folder . '/Season 02/S02E01.mkv', 'newPath' => $this->folder . '/Season 02/S02E01.mkv']]);
        $this->upkeep()->afterMoves([['oldPath' => $this->folder, 'newPath' => dirname($this->folder) . '/Renamed Show']]);

        self::assertSame($held, $this->file());
    }

    public function testAFileOfSomeoneElseIsNotTouched(): void
    {
        file_put_contents($this->folder . '/.plexmatch', "# mine\n");
        $logger = new SpyLogger();

        $this->upkeep($logger)->afterMoves([['oldPath' => $this->folder . '/Season 02/S02E01.mkv', 'newPath' => $this->folder . '/Season 02/new.mkv']]);

        self::assertSame("# mine\n", $this->file());
        self::assertSame('Season 02/S02E01.mkv', $this->record()?->lines[0]->path);
        self::assertStringContainsString('no longer as Tabularr wrote it', implode(' ', $logger->messagesAt(LogLevel::Info)));
    }

    /** The process ends between the file and its record, as a canceled rename's does. */
    public function testAFileOfAnUpkeepThatWasKilledIsStillTheApps(): void
    {
        $this->upkeep(records: $this->recordsKilledBeforeTheLast())->afterMoves([['oldPath' => $this->folder . '/Season 02/S02E01.mkv', 'newPath' => $this->folder . '/Season 02/new.mkv']]);
        self::assertStringContainsString('new.mkv', (string) $this->file());

        self::assertSame(PlexmatchOwner::App, $this->disk()->owner($this->folder, $this->record())->getValue());
        self::assertTrue($this->record()?->readOwed, 'The next run writes it again.');
    }

    public function testAnEmptiedFileStaysEmpty(): void
    {
        file_put_contents($this->folder . '/.plexmatch', '');
        self::assertSucceeded($this->records()->save(new PlexmatchRecord($this->folder, 1, PlexmatchState::Emptied, PlexmatchText::hash(''), [new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)], 'tmdbAiring')));

        $this->moved(['Season 02/S02E01.mkv' => 'Season 02/new.mkv']);

        self::assertSame('', $this->file());
    }

    /** @param array<string, string> $moves */
    private function moved(array $moves): void
    {
        $this->upkeep()->afterMoves(array_map(fn(string $old, string $new): array => ['oldPath' => $this->folder . '/' . $old, 'newPath' => $this->folder . '/' . $new], array_keys($moves), $moves));
    }

    private function upkeep(?SpyLogger $logger = null, ?PlexmatchRepository $records = null): PlexmatchUpkeep
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(fn(string $path): string => $path === $this->folder || str_starts_with($path, $this->folder . '/') ? $this->folder : '');

        return new PlexmatchUpkeep($records ?? $this->records(), $this->finder(), $this->disk(), $titles, $this->handler(), $logger ?? $this->logger);
    }

    /** A rename to another order gives files other numbers, and lines of files that keep their names may change too. */
    public function testARenumberedFilesLineTakesItsNewNumberInTheSameWrite(): void
    {
        $this->upkeep()->afterMoves([[
            'oldPath' => $this->folder . '/Season 02/S02E01.mkv',
            'newPath' => $this->folder . '/Season 01/S01E13.mkv',
            'places'  => [$this->folder . '/Season 01/S01E13.mkv' => '1:13', $this->folder . '/Season 02/S02E02.mkv' => '2:2', '/elsewhere/x.mkv' => '9:9'],
        ]]);

        self::assertSame(PlexmatchText::of([new PlexmatchLine('Season 01/S01E13.mkv', 1, 13), new PlexmatchLine('Season 02/S02E02.mkv', 2, 2)]), $this->file());
        self::assertEquals([new PlexmatchLine('Season 01/S01E13.mkv', 1, 13), new PlexmatchLine('Season 02/S02E02.mkv', 2, 2)], $this->record()?->lines);
    }

    public function testANumberThatDoesNotReadLeavesItsLine(): void
    {
        $this->upkeep()->afterMoves([['oldPath' => $this->folder . '/Season 02/S02E01.mkv', 'newPath' => $this->folder . '/Season 02/new.mkv', 'places' => [$this->folder . '/Season 02/new.mkv' => "1:1\nx"]]]);

        self::assertStringContainsString('ep: S01E03: Season 02/new.mkv', (string) $this->file());
    }

    public function testANumberOfAFileNoLineNamesWritesNone(): void
    {
        $this->upkeep()->afterMoves([['oldPath' => $this->folder . '/Season 01/S01E01.mkv', 'newPath' => $this->folder . '/Season 01/S01E09.mkv', 'places' => [$this->folder . '/Season 01/S01E09.mkv' => '1:9']]]);

        self::assertStringNotContainsString('S01E09', (string) $this->file());
    }
}
