<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end execution proof for the music-metadata Phase H builders: the music-tag
 * and unified-people filters must generate SQL that actually EXECUTES against the real
 * relational schema (built from {@see CurrentSchema}, not hand-rolled DDL) and matches
 * the right rows. This is the reproducible analog of a live Media Table filter
 * probe. It needs no populated 3.4 GB database, just the real joins on a few rows.
 *
 * Fixture: one album title (id=100) with one file (id=1), tagged album "Shades of
 * Purple"; Alice credited as a title-level `performer`; Bob credited as a per-track
 * (entry-level) `composer`. That split is exactly what the unified People EXISTS
 * (media_title_people OR media_entry_people) must reconcile.
 */
final class MediaTableQueryBuilderMusicExecutionTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();

        $now = '2026-07-23 00:00:00';
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (100, 'Shades of Purple', '/Music/M2M/Shades', 'album', '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 100, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (50, 100, 1, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (20, 50, 100, 1, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (20, 10, 100, 1, '{$now}')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES (1, 10, '/Music/M2M/Shades/01 - Everything.flac', '01 - Everything.flac', 'flac', 1000, 1700000000, '{$now}', NULL)");
        $this->db->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, track_position, cover) VALUES (1, 'Shades of Purple', 1, 1)");

        $this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1000, 'Alice', '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (2000, 'Bob', '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (100, 1000, 'performer', 0, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (20, 2000, 'composer', 0, '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function makeState(array $filterRules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;
        return $state;
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function runCount(array $filterRules): int
    {
        $query = (new MediaTableQueryBuilder())->buildCountQuery($this->makeState($filterRules));
        $runner = new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class));
        $result = $runner->fetchScalarInt($query->sql, $query->bindings, 'music/people execution count', 'Test');

        self::assertTrue($result->isSuccess(), 'Filtered count query must execute: ' . $result->getMessage());
        return $result->getValue();
    }

    public function testMusicAlbumFilterExecutesAndMatches(): void
    {
        self::assertSame(1, $this->runCount([
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple']],
        ]));
        self::assertSame(0, $this->runCount([
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Not An Album']],
        ]));
    }

    public function testMusicCoverBooleanFilterExecutes(): void
    {
        self::assertSame(1, $this->runCount([
            ['source' => 'music', 'field' => 'cover', 'operator' => 'eq', 'values' => ['1']],
        ]));
    }

    public function testPeoplePerformerMatchesTitleLevelCreditOnly(): void
    {
        // Alice is a title-level performer to matches.
        self::assertSame(1, $this->runCount([
            ['source' => 'people', 'field' => 'performer', 'operator' => 'eq', 'values' => ['Alice']],
        ]));
        // Bob is an entry-level COMPOSER, not a performer to the role-scoped field excludes him.
        self::assertSame(0, $this->runCount([
            ['source' => 'people', 'field' => 'performer', 'operator' => 'eq', 'values' => ['Bob']],
        ]));
    }

    public function testPeopleComposerMatchesPerTrackCredit(): void
    {
        // Bob's credit lives only on media_entry_people. Proves the entry-grain EXISTS fires.
        self::assertSame(1, $this->runCount([
            ['source' => 'people', 'field' => 'composer', 'operator' => 'eq', 'values' => ['Bob']],
        ]));
    }

    public function testPeopleDisplayColumnsRenderUnionOfTitleAndEntryCredits(): void
    {
        // A second title-level composer proves ordering (title credits first) and that
        // the union dedupes by name (Bob also appears at the entry grain elsewhere? no.
        // Carol is title-level, Bob entry-level; both must surface in one cell).
        $now = '2026-07-23 00:00:00';
        $this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (3000, 'Carol', '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (100, 3000, 'composer', 0, '{$now}', '{$now}')");

        $query = (new MediaTableQueryBuilder())->buildDataQuery(
            $this->makeState([]),
            ['people.composer', 'people.performer', 'people.remixer'],
        );
        $runner = new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class));
        $result = $runner->fetchAll($query->sql, $query->bindings, 'people display columns', 'Test');
        self::assertTrue($result->isSuccess(), 'Data query must execute: ' . $result->getMessage());
        $rows = $result->getValue();
        self::assertCount(1, $rows);

        // Title-level Carol first, per-track Bob second; performer = Alice; remixer empty.
        self::assertSame('Carol | Bob', $rows[0]['col_people_composer']);
        self::assertSame('Alice', $rows[0]['col_people_performer']);
        self::assertNull($rows[0]['col_people_remixer']);
    }

    public function testPeopleMixerMatchesPerTrackCredit(): void
    {
        // `mixer` is written by the tag normalizer but was absent from the catalog, so
        // these credits compiled to nothing. Dave mixes the one track on this album.
        $now = '2026-07-23 00:00:00';
        $this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (4000, 'Dave', '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (20, 4000, 'mixer', 0, '{$now}', '{$now}')");

        self::assertSame(1, $this->runCount([
            ['source' => 'people', 'field' => 'mixer', 'operator' => 'eq', 'values' => ['Dave']],
        ]));
        // Alice is a performer, not a mixer.
        self::assertSame(0, $this->runCount([
            ['source' => 'people', 'field' => 'mixer', 'operator' => 'eq', 'values' => ['Alice']],
        ]));
    }

    public function testMusicMusicBrainzIdFiltersExecuteAgainstTheRawTagRow(): void
    {
        $this->db->exec("UPDATE mediainfo_music_tags SET musicbrainz_release_id = 'rel-guid', musicbrainz_disc_id = 'disc-guid' WHERE media_file_id = 1");

        self::assertSame(1, $this->runCount([
            ['source' => 'music', 'field' => 'musicbrainz_release_id', 'operator' => 'eq', 'values' => ['rel-guid']],
        ]));
        // The disc id has no canonical home. The raw group is the only place to ask for it.
        self::assertSame(1, $this->runCount([
            ['source' => 'music', 'field' => 'musicbrainz_disc_id', 'operator' => 'eq', 'values' => ['disc-guid']],
        ]));
        self::assertSame(0, $this->runCount([
            ['source' => 'music', 'field' => 'musicbrainz_release_id', 'operator' => 'eq', 'values' => ['other-guid']],
        ]));
    }

    public function testPeoplePersonMatchesEitherGrainUnscopedByRole(): void
    {
        // Any-role person matches the title-level performer …
        self::assertSame(1, $this->runCount([
            ['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Alice']],
        ]));
        // … and the per-track composer, through the same OR-ed EXISTS pair.
        self::assertSame(1, $this->runCount([
            ['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Bob']],
        ]));
    }
}
