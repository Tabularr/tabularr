<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use PHPUnit\Framework\TestCase;

/** Preview rows retain the identity, appearance, and deletion data their callers render. */
final class TagSyncPlanRowTest extends TestCase
{
    public function testLandingExportsEveryPreviewField(): void
    {
        $row = TagSyncPlanRow::landing(
            TagSyncRowKind::Import,
            '7',
            'remote',
            12,
            TagNameResolution::created('Remote (Sonarr)', true, 3),
            'style-teal',
            'fa-star',
            4,
            'Shows',
            'group unavailable',
        );

        self::assertSame([
            'kind' => 'import', 'remote_key' => '7', 'remote_name' => 'remote', 'titles' => 12,
            'resolution' => 'created', 'tag_id' => null, 'tag_label' => 'Remote (Sonarr)',
            'linked_connection_name' => null, 'restores_tag' => false, 'name_taken' => true,
            'taken_by_tag_id' => 3, 'color' => 'style-teal', 'icon' => 'fa-star', 'group_id' => 4,
            'group_name' => 'Shows', 'group_error' => 'group unavailable', 'show_in_media_panel' => true,
            'skip_reason' => null, 'filter_number' => null, 'mapping_id' => null,
            'previous_name' => null, 'delete_outcome' => null,
        ], $row->toArray());
        self::assertFalse($row->followGroupColor);
        self::assertFalse($row->followGroupIcon);
    }

    public function testRemoteDeletionExportsItsLinkAndNoTitleCount(): void
    {
        $row = TagSyncPlanRow::remoteDeleted(9, '7', 'remote', 3, 'Local', TagRemoteDeleteOutcome::Archive);
        $values = $row->toArray();

        self::assertSame('remote_deleted', $values['kind']);
        self::assertSame(9, $values['mapping_id']);
        self::assertSame(0, $values['titles']);
        self::assertSame('archive', $values['delete_outcome']);
        self::assertFalse($row->followGroupColor);
        self::assertFalse($row->followGroupIcon);
        self::assertTrue($row->showInMediaPanel);
    }
}
