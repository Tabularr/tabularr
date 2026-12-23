<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use PHPUnit\Framework\TestCase;

/**
 * The scope predicate must stay a pure half-open range: the moment anyone
 * reintroduces LIKE or COLLATE NOCASE here, every scan finalization goes back to
 * full-scanning media_files (see {@see \App\Core\Database\PathScopeCondition}).
 * The plan-shape half of that contract is pinned by
 * {@see MediaFilesScopeQueryPlanTest}; this covers the SQL text and semantics.
 */
final class PathScopeConditionTest extends TestCase
{
    public function testEmptyScopeYieldsNoChunks(): void
    {
        $this->assertSame([], PathScopeCondition::chunks([], []));
    }

    public function testScopeOfOnlyBlankEntriesYieldsNoChunks(): void
    {
        $this->assertSame([], PathScopeCondition::chunks(['', '   ', '/'], ['']));
    }

    public function testDirectoryScopeEmitsAHalfOpenRangePlusTheDirectoryItself(): void
    {
        $scope = self::onlyChunk(['/media/Movies'], []);

        $this->assertSame(
            '((file_path >= :v1 AND file_path < :v2) OR file_path = :v3)',
            $scope->sql,
        );
        $this->assertSame([
            ':v1' => ['/media/Movies/', SQLITE3_TEXT],
            ':v2' => ['/media/Movies0', SQLITE3_TEXT],
            ':v3' => ['/media/Movies', SQLITE3_TEXT],
        ], $scope->bindings);
    }

    /**
     * '0' is '/' + 1 in ASCII, so the upper bound is the first string that sorts
     * past every "dir/…" descendant. Anything else (e.g. 'dir' . chr(0x2F + 2))
     * would over-select siblings.
     */
    public function testUpperBoundIsExactlyOnePastTheSeparator(): void
    {
        $scope = self::onlyChunk(['/a'], []);

        $lo = $scope->bindings[':v1'][0];
        $hi = $scope->bindings[':v2'][0];
        $this->assertSame('/a/', $lo);
        $this->assertSame('0', substr((string) $hi, -1));
        $this->assertSame(ord('/') + 1, ord('0'), 'the bound only works because "0" is "/" + 1');

        // Every descendant sorts inside [lo, hi); the sibling directory does not.
        $this->assertGreaterThanOrEqual($lo, '/a/movie.mkv');
        $this->assertLessThan($hi, '/a/zzz/deep/file.mkv');
        $this->assertGreaterThanOrEqual($hi, '/ab/other.mkv');
    }

    public function testTrailingSlashesAndBackslashesNormalizeToTheSameRange(): void
    {
        $plain = self::onlyChunk(['D:/media/Movies'], []);
        $slash = self::onlyChunk(['D:/media/Movies/'], []);
        $win = self::onlyChunk(['D:\\media\\Movies'], []);

        $this->assertSame($plain->bindings, $slash->bindings);
        $this->assertSame($plain->bindings, $win->bindings);
    }

    public function testFileScopeIsAPlainEquality(): void
    {
        $scope = self::onlyChunk([], ['/media/Movies/a.mkv']);

        $this->assertSame('file_path = :v1', $scope->sql);
        $this->assertSame([':v1' => ['/media/Movies/a.mkv', SQLITE3_TEXT]], $scope->bindings);
    }

    public function testDirectoryAndFileScopesAreOredTogether(): void
    {
        $scope = self::onlyChunk(['/a', '/b'], ['/c/x.mkv']);

        $this->assertSame(
            '((file_path >= :v1 AND file_path < :v2) OR file_path = :v3)'
            . ' OR ((file_path >= :v4 AND file_path < :v5) OR file_path = :v6)'
            . ' OR file_path = :v7',
            $scope->sql,
        );
        $this->assertCount(7, $scope->bindings);
    }

    public function testDuplicateScopesCollapse(): void
    {
        $scope = self::onlyChunk(['/a', '/a'], ['/c/x.mkv', '/c/x.mkv']);

        $this->assertCount(4, $scope->bindings);
    }

    /**
     * Placeholder names come from the allocator, never the caller's array keys.
     * a string-keyed or sparse scope list must not collide two values onto one
     * name (which would silently drop a scope from the DELETE).
     */
    public function testStringKeyedScopeListsDoNotCollideBindings(): void
    {
        $scope = self::onlyChunk(['x' => '/a', 'y' => '/b'], ['z' => '/c/x.mkv']);

        $this->assertCount(7, $scope->bindings);
        $this->assertSame(
            ['/a/', '/a0', '/a', '/b/', '/b0', '/b', '/c/x.mkv'],
            array_map(static fn(array $binding): mixed => $binding[0], array_values($scope->bindings)),
        );
    }

    /**
     * The whole point of the range form: no LIKE, no COLLATE. LIKE is
     * case-insensitive by default, which rules out every BINARY file_path index
     * and drops the planner back to a full scan of media_files.
     */
    public function testPredicateCarriesNoLikeAndNoCollate(): void
    {
        $scope = self::onlyChunk(['/media/Movies', '/media/TV'], ['/media/x.mkv']);

        $this->assertStringNotContainsStringIgnoringCase('LIKE', $scope->sql);
        $this->assertStringNotContainsStringIgnoringCase('COLLATE', $scope->sql);
    }

