<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Core\Models\ResultSubtype;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerTagRepositoryTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
    }

    /** Labels and collections land in their own tables, and a rename updates in place. */
    public function testLabelsAndCollectionsUpsertIntoTheirOwnTableByRemoteTagId(): void
    {
        $tags = $this->tags();
        self::assertTrue($tags->upsertLabels(1, MediaServerService::from('plex'), [7 => 'Favorite'])->isSuccess());
        self::assertTrue($tags->upsertCollections(1, MediaServerService::from('plex'), [8 => 'Trilogy'])->isSuccess());
        self::assertTrue($tags->upsertLabels(1, MediaServerService::from('plex'), [7 => 'Favorites'])->isSuccess());

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_labels'));
        self::assertSame('Favorites', $this->scalar("SELECT name FROM mediaserver_labels WHERE remote_tag_id = '7'"));
        self::assertSame('Trilogy', $this->scalar("SELECT name FROM mediaserver_collections WHERE remote_tag_id = '8'"));
        self::assertSame('plex', $this->scalar("SELECT service FROM mediaserver_collections WHERE remote_tag_id = '8'"));
    }

    /** A blank id or name is skipped. */
    public function testABlankIdOrNameIsSkipped(): void
    {
        self::assertTrue($this->tags()->upsertLabels(1, MediaServerService::from('plex'), ['26271' => '4K', ' ' => 'Blank key', '26272' => ' '])->isSuccess());

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_labels'));
        self::assertSame('4K', $this->scalar("SELECT name FROM mediaserver_labels WHERE remote_tag_id = '26271'"));
    }

    /** The write says how many rows it wrote, so a caller can tell a refresh that wrote nothing. */
    public function testAnUpsertCountsTheRowsItWrote(): void
    {
        $written = $this->tags()->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Kids', '8' => ' ', '9' => 'HBO']);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(2, $written->getValue());
    }

    /** A write that fails is a failure naming the row, which a refresh rolls its prune back on. */
    public function testAFailedWriteIsAFailureRatherThanALogLine(): void
    {
        $this->db()->exec("CREATE TRIGGER refuse_labels BEFORE INSERT ON mediaserver_labels BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $written = $this->tags()->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Kids']);

        self::assertTrue($written->isFailure());
        self::assertStringContainsString('Kids', $written->getMessage());
    }

    /** A prune keeps what the server still lists, and never touches another connection. */
    public function testAPruneDropsOnlyTheConnectionsUnlistedLabels(): void
    {
        $this->secondPlex();
        $tags = $this->tags();
        self::assertTrue($tags->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Kept', '8' => 'Gone'])->isSuccess());
        self::assertTrue($tags->upsertLabels(2, MediaServerService::from('plex'), ['8' => 'Other server'])->isSuccess());

        $pruned = $tags->pruneLabels(1, ['7']);

        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(1, $pruned->getValue());
        self::assertSame('1:7,2:8', $this->scalar("SELECT group_concat(connection_id || ':' || remote_tag_id, ',') FROM (SELECT * FROM mediaserver_labels ORDER BY connection_id, remote_tag_id)"));
    }

    /**
     * A label counts the distinct titles of its own connection carrying it, whatever the
     * case, and a recount that finds nothing new writes nothing.
     */
    public function testALabelCountsTheTitlesOfItsOwnConnectionIgnoringCase(): void
    {
        $this->secondPlex();
        $now = '2026-09-27 00:00:00';
        $this->seedTitleChain(20, '/m/a', '/m/a/a.mkv');
        $this->seedTitleChain(21, '/m/b', '/m/b/b.mkv');
        self::assertTrue($this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at) VALUES
                (20, 1, 'plex', 'rk-20', '[\"Netflix\",\"Kids\"]', '{$now}', '{$now}'),
                (21, 1, 'plex', 'rk-21', '[\"netflix\"]', '{$now}', '{$now}'),
                (21, 1, 'plex', 'rk-21b', '[\"Netflix\"]', '{$now}', '{$now}'),
                (20, 2, 'plex', 'rk-20', '[\"Netflix\"]', '{$now}', '{$now}')",
        ));
        $tags = $this->tags();
        self::assertTrue($tags->upsertLabels(1, MediaServerService::from('plex'), ['900' => 'Netflix', '901' => 'Kids', '902' => 'Empty'])->isSuccess());
        self::assertTrue($tags->upsertLabels(2, MediaServerService::from('plex'), ['900' => 'Netflix'])->isSuccess());

        $counted = $tags->refreshLabelTitleCounts(1);

        self::assertTrue($counted->isSuccess(), $counted->getMessage());
        self::assertSame(2, $counted->getValue());
        self::assertSame(
            '1:900=2,1:901=1,1:902=0,2:900=0',
            $this->scalar("SELECT group_concat(connection_id || ':' || remote_tag_id || '=' || title_count, ',') FROM (SELECT * FROM mediaserver_labels ORDER BY connection_id, remote_tag_id)"),
        );
        self::assertSame(0, $tags->refreshLabelTitleCounts(1)->getValue());
    }

    /** Unicode label spellings share distinct titles, including repeated items and names. */
    public function testUnicodeLabelSpellingsCountEachTitleOnce(): void
    {
        $this->secondPlex();
        $this->seedTitleChain(20, '/m/a', '/m/a/a.mkv');
        $this->seedTitleChain(21, '/m/b', '/m/b/b.mkv');
        self::assertTrue($this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at) VALUES
                (20, 1, 'plex', '20', '[\"Ärger\",\"ärger\",\"ÉTÉ\"]', '2026-10-10', '2026-10-10'),
                (20, 1, 'plex', '20b', '[\"ärger\"]', '2026-10-10', '2026-10-10'),
                (21, 1, 'plex', '21', '[\"ärger\",\"été\"]', '2026-10-10', '2026-10-10'),
                (21, 1, 'plex', '21b', 'invalid', '2026-10-10', '2026-10-10'),
                (21, 2, 'plex', '21', '[\"Ärger\"]', '2026-10-10', '2026-10-10')",
        ));
        $tags = $this->tags();
        self::assertSucceeded($tags->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Ärger', '8' => 'ÄRGER', '9' => 'Été', '10' => 'Gone']));
        self::assertSucceeded($tags->upsertLabels(2, MediaServerService::from('plex'), ['7' => 'Ärger']));
        self::assertTrue($this->db()->exec("UPDATE mediaserver_labels SET title_count = 5 WHERE remote_tag_id = '10'"));

        self::assertSame(4, self::assertSucceeded($tags->refreshLabelTitleCounts(1)));
        self::assertSame(
            '1:10=0,1:7=2,1:8=2,1:9=2,2:7=0',
            $this->scalar("SELECT group_concat(connection_id || ':' || remote_tag_id || '=' || title_count, ',') FROM (SELECT * FROM mediaserver_labels ORDER BY connection_id, remote_tag_id)"),
        );
        self::assertSame(0, self::assertSucceeded($tags->refreshLabelTitleCounts(1)));
    }

    private function secondPlex(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex Music', 'plex')");
    }

    /** An empty satellite clears stale counts and leaves other connections alone. */
    public function testAnEmptySatelliteResetsOnlyItsCatalog(): void
    {
        $this->secondPlex();
        $tags = $this->tags();
        self::assertSucceeded($tags->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Ärger']));
        self::assertSucceeded($tags->upsertLabels(2, MediaServerService::from('plex'), ['7' => 'Ärger']));
        self::assertTrue($this->db()->exec('UPDATE mediaserver_labels SET title_count = 5'));

        self::assertSame(1, self::assertSucceeded($tags->refreshLabelTitleCounts(1)));
        self::assertSame('0,5', $this->scalar('SELECT group_concat(title_count) FROM (SELECT title_count FROM mediaserver_labels ORDER BY connection_id)'));
        self::assertSame(0, self::assertSucceeded($tags->refreshLabelTitleCounts(3)));
    }

    /** A failed catalog update rolls back earlier count changes. */
    public function testAFailedRecountRollsBackEveryLabelCount(): void
    {
        $tags = $this->tags();
        self::assertSucceeded($tags->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'Ärger', '8' => 'Été']));
        self::assertTrue($this->db()->exec('UPDATE mediaserver_labels SET title_count = 5'));
        self::assertTrue($this->db()->exec("CREATE TRIGGER refuse_count BEFORE UPDATE ON mediaserver_labels
            WHEN NEW.remote_tag_id = '8' BEGIN SELECT RAISE(ABORT, 'refused'); END"));

        $result = $tags->refreshLabelTitleCounts(1);

        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::DatabaseFailure, $result->getSubtype());
        self::assertSame('5,5', $this->scalar('SELECT group_concat(title_count) FROM (SELECT title_count FROM mediaserver_labels ORDER BY remote_tag_id)'));
    }

    /** A keep list retains every named label during pruning. */
    public function testPruningKeepsEveryIdOfAMultipleIdKeepList(): void
    {
        $tags = $this->tags();
        self::assertTrue($tags->upsertLabels(1, MediaServerService::from('plex'), ['7' => 'First', '8' => 'Second', '9' => 'Gone'])->isSuccess());
        $pruned = $tags->pruneLabels(1, ['7', '8']);
        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(1, $pruned->getValue());
        self::assertSame('7,8', $this->scalar("SELECT group_concat(remote_tag_id, ',') FROM (SELECT remote_tag_id FROM mediaserver_labels ORDER BY remote_tag_id)"));
    }
}
