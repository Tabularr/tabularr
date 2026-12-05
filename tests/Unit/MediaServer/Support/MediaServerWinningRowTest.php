<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\Model\MediaKind;
use App\Core\Database\SqliteConnection;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * Covers {@see MediaServerWinningRow}. The static ORDER BY / correlated-subquery fragments
 * that pick the single deterministic "winning" mediaserver_titles row when a file lives in
 * several libraries.
 *
 * Rather than assert the raw SQL text, the fragments are EXECUTED against an in-memory SQLite
 * schema so the actual tiebreak order is proven: connection_id → kind match → library_id → id.
 * The kindMatchCase 0/1 mapping is likewise proven by running it as a SELECT.
 *
 * `library_id` is deliberately declared TEXT here, matching the real schema: a bare text
 * sort would order '10' before '9' and silently change which Plex row wins, which is what
 * {@see testLibraryIdTiebreakIsNumericNotLexicographic} pins down.
 */
final class MediaServerWinningRowTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT NOT NULL)');
        $this->db->exec(
            'CREATE TABLE mediaserver_titles ('
            . 'id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, '
            . 'connection_id INTEGER NOT NULL, service TEXT NOT NULL, '
            . 'library_type TEXT NOT NULL, remote_library_id TEXT NOT NULL, remote_id TEXT, '
            . 'matched_another_work INTEGER NOT NULL DEFAULT 0)',
        );
        // The winning row is the row of a connection in use, so every connection a row names is on.
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function insertTitle(int $id, string $kind): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_titles (id, kind) VALUES (:id, :kind)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->execute();
    }

    private function insertSatellite(
        int $id,
        int $titleId,
        int $connId,
        string $libraryType,
        string $libraryId,
        string $service = 'plex',
        ?string $remoteId = '1',
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, library_type, remote_library_id, remote_id) '
            . 'VALUES (:id, :tid, :conn, :svc, :lt, :lib, :rid)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':tid', $titleId, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connId, SQLITE3_INTEGER);
        $stmt->bindValue(':svc', $service, SQLITE3_TEXT);
        $stmt->bindValue(':lt', $libraryType, SQLITE3_TEXT);
        $stmt->bindValue(':lib', $libraryId, SQLITE3_TEXT);
        $stmt->bindValue(':rid', $remoteId, $remoteId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->execute();
        $this->db->exec('INSERT OR IGNORE INTO connections (id) VALUES (' . $connId . ')');
    }

    /** Run the winning-id subquery for media_title 1 and return the chosen row id. */
    private function winningId(?MediaServerService $service = null): ?int
    {
        $service ??= MediaServerService::from('plex');
        $sql = 'SELECT ' . MediaServerWinningRow::titleWinningIdSubquery('1', $service) . ' AS winner';

        $result = $this->db->querySingle($sql);
        self::assertTrue($result === null || is_int($result));

        return $result;
    }

    public function testLowestConnectionIdWinsFirst(): void
    {
        $this->insertTitle(1, 'movie');
        // Row 20 has the lower connection_id despite a higher id and a non-matching library.
        $this->insertSatellite(10, 1, 5, 'movie', '1');
        $this->insertSatellite(20, 1, 2, 'series', '9');

        self::assertSame(20, $this->winningId());
    }

    public function testAnItemThatMatchedAnotherWorkNeverWins(): void
    {
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 2, 'movie', '1');
        $this->insertSatellite(20, 1, 5, 'movie', '1');
        $this->db->exec('UPDATE mediaserver_titles SET matched_another_work = 1 WHERE id = 10');

        self::assertSame(20, $this->winningId());

        $this->db->exec('UPDATE mediaserver_titles SET matched_another_work = 1');
        self::assertNull($this->winningId());
    }

    public function testKindMatchBreaksTiesWithinAConnection(): void
    {
        // Same connection_id → the library_type matching the canonical kind (movie↔movie) wins,
        // even though the non-matching row has the lower id and library_id.
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 3, 'series', '1');
        $this->insertSatellite(20, 1, 3, 'movie', '9');

        self::assertSame(20, $this->winningId());
    }

    public function testSeriesMatchesSeries(): void
    {
        // series↔series is a match, so the 'series' row wins over a 'movie' row at equal connection.
        $this->insertTitle(1, 'series');
        $this->insertSatellite(10, 1, 3, 'movie', '1');
        $this->insertSatellite(20, 1, 3, 'series', '9');

        self::assertSame(20, $this->winningId());
    }

    public function testLibraryIdBreaksTiesAfterKind(): void
    {
        // Same connection, both non-matching (kind=album vs library movie/series) → lowest library_id.
        $this->insertTitle(1, 'album');
        $this->insertSatellite(10, 1, 3, 'movie', '7');
        $this->insertSatellite(20, 1, 3, 'series', '4');

        self::assertSame(20, $this->winningId());
    }

    /**
     * The regression the integer cast prevents: with library_id stored as TEXT, a lexicographic
     * sort puts '10' before '9' and hands the win to the wrong row. Row 20 (library '9')
     * must still lose to row 10 (library '10'), exactly as it did when the column was an
     * INTEGER.
     */
    public function testLibraryIdTiebreakIsNumericNotLexicographic(): void
    {
        $this->insertTitle(1, 'album');
        $this->insertSatellite(10, 1, 3, 'movie', '10');
        $this->insertSatellite(20, 1, 3, 'series', '9');

        self::assertSame(20, $this->winningId());
    }

    public function testIdBreaksTiesLast(): void
    {
        // Every earlier key equal → lowest id wins.
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(30, 1, 3, 'movie', '5');
        $this->insertSatellite(15, 1, 3, 'movie', '5');

        self::assertSame(15, $this->winningId());
    }

    /**
     * Winner determinism is per service: a Jellyfin row never wins a Plex-scoped
     * lookup, however low its connection_id.
     */
    public function testServicePredicateExcludesOtherServices(): void
    {
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 1, 'movie', '1', 'jellyfin');
        $this->insertSatellite(20, 1, 9, 'movie', '1', 'plex');

        self::assertSame(20, $this->winningId(MediaServerService::from('plex')));
        self::assertSame(10, $this->winningId(MediaServerService::from('jellyfin')));
        self::assertNull($this->winningId(MediaServerService::from('emby')));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function kindMatchCases(): array
    {
        return [
            'movie matches movie' => ['movie', 'movie', 0],
            'series matches series' => ['series', 'series', 0],
            'album vs artist' => ['album', 'artist', 1],
            'album matches album' => ['album', 'album', 0],
            'movie vs series' => ['movie', 'series', 1],
            'album vs movie' => ['album', 'movie', 1],
            'series vs movie' => ['series', 'movie', 1],
            'trailing space is not a match' => ['movie', 'movie ', 1],
        ];
    }

    /**
     * @param int $expected the CASE result, 0 (match) or 1 (no match)
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kindMatchCases')]
    public function testKindMatchCaseYieldsZeroOnMatchAndOneOtherwise(
        string $kind,
        string $libraryType,
        int $expected,
    ): void {
        $case = MediaServerWinningRow::kindMatchCase('p', 'mtk.kind');
        $kindLit = "'" . SQLite3::escapeString($kind) . "'";
        $ltLit = "'" . SQLite3::escapeString($libraryType) . "'";
        $sql = "SELECT {$case} AS m "
            . "FROM (SELECT {$kindLit} AS kind) mtk, (SELECT {$ltLit} AS library_type) p";

        $result = $this->db->querySingle($sql);
        self::assertIsInt($result);
        self::assertSame($expected, $result);
    }

    /** The `library_type` the adapters write for a kind matches the title kind of that kind. */
    public function testEveryKindsTitleKindMatchesItself(): void
    {
        $case = MediaServerWinningRow::kindMatchCase('p', 'mtk.kind');
        foreach (MediaKind::cases() as $kind) {
            $literal = "'" . SQLite3::escapeString($kind->titleKind()) . "'";
            $sql = "SELECT {$case} FROM (SELECT {$literal} AS kind) mtk, (SELECT {$literal} AS library_type) p";

            self::assertSame(0, $this->db->querySingle($sql), $kind->name);
        }
    }

    /**
     * The canonical chain and the three sub-row tables, enough to run the sub-row fragments:
     * title 1 owns volume 1, entry 1 and file 1 through item 1.
     */
    private function createSubRowTables(): void
    {
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        foreach (['mediaserver_volumes' => 'media_volume_id', 'mediaserver_entries' => 'media_entry_id', 'mediaserver_files' => 'media_file_id'] as $table => $column) {
            $this->db->exec(
                "CREATE TABLE {$table} (id INTEGER PRIMARY KEY, {$column} INTEGER NOT NULL, "
                . 'connection_id INTEGER NOT NULL, service TEXT NOT NULL, remote_library_id TEXT)',
            );
        }
        $this->db->exec('INSERT INTO media_items VALUES (1, 1)');
        $this->db->exec('INSERT INTO media_files VALUES (1, 1)');
        $this->db->exec('INSERT INTO media_volumes VALUES (1, 1)');
        $this->db->exec('INSERT INTO media_entries VALUES (1, 1)');
    }

    /** @return array<string, array{'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files', string}> */
    public static function subRowTables(): array
    {
        return [
            'season'  => ['mediaserver_volumes', 'media_volume_id'],
            'episode' => ['mediaserver_entries', 'media_entry_id'],
            'file'    => ['mediaserver_files', 'media_file_id'],
        ];
    }

    /**
     * Insert one sub-row of canonical row 1.
     *
     * @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table
     */
    private function insertSubRow(string $table, string $column, int $id, int $connId, string $libraryId): void
    {
        $stmt = $this->db->prepare("INSERT INTO {$table} (id, {$column}, connection_id, service, remote_library_id) VALUES (:id, 1, :conn, 'plex', :lib)");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connId, SQLITE3_INTEGER);
        $stmt->bindValue(':lib', $libraryId, SQLITE3_TEXT);
        $stmt->execute();
        $this->db->exec('INSERT OR IGNORE INTO connections (id) VALUES (' . $connId . ')');
    }

    /** A sub-row of a connection that is off never wins, so the row of the next connection in use does. */
    public function testASubRowOfAConnectionThatIsOffNeverWins(): void
    {
        $this->createSubRowTables();
        $this->insertTitle(1, 'movie');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 1, 3, '1');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 2, 5, '1');
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 3');

        self::assertSame(2, $this->subRowWinner('mediaserver_files', 'media_file_id'));

        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 5');

        self::assertNull($this->subRowWinner('mediaserver_files', 'media_file_id'));
    }

    /** @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table */
    private function subRowWinner(string $table, string $column): ?int
    {
        $where = "p.{$column} = 1" . MediaServerWinningRow::servicePredicate('p', MediaServerService::from('plex'));
        $result = $this->db->querySingle('SELECT ' . MediaServerWinningRow::subRowWinningIdSubquery($table, $where));
        self::assertTrue($result === null || is_int($result));

        return $result;
    }

    /**
     * A movie Plex holds in a TV section and a movie section wins in the movie section, so its
     * season, episode or file row comes from that section too, though the TV section's row has
     * the lower library id and the lower id.
     *
     * @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('subRowTables')]
    public function testASubRowComesFromTheLibraryOfTheWinningTitleRow(string $table, string $column): void
    {
        $this->createSubRowTables();
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 3, 'series', '3');
        $this->insertSatellite(20, 1, 3, 'movie', '195309');
        $this->insertSubRow($table, $column, 1, 3, '3');
        $this->insertSubRow($table, $column, 2, 3, '195309');

        self::assertSame(20, $this->winningId());
        self::assertSame(2, $this->subRowWinner($table, $column));
    }

    /** A library whose title row matched another work ranks last, as the title row never wins. */
    public function testASubRowOfAFlaggedLibraryRanksLast(): void
    {
        $this->createSubRowTables();
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 3, 'movie', '1');
        $this->insertSatellite(20, 1, 3, 'movie', '9');
        $this->db->exec('UPDATE mediaserver_titles SET matched_another_work = 1 WHERE id = 10');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 1, 3, '1');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 2, 3, '9');

        self::assertSame(2, $this->subRowWinner('mediaserver_files', 'media_file_id'));
    }

    /** A lone row wins with no title row to rank it, and no row gives NULL. */
    public function testALoneSubRowWinsWithoutATitleRow(): void
    {
        $this->createSubRowTables();
        $this->insertTitle(1, 'movie');

        self::assertNull($this->subRowWinner('mediaserver_files', 'media_file_id'));

        $this->insertSubRow('mediaserver_files', 'media_file_id', 7, 3, '5');
        self::assertSame(7, $this->subRowWinner('mediaserver_files', 'media_file_id'));
    }

    /** Two rows with no title row fall back to the lowest connection, library and id. */
    public function testSubRowsWithoutATitleRowFallBackToConnectionLibraryAndId(): void
    {
        $this->createSubRowTables();
        $this->insertTitle(1, 'movie');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 1, 5, '1');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 2, 3, '10');
        $this->insertSubRow('mediaserver_files', 'media_file_id', 3, 3, '9');

        self::assertSame(3, $this->subRowWinner('mediaserver_files', 'media_file_id'));
    }

    public function testServicePredicateInlinesTheEnumValue(): void
    {
        self::assertSame(
            " AND +p.service = 'jellyfin'",
            MediaServerWinningRow::servicePredicate('p', MediaServerService::from('jellyfin')),
        );
    }

    /**
     * "Linked" is present-and-not-the-zero-placeholder, so a Plex rating key of 0 (which the
     * old `COALESCE(rating_key, 0) > 0` test rejected) still does not count as linked.
     *
     * @return array<string, array{string|null, bool}>
     */
    public static function linkedCases(): array
    {
        return [
            'a real rating key is linked' => ['4271', true],
            'a GUID is linked'            => ['a1b2c3d4e5f6', true],
            'NULL is not linked'          => [null, false],
            'empty string is not linked'  => ['', false],
            'zero placeholder is not linked' => ['0', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkedCases')]
    public function testLinkedPredicateMatchesPresentNonZeroRemoteIds(?string $remoteId, bool $expected): void
    {
        $this->insertTitle(1, 'movie');
        $this->insertSatellite(10, 1, 1, 'movie', '1', 'plex', $remoteId);

        $sql = 'SELECT EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = 1 AND '
            . MediaServerWinningRow::linkedPredicate('pt', MediaServerService::from('plex')) . ') AS linked';

        self::assertSame($expected ? 1 : 0, $this->db->querySingle($sql));
    }

    public function testTitleWinningIdSubqueryDelegatesToTheColumnForm(): void
    {
        // The id convenience is exactly the column subquery for 'id'.
        self::assertSame(
            MediaServerWinningRow::titleWinningColumnSubquery('id', 'mt.id', MediaServerService::from('plex')),
            MediaServerWinningRow::titleWinningIdSubquery('mt.id', MediaServerService::from('plex')),
        );
    }
}
