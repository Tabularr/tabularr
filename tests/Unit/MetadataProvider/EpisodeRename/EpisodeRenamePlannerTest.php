<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\EpisodeRename\SeriesRenameStop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Support\EpisodeRenameDatabaseTest;

#[CoversClass(EpisodeRenamePlanner::class)]
#[CoversClass(EpisodeRenameFile::class)]
#[CoversClass(SeriesRenamePlan::class)]
#[UsesClass(SeriesRenameStop::class)]
final class EpisodeRenamePlannerTest extends EpisodeRenameDatabaseTest
{
    public function testASeriesTakesTheOrdersNumbersAndItsFilesMoveToTheirSeasonsFolder(): void
    {
        $this->twoSeasonsIntoOne();

        $plan = $this->plan();

        self::assertNull($plan->stop);
        self::assertSame(['S02E01' => 'Season 01/Show - S01E03 - Title 21.mkv', 'S02E02' => 'Season 01/Show - S01E04 - Title 22.mkv'], $this->renames($plan));
        self::assertSame([4, 4, 'TMDB Aired', 'Show (2019)'], [$plan->counted(), $plan->held(), $plan->orderLabel, $plan->title]);
        self::assertCount(2, $plan->changingSeason());
    }

    public function testASeriesTakesTheNumbersOfATvdbOrderThroughTheMatchesOfTvdbsEpisodes(): void
    {
        $this->service = 'thetvdb';
        $this->twoSeasonsIntoOne();

        $plan = $this->plan();

        self::assertNull($plan->stop);
        self::assertSame(['S02E01' => 'Season 01/Show - S01E03 - Title 21.mkv', 'S02E02' => 'Season 01/Show - S01E04 - Title 22.mkv'], $this->renames($plan));
        self::assertSame([4, 'TVDB Aired', 'thetvdb'], [$plan->held(), $plan->orderLabel, $plan->service]);
    }

    public function testFilesStayInTheirFolderWhereTheRunDoesNotMoveThem(): void
    {
        $this->twoSeasonsIntoOne();

        self::assertSame(['S02E01' => 'Season 02/Show - S01E03 - Title 21.mkv', 'S02E02' => 'Season 02/Show - S01E04 - Title 22.mkv'], $this->renames($this->plan(seasonFolders: false)));
    }

    public function testASeriesAMediaManagerHoldsIsLeft(): void
    {
        $this->twoSeasonsIntoOne();
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 4, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");

        $plan = $this->plan();

        self::assertSame('Sonarr', $plan->stop?->who);
        self::assertSame([], $plan->moves);
    }

    public function testASeriesWithoutTheOrderIsLeftAndSaysWhy(): void
    {
        $this->twoSeasonsIntoOne();
        $this->order = [];

        self::assertSame('No order', $this->plan()->stop?->reason);
    }

    public function testAMovieIsLeft(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'movie'");
        $this->order = [[1, 1, 'e11']];

        self::assertSame('It is not a series', $this->plan()->stop?->reason);
    }

    public function testOneFileTheOrderDoesNotHoldStopsTheSeriesUnlessItIsRenamedInPart(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Season 02/Show - S02E03.mkv', 2, [3], ['']);

        $whole = $this->plan();
        $part = $this->plan(inPart: true);

        self::assertSame(EpisodeRenameState::NotHeld, $whole->stop?->state);
        self::assertSame([[], 5, 4], [$whole->moves, $whole->counted(), $whole->held()]);
        self::assertNull($part->stop);
        self::assertSame(['S02E01', 'S02E02'], array_keys($this->renames($part)));
    }

