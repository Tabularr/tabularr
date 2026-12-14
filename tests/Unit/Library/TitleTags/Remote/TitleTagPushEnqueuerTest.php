<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use Tests\Support\TitleTagStorageTest;

/** Pins enqueue counts, tag selection and write refusals. */
final class TitleTagPushEnqueuerTest extends TitleTagStorageTest
{
    private TitleTagPushEnqueuer $enqueuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enqueuer = new TitleTagPushEnqueuer($this->main, $this->logger, $this->factory, $this->owedPushes);
    }

    /** Selection counts include every title chunk and every selected tag. */
    public function testCountsIncludeEveryTitleChunkAndSelectedTag(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 600)
            INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            SELECT id, 'Title ' || id, 'title ' || id, '/title/' || id, 'series', '2026-01-01', '2026-01-01' FROM ids");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            SELECT id, 1, 'sonarr', id, '[1,2]', '2026-01-01', '2026-01-01' FROM media_titles WHERE id >= 100");

        self::assertSame(1002, self::assertSucceeded($this->enqueuer->enqueueForTitles([...range(100, 600), 100, 0, -1], [2, 1, 2, 0, -1])));
        self::assertSame([
            ['mapping_id' => 1, 'queued' => 501, 'operation' => 'remove'],
            ['mapping_id' => 2, 'queued' => 501, 'operation' => 'remove'],
        ], $this->rows('SELECT mapping_id, COUNT(*) AS queued, MIN(operation) AS operation FROM tag_owed_pushes GROUP BY mapping_id'));
    }

    /** A removal is queued only where the app holds the tag, and an add only where it lacks it. */
    public function testOnlyPairsTheAppDisagreesWithAreQueued(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[1,2]' WHERE media_title_id = 11");
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 12");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (11, 2, 'manual', 'manual', '2026-01-01', '2026-01-01'),
                   (12, 2, 'manual', 'manual', '2026-01-01', '2026-01-01')");

        self::assertSame(2, self::assertSucceeded($this->enqueuer->enqueueForTitles([11, 12])));
        self::assertSame([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => 'remove'],
            ['mapping_id' => 2, 'media_title_id' => 12, 'operation' => 'add'],
        ], $this->rows('SELECT mapping_id, media_title_id, operation FROM tag_owed_pushes ORDER BY mapping_id, media_title_id'));
    }

    /** A Plex link reaches a series row and a music album, and never a row of no known kind. */
    public function testAPlexLinkReachesAnAlbumAndNoUnknownKind(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES (3, 'bidirectional', 2, 'Tag 2', 'Tag 2', 2, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
            VALUES (11, 2, 'plex', 'rk-11', '1', 'series', '[]', '2026-01-01', '2026-01-01'),
                   (12, 2, 'plex', 'rk-12', '2', 'album', '[]', '2026-01-01', '2026-01-01'),
                   (10, 2, 'plex', 'rk-10', '2', 'artist', '[]', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (11, 2, 'manual', 'manual', '2026-01-01', '2026-01-01'),
                   (12, 2, 'manual', 'manual', '2026-01-01', '2026-01-01'),
                   (10, 2, 'manual', 'manual', '2026-01-01', '2026-01-01')");

        self::assertSucceeded($this->enqueuer->enqueueForTitles([10, 11, 12], [2]));
        self::assertSame(
            [['media_title_id' => 11, 'operation' => 'add'], ['media_title_id' => 12, 'operation' => 'add']],
            $this->rows('SELECT media_title_id, operation FROM tag_owed_pushes WHERE mapping_id = 3 ORDER BY media_title_id'),
        );
    }

    /**
     * An Auto Tagging rule's tag is not sent to an app whose own auto tagging rule adds it, and
     * a tag given by hand still is. Once the app's rules are read without that rule, the
     * rule's tag is sent.
     */
    public function testARuleTagIsNotSentWhileTheAppsOwnRuleAddsIt(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (11, 2, 'rule', '1', '2026-01-01', '2026-01-01'),
                   (12, 2, 'manual', 'manual', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 4, 'Anime by Genre', 1, '[9, 2]')");

        self::assertSame(1, self::assertSucceeded($this->enqueuer->enqueueForTitles([11, 12], [2])));
        self::assertSame(
            [['media_title_id' => 12, 'operation' => 'add']],
            $this->rows('SELECT media_title_id, operation FROM tag_owed_pushes WHERE mapping_id = 2 ORDER BY media_title_id'),
        );

        $this->exec('DELETE FROM mediamanager_auto_tag_rules');
        self::assertSucceeded($this->enqueuer->enqueueForTitles([11, 12], [2]));
        self::assertSame(
            [['media_title_id' => 11, 'operation' => 'add'], ['media_title_id' => 12, 'operation' => 'add']],
            $this->rows('SELECT media_title_id, operation FROM tag_owed_pushes WHERE mapping_id = 2 ORDER BY media_title_id'),
        );
    }

    /** A rule's own tag that the app's rule adds is no reason to remove it from the app either. */
    public function testABlockedRuleTagOwesNoRemoval(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[2]' WHERE media_title_id = 11");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (11, 2, 'rule', '1', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 4, 'Anime by Genre', 0, '[2]')");

        self::assertSame(0, self::assertSucceeded($this->enqueuer->enqueueForTitles([11], [2])));
    }

    /** A failed owed push write returns its database failure. */
    public function testARefusedOutboxWriteReturnsADatabaseFailure(): void
    {
        $this->refuseWrite('tag_owed_pushes', 'INSERT');
        $result = $this->enqueuer->enqueueForTitles([11], [1]);
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }
}
