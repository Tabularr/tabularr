<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Utils;

use App\Config\Cli\RunOptions;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaProcessing\Pipeline\Utils\PathFilterClause;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The path filter turns `--dir` into SQL. The folders come from the user, so they are
 * bound; and the predicate is the half-open
 * byte range from {@see PathScopeCondition}, not LIKE. The LIKE spelling this
 * replaced bound the root's wildcards unescaped (`--dir /media/tv_shows` also
 * matched `/media/tvXshows`) and was planner-invisible against the BINARY
 * `file_path` b-trees (142 ms per task start on the reference library).
 *
 * These tests assert on the shape. Placeholders in the SQL, values in the
 * bindings, and on the two properties that must not regress: no LIKE anywhere,
 * and the index hint present with every folder range.
 */
final class QueryPathFilterTest extends TestCase
{
    private QueryPathFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new QueryPathFilter();
    }

    public function testReturnsNullWhenNoFiltersConfigured(): void
    {
        self::assertNull($this->filter->buildPathFilterClause($this->createConfig([], [], [])));
    }

    public function testBuildsDirectoryFilterAsABoundHalfOpenRange(): void
    {
        $clause = $this->build(['/media/videos'], [], []);

        self::assertSame(
            '(((file_path >= :v1 AND file_path < :v2) OR file_path = :v3))',
            $clause->where->sql,
            'the path must ride as a range over bound placeholders, never quoted into the SQL',
        );
        self::assertSame(
            [
                ':v1' => ['/media/videos/', SQLITE3_TEXT],
                ':v2' => ['/media/videos0', SQLITE3_TEXT],
                ':v3' => ['/media/videos', SQLITE3_TEXT],
            ],
            $clause->where->bindings,
        );
    }

    /**
     * The regression this shape exists to prevent: the old form bound
     * `:root . '/%'` to a LIKE without escaping `%`/`_`, so a root containing
     * `_`, common in media directory names, silently widened the scope of a
     * task that converts the files it matches. A range comparison has no
     * metacharacters at all, so the property to pin is simply "no LIKE".
     */
    public function testAnUnderscoreInARootCannotActAsAWildcard(): void
    {
        $clause = $this->build(['/media/tv_shows'], [], ['/media/old_stuff']);

        self::assertStringNotContainsStringIgnoringCase('LIKE', $clause->where->sql);
        self::assertContains(['/media/tv_shows/', SQLITE3_TEXT], array_values($clause->where->bindings));
    }

    /**
     * Required and Excluded Paths are regular expressions or text tested on the whole path.
     * A range would keep `Season 01` nowhere and drop a native `C:\media\tv` a walk keeps,
     * so FileFilter decides both on every listed path and the SQL names the folders alone.
     */
    public function testRequiredAndExcludedPathsAddNothing(): void
    {
        self::assertNull($this->filter->buildPathFilterClause($this->createConfig([], ['Season 01'], ['/media/temp'])));
        self::assertSame(
            $this->build(['/a'], [], [])->where->sql,
            $this->build(['/a'], ['/season 0[1]/i'], ['C:\media\tv'])->where->sql,
        );
    }

    /**
     * The hint is a hard constraint ({@see PathScopeCondition::LIVE_SCOPE_INDEX_HINT}),
     * only valid when the statement carries a range for the forced index to seek. Every
     * filter is a folder range, so every filter carries it.
     */
    public function testTheIndexHintRidesWithTheFolderRange(): void
    {
        self::assertSame(
            PathScopeCondition::LIVE_SCOPE_INDEX_HINT,
            $this->build(['/media/videos'], [], [])->mediaFilesIndexHint,
        );
    }

    /** Several folders are alternatives. */
    public function testMultipleDirectoriesAreOrred(): void
    {
        $clause = $this->build(['/a', '/b'], [], ['/c']);

        self::assertSame(
            '(((file_path >= :v1 AND file_path < :v2) OR file_path = :v3)'
            . ' OR ((file_path >= :v4 AND file_path < :v5) OR file_path = :v6))',
            $clause->where->sql,
        );
        self::assertCount(6, $clause->where->bindings, 'every root contributes its own three bindings');
    }

    /** Trailing slashes and Windows separators are normalized before binding. */
    public function testRootsAreNormalizedBeforeBinding(): void
    {
        $clause = $this->build(['C:\\media\\videos\\'], [], []);

        self::assertSame(['C:/media/videos/', SQLITE3_TEXT], $clause->where->bindings[':v1']);
        self::assertSame(['C:/media/videos', SQLITE3_TEXT], $clause->where->bindings[':v3']);
    }

    /**
     * The reason this is bound rather than escaped: a quote in a path is just data now,
     * and cannot end a string literal because there is no string literal.
     */
    public function testAQuoteInAPathIsCarriedAsAValueNotAsSql(): void
    {
        $clause = $this->build(["/media/it's"], [], []);

        self::assertStringNotContainsString("'", $clause->where->sql, 'no quoting in the SQL at all');
        self::assertSame(["/media/it's", SQLITE3_TEXT], $clause->where->bindings[':v3']);
    }

    /**
     * A caller that binds values of its own passes its allocator in, so the two cannot
     * collide on a name and silently overwrite each other's value.
     */
    public function testASharedAllocatorContinuesTheCallersNumbering(): void
    {
        $allocator = new SqlPlaceholderAllocator();
        $allocator->next(); // the caller already used :v1

        $clause = $this->filter->buildPathFilterClause(
            $this->createConfig(['/a'], [], []),
            $allocator,
        );

        self::assertNotNull($clause);
        self::assertSame(
            '(((file_path >= :v2 AND file_path < :v3) OR file_path = :v4))',
            $clause->where->sql,
        );
    }

    /**
     * A root that normalizes to nothing contributes no predicate at all, and when
     * every root does, there is no filter, not an always-true or always-false one.
     */
    public function testRootsThatNormalizeToNothingAreDropped(): void
    {
        self::assertNull($this->filter->buildPathFilterClause($this->createConfig([''], [], ['/'])));

        $clause = $this->build(['', '/media/videos'], [], []);
        self::assertCount(3, $clause->where->bindings, 'only the real root binds');
    }

    /**
     * @param string[] $directories
     * @param string[] $includePaths
     * @param string[] $excludePaths
     */
    private function build(array $directories, array $includePaths, array $excludePaths): PathFilterClause
    {
        $clause = $this->filter->buildPathFilterClause(
            $this->createConfig($directories, $includePaths, $excludePaths),
        );
        self::assertNotNull($clause);

        return $clause;
    }

    /**
     * @param string[] $directories
     * @param string[] $includePaths
     * @param string[] $excludePaths
     * @return RunOptions&MockObject
     */
    private function createConfig(array $directories, array $includePaths, array $excludePaths): RunOptions
    {
        /** @var RunOptions&MockObject $runOptions */
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getIncludePaths')->willReturn($includePaths);
        $runOptions->method('getExcludePaths')->willReturn($excludePaths);
        return $runOptions;
    }
}
