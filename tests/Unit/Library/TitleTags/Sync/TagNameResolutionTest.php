<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use PHPUnit\Framework\TestCase;

/** Resolution flags distinguish an existing landing from a proposed label collision. */
final class TagNameResolutionTest extends TestCase
{
    public function testExistingLandingsDoNotReportALabelCollision(): void
    {
        foreach ([
            TagNameResolution::formerLink(7, 'Kids', 'Sonarr', true),
            TagNameResolution::linkedName(7, 'Kids', 'Sonarr', true),
            TagNameResolution::label(7, 'Kids', true),
            TagNameResolution::chosen(7, 'Kids', true),
        ] as $resolution) {
            self::assertFalse($resolution->nameTaken);
            self::assertNull($resolution->takenByTagId);
            self::assertTrue($resolution->restoresTag);
            self::assertNull($resolution->skipReason);
        }
    }

    public function testCreationAndRefusalDoNotRestoreATag(): void
    {
        $created = TagNameResolution::created('Kids (Sonarr)', true, 7);
        self::assertFalse($created->restoresTag);
        self::assertTrue($created->nameTaken);
        self::assertSame(7, $created->takenByTagId);
        $refused = TagNameResolution::refused(TagSyncSkipReason::ArchivedHere, 7, 'Kids');
        self::assertFalse($refused->restoresTag);
        self::assertFalse($refused->nameTaken);
        self::assertSame(TagSyncSkipReason::ArchivedHere, $refused->skipReason);
    }
}
