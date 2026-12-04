<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\GlobPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The load-bearing test for the whole exclusion feature: PHP and SQLite must agree.
 *
 * A Tier-B ("index, never enrich") rule is enforced twice. Once in memory, wherever a
 * satellite row would be written, and once inside
 * {@see \App\MediaInfo\Database\MediaInfoRepository::getLiveMediaFileIdsWithoutMediaInfo()}
 * so that excluded files stop being *candidates* rather than merely stop being probed. The
 * second one is not an optimization: a file that is never probed never gains a mediainfo
 * row, so without the SQL half it would answer that query identically on every scan for
 * ever, which is the "correct results, quietly costing an hour" failure
 * `docs/LIBRARY_SCAN_CONTRACT.md` was written about.
 *
 * That only holds while the two engines mean the same thing by a pattern. This test runs
 * both over the same matrix and fails on the first disagreement. So a future change to
 * {@see GlobPattern}'s compiler cannot silently drift away from `GLOB`, and a switch to a
 * dialect SQLite does not speak (a regex, `**`, `{a,b}` braces) fails here rather than in
 * production six months later.
 *
 * Deliberately runs against a real in-memory SQLite rather than a table of expectations:
 * the authority for what `GLOB` means is the engine that will actually run it.
 */
final class GlobPatternSqliteEquivalenceTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Every pattern is tried against every path. The cross product, not hand-paired
     * cases, so a disagreement cannot hide in a combination nobody thought to write down.
     *
     * @return list<array{0: string}>
     */
    public static function patterns(): array
    {
        return array_map(
            static fn(string $pattern): array => [$pattern],
            [
                '*.nfo',
                '*.NFO',
                '*/extras/*',
                '*/Extras/*',
                '/media/movies/*',
                '/media/cd?/x.mkv',
                '/media/cd[12]/x.mkv',
                '/media/cd[0-9]/x.mkv',
                '/media/cd[^0-9]/x.mkv',
                '*heat*',
                '*.(mkv|avi)',
                '*sample*.mkv',
                '/media/movies/heat.mkv',
                '*[.]nfo',
                '*',
            ],
        );
    }

    /**
     * @return list<string>
     */
    private static function paths(): array
    {
        return [
            '/media/movies/heat.mkv',
            '/media/movies/heat.nfo',
            '/media/movies/Heat.NFO',
            '/media/movies/heat/extras/deleted-scene.mkv',
            '/media/movies/heat/Extras/Deleted-Scene.mkv',
            '/media/cd1/x.mkv',
            '/media/cd12/x.mkv',
            '/media/cda/x.mkv',
            '/media/tv/show/s01e01.sample.mkv',
            '/media/x.(mkv|avi)',
            '/media/nfo/thing.mkv',
            '',
        ];
    }

    #[DataProvider('patterns')]
    public function testPhpAndSqliteAgreeOnEveryPath(string $pattern): void
    {
        $regex = GlobPattern::compile($pattern);
        self::assertIsString($regex, 'pattern should compile: ' . $pattern);

        $glob = GlobPattern::toSqliteGlob($pattern);

        foreach (self::paths() as $path) {
            $php = preg_match($regex, strtolower($path)) === 1;
            $sql = $this->sqliteGlobMatches($glob, $path);

            self::assertSame($sql, $php, sprintf(
                'PHP and SQLite disagree — pattern "%s" against "%s": SQLite says %s, PHP says %s',
                $pattern,
                $path,
                $sql ? 'match' : 'no match',
                $php ? 'match' : 'no match',
            ));
        }
    }

    /**
     * Exactly the expression the repository builds: `lower(file_path) GLOB :pattern`,
     * against a lowercased pattern. Reproducing the shape rather than just calling GLOB
     * is the point. This is what proves the case-folding halves line up too.
     */
    private function sqliteGlobMatches(string $glob, string $path): bool
    {
        $stmt = $this->db->prepare('SELECT lower(:path) GLOB :pattern AS hit');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':pattern', $glob, SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();

        self::assertIsArray($row);

        return RowCast::int($row['hit'] ?? null) === 1;
    }
}
