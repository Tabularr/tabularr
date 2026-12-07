<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\PHPStan\Rules\BulkReadMustBeBoundedRule;

/**
 * The Folder view's reads that PHP holds whole are bounded, as {@see BulkReadMustBeBoundedRule}
 * asks of every read.
 *
 * The builders assemble this SQL at runtime and hand it over as a {@see BuiltQuery}, whose text no
 * static reading can see, so this test builds each read for the states a person meets and runs the
 * rule's own check on it. The membership queries are not among them, because the kept views run
 * them as `INSERT ... SELECT` into temporary tables and PHP never holds their rows.
 */
final class FolderViewReadsAreBoundedTest extends TestCase
{
    /** @return iterable<string, array{MediaQueryState}> */
    public static function states(): iterable
    {
        yield 'the default Folder view' => [MediaQueryState::folderViewDefault()];

        $filtered = MediaQueryState::folderViewDefault();
        $filtered->filterRules = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]];
        yield 'a Folder view with a filter' => [$filtered];

        $searched = MediaQueryState::folderViewDefault();
        $searched->q = 'office';
        yield 'a Folder view with a search' => [$searched];
    }

    #[DataProvider('states')]
    public function testTheOutlineReadsOneRowPerFolder(MediaQueryState $state): void
    {
        $this->assertBounded((new FolderGroupQueryBuilder())->buildGroupStructureQuery($state), 'outline structure');
        $this->assertBounded((new FolderGroupQueryBuilder())->buildGroupStructureQuery($state, [], 20_000, 'Movies/A'), 'outline structure after a folder');
    }

    #[DataProvider('states')]
    public function testTheSpellingsOfAFolderReadOneRowPerSpelling(MediaQueryState $state): void
    {
        $this->assertBounded((new FolderGroupQueryBuilder())->buildGroupSpellingsQuery($state, 'Movies/Alien (1979)'), 'group spellings');
    }

    #[DataProvider('states')]
    public function testASliceReadsOnePageOfOneFolder(MediaQueryState $state): void
    {
        $slice = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state, ['file.filename'])->forDirectory('Movies/Alien (1979)', 0, 50);

        $this->assertBounded($slice, 'slice');
    }

    private function assertBounded(BuiltQuery $query, string $read): void
    {
        self::assertNull(
            BulkReadMustBeBoundedRule::unboundedTable($query->sql),
            "The Folder view's {$read} read holds every row PHP reads, so it carries a bound or a marker that says what bounds it:\n" . $query->sql,
        );
    }
}