    /**
     * Range bounds are compared byte-wise, so a path containing LIKE
     * metacharacters needs no escaping. The class of bug that ESCAPE clauses
     * exist to paper over cannot occur here.
     */
    public function testPathsWithLikeMetacharactersNeedNoEscaping(): void
    {
        $scope = self::onlyChunk(['/media/100% Wolf_x'], []);

        $this->assertSame(['/media/100% Wolf_x/', SQLITE3_TEXT], $scope->bindings[':v1']);
        $this->assertSame(['/media/100% Wolf_x0', SQLITE3_TEXT], $scope->bindings[':v2']);
    }

    public function testAScopeWithinTheChunkSizeIsASingleStatement(): void
    {
        $dirs = [];
        for ($i = 0; $i < SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES; $i++) {
            $dirs[] = '/media/d' . $i;
        }

        $this->assertCount(1, PathScopeCondition::chunks($dirs, []));
    }

    /**
     * The time bomb this API exists to defuse: a full library scan scopes itself by
     * one directory per distinct folder. Tens of thousands of them. A single
     * statement would blow SQLite's expression-depth cap and `prepare()` would
     * return false, which is how the scan's regenerable-data cleanup and mediainfo
     * gap-fill came to silently skip themselves on every full scan.
     */
    public function testAnOversizedScopeSplitsIntoManyStatements(): void
    {
        $dirs = [];
        for ($i = 0; $i < 5000; $i++) {
            $dirs[] = '/media/d' . $i;
        }

        $chunks = PathScopeCondition::chunks($dirs, []);

        $this->assertCount(
            (int) ceil(5000 / SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES),
            $chunks,
        );
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(
                SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES * 3,
                count($chunk->bindings),
                'a directory contributes at most three bindings, so no chunk may exceed 3x the entry cap',
            );
        }
    }

    /**
     * Every entry must survive the split. A chunking bug that dropped the tail
     * would look exactly like a successful cleanup while leaving rows behind.
     */
    public function testChunkingLosesNoScopeEntry(): void
    {
        $dirs = [];
        for ($i = 0; $i < 450; $i++) {
            $dirs[] = '/media/d' . $i;
        }
        $files = ['/media/one.mkv', '/media/two.mkv'];

        $bound = [];
        foreach (PathScopeCondition::chunks($dirs, $files) as $chunk) {
            foreach ($chunk->bindings as [$value]) {
                $bound[] = $value;
            }
        }

        foreach ($dirs as $dir) {
            $this->assertContains($dir . '/', $bound, 'lower bound for ' . $dir . ' went missing');
            $this->assertContains($dir . '0', $bound, 'upper bound for ' . $dir . ' went missing');
        }
        foreach ($files as $file) {
            $this->assertContains($file, $bound, 'file scope ' . $file . ' went missing');
        }
    }

    /**
     * Each chunk restarts its placeholder numbering, so same-shaped chunks are
     * byte-identical SQL and the statement cache prepares them once.
     */
    public function testSameShapedChunksProduceIdenticalSql(): void
    {
        $dirs = [];
        for ($i = 0; $i < SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES * 2; $i++) {
            $dirs[] = '/media/d' . $i;
        }

        $chunks = PathScopeCondition::chunks($dirs, []);

        $this->assertCount(2, $chunks);
        $this->assertSame($chunks[0]->sql, $chunks[1]->sql);
        $this->assertNotSame($chunks[0]->bindings, $chunks[1]->bindings);
    }

    /**
     * directoryFragment() exists for callers that embed the scope in a statement
     * binding values of its own ({@see \App\MediaProcessing\Pipeline\Utils\QueryPathFilter}),
     * so. Unlike chunks(), which restarts numbering per chunk. It must draw its
     * placeholders from the CALLER's allocator.
     */
    public function testDirectoryFragmentDrawsFromTheCallersAllocator(): void
    {
        $allocator = new SqlPlaceholderAllocator();
        $allocator->next(); // the caller already used :v1

        $fragment = PathScopeCondition::directoryFragment('/media/Movies/', $allocator);

        self::assertNotNull($fragment);
        self::assertSame('((file_path >= :v2 AND file_path < :v3) OR file_path = :v4)', $fragment->sql);
        self::assertSame(
            [
                ':v2' => ['/media/Movies/', SQLITE3_TEXT],
                ':v3' => ['/media/Movies0', SQLITE3_TEXT],
                ':v4' => ['/media/Movies', SQLITE3_TEXT],
            ],
            $fragment->bindings,
            'the path is normalized through the same pipeline as chunks()',
        );
    }

    public function testDirectoryFragmentReturnsNullForAPathThatNormalizesToNothing(): void
    {
        $allocator = new SqlPlaceholderAllocator();

        self::assertNull(PathScopeCondition::directoryFragment('', $allocator));
        self::assertNull(PathScopeCondition::directoryFragment('/', $allocator));
        self::assertSame(':v1', $allocator->next(), 'a dropped path must not consume placeholder names');
    }

    /**
     * @param array<array-key, string> $directoryScopes
     * @param array<array-key, string> $fileScopes
     */
    private static function onlyChunk(array $directoryScopes, array $fileScopes): SqlFragment
    {
        $chunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);
        self::assertCount(1, $chunks, 'this fixture is meant to fit in one statement');

        return $chunks[0];
    }
}
