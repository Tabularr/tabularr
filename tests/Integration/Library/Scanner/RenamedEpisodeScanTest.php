<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A rename that changes the episode number in a file's name moves the file to the episode its new
 * name gives, whether the scan finds the rename, the folder watcher names it, or a task of Tabularr
 * made it. A rename that keeps the number, or that leaves a name with none, keeps the file on its
 * episode.
 *
 * The scans run over the application's container and a migrated database, with the reconcile
 * gate alone, so nothing asks a connection or a provider.
 */
final class RenamedEpisodeScanTest extends EpisodeLibraryTest
{
    public function testARenameToAnotherNumberMovesTheFileAndKeepsTheEpisodeItLeaves(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'three');
        $this->scan();
        $left = $this->item('Goedam - S01E02 - Special Guest.mkv');

        $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02', 'S01E03'], $this->episodes(), 'The episode the file left keeps its row.');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_items WHERE id = ' . $left), 'The item the file left stays.');
    }

    /** Sonarr can have a file on another episode than its name numbers, and Reorder Files puts it there. */
    public function testARenameThatKeepsTheNumberKeepsTheFileOnTheEpisodeItWasPlacedOn(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'three');
        $this->scan();
        $this->place('Goedam - S01E02 - WEBDL-720p.mkv', 1, [3]);

        $this->move('Goedam - S01E02 - WEBDL-720p.mkv', 'Goedam - S01E02 - Bluray-1080p.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
    }

    public function testARenameToANameWithNoNumberKeepsTheFileOnItsEpisode(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Destination.mkv', 'two');
        $this->scan();

        $this->move('Goedam - S01E02 - Destination.mkv', 'Destination.mkv');
        $this->scan();

        self::assertSame(['Destination.mkv' => ['S01E02']], $this->places());
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('multiEpisodeRenames')]
    public function testARenameBetweenOneAndSeveralEpisodesTakesTheEpisodesOfTheNewName(string $from, string $to, array $expected): void
    {
        $this->write($this->season() . '/' . $from, 'bytes');
        $this->scan();

        $this->move($from, $to);
        $this->scan();

        self::assertSame([$to => $expected], $this->places());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function multiEpisodeRenames(): iterable
    {
        yield 'one to two' => ['Goedam - S01E05.mkv', 'Goedam - S01E05-E06.mkv', ['S01E05', 'S01E06']];
        yield 'two to one' => ['Goedam - S01E05-E06.mkv', 'Goedam - S01E06.mkv', ['S01E06']];
        yield 'two to two' => ['Goedam - S01E05-E06.mkv', 'Goedam - S01E06-E07.mkv', ['S01E06', 'S01E07']];
    }

    /**
     * A file no Sonarr holds goes by its name, so it is on every episode its name gives in each of the six
     * multi-episode styles Sonarr writes, as a new file, after a rename, and after another file replaced it.
     *
     * @param list<string> $expected
     */
    #[DataProvider('multiEpisodeStyles')]
    public function testAFileWithoutSonarrIsOnEveryEpisodeOfItsName(string $name, array $expected): void
    {
        $this->write($this->season() . '/Goedam - S01E09.mkv', 'renamed later');
        $this->write($this->season() . '/' . $name, 'new');
        $this->scan();
        self::assertSame($expected, $this->places()[$name], 'New.');

        $this->write($this->season() . '/' . $name, 'another file, under the same name');
        $this->scan();
        self::assertSame($expected, $this->places()[$name], 'Replaced.');

        unlink($this->season() . '/' . $name);
        $this->move('Goedam - S01E09.mkv', $name);
        $this->scan();
        self::assertSame([$name => $expected], $this->places(), 'Renamed.');
        $this->scan();
        self::assertSame([$name => $expected], $this->places(), 'And after one more scan.');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function multiEpisodeStyles(): iterable
    {
        $three = ['S01E04', 'S01E05', 'S01E06'];
        yield 'Extend' => ['Goedam - S01E04-05-06.mkv', $three];
        yield 'Duplicate' => ['Goedam - S01E04.S01E05.mkv', ['S01E04', 'S01E05']];
        yield 'Repeat' => ['Goedam - S01E04E05E06.mkv', $three];
        yield 'Scene' => ['Goedam - S01E04-E05-E06.mkv', $three];
        yield 'Range' => ['Goedam - S01E04-06.mkv', $three];
        yield 'Prefixed Range' => ['Goedam - S01E04-E06.mkv', $three];
    }

    public function testOneOfTwoFilesOfAnEpisodeMovesAndTheOtherStays(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'two');
        $this->write($this->season() . '/Goedam - S01E02 - Bluray-1080p.mkv', 'three');
        $this->scan();
        $this->answer('S01E02', '7896593');

        $this->move('Goedam - S01E02 - Bluray-1080p.mkv', 'Goedam - S01E03 - Bluray-1080p.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E02'], 'Goedam - S01E03 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => '7896593'], $this->answers(), 'The match a person chose stays with the file that stayed.');
    }

    public function testTwoFilesThatSwapTheirNumbersTakeTheirChosenMatchesAlong(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'guest');
        $this->write($this->season() . '/Goedam - S01E03 - Destination.mkv', 'destination');
        $this->scan();
        $this->answer('S01E02', 'guest');
        $this->answer('S01E03', 'destination');

        $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->move('Goedam - S01E03 - Destination.mkv', 'Goedam - S01E02 - Destination.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - Destination.mkv' => ['S01E02'], 'Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => 'destination', 'S01E03' => 'guest'], $this->answers());
    }

    /** Names that hold only numbers are found at each other's path, so the bytes say which file is which. */
    public function testTwoFilesThatSwapTheirWholeNamesTakeTheirChosenMatchesAlong(): void
    {
        $this->write($this->season() . '/Goedam S01E02.mkv', 'the special guest');
        $this->write($this->season() . '/Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->answer('S01E02', 'guest');
        $this->answer('S01E03', 'destination');

        $this->move('Goedam S01E02.mkv', 'between.tmp');
        $this->move('Goedam S01E03.mkv', 'Goedam S01E02.mkv');
        $this->move('between.tmp', 'Goedam S01E03.mkv');
        $this->scan();

        self::assertSame(['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => 'destination', 'S01E03' => 'guest'], $this->answers());
    }

    public function testAFileRenamedIntoAnotherSeasonsFolderMovesToThatSeason(): void
    {
        $from = $this->write($this->season() . '/Goedam - S01E08 - Birth.mkv', 'birth');
        $this->scan();
        $this->answer('S01E08', 'birth');

        self::assertTrue(mkdir($this->season('Season 02')));
        self::assertTrue(rename($from, $this->season . '/Goedam - S02E01 - Birth.mkv'));
        $this->scan();

        self::assertSame(['Goedam - S02E01 - Birth.mkv' => ['S02E01']], $this->places());
        self::assertSame(['S02E01' => 'birth'], $this->answers());
    }

    /** A new file of that name makes the episode too, so a rename does. */
    public function testANumberTheSeriesDoesNotHaveMakesTheEpisodeAsANewFileDoes(): void
    {
        $this->write($this->season() . '/Goedam - S01E08.mkv', 'birth');
        $this->scan();

        $this->move('Goedam - S01E08.mkv', 'Goedam - S01E99.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E99.mkv' => ['S01E99']], $this->places());
    }

    public function testASubtitleRenamedWithItsVideoGoesAlongAndOneThatKeptItsNameStays(): void
    {
        foreach (['Goedam - S01E02.mkv' => 'video', 'Goedam - S01E02.en.srt' => 'english', 'Goedam - S01E02.ko.srt' => 'korean'] as $name => $bytes) {
            $this->write($this->season() . '/' . $name, $bytes);
        }
        $this->scan();

        $this->move('Goedam - S01E02.mkv', 'Goedam - S01E03.mkv');
        $this->move('Goedam - S01E02.en.srt', 'Goedam - S01E03.en.srt');
        $this->scan();

        self::assertSame(['Goedam - S01E02.ko.srt' => ['S01E02'], 'Goedam - S01E03.en.srt' => ['S01E03'], 'Goedam - S01E03.mkv' => ['S01E03']], $this->places());
    }

    /** The folder watcher names the two paths of a rename, and its scan reads those alone. */
    public function testTheWatchersScanMovesTheFileToo(): void
    {
        $from = $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'three');
        $this->scan();
        $this->answer('S01E02', 'guest');

        $to = $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->scan(files: [$from, $to]);

        self::assertSame(['Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E03' => 'guest'], $this->answers());
    }

    /** Rename in Sonarr records each rename itself, so the next scan finds the file unchanged and never asks about it. */
    public function testARenameATaskRecordedMovesTheFileBeforeTheNextScan(): void
    {
        $this->write($this->season() . '/Goedam.S01E02.Bluray-1080p.mkv', 'three');
        $this->write($this->season() . '/Goedam.S01E02.Bluray-1080p.en.srt', 'english');
        $this->scan();
        $this->answer('S01E02', 'guest');

        $fileId = $this->fileId('Goedam.S01E02.Bluray-1080p.mkv');
        $file = new TaskRunFile($this->season . '/Goedam.S01E02.Bluray-1080p.mkv');
        $file->setItemDataValue('__originalPath', $file->getRealPath());
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $fileId]);
        // Sonarr renames the subtitle beside the video, so its row follows before the video's does.
        $this->recordRename('Goedam.S01E02.Bluray-1080p.en.srt', 'Goedam - S01E03 - Special Guest.en.srt');
        $video = $this->move('Goedam.S01E02.Bluray-1080p.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $batch = new BatchContext([$file]);
        $batch->setOutcome($file, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($video, OutputKind::Move))->build());
        $reconciler = $this->container()->get(OutputFileReconciler::class);
        self::assertInstanceOf(OutputFileReconciler::class, $reconciler);
        $history = [];
        $reconciler->reconcile([$file], $batch, $history);

        $expected = ['Goedam - S01E03 - Special Guest.en.srt' => ['S01E03'], 'Goedam - S01E03 - Special Guest.mkv' => ['S01E03']];
        self::assertSame($expected, $this->places());
        self::assertSame(['S01E03' => 'guest'], $this->answers());
        $this->scan();
        self::assertSame($expected, $this->places());
    }

    /** A sync can put the file on another episode between a task's rename and the write that records it. */
    public function testARecordedRenameKeepsTheEpisodeASyncPutTheFileOnMeanwhile(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'three');
        $this->write($this->season . '/Goedam - S01E03.mkv', 'another version');
        $this->scan();
        $fileId = $this->fileId('Goedam - S01E02 - WEBDL-720p.mkv');
        $files = $this->container()->get(MediaFileLifecycleRepository::class);
        self::assertInstanceOf(MediaFileLifecycleRepository::class, $files);
        $new = $this->move('Goedam - S01E02 - WEBDL-720p.mkv', 'Goedam - S01E02 - Bluray-1080p.mkv');
        touch($new, 1_700_000_000);
        clearstatcache();

        $recorded = $files->recordFileMoved($fileId, $new, '2026-12-15 00:00:00', function (): string {
            $this->place('Goedam - S01E02 - WEBDL-720p.mkv', 1, [3]);

            return 'the new edge hash';
        });

        self::assertTrue($recorded['ok']);
        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03'], 'Goedam - S01E03.mkv' => ['S01E03']], $this->places());
    }

    public function testARenameATaskRecordedThatKeepsTheNumberKeepsTheItem(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'three');
        $this->scan();
        $this->place('Goedam - S01E02 - WEBDL-720p.mkv', 1, [3]);
        $item = $this->item('Goedam - S01E02 - WEBDL-720p.mkv');

        $this->recordRename('Goedam - S01E02 - WEBDL-720p.mkv', 'Goedam - S01E02 - Bluray-1080p.mkv');

        self::assertSame($item, $this->item('Goedam - S01E02 - Bluray-1080p.mkv'));
        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
    }

    /** Reorder Files and Rename Files change one file of an episode, and the other version was not asked about. */
    public function testPlacingOneOfTwoFilesOfAnEpisodeLeavesTheOtherOnIt(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'two');
        $this->write($this->season() . '/Goedam - S01E02 - Bluray-1080p.mkv', 'three');
        $this->scan();

        $this->place('Goedam - S01E02 - Bluray-1080p.mkv', 1, [3]);

        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03'], 'Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E02']], $this->places());

        $followed = $this->renumbered()->follow($this->fileId('Goedam - S01E02 - WEBDL-720p.mkv'), $this->season . '/Goedam - S01E04 - WEBDL-720p.mkv');
        self::assertTrue($followed->isSuccess(), $followed->getMessage());
        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03'], 'Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E04']], $this->places());
    }

    private function recordRename(string $from, string $to): void
    {
        $id = $this->fileId($from);
        $lineage = $this->container()->get(ProcessedFileLineageService::class);
        self::assertInstanceOf(ProcessedFileLineageService::class, $lineage);
        $recorded = $lineage->recordFileMoved($id, $this->move($from, $to), false);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
    }
}
