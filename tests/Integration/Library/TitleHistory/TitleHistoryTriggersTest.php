<?php

declare(strict_types=1);

namespace Tests\Integration\Library\TitleHistory;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEventAction;
use App\Library\TitleHistory\TitleHistory;
use App\Library\TitleHistory\TitleHistoryRepository;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Library/TitleHistory/TitleHistory.php
 *
 * The triggers of the Title History write a row for every change to a title they watch, with
 * the numbers of `TitleEventAction`, and write none for a change a source makes again on every
 * read. `TitleHistory::record()` names the cause on the rows a write made. See
 * docs/MEDIA_IDENTITY.md "Title History".
 */
final class TitleHistoryTriggersTest extends LibraryMutationDatabaseTest
{
    /** Every action has a trigger that writes it, and every trigger writes an action there is. */
    public function testTheTriggersWriteTheActionsTheEnumNames(): void
    {
        $written = [];
        foreach (CurrentSchema::titleHistoryStatements() as $sql) {
            if (preg_match_all('/VALUES \([^,]+, CAST\(strftime\(\'%s\', \'now\'\) AS INTEGER\), (\d+),/', $sql, $matches) > 0) {
                foreach ($matches[1] as $number) {
                    $written[(int) $number] = true;
                }
            }
        }
        ksort($written);

        self::assertSame(array_map(static fn(TitleEventAction $action): int => $action->value, TitleEventAction::cases()), array_keys($written));
    }

    public function testAFolderChangeWritesTheOldFolderAndAnUnchangedOneWritesNothing(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("UPDATE media_titles SET updated_at = 'later', title_path = '/m/A' WHERE id = 1");
        $this->exec("UPDATE media_titles SET title_path = '/m/B' WHERE id = 1");

        self::assertSame(['1:1:0:/m/A'], $this->column("SELECT media_title_id || ':' || action || ':' || actor || ':' || value FROM media_title_events"));
    }

    /**
     * A path whose title folder was renamed leads to where the title's files are now: the folder of
     * the title it was merged into in the end, and nowhere when the folder is that title's again or
     * two titles had it.
     */
    public function testAnOldFolderLeadsToTheTitleThatHoldsItsFilesNow(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'A', '/m/A 1', 'movie', 'now', 'now'), (2, 'A', '/m/A', 'movie', 'now', 'now'), (3, 'B', '/m/B 1', 'movie', 'now', 'now'), (4, 'C', '/m/C', 'movie', 'now', 'now')");
        $this->exec('UPDATE media_titles SET merged_into_id = 2 WHERE id = 1');
        $this->exec("UPDATE media_titles SET title_path = '/m/A 2' WHERE id = 1");
        $this->exec("UPDATE media_titles SET title_path = '/m/B 2' WHERE id = 3");
        $this->exec("UPDATE media_titles SET title_path = '/m/B 1' WHERE id = 4");
        $this->exec("UPDATE media_titles SET title_path = '/m/C 1' WHERE id = 4");
        $repository = new TitleHistoryRepository($this->main, $this->logger, new SqliteRunnerFactory());

        self::assertSame(['/m/A 1' => '/m/A', '/m/C' => '/m/C 1'], $repository->foldersNow(['/m/A 1', '/m/B 1', '/m/C', '/m/none'])->getValue());