    public function testAFileThatWaitsForReviewStopsTheSeriesAndOneAtItsOwnNumberDoesNot(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Season 02/Show - S02E03.mkv', 2, [3], ['e23'], 'review');
        $this->order[] = [1, 5, 'e23'];
        self::assertSame(EpisodeRenameState::Review, $this->plan()->stop?->state);

        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [1, 3, 'e21'], [1, 4, 'e22'], [2, 3, 'e23']];
        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Number\"]', joined = 1 WHERE state = 'review'");
        self::assertNull($this->plan()->stop);
    }

    public function testTwoEpisodesNextToEachOtherAreRenamedAndTwoApartStopTheSeries(): void
    {
        $this->episode('Season 02/Show - S02E03-E04 - Drift.mkv', 2, [3, 4], ['a', 'b']);
        $this->order = [[1, 15, 'a'], [1, 16, 'b']];
        self::assertSame(['S02E03-E04' => 'Season 01/Show - S01E15-E16 - Drift.mkv'], $this->renames($this->plan()));

        $this->order = [[1, 15, 'a'], [1, 17, 'b']];
        self::assertSame(EpisodeRenameState::Apart, $this->plan()->stop?->state);

        // The order has them the other way round, which a name cannot say.
        $this->order = [[1, 16, 'a'], [1, 15, 'b']];
        self::assertSame(EpisodeRenameState::Apart, $this->plan()->stop->state);

        $this->order = [[1, 15, 'a'], [2, 1, 'b']];
        self::assertSame(EpisodeRenameState::Apart, $this->plan()->stop?->state);
    }

    /** A file's number names each episode it holds, and those of two seasons with their own seasons. */
    public function testAFilesNumberNamesEachEpisodeItHolds(): void
    {
        $this->episode('a.mkv', 2, [3, 4], []);
        $this->episode('b.mkv', 2, [5, 7], []);
        $this->episode('c.mkv', 2, [1], []);
        $this->episode('d.mkv', 1, [24], []);
        $this->exec("UPDATE media_entry_items SET media_item_id = (SELECT media_item_id FROM media_files WHERE filename = 'd.mkv'), position = 2 WHERE media_entry_id = {$this->entryId(2, 1)}");

        $numbers = [];
        foreach ($this->renameRepository()->files(1)->getValue() as $file) {
            $numbers[basename($file->path)] = $file->number();
        }

        self::assertSame(['a.mkv' => 'S02E03-E04', 'b.mkv' => 'S02E05, E07', 'd.mkv' => 'S01E24, S02E01'], $numbers);
    }

    public function testTwoEpisodesTheProviderJoinsAreOneNumber(): void
    {
        $this->episode('Season 02/Show - S02E03-E04 - Drift.mkv', 2, [3, 4], ['a', 'a']);
        $this->order = [[1, 15, 'a']];

        self::assertSame(['S02E03-E04' => 'Season 01/Show - S01E15 - Drift.mkv'], $this->renames($this->plan()));
    }

    public function testTwoFilesOfOneNumberStopTheSeriesAndVersionsOfOneEpisodeDoNot(): void
    {
        $this->episode('Season 02/Show - S02E01.mkv', 2, [1], ['a']);
        $this->episode('Season 02/Show - S02E02.mkv', 2, [2], ['a']);
        $this->order = [[1, 7, 'a']];
        $plan = $this->plan();
        self::assertSame(EpisodeRenameState::Conflict, $plan->stop?->state);
        self::assertSame('S01E07', $plan->inState(EpisodeRenameState::Conflict)[0]->newNumber());

        $this->exec('DELETE FROM media_files WHERE filename LIKE \'%E02%\'');
        $this->episode('Season 02/Show - S02E01 - 4K.mkv', 2, [1], ['a']);
        self::assertNull($this->plan()->stop);
    }

    public function testAFileLeftInPartKeepsItsNumberFromEveryOther(): void
    {
        // S01E03 has no match, so it keeps the number S02E01 would take, and S02E02 the one after.
        $this->twoSeasonsIntoOne();
        $this->episode('Season 01/Show - S01E03 - Unknown.mkv', 1, [3], ['']);
        $this->episode('Season 02/Show - S02E03 - Third.mkv', 2, [3], ['e23']);
        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [1, 3, 'e21'], [2, 1, 'e22'], [2, 2, 'e23']];

        $plan = $this->plan(inPart: true);

        self::assertNull($plan->stop);
        self::assertSame(EpisodeRenameState::Conflict, $plan->file($this->show . '/Season 02/Show - S02E01 - Title 21.mkv')?->state);
        self::assertSame([], $this->renames($plan), 'Each file left keeps the next one from its number.');
    }

    public function testANameIsFreeWhenItsTurnComes(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->episode('Season 01/Show S01E03.mkv', 1, [3], ['c']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b'], [1, 4, 'c']];

        $plan = $this->plan();

        self::assertSame(['Show S01E03.mkv', 'Show S01E02.mkv', 'Show S01E01.mkv'], array_map(basename(...), $plan->moves));
        self::assertSame([$this->show . '/Season 01/Show S01E03.mkv'], $plan->after[$this->show . '/Season 01/Show S01E02.mkv']);
    }

    /** Files that get each other's names are planned one after the other as one step, and files that follow each other wait as ever. */
    public function testFilesThatTradeNamesAreRenamedInOneStep(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 1, 'b']];
        $plan = $this->plan();
        self::assertNull($plan->stop);
        $pair = [$this->show . '/Season 01/Show S01E01.mkv', $this->show . '/Season 01/Show S01E02.mkv'];
        self::assertCount(1, $plan->rings);
        self::assertEqualsCanonicalizing($pair, $plan->rings[0]);
        self::assertSame($plan->rings[0], $plan->ringOf($pair[1]));
        self::assertSame([], $plan->after);

        $this->episode('Season 01/Show S01E03.mkv', 1, [3], ['c']);
        $this->episode('Season 01/Show S01E04.mkv', 1, [4], ['d']);
        $this->order = [[1, 2, 'a'], [1, 1, 'b'], [1, 4, 'c'], [1, 5, 'd']];
        $plan = $this->plan();
        self::assertCount(1, $plan->rings);
        self::assertSame([], $plan->ringOf($this->show . '/Season 01/Show S01E03.mkv'));
        self::assertSame([$this->show . '/Season 01/Show S01E03.mkv' => [$this->show . '/Season 01/Show S01E04.mkv']], $plan->after);

        $this->exec('DELETE FROM media_files');
        $this->exec('DELETE FROM media_entry_items');
        $this->episode('Season 01/Show S01E01 One.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02 Two.mkv', 1, [2], ['b']);
        $plan = $this->plan();
        self::assertNull($plan->stop);
        self::assertSame(['S01E01' => 'Season 01/Show S01E02 One.mkv', 'S01E02' => 'Season 01/Show S01E01 Two.mkv'], $this->renames($plan));
    }

    /** Where one file of the ring gets no new name, the ones that would take its name keep theirs and name it. */
    public function testAFileThatKeepsItsNameKeepsTheRingFromRenaming(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 1, 'b']];
        $first = $this->show . '/Season 01/Show S01E01.mkv';
        $second = $this->show . '/Season 01/Show S01E02.mkv';

        $plan = $this->plan(inPart: true, run: [$first]);

        self::assertSame([], $plan->moves);
        self::assertSame(EpisodeRenameState::NotInRun, $plan->file($second)?->state);
        self::assertTrue($plan->file($first)?->waits());
        self::assertSame($second, $plan->file($first)->detail);
        self::assertSame('', $plan->sharedNumber(), 'No two files would have one number, because one only waits for the other.');
        self::assertSame(EpisodeRenameState::NotInRun, $this->plan(run: [$first])->stop?->state);
    }

    public function testANameAnotherFileHoldsStopsTheSeries(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 01/Show - S01E03 - Title 21.mkv', 'a file no scan has found');

        self::assertSame(EpisodeRenameState::NameTaken, $this->plan()->stop?->state);
    }

    public function testAFileTheRunDoesNotHoldStopsTheSeriesOnlyWhereItNeedsANewNumber(): void
    {
        $this->twoSeasonsIntoOne();
        $moving = [$this->show . '/Season 02/Show - S02E01 - Title 21.mkv', $this->show . '/Season 02/Show - S02E02 - Title 22.mkv'];

        self::assertNull($this->plan(run: $moving)->stop);
        $plan = $this->plan(run: [$moving[0]]);
        self::assertSame(EpisodeRenameState::NotInRun, $plan->stop?->state);
        self::assertSame(['S02E01'], array_keys($this->renames($this->plan(inPart: true, run: [$moving[0]]))));
    }

    public function testANameWithoutItsNumberAFolderWithOneAndALongNameStopTheSeries(): void
    {
        $this->episode('Season 02/Show Deep.mkv', 2, [1], ['a']);
        $this->order = [[1, 7, 'a']];
        self::assertSame(EpisodeRenameState::NoNumber, $this->plan()->stop?->state);

        $this->exec('DELETE FROM media_files');
        $this->exec('DELETE FROM media_entry_items');
        $this->episode('Season 02/Show.S02E01.1080p/Show.S02E01.mkv', 2, [1], ['a']);
        self::assertSame(EpisodeRenameState::FolderNumber, $this->plan()->stop?->state);
        self::assertNull($this->plan(seasonFolders: false)->stop);

        $this->exec('DELETE FROM media_files');
        $this->exec('DELETE FROM media_entry_items');
        $this->episode('Season 02/Show S02E01 ' . str_repeat('x', 190) . '.mkv', 2, [1], ['a'], onDisk: false);
        $plan = $this->plan();
        self::assertSame(EpisodeRenameState::TooLong, $plan->stop?->state);
        self::assertSame('255 bytes.', $plan->inState(EpisodeRenameState::TooLong)[0]->detail);
    }

    public function testASpecialTheOrderDoesNotHoldKeepsItsNameAndOneItHoldsTakesItsNumber(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Specials/Show - S00E01.mkv', 0, [1], ['']);
        $this->episode('Specials/Show - S00E02.mkv', 0, [2], ['s']);
        $this->order[] = [0, 9, 's'];

        $plan = $this->plan();

        self::assertNull($plan->stop);
        self::assertSame(4, $plan->counted());
        self::assertSame('Specials/Show - S00E09.mkv', $this->renames($plan)['S00E02']);
        self::assertArrayNotHasKey('S00E01', $this->renames($plan));
    }

    public function testAnAbsoluteOrderIsOneSeason(): void
    {
        $this->twoSeasonsIntoOne();
        $this->absolute = true;
        $this->order = [[1, 1, 'e11', 1], [1, 2, 'e12', 2], [2, 1, 'e21', 3], [2, 2, 'e22', 4]];

        self::assertSame(['S02E01' => 'Season 01/Show - S01E03 - Title 21.mkv', 'S02E02' => 'Season 01/Show - S01E04 - Title 22.mkv'], $this->renames($this->plan()));
    }

    public function testAnEpisodeAnOrderListsTwiceKeepsTheNumberTheFileHas(): void
    {
        $this->episode('Season 02/Show - S02E05.mkv', 2, [5], ['a']);
        $this->order = [[1, 1, 'a'], [2, 5, 'a']];

        self::assertSame([], $this->plan()->moves);
    }

    public function testAFileInNoSeasonFolderStaysInItsFolder(): void
    {
        $this->episode('Show - S02E01.mkv', 2, [1], ['a']);
        $this->order = [[1, 13, 'a']];

        self::assertSame(['S02E01' => 'Show - S01E13.mkv'], $this->renames($this->plan()));
    }

    public function testTwoFilesAPersonChoseForOneEpisodeAreNamedAsItsPartsFromTheFirst(): void
    {
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['a']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.avi', 1, [5], ['a']);
        $this->order = [[1, 3, 'a']];

        $plan = $this->plan(parts: [[$this->fileId('Show - S01E03 - Pilot.mkv'), $this->fileId('Show - S01E05 - Pilot Continued.avi')]]);

        self::assertNull($plan->stop);
        self::assertSame([
            'S01E03' => 'Season 01/Show - S01E03 - Pilot - part1.mkv',
            'S01E05' => 'Season 01/Show - S01E03 - Pilot - part2.avi',
        ], $this->renames($plan), 'part 1 already has the number and still takes its ending, and part 2 is named from part 1 with its own extension');
        self::assertSame([1, 2], array_map(static fn(string $path): int => $plan->file($path)->part ?? 0, $plan->moves));
    }

    public function testTwoFilesOfOneNumberNobodyChoseAsPartsStillStopTheSeries(): void
    {
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['a']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], ['a']);
        $this->episode('Season 01/Show - S01E06 - Other.mkv', 1, [6], ['b']);
        $this->order = [[1, 3, 'a'], [1, 4, 'b']];

        self::assertSame(EpisodeRenameState::Conflict, $this->plan()->stop?->state);

        $this->exec('DELETE FROM media_files WHERE filename LIKE \'%E03%\'');
        $other = $this->plan(parts: [[$this->fileId('Show - S01E05 - Pilot Continued.mkv'), $this->fileId('Show - S01E06 - Other.mkv')]]);
        self::assertSame([
            'S01E05' => 'Season 01/Show - S01E03 - Pilot Continued.mkv',
            'S01E06' => 'Season 01/Show - S01E04 - Other.mkv',
        ], $this->renames($other), 'a group the order places on two episodes is no group of parts');
    }

    public function testAChosenFirstPartKeepsItsPartEndingAndTheSecondIsNamedFromIt(): void
    {
        $this->episode('Season 02/Show - S02E01 - Pilot pt1.mkv', 2, [1], ['a']);
        $this->episode('Season 02/Show - S02E02 - Something.mkv', 2, [2], ['a']);
        $this->order = [[1, 7, 'a']];

        $plan = $this->plan(parts: [[$this->fileId('Show - S02E01 - Pilot pt1.mkv'), $this->fileId('Show - S02E02 - Something.mkv')]]);

        self::assertSame([
            'S02E01' => 'Season 01/Show - S01E07 - Pilot pt1.mkv',
            'S02E02' => 'Season 01/Show - S01E07 - Pilot pt2.mkv',
        ], $this->renames($plan), 'part 2 is named from part 1 with its ending, and both move to part 1\'s season folder, so Plex stacks them');
    }

    public function testAPartEndingAFileHasIsKeptThroughARenumber(): void
    {
        $this->episode('Season 01/Show - S01E01 - Pilot - part1.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show - S01E02 - Second pt2.mkv', 1, [2], ['b']);
        $this->order = [[1, 4, 'a'], [1, 5, 'b']];

        self::assertSame([
            'S01E01' => 'Season 01/Show - S01E04 - Pilot - part1.mkv',
            'S01E02' => 'Season 01/Show - S01E05 - Second pt2.mkv',
        ], $this->renames($this->plan()));
    }

    public function testPartsSwapAndRotateWithOtherFilesWithoutTakingANameStillHeld(): void
    {
        // E01 and E02 swap, E03 and E04 rotate onto E03 as its parts, and E05 takes E04's number.
        $this->episode('Season 01/Show - S01E01 - One.mkv', 1, [1], ['b']);
        $this->episode('Season 01/Show - S01E02 - Two.mkv', 1, [2], ['a']);
        $this->episode('Season 01/Show - S01E03 - Three.mkv', 1, [3], ['d']);
        $this->episode('Season 01/Show - S01E04 - Four.mkv', 1, [4], ['c']);
        $this->episode('Season 01/Show - S01E05 - Five.mkv', 1, [5], ['c']);
        $this->order = [[1, 1, 'a'], [1, 2, 'b'], [1, 3, 'c'], [1, 4, 'd']];

        $plan = $this->plan(parts: [[$this->fileId('Show - S01E04 - Four.mkv'), $this->fileId('Show - S01E05 - Five.mkv')]]);

        self::assertNull($plan->stop);
        self::assertSame([
            'S01E01' => 'Season 01/Show - S01E02 - One.mkv',
            'S01E02' => 'Season 01/Show - S01E01 - Two.mkv',
            'S01E03' => 'Season 01/Show - S01E04 - Three.mkv',
            'S01E04' => 'Season 01/Show - S01E03 - Four - part1.mkv',
            'S01E05' => 'Season 01/Show - S01E03 - Four - part2.mkv',
        ], $this->renames($plan));
        // Each file waits for every file whose number it takes, so no two files are on one number midway.
        $turns = array_flip(array_map(basename(...), $plan->moves));
        self::assertLessThan($turns['Show - S01E04 - Four.mkv'], $turns['Show - S01E03 - Three.mkv'] ?? PHP_INT_MAX, 'E03 leaves its number before part 1 takes it');
    }

    private function fileId(string $name): int
    {
        $row = $this->rows("SELECT id FROM media_files WHERE filename = '" . str_replace("'", "''", $name) . "'")[0] ?? [];

        return \App\Core\Utils\Cast::toInt($row['id'] ?? 0);
    }

    /**
     * @param list<string>|null $run
     * @param list<list<int>> $parts
     */
    private function plan(bool $seasonFolders = true, bool $inPart = false, ?array $run = null, array $parts = []): SeriesRenamePlan
    {
        $planned = $this->planner()->plan(1, 'series', $seasonFolders, $inPart, $run, parts: $parts);
        self::assertTrue($planned->isSuccess(), $planned->getMessage());

        return $planned->getValue();
    }

    /** @return array<string, string> The new paths below the show by the number each file has. */
    private function renames(SeriesRenamePlan $plan): array
    {
        $renames = [];
        foreach ($plan->moves as $path) {
            $file = $plan->file($path);
            $renames[$file?->number() ?? ''] = substr($file->newPath ?? '', strlen($this->show) + 1);
        }
        ksort($renames);

        return $renames;
    }
}
