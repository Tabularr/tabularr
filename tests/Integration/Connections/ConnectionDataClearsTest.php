<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\OwedWorkViews;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A clear deletes what only its connection supplied, in steps, and leaves what another source
 * supplied, what a person decided, and the identity rows.
 */
final class ConnectionDataClearsTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    private const string NOW = '2026-11-23 00:00:00';

    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        $this->runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $this->logger);
        $this->write("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES
            (1, 'plex_a', 'Plex A', 'plex', '{\"plex.machine_identifier\":\"a\",\"watches_folders\":\"no\"}'),
            (2, 'plex_b', 'Plex B', 'plex', '{}'), (3, 'sonarr', 'Sonarr', 'sonarr', '{}'), (4, 'tmdb', 'TMDB', 'themoviedb', '{\"change_feed_through\":\"x\",\"change_feed_asked\":{\"series\":{\"last_title\":5,\"through\":\"y\"}},\"recheck_stopped_after\":7,\"recheck_of_some_stopped_after\":7,\"get_latest_stopped_after\":7,\"get_latest_of_some_stopped_after\":7}')");
        foreach ([10, 11, 12] as $title) {
            $this->write("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/{$title}', 'series', :now, :now)");
        }
        // Plex A holds 10 and 11, Plex B holds 11, and no server holds 12.
        foreach ([[10, 1], [11, 1], [11, 2]] as [$title, $connection]) {
            $this->write("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$title}, {$connection}, 'plex', 'r{$title}', :now, :now)");
        }
        foreach (['Cast Only' => [10], 'Both' => [10, 11], 'Plex Elsewhere' => [11], 'Gone From Plex' => [12]] as $name => $titles) {
            $this->write('INSERT INTO people (name, mediaserver_person_key, created_at, updated_at) VALUES (:name, :name, :now, :now)', [':name' => [$name, SQLITE3_TEXT]]);
            foreach ($titles as $title) {
                $this->credit($title, $name, 'actor');
            }
        }
        // A TMDB credit and a file tag's performer of the title Plex A alone holds.
        foreach (['Tmdb Person', 'Tag Performer'] as $name) {
            $this->write('INSERT INTO people (name, created_at, updated_at) VALUES (:name, :now, :now)', [':name' => [$name, SQLITE3_TEXT]]);
        }
        $this->credit(10, 'Tmdb Person', 'actor', 4);
        $this->credit(10, 'Tag Performer', 'performer');
        OwedWorkViews::create($this->db);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testClearingPlexTakesItsCastAndNoCastAnotherSourceSupplied(): void
    {
        self::assertSame(2, $this->credits(1), 'The dialog counts the cast that goes.');
        $this->clear(1);

        self::assertSame([
            ['media_title_id' => 10, 'name' => 'Tag Performer'],
            ['media_title_id' => 10, 'name' => 'Tmdb Person'],
            ['media_title_id' => 11, 'name' => 'Both'],
            ['media_title_id' => 11, 'name' => 'Plex Elsewhere'],
            ['media_title_id' => 12, 'name' => 'Gone From Plex'],
        ], $this->rows('SELECT c.media_title_id, p.name FROM media_title_people c JOIN people p ON p.id = c.person_id ORDER BY c.media_title_id, p.name'));
        self::assertSame(['Both', 'Gone From Plex', 'Plex Elsewhere', 'Tag Performer', 'Tmdb Person'], $this->column('SELECT name FROM people ORDER BY name'));
        self::assertSame([10, 11], $this->column('SELECT media_title_id FROM owed_title_merges ORDER BY 1'), 'Each title that lost a source is owed a merge.');
        self::assertCount(3, $this->rows('SELECT id FROM media_titles'));
    }

    /**
     * Clearing the only Jellyfin takes the cast it wrote and leaves Plex's, both of the title they
     * share and of the titles Jellyfin never held, because each server's cast is its own.
     */
    public function testClearingJellyfinTakesItsCastAndLeavesTheCastPlexWrote(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES (5, 'jellyfin', 'Jellyfin', 'jellyfin', '{}')");
        $this->write("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (10, 5, 'jellyfin', 'j10', :now, :now)");
        $this->write("INSERT INTO people (name, created_at, updated_at) VALUES ('Jellyfin Person', :now, :now)");
        $this->credit(10, 'Jellyfin Person', 'actor');
        $this->write("UPDATE media_title_people SET server_connection_id = 5 WHERE person_id = (SELECT id FROM people WHERE name = 'Jellyfin Person')");
        $this->write("UPDATE media_title_people SET server_connection_id = 1 WHERE provider_connection_id IS NULL AND role_kind = 'actor' AND server_connection_id IS NULL AND media_title_id IN (10, 11)");
        $before = $this->rows("SELECT c.media_title_id, p.name FROM media_title_people c JOIN people p ON p.id = c.person_id WHERE p.name <> 'Jellyfin Person' ORDER BY c.media_title_id, p.name");

        self::assertSame(1, $this->credits(5), 'The dialog counts only the cast Jellyfin wrote.');
        $this->clear(5);

        self::assertSame($before, $this->rows('SELECT c.media_title_id, p.name FROM media_title_people c JOIN people p ON p.id = c.person_id ORDER BY c.media_title_id, p.name'));
        self::assertNotContains('Jellyfin Person', $this->column('SELECT name FROM people'));
    }

    public function testTheLastPlexTakesTheCastOfTitlesNoPlexHoldsAnyMore(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 2');
        $this->clear(1);

        self::assertSame(['Tag Performer', 'Tmdb Person'], $this->column('SELECT p.name FROM media_title_people c JOIN people p ON p.id = c.person_id ORDER BY 1'));
        self::assertSame(['Tag Performer', 'Tmdb Person'], $this->column('SELECT name FROM people ORDER BY name'));
    }

    public function testClearingAProviderTakesItsCreditsAndKeepsPlexCastAndConfirmedMatches(): void
    {
        $this->write("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (10, 4, 'themoviedb', '1', 'source_id', :now, :now, :now)");
        $this->write("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (10, 'themoviedb', '1', :now)");
        $this->write("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at) VALUES (10, 'themoviedb', 'es-MX', :now)");
        $this->write("INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq) VALUES ('provider-fetch', '4', 10, '', :now, 0), ('provider-fetch', '5', 10, '', :now, 0)");
        $this->clear(4);

        self::assertNotContains('Tmdb Person', $this->column('SELECT name FROM people'));
        self::assertContains('Cast Only', $this->column('SELECT name FROM people'));
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_titles'));
        self::assertCount(1, $this->rows('SELECT media_title_id FROM metadataprovider_title_choices'));
        self::assertSame(['themoviedb'], $this->column('SELECT first_source FROM media_title_metadata_choices'), 'A choice is the person\'s, and outlives the connection.');
        self::assertSame([5], $this->column("SELECT CAST(source AS INTEGER) FROM scan_owed_work_items WHERE reason = 'provider-fetch'"));
        self::assertSame(['{}'], $this->column('SELECT properties_json FROM connections WHERE id = 4'), 'The change feed is read from the start, and no refresh goes on with its asks.');
    }

    /**
     * Every table a metadata provider writes is filled with one row of the connection, found by
     * its columns rather than listed here, so a table added later is covered without a change to
     * this test.
     */
    public function testClearingAProviderLeavesNoRowOfItInAnyProviderTable(): void
    {
        $this->write("INSERT INTO metadataprovider_titles (id, media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (77, 10, 4, 'themoviedb', '1', 'source_id', :now, :now, :now)");
        // The rows are made up from each table's columns, so its references and checks are off while they are written.
        $this->write('PRAGMA foreign_keys = OFF');
        $this->write('PRAGMA ignore_check_constraints = ON');
        $filled = [];
        foreach (['main', 'runtime'] as $schema) {
            foreach ($this->column("SELECT name FROM {$schema}.sqlite_master WHERE type = 'table' AND substr(name, 1, 17) = 'metadataprovider_' ORDER BY name") as $name) {
                $table = Cast::toString($name);
                $columns = $this->rows("SELECT name, type, \"notnull\" AS required, dflt_value FROM {$schema}.pragma_table_info('{$table}')");
                $names = array_map(static fn(array $column): string => Cast::toString($column['name'] ?? null), $columns);
                $owner = array_values(array_intersect(['connection_id', 'provider_title_id'], $names))[0] ?? null;
                if ($owner === null || $table === 'metadataprovider_titles') {
                    continue;
                }
                $values = [];
                foreach ($columns as $column) {
                    $name = Cast::toString($column['name']);
                    $values[$name] = match (true) {
                        $name === 'connection_id'     => '4',
                        $name === 'provider_title_id' => '77',
                        $name === 'media_title_id'    => '10',
                        $name === 'id'                => 'NULL',
                        str_contains(strtoupper(Cast::toString($column['type'])), 'INT') => '1',
                        default                       => "'x'",
                    };
                }
                $this->write("INSERT INTO {$schema}.{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', $values) . ')');
                $filled[] = [$schema, $table, $owner];
            }
        }
        $this->write("INSERT INTO runtime.metadataprovider_tokens (service, key_hash, token, issued_at, expires_at) VALUES ('themoviedb', 'h', 't', :now, :now), ('thetvdb', 'h', 't', :now, :now)");
        $this->write("INSERT INTO runtime.metadataprovider_calibration_answers (provider, request_key, answer_json, fetched_at) VALUES ('themoviedb', 'k', '{}', :now), ('thetvdb', 'k', '{}', :now)");
        $this->write('PRAGMA foreign_keys = ON');
        $this->write('PRAGMA ignore_check_constraints = OFF');
        self::assertGreaterThan(15, count($filled), 'The provider tables were found.');

        $this->clear(4);

        $left = [];
        foreach ($filled as [$schema, $table, $owner]) {
            if ($this->rows("SELECT 1 FROM {$schema}.{$table} WHERE {$owner} = " . ($owner === 'connection_id' ? '4' : '77')) !== []) {
                $left[] = $table;
            }
        }
        self::assertSame([], $left, 'No table keeps a row of the cleared connection.');
        self::assertSame(['thetvdb'], $this->column('SELECT service FROM runtime.metadataprovider_tokens'), 'The login token of the provider that the cleared connection asked goes, and the token of another provider stays.');
        self::assertSame(['thetvdb'], $this->column('SELECT provider FROM runtime.metadataprovider_calibration_answers'), 'The calibration\'s record of the provider\'s answers goes too, and another provider\'s stays.');
    }

    public function testAClearedConnectionIsReadAgainFromTheStart(): void
    {
        $this->write('INSERT INTO runtime.mediaserver_library_fills (library_id, connection_id, filled_at) VALUES (1, 1, :now), (1, 2, :now)');
        $this->write('INSERT INTO runtime.mediamanager_library_fills (library_id, connection_id, filled_at) VALUES (1, 3, :now)');
        $this->write("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, state_json, read_at) VALUES ('plex_a', 1, '[]', '{}', :now), ('plex_b', 1, '[]', '{}', :now), ('sonarr', 1, '[]', '{}', :now)");
        $this->write("INSERT INTO runtime.mediamanager_root_reads (connection_config_key, connection_name, item_label, title_depth, root_folders_json, read_at) VALUES ('sonarr', 'S', 'series', 1, '[]', :now)");
        $this->write("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (12, :now)");
        $this->clear(1);
        $this->clear(3);

        self::assertSame([2], $this->column('SELECT connection_id FROM runtime.mediaserver_library_fills'));
        self::assertSame([], $this->column('SELECT connection_id FROM runtime.mediamanager_library_fills'));
        self::assertSame(['plex_b'], $this->column('SELECT connection_config_key FROM runtime.connection_change_cursors'));
        self::assertSame([], $this->column('SELECT connection_config_key FROM runtime.mediamanager_root_reads'));
        self::assertSame([], $this->column('SELECT media_title_id FROM mediamanager_title_absences'));
        $kept = json_decode(Cast::toString($this->column('SELECT properties_json FROM connections WHERE id = 1')[0] ?? ''), true);
        self::assertSame(['plex.machine_identifier' => 'a', 'watches_folders' => 'no'], $kept, 'A cleared connection keeps what it is.');
    }

    public function testAnotherManagerOfTheKindKeepsItsAnswersOutsideTheClearedPaths(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'sonarr_b', 'B', 'sonarr')");
        $this->write("INSERT INTO libraries (id, config_key, name, kind) VALUES (1, 'l', 'L', 'library')");
        $this->write("INSERT INTO library_paths (id, library_id, path, media_manager_connection_id) VALUES (1, 1, '/tv/11', 3)");
        $this->write("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (13, '/tv/11/Show', 'series', :now, :now)");
        $this->write('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (12, :now), (13, :now)');
        $this->clear(3);

        self::assertSame([12], $this->column('SELECT media_title_id FROM mediamanager_title_absences'));
    }

    public function testAStoppedClearKeepsWhatItDidAndTheNextRunFinishes(): void
    {
        $clear = $this->owe(1, ConnectionDataClearReason::Cleared);
        $stopped = $this->dataClears($this->library, $this->logger)->run($clear, static fn(): bool => false);
        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        $owed = $this->owedClears($this->library, $this->logger);
        self::assertCount(1, $owed);
        self::assertGreaterThan(0, $owed[0]->rowsDone);
        self::assertLessThan(100, $owed[0]->percent());

        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame([2], $this->column('SELECT DISTINCT connection_id FROM mediaserver_titles'));
    }

    public function testADeletionOwesAClearAndAddingItAgainKeepsItAsALiveOne(): void
    {
        self::assertTrue($this->repository()->syncFromConfig([$this->connection(2), $this->connection(3), $this->connection(4)], ['plex_a'])->isSuccess());
        $owed = $this->owedClears($this->library, $this->logger);
        self::assertSame([[1, ConnectionDataClearReason::Deleted, 'Plex A']], array_map(static fn(ConnectionDataClear $c): array => [$c->connectionId, $c->reason, $c->name], $owed));

        self::assertTrue($this->repository()->syncFromConfig([$this->connection(1), $this->connection(2), $this->connection(3), $this->connection(4)])->isSuccess());
        $owed = $this->owedClears($this->library, $this->logger);
        self::assertSame([[1, ConnectionDataClearReason::Cleared]], array_map(static fn(ConnectionDataClear $c): array => [$c->connectionId, $c->reason], $owed));
    }

    /** The cast goes by the service that wrote it, and the data of the new service is not owed a clear. */
    public function testAKeyAddedAgainAsAnotherServiceLosesTheOldServicesCastAlone(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 2');
        $this->write('DELETE FROM mediaserver_titles WHERE connection_id = 2');
        $others = [$this->connection(3), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig($others, ['plex_a'])->isSuccess());
        $again = new Connection('plex_a', 'Plex A', 'jellyfin', true, 'fixture.invalid', 1234, false, '', 'key', '');
        self::assertTrue($this->repository()->syncFromConfig([$again, ...$others])->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame(['Tag Performer', 'Tmdb Person'], $this->column('SELECT p.name FROM media_title_people c JOIN people p ON p.id = c.person_id ORDER BY 1'));

        self::assertTrue($this->repository()->syncFromConfig($others, ['plex_a'])->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertTrue($this->repository()->syncFromConfig([$this->connection(1), ...$others])->isSuccess());
        self::assertSame([], $this->owedClears($this->library, $this->logger), 'A finished deletion left nothing for the new service to lose.');
    }

    /** Its titles lose their source at once, so they are owed a merge, and the cast no other Plex holds goes too. */
    public function testATypeChangeOwesItsTitlesAMergeAndTakesTheCastNoOtherPlexHolds(): void
    {
        $this->write("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (13, '/tv/13', 'series', :now, :now)");
        $this->credit(13, 'Gone From Plex', 'actor');
        $this->write("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 12, 1, :now, :now)");
        $this->write("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 12, 1, :now, :now)");
        $this->write("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 'plex', 'e1', :now, :now)");
        $changed = new Connection('plex_a', 'Plex A', 'jellyfin', true, 'fixture.invalid', 1234, false, '', 'key', '');
        $others = [$this->connection(2), $this->connection(3), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig($others, ['plex_a'])->isSuccess());
        self::assertTrue($this->repository()->syncFromConfig([$changed, ...$others])->isSuccess());

        self::assertSame([10, 11, 12], $this->column('SELECT media_title_id FROM owed_title_merges ORDER BY 1'));
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([11, 11, 13], $this->column("SELECT media_title_id FROM media_title_people WHERE provider_connection_id IS NULL AND role_kind = 'actor' ORDER BY 1"), 'Plex B holds title 11, and the changed connection never held 13.');
    }

    /** A key added again as another manager asks again about the titles of the old one's kind alone. */
    public function testTheProbesGoByTheServiceThatStoredThem(): void
    {
        $this->write("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (13, '/movies/13', 'movie', :now, :now)");
        $this->write('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (12, :now), (13, :now)');
        $others = [$this->connection(1), $this->connection(2), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig($others, ['sonarr'])->isSuccess());
        self::assertTrue($this->repository()->syncFromConfig([...$others, new Connection('sonarr', 'S', 'radarr', true, 'fixture.invalid', 1234, false, '', 'key', '')])->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame([13], $this->column('SELECT media_title_id FROM mediamanager_title_absences'));
    }

    /** A clear withdrawn before its run starts deletes nothing. */
    public function testAWithdrawnClearDeletesNothing(): void
    {
        $clear = $this->owe(1, ConnectionDataClearReason::Deleted);
        self::assertTrue($this->clearRepository($this->library, $this->logger)->withdraw([1])->isSuccess());
        $run = $this->dataClears($this->library, $this->logger)->run($clear, static fn(): bool => true);

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame([0, false], [$run->getValue()->rows, $run->getValue()->finished]);
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
    }

    /** A clear someone asked for stays owed when a deletion after it is taken back. */
    public function testADeletionTakenBackLeavesTheClearSomeoneAskedFor(): void
    {
        $this->owe(1, ConnectionDataClearReason::Cleared);
        $all = [$this->connection(1), $this->connection(2), $this->connection(3), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig(array_slice($all, 1), ['plex_a'])->isSuccess());
        self::assertTrue($this->owedClears($this->library, $this->logger)[0]->deleted);
        self::assertTrue($this->repository()->syncFromConfig($all, undoesDeletion: true)->isSuccess());

        self::assertSame([1], array_column($this->owedClears($this->library, $this->logger), 'connectionId'));
    }

    /** A deletion whose clear began before the save was taken back is shown as clearing, not as deleted. */
    public function testADeletionTakenBackAfterItsClearBeganIsALiveClear(): void
    {
        $all = [$this->connection(1), $this->connection(2), $this->connection(3), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig(array_slice($all, 1), ['plex_a'])->isSuccess());
        $clear = $this->owedClears($this->library, $this->logger)[0];
        self::assertTrue($this->dataClears($this->library, $this->logger)->run($clear, static fn(): bool => false)->isSuccess());
        self::assertTrue($this->repository()->syncFromConfig($all, undoesDeletion: true)->isSuccess());

        self::assertSame([[1, ConnectionDataClearReason::Cleared]], array_map(static fn(ConnectionDataClear $c): array => [$c->connectionId, $c->reason], $this->owedClears($this->library, $this->logger)));
    }

    public function testADeletionThatDidNotHappenClearsNothing(): void
    {
        $all = [$this->connection(1), $this->connection(2), $this->connection(3), $this->connection(4)];
        self::assertTrue($this->repository()->syncFromConfig(array_slice($all, 1), ['plex_a'])->isSuccess());
        self::assertTrue($this->repository()->syncFromConfig($all, undoesDeletion: true)->isSuccess());

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
    }

    public function testADeletedConnectionsPropertiesGoWithItsData(): void
    {
        self::assertTrue($this->repository()->syncFromConfig([$this->connection(2), $this->connection(3), $this->connection(4)], ['plex_a'])->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame(['{}'], $this->column('SELECT properties_json FROM connections WHERE id = 1'));
    }

    /** A media server that moved keeps its id, so it is never offered a clear. */
    public function testOnlyAnotherServersIdMarksTheConnection(): void
    {
        $repository = $this->repository();
        $record = fn(string $id): bool => $repository->recordServerId(1, ConnectionProperty::PlexMachineIdentifier, $id)->isSuccess();

        self::assertTrue($record('a'));
        self::assertSame([], $repository->serverChangedKeys()->getValue());
        self::assertTrue($record('b'));
        self::assertSame(['plex_a'], $repository->serverChangedKeys()->getValue());
        self::assertTrue($record('c'), 'A third server keeps the first as the one the data came from.');
        self::assertTrue($record('a'));
        self::assertSame([], $repository->serverChangedKeys()->getValue(), 'The first server answers again.');

        self::assertTrue($record('b'));
        $this->clear(1);
        self::assertSame([], $repository->serverChangedKeys()->getValue());
        self::assertTrue($record('b'));
        self::assertSame([], $repository->serverChangedKeys()->getValue(), 'The data now belongs to the new server.');
    }

    /** A connection whose server changed before it held anything never offers to clear the new server's data. */
    public function testAServerChangedBeforeAnyDataIsNotMarkedOnceDataArrives(): void
    {
        $repository = $this->repository();
        $this->write("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES (7, 'plex_c', 'Plex C', 'plex', '{\"plex.machine_identifier\":\"a\"}')");
        self::assertTrue($repository->recordServerId(7, ConnectionProperty::PlexMachineIdentifier, 'b')->isSuccess());
        $this->write("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (12, 7, 'plex', 'r12', :now, :now)");

        self::assertSame([], $repository->serverChangedKeys()->getValue());
        self::assertTrue($repository->recordServerId(7, ConnectionProperty::PlexMachineIdentifier, 'c')->isSuccess());
        self::assertSame(['plex_c'], $repository->serverChangedKeys()->getValue());
    }

    private function owe(int $connectionId, ConnectionDataClearReason $reason): ConnectionDataClear
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe($connectionId, $reason)->isSuccess());
        foreach ($this->owedClears($this->library, $this->logger) as $clear) {
            if ($clear->connectionId === $connectionId) {
                return $clear;
            }
        }
        self::fail('The clear is not owed.');
    }

    private function clear(int $connectionId): void
    {
        $cleared = $this->dataClears($this->library, $this->logger)->run($this->owe($connectionId, ConnectionDataClearReason::Cleared), static fn(): bool => true);
        self::assertTrue($cleared->isSuccess(), $cleared->getMessage());
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    private function credits(int $connectionId): int
    {
        $counts = $this->dataClears($this->library, $this->logger)->countData($connectionId);
        self::assertTrue($counts->isSuccess(), $counts->getMessage());

        return array_sum(array_map(static fn(ConnectionDataCount $count): int => $count->kind === ConnectionDataKind::Credits ? $count->count : 0, $counts->getValue()));
    }

    private function repository(): ConnectionRepository
    {
        $container = $this->clearContainer($this->library, $this->logger);
        $schedules = self::createStub(TagSyncScheduleStore::class);
        $schedules->method('remove')->willReturn(Result::success());
        $container->set(TagSyncScheduleStore::class, $schedules);
        $repository = $container->get(ConnectionRepository::class);
        self::assertInstanceOf(ConnectionRepository::class, $repository);

        return $repository;
    }

    private function connection(int $id): Connection
    {
        [$key, $type] = [1 => ['plex_a', 'plex'], 2 => ['plex_b', 'plex'], 3 => ['sonarr', 'sonarr'], 4 => ['tmdb', 'themoviedb']][$id] ?? ['', ''];

        return new Connection($key, $key === 'plex_a' ? 'Plex A' : $key, $type, true, 'fixture.invalid', 1234, false, '', 'key', '');
    }

    private function credit(int $titleId, string $person, string $role, ?int $providerConnection = null): void
    {
        $this->write(
            'INSERT INTO media_title_people (media_title_id, person_id, role_kind, provider_connection_id, created_at, updated_at)
             SELECT ' . $titleId . ', id, :role, :provider, :now, :now FROM people WHERE name = :name',
            [
                ':role' => [$role, SQLITE3_TEXT],
                ':name' => [$person, SQLITE3_TEXT],
                ':provider' => $providerConnection === null ? [null, SQLITE3_NULL] : [$providerConnection, SQLITE3_INTEGER],
            ],
        );
    }

    /** @param array<string, array{mixed, int}> $bindings */
    private function write(string $sql, array $bindings = []): void
    {
        if (str_contains($sql, ':now')) {
            $bindings[':now'] = [self::NOW, SQLITE3_TEXT];
        }
        $result = $this->runner->execute($sql, $bindings, 'fixture write');
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->runner->fetchAll($sql, [], 'fixture read');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => array_values($row)[0], $this->rows($sql));
    }
}
