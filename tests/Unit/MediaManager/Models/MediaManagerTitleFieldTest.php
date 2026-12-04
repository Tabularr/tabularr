<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleFieldTest extends TestCase
{
    public function testAToggleOrAChoiceWithoutADisabledReasonIsEditable(): void
    {
        self::assertTrue(self::field(MediaManagerTitleFieldKind::Toggle, true)->isEditable());
        self::assertTrue(self::field(MediaManagerTitleFieldKind::Choice, 'all')->isEditable());
    }

    public function testADisabledReasonMakesAChoiceReadOnly(): void
    {
        self::assertFalse(self::field(MediaManagerTitleFieldKind::Choice, 'official', 'Change the episode order in Sonarr.')->isEditable());
    }

    public function testAPathOrTagsFieldIsNeverEditable(): void
    {
        self::assertFalse(self::field(MediaManagerTitleFieldKind::Path, '/tv/Show')->isEditable());
        self::assertFalse(self::field(MediaManagerTitleFieldKind::Tags, ['1'])->isEditable());
    }

    /** @param bool|string|list<string> $value */
    private static function field(MediaManagerTitleFieldKind $kind, bool|string|array $value, ?string $disabledReason = null): MediaManagerTitleField
    {
        return new MediaManagerTitleField('key', 'Label', 'Description.', $kind, $value, disabledReason: $disabledReason);
    }
}
