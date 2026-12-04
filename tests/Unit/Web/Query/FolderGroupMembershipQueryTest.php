<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\TestCase;

/**
 * The files a Folder view counts, which {@see KeptFolderViews} keeps: every file the count reads,
 * with the count's plan, and the files that changed, each sought by its id with every rule testing
 * its own row, so a title's kind tests the file's title rather than listing every item of that kind.
 */
final class FolderGroupMembershipQueryTest extends TestCase
{
    public function testTheChangedFilesTestTheirOwnTitleRatherThanListingEveryItemOfTheKind(): void
    {
        $state = MediaQueryState::folderViewDefault();
        $state->filterRules = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]];
        $builder = new FolderGroupQueryBuilder();

        $every = $builder->buildMembershipQuery($state);
        $changed = $builder->buildMembershipQuery($state, [], null, true);

        self::assertStringContainsString(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $every->sql, 'Every file is read through the list of items, as the count reads it.');
        self::assertStringNotContainsString(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $changed->sql);
        self::assertStringContainsString('mt."kind"', $changed->sql);
        self::assertStringContainsString('mf.id IN (SELECT id FROM temp.' . KeptFolderViews::CHANGED_TABLE . ')', $changed->sql);
        self::assertStringNotContainsString('INDEXED BY idx_media_files_group_dir', $changed->sql, 'Each changed file is sought by its id.');
    }
}
