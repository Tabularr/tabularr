<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\State\TitleTagSends;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The comparison of a Lidarr link finds the other albums of one artist through
 * `idx_mediamanager_titles_artist` on the statistics of a large library, whose
 * `mediamanager_titles` holds tens of thousands of rows for each connection, so removing the index fails
 * here, see {@see EveryIndexIsNamedByAPlanTestTest}. The test plans the question the comparison
 * asks for one album with EXPLAIN QUERY PLAN, over one Lidarr link and one Plex link to the same
 * tag.
 */
final class LidarrArtistIndexPlanTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('lidarr-artist-index-plan');
        LiveLibraryStatistics::installOn($this->appDb());
        $db = $this->appDb();
        foreach ([
            "INSERT INTO connections (id, config_key, name, type) VALUES (61, 'lidarr-plan', 'Lidarr', 'lidarr'), (62, 'plex-plan', 'Plex', 'plex')",
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (61, 'road-trip', 'Road Trip', 'road trip', '2026-12-14', '2026-12-14')",
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
                VALUES (61, 'bidirectional', 61, '7', 'road-trip', 61, '2026-12-14', '2026-12-14'),
                       (62, 'bidirectional', 62, 'Road Trip', 'Road Trip', 61, '2026-12-14', '2026-12-14')",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /**
     * The comparison's question for one album, whether any album of its artist has the tag on, as
     * the comparison of every Lidarr link asks it.
     */
    public function testTheComparisonFindsTheOtherAlbumsOfTheArtistThroughTheIndex(): void
    {
        $sql = 'SELECT i.media_title_id FROM tag_mappings m CROSS JOIN (SELECT 9 AS media_title_id) i
                 WHERE m.id = 61 AND ' . TitleTagSends::ARTIST_ALBUM_ON;

        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX idx_mediamanager_titles_artist\b/', $this->explain($this->appDb(), $sql));
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
