<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Identity\PeopleRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildMusicCreditsSystemTask;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/** Checks music credit repairs through the manual system task against in-memory SQLite. */
final class RebuildMusicCreditsSystemTaskTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    public function testRepairSplitsCollapsedArtistsAndKeepsEveryFileAndPlexRole(): void
    {
        $this->seedDamagedAlbum();
        $beforePlex = $this->rows("SELECT * FROM media_title_people WHERE role_kind <> 'performer' ORDER BY id");
        self::assertSame([1], self::assertSucceeded($this->people()->invalidMusicBrainzPeople()));
        $result = $this->runTask();
        self::assertSucceeded($result);
        self::assertStringContainsString('Cleared 1 artist ID and read 2 files.', $result->getMessage());
        self::assertSame([
            ['name' => 'Alice', 'musicbrainz_artist_id' => 'alice-id'],
            ['name' => 'Bob', 'musicbrainz_artist_id' => 'bob-id'],
            ['name' => 'Second', 'musicbrainz_artist_id' => 'second-id'],
        ], $this->rows("SELECT p.name, p.musicbrainz_artist_id FROM media_title_people c
            JOIN people p ON p.id = c.person_id WHERE c.role_kind = 'performer' ORDER BY p.name"));
        self::assertSame([
            ['media_entry_id' => 1, 'name' => 'Guest', 'musicbrainz_artist_id' => null],
            ['media_entry_id' => 2, 'name' => 'Second', 'musicbrainz_artist_id' => 'second-id'],
        ], $this->rows("SELECT c.media_entry_id, p.name, p.musicbrainz_artist_id FROM media_entry_people c
            JOIN people p ON p.id = c.person_id WHERE c.role_kind = 'performer' ORDER BY c.media_entry_id"));
        self::assertSame([['name' => 'Composer'], ['name' => 'Producer']], $this->rows("SELECT p.name
            FROM media_entry_people c JOIN people p ON p.id = c.person_id WHERE c.role_kind <> 'performer' ORDER BY p.name"));
        self::assertSame($beforePlex, $this->rows("SELECT * FROM media_title_people WHERE role_kind <> 'performer' ORDER BY id"));
        self::assertSame(1, $this->db->querySingle("SELECT count(*) FROM people WHERE name = 'Stale'"));
        $snapshot = $this->snapshot();
        self::assertSucceeded($this->runTask());
        self::assertSame($snapshot, $this->snapshot(), 'A second rebuild preserves people, credits, row ids and timestamps.');
    }

    public function testJoinedIdsClearAndAmbiguousOrUnsupportedSingleIdsStay(): void
    {
        $this->seedTrack();
        $this->tags(1, 'Tool', 'tool-album', 'Tool', 'tool-track');
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (1, 'Tool', 'tool-track', '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
            (2, 'Joined', 'one / two', '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
            (3, 'Unverified', 'unknown', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
            VALUES (1, 1, 'performer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        self::assertSame([2], self::assertSucceeded($this->people()->invalidMusicBrainzPeople()));
        self::assertSucceeded($this->runTask());
        self::assertSame([
            ['id' => 1, 'musicbrainz_artist_id' => 'tool-track'],
            ['id' => 2, 'musicbrainz_artist_id' => null],
            ['id' => 3, 'musicbrainz_artist_id' => 'unknown'],
        ], $this->rows('SELECT id, musicbrainz_artist_id FROM people WHERE id <= 3 ORDER BY id'));
        self::assertSame([], self::assertSucceeded($this->people()->invalidMusicBrainzPeople()));
    }

    public function testDefaultIncludesTitlesLinkedToClearedPeopleWithoutAnIdConflict(): void
    {
        $this->seedTrack();
        $this->tags(1, 'Joined', null, 'Joined', null);
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at)
            VALUES (1, 'Joined', 'one;two', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at)
            VALUES (1, 1, 'performer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $result = $this->runTask();
        self::assertSucceeded($result);
        self::assertStringContainsString('Cleared 1 artist ID and read 1 file.', $result->getMessage());
        self::assertSame([['name' => 'Joined', 'musicbrainz_artist_id' => null]], $this->rows('SELECT name, musicbrainz_artist_id FROM people'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM media_title_people'));
    }

    public function testWidenedScopeRebuildsMatchingIdsThatDefaultLeavesAlone(): void
    {
        $this->seedTrack();
        $this->tags(1, 'Artist', 'artist-id', 'Artist', 'artist-id');
        $default = $this->runTask();
        self::assertSucceeded($default);
        self::assertStringContainsString('No changes needed.', $default->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_title_people'));
        $all = $this->runTask(true);
        self::assertSucceeded($all);
        self::assertStringContainsString('1 title rebuilt.', $all->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM media_title_people'));
        $snapshot = $this->snapshot();
        self::assertSucceeded($this->runTask(true));
        self::assertSame($snapshot, $this->snapshot());
    }

    public function testAlbumRollupIncludesATaggedFileWithoutAnEntry(): void
    {
        $this->seedTrack();
        $this->tags(1, 'Artist', 'artist-id', 'Artist', 'artist-id');
        $this->exec('DELETE FROM media_entry_items');
        self::assertSucceeded($this->runTask(true));
        self::assertSame([['name' => 'Artist']], $this->rows('SELECT p.name FROM media_title_people c JOIN people p ON p.id = c.person_id'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_entry_people'));
    }

    public function testMatchingCreditsStillKeepAnArtistIdFilledByTheRebuild(): void
    {
        $this->seedTrack();
        $this->tags(1, 'Artist', 'artist-id', 'Artist', 'artist-id');
        $this->exec("INSERT INTO people (id, name, created_at, updated_at)
            VALUES (1, 'Artist', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
            VALUES (1, 1, 'performer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at)
            VALUES (1, 1, 'performer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        self::assertSucceeded($this->runTask(true));
        self::assertSame('artist-id', $this->db->querySingle('SELECT musicbrainz_artist_id FROM people WHERE id = 1'));
        $snapshot = $this->snapshot();
        self::assertSucceeded($this->runTask(true));
        self::assertSame($snapshot, $this->snapshot());
    }

    public function testDefaultRebuildsLinkedTitlesWhoseTagsAreGone(): void
    {
        $this->seedTrack();
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at)
            VALUES (1, 'Joined', 'one;two', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
            VALUES (1, 1, 'performer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $result = $this->runTask();
        self::assertSucceeded($result);
        self::assertStringContainsString('read 0 files', $result->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM people'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_title_people'));
    }

    public function testRunDeadlineStopsBeforeClearingPeople(): void
    {
        $this->seedDamagedAlbum();
        $snapshot = $this->snapshot();
        $deadline = self::createStub(TaskDeadline::class);
        $deadline->method('runLimitFailure')->willReturn(Result::runtimeFailure('Run limit reached.'));
        $task = new RebuildMusicCreditsSystemTask($this->people(), $this->router(), new ResultHandler($this->logger), $deadline);
        $result = $task->execute(
            new TaskExecutionContext(1, TaskKeys::of(RebuildMusicCreditsSystemTask::class), [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isFailure());
        self::assertSame('Run limit reached.', $result->getMessage());
        self::assertSame($snapshot, $this->snapshot());
    }

    public function testFailedBatchRestoresDeletedCreditsAndCreatedPeople(): void
    {
        $this->seedDamagedAlbum();
        $snapshot = $this->snapshot();
        $this->exec("CREATE TRIGGER refuse_music_credit BEFORE INSERT ON media_entry_people
            BEGIN SELECT RAISE(ABORT, 'credit write refused'); END");
        $result = $this->router()->rebuildTitles([1]);
        self::assertTrue($result->isFailure());
        self::assertSame($snapshot, $this->snapshot());
    }

    public function testCancellationBeforeRepairChangesNothing(): void
    {
        $this->seedDamagedAlbum();
        $snapshot = $this->snapshot();
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(true);
        $result = $this->runTask(false, $reporter);
        self::assertTrue($result->isNoOp());
        $this->assertNormalResult($result, 'Music credit rebuild canceled.');
        self::assertSame($snapshot, $this->snapshot());
    }

    /** Cancellation after planning or before a batch leaves a routine no-op. */
    #[\PHPUnit\Framework\Attributes\DataProvider('laterCancellationPoints')]
    public function testLaterCancellationIsInformational(int $cancelAt, string $message): void
    {
        $this->seedDamagedAlbum();
        $reporter = self::createStub(TaskProgressReporter::class);
        $checks = 0;
        $reporter->method('isCancelRequested')->willReturnCallback(static function () use (&$checks, $cancelAt): bool {
            return ++$checks >= $cancelAt;
        });
        $result = $this->runTask(false, $reporter);
        self::assertTrue($result->isNoOp());
        $this->assertNormalResult($result, $message);
    }

    /** @return iterable<string, array{int, string}> */
    public static function laterCancellationPoints(): iterable
    {
        yield 'after planning' => [2, 'Music credit rebuild canceled.'];
        yield 'before a batch' => [3, 'Music credit rebuild canceled. Rebuild all music titles to finish the repair.'];
    }

    public function testTaskIsManualAndDeclaresItsWideningOption(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(RebuildMusicCreditsSystemTask::class));
        self::assertNotNull($definition);
        self::assertSame('Rebuild Music Credits', $definition->getLabel());
        self::assertFalse($definition->writesFiles());
        self::assertSame(false, $definition->getDefaultOptions()['all_music']);
        self::assertContains('all_music', array_column($definition->getOptionsSchema(), 'key'));
        self::assertStringNotContainsString(
            TaskKeys::of(RebuildMusicCreditsSystemTask::class),
            (string) file_get_contents(__DIR__ . '/../../../../src/Scheduling/ScheduleSeeder.php'),
        );
    }

    /** Seeds a collapsed album plus a second file whose matching ids do not select the title. */
    private function seedDamagedAlbum(): void
    {
        $this->seedTrack(1);
        $this->seedTrack(2);
        $this->exec('UPDATE media_items SET media_title_id = 1 WHERE id = 2');
        $this->exec('UPDATE media_entries SET media_title_id = 1, media_volume_id = 1, number = 2 WHERE id = 2');
        $this->exec('UPDATE media_entry_items SET media_title_id = 1 WHERE media_item_id = 2');
        $this->tags(1, 'Alice;Bob', 'alice-id / bob-id', 'Guest', 'guest-id');
        $this->tags(2, 'Second', 'second-id', 'Second', 'second-id');
        $this->exec("UPDATE mediainfo_music_tags SET composer = 'Composer', producer = 'Producer' WHERE media_file_id = 2");
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (1, 'Alice', 'guest-id', '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
            (2, 'Plex', NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
            (3, 'Stale', NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach (['performer' => 1, 'actor' => 2, 'director' => 2, 'writer' => 2, 'producer' => 2] as $role => $person) {
            $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
                VALUES (1, {$person}, '{$role}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
        foreach (['performer', 'composer', 'conductor', 'lyricist', 'arranger', 'producer', 'mixer', 'remixer'] as $role) {
            $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at)
                VALUES (1, 3, '{$role}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
    }

    /** Seeds a tag row with bound names and ids. */
    private function tags(int $file, string $album, ?string $albumId, string $performer, ?string $trackId): void
    {
        $stmt = $this->db->prepare('INSERT INTO mediainfo_music_tags
            (media_file_id, album_performer, musicbrainz_album_artist_id, performer, musicbrainz_artist_id, created_at, updated_at)
            VALUES (:file, :album, :album_id, :performer, :track_id, :now, :now)');
        self::assertNotFalse($stmt);
        foreach ([':file' => $file, ':album' => $album, ':album_id' => $albumId, ':performer' => $performer, ':track_id' => $trackId, ':now' => '2026-01-01 00:00:00'] as $key => $value) {
            $stmt->bindValue($key, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT));
        }
        $rows = $stmt->execute();
        self::assertNotFalse($rows);
        $rows->finalize();
        $stmt->close();
    }

    private function people(): PeopleRepository
    {
        return new PeopleRepository($this->main, $this->factory, $this->logger);
    }

    private function router(): PeopleCreditRouter
    {
        return new PeopleCreditRouter($this->main, $this->factory, $this->transaction, $this->people(), $this->logger);
    }

    /** @return Result<\App\Tasks\Execution\Models\TaskOutcome|null> */
    private function runTask(bool $all = false, ?TaskProgressReporter $reporter = null): Result
    {
        $task = new RebuildMusicCreditsSystemTask(
            $this->people(),
            $this->router(),
            new ResultHandler($this->logger),
            new TaskDeadline(self::createStub(MonotonicClock::class)),
        );
        $context = new TaskExecutionContext(1, TaskKeys::of(RebuildMusicCreditsSystemTask::class), ['all_music' => $all], [], null);
        self::assertSucceeded($task->validate($context));
        $checked = $task->execute($context, $reporter ?? self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        return ['people' => $this->rows('SELECT * FROM people ORDER BY id'),
            'title' => $this->rows('SELECT * FROM media_title_people ORDER BY id'),
            'entry' => $this->rows('SELECT * FROM media_entry_people ORDER BY id')];
    }
}
