<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagReviewLanding;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncResolution;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use PHPUnit\Framework\TestCase;

/** A landing carries the plan's resolution, or none when the user chose the tag. */
final class TagReviewLandingTest extends TestCase
{
    public function testAPlannedLandingKeepsTheResolutionOfItsRow(): void
    {
        $row = TagSyncPlanRow::landing(
            TagSyncRowKind::Import,
            '3',
            'waiting_for_subs',
            4,
            TagNameResolution::formerLink(5, 'Waiting For Subs', 'Sonarr Main', true),
            null,
            null,
            null,
            null,
            null,
        );

        $landing = TagReviewLanding::planned('Sonarr B', $row, 5);

        self::assertSame(['Sonarr B', 'waiting_for_subs', 5, 'Waiting For Subs'], [
            $landing->connectionName, $landing->remoteName, $landing->tagId, $landing->tagLabel,
        ]);
        self::assertSame(TagSyncResolution::FormerLink, $landing->resolution);
        self::assertSame('Sonarr Main', $landing->linkedConnectionName);
        self::assertTrue($landing->restoredTag);
    }

    public function testAChosenLandingHasNoResolution(): void
    {
        $landing = TagReviewLanding::chosen('Sonarr B', 'anime', 8, 'Favorite');

        self::assertNull($landing->resolution);
        self::assertNull($landing->linkedConnectionName);
        self::assertFalse($landing->restoredTag);
        self::assertSame('Favorite', $landing->tagLabel);
    }
}
