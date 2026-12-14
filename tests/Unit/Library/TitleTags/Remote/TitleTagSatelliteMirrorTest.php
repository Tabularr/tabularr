<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use Tests\Support\TitleTagStorageTest;

/** Pins mirror counts, input filtering and complete column writes. */
final class TitleTagSatelliteMirrorTest extends TitleTagStorageTest
{
    private TitleTagSatelliteMirror $mirror;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mirror = new TitleTagSatelliteMirror($this->main, $this->logger, $this->factory);
    }

    /** Two instances keep separate tag targets for the same canonical title. */
    public function testItemsKeepTwoInstancesSeparate(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'other-sonarr', 'Other Sonarr', 'sonarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES (10, 2, 'sonarr', '111', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $first = self::assertSucceeded($this->mirror->itemsFor(1, true, [10]));
        $second = self::assertSucceeded($this->mirror->itemsFor(2, true, [10]));
        self::assertSame('10', $first[0]->remoteId);
        self::assertSame('111', $second[0]->remoteId);
    }

    public function testEmptyAnswersAndBlankLabelsWriteNothing(): void
    {
        self::assertSame([], self::assertSucceeded($this->mirror->writeReportedMediaManagerTags(1, [])));
        self::assertSame(0, self::assertSucceeded($this->mirror->writeReadBackLabel(1, '   ', ['10' => true])));
        self::assertSame(0, self::assertSucceeded($this->mirror->writeReadBackLabel(1, 'Keep', [])));
        self::assertSame(0, self::assertSucceeded($this->mirror->writeMediaManagerTags(1, [])));
        self::assertSame([['tags_json' => '[1]']], $this->rows('SELECT tags_json FROM mediamanager_titles WHERE media_title_id = 10'));
    }

    /** An answer for many items writes each item's row and names each title, across the chunks of a large answer. */
    public function testAnAnswerForManyItemsNamesEveryTitle(): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 600)
            INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            SELECT id, 'Title ' || id, 'title ' || id, '/title/' || id, 'series', '2026-01-01', '2026-01-01' FROM ids");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            SELECT id, 1, 'sonarr', id, '[1]', '2026-01-01', '2026-01-01' FROM media_titles WHERE id >= 100");
        $answer = array_map(static fn(int $id): RemoteTagItemState => new RemoteTagItemState($id, (string) $id, ['1', '2']), range(100, 600));

        $titles = self::assertSucceeded($this->mirror->writeReportedMediaManagerTags(1, $answer));

        self::assertCount(501, $titles);
        self::assertSame([['changed' => 501]], $this->rows("SELECT COUNT(*) AS changed FROM mediamanager_titles WHERE tags_json = '[1,2]'"));
    }

    /** Remote id one is readable and stored tags compare in numeric order. */
    public function testReadsIncludeRemoteIdOneAndSortTags(): void
    {
        $this->exec("UPDATE mediamanager_titles SET remote_id = 1, tags_json = '[9,2,1]' WHERE media_title_id = 10");
        self::assertSame([1 => [1, 2, 9], 11 => [1], 12 => [1]], self::assertSucceeded($this->mirror->mediaManagerTagsByRemoteId(1)));
    }

    /** Complete writes replace the named remote column and preserve other titles. */
    public function testCompleteWritesReplaceTheNamedColumn(): void
    {
        self::assertSame(1, self::assertSucceeded($this->mirror->writeMediaManagerTags(1, [10 => [8, 2]])));
        self::assertSame([
            ['media_title_id' => 10, 'tags_json' => '[8,2]'],
            ['media_title_id' => 11, 'tags_json' => '[1]'],
            ['media_title_id' => 12, 'tags_json' => '[1]'],
        ], $this->rows('SELECT media_title_id, tags_json FROM mediamanager_titles ORDER BY media_title_id'));
    }

    /**
     * An app's answer writes the tags it reported for each item and leaves an item it did not
     * report as it is, because only an answer or a read says what an item holds.
     */
    public function testAnAnswerWritesOnlyWhatItReported(): void
    {
        $titles = self::assertSucceeded($this->mirror->writeReportedMediaManagerTags(1, [new RemoteTagItemState(10, '10', ['8', '1'])]));

        self::assertSame([10], $titles);
        self::assertSame([
            ['media_title_id' => 10, 'tags_json' => '[8,1]'],
            ['media_title_id' => 11, 'tags_json' => '[1]'],
            ['media_title_id' => 12, 'tags_json' => '[1]'],
        ], $this->rows('SELECT media_title_id, tags_json FROM mediamanager_titles ORDER BY media_title_id'));
    }

    /** A Jellyfin or Emby answer writes the labels the item holds after the write. */
    public function testAMediaServerAnswerWritesTheLabelsItReported(): void
    {
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at)
            VALUES (10, 1, 'plex', '10', '[\"Other\"]', '2026-01-01', '2026-01-01')");

        $titles = self::assertSucceeded($this->mirror->writeReportedLabels(1, [new RemoteTagItemState(10, '10', ['Other', 'Keep'])]));

        self::assertSame([10], $titles);
        self::assertSame([['labels_json' => '["Other","Keep"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
    }

    /** A Plex read-back matches the label without case: a held spelling stays, and a gone label takes every spelling off. */
    public function testPlexLabelsMatchWithoutCase(): void
    {
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at)
            VALUES (10, 1, 'plex', '10', '[\"keep\",\"Other\",\"KEEP\"]', '2026-01-01', '2026-01-01')");
        self::assertSame(0, self::assertSucceeded($this->mirror->writeReadBackLabel(1, 'Keep', ['10' => true])));
        self::assertSame([['labels_json' => '["keep","Other","KEEP"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
        self::assertSame(1, self::assertSucceeded($this->mirror->writeReadBackLabel(1, 'kEeP', ['10' => false])));
        self::assertSame([['labels_json' => '["Other"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
        self::assertSame(1, self::assertSucceeded($this->mirror->writeReadBackLabel(1, 'Keep', ['10' => true])));
        self::assertSame([['labels_json' => '["Other","Keep"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
    }

    /** Items come from the connection's own satellite rows, one per Plex section, and skip a missing remote id and a row of no known kind. */
    public function testItemsReadTheConnectionsSatelliteRows(): void
    {
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 1, 'plex', 'rk-a', '1', 'series', '[]', '2026-01-01', '2026-01-01'),
                   (10, 1, 'plex', 'rk-b', '2', 'series', '[]', '2026-01-01', '2026-01-01'),
                   (11, 1, 'plex', 'rk-c', '3', 'artist', '[]', '2026-01-01', '2026-01-01'),
                   (12, 1, 'plex', 'rk-d', '3', 'album', '[]', '2026-01-01', '2026-01-01')");
        $this->exec('UPDATE mediamanager_titles SET remote_id = NULL WHERE media_title_id = 12');

        self::assertEquals(
            [new RemoteTagItem(10, '10', titlePath: '/media/10'), new RemoteTagItem(11, '11', titlePath: '/media/11')],
            self::assertSucceeded($this->mirror->itemsFor(1, true, [10, 11, 12])),
        );
        self::assertEquals(
            [new RemoteTagItem(10, 'rk-a', '1', 'series'), new RemoteTagItem(10, 'rk-b', '2', 'series'), new RemoteTagItem(12, 'rk-d', '3', 'album')],
            self::assertSucceeded($this->mirror->itemsFor(1, false, [10, 11, 12])),
        );
        self::assertSame([], self::assertSucceeded($this->mirror->itemsFor(2, true, [10])));
        self::assertSame([], self::assertSucceeded($this->mirror->itemsFor(1, true, [])));
    }

    /** A Lidarr item is the row's artist, shared by its titles, and a row with no artist has none. */
    public function testLidarrItemsAreArtistsNotAlbums(): void
    {
        $this->insertLidarrRows();

        self::assertEquals(
            [new RemoteTagItem(10, '7', titlePath: '/media/10'), new RemoteTagItem(11, '7', titlePath: '/media/11')],
            self::assertSucceeded($this->mirror->itemsFor(2, true, [10, 11, 12])),
        );
    }

    /**
     * A Sonarr id another title on the same connection keeps is marked, as the live copies in a
     * second root folder are. The same id on another connection is another item.
     */
    public function testAnItemIdAnotherTitleKeepsIsMarkedShared(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'other-sonarr', 'Other Sonarr', 'sonarr')");
        $this->exec("UPDATE mediamanager_titles SET remote_id = '10' WHERE media_title_id = 11");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES (10, 2, 'sonarr', '12', '2026-01-01', '2026-01-01')");

        self::assertEquals([
            new RemoteTagItem(10, '10', titlePath: '/media/10', sharesRemoteItem: true),
            new RemoteTagItem(11, '10', titlePath: '/media/11', sharesRemoteItem: true),
            new RemoteTagItem(12, '12', titlePath: '/media/12'),
        ], self::assertSucceeded($this->mirror->itemsFor(1, true, [10, 11, 12])));
    }

    /** Lidarr reads and writes go by artist, and rows of one artist that disagree are rewritten. */
    public function testLidarrTagsAreReadAndWrittenByArtist(): void
    {
        $this->insertLidarrRows();
        self::assertSame([7 => [3]], self::assertSucceeded($this->mirror->mediaManagerTagsByRemoteId(2)));

        $this->exec("UPDATE mediamanager_titles SET tags_json = '[4]' WHERE connection_id = 2 AND media_title_id = 11");
        self::assertSame([7 => [0]], self::assertSucceeded($this->mirror->mediaManagerTagsByRemoteId(2)));

        self::assertSame(2, self::assertSucceeded($this->mirror->writeMediaManagerTags(2, [7 => [5]])));
        self::assertSame(0, self::assertSucceeded($this->mirror->writeMediaManagerTags(2, [501 => [5]])));
        self::assertSame([
            ['media_title_id' => 10, 'tags_json' => '[5]'],
            ['media_title_id' => 11, 'tags_json' => '[5]'],
            ['media_title_id' => 12, 'tags_json' => '[3]'],
        ], $this->rows('SELECT media_title_id, tags_json FROM mediamanager_titles WHERE connection_id = 2 ORDER BY media_title_id'));
    }

    /**
     * An item carries the provider id its app knows the title by, so the gateway can tell whether
     * the stored id still names it: TheTVDB for Sonarr, TMDB for Radarr, and the artist's
     * MusicBrainz id for Lidarr. A blank id and a zero are no id.
     */
    public function testItemsCarryTheProviderIdOfTheirApp(): void
    {
        $this->exec("UPDATE mediamanager_titles SET tvdb_id = '7010', tmdb_id = '99' WHERE media_title_id = 10");
        $this->exec("UPDATE mediamanager_titles SET tvdb_id = '0' WHERE media_title_id = 11");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'radarr', 'Radarr', 'radarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tvdb_id, tmdb_id, created_at, updated_at)
            VALUES (12, 3, 'radarr', '40', '5', '9012', '2026-01-01', '2026-01-01')");
        $this->insertLidarrRows();
        $this->exec("UPDATE mediamanager_titles SET musicbrainz_artist_id = 'artist-mbid', musicbrainz_release_group_id = 'album-mbid' WHERE connection_id = 2 AND media_title_id = 10");

        self::assertEquals(
            [new RemoteTagItem(10, '10', titlePath: '/media/10', externalId: '7010'), new RemoteTagItem(11, '11', titlePath: '/media/11')],
            self::assertSucceeded($this->mirror->itemsFor(1, true, [10, 11])),
        );
        self::assertEquals(
            [new RemoteTagItem(12, '40', titlePath: '/media/12', externalId: '9012')],
            self::assertSucceeded($this->mirror->itemsFor(3, true, [12])),
        );
        self::assertEquals(
            [new RemoteTagItem(10, '7', titlePath: '/media/10', externalId: 'artist-mbid'), new RemoteTagItem(11, '7', titlePath: '/media/11')],
            self::assertSucceeded($this->mirror->itemsFor(2, true, [10, 11])),
        );
    }

    /** Three album rows of Lidarr connection 2: two of artist 7, and one whose artist is unknown. */
    private function insertLidarrRows(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'lidarr', 'Lidarr', 'lidarr')");
        $this->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, artist_remote_id, tags_json, created_at, updated_at)
            VALUES (10, 2, 'lidarr', '501', '7', '[3]', '2026-01-01', '2026-01-01'),
                   (11, 2, 'lidarr', '502', '7', '[3]', '2026-01-01', '2026-01-01'),
                   (12, 2, 'lidarr', '503', NULL, '[3]', '2026-01-01', '2026-01-01')");
    }
}