        $this->exec("UPDATE media_titles SET title_path = '/m/A 3' WHERE id = 2");
        $this->exec("UPDATE media_titles SET title_path = '/m/A 1' WHERE id = 2");
        self::assertSame(['/m/A' => '/m/A 1'], $repository->foldersNow(['/m/A 1', '/m/A'])->getValue(), 'A title that has the folder again is named by it already.');
    }

    /** A tag a connection's sync turns on is read again by that sync, and the history records only a person's and Tabularr's. */
    public function testOnlyAPersonsTagIsRecorded(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (5, 'k', 'K', 'k', 'now', 'now'), (6, 'l', 'L', 'l', 'now', 'now')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (1, 5, 'connection', '2', 'now'), (1, 6, 'person', '', 'now')");

        self::assertSame(['10:1:6'], $this->column("SELECT action || ':' || actor || ':' || value FROM media_title_events"));
    }

    /** The authority names who made the change on every row the write made, and on no earlier row. */
    public function testRecordNamesTheCauseOnTheRowsTheWriteMade(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'tmdb', 'now')");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (9, 'abcd1234', 'running', 'now')");
        $history = new TitleHistory($this->main, $this->logger, new SqliteRunnerFactory());

        $written = $history->record(TitleChangeCause::task(9), function (): Result {
            $this->exec("UPDATE media_titles SET title_path = '/m/B' WHERE id = 1");
            $this->exec("UPDATE media_title_metadata_choices SET first_source = 'thetvdb' WHERE media_title_id = 1");

            return Result::successWithInt(2);
        });

        self::assertTrue($written->isSuccess());
        self::assertSame(['21:1:', '1:0:9', '21:0:9'], $this->column("SELECT action || ':' || actor || ':' || COALESCE(job_id, '') FROM media_title_events ORDER BY id"));
    }

    /**
     * Shorten Long Paths for Windows keeps the name it gave a folder, which is Tabularr's change,
     * so the row says so rather than that a person kept the name on purpose.
     */
    public function testAShortenedFolderNameIsTabularrsChange(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A Long Name', 'movie', 'now', 'now')");
        $choices = new MediaTitleFolderChoiceRepository($this->main, $this->logger, new SqliteRunnerFactory());

        self::assertTrue($choices->keepGivenName('/m/A Long Name', 'A', '', MediaTitleFolderChoice::REASON_SHORTENED, 'now')->isSuccess());
        self::assertTrue($choices->forgetGivenName('/m/A Long Name', 'A', MediaTitleFolderChoice::REASON_SHORTENED)->isSuccess());

        self::assertSame(['22:0', '22:0'], $this->column("SELECT action || ':' || actor FROM media_title_events ORDER BY id"));
    }

    /** Rename Episodes carries a file's episode matches to the episodes it has now, which is Tabularr's change. */
    public function testEpisodeMatchesCarriedToAFilesNewEpisodesAreTabularrsChange(): void
    {
        $this->entries();
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES (11, 'themoviedb', 'person', '41', 1, 'now', 'now')");
        $start = RowCast::int($this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM media_title_events')[0]['id'] ?? null);
        $map = new EpisodeMapRepository($this->main, $this->logger, new SqliteRunnerFactory());
        $rows = $map->storedMatches(1);
        self::assertTrue($rows->isSuccess());

        self::assertTrue($map->carry([11, 12], [12 => $rows->getValue()[11] ?? []])->isSuccess());

        self::assertSame(['24:0', '24:0'], $this->column("SELECT action || ':' || actor FROM media_title_events WHERE id > $start ORDER BY id"));
    }

    /** A purge that removes an episode no file names any more takes its match with it, which no person did. */
    public function testAPurgedEpisodesMatchIsNotAPersonsChange(): void
    {
        $this->entries();
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES (11, 'themoviedb', 'person', '41', 1, 'now', 'now')");
        $start = RowCast::int($this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM media_title_events')[0]['id'] ?? null);
        $purge = new MediaIdentityPurgeRepository($this->main, $this->logger, new SqliteRunnerFactory());

        self::assertTrue($purge->deleteOrphanedMediaEntries([11])->isSuccess());

        self::assertSame(0, RowCast::int($this->rows('SELECT COUNT(*) AS n FROM media_entries WHERE id = 11')[0]['n'] ?? null));
        self::assertSame(['24:0'], $this->column("SELECT action || ':' || actor FROM media_title_events WHERE id > $start ORDER BY id"));
    }

    /**
     * A provider choice row that holds no choice, as hiding a title and showing it again leaves
     * one, is not a change of the title, so adding or deleting one writes nothing, while a row
     * with a choice still does.
     */
    public function testAProviderChoiceRowThatHoldsNoChoiceWritesNothing(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'series', 'now', 'now')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service) VALUES (1, 'themoviedb')");
        $this->exec("DELETE FROM metadataprovider_title_choices WHERE media_title_id = 1");
        self::assertSame([], $this->column('SELECT action FROM media_title_events'));

        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, hidden_at) VALUES (1, 'themoviedb', 'now')");
        $this->exec("DELETE FROM metadataprovider_title_choices WHERE media_title_id = 1");
        self::assertSame(['20', '20'], $this->column('SELECT action FROM media_title_events ORDER BY id'));
    }

    /** One series with two episodes and no items, so neither holds a file. */
    private function entries(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'series', 'now', 'now')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 'now', 'now')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, 1, 'now', 'now'), (12, 1, 1, 2, 'now', 'now')");
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => RowCast::string(array_values($row)[0] ?? null), $this->rows($sql));
    }
}
