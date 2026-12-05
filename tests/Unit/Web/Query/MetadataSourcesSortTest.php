<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableOrdering;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Metadata Sources column sorts by the name of the source that gave the most, which its cell
 * shows first, rather than by the stored JSON, and a title that stores none sorts after the rest.
 */
#[CoversClass(MediaTableOrdering::class)]
final class MetadataSourcesSortTest extends TestCase
{
    public function testTheColumnSortsByTheNameOfItsFirstSource(): void
    {
        $state = new MediaQueryState();
        $state->sort = 'title.metadata_sources';
        $expression = MediaTableOrdering::buildDynamicSortExpression($state);

        $db = new SqliteConnection(':memory:');
        try {
            $db->exec('CREATE TABLE r (id INTEGER, col_title_metadata_sources TEXT)');
            // As codes `jellyfin` sorts before `mediainfo` and `themoviedb` before `thetvdb`, and as names
            // File tags sorts before Jellyfin and TheTVDB before TMDB.
            $db->exec("INSERT INTO r VALUES (1, '{\"jellyfin\":3}'), (2, '{\"mediainfo\":2,\"jellyfin\":1}'), (3, NULL), (4, '{\"themoviedb\":9}'), (5, '{\"thetvdb\":1}')");
            $ids = [];
            $result = $db->query('SELECT id FROM r ORDER BY ' . $expression . ' IS NULL, ' . $expression);
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $ids[] = $row['id'];
            }

            self::assertSame([2, 1, 5, 4, 3], $ids, 'File tags, Jellyfin, TheTVDB, TMDB, then the title with none.');
        } finally {
            $db->close();
        }
    }
}
