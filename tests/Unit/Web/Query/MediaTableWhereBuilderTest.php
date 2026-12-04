<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableWhereBuilder;
use PHPUnit\Framework\TestCase;

/** The library scope of the media table's WHERE clause, with work folders hidden by default. */
final class MediaTableWhereBuilderTest extends TestCase
{
    public function testAnInstallWithoutWorkFoldersGetsNoLibraryPredicate(): void
    {
        $where = $this->whereFor($this->state());

        self::assertStringNotContainsString('library_id', $where);
    }

    public function testTheDefaultTableHidesWorkFoldersAndKeepsFilesOutsideEveryLibrary(): void
    {
        $state = $this->state();
        $state->hiddenLibraryIds = [7, 9];

        $where = $this->whereFor($state);

        self::assertStringContainsString('mf.id NOT IN (SELECT hidden.id FROM media_files hidden', $where);
        self::assertStringContainsString('WHERE hidden.library_id IN (7,9) AND hidden.deleted_at IS NULL)', $where);
    }

    public function testAWorkFolderScopeShowsThatWorkFolderAlone(): void
    {
        $state = $this->state();
        $state->workFolderId = 7;
        $state->activeLibraryIds = [1];

        $where = $this->whereFor($state);

        self::assertStringContainsString('mf.library_id = 7', $where);
        self::assertStringNotContainsString('IN (1)', $where);
        self::assertStringNotContainsString('NOT IN', $where);
    }

    public function testALibraryScopeNeedsNoWorkFolderPredicate(): void
    {
        $state = $this->state();
        $state->activeLibraryIds = [1, 2];
        $state->hiddenLibraryIds = [7];

        $where = $this->whereFor($state);

        self::assertStringContainsString('mf.library_id IN (1,2)', $where);
        self::assertStringNotContainsString('NOT IN', $where);
    }

    private function whereFor(MediaQueryState $state): string
    {
        return (new MediaTableWhereBuilder())->buildWhere($state, ['needs_titles' => false], new SqlPlaceholderAllocator())->sql;
    }

    private function state(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->path = '';
        $state->activeLibraryIds = [];

        return $state;
    }
}
